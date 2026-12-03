<?php
declare(strict_types=1);

use Spp\Compiler\Bytecode\Generator;
use Spp\Compiler\Compiler;
use Spp\Compiler\NativePolicy;
use Spp\Compiler\Package\PackageBuilder;
use Spp\Compiler\Package\Publisher;
use Spp\Compiler\Package\SodiumReleaseSigner;
use Spp\Format\FunctionDescriptor;
use Spp\Format\Module;
use Spp\Format\ModuleCodec;
use Spp\Format\Opcode;
use Spp\Format\Spb\Container;
use Spp\Format\Spb\Keyring;
use Spp\Format\Spb\Limits;
use Spp\Format\Spb\Manifest;
use Spp\Format\Spb\PackageError;
use Spp\Format\Spb\PackageReader;
use Spp\Format\Spb\Range;
use Spp\Format\Spb\ReadContext;
use Spp\Format\Spb\Uuid;
use Spp\Format\Spb\Version;
use Spp\Format\Symbol;
use Spp\Format\Type;
use Spp\Runtime\Crypto\PurePhpEd25519;
use Spp\Runtime\PackageFile;

require dirname(__DIR__, 2) . '/Libs/vendor/autoload.php';
require dirname(__DIR__, 2) . '/packages/runtime/autoload.php';
require __DIR__ . '/fixtures.php';

function check(bool $result, string $message): void
{
    if (!$result) {
        throw new RuntimeException($message);
    }
}

function reject(callable $call, string $code): void
{
    try {
        $call();
    } catch (PackageError $error) {
        check($error->errorCode() === $code, 'Expected ' . $code . ', got ' . $error->errorCode());
        return;
    }
    throw new RuntimeException('Unexpected successful operation: ' . $code);
}

function testSigner(string $seed): SodiumReleaseSigner
{
    // Both inputs are public test vectors. This helper never reads a release key.
    $pair = sodium_crypto_sign_seed_keypair(hex2bin($seed));
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, sodium_crypto_sign_secretkey($pair));
    rewind($stream);
    try {
        return SodiumReleaseSigner::fromStream($stream);
    } finally {
        fclose($stream);
    }
}

function finalize(string $header, string $body, SodiumReleaseSigner $signer): string
{
    return $header . substr($body, 0, -64) . $signer->sign(Container::DOMAIN . $header);
}

