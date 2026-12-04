<?php
declare(strict_types=1);

use Composer\InstalledVersions;
use Spp\Compiler\Analysis\FeatureRegistry;
use Spp\Compiler\Analysis\FeatureStatus;
use Spp\Compiler\CompilationException;
use Spp\Compiler\Compiler;
use Spp\Compiler\Diagnostic;
use Spp\Compiler\DiagnosticCode;
use Spp\Compiler\IR;
use Spp\Compiler\NativePolicy;
use Spp\Compiler\Source\ParserAdapter;
use Spp\Compiler\Source\SourceFile;

$root = dirname(__DIR__, 2);
require $root . '/Libs/vendor/autoload.php';

$checks = 0;
$compiler = new Compiler();
$serializer = new IR\Serializer();

function check(bool $test, string $message): void
{
    global $checks;
    if (!$test) {
        throw new RuntimeException($message);
    }
    ++$checks;
}

function source(string $body, string $path = 'source.php', string $namespace = 'Test'): SourceFile
{
    return new SourceFile($path, "<?php\ndeclare(strict_types=1);\nnamespace {$namespace};\n" . $body);
}

/** @param list<SourceFile> $sources @return non-empty-list<Diagnostic> */
function rejects(array $sources, string $feature, ?DiagnosticCode $code = null, ?Compiler $compiler = null): array
{
    try {
        ($compiler ?? new Compiler())->compile($sources);
    } catch (CompilationException $exception) {
        foreach ($exception->diagnostics as $diagnostic) {
            if ($diagnostic->featureId === $feature && ($code === null || $diagnostic->code === $code)) {
                check($diagnostic->severity === 'error' && $diagnostic->message !== '' && $diagnostic->explanation !== '',
                    'A rejection has structured diagnostic fields for ' . $feature);
                return $exception->diagnostics;
            }
        }
        $features = array_map(static fn (Diagnostic $d): string => $d->featureId . ' ' . $d->code->value, $exception->diagnostics);
        throw new RuntimeException('Expected ' . $feature . ' but got ' . implode(', ', $features));
    }
    throw new RuntimeException('Compilation should reject ' . $feature);
}

/** @param list<string> $nodes */
function expectNodes(string $ir, array $nodes): void
{
    foreach ($nodes as $node) {
        check(str_contains($ir, '"node": "' . $node . '"'), 'Expected IR node ' . $node);
    }
}

function invalidIr(IR\Program $program, string $text): void
{
    try {
        (new IR\Validator())->validate($program);
    } catch (CompilationException $exception) {
        check($exception->diagnostics[0]->code === DiagnosticCode::InvalidIr
            && str_contains($exception->diagnostics[0]->message, $text), 'IR rejection should report ' . $text);
        return;
    }
    throw new RuntimeException('IR validator should reject ' . $text);
}

function simpleIr(IR\Routine $routine): IR\Program
{
    return new IR\Program([new IR\Module($routine->location, 'Test', [], [$routine])]);
}

