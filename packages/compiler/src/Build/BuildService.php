<?php
declare(strict_types=1);

namespace Spp\Build;

use Spp\Compiler\Bytecode\Generator;
use Spp\Compiler\CompilationException;
use Spp\Compiler\Compiler;
use Spp\Compiler\Diagnostic;
use Spp\Compiler\DiagnosticCode;
use Spp\Compiler\Package\PackageBuilder;
use Spp\Compiler\Package\Publisher;
use Spp\Compiler\Package\ReleaseSigner;
use Spp\Compiler\Source\SourceFile;
use Spp\Format\Spb\Keyring;
use Spp\Format\Spb\Manifest;
use Spp\Format\Spb\PackageError;
use Spp\Format\Spb\PackageReader;
use Spp\Format\Spb\ReadContext;
use Spp\Format\Spb\Uuid;
use Spp\Format\Spb\VerifiedPackage;
use Spp\Format\Spb\Version;
use Spp\Runtime\Crypto\PurePhpEd25519;
use Spp\Runtime\Runtime;
use Spp\Runtime\ModuleConfig;
use Spp\Runtime\VM\LoadedModule;
use Throwable;

final class BuildService
{
    public const API_VERSION = 1;

    /**
     * Analyze, link, compile, sign and validate. A null destination keeps the build in memory.
     * The caller owns the trusted signer and its lifecycle.
     */
    public function build(
        BuildRequest $request, Keyring $keys, ReleaseSigner $signer, ?string $destination = null,
    ): BuildResult {
        try {
            $config = $request->config;
            $context = $this->context($config, $keys);
            try {
                $keys->publicKey($config->keyId);
            } catch (PackageError) {
                throw new PackageError(PackageError::SIGNING, 'The configured release key is unavailable.');
            }
            $policy = $config->nativePolicy;
            $program = (new Compiler($policy))->compile($request->sources);
            $bytecode = (new Generator($policy))->generate($program);
            $reader = new PackageReader(new PurePhpEd25519());
            [$bytes, $verified] = (new PackageBuilder($reader))->buildVerified(
                $bytecode->sections, $config->manifest, $config->keyId, $signer, $context,
            );
            $files = [];
            foreach ($request->passThrough as $path => $contents) {
                $files[] = ['path' => $path, 'size' => strlen($contents), 'sha256' => hash('sha256', $contents)];
            }
            $report = $this->metadata($verified, $config, strlen($bytes)) + [
                'sourceUnits' => array_map(static fn (SourceFile $source): string => $source->path, $request->sources),
                'passThrough' => $files,
                'diagnosticsSummary' => ['errors' => 0],
            ];
            if ($destination !== null) {
                (new ProductPublisher(new Publisher($reader)))->publish($request, $bytes, $context, $destination);
            }
            return new BuildResult(new BuildArtifact($bytes, $report));
        } catch (CompilationException $error) {
            $paths = array_fill_keys(array_map(static fn (SourceFile $source): string => $source->path, $request->sources), true);
            return new BuildResult(null, array_map(
                fn (Diagnostic $diagnostic) => $this->compilerDiagnostic($diagnostic, $paths),
                $error->diagnostics,
            ));
        } catch (BuildInputError $error) {
            return new BuildResult(null, [new BuildDiagnostic('SPP_BUILD_INPUT', 'input', $error->getMessage())]);
        } catch (BuildIoError $error) {
            return new BuildResult(null, [new BuildDiagnostic(PackageError::IO, 'io', $error->getMessage())]);
        } catch (PackageError $error) {
            [$stage, $message] = match ($error->errorCode()) {
                PackageError::SIGNING => ['signing', 'The configured release signer or key could not sign this build.'],
                PackageError::CRYPTO => ['validation', 'The approved signature verifier could not complete validation.'],
                PackageError::IO => ['io', 'Could not stage and reopen the release package.'],
                default => ['validation', 'The package failed signed build validation.'],
            };
            return new BuildResult(null, [new BuildDiagnostic($error->errorCode(), $stage, $message)]);
        } catch (Throwable) {
            return new BuildResult(null, [new BuildDiagnostic('SPP_BUILD_INTERNAL', 'internal', 'The build could not finish.')]);
        }
    }

    /** Verify standalone bytes against trusted policy and the exact expected build identity. */
    public function verify(string $bytes, BuildConfig $expected, Keyring $keys): array
    {
        return $this->metadata($this->verifyPackage($bytes, $expected, $keys), $expected, strlen($bytes));
    }

    /** @internal Use the same verified descriptors and export rules as the runtime. */
    public function verifyArtifact(string $bytes, BuildConfig $expected, Keyring $keys, ModuleConfig $exports): VerifiedPackage
    {
        $verified = $this->verifyPackage($bytes, $expected, $keys);
        new LoadedModule($verified, $exports);
        return $verified;
    }

