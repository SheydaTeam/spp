<?php
declare(strict_types=1);

use Spp\Format\ImportPolicy;
use Spp\Format\Spb\PackageReader;
use Spp\Format\Spb\ReadContext;
use Spp\Format\Spb\Version;
use Spp\Runtime\Crypto\PurePhpEd25519;
use Spp\Runtime\ModuleConfig;
use Spp\Runtime\PackageFile;
use Spp\Runtime\Runtime;

if ($argc < 2 || $argc > 3) {
    fwrite(STDERR, "Usage: read-release.php <artifact-directory> [WordPress core directory]\n");
    exit(2);
}
$root = dirname(__DIR__, 2);
$autoload = getenv('SPP_TEST_RUNTIME_AUTOLOAD') ?: $root . '/packages/runtime/autoload.php';
require $autoload;
require $root . '/tests/package/fixtures.php';

function checkRelease(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$release = $argv[1];
checkRelease(!class_exists(\Composer\Autoload\ClassLoader::class, false), 'The release runs without Composer');
if (getenv('SPP_BUILD_TEST_NO_NATIVE') === '1') {
    checkRelease(!function_exists('sodium_crypto_sign_verify_detached') && !function_exists('openssl_verify'),
        'Native signature verification is disabled');
}
foreach (['single' => 'ready', 'linked' => 'linked'] as $name => $expected) {
    $keys = testContext()->keys();
    $bytes = PackageFile::snapshot($release . '/' . $name, 'spp/sample.spb');
    $config = new ModuleConfig('spp/sample.spb', $keys, ['Fixture\value'], [], null, hash('sha256', $bytes));
    $runtime = new Runtime($release . '/' . $name, ['sample' => $config]);
    checkRelease($runtime->invoke('sample', 'Fixture\value') === $expected, 'Deployed module executes from release directory');
    $runtime->close();
}
$referenceConfig = json_decode(file_get_contents(__DIR__ . '/wordpress.json'), true, 16, JSON_THROW_ON_ERROR)['build'];
$context = new ReadContext(testContext()->keys(), Version::parse(Runtime::VERSION), null,
    new ImportPolicy($referenceConfig['hooks'], $referenceConfig['exceptionMessages']));
$reference = $release . '/reference';
$bytes = PackageFile::snapshot($reference, 'spp/labels.spb');
$verified = (new PackageReader(new PurePhpEd25519()))->read($bytes, $context);
checkRelease($verified->manifest()->buildId() === $referenceConfig['buildId'], 'Reference package metadata is authenticated');
checkRelease(!file_exists($reference . '/LabelFilter.php'), 'Protected PHP is absent from the deployment');

if ($argc === 3) {
    define('ABSPATH', rtrim($argv[2], '/') . '/');
    foreach (['version.php', 'plugin.php', 'pomo/translations.php', 'l10n.php'] as $file) {
        require ABSPATH . 'wp-includes/' . $file;
    }
    $l10n['spp-poc'] = new NOOP_Translations();
    define('SPP_LABELS_AUTOLOAD', $autoload);
    define('SPP_LABELS_PUBLIC_KEYS', [TEST_KEY => hex2bin(TEST_PUBLIC)]);
    define('SPP_LABELS_SHA256', $verified->sha256());
    require $reference . '/spp-labels.php';
    do_action('plugins_loaded');
    checkRelease(translate('Inventory', 'spp-poc') === 'Shop: Inventory', 'Shipped bootstrap calls the signed VM through WordPress');
    do_action('shutdown');
    checkRelease(translate('Inventory', 'spp-poc') === 'Inventory', 'Shutdown unregisters protected hooks');
    printf("PASS: published product with real WordPress %s hooks on PHP %s\n", $wp_version, PHP_VERSION);
}
printf("PASS: Phase 6 verified release and runtime consumption on PHP %s\n", PHP_VERSION);
