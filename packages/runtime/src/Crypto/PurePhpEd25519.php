<?php
declare(strict_types=1);

namespace Spp\Runtime\Crypto;

use Spp\Format\Spb\PackageError;
use Spp\Format\Spb\SignatureVerifier;

final class PurePhpEd25519 implements SignatureVerifier
{
    private const PROVIDER = __DIR__ . '/../../vendor/sodium-compat-1.25.1';

    public function verify(string $signature, string $message, string $publicKey): bool
    {
        if (strlen($signature) !== 64 || strlen($publicKey) !== 32) {
            return false;
        }
        $this->loadProvider();
        $previous = \SppSodium1251_VerificationState::$fastMult;
        try {
            return \SppSodium1251_ParagonIE_Sodium_Core_Ed25519::verify_detached($signature, $message, $publicKey);
        } catch (\SppSodium1251_SodiumException $invalid) {
            return false;
        } finally {
            \SppSodium1251_VerificationState::$fastMult = $previous;
        }
    }

    private function loadProvider(): void
    {
        if (class_exists(\SppSodium1251_ParagonIE_Sodium_Core_Ed25519::class, false)
            && class_exists(\SppSodium1251_VerificationState::class, false)) {
            return;
        }
        $files = [
            'VerificationState.php', 'SodiumException.php', 'Core/Util.php',
            'Core/Curve25519/Fe.php', 'Core/Curve25519/Ge/Cached.php', 'Core/Curve25519/Ge/P1p1.php',
            'Core/Curve25519/Ge/P2.php', 'Core/Curve25519/Ge/P3.php', 'Core/Curve25519/Ge/Precomp.php',
            'Core/Curve25519/H.php', 'Core/Curve25519.php', 'Core/Ed25519.php',
        ];
        foreach ($files as $file) {
            $path = self::PROVIDER . '/' . $file;
            if (!is_file($path) || !is_readable($path)) {
                throw new PackageError(PackageError::CRYPTO, 'The bundled Ed25519 provider is unavailable.');
            }
        }
        foreach ($files as $file) {
            require_once self::PROVIDER . '/' . $file;
        }
    }
}
