<?php
declare(strict_types=1);

namespace Spp\Compiler\Package;

use Spp\Format\InvalidBytecode;
use Spp\Format\Spb\Container;
use Spp\Format\Spb\Limits;
use Spp\Format\Spb\Manifest;
use Spp\Format\Spb\PackageError;
use Spp\Format\Spb\PackageReader;
use Spp\Format\Spb\ReadContext;
use Spp\Format\Spb\VerifiedPackage;
use Spp\Format\Verifier;
use Throwable;

interface ReleaseSigner
{
    public function publicKey(): string;

    public function sign(string $message): string;
}

final class PackageBuilder
{
    public function __construct(
        private readonly PackageReader $reader,
        private readonly Limits $limits = new Limits(),
    ) {
    }

    /** @param array<string, string> $bytecode */
    public function build(array $bytecode, Manifest $manifest, string $keyId, ReleaseSigner $signer, ReadContext $context): string
    {
        return $this->buildVerified($bytecode, $manifest, $keyId, $signer, $context)[0];
    }

    /** @param array<string, string> $bytecode @return array{string, VerifiedPackage} */
    public function buildVerified(
        array $bytecode, Manifest $manifest, string $keyId, ReleaseSigner $signer, ReadContext $context,
    ): array
    {
        if ($manifest->productId() !== $context->keys()->productId()) {
            throw new PackageError(PackageError::SIGNING, 'Release manifest product differs from trusted configuration.');
        }
        $expected = $context->keys()->publicKey($keyId);
        try {
            $public = $signer->publicKey();
        } catch (Throwable) {
            throw new PackageError(PackageError::SIGNING, 'Could not read the release signer public key.');
        }
        if (!hash_equals($expected, $public)) {
            throw new PackageError(PackageError::SIGNING, 'Release signing key does not match its configured public key.');
        }
        try {
            (new Verifier())->verify($bytecode, $context->imports());
        } catch (InvalidBytecode $error) {
            throw new PackageError(PackageError::BYTECODE, 'Release bytecode failed static verification.');
        }

        [$header, $body] = Container::prepare($manifest, $keyId, $bytecode, $this->limits);
        try {
            $signature = $signer->sign(Container::DOMAIN . $header);
        } catch (Throwable $error) {
            throw new PackageError(PackageError::SIGNING, 'Ed25519 release signing failed.');
        }
        if (strlen($signature) !== Container::SIGN_SIZE) {
            throw new PackageError(PackageError::SIGNING, 'The signer returned an invalid signature envelope.');
        }
        $bytes = $header . substr($body, 0, -Container::SIGN_SIZE) . $signature;
        return [$bytes, $this->reader->read($bytes, $context)];
    }
}
