<?php
declare(strict_types=1);

namespace Spp\Build;

use JsonSerializable;

final readonly class RuntimeDistribution
{
    /** @param array<string, string> $files */
    public function __construct(public array $manifest, public array $files) {}
}

final readonly class ProtectedArtifactSet implements JsonSerializable
{
    /** @param array<string, string> $files @param list<BuildDiagnostic> $diagnostics */
    public function __construct(
        public ?array $manifest, public array $files, public ?RuntimeDistribution $runtime, public array $diagnostics = [],
    ) {}

    public function isSuccessful(): bool
    {
        return $this->manifest !== null && $this->runtime !== null;
    }

    /** @return array<string, string> Deployment-relative paths to bytes. */
    public function deploymentFiles(): array
    {
        return $this->files + ($this->runtime?->files ?? []);
    }

    public function jsonSerialize(): array
    {
        return ['success' => $this->isSuccessful(), 'manifest' => $this->manifest, 'diagnostics' => $this->diagnostics];
    }
}
