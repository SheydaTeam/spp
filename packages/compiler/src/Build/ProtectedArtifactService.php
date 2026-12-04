<?php
declare(strict_types=1);

namespace Spp\Build;

use Spp\Compiler\Package\ReleaseSigner;
use Spp\Compiler\Source\AbspathGuard;
use Spp\Compiler\Source\SourceLoader;
use Spp\Format\Spb\Keyring;
use Spp\Format\Spb\PackageError;
use Spp\Format\Spb\Uuid;
use Spp\Format\Symbol;
use Spp\Runtime\ArtifactLoader;
use Spp\Runtime\ModuleConfig;
use Spp\Runtime\RuntimeError;
use Throwable;

final class ProtectedArtifactService
{
    public const API_VERSION = 1;

    public function __construct(private readonly BuildService $modules = new BuildService()) {}

    /** @param list<ProtectedSourceUnit> $units */
    public function build(ProtectedProductConfig $product, array $units, Keyring $keys, ReleaseSigner $signer): ProtectedArtifactSet
    {
        $source = null;
        try {
            if (!array_is_list($units) || $units === [] || count($units) > SourceLoader::MAX_FILES) {
                throw new BuildInputError('Select a list of one to 64 independent PHP units.');
            }
            $inputs = [];
            $total = 0;
            foreach ($units as $unit) {
                if (!$unit instanceof ProtectedSourceUnit) {
                    throw new BuildInputError('Supply protected source units with explicit runtime exports.');
                }
                $path = $unit->source->path;
                if (strlen($unit->source->contents) > SourceLoader::MAX_FILE_BYTES
                    || ($total += strlen($unit->source->contents)) > SourceLoader::MAX_TOTAL_BYTES) {
                    throw new BuildInputError('The selected PHP units exceed the source byte budget.');
                }
                $inputs[] = $path;
            }
            self::planPaths($inputs, $source);

            $files = [];
            $records = [];
            foreach ($units as $unit) {
                $source = $unit->source->path;
                $config = $product->forPath($source);
                $result = $this->modules->build(new BuildRequest($config, [$unit->source]), $keys, $signer);
                if (!$result->isSuccessful()) {
                    return new ProtectedArtifactSet(null, [], null, $result->diagnostics);
                }
                $headers = ArtifactBootstrap::headers($unit->source->contents);
                $guard = AbspathGuard::contains($unit->source->contents);
                $files[$source] = ArtifactBootstrap::php($source, $config->moduleId, $headers, $guard);
                $files[ArtifactLoader::packagePath($source)] = $result->artifact->packageBytes;
                $records[] = [
                    'source' => $source,
                    'functions' => $unit->functions,
                    'classes' => $unit->classes,
                    'wordPressHeaders' => $headers,
                    'wordPressGuard' => $guard,
                ];
            }
            return $this->checked($product, $records, $files, $keys, $source);
        } catch (BuildInputError | BuildIoError $error) {
            $io = $error instanceof BuildIoError;
            $diagnostic = new BuildDiagnostic($io ? 'SPP_PACKAGE_IO' : 'SPP_BUILD_INPUT',
                $io ? 'io' : 'input', $error->getMessage(), $source);
        } catch (RuntimeError $error) {
            $diagnostic = new BuildDiagnostic($error->errorCode(), 'validation',
                'A configured export is missing or outside the runtime boundary profile.', $source);
        } catch (PackageError $error) {
            $diagnostic = new BuildDiagnostic($error->errorCode(), 'validation',
                'The protected package did not verify.', $source);
        } catch (Throwable) {
            $diagnostic = new BuildDiagnostic('SPP_BUILD_INTERNAL', 'internal', 'The artifact build could not finish.', $source);
        }
        return new ProtectedArtifactSet(null, [], null, [$diagnostic]);
    }

    /** Recheck the exact generated files, runtime inventory, module identities, exports and signatures. */
    public function validate(ProtectedArtifactSet $set, ProtectedProductConfig $product, Keyring $keys): void
    {
        $records = $set->manifest['units'] ?? null;
        if (!$set->isSuccessful() || $set->diagnostics !== [] || !is_array($records)) {
            throw new BuildInputError('Provide one successful protected artifact set.');
        }
        $checked = $this->checked($product, $records, $set->files, $keys);
        if ($checked->manifest !== $set->manifest || $checked->runtime->manifest !== $set->runtime->manifest
            || $checked->runtime->files !== $set->runtime->files) {
            throw new BuildInputError('The artifact manifest or runtime distribution does not match the verified set.');
        }
    }

