<?php
declare(strict_types=1);

namespace Spp\Compiler\Source;

use Spp\Compiler\CompilationException;
use Spp\Compiler\Diagnostic;
use Spp\Compiler\DiagnosticCode;

final class SourceLoader
{
    public const MAX_FILES = 64;
    public const MAX_FILE_BYTES = 262_144;
    public const MAX_TOTAL_BYTES = 1_048_576;

    /** @param list<string> $paths @return list<SourceFile> */
    public function load(string $root, array $paths): array
    {
        $base = str_contains($root, "\0") ? false : realpath($root);
        if ($base === false || !is_dir($base)) {
            throw self::fail(DiagnosticCode::Source, 'Select an existing local source directory.');
        }
        if ($paths === [] || count($paths) > self::MAX_FILES) {
            throw self::fail(DiagnosticCode::Limit, 'Select between 1 and ' . self::MAX_FILES . ' source files.');
        }
        $prefix = rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $files = [];
        $total = 0;
        foreach ($paths as $path) {
            if (!is_string($path) || !SourceFile::isRelativePath($path)) {
                throw self::fail(DiagnosticCode::Source, 'Use normalized product-relative source paths.');
            }
            $file = realpath($prefix . $path);
            if ($file === false || !str_starts_with($file, $prefix) || !is_file($file)) {
                throw self::fail(DiagnosticCode::Source, 'Select a regular file inside the source directory.', $path);
            }
            $stream = @fopen($file, 'rb');
            if ($stream === false) {
                throw self::fail(DiagnosticCode::Source, 'The selected source could not be opened.', $path);
            }
            try {
                $contents = stream_get_contents($stream, min(self::MAX_FILE_BYTES, self::MAX_TOTAL_BYTES - $total) + 1);
            } finally {
                fclose($stream);
            }
            if ($contents === false) {
                throw self::fail(DiagnosticCode::Source, 'The selected source could not be read.', $path);
            }
            $total += strlen($contents);
            if (strlen($contents) > self::MAX_FILE_BYTES || $total > self::MAX_TOTAL_BYTES) {
                throw self::fail(DiagnosticCode::Limit, 'The selected sources exceed the compiler byte budget.', $path);
            }
            $files[] = new SourceFile($path, $contents);
        }
        return $files;
    }

    public static function fail(DiagnosticCode $code, string $message, string $path = '<input>'): CompilationException
    {
        return new CompilationException([
            new Diagnostic($code, $message, SourceRange::file($path), 'source', 'The compiler reads a bounded set of local PHP sources.'),
        ]);
    }
}
