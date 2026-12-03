<?php
declare(strict_types=1);

namespace Spp\Runtime;

use Spp\Format\Spb\Limits;
use Spp\Format\Spb\PackageError;

final class PackageFile
{
    public static function snapshot(string $root, string $relative, ?Limits $limits = null): string
    {
        $base = strpbrk($root, "\x00") === false ? realpath($root) : false;
        if ($base === false || !is_dir($base) || strpbrk($relative, "\\:\x00") !== false) {
            self::fail();
        }
        $path = rtrim($base, DIRECTORY_SEPARATOR);
        foreach (explode('/', $relative) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                self::fail();
            }
            $path .= DIRECTORY_SEPARATOR . $part;
            clearstatcache(true, $path);
            if (is_link($path)) {
                self::fail();
            }
        }
        if (!is_file($path)) {
            self::fail();
        }
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            self::fail();
        }
        $limit = ($limits ?? new Limits())->package();
        try {
            $stat = fstat($stream);
            if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
                self::fail();
            }
            if ($stat['size'] > $limit) {
                throw new PackageError(PackageError::LIMIT, 'Package exceeds the snapshot size limit.');
            }
            $bytes = stream_get_contents($stream, $limit + 1);
            if ($bytes === false) {
                self::fail();
            }
            if (strlen($bytes) > $limit) {
                throw new PackageError(PackageError::LIMIT, 'Package exceeds the snapshot size limit.');
            }
            return $bytes;
        } finally {
            fclose($stream);
        }
    }

    private static function fail(): void
    {
        throw new PackageError(PackageError::IO, 'Could not read the configured regular package file.');
    }
}
