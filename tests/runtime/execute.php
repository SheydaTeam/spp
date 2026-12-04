<?php
declare(strict_types=1);

use Sheyda\Spp\Fixture\LabelFilter;
use Spp\Format\ImportPolicy;
use Spp\Format\Spb\Limits;
use Spp\Runtime\CallbackHandle;
use Spp\Runtime\ExecutionLimits;
use Spp\Runtime\InstanceHandle;
use Spp\Runtime\ModuleConfig;
use Spp\Runtime\Runtime;
use Spp\Runtime\RuntimeError;
use Spp\Runtime\VM\Frame;
use Spp\Fixture\PhaseFour\LocalLabel;

$root = dirname(__DIR__, 2);
require $root . '/packages/runtime/autoload.php';
require $root . '/tests/package/fixtures.php';
require $root . '/tests/compatibility/semantic-source.php';
require __DIR__ . '/native-source.php';
require __DIR__ . '/weak-source.php';
require __DIR__ . '/hooks.php';
require $root . '/packages/test-fixtures/wordpress/LabelFilter.php';

const CORE = 'Spp\Fixture\PhaseFour\\';
const WEAK = 'Spp\Fixture\Weak\\';
const POC = 'Sheyda\Spp\Fixture\LabelFilter';
const FILTER = 'gettext_spp-poc';
const ACTION = 'spp_poc_refresh_labels';

function check(bool $result, string $message): void
{
    if (!$result) {
        throw new RuntimeException($message);
    }
}

function failure(string $code, callable $operation): RuntimeError
{
    try {
        $operation();
    } catch (RuntimeError $error) {
        check($error->errorCode() === $code, 'Expected ' . $code . ', got ' . $error->errorCode());
        return $error;
    }
    throw new RuntimeException('Expected failure ' . $code);
}

function declared(callable $call): string
{
    try {
        $call();
    } catch (InvalidArgumentException $error) {
        return $error->getMessage();
    }
    throw new RuntimeException('Expected approved constructor exception.');
}

function config(string $path, bool $poc = false, ?string $digest = null): ModuleConfig
{
    $keys = testContext()->keys();
    if ($poc) {
        return new ModuleConfig($path, $keys, [], [POC => ['register', 'unregister', 'decorate']], new ImportPolicy([
            'add_filter' => [FILTER], 'remove_filter' => [FILTER],
            'add_action' => [ACTION], 'remove_action' => [ACTION],
            'do_action' => ['spp_poc_labels_refreshed'],
        ], ['The label prefix must be non-empty.']), $digest, true);
    }
    return match ($path) {
        'weak-native.spb' => new ModuleConfig($path, $keys, ['Spp\Fixture\WeakNative\dispatch'], [],
            new ImportPolicy(['do_action' => ['spp_poc_labels_refreshed']], [])),
        'golden.spb' => new ModuleConfig($path, $keys, ['Fixture\run']),
        'dup.spb' => new ModuleConfig($path, $keys, ['Fixture\duplicate']),
        'core.spb' => new ModuleConfig($path, $keys, [CORE . 'semantics', CORE . 'concat', CORE . 'first', CORE . 'createLabel', CORE . 'callWeak', CORE . 'shortCircuit', CORE . 'ternary',
            CORE . 'classConstants', CORE . 'truthiness',
            WEAK . 'coerceArg', WEAK . 'coerceReturn', WEAK . 'coerceBool', WEAK . 'coerceBoolReturn',
            WEAK . 'coerceText', WEAK . 'coerceTextReturn', WEAK . 'crossFile', WEAK . 'badInt', WEAK . 'bindInt', WEAK . 'returnInt'],
            [CORE . 'LocalLabel' => ['printLabel', 'replace'], WEAK . 'WeakLabel' => ['value']], null, $digest, true),
        default => new ModuleConfig($path, $keys, ['Fixture\duplicate']),
    };
}

