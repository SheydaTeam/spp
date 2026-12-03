<?php
declare(strict_types=1);

namespace Spp\Build;

use JsonSerializable;

final readonly class BuildDiagnostic implements JsonSerializable
{
    public function __construct(
        public string $code,
        public string $stage,
        public string $message,
        public ?string $source = null,
        public ?int $line = null,
        public ?int $column = null,
        public ?string $feature = null,
        public ?string $remediation = null,
    ) {
    }

    public function jsonSerialize(): array
    {
        return ['severity' => 'error'] + get_object_vars($this);
    }
}

final readonly class BuildArtifact
{
    /** @param array<string, mixed> $manifest */
    public function __construct(public string $packageBytes, public array $manifest)
    {
    }
}

final readonly class BuildResult implements JsonSerializable
{
    /** @param list<BuildDiagnostic> $diagnostics */
    public function __construct(public ?BuildArtifact $artifact, public array $diagnostics = [])
    {
    }

    public function isSuccessful(): bool
    {
        return $this->artifact !== null;
    }

    public function jsonSerialize(): array
    {
        return [
            'apiVersion' => BuildService::API_VERSION,
            'success' => $this->isSuccessful(),
            'manifest' => $this->artifact?->manifest,
            'diagnostics' => $this->diagnostics,
        ];
    }
}
