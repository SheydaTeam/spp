<?php
declare(strict_types=1);

use Spp\Format\Capability;
use Spp\Format\FunctionDescriptor;
use Spp\Format\ImportPolicy;
use Spp\Format\InvalidBytecode;
use Spp\Format\Module;
use Spp\Format\ModuleCodec;
use Spp\Format\Opcode;
use Spp\Format\Reader;
use Spp\Format\Symbol;
use Spp\Format\Type;
use Spp\Format\Verifier;
use Spp\Format\Wire;

require dirname(__DIR__, 2) . '/packages/format/autoload.php';

function check(bool $value, string $message): void
{
    if (!$value) {
        throw new RuntimeException($message);
    }
}

function rejects(callable $action, string $text): void
{
    try {
        $action();
    } catch (InvalidBytecode $failure) {
        check(str_contains($failure->getMessage(), $text), 'Expected ' . $text . '. Got ' . $failure->getMessage());
        return;
    }
    throw new RuntimeException('Expected rejection for ' . $text);
}

/** @return array<string, string> */
function sections(
    string $code, array $constants = [], int $result = Type::VOID, int $locals = 0, int $flags = 0, array $imports = [],
): array
{
    return ModuleCodec::encode(new Module($constants, [new Symbol(Symbol::FUNCTION_, 'Fixture\run')], [], [
        new FunctionDescriptor(0, null, $flags, $result, [], [], $locals, 0, strlen($code)),
    ], $code, $imports));
}

function badCode(string $code, string $text, array $constants = [], int $result = Type::VOID, int $locals = 0): void
{
    rejects(static fn () => (new Verifier())->verify(sections($code, $constants, $result, $locals)), $text);
}

function testPolicy(): ImportPolicy
{
    return new ImportPolicy([
        'add_filter' => ['gettext_spp-poc'],
        'remove_filter' => ['gettext_spp-poc'],
        'add_action' => ['spp_poc_refresh_labels'],
        'remove_action' => ['spp_poc_refresh_labels'],
        'do_action' => ['spp_poc_labels_refreshed'],
    ], ['The label prefix must be non-empty.']);
}

