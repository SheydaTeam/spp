<?php
declare(strict_types=1);

use Spp\Build\BuildConfig;
use Spp\Build\BuildInputError;
use Spp\Build\BuildIoError;
use Spp\Build\BuildRequest;
use Spp\Build\BuildResult;
use Spp\Build\BuildService;
use Spp\Compiler\Package\PackageBuilder;
use Spp\Compiler\Package\ReleaseSigner;
use Spp\Compiler\Package\SodiumReleaseSigner;
use Spp\Compiler\Source\SourceFile;
use Spp\Format\FunctionDescriptor;
use Spp\Format\Module;
use Spp\Format\ModuleCodec;
use Spp\Format\Spb\Container;
use Spp\Format\Spb\Keyring;
use Spp\Format\Spb\Limits;
use Spp\Format\Spb\PackageError;
use Spp\Format\Spb\PackageReader;
use Spp\Format\Spb\ReadContext;
use Spp\Format\Spb\Version;
use Spp\Format\Symbol;
use Spp\Format\Type;
use Spp\Runtime\Crypto\PurePhpEd25519;

$repo = dirname(__DIR__, 2);
require $repo . '/Libs/vendor/autoload.php';
require $repo . '/tests/package/fixtures.php';

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function fails(string $class, callable $operation): Throwable
{
    try {
        $operation();
    } catch (Throwable $error) {
        expect($error instanceof $class, 'Expected ' . $class . ', saw ' . get_class($error));
        return $error;
    }
    throw new RuntimeException('Expected ' . $class);
}

function failure(BuildResult $result, string $stage, string $code): void
{
    expect(!$result->isSuccessful() && $result->artifact === null, 'Failed build exposes no artifact');
    expect($result->diagnostics[0]->stage === $stage && $result->diagnostics[0]->code === $code,
        'Expected ' . $stage . '/' . $code . ', saw ' . json_encode($result));
}

/** @param resource $stream */
function writeKey($stream, string $seed): void
{
    $secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(hex2bin($seed)));
    expect(fwrite($stream, $secret) === 64, 'Complete fixture key written');
    sodium_memzero($secret);
}

function testSigner(string $seed): SodiumReleaseSigner
{
    $stream = fopen('php://memory', 'w+b');
    writeKey($stream, $seed);
    rewind($stream);
    try {
        return SodiumReleaseSigner::fromStream($stream);
    } finally {
        fclose($stream);
    }
}

$output = $argv[1] ?? '';
if ($argc < 2 || $argc > 3 || !@mkdir($output, 0700)) {
    fwrite(STDERR, "Usage: php tests/build/run.php <new-artifact-directory> [Sheyda Wallet source directory]\n");
    exit(2);
}

// Public RFC 8032 fixture seeds. Never use them for a release key.
$seed = '9d61b19deffd5a60ba844af492ec2cc44449c5697b326919703bac031cae7f60';
$next = '4ccd089b28ff96da9db6c346ec114e0f5b8a319f35aba624da8cf6ed4fb8a6fb';
$signer = testSigner($seed);
$rotatedSigner = testSigner($next);
$keys = testContext()->keys();
$service = new BuildService();
$settings = [
    'productId' => TEST_PRODUCT, 'moduleId' => 'sample', 'buildId' => 'test-1', 'uuid' => TEST_UUID, 'keyId' => TEST_KEY,
];
$config = BuildConfig::fromArray($settings);
$single = new SourceFile('value.php', '<?php declare(strict_types=1); namespace Fixture; function value(): string { return "ready"; }');
$artifact = $service->build(new BuildRequest($config, [$single]), $keys, $signer, $output . '/single');
expect($artifact->isSuccessful(), 'Single-unit build ' . json_encode($artifact));
$manifest = $artifact->artifact->manifest;
$bytes = $artifact->artifact->packageBytes;
expect($manifest['artifact']['sha256'] === hash('sha256', $bytes) && $manifest['sourceUnits'] === ['value.php'],
    'Build report maps sources and authentic digest');
