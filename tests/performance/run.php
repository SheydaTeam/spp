<?php
declare(strict_types=1);

use Sheyda\Spp\Fixture\LabelFilter;
use Spp\Compiler\Bytecode\Generator;
use Spp\Compiler\Compiler;
use Spp\Compiler\NativePolicy;
use Spp\Compiler\Package\PackageBuilder;
use Spp\Compiler\Package\SodiumReleaseSigner;
use Spp\Format\Spb\Container;
use Spp\Format\Spb\Limits;
use Spp\Format\Spb\PackageReader;
use Spp\Format\Spb\ReadContext;
use Spp\Format\Verifier;
use Spp\Runtime\Crypto\PurePhpEd25519;
use Spp\Tests\WordPress\ReferenceRuntime as Ref;

if ($argc !== 3 || !is_file($argv[1] . '/poc.spb') || !is_file($argv[2] . '/wp-includes/plugin.php')) {
    fwrite(STDERR, "Usage: run.php <signed VM fixtures> <WordPress core>\n");
    exit(2);
}
$root = dirname(__DIR__, 2);
require $root . '/Libs/vendor/autoload.php';
require $root . '/tests/package/fixtures.php';
require $root . '/tests/integration-wordpress/fixture/ReferenceRuntime.php';
require $root . '/packages/test-fixtures/wordpress/LabelFilter.php';
foreach (['version.php', 'plugin.php', 'pomo/translations.php', 'l10n.php'] as $file) {
    require $argv[2] . '/wp-includes/' . $file;
}
$l10n['spp-poc'] = new NOOP_Translations();

/** @return array{median:float,p95:float,ms:list<float>} */
function sample(callable $operation, int $count, int $perSample = 1): array
{
    $operation();
    $samples = [];
    for ($index = 0; $index < $count; ++$index) {
        $start = hrtime(true);
        for ($iteration = 0; $iteration < $perSample; ++$iteration) {
            $operation();
        }
        $samples[] = (hrtime(true) - $start) / (1e6 * $perSample);
    }
    $ordered = $samples;
    sort($ordered, SORT_NUMERIC);
    return ['median' => $ordered[intdiv(count($ordered), 2)], 'p95' => $ordered[(int) ceil(count($ordered) * .95) - 1],
        'ms' => $samples];
}

$baseline = memory_get_usage();
$policy = NativePolicy::wordPressReference();
$compiler = new Compiler($policy);
$generator = new Generator($policy);
$compile = static fn () => $compiler->compileFiles($root, ['packages/test-fixtures/wordpress/LabelFilter.php']);
$program = $compile();
$sections = $generator->generate($program)->sections;
$format = new Verifier();
$formatPolicy = $policy->bytecodePolicy();
$provider = new PurePhpEd25519();
$reader = new PackageReader($provider);
$test = testContext();
$context = new ReadContext($test->keys(), $test->runtime(), null, $formatPolicy);
$bytes = file_get_contents($argv[1] . '/poc.spb');
$manifest = $reader->read($bytes, $context)->manifest();
$limits = new Limits();
$header = Container::inspect($bytes, $limits)->bytes;
$message = Container::DOMAIN . $header;
$signature = substr($bytes, -Container::SIGN_SIZE);
$public = $context->keys()->publicKey(TEST_KEY);
if (!$provider->verify($signature, $message, $public)) {
    throw new RuntimeException('Benchmark signature must verify.');
}
$stream = fopen('php://memory', 'w+b');
// Public RFC 8032 vector, used only to benchmark the fixture build.
$secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(
    hex2bin('9d61b19deffd5a60ba844af492ec2cc44449c5697b326919703bac031cae7f60'),
));
fwrite($stream, $secret);
sodium_memzero($secret);
rewind($stream);
$signer = SodiumReleaseSigner::fromStream($stream);
fclose($stream);
$builder = new PackageBuilder($reader);
try {
    $results = [
        'compile' => sample($compile, 25),
        'generateAndVerify' => sample(static fn () => $generator->generate($program), 25),
        'packageBuild' => sample(static fn () => $builder->build($sections, $manifest, TEST_KEY, $signer, $context), 25),
        'inspectHeader' => sample(static fn () => Container::inspect($bytes, $limits), 25, 100),
        'verifyBytecode' => sample(static fn () => $format->verify($sections, $formatPolicy), 25, 10),
        'verifyEd25519' => sample(static fn () => $provider->verify($signature, $message, $public), 25),
        'verifyPackage' => sample(static fn () => $reader->read($bytes, $context), 25),
    ];
} finally {
    $signer->close();
}

$prefixSeen = '';
add_action(Ref::REFRESHED, static function (string $prefix) use (&$prefixSeen): void {
    $prefixSeen = $prefix;
});
$request = static function () use (&$prefixSeen): array {
    $labels = [];
    foreach (['Warehouse', 'Inventory', 'Orders', 'Inventory', 'Shipping', 'Inventory'] as $label) {
        $labels[] = translate($label, 'spp-poc');
    }
    $prefixSeen = '';
    do_action(Ref::REFRESH);
    return [$labels, $prefixSeen];
};
$native = static function () use ($request): array {
    $labels = new LabelFilter('Shop: ');
    $labels->register();
    try {
        return $request();
    } finally {
        $labels->unregister();
    }
};
$make = static fn () => Ref::create($argv[1]);
$load = static function () use ($make) {
    $runtime = $make();
    try {
        $runtime->load('labels');
    } finally {
        $runtime->close();
    }
};
$cold = static function () use ($make, $request): array {
    $runtime = $make();
    try {
        $object = $runtime->construct('labels', Ref::LABEL_CLASS, ['Shop: ']);
        $runtime->invokeMethod($object, 'register');
        return $request();
    } finally {
        $runtime->close();
    }
};
if ($native() !== $cold() || $native()[1] !== 'Shop: ') {
    throw new RuntimeException('WordPress benchmark outputs differ.');
}
$results['loadRuntime'] = sample($load, 25);
$results['nativeColdHookRequest'] = sample($native, 25, 200);
$results['vmColdHookRequest'] = sample($cold, 25);
$labels = new LabelFilter('Shop: ');
$labels->register();
try {
    $results['nativeWarmHookRequest'] = sample($request, 25, 300);
} finally {
    $labels->unregister();
}
$runtime = $make();
try {
    $object = $runtime->construct('labels', Ref::LABEL_CLASS, ['Shop: ']);
    $runtime->invokeMethod($object, 'register');
    $results['vmWarmHookRequest'] = sample($request, 25, 300);
} finally {
    $runtime->close();
}

echo json_encode([
    'php' => PHP_VERSION, 'sapi' => PHP_SAPI, 'wordPress' => $wp_version, 'wordSize' => PHP_INT_SIZE * 8,
    'opcacheCli' => (bool) ini_get('opcache.enable_cli'), 'memoryLimit' => ini_get('memory_limit'),
    'sourceBytes' => filesize($root . '/packages/test-fixtures/wordpress/LabelFilter.php'),
    'packageBytes' => strlen($bytes), 'peakHeapDeltaBytes' => memory_get_peak_usage() - $baseline,
    'timings' => $results,
], JSON_THROW_ON_ERROR), "\n";