    private function checked(
        ProtectedProductConfig $product, array $units, array $files, Keyring $keys, ?string &$source = null,
    ): ProtectedArtifactSet {
        if (!array_is_list($units) || $units === [] || count($units) > SourceLoader::MAX_FILES) {
            throw new BuildInputError('The artifact manifest must contain one to 64 units.');
        }
        $inputs = [];
        foreach ($units as $unit) {
            if (!is_array($unit) || !is_string($unit['source'] ?? null) || !is_array($unit['functions'] ?? null)
                || !is_array($unit['classes'] ?? null) || !is_array($unit['wordPressHeaders'] ?? null)
                || !is_bool($unit['wordPressGuard'] ?? null)) {
                throw new BuildInputError('The artifact manifest contains an invalid unit.');
            }
            $inputs[] = $unit['source'];
        }
        self::planPaths($inputs, $source);
        if (count($files) !== 2 * count($units)) {
            throw new BuildInputError('Each unit must have exactly one bootstrap and one package.');
        }
        $recipes = [];
        $manifestUnits = [];
        $names = [];
        foreach ($units as $unit) {
            $source = $unit['source'];
            $config = $product->forPath($source);
            $id = $config->moduleId;
            $path = ArtifactLoader::packagePath($source);
            [$functions, $classes] = ProtectedSourceUnit::exports($unit['functions'], $unit['classes']);
            $headers = ArtifactBootstrap::checked($unit['wordPressHeaders']);
            $guard = $unit['wordPressGuard'];
            $php = ArtifactBootstrap::php($source, $id, $headers, $guard);
            $bytes = $files[$path] ?? null;
            if (($files[$source] ?? null) !== $php || !is_string($bytes)) {
                throw new BuildInputError('A bootstrap or signed package is missing or differs from its mapping.');
            }
            $digest = hash('sha256', $bytes);
            $exports = new ModuleConfig($path, $keys, $functions, $classes, $config->nativePolicy->bytecodePolicy(), $digest);
            $verified = $this->modules->verifyArtifact($bytes, $config, $keys, $exports);
            foreach ($verified->module()->module->symbols as $symbol) {
                if (!in_array($symbol->kind, [Symbol::FUNCTION_, Symbol::CLASS_], true)) {
                    continue;
                }
                $name = $symbol->kind . ':' . Symbol::fold($symbol->name);
                if (isset($names[$name])) {
                    throw new BuildInputError('Duplicate function or class declaration across independent units.');
                }
                $names[$name] = true;
            }
            $recipes[$id] = ['source' => $source, 'sha256' => $digest, 'functions' => $functions, 'classes' => $classes];
            $manifestUnits[] = [
                'source' => $source, 'artifactId' => $id, 'packageUuid' => Uuid::format($verified->manifest()->uuid()),
                'functions' => $functions, 'classes' => $classes, 'wordPressHeaders' => $headers,
                'wordPressGuard' => $guard,
                'bootstrap' => ['path' => $source, 'size' => strlen($php), 'sha256' => hash('sha256', $php)],
                'package' => ['path' => $path, 'size' => strlen($bytes), 'sha256' => $digest],
            ];
        }
        $source = null;
        $runtime = ProductRuntimeBundle::create($product, $keys, $recipes);
        $base = $product->base();
        return new ProtectedArtifactSet([
            'schemaVersion' => self::API_VERSION, 'status' => 'completed',
            'productId' => $base->manifest->productId(), 'buildId' => $base->manifest->buildId(),
            'keyId' => $base->keyId, 'format' => BuildConfig::FORMAT,
            'php' => [(string) $base->manifest->php()->minimum(), (string) $base->manifest->php()->maximum()],
            'runtimeRange' => [(string) $base->manifest->runtime()->minimum(), (string) $base->manifest->runtime()->maximum()],
            'runtime' => $runtime->manifest, 'units' => $manifestUnits,
        ], $files, $runtime);
    }

    private static function planPaths(array $paths, ?string &$source): void
    {
        $files = [];
        $dirs = [];
        foreach ($paths as $input) {
            $source = null;
            try {
                $package = ArtifactLoader::packagePath($input);
            } catch (RuntimeError) {
                throw new BuildInputError('Each source needs a portable relative PHP path outside the runtime directory.');
            }
            $source = $input;
            foreach ([$input, $package] as $path) {
                $key = strtolower($path);
                if (isset($files[$key])) {
                    throw new BuildInputError('Protected artifact paths overlap or differ only by case.');
                }
                $files[$key] = true;
            }
            for ($dir = dirname($input); $dir !== '.'; $dir = dirname($dir)) {
                $key = strtolower($dir);
                if (isset($dirs[$key]) && $dirs[$key] !== $dir) {
                    throw new BuildInputError('Use consistent directory casing in the artifact set.');
                }
                $dirs[$key] = $dir;
            }
        }
        if (array_intersect_key($files, $dirs) !== []) {
            throw new BuildInputError('A generated artifact file overlaps a selected directory.');
        }
    }
}