try {
    $mnemonics = [
        'CONST', 'LOCAL_GET', 'LOCAL_SET', 'DUP', 'POP', 'ADD', 'SUB', 'MUL', 'CONCAT', 'IDENTICAL',
        'JUMP', 'JUMP_IF_FALSE', 'ARRAY_NEW', 'ARRAY_GET', 'OBJECT_NEW', 'PROPERTY_GET', 'PROPERTY_SET',
        'METHOD_CALL', 'FUNCTION_CALL', 'NATIVE_CALL', 'CLOSURE_CREATE', 'METHOD_CALLBACK', 'RETURN', 'THROW',
    ];
    $effects = [
        [0,1], [0,1], [1,0], [1,2], [1,0], [2,1], [2,1], [2,1], [2,1], [2,1], [0,0], [1,0],
        [2,1], [1,1], [2,1], [1,1], [2,0], [3,1], [2,1], [2,1], [2,1], [1,1], [1,0], [0,0],
    ];
    check(array_keys(Opcode::TABLE) === range(1, 24), 'Unexpected opcode IDs.');
    check(array_column(Opcode::TABLE, 0) === $mnemonics, 'Unexpected or duplicate opcode mnemonic.');
    foreach (Opcode::TABLE as $id => $record) {
        $operands = $id === Opcode::RETURN_ ? [1] : array_fill(0, count($record[1]), 2);
        $bytes = Opcode::encode($id, $operands);
        $instruction = Opcode::decode($bytes)[0];
        check(strlen($bytes) === 1 + array_sum($record[1]) && ord($bytes[0]) === $id
            && $instruction->opcode === $id && $instruction->operands === $operands
            && Opcode::effect($instruction, 2) === $effects[$id - 1], 'Opcode round trip or effect failed.');
        if ($operands !== []) {
            rejects(static fn () => Opcode::decode(substr($bytes, 0, -1)), 'Truncated');
        }
    }
    foreach ([1 => 255, 2 => 65535, 4 => 4294967295] as $width => $max) {
        $reader = new Reader(Wire::unsigned($width, 0) . Wire::unsigned($width, $max));
        check($reader->unsigned($width) === 0 && $reader->unsigned($width) === $max && $reader->done(), 'Unsigned boundary failed.');
        rejects(static fn () => Wire::unsigned($width, -1), 'unsigned width');
        rejects(static fn () => Wire::unsigned($width, $max + 1), 'unsigned width');
    }
    foreach ([PHP_INT_MIN => '8000000000000000', -1 => 'ffffffffffffffff', 0 => '0000000000000000',
        PHP_INT_MAX => '7fffffffffffffff'] as $value => $hex) {
        check(bin2hex(Wire::i64($value)) === $hex && (new Reader(hex2bin($hex)))->i64() === $value, 'Signed boundary failed.');
    }

    $ret = Opcode::encode(Opcode::RETURN_, [0]);
    $retValue = Opcode::encode(Opcode::RETURN_, [1]);
    $const = static fn (int $index = 0): string => Opcode::encode(Opcode::CONST_, [$index]);
    $jump = static fn (int $offset): string => Opcode::encode(Opcode::JUMP, [$offset]);
    $conditional = static fn (int $offset): string => Opcode::encode(Opcode::JUMP_IF_FALSE, [$offset]);
    $dup = Opcode::encode(Opcode::DUP);
    $pop = Opcode::encode(Opcode::POP);
    $verifier = new Verifier();
    $valid = sections($const() . $dup . $pop . $retValue, [false, 0, null, "\x00\xff", PHP_INT_MIN], Type::BOOL);
    check(ModuleCodec::encode($verifier->verify($valid)->module) === $valid, 'Module encoding round trip failed.');
    $weak = sections($const() . $retValue, [1], Type::INT, 0, FunctionDescriptor::WEAK);
    check(ModuleCodec::encode($verifier->verify($weak)->module) === $weak, 'Weak function flag round trip failed.');
    $dispatch = $const() . $const(1) . Opcode::encode(Opcode::NATIVE_CALL, [0, 2]) . $pop . $ret;
    $dispatchSections = ModuleCodec::encode(new Module(
        ['spp_poc_labels_refreshed', 7],
        [new Symbol(Symbol::FUNCTION_, 'Fixture\run')],
        [],
        [new FunctionDescriptor(0, null, FunctionDescriptor::WEAK, Type::VOID, [], [], 0, 0, strlen($dispatch))],
        $dispatch,
        [5],
    ));
    rejects(static fn () => $verifier->verify($dispatchSections, testPolicy()), 'Wrong stack argument type');
    $transient = 'sheyda_hamarz-cron-test-ok';
    $transientPolicy = new ImportPolicy(['delete_transient' => [$transient]]);
    $delete = $const() . Opcode::encode(Opcode::NATIVE_CALL, [0, 1]) . $retValue;
    $deleteImports = [Capability::DELETE_TRANSIENT];
    $deleteSections = sections($delete, [$transient], Type::BOOL, imports: $deleteImports);
    check($verifier->verify($deleteSections, $transientPolicy)->module->imports === [7], 'Wrong transient capability ID.');
    rejects(static fn () => $verifier->verify($deleteSections), 'policy enabled');
    rejects(static fn () => $verifier->verify(sections($delete, ['unapproved'], Type::BOOL, imports: $deleteImports),
        $transientPolicy), 'unapproved literal');
    rejects(static fn () => $verifier->verify(sections($delete, [123], Type::BOOL, imports: $deleteImports),
        $transientPolicy), 'unapproved literal');
    $extraArgument = $const() . $const() . Opcode::encode(Opcode::NATIVE_CALL, [0, 2]) . $retValue;
    rejects(static fn () => $verifier->verify(sections($extraArgument, [$transient], Type::BOOL, imports: $deleteImports),
        $transientPolicy), 'Wrong arity');
    rejects(static fn () => $verifier->verify(sections($ret, [], Type::VOID, 0, 8)), 'Invalid function flags');
    $verifier->verify(sections($const() . $conditional(13) . $const(1) . $retValue . $const(2) . $retValue,
        [false, 42, 27], Type::INT));

    badCode("\x00", 'Unknown opcode');
    badCode("\x19", 'Unknown opcode');
    badCode("\x01\x00", 'Truncated');
    badCode("\x17\x02", 'value flag');
    badCode($pop . $ret, 'underflow');
    badCode($const() . $ret, 'constant index');
    badCode($const() . $ret, 'stack height', [false]);
    badCode($retValue, 'underflow', [], Type::BOOL);
    badCode($const() . $retValue, 'argument type', [1], Type::BOOL);
    badCode($const(), 'later instruction boundary', [0]);
    badCode($jump(1) . $ret, 'later instruction boundary');
    badCode($jump(0) . $ret, 'later instruction boundary');
    badCode($jump(7) . $ret, 'later instruction boundary');
    badCode($ret . $ret, 'Dead instruction');
    badCode($const() . $conditional(16) . $const(1) . $jump(16) . $ret, 'heights disagree', [true, 2]);
    badCode($const() . $conditional(16) . $const(1) . $jump(19) . $const(2) . $pop . $ret,
        'types disagree', [true, 2, 'two']);
    badCode(Opcode::encode(Opcode::LOCAL_GET, [0]) . $pop . $ret, 'Uninitialized', [], Type::VOID, 1);
    badCode($const() . Opcode::encode(Opcode::LOCAL_SET, [1]) . $ret, 'writable local index', [true], Type::VOID, 1);
    badCode($const() . $const(1) . Opcode::encode(Opcode::ADD) . $retValue, 'overflow', [PHP_INT_MAX, 1], Type::INT);
    badCode(Opcode::encode(Opcode::ARRAY_NEW, [0]) . Opcode::encode(Opcode::ARRAY_GET, [0]) . $retValue, 'not proven present', [], Type::INT);
    badCode(Opcode::encode(Opcode::FUNCTION_CALL, [9, 0]) . $pop . $ret, 'function or method reference');
    badCode(Opcode::encode(Opcode::FUNCTION_CALL, [0, 0]) . $pop . $ret, 'call cycle');
    badCode(Opcode::encode(Opcode::OBJECT_NEW, [0, 0]) . $pop . $ret, 'Invalid class');
    badCode(Opcode::encode(Opcode::CLOSURE_CREATE, [0]) . $pop . $ret, 'Invalid closure target');
    badCode($const() . Opcode::encode(Opcode::PROPERTY_GET, [0]) . $pop . $ret, 'private property', ['x']);
    badCode(Opcode::encode(Opcode::THROW_, [0, 0]), 'Invalid constructor throw', ['x']);

    $lastSlot = $const() . Opcode::encode(Opcode::LOCAL_SET, [63])
        . Opcode::encode(Opcode::LOCAL_GET, [63]) . $retValue;
    $verifier->verify(sections($lastSlot, [true], Type::BOOL, 64));
    badCode($lastSlot, 'frame exceeds its format limits', [true], Type::BOOL, 65);
    $verifier->verify(sections(str_repeat($const(), 256) . str_repeat($pop, 256) . $ret, [true]));
    badCode(str_repeat($const(), 257) . str_repeat($pop, 257) . $ret, 'stack exceeds its limit', [true]);

    // Keep the stack shallow to isolate the instruction limits from the work budget.
    $fullRoutine = str_repeat($const() . $pop, 2_047) . $const() . $retValue;
    $verifier->verify(sections($fullRoutine, [true], Type::BOOL));
    badCode($fullRoutine . $ret, 'Function instruction limit', [true], Type::BOOL);
    $fullModule = new Module([true], [], [], [], '', []);
    for ($index = 0; $index < 8; ++$index) {
        $fullModule->symbols[] = new Symbol(Symbol::FUNCTION_, 'Fixture\\routine' . $index);
        $fullModule->functions[] = new FunctionDescriptor(
            $index, null, 0, Type::BOOL, [], [], 0, strlen($fullModule->code), strlen($fullRoutine),
        );
        $fullModule->code .= $fullRoutine;
    }
    $verifier->verify(ModuleCodec::encode($fullModule));
    $fullModule->symbols[] = new Symbol(Symbol::FUNCTION_, 'Fixture\\extra');
    $fullModule->functions[] = new FunctionDescriptor(
        8, null, 0, Type::VOID, [], [], 0, strlen($fullModule->code), strlen($ret),
    );
    $fullModule->code .= $ret;
    rejects(static fn () => $verifier->verify(ModuleCodec::encode($fullModule)), 'Module instruction limit');

    // Stay below the instruction and stack caps while exceeding the cost of carrying live facts.
    $busyRoutine = str_repeat($const(), 255) . str_repeat($dup . $pop, 1_500) . str_repeat($pop, 255) . $ret;
    badCode($busyRoutine, 'verification work limit', [true]);

    $valid = sections($ret);
    $bad = $valid + ['EXCP' => "\x00\x00"];
    rejects(static fn () => $verifier->verify($bad), 'Unknown or over-limit');
    $bad = array_replace($valid, ['SYMB' => "\x00\x01\x02\x00\x01\\"]);
    rejects(static fn () => $verifier->verify($bad), 'Invalid symbol');
    $bad = array_replace($valid, ['SYMB' => "\x00\x00"]);
    rejects(static fn () => $verifier->verify($bad), 'Invalid symbol reference');
    $bad = array_replace($valid, ['CODE' => $ret . $ret]);
    rejects(static fn () => $verifier->verify($bad), 'outside function');
    $bad = array_replace($valid, ['CODE' => substr($ret, 0, 1)]);
    rejects(static fn () => $verifier->verify($bad), 'ranges must be contiguous');
    $bad = array_replace($valid, ['CONST' => "\x00\x00\x01"]);
    rejects(static fn () => $verifier->verify($bad), 'Trailing bytes');
    $bad = array_replace($valid, ['FUNC' => "\x00\x00"]);
    rejects(static fn () => $verifier->verify($bad), 'record count');
    $bad = array_replace($valid, ['IMPT' => "\x00\x02\x00\x01\x00\x01"]);
    rejects(static fn () => $verifier->verify($bad, testPolicy()), 'strictly increasing');
    $bad = array_replace($valid, ['IMPT' => "\x00\x01\x00\x01"]);
    rejects(static fn () => $verifier->verify($bad), 'policy enabled');

    foreach (array_slice($argv, 1) as $dir) {
        $bytes = [];
        foreach (array_keys(ModuleCodec::LIMITS) as $name) {
            if (is_file($dir . '/' . $name . '.bin')) {
                $bytes[$name] = file_get_contents($dir . '/' . $name . '.bin');
            }
        }
        check(ModuleCodec::encode($verifier->verify($bytes, testPolicy())->module) === $bytes, 'Generated reference bytes failed verification.');
    }
    printf("PASS: all 24 opcode codecs, verifier limits, and malformed fixtures on PHP %s (%d generated artifacts)\n",
        PHP_VERSION, $argc - 1);
} catch (RuntimeException $failure) {
    fwrite(STDERR, $failure->getMessage() . "\n");
    exit(1);
}
