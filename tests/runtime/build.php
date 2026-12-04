<?php
declare(strict_types=1);

use Spp\Compiler\Bytecode\Generator;
use Spp\Compiler\Compiler;
use Spp\Compiler\NativePolicy;
use Spp\Compiler\Package\PackageBuilder;
use Spp\Compiler\Package\SodiumReleaseSigner;
use Spp\Format\FunctionDescriptor;
use Spp\Format\Module;
use Spp\Format\ModuleCodec;
use Spp\Format\Opcode;
use Spp\Format\Spb\Container;
use Spp\Format\Spb\Limits;
use Spp\Format\Spb\Manifest;
use Spp\Format\Spb\PackageReader;
use Spp\Format\Spb\Range;
use Spp\Format\Spb\ReadContext;
use Spp\Format\Spb\Uuid;
use Spp\Format\Spb\Version;
use Spp\Format\Symbol;
use Spp\Format\Type;
use Spp\Runtime\Crypto\PurePhpEd25519;
use Spp\Runtime\Runtime;

$root = dirname(__DIR__, 2);
require $root . '/Libs/vendor/autoload.php';
require $root . '/packages/runtime/autoload.php';
require $root . '/tests/package/fixtures.php';

$output = $argv[1] ?? '';
if ($output === '' || !@mkdir($output, 0700)) {
    fwrite(STDERR, "Usage: php tests/runtime/build.php <new-fixture-directory>\n");
    exit(2);
}

function writeFixture(string $file, string $bytes): void
{
    if (file_put_contents($file, $bytes) !== strlen($bytes)) {
        throw new RuntimeException('Could not write a signed test fixture.');
    }
}

function manifest(string $name): Manifest
{
    $version = Version::parse(Runtime::VERSION);
    return new Manifest(TEST_PRODUCT, Uuid::generate(), new Range($version, $version),
        Range::php(new Version(8, 0, 0), new Version(8, 5, 65535)), new Version(0, 4, 0), $name);
}

