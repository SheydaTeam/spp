<?php
declare(strict_types=1);

namespace Spp\Compiler\Package;

use SensitiveParameter;
use Spp\Format\Spb\PackageError;
use Throwable;

final class SodiumReleaseSigner implements ReleaseSigner
{
    private ?string $secret;
    private readonly string $public;

    private function __construct(#[SensitiveParameter] string &$secret)
    {
        $this->public = sodium_crypto_sign_publickey_from_secretkey($secret);
        $this->secret = $secret;
    }

    /** @param resource $stream The release process supplies a raw 64-byte secret key through this stream. */
    public static function fromStream($stream): self
    {
        if (!function_exists('sodium_crypto_sign_detached') || !function_exists('sodium_crypto_sign_publickey_from_secretkey')
            || !function_exists('sodium_memzero')) {
            throw new PackageError(PackageError::CRYPTO, 'The release environment needs native Sodium signing.');
        }
        if (!is_resource($stream) || get_resource_type($stream) !== 'stream') {
            throw new PackageError(PackageError::SIGNING, 'A readable release key stream is required.');
        }
        $secret = @stream_get_contents($stream, 65);
        try {
            if ($secret === false || strlen($secret) !== 64) {
                throw new PackageError(PackageError::SIGNING, 'Expected a raw 64-byte Ed25519 signing key.');
            }
            return new self($secret);
        } catch (Throwable $error) {
            throw new PackageError(PackageError::SIGNING, 'Could not initialize the release signing key.');
        } finally {
            if (is_string($secret)) {
                sodium_memzero($secret);
            }
        }
    }

    public function publicKey(): string
    {
        return $this->public;
    }

    public function sign(string $message): string
    {
        if ($this->secret === null) {
            throw new PackageError(PackageError::SIGNING, 'The release signer is closed.');
        }
        return sodium_crypto_sign_detached($message, $this->secret);
    }

    public function close(): void
    {
        if (isset($this->secret)) {
            sodium_memzero($this->secret);
        }
    }

    public function __destruct()
    {
        $this->close();
    }

    public function __debugInfo(): array
    {
        return ['provider' => 'Sodium', 'open' => isset($this->secret)];
    }

    public function __serialize(): array
    {
        throw new PackageError(PackageError::SIGNING, 'Release signers cannot be serialized.');
    }

    public function __unserialize(array $data): void
    {
        throw new PackageError(PackageError::SIGNING, 'Release signers cannot be unserialized.');
    }

    private function __clone()
    {
    }
}
