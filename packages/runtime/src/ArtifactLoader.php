<?php
declare(strict_types=1);

namespace Spp\Runtime;

use Spp\Format\ImportPolicy;
use Spp\Format\Spb\Keyring;
use Spp\Runtime\Bridge\WordPressDispatcher;
use Throwable;

final class ArtifactLoader
{
    public const DIRECTORY = 'spp-runtime';

    public static function packagePath(string $path): string
    {
        $folded = strtolower($path);
        if (strlen($path) > 255 || substr_count($path, '/') > 63
            || preg_match('~\A[A-Za-z0-9_][A-Za-z0-9_.-]*(?:/[A-Za-z0-9_][A-Za-z0-9_.-]*)*\z~D', $path) !== 1
            || !str_ends_with($folded, '.php')
            || str_starts_with($folded, self::DIRECTORY . '/') || str_starts_with($folded, 'spp/')) {
            throw new RuntimeError('SPP_PACKAGE_IO');
        }
        foreach (explode('/', $path) as $component) {
            if (str_ends_with($component, '.') || preg_match('/\A(?:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|\z)/iD', $component)) {
                throw new RuntimeError('SPP_PACKAGE_IO');
            }
        }
        return substr($path, 0, -4) . '.spb';
    }

    public static function artifactId(string $productId, string $path): string
    {
        return 'unit-' . substr(hash('sha256', $productId . "\0" . $path), 0, 59);
    }

    /** Load the one record selected by a generated, trusted product entry. */
    public static function load(
        string $productRoot, string $bootstrapFile, string $artifactId, string $path, string $sha256,
        Keyring $keys, ImportPolicy $policy, array $functions = [], array $classes = [],
    ): self {
        $package = self::packagePath($path);
        $root = str_contains($productRoot, "\0") ? false : realpath($productRoot);
        if ($root === false || !is_dir($root)) {
            throw new RuntimeError('SPP_PACKAGE_IO');
        }
        $expected = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
        if ($bootstrapFile !== $expected || realpath($expected) !== $expected
            || !is_file($expected)) {
            throw new RuntimeError('SPP_PACKAGE_IO');
        }
        if ($artifactId !== self::artifactId($keys->productId(), $path)
            || preg_match('/\A[0-9a-f]{64}\z/D', $sha256) !== 1) {
            throw new RuntimeError('SPP_COMPATIBILITY');
        }
        $runtime = new Runtime($root, [
            $artifactId => new ModuleConfig($package, $keys, $functions, $classes, $policy, $sha256),
        ], new WordPressDispatcher($policy));
        try {
            $runtime->load($artifactId);
        } catch (Throwable $error) {
            $runtime->close();
            throw $error;
        }
        return new self($runtime, $artifactId);
    }

    private function __construct(private Runtime $runtime, private string $id) {}

    public function invoke(string $function, array $args = []): mixed
    {
        return $this->runtime->invoke($this->id, $function, $args);
    }

    public function construct(string $class, array $args = []): InstanceHandle
    {
        return $this->runtime->construct($this->id, $class, $args);
    }

    public function invokeMethod(InstanceHandle $handle, string $method, array $args = []): mixed
    {
        return $this->runtime->invokeMethod($handle, $method, $args);
    }

    public function close(): void
    {
        $this->runtime->close();
    }

    private function __clone() {}
}
