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
    new SourceFile('src/price.php', '<?php declare(strict_types=1); namespace Product; function price(): int { return 100; }'),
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
