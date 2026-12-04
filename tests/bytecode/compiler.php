<?php
declare(strict_types=1);

use Spp\Compiler\Bytecode\Artifact;
use Spp\Compiler\Bytecode\ArtifactDirectory;
use Spp\Compiler\Bytecode\Disassembler;
use Spp\Compiler\Bytecode\Generator;
use Spp\Compiler\CompilationException;
use Spp\Compiler\Compiler;
use Spp\Compiler\DiagnosticCode;
use Spp\Compiler\NativePolicy;
use Spp\Compiler\Source\SourceFile;
use Spp\Format\InvalidBytecode;
use Spp\Format\ModuleCodec;
use Spp\Format\Opcode;
use Spp\Format\Verifier;

$root = dirname(__DIR__, 2);
require $root . '/Libs/vendor/autoload.php';

function check(bool $value, string $message): void
{
    if (!$value) {
        throw new RuntimeException($message);
    }
}

/** @return list<string> */
function mnemonics(Artifact $artifact, int $routine): array
{
    $module = ModuleCodec::decode($artifact->sections);
    $function = $module->functions[$routine];
    $instructions = Opcode::decode(substr($module->code, $function->offset, $function->length));
    return array_values(array_map(static fn ($instruction): string => Opcode::definition($instruction->opcode)[0], $instructions));
}

