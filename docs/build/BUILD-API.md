# Build Application API v1

Install the locked build dependencies in `Libs` and require its `vendor/autoload.php`. The application contract is under `Spp\Build`.

```php
use Spp\Build\BuildConfig;
use Spp\Build\BuildRequest;
use Spp\Build\BuildService;
use Spp\Compiler\Source\SourceFile;

$config = BuildConfig::fromArray([
    'productId' => 'acme-plugin',
    'moduleId' => 'pricing',
    'buildId' => 'release-1',
    'uuid' => '00112233-4455-4677-8899-aabbccddeeff',
    'keyId' => 'release-2026',
]);

$request = new BuildRequest($config, [
    new SourceFile('src/price.php', '<?php namespace Product; function price(): int { return 100; }'),
]);

// Provision $trustedKeys and $releaseSigner from trusted infrastructure.
$service = new BuildService();
$result = $service->build($request, $trustedKeys, $releaseSigner);
if ($result->isSuccessful()) {
    $report = $result->artifact->manifest;
    $verified = $service->verify($result->artifact->packageBytes, $config, $trustedKeys);
} else {
    $diagnostics = $result->diagnostics;
}
```

- `BuildConfig::fromArray(array $data): BuildConfig` validates the target, package identity, compatibility and native import policy. Invalid input raises `BuildInputError`.
- `new BuildRequest(BuildConfig $config, array $sources, array $native = [], array $assets = [])` snapshots a list of `SourceFile` values and optional maps of relative path to bytes. The factory `BuildRequest::fromDirectory($config, $root, $protected, $native, $assets)` takes file lists from a trusted checkout. Invalid selection raises `BuildInputError`. File access failure raises `BuildIoError`.
- `build(BuildRequest $request, Keyring $keys, ReleaseSigner $signer, ?string $destination = null): BuildResult` returns a report with verified SPB bytes or structured diagnostics. A non-null destination requests atomic product publication. The caller owns the signer lifecycle.
- `verify(string $bytes, BuildConfig $expected, Keyring $keys): array` verifies independent bytes against trusted policy, keys, and expected signed identity. Invalid package bytes raise `PackageError`. A mismatched trusted context raises `BuildInputError`. The module name and path in the returned metadata come from trusted configuration.

`BuildResult` implements `JsonSerializable`. JSON includes the report and diagnostics while access to raw SPB is explicit through `artifact->packageBytes`. An unsuccessful result has a null artifact. Public diagnostics include stable error code, severity, stage, and safe location and remediation when available.

API v1 keeps the documented signatures, required fields, and meanings stable. Consumers should accept additional result fields and fields marked nullable. A breaking change requires a new API version. The API accepts and returns values without exposing compiler, IR, or VM state. [Configuration](BUILD-CONFIGURATION.md) · [Report schema](BUILD-MANIFEST.md)

Source inputs may omit `declare(strict_types=1)` or declare `0` or `1`; the API accepts all three forms and never requires or injects the declaration. Each source unit's typing mode is recorded in its package, and weak scalar arguments, returns, and typed-property stores follow PHP's weak coercion rules while strict sources keep exact types. [Strict typing policy](../STRICT-TYPING-POLICY.md) · [Source contract](../architecture/ADR/ADR-003-php-subset.md#source-contract)

## Independent protected artifacts

Use `Spp\Build\ProtectedArtifactService` for generated PHP and SPB pairs. It delegates each unit to the existing `BuildService`. The independent API has its own schema version 1.

```php
ProtectedProductConfig::fromArray(array $data): ProtectedProductConfig
new ProtectedSourceUnit(SourceFile $source, array $functions = [], array $classes = [])
ProtectedArtifactService::build(
    ProtectedProductConfig $product,
    array $units,
    Keyring $keys,
    ReleaseSigner $signer,
): ProtectedArtifactSet
ProtectedArtifactService::validate(
    ProtectedArtifactSet $set,
    ProtectedProductConfig $product,
    Keyring $keys,
): void
ProtectedArtifactSet::deploymentFiles(): array
ProtectedArtifactSet::isSuccessful(): bool
```

Product settings use the existing BuildConfig fields with a release UUID and without `moduleId`. Specify the trusted native import policy at product level. `$units` is an ordered list of one to 64 source units. For each unit, supply the free function names and the class-to-public-method map intended for native entry. Use qualified names without a leading backslash. Both export lists default to empty, which permits verification and loading without callable public exports.

`$set->files` contains the individual PHP and SPB pairs. `$set->runtime` contains the one `RuntimeDistribution`, with its manifest and files. Use `deploymentFiles()` to obtain their union. The PHP process receives bytes, and the caller chooses its own private storage. JSON serialization exposes `success`, `manifest`, and `diagnostics`. An unsuccessful result has empty files, a null manifest, and a null runtime.

`validate()` checks the set against the same trusted product configuration and keyring. It verifies signed module identities, supported exports, required paths, and exact generated bootstrap, runtime, and report content. It throws `BuildInputError`, `BuildIoError`, `PackageError`, or `RuntimeError` for checked failures. The caller owns the release signer and payload retention. The original linked-module `BuildService::build()` contract and CLI remain available. [Artifact contract](PROTECTED-PHP-ARTIFACT.md) · [Manifest schema](BUILD-MANIFEST.md#protected-artifact-set-manifest)
