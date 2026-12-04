<?php
declare(strict_types=1);

use Spp\Build\ProtectedArtifactService;
use Spp\Build\ProtectedProductConfig;
use Spp\Build\ProtectedSourceUnit;
use Spp\Compiler\Package\SodiumReleaseSigner;
use Spp\Compiler\Source\SourceFile;
use Spp\Runtime\ArtifactLoader;

$repo = dirname(__DIR__, 2);
require $repo . '/Libs/vendor/autoload.php';
require $repo . '/tests/package/fixtures.php';

if ($argc !== 3 || ($plugin = realpath($argv[1])) === false || !is_file($plugin . '/persian-calendar.php')
    || file_exists($argv[2]) || !mkdir($argv[2], 0700)) {
    fwrite(STDERR, "Usage: php build-persian-calendar.php <copied plugin root> <new evidence directory>\n");
    exit(2);
}
$files = [];
$assets = [];
$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($plugin, FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $entry) {
    if ($entry->isLink() || !$entry->isFile()) {
        throw new RuntimeException('The PoC source snapshot must contain only regular files.');
    }
    $path = substr($entry->getPathname(), strlen($plugin) + 1);
    if (str_ends_with(strtolower($path), '.php')) {
        $files[$path] = new ProtectedSourceUnit(new SourceFile($path, file_get_contents($entry->getPathname())));
    } else {
        $assets[$path] = hash_file('sha256', $entry->getPathname());
    }
}
ksort($files, SORT_STRING);
ksort($assets, SORT_STRING);
$main = 'persian-calendar.php';
$units = [$files[$main], ...array_values(array_diff_key($files, [$main => true]))];
$product = ProtectedProductConfig::fromArray([
    'productId' => TEST_PRODUCT, 'buildId' => 'persian-calendar-poc-152',
    'uuid' => TEST_UUID, 'keyId' => TEST_KEY,
]);
$stream = fopen('php://memory', 'w+b');
// RFC 8032 public fixture key. Use only for the local PoC.
$secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(
    hex2bin('9d61b19deffd5a60ba844af492ec2cc44449c5697b326919703bac031cae7f60'),
));
fwrite($stream, $secret);
sodium_memzero($secret);
rewind($stream);
$signer = SodiumReleaseSigner::fromStream($stream);
fclose($stream);
$build = new ProtectedArtifactService();
try {
    $result = $build->build($product, $units, testContext()->keys(), $signer);
    $observed = [];
    foreach ($units as $unit) {
        $path = $unit->source->path;
        // Surface diagnostics for every source after the complete-set build stops at its first error.
        $diagnosticBuild = $build->build($product, [$unit], testContext()->keys(), $signer);
        $observed[] = [
            'source' => $path,
            'sourceSha256' => hash('sha256', $unit->source->contents),
            'plannedBootstrap' => $path, 'plannedPackage' => ArtifactLoader::packagePath($path),
            'individuallyAccepted' => $diagnosticBuild->isSuccessful(),
            'diagnostics' => $diagnosticBuild->diagnostics,
        ];
    }
    if ($result->isSuccessful()) {
        $build->validate($result, $product, testContext()->keys());
    } elseif ($result->manifest !== null || $result->runtime !== null || $result->deploymentFiles() !== []) {
        throw new RuntimeException('Rejected builds must expose no partial product.');
    }
    $report = [
        'buildPhp' => PHP_VERSION, 'wholeSet' => $result, 'units' => $observed,
        'nonPhpSourceDigests' => $assets, 'publishedFiles' => [],
    ];
    file_put_contents($argv[2] . '/build-report.json', json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n");
    printf("%s: complete-set Build API result for %d unchanged units on PHP %s\n",
        $result->isSuccessful() ? 'PASS' : 'BLOCKED', count($units), PHP_VERSION);
    foreach ($observed as $unit) {
        $first = $unit['diagnostics'][0] ?? null;
        printf("%s %s\n", $unit['source'], $first === null ? 'accepted' : json_encode($first, JSON_THROW_ON_ERROR));
    }
    $status = $result->isSuccessful() ? 0 : 3;
} finally {
    $signer->close();
}
exit($status);