try {
    check(InstalledVersions::getPrettyVersion('nikic/php-parser') === 'v5.10.0', 'PHP-Parser release is pinned');
    check(ParserAdapter::SOURCE_VERSION === '8.0', 'Source language target is explicit');
    $parser = new ParserAdapter();
    $missingStrictTypes = 'tests/compiler/fixtures/missing-strict-types.php';
    $withoutDirective = file_get_contents($root . '/' . $missingStrictTypes);
    $routine = 'function value(int $input): int { return $input; }';
    foreach (['', 'declare(strict_types=0);', 'declare(strict_types=1);'] as $directive) {
        $contents = str_replace('<?php', '<?php' . ($directive === '' ? '' : "\n$directive"), $withoutDirective);
        $program = $compiler->compile([new SourceFile($missingStrictTypes, $contents . $routine)]);
        $compiled = $program->modules[0]->declarations[0];
        check($compiled->symbol === 'Fixture\\value' && $compiled->location->file === $missingStrictTypes
            && $compiled->location->startLine === ($directive === '' ? 3 : 4),
            'All supported source headers preserve the declaration and its source line');
    }

    foreach (['declare(ticks=1);', 'declare(strict_types=2);', 'declare(strict_types=1, ticks=1);'] as $directive) {
        rejects([new SourceFile('invalid-directive.php', "<?php\n$directive\nnamespace Fixture;")],
            'source', DiagnosticCode::Declaration);
    }
    rejects([new SourceFile('late-directive.php', '<?php namespace Fixture; declare(strict_types=1);')],
        'source', DiagnosticCode::UnsupportedSyntax);
    $weak = $compiler->compile([new SourceFile('weak-call.php',
        $withoutDirective . $routine . ' function caller(): int { return value("12"); }')]);
    check($weak->modules[0]->typingMode === \Spp\Compiler\TypingMode::Weak
        && $weak->modules[0]->declarations[1]->blocks[0]->terminator->value instanceof IR\FunctionCall,
        'Weak call-site mode is recorded');
    $weakModule = $weak->modules[0];
    invalidIr(new IR\Program([new IR\Module($weakModule->location, $weakModule->namespace,
        $weakModule->imports, $weakModule->declarations)]), 'Routine typing mode must match its source module');
    $weakReturn = $compiler->compile([new SourceFile('weak-return.php',
        $withoutDirective . 'function value(): int { return "12"; }')]);
    check($weakReturn->modules[0]->declarations[0]->blocks[0]->terminator instanceof IR\ReturnValue,
        'A weak callee records its return mode');
    $wpCompiler = new Compiler(NativePolicy::wordPressReference());
    foreach (['', 'declare(strict_types=1);'] as $directive) {
        $dispatch = new SourceFile('native-dispatch.php', "<?php\n$directive\nnamespace Fixture;\n"
            . "function dispatch(): void { \\do_action('spp_poc_labels_refreshed', 7); }\n");
        $errors = rejects([$dispatch], 'type', DiagnosticCode::UnsupportedSemantics, $wpCompiler);
        check(str_contains($errors[0]->message, 'without scalar coercion'),
            'WordPress dispatch rejects a non-string payload at the call site in both modes');
    }
    $weakPriority = new SourceFile('native-priority.php', <<<'SOURCE'
<?php
namespace Fixture;
final class Priority {
    public function __construct() {}
    public function callback(): void {}
    public function register(): void { \add_action('spp_poc_refresh_labels', [$this, 'callback'], '010', 0); }
}
SOURCE);
    rejects([$weakPriority], 'type', DiagnosticCode::UnsupportedSemantics, $wpCompiler);
    rejects([new SourceFile('strict-call.php', '<?php declare(strict_types=1);' . substr($withoutDirective, 5)
        . $routine . ' function caller(): int { return value("12"); }')], 'type', DiagnosticCode::UnsupportedSemantics);
    rejects([new SourceFile('strict-return.php', '<?php declare(strict_types=1);' . substr($withoutDirective, 5)
        . 'function value(): int { return "12"; }')], 'flow', DiagnosticCode::UnsupportedSemantics);
    $strictCaller = source('function caller(): int { return \Fixture\value("12"); }', 'strict-caller.php', 'Caller');
    rejects([$strictCaller, new SourceFile('weak-callee.php', $withoutDirective . $routine)],
        'type', DiagnosticCode::UnsupportedSemantics);

    $guarded = new SourceFile('guarded.php', "<?php\nif (!defined('ABSPATH')) { exit; }\n");
    $declarationErrors = array_values(array_filter(rejects([$guarded], 'namespace', DiagnosticCode::Declaration),
        static fn (Diagnostic $diagnostic): bool => $diagnostic->code === DiagnosticCode::Declaration));
    check(count($declarationErrors) === 1
        && $declarationErrors[0]->location->startLine === 1 && $declarationErrors[0]->featureId === 'namespace'
        && $declarationErrors[0]->message === 'Declare a named namespace.',
        'The global guard still requires a named namespace');

    $guardedInside = source(<<<'SOURCE'
use function Fixture\label as text;
if (!defined('ABSPATH')) exit;
function f(): void { }
SOURCE, 'inner-guard.php', 'Fixture');
    check($compiler->compile([$guardedInside])->modules[0]->declarations[0]->symbol === 'Fixture\\f',
        'The WordPress access guard is accepted inside the namespace');
    foreach ([
        "<?php\nnamespace Fixture;\nif (!defined('WPINC')) { exit; }\nfunction f(): void {}",
        "<?php\nnamespace Fixture;\nif (defined('ABSPATH')) { exit; }\nfunction f(): void {}",
        "<?php\nnamespace Fixture;\nif (!defined('ABSPATH')) { exit(1); }\nfunction f(): void {}",
    ] as $invalidGuard) {
        rejects([new SourceFile('bad-guard.php', $invalidGuard)], 'source', DiagnosticCode::UnsupportedSyntax);
    }

    $multi = new SourceFile('multi.php', <<<'SOURCE'
<?php
declare(strict_types=1);
namespace North {
    use function \add_action as hook;
    function run(): void { hook('key', 'callback', 1, 0); }
}
namespace South {
    use function \remove_action as hook;
    function run(): void { hook('key', 'callback', 1); }
}
SOURCE);
    $ast = $parser->normalize($parser->parse($multi));
    $a = $ast->statements[1]->stmts[1]->stmts[0]->expr->name;
    $b = $ast->statements[2]->stmts[1]->stmts[0]->expr->name;
    check($a->toString() === 'hook' && $a->getAttribute('resolvedName')->toString() === 'add_action'
        && $b->getAttribute('resolvedName')->toString() === 'remove_action', 'Resolver preserves original names and scopes imports per namespace block');
    $errors = rejects([$multi], 'namespace', DiagnosticCode::Declaration);
    check($errors[0]->location->startLine === 7 && $errors[0]->suggestion !== null, 'Second namespace gives a positioned correction');
    $errors = rejects([source('function f( {', 'syntax.php')], 'source', DiagnosticCode::Syntax);
    check($errors[0]->location->file === 'syntax.php' && $errors[0]->location->startLine === 4
        && $errors[0]->location->startColumn === 13, 'Parser errors preserve file, line and byte column');
    $crlf = new SourceFile('cr.php', "a\r\nb\rc");
    $location = $crlf->range(3, 6);
    check($location->startLine === 2 && $location->startColumn === 1
        && $location->endLine === 3 && $location->endColumn === 2, 'Source ranges handle CRLF and lone CR');

    $registry = new FeatureRegistry();
    $statuses = array_map(static fn ($feature) => $feature->status, array_values($registry->all()));
    foreach (FeatureStatus::cases() as $status) {
        check(in_array($status, $statuses, true), 'Registry includes status ' . $status->value);
    }
    check($registry->forAst('Expr_AssignRef')->id === 'reference'
        && $registry->forAst('Imaginary')->id === 'outside-profile', 'Registry lookup fails closed');

    $pocCompiler = new Compiler(NativePolicy::wordPressReference());
    $pocPath = 'packages/test-fixtures/wordpress/LabelFilter.php';
    $poc = $pocCompiler->compileFiles($root, [$pocPath]);
    $pocJson = $serializer->serialize($poc);
    expectNodes($pocJson, [
        'Module', 'ClassDeclaration', 'Routine', 'Property', 'Parameter', 'Block', 'Branch',
        'ThrowInvalidArgument', 'StoreProperty', 'ClosureCreate', 'NativeCall', 'MethodCallback',
        'PropertyRead', 'ReturnValue', 'Binary', 'LocalRead', 'Literal', 'Discard',
    ]);
    check(hash('sha256', $pocJson) === '14ef1065a6f24606b590831bddaae0b13f5b9cf4bf8e444a77d7520ee87202cd',
        'Reference IR serialization matches the golden digest');
    $class = $poc->modules[0]->declarations[0];
    check($class->symbol === 'Sheyda\Spp\Fixture\LabelFilter'
        && $class->properties[1]->callbackShape === IR\CallbackShape::Action, 'Properties preserve owner and callback shape');
    $constructor = $class->methods[0];
    check($constructor->closures[0]->captures[0]->name === 'prefix' && $constructor->locals === ['this', 'prefix'],
        'The closure has a separate capture binding, and constructor slots are ordered');
    $translation = $class->methods[3]->blocks[1]->terminator->value;
    check($translation instanceof IR\Binary && $translation->operator === IR\Operator::Concat
        && $translation->left->location->startLine === 38 && $translation->left->location->startColumn === 20,
        'Concatenation retains source order and property byte span');
    rejects([new SourceFile($pocPath, file_get_contents($root . '/' . $pocPath))], 'exception', DiagnosticCode::UnsupportedSemantics);

    $a = source(<<<'SOURCE'
use Different\Label as LocalLabel;
use function Different\compute as aliased;
function run(bool $flag): string {
    $label = new LocalLabel('hi');
    $value = aliased($flag);
    return $label->ReAd($value);
}
SOURCE, 'a.php');
    $b = source(<<<'SOURCE'
final class Label {
    private string $prefix;
    public function __construct(string $prefix) { $this->prefix = $prefix; }
    public function read(string $suffix): string { return $this->prefix . $suffix; }
}
function compute(bool $flag): string {
    if ($flag) {
        { $value = 'A'; }
    } else {
        $value = 'B';
    }
    return $value;
}
SOURCE, 'b.php', 'Different');
    $elseif = $compiler->compile([source(<<<'SOURCE'
function choose(int $value): string {
    if ($value === 0) {
        return 'zero';
    } elseif ($value === 1) {
        return 'one';
    } else {
        return 'many';
    }
}
function assign(bool $first, bool $second): int {
    if ($first) {
        $value = 1;
    } elseif ($second) {
        $value = 2;
    } else {
        $value = 3;
    }
    return $value;
}
SOURCE, 'elseif.php')]);
    $elseifIr = $serializer->serialize($elseif);
    expectNodes($elseifIr, ['Branch', 'ReturnValue', 'Jump', 'StoreLocal']);
    check(substr_count($elseifIr, '"node": "Branch"') === 4, 'Elseif lowers one branch per condition.');
    rejects([source('function incomplete(bool $first, bool $second): int { if ($first) { $value = 1; } elseif ($second) { $value = 2; } return $value; }', 'elseif-incomplete.php')],
        'local', DiagnosticCode::UnsupportedSemantics);
    $shortCircuit = $compiler->compile([source(<<<'SOURCE'
function checked(bool $first, bool $second): bool {
    if (($first && $second) or result()) {
        return true;
    }
    return ($first or $second) and $first;
}
function result(): bool { return false; }
SOURCE, 'short-circuit.php')]);
    check(substr_count($serializer->serialize($shortCircuit), '"node": "ShortCircuit"') === 4,
        'Logical operators retain conditional evaluation in typed IR.');
    foreach (['(new Flag()) && true', 'false || (new Flag())'] as $expression) {
        rejects([source('class Flag { public function __construct() {} } function invalid(): bool { return ' . $expression . '; }')],
            'operator', DiagnosticCode::UnsupportedSemantics);
    }
    rejects([source('function effect(): bool { return true; } function invalid(bool $flag): array { return [$flag && effect()]; }')],
        'list', DiagnosticCode::UnsupportedSemantics);
    $ternaries = $compiler->compile([source(<<<'SOURCE'
function selected(bool $first, bool $second): int {
    return ($first ? 1 : (($first ?: $second) ? 2 : 3)) + 4;
}
function defaultValue(bool $first, bool $second): bool {
    return $first ?: $second ?: false;
}
SOURCE, 'ternary.php')]);
    check(substr_count($serializer->serialize($ternaries), '"node": "ConditionalValue"') === 5,
        'Ternary values preserve nested branches and join integer bounds.');
    foreach (['true ? 2 : "3"', 'true ?: "x"'] as $expression) {
        rejects([source('function invalid(): int { return ' . $expression . '; }')],
            'operator', DiagnosticCode::UnsupportedSemantics);
    }
    rejects([source('function effect(): int { return 1; } function invalid(bool $flag): array { return [$flag ? effect() : 2]; }')],
        'list', DiagnosticCode::UnsupportedSemantics);
    foreach (['$flag ? true : $flag ? false : true', '$flag ? true : $flag ?: false', '$flag ?: $flag ? false : true'] as $expression) {
        rejects([source('function ambiguous(bool $flag): bool { return ' . $expression . '; }')],
            'operator', DiagnosticCode::UnsupportedSyntax);
    }
    $program = $compiler->compile([$b, $a]);
    $ir = $serializer->serialize($program);
    expectNodes($ir, ['Import', 'ObjectCreate', 'MethodCall', 'FunctionCall', 'Jump', 'StoreLocal']);
    check($ir === $serializer->serialize($compiler->compile([$a, $b])), 'IR serialization ignores selection order');
    $ops = $program->modules[0]->declarations[0]->blocks[0]->operations;
    check($ops[0]->value->class === 'Different\Label' && $ops[1]->value->target === 'Different\compute'
        && $program->modules[0]->declarations[0]->blocks[0]->terminator->value->target === 'Different\Label::read',
        'Class/function aliases and case-insensitive method dispatch keep canonical targets');

    $native = $compiler->compileFiles($root, ['tests/compatibility/semantic-source.php']);
    $nativeJson = $serializer->serialize($native);
    expectNodes($nativeJson, ['ListValue', 'ListRead', 'FunctionCall', 'Binary', 'Literal']);
    check(str_contains($nativeJson, '"value": -9223372036854775807') && str_contains($nativeJson, '"base64": "AP8="'),
        'Signed integers and arbitrary bytes are preserved by serialization');
    $values = $native->modules[0]->declarations[0];
    $ret = $values->blocks[3]->terminator->value;
    check($ret instanceof IR\ListValue && count($ret->items) === 12 && $ret->items[7]->operator === IR\Operator::Identical
        && $ret->items[9] instanceof IR\BooleanNot && $ret->items[9]->operand->type === IR\ValueType::Bool
        && $ret->items[10] instanceof IR\Binary && $ret->items[10]->left instanceof IR\Binary
        && $ret->items[10]->right instanceof IR\Literal && $ret->items[10]->right->value === false,
        'IR models the ordered list, boolean negation and strict identity from negative identity');
    $ignored = $values->blocks[3]->operations[3]->value;
    check($ignored instanceof IR\FunctionCall && $ignored->type === IR\ValueType::Null,
        'A void call yields PHP null at the expression site');

    $explicitWp = source(<<<'SOURCE'
use function \do_action as dispatch;
function ok(string $v): void { dispatch('spp_poc_labels_refreshed', $v); }
SOURCE);
    check(str_contains($serializer->serialize($pocCompiler->compile([$explicitWp])), '"capability": "do_action"'),
        'An explicit function alias can bind an authorized native import');
    $filter = source(<<<'SOURCE'
function filter(string $prefix): void {
    \add_filter('gettext_spp-poc', static function (string $value, string $original) use ($prefix): string {
        return $prefix . $value;
    }, 10, 2);
}
SOURCE);
    $filterRoutine = $pocCompiler->compile([$filter])->modules[0]->declarations[0];
    check(IR\CallbackShape::of($filterRoutine->closures[0]->parameters, $filterRoutine->closures[0]->returnType)
        === IR\CallbackShape::Filter, 'A directly passed static filter closure keeps its capture and wrapper signature');

    $negative = [
        ['outside-profile', "echo 'top';", DiagnosticCode::UnsupportedSyntax],
        ['function', 'function f(): int { return missing(); }', DiagnosticCode::UnsupportedSemantics],
        ['namespace', 'use function Outer\test as pick; use function Outer\other as PICK; function f(): void {}', DiagnosticCode::Declaration],
        ['function', 'function f(): int { return F(); }', DiagnosticCode::UnsupportedSemantics],
        ['type', 'function f(int $a = 1): int { return $a; }', DiagnosticCode::UnsupportedSyntax],
        ['type', 'function f(int $a, string $a): void {}', DiagnosticCode::Declaration],
        ['type', 'function f(int $a): int { return $a; } function g(): int { return f("1"); }', DiagnosticCode::UnsupportedSemantics],
        ['function', 'function f(int $a): int { return $a; } function g(): int { return f(a: 1); }', DiagnosticCode::UnsupportedSyntax],
        ['function', 'function f(): int { return 1; } function g(): int { return f(1); }', DiagnosticCode::UnsupportedSemantics],
        ['operator', 'function f(): int { return 9223372036854775807 + 1; }', DiagnosticCode::UnsupportedSemantics],
        ['operator', 'function f(int $v): int { return $v * 2; }', DiagnosticCode::UnsupportedSemantics],
        ['operator', 'class Flag { public function __construct() {} } function f(): bool { return !(new Flag()); }', DiagnosticCode::UnsupportedSemantics],
        ['operator', 'function a(): bool { return true; } function b(): bool { return !a() !== false; }', DiagnosticCode::UnsupportedSemantics],
        ['operator', 'function f(): int { return 1; } function g(): int { return f() + f(); }', DiagnosticCode::UnsupportedSemantics],
        ['literal.scalar', 'function f(): int { return 0o10; }', DiagnosticCode::UnsupportedSyntax],
        ['other-literal', 'function f(): void { 2.1; }', DiagnosticCode::UnsupportedSyntax],
        ['constant', 'function f(): void { SOME_CONSTANT; }', DiagnosticCode::UnsupportedSemantics],
        ['flow', 'class Flag { public function __construct() {} } function f(): void { if (new Flag()) {} }', DiagnosticCode::UnsupportedSemantics],
        ['flow', 'function f(bool $flag): int { if ($flag) { return 1; } }', DiagnosticCode::UnsupportedSemantics],
        ['local', 'function f(bool $a): int { if ($a) { $b = 1; } return $b; }', DiagnosticCode::UnsupportedSemantics],
        ['local', 'function f(bool $a): int { if ($a) { $b = 1; } else { $b = false; } return $b; }', DiagnosticCode::UnsupportedSemantics],
        ['local', 'function f(): int { return $x = 1; }', DiagnosticCode::UnsupportedSyntax],
        ['local', 'function f(): void { $_GET; }', DiagnosticCode::UnsupportedSemantics],
        ['list', 'function f(): array { return ["1" => "a"]; }', DiagnosticCode::UnsupportedSyntax],
        ['list', 'function f(): array { return [...[1]]; }', DiagnosticCode::UnsupportedSyntax],
        ['list', 'function f(array $x): int { return $x[0]; }', DiagnosticCode::UnsupportedSemantics],
        ['list', 'function f(): int { $x = [1]; return $x[-1]; }', DiagnosticCode::UnsupportedSemantics],
        ['constructor', 'class A {}', DiagnosticCode::UnsupportedSemantics],
        ['class', 'abstract class A { public function __construct() {} }', DiagnosticCode::UnsupportedSyntax],
        ['class-constant', 'class A { private const HIDDEN = 1; public function __construct() {} }', DiagnosticCode::UnsupportedSyntax],
        ['class-constant', 'class A { public const BAD = 1 + 2; public function __construct() {} }', DiagnosticCode::UnsupportedSemantics],
        ['class-constant', 'class A { const COUNT = 1; public function __construct() {} } function f(): int { return A::count; }', DiagnosticCode::UnsupportedSemantics],
        ['class-constant', 'function f(): int { return ForeignType::COUNT; }', DiagnosticCode::UnsupportedSemantics],
        ['interface', 'interface A {}', DiagnosticCode::UnsupportedSyntax],
        ['trait', 'final class A { use Something { Something::x as y; } public function __construct() {} }', DiagnosticCode::UnsupportedSyntax],
        ['inheritance', 'final class A extends B { public function __construct() {} }', DiagnosticCode::UnsupportedSyntax],
        ['method', 'final class A { public function __construct() {} private function f(): void {} }', DiagnosticCode::UnsupportedSyntax],
        ['magic-method', 'final class A { public function __construct() {} public function __destruct() {} }', DiagnosticCode::UnsupportedSemantics],
        ['constructor', 'final class A { private string $p; public function __construct(bool $a) { if ($a) { $this->p = ""; } } }', DiagnosticCode::UnsupportedSemantics],
        ['constructor', 'function f(): void {} final class A { public function __construct() { f(); } }', DiagnosticCode::UnsupportedSemantics],
        ['property', 'final class A { private string $p; public function __construct() { $this->p; $this->p = ""; } }', DiagnosticCode::UnsupportedSemantics],
        ['property', 'final class A { private string $p = ""; public function __construct() {} }', DiagnosticCode::UnsupportedSyntax],
        ['dynamic-property', 'final class A { public function __construct() { $this->typo = ""; } }', DiagnosticCode::UnsupportedSemantics],
        ['static-member', 'final class A { public function __construct() {} public static function f(): void {} }', DiagnosticCode::UnsupportedSyntax],
        ['closure', 'final class A { private \Closure $cb; public function __construct(int $v) { $this->cb = static function () use ($v): void {}; } }', DiagnosticCode::UnsupportedSemantics],
        ['closure', 'final class A { private \Closure $cb; public function __construct(string $v, bool $f) { if ($f) { $this->cb = static function () use ($v): void {}; } else { $this->cb = static function (string $a, string $b) use ($v): string { return $v; }; } } }', DiagnosticCode::UnsupportedSemantics],
        ['exception', 'function f(): void { throw new \InvalidArgumentException("x"); }', DiagnosticCode::UnsupportedSemantics],
        ['exception-region', 'function f(): void { try {} finally {} }', DiagnosticCode::UnsupportedSyntax],
        ['compound-type', 'function f(?string $v): void {}', DiagnosticCode::UnsupportedSyntax],
        ['compound-type', 'function f(int|string $v): void {}', DiagnosticCode::UnsupportedSyntax],
        ['loop', 'function f(): void { while (false) {} }', DiagnosticCode::UnsupportedSyntax],
        ['selection', 'function f(): void { match (true) {true => false}; }', DiagnosticCode::UnsupportedSyntax],
        ['selection', 'function f(): void { switch (true) {case false: break;} }', DiagnosticCode::UnsupportedSyntax],
        ['arrow', 'function f(): void { fn(): bool => true; }', DiagnosticCode::UnsupportedSyntax],
        ['reference', 'function f(string &$arg): void {}', DiagnosticCode::UnsupportedSyntax],
        ['reference', 'function f(): void { $a = 1; $b =& $a; }', DiagnosticCode::UnsupportedSyntax],
        ['reference', 'function f(string $v): void { static function () use (&$v): void {}; }', DiagnosticCode::UnsupportedSyntax],
        ['anonymous-class', 'function f(): void { new class {}; }', DiagnosticCode::UnsupportedSyntax],
        ['generator', 'function f(): void { yield 1; }', DiagnosticCode::UnsupportedSyntax],
        ['attribute', '#[Example] function f(): void {}', DiagnosticCode::UnsupportedSyntax],
        ['reflection', 'function f(): void { new \ReflectionFunction("x"); }', DiagnosticCode::UnsupportedSemantics],
        ['dynamic-call', 'function f(string $f): void { $f(); }', DiagnosticCode::UnsupportedSyntax],
        ['dynamic-call', 'function f(): void { \strlen(...); }', DiagnosticCode::UnsupportedSyntax],
        ['dynamic-variable', 'function f(string $f): void { $$f; }', DiagnosticCode::UnsupportedSyntax],
        ['outside-profile', 'function f(): int { return 1 / 2; }', DiagnosticCode::UnsupportedSyntax],
    ];
    foreach ($negative as [$feature, $body, $code]) {
        rejects([source($body)], $feature, $code);
    }
    rejects([source('function f(): void { do_action("spp_poc_labels_refreshed", "x"); }')], 'function', null, $pocCompiler);
    rejects([source('function f(): void { \do_action("wrong-hook", "x"); }')], 'native-import', null, $pocCompiler);
    rejects([source('function f(): void { \add_action("spp_poc_refresh_labels", "wrong", 1, 0); }')], 'callback', null, $pocCompiler);
    rejects([source('final class A { public function __construct(string $v) { throw new \InvalidArgumentException("The label prefix must be non-empty."); } } function f(): void { new A(""); }')], 'exception', null, $pocCompiler);
    $pocContents = file_get_contents($root . '/' . $pocPath);
    rejects([new SourceFile($pocPath, str_replace("'decorate'", "'DECORATE'", $pocContents))], 'callback', null, $pocCompiler);
    rejects([new SourceFile($pocPath, str_replace('10, 2', '10, 1', $pocContents))], 'callback', null, $pocCompiler);
    rejects([new SourceFile($pocPath, str_replace('$this->prefix .', '$this->Prefix .', $pocContents))], 'dynamic-property', null, $pocCompiler);

    $errors = rejects([source(<<<'SOURCE'
function bad(): void {
    if (false) { while (false) {} }
    return;
    eval('throw new Exception;');
    include 'untrusted.php';
}
SOURCE)], 'loop', DiagnosticCode::UnsupportedSyntax);
    check(count($errors) >= 3 && in_array('source-execution', array_column($errors, 'featureId'), true),
        'Recursive analysis reports independent failures in false and unreachable branches');
    rejects([source('function f(): void {}', 'a.php'), source('function F(): void {}', 'b.php')],
        'function', DiagnosticCode::Declaration);
    rejects([new SourceFile('larger.php', str_repeat('X', 262_145))], 'source', DiagnosticCode::Limit);
    try {
        $compiler->compileFiles($root, ['../composer.json']);
        throw new RuntimeException('Source loader should reject path traversal.');
    } catch (CompilationException $failure) {
        check($failure->diagnostics[0]->code === DiagnosticCode::Source, 'Source loader rejects a noncanonical path');
    }

    $result = $compiler->compile([source('function f(): bool { return true; }')]);
    $routine = $result->modules[0]->declarations[0];
    $loc = $routine->location;
    invalidIr(simpleIr(new IR\Routine($loc, 'Test\f', IR\RoutineKind::Function, null, [], [], IR\ValueType::Bool, [],
        [new IR\Block($loc, 0, [], new IR\Jump($loc, 0))], [])), 'later block');
    invalidIr(simpleIr(new IR\Routine($loc, 'Test\f', IR\RoutineKind::Function, null, [], [], IR\ValueType::Bool, ['x'],
        [new IR\Block($loc, 0, [], new IR\ReturnValue($loc, new IR\LocalRead($loc, IR\ValueType::Bool, 0)))], [])),
        'Expression type or value proof');
    invalidIr(simpleIr(new IR\Routine($loc, 'Test\f', IR\RoutineKind::Function, null, [], [], IR\ValueType::Bool, [],
        [new IR\Block($loc, 0, [], new IR\ReturnValue($loc, new IR\FunctionCall($loc, IR\ValueType::Bool, 'Test\missing', [])))], [])),
        'protected call target');
    invalidIr(simpleIr(new IR\Routine($loc, 'Test\f', IR\RoutineKind::Function, null, [], [], IR\ValueType::Bool, [],
        [new IR\Block($loc, 0, [], new IR\ReturnValue($loc, new IR\Literal($loc, 3)))], [])), 'Return type');

    printf("PASS: %d Phase 1 compiler checks on PHP %s with PHP-Parser %s\n",
        $checks, PHP_VERSION, InstalledVersions::getPrettyVersion('nikic/php-parser'));
} catch (CompilationException $failure) {
    foreach ($failure->diagnostics as $diagnostic) {
        fprintf(STDERR, "%s %s:%d:%d [%s] %s\n", $diagnostic->code->value, $diagnostic->location->file,
            $diagnostic->location->startLine, $diagnostic->location->startColumn, $diagnostic->featureId, $diagnostic->message);
    }
    exit(1);
} catch (RuntimeException $failure) {
    fwrite(STDERR, $failure->getMessage() . "\n");
    exit(1);
}
