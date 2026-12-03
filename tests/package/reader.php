<?php
declare(strict_types=1);

use Spp\Format\Spb\Container;
use Spp\Format\Spb\Keyring;
use Spp\Format\Spb\Limits;
use Spp\Format\Spb\PackageError;
use Spp\Format\Spb\PackageReader;
use Spp\Format\Spb\ReadContext;
use Spp\Format\Spb\SignatureVerifier;
use Spp\Format\Spb\Uuid;
use Spp\Format\Spb\Version;
use Spp\Runtime\Crypto\PurePhpEd25519;
use Spp\Runtime\PackageFile;

require dirname(__DIR__, 2) . '/packages/runtime/autoload.php';
require __DIR__ . '/fixtures.php';

function check(bool $result, string $message): void
{
    if (!$result) {
        throw new RuntimeException($message);
    }
}

function reject(callable $call, ?string $code = null): void
{
    try {
        $call();
    } catch (PackageError $error) {
        check($code === null || $error->errorCode() === $code,
            'Expected ' . $code . ', got ' . $error->errorCode() . ' ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('Modified or malformed package was accepted.');
}

function alter(string $bytes, int $offset, string $replacement): string
{
    return substr_replace($bytes, $replacement, $offset, strlen($replacement));
}

try {
    $isolated = ($argv[1] ?? '') === '--no-native';
    if ($isolated) {
        foreach (['sodium_crypto_sign_verify_detached', 'openssl_verify', 'openssl_pkey_get_public'] as $function) {
            check(!function_exists($function), 'A native verification facility was callable.');
        }
    }
    $provider = new PurePhpEd25519();
    $public = hex2bin(TEST_PUBLIC);
    $signature = hex2bin('e5564300c360ac729086e2cc806e828a84877f1eb8e5d974d873e065224901555fb'
        . '8821590a33bacc61e39701cf9b46bd25bf5f0595bbe24655141438e7a100b');
    check($provider->verify($signature, '', $public), 'RFC 8032 empty-message signature failed.');
    $public2 = hex2bin('3d4017c3e843895a92b70aa74d1b7ebc9c982ccf2ec4968cc0cd55f12af4660c');
    $signature2 = hex2bin('92a009a9f0d4cab8720e820b5f642540a2b27b5416503f8fb3762223ebdb69da'
        . '085ac1e43e15996e458f3613d0f11d8c387b2eaeb4302aeeb00d291612bb0c00');
    check($provider->verify($signature2, "\x72", $public2), 'RFC 8032 one-byte message failed.');
    check(!$provider->verify($signature, 'x', $public)
        && !$provider->verify($signature, '', $public2)
        && !$provider->verify($signature, '', str_repeat("\x00", 32))
        && !$provider->verify(substr($signature, 1), '', $public)
        && !$provider->verify($signature, '', substr($public, 1))
        && !$provider->verify(alter($signature, 32, str_repeat("\xff", 32)), '', $public)
        && !class_exists('ParagonIE_Sodium_Compat', false), 'Invalid Ed25519 input or global facade was accepted.');

    $file = $argv[$isolated ? 2 : 1] ?? __DIR__ . '/golden.spb';
    $golden = PackageFile::snapshot(dirname($file), basename($file));
    $reader = new PackageReader($provider);
    $context = testContext();
    $read = static fn (string $bytes) => $reader->read($bytes, $context);
    $ok = $read($golden);
    check($ok->manifest()->productId() === TEST_PRODUCT
        && Uuid::format($ok->manifest()->uuid()) === TEST_UUID
        && $ok->manifest()->buildId() === 'golden-1'
        && $ok->keyId() === TEST_KEY
        && count($ok->module()->module->functions) === 1, 'Unexpected golden package metadata or bytecode.');
    $header = Container::inspect($golden, new Limits());
    check(hash('sha256', $golden) === trim(file_get_contents(__DIR__ . '/golden.sha256')), 'Golden SPB hash changed.');
    check(bin2hex(substr($golden, 0, 12)) === '535042000d0a1a0a00010000', 'Magic or network byte order changed.');
    $directory = Container::BASE_SIZE + strlen(TEST_PRODUCT) + strlen(TEST_KEY);
    $length = strlen($golden);
    for ($offset = 0; $offset < $length; ++$offset) {
        reject(static fn () => $read(substr($golden, 0, $offset)));
        // One distinct mutation of every stored byte, including every signed header field and digest.
        reject(static fn () => $read(alter($golden, $offset, chr(ord($golden[$offset]) ^ 1))));
    }
    foreach ([
        [8, "\xff\xff", PackageError::FORMAT],
        [12, "\xff\xff\xff\xff", PackageError::FORMAT],
        [16, "\x00\x00\x00\x01", PackageError::FORMAT],
        [20, "\xff\xff", PackageError::FORMAT],
        [64, "\x00\x09", PackageError::FORMAT],
        [$directory, "\x00\x00\x00\x07", PackageError::FORMAT],
        [$directory, "\x00\x00\x00\x09", PackageError::FORMAT],
        [$directory, "\xff\xff\xff\xff", PackageError::FORMAT],
        [$directory + 4, "\x00\x00\x00\x01", PackageError::FORMAT],
        [$directory + 8, "\xff\xff\xff\xff", PackageError::FORMAT],
        [$directory + 12, "\xff\xff\xff\xff", PackageError::LIMIT],
        [$directory + 48 + 8, pack('N', $header->directory[1]->offset), PackageError::FORMAT],
        [$header->directory[1]->offset, "\xff", PackageError::DIGEST],
        [66 + strlen(TEST_PRODUCT), 'x', PackageError::SIGNATURE],
        [$length - 1, chr(ord($golden[$length - 1]) ^ 4), PackageError::SIGNATURE],
    ] as [$offset, $value, $error]) {
        reject(static fn () => $read(alter($golden, $offset, $value)), $error);
    }
    reject(static fn () => $read($golden . "\x00"), PackageError::FORMAT);
    reject(static fn () => (new PackageReader($provider, new Limits($length - 1)))->read($golden, $context), PackageError::LIMIT);
    reject(static fn () => $reader->read($golden, testContext(new Version(2, 0, 0))), PackageError::COMPATIBILITY);
    reject(static fn () => $reader->read($golden, testContext(null, new Version(8, 6, 0))), PackageError::COMPATIBILITY);
    reject(static fn () => $reader->read($golden, new ReadContext(new Keyring('other-product', [TEST_KEY => $public]), new Version(1, 0, 0))),
        PackageError::COMPATIBILITY);
    $unauth = alter($golden, 52, "\xff\xff");
    reject(static fn () => $reader->read($unauth, testContext(new Version(2, 0, 0))), PackageError::SIGNATURE);
    foreach ([[$golden, TEST_PRODUCT], [$unauth, null]] as [$bytes, $expectedIdentity]) {
        try {
            $reader->read($bytes, testContext(new Version(2, 0, 0)));
            throw new RuntimeException('An incompatible or unauthenticated package was accepted.');
        } catch (PackageError $error) {
            check(($error->authenticatedContext()['productId'] ?? null) === $expectedIdentity,
                'Untrusted identities must never be attached to package errors.');
        }
    }
    $missing = new class implements SignatureVerifier {
        public function verify(string $signature, string $message, string $publicKey): bool
        {
            throw new RuntimeException('Simulated missing verifier.');
        }
    };
    reject(static fn () => (new PackageReader($missing))->read($golden, $context), PackageError::CRYPTO);

    // Reproducible, bounded mutation corpus independent of PHP's random number implementation.
    for ($case = 0; $case < 128; ++$case) {
        $pattern = hash('sha256', 'SPB-1.0-fixture-' . $case, true);
        $offset = unpack('n', substr($pattern, 0, 2))[1] % $length;
        $part = substr($pattern, 2, min(1 + (ord($pattern[31]) % 16), $length - $offset));
        if (substr($golden, $offset, strlen($part)) === $part) {
            $part[0] = chr(ord($part[0]) ^ 1);
        }
        reject(static fn () => $read(alter($golden, $offset, $part)));
        reject(static fn () => $read($pattern));
    }
    printf("PASS: RFC 8032 vectors, golden SPB, %d malformed or tampered inputs on PHP %s%s\n",
        2 * $length + 256, PHP_VERSION, $isolated ? ' with native verification functions disabled' : '');
} catch (RuntimeException $failure) {
    fwrite(STDERR, $failure->getMessage() . "\n");
    exit(1);
}