expect($manifest['schemaVersion'] === 1 && $manifest['format'] === 'spb-1.0', 'Versioned manifest');
expect($service->verify($bytes, $config, $keys)['artifact'] === $manifest['artifact'], 'Standalone verification agrees');
expect(isset($manifest['sections']['CODE'], $manifest['sections']['META'], $manifest['sections']['SIGN']), 'Approved sections');
expect(json_decode(json_encode($artifact, JSON_THROW_ON_ERROR), true)['apiVersion'] === BuildService::API_VERSION, 'API version on JSON');
expect(!str_contains(json_encode($artifact), 'packageBytes') && !str_contains(json_encode($artifact), $seed), 'Reports omit bytes and seed');

$first = new SourceFile('src/entry.php', '<?php declare(strict_types=1); namespace Fixture; use function Link\answer as get; function value(): string { return get(); }');
$second = new SourceFile('src/import.php', '<?php declare(strict_types=1); namespace Link; function answer(): string { return "linked"; }');
$linked = $service->build(new BuildRequest($config, [$first, $second]), $keys, $signer, $output . '/linked');
$repeat = $service->build(new BuildRequest($config, [$second, $first]), $keys, $signer);
expect($linked->isSuccessful() && $repeat->isSuccessful(), 'Cross-file namespace and alias resolution');
expect($repeat->artifact->packageBytes === $linked->artifact->packageBytes && json_encode($linked) === json_encode($repeat),
    'Deterministic input ordering and manifest');
failure($service->build(new BuildRequest($config, [$first]), $keys, $signer), 'compile', 'SPP_C_UNSUPPORTED_SEMANTICS');
$include = new SourceFile('unsupported.php', '<?php declare(strict_types=1); require "/private/BUILD-SECRET.php";');
$rejected = $service->build(new BuildRequest($config, [$include]), $keys, $signer, $output . '/rejected');
expect(!$rejected->isSuccessful() && $rejected->diagnostics[0]->source === 'unsupported.php'
    && $rejected->diagnostics[0]->line === 1 && $rejected->diagnostics[0]->column !== null
    && !str_contains(json_encode($rejected), 'BUILD-SECRET') && !file_exists($output . '/rejected'), 'Safe diagnostics and no publication');
$parse = $service->build(new BuildRequest($config, [new SourceFile('parse.php', '<?php "SOURCE-SECRET" SOURCE_SECRET')]), $keys, $signer);
failure($parse, 'compile', 'SPP_C_SYNTAX');
expect(!str_contains(json_encode($parse), 'SECRET'), 'Parser diagnostics omit token text');

foreach ([
    ['target' => 'spb-2.0'], ['moduleId' => '../x'], ['phpMin' => '8.0.1'], ['privateKey' => 'secret'],
    ['hooks' => ['exec' => ['unsupported']]], ['exceptionMessages' => ['allowed' => 'not a list']],
] as $invalid) {
    fails(BuildInputError::class, fn () => BuildConfig::fromArray($invalid + $settings));
}
fails(BuildInputError::class, fn () => new BuildRequest($config, [$single, $single]));
fails(BuildInputError::class, fn () => new BuildRequest($config, [$single], ['VALUE.php' => '<?php']));
fails(BuildInputError::class, fn () => new BuildRequest($config, [$single], [], ['spp/key.txt' => 'secret']));
fails(BuildInputError::class, fn () => new BuildRequest($config, [$single], [], ['../asset.css' => '']));
fails(BuildInputError::class, fn () => new BuildRequest($config, [$single], [], ['asset.bin' => '']));
fails(BuildIoError::class, fn () => BuildRequest::fromDirectory($config, $output, ['gone.php'], [], []));
mkdir($output . '/input');
symlink(__FILE__, $output . '/input/redirect.php');
fails(BuildIoError::class, fn () => BuildRequest::fromDirectory($config, $output . '/input', ['redirect.php'], [], []));
unlink($output . '/input/redirect.php');
rmdir($output . '/input');
failure($service->build(new BuildRequest($config, [$single]), new Keyring('other', [TEST_KEY => hex2bin(TEST_PUBLIC)]), $signer),
    'input', 'SPP_BUILD_INPUT');
