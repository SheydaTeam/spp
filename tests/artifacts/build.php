<?php
declare(strict_types=1);

use Spp\Build\BuildInputError;
use Spp\Build\ProtectedArtifactService;
use Spp\Build\BuildService;
use Spp\Build\ProtectedArtifactSet;
use Spp\Build\ProtectedProductConfig;
use Spp\Build\ProtectedSourceUnit;
use Spp\Compiler\Package\SodiumReleaseSigner;
use Spp\Compiler\Package\PackageBuilder;
use Spp\Compiler\Source\SourceFile;
use Spp\Format\Spb\Keyring;
use Spp\Format\ModuleCodec;
use Spp\Format\Spb\Manifest;
use Spp\Format\Spb\PackageReader;
use Spp\Format\Spb\Range;
use Spp\Format\Spb\Version;
use Spp\Runtime\Crypto\PurePhpEd25519;
use Spp\Runtime\ModuleConfig;

$root = dirname(__DIR__, 2);
require $root . '/Libs/vendor/autoload.php';
require $root . '/tests/package/fixtures.php';

function confirm(bool $result, string $message): void
{
    if (!$result) {
        throw new RuntimeException($message);
    }
}

function publishFixture(ProtectedArtifactSet $set, string $dir): void
{
    foreach ($set->deploymentFiles() as $path => $bytes) {
        $file = $dir . '/' . $path;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0700, true);
        }
        confirm(file_put_contents($file, $bytes) === strlen($bytes), 'Fixture file write failed.');
    }
    file_put_contents($dir . '/report.json', json_encode($set, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n");
}

if ($argc !== 2 || !mkdir($argv[1], 0700)) {
    exit(2);
}
$base = ['productId' => TEST_PRODUCT, 'buildId' => 'artifact-v1', 'uuid' => TEST_UUID, 'keyId' => TEST_KEY];
$product = ProtectedProductConfig::fromArray($base);
$keys = testContext()->keys();
$stream = fopen('php://memory', 'w+b');
$seed = hex2bin('9d61b19deffd5a60ba844af492ec2cc44449c5697b326919703bac031cae7f60');
$secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($seed));
fwrite($stream, $secret);
rewind($stream);
$signer = SodiumReleaseSigner::fromStream($stream);
fclose($stream);

$pluginSource = <<<'SOURCE'
<?php
/**
 * Plugin Name: SPP Protected Fixture
 * Description: Independent artifact metadata test.
 * Requires PHP: 8.0
 * Version: 1.2.3
 * Text Domain: spp-artifact-fixture
 * License: ISC
 */
