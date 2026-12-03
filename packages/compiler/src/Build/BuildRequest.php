<?php
declare(strict_types=1);

namespace Spp\Build;

use RuntimeException;
use Spp\Compiler\Source\SourceFile;
use Spp\Compiler\Source\SourceLoader;

final class BuildIoError extends RuntimeException {}

final readonly class BuildRequest
{
    private const MAX_FILES = 128;
    private const MAX_FILE = 4_194_304;
    private const MAX_TOTAL = 16_777_216;
    private const ASSET_TYPES = [
        'css', 'js', 'mjs', 'json', 'txt', 'html', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'svg', 'ico',
        'woff', 'woff2', 'ttf', 'otf', 'mo', 'po', 'pot',
    ];

    /** @var list<SourceFile> */
    public array $sources;
    /** @var array<string, string> */
    public array $passThrough;

    /**
     * @param list<SourceFile> $sources All protected files in the module's lexical link unit.
     * @param array<string, string> $native Native PHP files by release-relative path.
     * @param array<string, string> $assets Public assets by release-relative path.
     */
    public function __construct(public BuildConfig $config, array $sources, array $native = [], array $assets = [])
    {
        self::counts([$sources, $native, $assets]);
        if (!array_is_list($sources)) {
            throw new BuildInputError('Provide the protected source units as a list.');
        }
        $byPath = [];
        $sourceBytes = 0;
        foreach ($sources as $source) {
            if (!$source instanceof SourceFile || isset($byPath[$source->path])) {
                throw new BuildInputError('Provide each protected source unit exactly once.');
            }
            $sourceBytes += strlen($source->contents);
            if (strlen($source->contents) > SourceLoader::MAX_FILE_BYTES || $sourceBytes > SourceLoader::MAX_TOTAL_BYTES) {
                throw new BuildInputError('Protected PHP exceeds the compiler byte budget.');
            }
            $byPath[$source->path] = $source;
        }
        self::paths([array_keys($byPath), array_keys($native), array_keys($assets)]);
        ksort($byPath, SORT_STRING);
        $this->sources = array_values($byPath);

        $files = [];
        $total = 0;
        foreach ($native + $assets as $path => $contents) {
            if (!is_string($contents) || strlen($contents) > self::MAX_FILE
                || ($total += strlen($contents)) > self::MAX_TOTAL) {
                throw new BuildInputError('Pass-through files exceed the size budget or are not byte strings.');
            }
            $files[$path] = $contents;
        }
        ksort($files, SORT_STRING);
        $this->passThrough = $files;
    }

    /** Read explicit selections from a trusted, stable local checkout. */
    public static function fromDirectory(BuildConfig $config, string $root, array $protected, array $native, array $assets): self
    {
        self::paths([$protected, $native, $assets]);
        $base = str_contains($root, "\0") ? false : realpath($root);
        if ($base === false || !is_dir($base)) {
            throw new BuildIoError('Select an existing local product directory.');
        }
        $base = rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $sources = [];
        $sourceBudget = SourceLoader::MAX_TOTAL_BYTES;
        foreach ($protected as $path) {
            $data = self::read($base, $path, min(SourceLoader::MAX_FILE_BYTES, $sourceBudget));
            $sourceBudget -= strlen($data);
            $sources[] = new SourceFile($path, $data);
        }
        $files = [];
        $budget = self::MAX_TOTAL;
        foreach (array_merge($native, $assets) as $path) {
            $files[$path] = self::read($base, $path, min(self::MAX_FILE, $budget));
            $budget -= strlen($files[$path]);
        }
        return new self($config, $sources, array_intersect_key($files, array_flip($native)),
            array_intersect_key($files, array_flip($assets)));
    }

    private static function paths(array $groups): void
    {
        self::counts($groups);
        $seen = [];
        $directories = [];
        foreach ($groups as $type => $paths) {
            if (!array_is_list($paths)) {
                throw new BuildInputError('File selections must be lists of relative paths.');
            }
            foreach ($paths as $path) {
                if (!is_string($path) || strlen($path) > 255
                    || preg_match('~\A[A-Za-z0-9_][A-Za-z0-9._-]*(?:/[A-Za-z0-9_][A-Za-z0-9._-]*)*\z~D', $path) !== 1) {
                    throw new BuildInputError('Use portable, normalized product-relative paths.');
                }
                $folded = strtolower($path);
                $extension = pathinfo($folded, PATHINFO_EXTENSION);
                if ($folded === 'spp' || str_starts_with($folded, 'spp/')
                    || ($type === 2 ? !in_array($extension, self::ASSET_TYPES, true) : $extension !== 'php')) {
                    throw new BuildInputError('Select PHP and public assets in their proper groups and reserve spp/ for packages.');
                }
                if (isset($seen[$folded])) {
                    throw new BuildInputError('File selections overlap or differ only by case.');
                }
                $seen[$folded] = true;
                for ($directory = dirname($path); $directory !== '.'; $directory = dirname($directory)) {
                    $lower = strtolower($directory);
                    if (isset($directories[$lower]) && $directories[$lower] !== $directory) {
                        throw new BuildInputError('Use consistent directory casing throughout the file selection.');
                    }
                    $directories[$lower] = $directory;
                }
            }
        }
        if (array_intersect_key($seen, $directories) !== []) {
            throw new BuildInputError('A selected file also appears as a directory.');
        }
    }

    private static function counts(array $groups): void
    {
        if ($groups[0] === [] || count($groups[0]) > SourceLoader::MAX_FILES
            || count($groups[1]) + count($groups[2]) > self::MAX_FILES) {
            throw new BuildInputError('Select 1–64 protected PHP files and at most 128 pass-through files.');
        }
    }

    private static function read(string $base, string $path, int $maximum): string
    {
        $requested = $base . str_replace('/', DIRECTORY_SEPARATOR, $path);
        if (realpath($requested) !== $requested || !is_file($requested)) {
            throw new BuildIoError('A selected file is unavailable at its exact path in the product directory.');
        }
        $contents = @file_get_contents($requested, false, null, 0, $maximum + 1);
        if ($contents === false) {
            throw new BuildIoError('A selected product file could not be read.');
        }
        if (strlen($contents) > $maximum) {
            throw new BuildInputError('A selected file exceeds the configured byte budget.');
        }
        return $contents;
    }
}