$missing = BuildConfig::fromArray(['keyId' => 'missing'] + $settings);
failure($service->build(new BuildRequest($missing, [$single]), $keys, $signer), 'signing', 'SPP_SIGNING');
failure($service->build(new BuildRequest($config, [$single]), $keys, $rotatedSigner), 'signing', 'SPP_SIGNING');

$empty = fopen('php://memory', 'r+b');
expect(fails(PackageError::class, fn () => SodiumReleaseSigner::fromStream($empty))->errorCode() === 'SPP_SIGNING', 'Missing key stream');
fwrite($empty, 'invalid');
rewind($empty);
expect(fails(PackageError::class, fn () => SodiumReleaseSigner::fromStream($empty))->errorCode() === 'SPP_SIGNING', 'Invalid key stream');
fclose($empty);
$badSigner = new class implements ReleaseSigner {
    public function publicKey(): string { return hex2bin(TEST_PUBLIC); }
    public function sign(string $message): string { throw new RuntimeException('SIGNER-PRIVATE-SECRET'); }
};
$signFailure = $service->build(new BuildRequest($config, [$single]), $keys, $badSigner, $output . '/sign-failed');
failure($signFailure, 'signing', 'SPP_SIGNING');
expect(!file_exists($output . '/sign-failed') && !str_contains(json_encode($signFailure), 'SECRET'), 'Signer failure is atomic and redacted');
$badSignature = new class implements ReleaseSigner {
    public function publicKey(): string { return hex2bin(TEST_PUBLIC); }
    public function sign(string $message): string { return str_repeat("\0", 64); }
};
failure($service->build(new BuildRequest($config, [$single]), $keys, $badSignature, $output . '/bad-signature'),
    'validation', 'SPP_SIGNATURE');
expect(!file_exists($output . '/bad-signature'), 'Bad signature cannot publish');

$overlap = new Keyring(TEST_PRODUCT, [TEST_KEY => hex2bin(TEST_PUBLIC), 'next' => $rotatedSigner->publicKey()]);
$rotated = BuildConfig::fromArray(['keyId' => 'next', 'buildId' => 'test-2'] + $settings);
$other = $service->build(new BuildRequest($rotated, [$single]), $overlap, $rotatedSigner);
expect($other->isSuccessful() && $service->verify($other->artifact->packageBytes, $rotated, $overlap)['keyId'] === 'next',
    'Build and verify with the successor key');
expect($service->verify($bytes, $config, $overlap)['keyId'] === TEST_KEY, 'Previous key works during overlap');
$retired = new Keyring(TEST_PRODUCT, ['next' => $rotatedSigner->publicKey()]);
expect(fails(PackageError::class, fn () => $service->verify($bytes, $config, $retired))->errorCode() === 'SPP_SIGNATURE', 'Retired key fails');
expect(fails(PackageError::class, fn () => $service->verify($bytes, $rotated, $overlap))->errorCode() === 'SPP_COMPATIBILITY', 'Expected build binding');
$modified = substr_replace($bytes, chr(ord($bytes[-1]) ^ 1), -1);
expect(fails(PackageError::class, fn () => $service->verify($modified, $config, $keys))->errorCode() === 'SPP_SIGNATURE', 'Tampered signature fails');

$invalid = ModuleCodec::encode(new Module([], [new Symbol(Symbol::FUNCTION_, 'Fixture\bad')], [],
    [new FunctionDescriptor(0, null, 0, Type::VOID, [], [], 0, 0, 1)], "\xff", []));
$context = new ReadContext($keys, new Version(1, 0, 0), new Version(8, 0, 0));
$packageBuilder = new PackageBuilder(new PackageReader(new PurePhpEd25519()));
expect(fails(PackageError::class, fn () => $packageBuilder->buildVerified(
    $invalid, $config->manifest, TEST_KEY, $signer, $context,
))->errorCode() === 'SPP_BYTECODE', 'Malformed bytecode fails before signing');
[$header, $body] = Container::prepare($config->manifest, TEST_KEY, $invalid, new Limits());
$invalidPackage = $header . substr($body, 0, -64) . $signer->sign(Container::DOMAIN . $header);
expect(fails(PackageError::class, fn () => $service->verify($invalidPackage, $config, $keys))->errorCode() === 'SPP_BYTECODE',
    'Authenticated invalid bytecode fails after signing');

