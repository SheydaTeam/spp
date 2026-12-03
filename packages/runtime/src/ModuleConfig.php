<?php
declare(strict_types=1);

namespace Spp\Runtime;

use InvalidArgumentException;
use Spp\Format\ImportPolicy;
use Spp\Format\Spb\Keyring;

final class ModuleConfig
{
    private ImportPolicy $imports;

    /**
     * @param list<string> $functions
     * @param array<string, list<string>> $classes Exported class names and their public host methods.
     */
    public function __construct(
        private string $path,
        private Keyring $keys,
        private array $functions = [],
        private array $classes = [],
        ?ImportPolicy $imports = null,
        private ?string $expectedSha256 = null,
        private bool $diagnosticOffsets = false,
    ) {
        if ($expectedSha256 !== null && preg_match('/\A[0-9a-f]{64}\z/D', $expectedSha256) !== 1) {
            throw new InvalidArgumentException('Expected a lowercase hexadecimal artifact digest.');
        }
        $this->imports = $imports ?? new ImportPolicy();
    }

    public function path(): string { return $this->path; }
    public function keys(): Keyring { return $this->keys; }
    public function imports(): ImportPolicy { return $this->imports; }
    /** @return list<string> */
    public function functions(): array { return $this->functions; }
    /** @return array<string, list<string>> */
    public function classes(): array { return $this->classes; }
    public function expectedSha256(): ?string { return $this->expectedSha256; }
    public function diagnosticOffsets(): bool { return $this->diagnosticOffsets; }
}