try {
    $reader = new PackageReader(new PurePhpEd25519());
    $signer = testSigner('9d61b19deffd5a60ba844af492ec2cc44449c5697b326919703bac031cae7f60');
    $next = testSigner('4ccd089b28ff96da9db6c346ec114e0f5b8a319f35aba624da8cf6ed4fb8a6fb');
    $context = testContext();
    $runtime = new Version(1, 0, 0);
    $manifest = new Manifest(TEST_PRODUCT, Uuid::parse(TEST_UUID), new Range($runtime, $runtime),
        Range::php(new Version(8, 0, 0), new Version(8, 5, 65535)), new Version(0, 3, 0), 'golden-1');
    $code = Opcode::encode(Opcode::RETURN_, [0]);
    $bytecode = ModuleCodec::encode(new Module([], [new Symbol(Symbol::FUNCTION_, 'Fixture\run')], [],
        [new FunctionDescriptor(0, null, 0, Type::VOID, [], [], 0, 0, strlen($code))], $code, []));
    $builder = new PackageBuilder($reader);
    $golden = $builder->build($bytecode, $manifest, TEST_KEY, $signer, $context);
    if (($argv[1] ?? '') === '--write-golden') {
        file_put_contents(__DIR__ . '/golden.spb', $golden);
        file_put_contents(__DIR__ . '/golden.sha256', hash('sha256', $golden) . "\n");
    }
    check($golden === file_get_contents(__DIR__ . '/golden.spb'), 'Builder bytes differ from the binary golden file.');
    check($golden === $builder->build(array_reverse($bytecode, true), $manifest, TEST_KEY, $signer, $context),
        'Package bytes changed with input section order.');
    reject(static fn () => $builder->build($bytecode, $manifest, TEST_KEY, $next, $context), PackageError::SIGNING);

    $both = new ReadContext(new Keyring(TEST_PRODUCT, [TEST_KEY => $signer->publicKey(), 'test-next' => $next->publicKey()]), $runtime);
    $retired = new ReadContext(new Keyring(TEST_PRODUCT, ['test-next' => $next->publicKey()]), $runtime);
    $rotated = $builder->build($bytecode, $manifest, 'test-next', $next, $both);
    check($reader->read($golden, $both)->keyId() === TEST_KEY
        && $reader->read($rotated, $both)->keyId() === 'test-next'
        && $reader->read($rotated, $retired)->keyId() === 'test-next', 'Rotation did not support overlap and cutover.');
    reject(static fn () => $reader->read($rotated, $context), PackageError::SIGNATURE);
    reject(static fn () => $reader->read($golden, $retired), PackageError::SIGNATURE);

    [$header, $body] = Container::prepare($manifest, TEST_KEY, array_replace($bytecode, ['CODE' => "\x00\x00"]), new Limits());
    $signedInvalid = finalize($header, $body, $signer);
    reject(static fn () => $reader->read($signedInvalid, $context), PackageError::BYTECODE);
    reject(static fn () => $builder->build(array_replace($bytecode, ['CODE' => "\x00\x00"]), $manifest, TEST_KEY, $signer, $context),
        PackageError::BYTECODE);
    foreach (['CONST', 'SYMB', 'FUNC', 'CODE'] as $name) {
        for ($case = 0; $case < 8; ++$case) {
            $extra = substr(hash('sha256', $name . '-' . $case, true), 0, $case + 1);
            $malformed = array_replace($bytecode, [$name => $bytecode[$name] . $extra]);
            [$header, $body] = Container::prepare($manifest, TEST_KEY, $malformed, new Limits());
            reject(static fn () => $reader->read(finalize($header, $body, $signer), $context), PackageError::BYTECODE);
        }
    }

    [$header, $body] = Container::prepare($manifest, TEST_KEY, $bytecode, new Limits());
    $metaLength = unpack('N', substr($header, 66 + strlen(TEST_PRODUCT) + strlen(TEST_KEY) + 12, 4))[1];
    $otherMeta = substr_replace($body, 'X', 2, 1);
    $newDigest = hash('sha256', substr($otherMeta, 0, $metaLength), true);
    $metaDigestOffset = 66 + strlen(TEST_PRODUCT) + strlen(TEST_KEY) + 16;
    $signedWrongMeta = finalize(substr_replace($header, $newDigest, $metaDigestOffset, 32), $otherMeta, $signer);
    reject(static fn () => $reader->read($signedWrongMeta, $context), PackageError::FORMAT);

    $policy = NativePolicy::wordPressReference();
    $wordpress = (new Generator($policy))->generate((new Compiler($policy))->compileFiles(dirname(__DIR__, 2),
        ['packages/test-fixtures/wordpress/LabelFilter.php']));
    $allowed = new ReadContext($context->keys(), $runtime, null, $policy->bytecodePolicy());
    $package = $builder->build($wordpress->sections, $manifest, TEST_KEY, $signer, $allowed);
    check(count($reader->read($package, $allowed)->module()->module->imports) === 6, 'WordPress signed module lost imports.');
    reject(static fn () => $reader->read($package, $context), PackageError::BYTECODE);

    $dir = sys_get_temp_dir() . '/spp-release-test-' . bin2hex(random_bytes(8));
    check(mkdir($dir, 0700), 'Could not create stage fixture directory.');
    try {
        $publisher = new Publisher($reader);
        reject(static fn () => $publisher->publish($dir . '/invalid.spb', $signedInvalid, $context), PackageError::BYTECODE);
        check(!file_exists($dir . '/invalid.spb'), 'Invalid staged package was published.');
        $published = $publisher->publish($dir . '/valid.spb', $golden, $context);
        check($published->sha256() === hash('sha256', PackageFile::snapshot($dir, 'valid.spb')), 'Published snapshot hash differs.');
        reject(static fn () => $publisher->publish($dir . '/valid.spb', $rotated, $both), PackageError::IO);
        check(PackageFile::snapshot($dir, 'valid.spb') === $golden, 'Release publication overwrote an approved file.');
        check(symlink('valid.spb', $dir . '/link.spb'), 'Could not create symlink fixture.');
        reject(static fn () => PackageFile::snapshot($dir, 'link.spb'), PackageError::IO);
        reject(static fn () => PackageFile::snapshot($dir, '../valid.spb'), PackageError::IO);
        check(glob($dir . '/.spp-stage-*') === [], 'A staging file remains.');
    } finally {
        foreach (glob($dir . '/*') as $file) {
            unlink($file);
        }
        rmdir($dir);
    }
    $signer->close();
    reject(static fn () => $signer->sign('closed-key-test'), PackageError::SIGNING);
    printf("PASS: deterministic signed package, rotation, authenticated malformed sections, and atomic publication on PHP %s\n", PHP_VERSION);
} catch (RuntimeException $failure) {
    fwrite(STDERR, $failure->getMessage() . "\n");
    exit(1);
}
