<?php
declare(strict_types=1);

namespace Spp\Compiler\Package;

use Spp\Format\Spb\Limits;
use Spp\Format\Spb\PackageError;
use Spp\Format\Spb\PackageReader;
use Spp\Format\Spb\ReadContext;
use Spp\Format\Spb\VerifiedPackage;
use Spp\Runtime\PackageFile;

final class Publisher
{
    public function __construct(private readonly PackageReader $reader, private readonly Limits $limits = new Limits())
    {
    }

    public function publish(string $destination, string $bytes, ReadContext $context): VerifiedPackage
    {
        $base = str_contains($destination, "\x00") ? false : realpath(dirname($destination));
        $name = basename($destination);
        if ($base === false || !is_dir($base) || $name === '' || $name === '.' || $name === '..') {
            $this->fail();
        }
        $output = $base . DIRECTORY_SEPARATOR . $name;
        $stageName = '.spp-stage-' . bin2hex(random_bytes(16));
        $stage = $base . DIRECTORY_SEPARATOR . $stageName;
        if (strlen($bytes) > $this->limits->package()) {
            throw new PackageError(PackageError::LIMIT, 'Package exceeds the staged file limit.');
        }
        $handle = @fopen($stage, 'xb');
        if ($handle === false) {
            $this->fail();
        }
        try {
            try {
                if (!@chmod($stage, 0600) || @fwrite($handle, $bytes) !== strlen($bytes) || !@fflush($handle)) {
                    $this->fail();
                }
            } finally {
                fclose($handle);
            }
            $snapshot = PackageFile::snapshot($base, $stageName, $this->limits);
            if ($snapshot !== $bytes) {
                throw new PackageError(PackageError::IO, 'Staged bytes differ from the release build.');
            }
            $verified = $this->reader->read($snapshot, $context);
            if (!@link($stage, $output)) {
                throw new PackageError(PackageError::IO, 'Could not publish to a new destination on the release filesystem.');
            }
            return $verified;
        } finally {
            @unlink($stage);
        }
    }

    private function fail(): never
    {
        throw new PackageError(PackageError::IO, 'Could not stage the release package.');
    }
}