function coreRuntime(string $dir, array $limits = []): Runtime
{
    return new Runtime($dir, ['core' => config('core.spb'), 'one' => config('golden.spb'), 'dup' => config('dup.spb')],
        null, new ExecutionLimits($limits));
}

/** The same observer sequence is used for the native and protected reference classes. */
function hookScenario(FixtureHooks $hooks, callable $create, callable $register, callable $remove): array
{
    $first = $create('Retail: ');
    $second = $create('Staff: ');
    $register($first);
    $register($first);
    $register($second);
    $out = [
        $hooks->count(FILTER), $hooks->count(ACTION),
        $hooks->filter(FILTER, 'Stock', 'Inventory'),
        $hooks->filter(FILTER, 'Other', 'Different'),
        $hooks->filter(FILTER, 7, 'Inventory'),
    ];
    $hooks->action(ACTION, 'ignored');
    $out[] = $hooks->observed;
    $remove($first);
    $out[] = $hooks->filter(FILTER, 'Stock', 'Inventory');
    $hooks->action(ACTION);
    $out[] = $hooks->observed;
    $remove($second);
    $out[] = [$hooks->count(FILTER), $hooks->count(ACTION)];
    return $out;
}

$dir = $argv[1] ?? '';
if (!is_dir($dir)) {
    fwrite(STDERR, "Usage: php tests/runtime/execute.php <signed-fixtures-directory>\n");
    exit(2);
}

