<?php
declare(strict_types=1);

use Spp\Format\Spb\PackageError;
use Spp\Format\Spb\PackageReader;
use Spp\Runtime\Crypto\PurePhpEd25519;

if ($argc !== 2) {
    exit(2);
}
$root = dirname(__DIR__, 2);
require $argv[1] . '/packages/runtime/autoload.php';
require $root . '/tests/package/fixtures.php';
try {
    (new PackageReader(new PurePhpEd25519()))->read(file_get_contents($root . '/tests/package/golden.spb'), testContext());
} catch (PackageError $error) {
    if ($error->errorCode() === PackageError::CRYPTO && $error->authenticatedContext() === []) {
        printf("PASS: isolated runtime fails closed without its provider on PHP %s\n", PHP_VERSION);
        exit;
    }
    throw $error;
}
throw new RuntimeException('Expected the missing provider to prevent verification.');
