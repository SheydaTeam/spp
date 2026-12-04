<?php
declare(strict_types=1);

namespace Spp\Build;

use Spp\Runtime\ArtifactLoader;

final readonly class ProtectedProductConfig
{
    private function __construct(private BuildConfig $base) {}

    /** Accept the existing build settings with a product build UUID and no moduleId. */
    public static function fromArray(array $data): self
    {
        if (array_key_exists('moduleId', $data)) {
            throw new BuildInputError('The protected artifact API derives each module ID from its path.');
        }
        return new self(BuildConfig::fromArray($data + ['moduleId' => 'product']));
    }

    /** @internal */
    public function forPath(string $path): BuildConfig
    {
        $id = ArtifactLoader::artifactId($this->base->manifest->productId(), $path);
        $uuid = substr(hash('sha256', "spp-artifact-uuid\0" . $this->base->manifest->uuid() . $id, true), 0, 16);
        $uuid[6] = chr((ord($uuid[6]) & 15) | 64);
        $uuid[8] = chr((ord($uuid[8]) & 63) | 128);
        return $this->base->forModule($id, $uuid);
    }

    /** @internal */
    public function base(): BuildConfig
    {
        return $this->base;
    }
}