// Internal note for the fixture source.
declare(strict_types=1);
namespace Fixture\Plugin;
function label(): string { return 'plugin-value'; }
SOURCE;
$plugin = new ProtectedSourceUnit(new SourceFile('plugin.php', $pluginSource), ['Fixture\Plugin\label']);
$z = new ProtectedSourceUnit(new SourceFile('Z/Admin.php', <<<'SOURCE'
<?php
declare(strict_types=1);
namespace Fixture\Z;
use function Fixture\Z\format as decorate;
function format(): string { return 'nested-z'; }
function label(): string { return decorate(); }
SOURCE), ['Fixture\Z\label']);
$a = new ProtectedSourceUnit(new SourceFile('A/Admin.PHP', <<<'SOURCE'
<?php
declare(strict_types=1);
namespace Fixture\A;
final class Box {
    private string $label;
    public function __construct(string $label) { $this->label = $label; }
    public function label(): string { return $this->label; }
}
SOURCE), [], ['Fixture\A\Box' => ['label']]);
$service = new ProtectedArtifactService();
try {
    $single = $service->build($product, [$plugin], $keys, $signer);
    confirm($single->isSuccessful(), 'Single artifact set ' . json_encode($single));
    $service->validate($single, $product, $keys);
    foreach (['', 'declare(strict_types=0);'] as $directive) {
        $unit = new ProtectedSourceUnit(new SourceFile($plugin->source->path,
            str_replace('declare(strict_types=1);', $directive, $pluginSource)), $plugin->functions);
        $optional = $service->build($product, [$unit], $keys, $signer);
        confirm($optional->isSuccessful(), 'A protected source can omit strict types or explicitly disable it.');
        $service->validate($optional, $product, $keys);
        confirm($optional->files['plugin.php'] === $single->files['plugin.php'],
            'The generated bootstrap is independent of the source typing mode.');
        confirm($optional->files['plugin.spb'] !== $single->files['plugin.spb'],
            'The package records a different typing mode for the source unit.');
    }
    confirm(array_keys($single->files) === ['plugin.php', 'plugin.spb'], 'Single artifact names.');
    confirm(!str_contains($single->files['plugin.php'], 'Internal note')
        && !str_contains($single->files['plugin.php'], 'plugin-value')
        && !preg_match('/\beval\s*\(/', $single->files['plugin.php']), 'Bootstrap only loads its artifact.');
    confirm($single->manifest['units'][0]['wordPressHeaders']['License'] === 'ISC', 'Plugin metadata recorded.');
    confirm($single->manifest['units'][0]['wordPressGuard'] === false, 'A source without the access guard records none.');
    $guardedPlugin = new ProtectedSourceUnit(new SourceFile('guarded-plugin.php', str_replace(
        "namespace Fixture\\Plugin;",
        "namespace Fixture\\Plugin;\nif (!defined('ABSPATH')) { exit; }",
        $pluginSource)), ['Fixture\\Plugin\\label']);
    $guardedSet = $service->build($product, [$guardedPlugin], $keys, $signer);
    confirm($guardedSet->isSuccessful() && $guardedSet->manifest['units'][0]['wordPressGuard'] === true,
        'The WordPress access guard is accepted and recorded.');
    confirm(str_contains($guardedSet->files['guarded-plugin.php'], "if (!defined('ABSPATH')) { exit; }"),
        'The access guard is preserved as native glue.');
    $service->validate($guardedSet, $product, $keys);
    publishFixture($single, $argv[1] . '/single');
    $config = $product->forPath('plugin.php');
    $verified = (new BuildService())->verifyArtifact($single->files['plugin.spb'], $config, $keys,
        new ModuleConfig('plugin.spb', $keys, ['Fixture\Plugin\label']));
    $current = $verified->manifest();
    $future = new Version(2, 0, 0);
    $futureManifest = new Manifest($current->productId(), $current->uuid(), new Range($future, $future),
        $current->php(), $current->compiler(), $current->buildId());
    $futurePackage = (new PackageBuilder(new PackageReader(new PurePhpEd25519())))->build(
        ModuleCodec::encode($verified->module()->module), $futureManifest, TEST_KEY, $signer, testContext($future),
    );
    file_put_contents($argv[1] . '/future.spb', $futurePackage);

    $multi = $service->build($product, [$z, $plugin, $a], $keys, $signer);
    confirm($multi->isSuccessful(), 'Independent artifact set ' . json_encode($multi));
    $service->validate($multi, $product, $keys);
    confirm(array_column($multi->manifest['units'], 'source') === ['Z/Admin.php', 'plugin.php', 'A/Admin.PHP'], 'Caller order.');
    confirm(array_keys($multi->files) === ['Z/Admin.php', 'Z/Admin.spb', 'plugin.php', 'plugin.spb', 'A/Admin.PHP', 'A/Admin.spb'],
        'Separate pairs retain case and basename.');
    confirm($multi->manifest['runtime']['entryPoint'] === 'spp-runtime/bootstrap.php'
        && $multi->manifest['runtime']['formats'] === ['spb-1.0']
        && $multi->manifest['runtime']['version'] === '1.0.0'
        && count(array_filter(array_keys($multi->runtime->files), static fn ($path) => $path === 'spp-runtime/bootstrap.php')) === 1,
        'One shared runtime with compatibility metadata.');
    $repeat = $service->build($product, [$z, $plugin, $a], $keys, $signer);
    confirm($multi->manifest === $repeat->manifest && $multi->deploymentFiles() === $repeat->deploymentFiles(), 'Deterministic build.');
    publishFixture($multi, $argv[1] . '/multi');
    $otherProduct = ProtectedProductConfig::fromArray(['productId' => 'other-fixture'] + $base);
    $other = $service->build($otherProduct, [$plugin], new Keyring('other-fixture', $keys->publicKeys()), $signer);
    confirm($other->isSuccessful(), 'Second product build.');
    publishFixture($other, $argv[1] . '/other');

    $weak = new ProtectedSourceUnit(new SourceFile('Weak.php', <<<'SOURCE'
<?php
namespace Fixture\Weak;
function toInt(int $value): int { return $value; }
function argument(): int { return toInt("42"); }
function returned(): int { return "34"; }
final class Box {
    private string $value;
    public function __construct() { $this->value = 7; }
    public function value(): string { return $this->value; }
}
SOURCE), ['Fixture\Weak\argument', 'Fixture\Weak\returned'], ['Fixture\Weak\Box' => ['value']]);
    $weakSet = $service->build($product, [$weak], $keys, $signer);
    confirm($weakSet->isSuccessful(), 'Weak artifact build ' . json_encode($weakSet));
    $service->validate($weakSet, $product, $keys);
    publishFixture($weakSet, $argv[1] . '/weak');

    $wp = json_decode(file_get_contents($root . '/tests/build/wordpress.json'), true, 16, JSON_THROW_ON_ERROR)['build'];
    unset($wp['moduleId']);
    $wpProduct = ProtectedProductConfig::fromArray($wp);
    $label = new ProtectedSourceUnit(
        new SourceFile('Labels.php', file_get_contents($root . '/packages/test-fixtures/wordpress/LabelFilter.php')),
        [], ['Sheyda\Spp\Fixture\LabelFilter' => ['register', 'unregister']],
    );
    $wordpress = $service->build($wpProduct, [$label], $keys, $signer);
    confirm($wordpress->isSuccessful(), 'WordPress bridge artifact build.');
    publishFixture($wordpress, $argv[1] . '/wordpress');

    foreach ([$multi, $other] as $set) {
        foreach ($set->deploymentFiles() as $bytes) {
            confirm(!str_contains($bytes, $secret) && !str_contains($bytes, bin2hex($secret))
                && !str_contains($bytes, $seed) && !str_contains($bytes, bin2hex($seed)), 'Signing secret leaked.');
        }
        confirm(!str_contains(json_encode($set, JSON_THROW_ON_ERROR), $argv[1]), 'No physical workspace path.');
    }
    $cross = new ProtectedSourceUnit(new SourceFile('cross.php', <<<'SOURCE'
<?php
declare(strict_types=1);
namespace Fixture\Cross;
use function Fixture\Z\label;
function read(): string { return label(); }
SOURCE));
    $invalidDirective = new ProtectedSourceUnit(new SourceFile('invalid-directive.php', "<?php\ndeclare(ticks=1);\nnamespace Fixture;"));
    $guarded = new ProtectedSourceUnit(new SourceFile('guarded.php', "<?php\nif (!defined('ABSPATH')) { exit; }\n"));
    $failed = $service->build($product, [$invalidDirective, $guarded], $keys, $signer);
    confirm(!$failed->isSuccessful() && $failed->manifest === null && $failed->runtime === null
        && $failed->deploymentFiles() === [] && count($failed->diagnostics) === 1, 'Source profile failure is atomic.');
    $diagnostic = $failed->diagnostics[0];
    confirm($diagnostic->code === 'SPP_C_DECLARATION' && $diagnostic->stage === 'compile' && $diagnostic->feature === 'source'
        && $diagnostic->source === 'invalid-directive.php' && $diagnostic->line === 2 && $diagnostic->column === 1
        && $diagnostic->message === 'The source has an unsupported opening tag or file directive.',
        'The first source profile error describes the invalid directive with its original code and range.');

    $failed = $service->build($product, [$guarded, $invalidDirective], $keys, $signer);
    $diagnostic = $failed->diagnostics[array_key_last($failed->diagnostics)];
    confirm(!$failed->isSuccessful() && $failed->deploymentFiles() === [] && $diagnostic->code === 'SPP_C_DECLARATION'
        && $diagnostic->source === 'guarded.php' && $diagnostic->feature === 'namespace' && $diagnostic->line === 1
        && $diagnostic->message === 'A namespace declaration or import is missing or invalid.',
        'The namespace diagnostic remains visible when the guarded source is first.');

    $same = new ProtectedSourceUnit(new SourceFile('duplicate.php', $pluginSource));
    $caseOnly = new ProtectedSourceUnit(new SourceFile('z/admin.php', $pluginSource));
    $badExport = new ProtectedSourceUnit($plugin->source, ['Fixture\Plugin\unknown']);
    foreach ([
        [$z, $cross], [$plugin, $same], [$z, $caseOnly], [$badExport],
        [new ProtectedSourceUnit(new SourceFile('spp-runtime/entry.php', $pluginSource))],
    ] as $units) {
        $failed = $service->build($product, $units, $keys, $signer);
        confirm(!$failed->isSuccessful() && $failed->diagnostics !== [] && $failed->deploymentFiles() === [], 'Atomic failure.');
        if ($units === [$z, $cross]) {
            confirm($failed->diagnostics[0]->source === 'cross.php', 'Cross-file reference diagnostic.');
        }
    }
    $sentinel = $argv[1] . '/never-executed';
    $source = new SourceFile('not-supported.php', '<?php declare(strict_types=1); namespace Fixture; file_put_contents('
        . var_export($sentinel, true) . ', "unexpected");');
    $failed = $service->build($product, [new ProtectedSourceUnit($source)], $keys, $signer);
    confirm(!$failed->isSuccessful() && !file_exists($sentinel), 'Source is data-only.');

    try {
        $productFiles = $multi->files;
        $productFiles['plugin.php'] = '<?php return null;';
        $service->validate(new ProtectedArtifactSet($multi->manifest, $productFiles, $multi->runtime), $product, $keys);
        throw new RuntimeException('Unexpected acceptance of changed bootstrap.');
    } catch (BuildInputError) {
        // Generated PHP must exactly match the trusted module mapping.
    }
} finally {
    $signer->close();
    sodium_memzero($secret);
    sodium_memzero($seed);
}
printf("PASS: generated artifact sets, loader mappings, headers, deterministic bundle and rejection tests on PHP %s\n", PHP_VERSION);