    private function verifyPackage(string $bytes, BuildConfig $expected, Keyring $keys): VerifiedPackage
    {
        $verified = (new PackageReader(new PurePhpEd25519()))->read($bytes, $this->context($expected, $keys));
        $actual = $verified->manifest();
        $manifest = $expected->manifest;
        if ($verified->keyId() !== $expected->keyId || $actual->uuid() !== $manifest->uuid()
            || $actual->buildId() !== $manifest->buildId() || (string) $actual->compiler() !== (string) $manifest->compiler()
            || $this->ranges($actual) !== $this->ranges($manifest)) {
            throw new PackageError(PackageError::COMPATIBILITY, 'The package differs from the expected build identity.');
        }
        return $verified;
    }

    private function context(BuildConfig $config, Keyring $keys): ReadContext
    {
        if ($keys->productId() !== $config->manifest->productId()) {
            throw new BuildInputError('The public keyring must belong to the configured product.');
        }
        $runtime = Version::parse(Runtime::VERSION);
        if (!$config->manifest->runtime()->contains($runtime)) {
            throw new BuildInputError('The configured range must include the available runtime version.');
        }
        return new ReadContext($keys, $runtime, $config->manifest->php()->minimum(), $config->nativePolicy->bytecodePolicy());
    }

    private function metadata(VerifiedPackage $verified, BuildConfig $config, int $size): array
    {
        $manifest = $verified->manifest();
        return [
            'schemaVersion' => 1,
            'format' => BuildConfig::FORMAT,
            'compilerVersion' => (string) $manifest->compiler(),
            'productId' => $manifest->productId(),
            'moduleId' => $config->moduleId,
            'packageUuid' => Uuid::format($manifest->uuid()),
            'buildId' => $manifest->buildId(),
            'keyId' => $verified->keyId(),
            'artifact' => ['path' => $config->packagePath(), 'size' => $size, 'sha256' => $verified->sha256()],
            'sections' => $verified->sectionSizes(),
        ] + $this->ranges($manifest);
    }

    private function ranges(Manifest $manifest): array
    {
        return [
            'php' => [(string) $manifest->php()->minimum(), (string) $manifest->php()->maximum()],
            'runtime' => [(string) $manifest->runtime()->minimum(), (string) $manifest->runtime()->maximum()],
        ];
    }

    private function compilerDiagnostic(Diagnostic $diagnostic, array $paths): BuildDiagnostic
    {
        [$message, $remediation] = match ($diagnostic->code) {
            DiagnosticCode::Syntax => ['PHP parsing or lexical name resolution failed.', 'Check syntax and imports at the reported location.'],
            DiagnosticCode::UnsupportedSemantics => $diagnostic->featureId === 'type'
                ? ['The selected value cannot be bound with the supported PHP typing semantics.',
                    'Pass a value of the declared type or the exact type required by the native capability.']
                : ['The selected construct is outside the approved PHP subset.', 'Move the construct to native PHP or use a supported equivalent.'],
            DiagnosticCode::UnsupportedSyntax =>
                ['The selected construct is outside the approved PHP subset.', 'Move the construct to native PHP or use a supported equivalent.'],
            DiagnosticCode::Declaration => match ($diagnostic->featureId) {
                'source' => ['The source has an unsupported opening tag or file directive.',
                    'Start with <?php and use at most one leading declare(strict_types=0) or declare(strict_types=1).'],
                'namespace' => ['A namespace declaration or import is missing or invalid.',
                    'Use one named namespace per source unit and valid class or function imports.'],
                default => ['A declaration or call target could not be linked.', 'Check names and the module source selection.'],
            },
            DiagnosticCode::Limit => ['The module exceeds a compiler limit.', 'Reduce the selected module size.'],
            DiagnosticCode::Source => ['The source selection could not be compiled.', 'Check the source unit paths and contents.'],
            DiagnosticCode::Bytecode => ['The module could not be emitted as verified bytecode.', 'Check the routine against the bytecode limits.'],
            default => ['The compiler could not finish the module.', 'Report the compiler version with a minimal source fixture.'],
        };
        $location = $diagnostic->location;
        return new BuildDiagnostic(
            $diagnostic->code->value, $diagnostic->code === DiagnosticCode::Bytecode ? 'bytecode' : 'compile', $message,
            isset($paths[$location->file]) ? $location->file : null,
            $location->startLine, $location->startColumn,
            preg_match('/\A[a-zA-Z0-9._-]{1,80}\z/D', $diagnostic->featureId) === 1 ? $diagnostic->featureId : null,
            $remediation,
        );
    }
}
