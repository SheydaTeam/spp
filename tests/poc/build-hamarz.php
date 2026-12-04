<?php
declare(strict_types=1);

use Spp\Build\ProtectedArtifactService;
use Spp\Build\ProtectedProductConfig;
use Spp\Build\ProtectedSourceUnit;
use Spp\Compiler\Package\SodiumReleaseSigner;
use Spp\Compiler\Source\SourceFile;

$repo = dirname(__DIR__, 2);
require $repo . '/Libs/vendor/autoload.php';
require $repo . '/tests/package/fixtures.php';

$sourceRoot = $argc === 2 ? realpath($argv[1]) : $repo . '/example/sheyda-hamarz';
if ($sourceRoot === false || !is_dir($sourceRoot)) {
    fwrite(STDERR, "Usage: php tests/poc/build-hamarz.php [plugin-source-directory]\n");
    exit(2);
}

$files = ['Init.php', 'Utils.php', 'ApplyPrice.php', 'Panel.php'];
foreach ($files as $file) {
    if (!is_file($sourceRoot . '/' . $file)) {
        fwrite(STDERR, "Missing $file in $sourceRoot\n");
        exit(2);
    }
}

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

$accepted = 0;
try {
    $service = new ProtectedArtifactService();
    foreach ($files as $file) {
        $result = $service->build($product, [new ProtectedSourceUnit(new SourceFile(
            $file,
            file_get_contents($sourceRoot . '/' . $file),
        ))], $keys, $signer);
        if ($result->isSuccessful()) {
            ++$accepted;
            printf("ACCEPTED %s\n", $file);
            continue;
        }
        $first = $result->diagnostics[0] ?? null;
        printf(
            "BLOCKED %s | %d diagnostics | %s\n",
            $file,
            count($result->diagnostics),
            $first === null ? 'unknown diagnostic' : sprintf(
                '%s:%d:%d %s [%s]',
                $first->source,
                $first->line,
                $first->column,
                $first->message,
                $first->feature,
            ),
        );
    }
} finally {
    $signer->close();
}

printf("%d/%d HamArz units accepted by the current source profile\n", $accepted, count($files));
exit($accepted === count($files) ? 0 : 3);
