<?php
declare(strict_types=1);

use Spp\Build\ProtectedArtifactService;
use Spp\Build\ProtectedProductConfig;
use Spp\Build\ProtectedSourceUnit;
use Spp\Compiler\Package\SodiumReleaseSigner;
use Spp\Compiler\Source\SourceLoader;
use Spp\Runtime\ArtifactLoader;

$repo = dirname(__DIR__, 2);
require $repo . '/Libs/vendor/autoload.php';
require $repo . '/tests/package/fixtures.php';

$sourceRoot = realpath($argv[1] ?? $repo . '/example/sheyda-hamarz');
if ($argc > 2 || $sourceRoot === false || !is_dir($sourceRoot)) {
    fwrite(STDERR, "Usage: php tests/poc/build-hamarz.php [plugin-source-directory]\n");
    exit(2);
}

$files = ['Init.php', 'Utils.php', 'ApplyPrice.php', 'Panel.php'];
try {
    $sources = (new SourceLoader())->load($sourceRoot, $files);
} catch (\Spp\Compiler\CompilationException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(2);
}
$byPath = [];
foreach ($sources as $source) {
    $byPath[$source->path] = new ProtectedSourceUnit($source);
}
$units = array_map(static fn (string $path): ProtectedSourceUnit => $byPath[$path], $files);

$product = ProtectedProductConfig::fromArray([
    'productId' => TEST_PRODUCT,
    'buildId' => 'sheyda-hamarz-encoding',
    'uuid' => TEST_UUID,
    'keyId' => TEST_KEY,
]);
$keys = testContext()->keys();
$stream = fopen('php://memory', 'w+b');
$secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(
    hex2bin('9d61b19deffd5a60ba844af492ec2cc44449c5697b326919703bac031cae7f60'),
));
fwrite($stream, $secret);
sodium_memzero($secret);
rewind($stream);
$signer = SodiumReleaseSigner::fromStream($stream);
fclose($stream);

try {
    $service = new ProtectedArtifactService();
    $complete = $service->build($product, $units, $keys, $signer);
    if ($complete->isSuccessful()) {
        $service->validate($complete, $product, $keys);
        if (array_column($complete->manifest['units'], 'source') !== $files
            || count($complete->files) !== count($files) * 2
            || !isset($complete->runtime->files['spp-runtime/bootstrap.php'])) {
            throw new RuntimeException('The complete build did not emit four pairs and the Runtime entry.');
        }
        foreach ($files as $file) {
            $package = ArtifactLoader::packagePath($file);
            if (!isset($complete->files[$file], $complete->files[$package])
                || $complete->files[$file] === $byPath[$file]->source->contents) {
                throw new RuntimeException('Missing or invalid generated pair for ' . $file);
            }
            printf("VERIFIED %s -> %s\n", $file, $package);
        }
        echo "PASS: complete HamArz build verified in memory\n";
        exit(0);
    }

    if ($complete->manifest !== null || $complete->runtime !== null || $complete->deploymentFiles() !== []) {
        throw new RuntimeException('A rejected HamArz build exposed partial artifacts.');
    }
    $first = $complete->diagnostics[0];
    printf("BLOCKED complete build | %s %s:%d:%d | no deployment files\n",
        $first->code, $first->source, $first->line, $first->column);
    foreach ($units as $unit) {
        $result = $service->build($product, [$unit], $keys, $signer);
        if ($result->isSuccessful()) {
            $service->validate($result, $product, $keys);
            printf("INDIVIDUALLY ACCEPTED %s\n", $unit->source->path);
            continue;
        }
        $diagnostic = $result->diagnostics[0];
        printf("BLOCKED %s | %d diagnostics | %s at %d:%d [%s]\n",
            $unit->source->path, count($result->diagnostics), $diagnostic->code,
            $diagnostic->line, $diagnostic->column, $diagnostic->feature);
    }
} finally {
    $signer->close();
}

exit(3);