try {
    if (($argv[2] ?? '') === '--no-native') {
        check(!function_exists('sodium_crypto_sign_verify_detached') && !function_exists('openssl_verify'),
            'Native cryptographic verification facilities must be disabled.');
    }
    $runtime = coreRuntime($dir);
    check($runtime->load('core') === $runtime->load('core'), 'Repeated loads must be idempotent.');
    $weakHooks = new FixtureHooks();
    $weakNative = new Runtime($dir, ['weak-native' => config('weak-native.spb')], $weakHooks);
    $weakNative->invoke('weak-native', 'Spp\Fixture\WeakNative\dispatch', ['7']);
    check($weakHooks->observed === ['7'], 'WordPress dispatch receives its string payload unchanged from weak code.');
    $weakNative->close();
    foreach ([true, false] as $flag) {
        check($runtime->invoke('core', CORE . 'semantics', [$flag]) === \Spp\Fixture\PhaseFour\semantics($flag),
            'Closed lists, strict identity, arithmetic, branches, or null return diverged.');
    }
    foreach (range(0, 7) as $mask) {
        $arguments = [(bool) ($mask & 1), (bool) ($mask & 2), (bool) ($mask & 4)];
        check($runtime->invoke('core', CORE . 'shortCircuit', $arguments) === \Spp\Fixture\PhaseFour\shortCircuit(...$arguments),
            'Short-circuit operand evaluation order and trace must match native PHP.');
    }
    foreach (range(0, 3) as $mask) {
        $arguments = [(bool) ($mask & 1), (bool) ($mask & 2)];
        check($runtime->invoke('core', CORE . 'ternary', $arguments) === \Spp\Fixture\PhaseFour\ternary(...$arguments),
            'Ternary results and traces of selected arms must match native PHP.');
    }
    foreach ([['', 0, false], ['0', 0, false], ['00', 0, false], [' ', -1, false], ["\x00", 1, true], ['text', 0, true]] as $arguments) {
        check($runtime->invoke('core', CORE . 'truthiness', $arguments) === \Spp\Fixture\PhaseFour\truthiness(...$arguments),
            'PHP truthiness, branch selection, and operand evaluation traces must match native execution.');
    }
    check($runtime->invoke('core', CORE . 'concat', ["a\x00", "\xffb"]) === \Spp\Fixture\PhaseFour\concat("a\x00", "\xffb"),
        'Concatenation must preserve binary bytes.');
    check($runtime->invoke('core', CORE . 'first', ['body']) === \Spp\Fixture\PhaseFour\first('body'), 'Nested protected calls differ.');
    check($runtime->invoke('core', strtoupper(CORE . 'first'), ['body']) === 'body', 'ASCII symbol folding differs.');
    check($runtime->invoke('core', CORE . 'createLabel', ['A:', 'B']) === \Spp\Fixture\PhaseFour\createLabel('A:', 'B'),
        'Internal object construction and dispatch differ.');
    check($runtime->invoke('core', CORE . 'classConstants') === \Spp\Fixture\PhaseFour\classConstants(),
        'A static class name and a public literal class constant must preserve native values.');
    check($runtime->invoke('one', 'Fixture\run') === null && $runtime->invoke('dup', 'Fixture\duplicate') === true,
        'Bare return or DUP/POP differs.');
    $a = $runtime->construct('core', CORE . 'LocalLabel', ['A:']);
    $b = $runtime->construct('core', CORE . 'LocalLabel', ['B:']);
    $nativeLabel = new LocalLabel('A:');
    $nativeLabel->replace('Changed:');
    check($a !== $b && $runtime->invokeMethod($a, 'replace', ['Changed:']) === null
        && $runtime->invokeMethod($a, 'printLabel', ['x']) === $nativeLabel->printLabel('x')
        && $runtime->invokeMethod($b, 'printLabel', ['x']) === 'B:x', 'Private state or instance identity differs.');
    foreach (['coerceArg', 'coerceReturn', 'coerceBool', 'coerceBoolReturn', 'coerceText', 'coerceTextReturn', 'crossFile'] as $name) {
        $symbol = WEAK . $name;
        check($runtime->invoke('core', $symbol) === $symbol(), 'Weak scalar call or return diverged for ' . $name);
    }
    check($runtime->invoke('core', CORE . 'callWeak', [7]) === \Spp\Fixture\PhaseFour\callWeak(7),
        'A strict caller can pass an exact type to a weak callee across files.');
    foreach ([WEAK . 'bindInt', WEAK . 'returnInt'] as $symbol) {
        foreach (['  +012 ', '1e2', '0.0', (string) PHP_INT_MIN, (string) PHP_INT_MAX, '', '9e100', '9223372036854775808'] as $value) {
            try {
                $expected = $symbol($value);
            } catch (TypeError) {
                failure(RuntimeError::TYPE, static fn () => $runtime->invoke('core', $symbol, [$value]));
                continue;
            }
            check($runtime->invoke('core', $symbol, [$value]) === $expected,
                'Weak integer binding at a numeric-string boundary diverged from native PHP.');
        }
    }
    $weakLabel = $runtime->construct('core', WEAK . 'WeakLabel');
    check($runtime->invokeMethod($weakLabel, 'value') === '7', 'Weak typed-property stores must coerce.');
    failure(RuntimeError::TYPE, static fn () => $runtime->invoke('core', WEAK . 'badInt'));
    failure(RuntimeError::ENTRY, static fn () => $runtime->invoke('core', CORE . 'second', ['x']));
    failure(RuntimeError::ENTRY, static fn () => $runtime->invokeMethod($a, '__construct', ['bad']));
    failure(RuntimeError::ENTRY, static fn () => coreRuntime($dir)->invokeMethod($a, 'printLabel', ['x']));
    failure(RuntimeError::ENTRY, static fn () => $runtime->invokeMethod(new InstanceHandle(), 'printLabel', ['x']));
    failure(RuntimeError::ENTRY, static fn () => $runtime->invokeCallback(new CallbackHandle()));
    foreach ([[1, 'x'], [1.0, 'x'], [null, 'x'], [['x'], 'y'], ['x'], ['left' => 'x', 'right' => 'y']] as $args) {
        failure(RuntimeError::TYPE, static fn () => $runtime->invoke('core', CORE . 'concat', $args));
    }

    foreach ([
        [['steps' => 1], 'concat', ['a', 'b']],
        [['frames' => 2], 'first', ['a']],
        [['stack' => 1], 'concat', ['a', 'b']],
        [['stringBytes' => 3], 'concat', ['aa', 'bb']],
        [['valueBytes' => 3], 'concat', ['aa', 'bb']],
        [['listLength' => 1], 'semantics', [true]],
        [['listDepth' => 1], 'semantics', [true]],
        [['allocations' => 1], 'semantics', [true]],
    ] as [$caps, $entry, $args]) {
        $bounded = coreRuntime($dir, $caps);
        $limit = failure(RuntimeError::LIMIT, static fn () => $bounded->invoke('core', CORE . $entry, $args));
        check($limit->details()['productId'] === TEST_PRODUCT, 'Limits must carry authenticated metadata.');
        check($bounded->invoke('one', 'Fixture\run') === null, 'A new root must receive a fresh budget.');
    }
    $atOffset = failure(RuntimeError::LIMIT, static fn () => coreRuntime($dir, ['stack' => 1])->invoke('core', CORE . 'concat', ['x', 'y']));
    check(isset($atOffset->details()['instructionOffset'], $atOffset->details()['functionIndex']), 'Opt-in coordinate missing.');
    $private = failure(RuntimeError::LIMIT, static fn () => coreRuntime($dir, ['stack' => 1])->invoke('dup', 'Fixture\duplicate'));
    check(!isset($private->details()['instructionOffset']), 'Instruction offsets require opt-in.');
    foreach (['retainedInstructions', 'retainedStringBytes'] as $cap) {
        failure(RuntimeError::LIMIT, static fn () => coreRuntime($dir, [$cap => 1])->load('core'));
    }
    $bounded = coreRuntime($dir, ['modules' => 1, 'instances' => 1]);
    $only = $bounded->construct('core', CORE . 'LocalLabel', ['only']);
    failure(RuntimeError::LIMIT, static fn () => $bounded->construct('core', CORE . 'LocalLabel', ['extra']));
    failure(RuntimeError::LIMIT, static fn () => $bounded->load('one'));
    unset($only);
    check($bounded->construct('core', CORE . 'LocalLabel', ['reused']) instanceof InstanceHandle, 'Released handles must free instance capacity.');
    $frame = new Frame(new \Spp\Format\FunctionDescriptor(0, null, 0, 0, [], [], 1, 0, 1), [],
        new \Spp\Runtime\ExecutionBudget(new ExecutionLimits()));
    failure(RuntimeError::BYTECODE, static fn () => $frame->take(1));
    failure(RuntimeError::BYTECODE, static fn () => $frame->local(0));
    failure(RuntimeError::BYTECODE, static fn () => $frame->store(1, 1));

    $hooks = new FixtureHooks();
    FixtureHooks::$native = $hooks;
    $oracle = hookScenario($hooks, static fn ($prefix) => new LabelFilter($prefix),
        static fn (LabelFilter $item) => $item->register(), static fn (LabelFilter $item) => $item->unregister());
    $expectedThrow = declared(static fn () => new LabelFilter(''));
    $hooks = new FixtureHooks();
    $protected = new Runtime($dir, ['poc' => config('poc.spb', true), 'other' => config('core.spb')], $hooks);
    $hooks->runtime = $protected;
    $actual = hookScenario($hooks, static fn ($prefix) => $protected->construct('poc', POC, [$prefix]),
        static fn ($item) => $protected->invokeMethod($item, 'register'),
        static fn ($item) => $protected->invokeMethod($item, 'unregister'));
    check($oracle === $actual && $actual[0] === 2 && $actual[1] === 2 && $actual[8] === [0, 0], 'Controlled native and protected callback traces differ.');
    check(declared(static fn () => $protected->construct('poc', POC, [''])) === $expectedThrow, 'Approved constructor exception differs.');
    check($hooks->count(FILTER) === 0 && $hooks->count(ACTION) === 0, 'Failed construction leaked hooks.');

    $instance = $protected->construct('poc', POC, ['private:']);
    foreach (['throw', 'type'] as $fault) {
        $hooks->fault = $fault;
        $error = failure(RuntimeError::NATIVE_FAILURE, static fn () => $protected->invokeMethod($instance, 'register'));
        check(!str_contains($error->getMessage(), 'Sensitive native detail'), 'Native error details leaked.');
    }
    $hooks->fault = null;
    $protected->invokeMethod($instance, 'register');
    $reentered = null;
    $hooks->observer = static function () use ($protected, &$reentered): void {
        $reentered = $protected->invoke('other', CORE . 'first', ['seen']);
    };
    $hooks->action(ACTION);
    check($reentered === 'seen', 'Trusted dispatcher could not re-enter another verified module.');
    $protected->invokeMethod($instance, 'unregister');

    $loopHooks = new FixtureHooks();
    $bounded = new Runtime($dir, ['poc' => config('poc.spb', true)], $loopHooks, new ExecutionLimits(['frames' => 2]));
    $loopHooks->runtime = $bounded;
    $registered = $bounded->construct('poc', POC, ['loop']);
    $bounded->invokeMethod($registered, 'register');
    $caught = false;
    $loopHooks->observer = static function () use ($loopHooks, &$caught): void {
        try {
            $loopHooks->action(ACTION);
        } catch (RuntimeError $error) {
            $caught = $error->errorCode() === RuntimeError::LIMIT;
        }
    };
    failure(RuntimeError::LIMIT, static fn () => $loopHooks->action(ACTION));
    check($caught, 'An exhausted re-entry must stay exhausted after the host catches the error.');
    $loopHooks->observer = null;
    $loopHooks->action(ACTION);
    $bounded->invokeMethod($registered, 'unregister');

    $oneCallback = new Runtime($dir, ['poc' => config('poc.spb', true)], $hooks, new ExecutionLimits(['callbacks' => 1]));
    $oneCallback->construct('poc', POC, ['one']);
    $pinned = $oneCallback->construct('poc', POC, ['held']);
    failure(RuntimeError::LIMIT, static fn () => $oneCallback->construct('poc', POC, ['two']));
    failure(RuntimeError::NATIVE_UNAVAILABLE, static fn () => (new Runtime($dir, ['poc' => config('poc.spb', true)]))->load('poc'));

    foreach ([
        'tampered' => 'SPP_SIGNATURE', 'truncated' => 'SPP_FORMAT', 'underflow' => 'SPP_BYTECODE',
        'branch' => 'SPP_BYTECODE', 'index' => 'SPP_BYTECODE', 'unknown' => 'SPP_BYTECODE',
        'recursion' => 'SPP_BYTECODE', 'finally' => 'SPP_BYTECODE',
    ] as $name => $code) {
        $probe = new FixtureHooks();
        $invalid = new Runtime($dir, ['poc' => config($name . '.spb', true)], $probe);
        $error = failure($code, static fn () => $invalid->invoke('poc', 'Fixture\duplicate'));
        check($invalid->lastInstructionCount() === 0 && $probe->probes === 0 && !isset($error->details()['instructionOffset']),
            'Unverified instructions reached the executor or dispatcher.');
    }
    failure('SPP_COMPATIBILITY', static fn () => (new Runtime($dir, ['core' => config('core.spb', false, str_repeat('0', 64))]))->load('core'));
    failure(RuntimeError::LIMIT, static fn () => (new Runtime($dir, ['core' => config('core.spb')], null, null, new Limits(128)))->load('core'));
    $runtime->close();
    failure(RuntimeError::ENTRY, static fn () => $runtime->invokeMethod($a, 'printLabel', ['x']));
    printf("PASS: all 24 VM opcodes, differential semantics, signed controlled PoC, and runtime limits on PHP %s\n", PHP_VERSION);
} catch (RuntimeException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    if ($error instanceof RuntimeError) {
        fwrite(STDERR, $error->errorCode() . ' ' . json_encode($error->details()) . "\n");
    }
    exit(1);
}
