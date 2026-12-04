# Protected artifact loader

The product entry file `spp-runtime/bootstrap.php` returns a closure that resolves an artifact ID through its generated trusted catalog. It supplies the deployment root, exact PHP source path, expected SPB digest, public keyring, native policy and explicitly configured exports. Its public runtime call is:

```php
Spp\Runtime\ArtifactLoader::load(
    string $productRoot,
    string $bootstrapFile,
    string $artifactId,
    string $path,
    string $sha256,
    Keyring $keys,
    ImportPolicy $policy,
    array $functions = [],
    array $classes = [],
): ArtifactLoader
```

The bundle scopes SPP runtime and format class names by product ID and runtime source fingerprint. The packaged class has the same method contract under that namespace. The pinned Sodium Compat verifier remains byte-identical and has its existing provider-specific scope. Product code relies on the object returned by the PHP bootstrap.

The loader checks the configured relative PHP path and product root, confirms that the physical bootstrap matches that path, and derives the sibling package path and expected artifact ID. The runtime then reads a bounded regular SPB snapshot inside the product root. It rejects symlinks on the configured package path. The reader validates the canonical SPB 1.0 structure, stored section digests and Ed25519 signature. It then checks the authenticated product and compatibility metadata and verifies bytecode. The runtime pins the exact package SHA-256 and checks configured exports and native capabilities before publishing the module handle. Missing runtime files raise `SPP_RUNTIME_UNAVAILABLE`. Checked package and runtime failures retain their existing stable error codes.

Loading verifies and binds a module. A trusted host calls an exported function or constructs and calls an exported class explicitly. The handle provides `invoke(string $function, array $args = []): mixed`, `construct(string $class, array $args = []): InstanceHandle`, `invokeMethod(InstanceHandle $handle, string $method, array $args = []): mixed`, and `close(): void`. Keep a handle alive while its protected callbacks are registered, then close it at the host lifecycle boundary. Each include returns its own request-local handle. Handles and instances belong to their original module.

Deploy a whole verified artifact set with its matching trusted bundle entry and exact relative paths. The bundle ID covers the runtime files, approved public-key configuration and package catalog. Replace or roll back the product and matching bundle together. The deployment requires 64-bit PHP in the package's declared range. The customer runtime has no Composer or native crypto verification requirement. The intended runtime target is PHP 8.0–8.5. See the implementation status for observed test versions. [Package reader order](../architecture/ADR/ADR-001-spb-container.md#reader-order) · [Build validation](../build/BUILD-API.md) · [Release checklist](../release/RELEASE-CHECKLIST.md)