// RFC 8032 public test seed. It must never be used for a release key.
$seed = hex2bin('9d61b19deffd5a60ba844af492ec2cc44449c5697b326919703bac031cae7f60');
$key = fopen('php://memory', 'w+b');
fwrite($key, sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($seed)));
rewind($key);
$signer = SodiumReleaseSigner::fromStream($key);
fclose($key);
try {
    $reader = new PackageReader(new PurePhpEd25519());
    $builder = new PackageBuilder($reader);
    $context = testContext();
    $core = (new Generator())->generate((new Compiler())->compileFiles($root, [
        'tests/compatibility/semantic-source.php', 'tests/runtime/native-source.php',
        'tests/runtime/weak-source.php',
    ]));
    writeFixture($output . '/core.spb', $builder->build($core->sections, manifest('core'), TEST_KEY, $signer, $context));

    $policy = NativePolicy::wordPressReference();
    $wp = (new Generator($policy))->generate((new Compiler($policy))->compileFiles($root,
        ['packages/test-fixtures/wordpress/LabelFilter.php']));
    $wpContext = new ReadContext($context->keys(), Version::parse(Runtime::VERSION), null, $policy->bytecodePolicy());
    $poc = $builder->build($wp->sections, manifest('poc'), TEST_KEY, $signer, $wpContext);
    writeFixture($output . '/poc.spb', $poc);
    $weakNative = (new Generator($policy))->generate((new Compiler($policy))->compile([
        new \Spp\Compiler\Source\SourceFile('weak-native-source.php',
            file_get_contents(__DIR__ . '/weak-native-source.php')),
    ]));
    writeFixture($output . '/weak-native.spb',
        $builder->build($weakNative->sections, manifest('weak-native'), TEST_KEY, $signer, $wpContext));
    $tampered = $poc;
    $last = strlen($tampered) - 1;
    $tampered[$last] = chr(ord($tampered[$last]) ^ 1);
    writeFixture($output . '/tampered.spb', $tampered);
    writeFixture($output . '/truncated.spb', substr($poc, 0, 24));
    writeFixture($output . '/golden.spb', file_get_contents($root . '/tests/package/golden.spb'));

    // Authenticated packages must still declare only known imports and declare every call.
    $unknownImport = $wp->sections;
    $unknownImport['IMPT'] = substr_replace($unknownImport['IMPT'], pack('v', 65535), -2, 2);
    $missingImport = $wp->sections;
    unset($missingImport['IMPT']);
    foreach (['unknown-import' => $unknownImport, 'missing-import' => $missingImport] as $name => $sections) {
        [$header, $body] = Container::prepare(manifest($name), TEST_KEY, $sections, new Limits());
        writeFixture($output . '/' . $name . '.spb',
            $header . substr($body, 0, -64) . $signer->sign(Container::DOMAIN . $header));
    }

    $duplicate = Opcode::encode(Opcode::CONST_, [0]) . Opcode::encode(Opcode::DUP)
        . Opcode::encode(Opcode::POP) . Opcode::encode(Opcode::RETURN_, [1]);
    $symbol = new Symbol(Symbol::FUNCTION_, 'Fixture\duplicate');
    $descriptor = new FunctionDescriptor(0, null, 0, Type::BOOL, [], [], 0, 0, strlen($duplicate));
    $sections = ModuleCodec::encode(new Module([true], [$symbol], [], [$descriptor], $duplicate, []));
    writeFixture($output . '/dup.spb', $builder->build($sections, manifest('dup'), TEST_KEY, $signer, $context));
    $seen = [];
    foreach ([$core->sections, $wp->sections, $sections] as $artifact) {
        $verified = (new \Spp\Format\Verifier())->verify($artifact, $policy->bytecodePolicy());
        foreach ($verified->instructions as $stream) {
            foreach ($stream as $instruction) {
                $seen[$instruction->opcode] = true;
            }
        }
    }
    ksort($seen, SORT_NUMERIC);
    if (array_keys($seen) !== array_keys(Opcode::TABLE)) {
        throw new RuntimeException('The signed positive fixtures must cover all approved opcodes.');
    }

    // These cases bypass the builder verifier using the public test key so the runtime reader must reject them.
    foreach ([
        'underflow' => Opcode::encode(Opcode::POP) . Opcode::encode(Opcode::RETURN_, [0]),
        'branch' => Opcode::encode(Opcode::JUMP, [2]) . Opcode::encode(Opcode::RETURN_, [0]),
        'index' => Opcode::encode(Opcode::CONST_, [1]) . Opcode::encode(Opcode::POP) . Opcode::encode(Opcode::RETURN_, [0]),
        'unknown' => "\xff" . Opcode::encode(Opcode::RETURN_, [0]),
        'recursion' => Opcode::encode(Opcode::FUNCTION_CALL, [0, 0]) . Opcode::encode(Opcode::POP) . Opcode::encode(Opcode::RETURN_, [0]),
        'finally' => "\x19\x00",
    ] as $name => $code) {
        $routine = new FunctionDescriptor(0, null, 0, Type::VOID, [], [], 0, 0, strlen($code));
        $invalid = ModuleCodec::encode(new Module([true], [$symbol], [], [$routine], $code, []));
        [$header, $body] = Container::prepare(manifest($name), TEST_KEY, $invalid, new Limits());
        writeFixture($output . '/' . $name . '.spb',
            $header . substr($body, 0, -64) . $signer->sign(Container::DOMAIN . $header));
    }
    $badSources = [
        'function f(): void { try {} finally {} }',
        'function f(): int { return 1.0; }',
        'function f(): array { return ["0" => true]; }',
        'class Flag { public function __construct() {} } function f(): void { if (new Flag()) {} }',
    ];
    foreach ($badSources as $source) {
        $unit = new \Spp\Compiler\Source\SourceFile('negative.php', '<?php declare(strict_types=1); namespace Test; ' . $source);
        try {
            (new Compiler())->compile([$unit]);
            throw new RuntimeException('An unsupported PHP construct was compiled.');
        } catch (\Spp\Compiler\CompilationException $error) {
            // Expected rejection by the existing source profile.
        }
    }
    printf("Built signed VM fixtures on PHP %s\n", PHP_VERSION);
} finally {
    $signer->close();
}