try {
    $plainCompiler = new Compiler();
    $plainGenerator = new Generator();
    $pocPolicy = NativePolicy::wordPressReference();
    $fixtureCompiler = new Compiler($pocPolicy);
    $fixtureGenerator = new Generator($pocPolicy);
    $poc = $fixtureGenerator->generate($fixtureCompiler->compileFiles($root, ['packages/test-fixtures/wordpress/LabelFilter.php']));
    $native = $plainGenerator->generate($plainCompiler->compileFiles($root, ['tests/compatibility/semantic-source.php']));
    $weakSource = new SourceFile('weak.php', "<?php\nnamespace Weak;\nfunction value(int \$input): int { return \$input; }\n");
    $weak = $plainGenerator->generate($plainCompiler->compile([$weakSource]));
    $weakModule = ModuleCodec::decode($weak->sections);
    check($weakModule->functions[0]->isWeak()
        && $weakModule->functions[0]->flags === \Spp\Format\FunctionDescriptor::WEAK,
        'Weak typing mode must be recorded in the function descriptor flags.');
    $disassembler = new Disassembler();
    check($disassembler->render($poc, $pocPolicy->bytecodePolicy()) === file_get_contents(__DIR__ . '/golden/wordpress.txt'),
        'WordPress disassembly differs from the checked golden file.');
    $verified = (new Verifier())->verify($poc->sections, $pocPolicy->bytecodePolicy());
    check(!$verified->module->functions[0]->isWeak()
        && $verified->module->functions[0]->baseFlags() === \Spp\Format\FunctionDescriptor::CONSTRUCTOR,
        'Strict constructors keep their kind without the weak flag.');
    check($verified->module->imports === [1, 2, 3, 4, 5, 6], 'Expected all six native capability IDs in sorted order.');
    check(count($verified->module->functions) === 5 && $verified->module->classes[0]->constructor === 0
        && $verified->module->classes[0]->properties[1]->callback === 1, 'Descriptor indexes and callback shape differ.');
    check(mnemonics($poc, 0) === ['LOCAL_GET', 'CONST', 'IDENTICAL', 'JUMP_IF_FALSE', 'THROW',
        'JUMP', 'LOCAL_GET', 'LOCAL_GET', 'PROPERTY_SET', 'LOCAL_GET', 'LOCAL_GET', 'CLOSURE_CREATE', 'PROPERTY_SET', 'RETURN'],
        'Constructor bytecode differs from the native initialization and throw contract.');
    check(mnemonics($poc, 3) === ['CONST', 'LOCAL_GET', 'METHOD_CALLBACK', 'CONST', 'NATIVE_CALL', 'POP',
        'CONST', 'LOCAL_GET', 'PROPERTY_GET', 'CONST', 'NATIVE_CALL', 'POP', 'RETURN'],
        'Callback removal must bind the method and closure identities before dispatch.');
    check(str_contains($disassembler->render($native), 'string hex(00ff)')
        && str_contains($disassembler->render($native), 'ARRAY_GET 1'), 'Binary strings and known list offsets must survive emission.');
    $nativeOps = mnemonics($native, 0);
    foreach (['ADD', 'SUB', 'MUL', 'CONCAT', 'IDENTICAL', 'ARRAY_NEW', 'ARRAY_GET', 'FUNCTION_CALL', 'LOCAL_SET', 'JUMP'] as $op) {
        check(in_array($op, $nativeOps, true), 'Expected ' . $op . ' in the semantic fixture.');
    }
    $list = array_search('ARRAY_GET', $nativeOps, true);
    check(array_slice($nativeOps, $list - 3, 4) === ['LOCAL_GET', 'LOCAL_GET', 'POP', 'ARRAY_GET'],
        'List offset evaluation and discard must precede the immediate read.');

    $functions = new SourceFile('a.php', <<<'SOURCE'
<?php
declare(strict_types=1);
namespace Fixture;
use Another\Example as C;
function construct(): string { $x = new C('first'); return $x->read('second'); }
function constants(): array { return [0, false, "0", null, 0]; }
SOURCE);
    $classes = new SourceFile('b.php', <<<'SOURCE'
<?php
declare(strict_types=1);
namespace Another;
final class Example {
    private string $label;
    public function __construct(string $label) { $this->label = $label; }
    public function read(string $suffix): string { return $this->label . $suffix; }
}
SOURCE);
    $objects = $plainGenerator->generate($plainCompiler->compile([$classes, $functions]));
    $repeat = $plainGenerator->generate($plainCompiler->compile([$functions, $classes]));
    check($objects->sections === $repeat->sections && $disassembler->render($objects) === $disassembler->render($repeat),
        'Reordering selected source paths must preserve bytes and disassembly.');
    check(ModuleCodec::decode($objects->sections)->constants === ['first', 'second', 0, false, '0', null],
        'Type-exact constant deduplication or first-use ordering failed.');
    check(mnemonics($objects, 0) === ['CONST', 'OBJECT_NEW', 'LOCAL_SET', 'LOCAL_GET', 'CONST', 'METHOD_CALL', 'RETURN'],
        'Object construction and method arguments must follow source order.');
    check(mnemonics($objects, 3) === ['LOCAL_GET', 'PROPERTY_GET', 'LOCAL_GET', 'CONCAT', 'RETURN'],
        'Private property lookup must precede concatenation.');

    $artifactDirectory = new ArtifactDirectory();
    $base = $argv[1] ?? sys_get_temp_dir() . '/spp-bytecode-' . bin2hex(random_bytes(8));
    if (!@mkdir($base, 0700)) {
        throw new RuntimeException('Could not create the test artifact directory.');
    }
    $directory = $base . '/wordPress';
    $artifactDirectory->write($directory, $poc);
    $artifactDirectory->write($base . '/semantic', $native);
    $artifactDirectory->write($base . '/objects', $objects);
    try {
        check($disassembler->render($artifactDirectory->read($directory), $pocPolicy->bytecodePolicy())
            === $disassembler->render($poc, $pocPolicy->bytecodePolicy()), 'Private source map did not round trip.');
        $tampered = $poc->sections;
        $func = $verified->module->functions[0];
        $firstThrow = array_values(array_filter($verified->instructions[0], static fn ($i): bool => $i->opcode === Opcode::THROW_))[0];
        $tampered['CODE'] = substr_replace($tampered['CODE'], "\x00\x00", $func->offset + $firstThrow->offset + 3, 2);
        try {
            (new Verifier())->verify($tampered, $pocPolicy->bytecodePolicy());
            throw new RuntimeException('Expected a rejected exception message.');
        } catch (InvalidBytecode $failure) {
            check(str_contains($failure->getMessage(), 'unapproved message'), 'Tampered throw should report its policy failure.');
            check($failure->functionIndex === 0 && $failure->instructionOffset === $firstThrow->offset, 'Verify error lost its instruction coordinate.');
        }
        try {
            $plainGenerator->generate($plainCompiler->compile([new SourceFile('empty.php', '<?php declare(strict_types=1); namespace EmptyModule;')]));
            throw new RuntimeException('An empty executable module should fail.');
        } catch (CompilationException $failure) {
            check($failure->diagnostics[0]->code === DiagnosticCode::Bytecode, 'Expected an actionable code-generation diagnostic.');
        }
    } finally {
        if (!isset($argv[1])) {
            foreach ([$directory, $base . '/semantic', $base . '/objects'] as $path) {
                foreach (glob($path . '/*') ?: [] as $file) {
                    unlink($file);
                }
                rmdir($path);
            }
            rmdir($base);
        }
    }
    printf("PASS: deterministic generation, section descriptors, source map, and golden disassembly on PHP %s\n", PHP_VERSION);
} catch (RuntimeException $failure) {
    fwrite(STDERR, $failure->getMessage() . "\n");
    exit(1);
}
