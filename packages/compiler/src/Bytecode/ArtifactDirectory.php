<?php
declare(strict_types=1);

namespace Spp\Compiler\Bytecode;

use Spp\Compiler\Source\SourceFile;
use Spp\Compiler\Source\SourceRange;
use Spp\Format\InvalidBytecode;
use Spp\Format\Module;
use Spp\Format\ModuleCodec;
use Throwable;

final class ArtifactDirectory
{
    private const MAP = 'locations.json';
    private const MAP_LIMIT = 16_777_216;

    public function write(string $directory, Artifact $artifact): void
    {
        if (!@mkdir($directory, 0700)) {
            throw new InvalidBytecode('The build output must be a new writable directory.');
        }
        $created = [];
        try {
            foreach ($artifact->sections as $section => $bytes) {
                if (!isset(ModuleCodec::LIMITS[$section])) {
                    throw new InvalidBytecode('Unknown output section.');
                }
                $this->writeFile($directory, $section . '.bin', $bytes, $created);
            }
            if ($artifact->locations !== []) {
                $json = json_encode(
                    ['version' => Module::VERSION, 'locations' => $artifact->locations],
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
                ) . "\n";
                if (strlen($json) > self::MAP_LIMIT) {
                    throw new InvalidBytecode('Private source locations exceed the inspection file limit.');
                }
                $this->writeFile($directory, self::MAP, $json, $created);
            }
        } catch (Throwable $failure) {
            foreach ($created as $file) {
                @unlink($file);
            }
            @rmdir($directory);
            throw $failure;
        }
    }

    public function read(string $directory): Artifact
    {
        $handle = @opendir($directory);
        if ($handle === false) {
            throw new InvalidBytecode('Could not open the bytecode artifact directory.');
        }
        $sections = [];
        $locations = [];
        try {
            while (($file = readdir($handle)) !== false) {
                if ($file === '.' || $file === '..') {
                    continue;
                }
                if ($file === self::MAP) {
                    $locations = $this->locations($this->readFile($directory, $file, self::MAP_LIMIT));
                    continue;
                }
                $section = substr($file, 0, -4);
                if (!str_ends_with($file, '.bin') || !isset(ModuleCodec::LIMITS[$section])) {
                    throw new InvalidBytecode('Unexpected file in bytecode artifact directory.');
                }
                $sections[$section] = $this->readFile($directory, $file, ModuleCodec::LIMITS[$section]);
            }
        } finally {
            closedir($handle);
        }
        $ordered = [];
        foreach (ModuleCodec::LIMITS as $section => $limit) {
            if (isset($sections[$section])) {
                $ordered[$section] = $sections[$section];
            }
        }
        return new Artifact($ordered, $locations);
    }

    /** @param list<string> $created */
    private function writeFile(string $directory, string $filename, string $contents, array &$created): void
    {
        $path = $directory . '/' . $filename;
        $stream = @fopen($path, 'xb');
        if ($stream === false) {
            throw new InvalidBytecode('Could not create the bytecode artifact file.');
        }
        $created[] = $path;
        try {
            if (fwrite($stream, $contents) !== strlen($contents)) {
                throw new InvalidBytecode('Could not finish writing a bytecode artifact file.');
            }
        } finally {
            fclose($stream);
        }
    }

    private function readFile(string $directory, string $filename, int $limit): string
    {
        $path = $directory . '/' . $filename;
        if (!is_file($path) || is_link($path)) {
            throw new InvalidBytecode('Bytecode artifact entries must be regular files.');
        }
        $bytes = @file_get_contents($path, false, null, 0, $limit + 1);
        if ($bytes === false || strlen($bytes) > $limit) {
            throw new InvalidBytecode('Unreadable or over-limit bytecode artifact file.');
        }
        return $bytes;
    }

    /** @return array<int, array<int, SourceRange>> */
    private function locations(string $json): array
    {
        try {
            $map = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
            if (($map['version'] ?? null) !== Module::VERSION || !is_array($map['locations'] ?? null)
                || count($map['locations']) > 512) {
                throw new InvalidBytecode('Invalid source location map and version.');
            }
            $result = [];
            $count = 0;
            foreach ($map['locations'] as $routine => $offsets) {
                if (!is_int($routine) || $routine < 0 || $routine >= 512 || !is_array($offsets) || count($offsets) > 4096) {
                    throw new InvalidBytecode('Invalid source location map routine index.');
                }
                foreach ($offsets as $offset => $fields) {
                    if (!is_int($offset) || $offset < 0 || ++$count > 32_768 || !is_array($fields)
                        || !is_string($fields['file'] ?? null) || !SourceFile::isRelativePath($fields['file'])) {
                        throw new InvalidBytecode('Invalid instruction source location.');
                    }
                    $result[$routine][$offset] = new SourceRange(
                        $fields['file'],
                        $fields['startOffset'] ?? null,
                        $fields['endOffset'] ?? null,
                        $fields['startLine'] ?? null,
                        $fields['startColumn'] ?? null,
                        $fields['endLine'] ?? null,
                        $fields['endColumn'] ?? null,
                    );
                }
            }
            return $result;
        } catch (Throwable $failure) {
            throw new InvalidBytecode('Malformed private source location map.');
        }
    }
}
