<?php
declare(strict_types=1);

namespace Spp\Format\Spb;

use Spp\Format\InvalidBytecode;
use Spp\Format\VerifiedModule;
use Spp\Format\Verifier;
use Throwable;

interface SignatureVerifier
{
    public function verify(string $signature, string $message, string $publicKey): bool;
}

final class VerifiedPackage
{
    /** @param array<string, int> $sizes */
    public function __construct(
        private Manifest $manifest,
        private string $keyId,
        private string $digest,
        private array $sizes,
        private VerifiedModule $module,
    ) {
    }

    public function manifest(): Manifest { return $this->manifest; }
    public function keyId(): string { return $this->keyId; }
    public function sha256(): string { return $this->digest; }
    /** @return array<string, int> */
    public function sectionSizes(): array { return $this->sizes; }
    public function module(): VerifiedModule { return $this->module; }
}

final class PackageReader
{
    private Limits $limits;

    public function __construct(private SignatureVerifier $verifier, ?Limits $limits = null)
    {
        $this->limits = $limits ?? new Limits();
    }

    public function read(string $snapshot, ReadContext $context): VerifiedPackage
    {
        $header = Container::inspect($snapshot, $this->limits);
        $key = $context->keys()->publicKey($header->keyId);
        $sections = [];
        $sizes = [];
        foreach ($header->directory as $type => $entry) {
            $name = Section::NAMES[$type];
            $payload = substr($snapshot, $entry->offset, $entry->length);
            if ($type !== Section::SIGN && !hash_equals($entry->digest, hash('sha256', $payload, true))) {
                throw new PackageError(PackageError::DIGEST, 'A stored section digest did not match.');
            }
            $sizes[$name] = $entry->length;
            $sections[$name] = $payload;
        }

        try {
            $valid = $this->verifier->verify($sections['SIGN'], Container::DOMAIN . $header->bytes, $key);
        } catch (Throwable $error) {
            throw new PackageError(PackageError::CRYPTO, 'The Ed25519 verifier could not complete verification.');
        }
        if (!$valid) {
            throw new PackageError(PackageError::SIGNATURE, 'Package signature did not verify.');
        }

        if ($header->productId !== $context->keys()->productId()) {
            throw new PackageError(PackageError::COMPATIBILITY, 'Signed package belongs to a different product.');
        }
        $manifest = Container::manifest($sections['META'], $header);
        $identity = [
            'productId' => $manifest->productId(),
            'packageUuid' => Uuid::format($manifest->uuid()),
            'compilerVersion' => (string) $manifest->compiler(),
            'buildId' => $manifest->buildId(),
        ];
        if (!$manifest->runtime()->contains($context->runtime()) || !$manifest->php()->contains($context->php())) {
            throw new PackageError(PackageError::COMPATIBILITY, 'Signed package does not support this runtime or PHP version.', $identity);
        }
        unset($sections['SIGN'], $sections['META']);
        try {
            $module = (new Verifier())->verify($sections, $context->imports());
        } catch (InvalidBytecode $error) {
            throw new PackageError(PackageError::BYTECODE, 'Signed package bytecode failed static verification.', $identity);
        }
        return new VerifiedPackage($manifest, $header->keyId, hash('sha256', $snapshot), $sizes, $module);
    }
}