failure($service->build(new BuildRequest($config, [$single]), $keys, $signer, $output . '/single'), 'io', 'SPP_PACKAGE_IO');
expect(file_get_contents($output . '/single/spp/sample.spb') === $bytes, 'Existing output bytes are preserved');

$productRoot = $repo . '/packages/test-fixtures/wordpress';
$productConfigPath = __DIR__ . '/wordpress.json';
$productData = json_decode(file_get_contents($productConfigPath), true, 16, JSON_THROW_ON_ERROR);
$productConfig = BuildConfig::fromArray($productData['build']);
$product = BuildRequest::fromDirectory($productConfig, $productRoot, $productData['protected'], $productData['native'], $productData['assets']);
$reference = $service->build($product, $keys, $signer, $output . '/reference');
expect($reference->isSuccessful(), 'WordPress product build ' . json_encode($reference));
expect(!file_exists($output . '/reference/LabelFilter.php') && !file_exists($output . '/reference/wordpress.json'), 'Only selected files publish');
foreach (['assets/labels.css', 'spp-labels.php'] as $index => $path) {
    $raw = file_get_contents($productRoot . '/' . $path);
    expect(file_get_contents($output . '/reference/' . $path) === $raw, 'Pass-through bytes are unchanged');
    expect($reference->artifact->manifest['passThrough'][$index]['sha256'] === hash('sha256', $raw), 'Pass-through digest is reported');
}
expect(glob($output . '/.spp-product-*') === [], 'Publisher cleans the staging directory');

$args = [PHP_BINARY, $repo . '/tools/spp-build', $productConfigPath, $productRoot];
foreach ([true => 'cli', false => 'cli-missing-key'] as $hasKey => $directory) {
    $process = proc_open([...$args, $output . '/' . $directory], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    expect(is_resource($process), 'CLI opens');
    if ($hasKey) {
        writeKey($pipes[0], $seed);
    }
    fclose($pipes[0]);
    $report = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    expect($status === ($hasKey ? 0 : 4) && $stderr === '', 'CLI stable exits ' . $report . $stderr);
    expect(json_decode($report, true, 32, JSON_THROW_ON_ERROR)['success'] === (bool) $hasKey, 'CLI result schema');
    expect(is_dir($output . '/' . $directory) === (bool) $hasKey, 'CLI publishes only on success');
}
expect(file_get_contents($output . '/cli/spp/labels.spb') === $reference->artifact->packageBytes, 'CLI and API produce identical package bytes');
if ($argc === 3) {
    // Read one existing production source unit and stylesheet without running or redistributing either.
    $stylesheet = 'assets/css/backend/wallet-settings.min.css';
    $wallet = BuildRequest::fromDirectory($config, $argv[2], ['WalletUtils.php'], [], [$stylesheet]);
    $unsupported = $service->build($wallet, $keys, $signer);
    expect(!$unsupported->isSuccessful() && $unsupported->diagnostics[0]->stage === 'compile',
        'The production class requires PHP features outside the supported subset');
    $selection = new BuildRequest($config, [$single], [], $wallet->passThrough);
    $selected = $service->build($selection, $keys, $signer);
    expect($selected->isSuccessful() && $selected->artifact->manifest['passThrough'][0]['sha256']
        === hash_file('sha256', $argv[2] . '/' . $stylesheet), 'Real product asset is represented byte-for-byte');
    echo "PASS: selected Sheyda Wallet source rejection and stylesheet preservation\n";
}
$signer->close();
$rotatedSigner->close();
printf("PASS: Phase 6 build API, CLI, signing, atomic publication and product selection on PHP %s\n", PHP_VERSION);
