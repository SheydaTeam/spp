<?php
declare(strict_types=1);

namespace Spp\Build;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Spp\Compiler\Package\Publisher;
use Spp\Format\Spb\ReadContext;

/** @internal Publish a complete release under a trusted local directory. */
final class ProductPublisher
{
    public function __construct(private readonly Publisher $packages)
    {
    }

    public function publish(BuildRequest $request, string $bytes, ReadContext $context, string $destination): void
    {
        $parent = str_contains($destination, "\0") ? false : realpath(dirname($destination));
        $name = basename($destination);
        if ($parent === false || !is_dir($parent) || preg_match('/\A[A-Za-z0-9_][A-Za-z0-9._-]*\z/D', $name) !== 1) {
            throw new BuildIoError('Choose a new release directory under an existing local parent.');
        }
        $target = $parent . DIRECTORY_SEPARATOR . $name;
        $stage = $parent . DIRECTORY_SEPARATOR . '.spp-product-' . bin2hex(random_bytes(16));
        if (!@mkdir($stage, 0700)) {
            throw new BuildIoError('Could not create the private release staging directory.');
        }
        try {
            $package = $stage . '/' . $request->config->packagePath();
            $this->parents($package);
            $this->packages->publish($package, $bytes, $context);
            if (!@chmod($package, 0644)) {
                throw new BuildIoError('Could not set the published package permissions.');
            }
            foreach ($request->passThrough as $path => $contents) {
                $file = $stage . '/' . $path;
                $this->parents($file);
                if (@file_put_contents($file, $contents) !== strlen($contents) || !@chmod($file, 0644)) {
                    throw new BuildIoError('Could not stage a pass-through file.');
                }
            }
            $this->commit($parent, $target, $stage);
        } finally {
            if (is_dir($stage)) {
                $this->cleanup($stage);
            }
        }
    }

    private function parents(string $path): void
    {
        $parent = dirname($path);
        if (!is_dir($parent) && !@mkdir($parent, 0755, true)) {
            throw new BuildIoError('Could not create a directory in the staged release.');
        }
    }

    private function commit(string $parent, string $target, string $stage): void
    {
        // Coordinate SPP publishers without leaving lock files in the release parent.
        $lock = @fopen($parent, 'rb');
        if ($lock === false) {
            throw new BuildIoError('Could not open the release parent for locking.');
        }
        try {
            if (!@flock($lock, LOCK_EX)) {
                throw new BuildIoError('The release filesystem cannot lock its parent directory.');
            }
            clearstatcache(true, $target);
            if (file_exists($target) || is_link($target) || !@chmod($stage, 0755) || !@rename($stage, $target)) {
                throw new BuildIoError('Could not publish the complete release to a new destination.');
            }
        } finally {
            fclose($lock);
        }
    }

    private function cleanup(string $stage): void
    {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($stage, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            if ($file->isDir() && !$file->isLink()) {
                @rmdir($file->getPathname());
            } else {
                @unlink($file->getPathname());
            }
        }
        @rmdir($stage);
    }
}
