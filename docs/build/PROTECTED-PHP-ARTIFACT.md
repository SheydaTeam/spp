# Protected PHP artifact profile 1

A protected PHP artifact is a generated PHP bootstrap plus the signed SPB for its source unit. Deploy the pair with the product runtime. The build returns the files by logical relative path. It leaves filesystem staging, transfer, archive assembly, and downloads to its caller.

```text
product/
  plugin.php
  plugin.spb
  A/
    Admin.PHP
    Admin.spb
  Z/
    Admin.php
    Admin.spb
  spp-runtime/
    bootstrap.php
    packages/
      format/...
      runtime/
        autoload.php
        src/...
        vendor/sodium-compat-1.25.1/...
```

A single unit has one pair and one runtime. Multiple inputs produce one pair each and share one runtime. The report lists units in caller order. Each companion replaces only the last four characters of the source path with `.spb`, preserving the directory and basename case. The PHP output retains the original path exactly. The artifact ID is `unit-` followed by the first 59 hexadecimal characters of the SHA-256 of the product ID, a NUL separator, and the exact logical PHP path. The signed package UUID is derived from the configured release UUID and artifact ID with the SPB v4 UUID bits set. Use a new release UUID for a new release.

Paths are normalized portable ASCII paths of at most 255 bytes with up to 63 directory separators. Both `spp/` and `spp-runtime/` are reserved. File or directory overlap, case-only collisions, and unsupported path components fail the whole set. Basenames can repeat in distinct directories. Logical names carry no server workspace information.

The generated file opens PHP, emits optional recognized WordPress plugin headers, declares strict types for its own host calls, and returns a loaded module handle. That declaration does not change a protected unit's recorded typing mode; each unit keeps its own weak or strict call and return semantics. It retains approved header values found in PHP comments within the first 8 KiB of the unit. When the unit has the conventional `if (!defined('ABSPATH')) exit;` access guard, the generated file keeps that guard natively and the manifest records `wordPressGuard`. Recognized headers must fit in the generated discovery window. Other comments are omitted. Protected namespaces and declarations live in the SPB and do not become native PHP symbols. For WordPress, keep native lifecycle wiring in the product integration and call explicit VM exports there. A WordPress plugin header makes the generated file discoverable under WordPress's normal filename rules.

## Independent compilation

Each source is compiled with the existing single-unit pipeline. Namespace and import resolution within that source work under the approved subset. References to another input's functions, classes or constants cannot be linked. Cross-file dependencies fail against the source containing the unresolved reference. Duplicate qualified class or function declarations across units fail the set. Traits, interfaces, inheritance, runtime autoload and include/require in protected source remain outside the existing subset. Loading another artifact first cannot make its symbols available to an independent module. A trusted native host uses the handle returned by each artifact and calls its configured exports explicitly.

Phase 8 uses the artifact manifest to associate companion files and the shared runtime with individual downloads or archive entries. Archive assembly must check paths for collisions with companions and the reserved runtime directory before writing any output. Rejected case-only collisions must retain clear diagnostics. [Build API](BUILD-API.md) · [Loader](../runtime/PROTECTED-ARTIFACT-LOADER.md)

## Generated bootstrap example

The single-unit test fixture generates this file.

```php
<?php
/**
 * Plugin Name: SPP Protected Fixture
 * Version: 1.2.3
 * Description: Independent artifact metadata test.
 * Text Domain: spp-artifact-fixture
 * Requires PHP: 8.0
 * License: ISC
 */
declare(strict_types=1);

return (static function (): object {
    $root = __DIR__;
    $entry = $root . DIRECTORY_SEPARATOR . 'spp-runtime' . DIRECTORY_SEPARATOR . 'bootstrap.php';
    if (realpath($entry) !== $entry || !is_file($entry) || !is_readable($entry)) {
        throw new \RuntimeException('SPP_RUNTIME_UNAVAILABLE');
    }
    $load = require $entry;
    if (!$load instanceof \Closure) {
        throw new \RuntimeException('SPP_RUNTIME_UNAVAILABLE');
    }
    return $load('unit-712628877feeaa3d9dc1e80a4a232885af3e8651cfd1a1086d633b9a341', __FILE__);
})();
```

## Manifest example

This excerpt comes from that fixture. The complete manifest includes the runtime file inventory and each unit's exports and recognized WordPress headers.

```json
{
  "schemaVersion": 1,
  "status": "completed",
  "productId": "spp-fixture",
  "buildId": "artifact-v1",
  "keyId": "test-rfc8032",
  "format": "spb-1.0",
  "php": [
    "8.0.0",
    "8.5.65535"
  ],
  "runtimeRange": [
    "1.0.0",
    "1.0.0"
  ],
  "runtime": {
    "id": "fb57a9680c61719eb12e26593647e7d06278c0e2244d46eeb44709fda4738382",
    "version": "1.0.0",
    "formats": [
      "spb-1.0"
    ],
    "entryPoint": "spp-runtime/bootstrap.php",
    "publicKeyIds": [
      "test-rfc8032"
    ]
  },
  "units": [
    {
      "source": "plugin.php",
      "artifactId": "unit-712628877feeaa3d9dc1e80a4a232885af3e8651cfd1a1086d633b9a341",
      "packageUuid": "f7cf9f99-e183-48ac-82bc-8bdbb55ee990",
      "wordPressGuard": false,
      "bootstrap": {
        "path": "plugin.php",
        "size": 769,
        "sha256": "21bab939bcc7ab06e241bce63b5447e31a23a3b432c69a3decc77e8e5b5ad943"
      },
      "package": {
        "path": "plugin.spb",
        "size": 614,
        "sha256": "40cc0b51aa00d551076be10b21e056e6671a08ca2a070be6167f77d336cfa88c"
      }
    }
  ]
}
```

## Verify the fixture locally

Build on PHP 8.2 or later with the locked Composer dependencies and Sodium. Use a new destination for the test artifacts.

```sh
composer --working-dir=Libs install --no-interaction
php tests/artifacts/build.php /tmp/spp-protected-artifacts
disabled=$(php -n -r 'echo implode(",", array_merge(get_extension_funcs("sodium") ?: [], get_extension_funcs("openssl") ?: []));')
SPP_TEST_NO_NATIVE=1 php -n -d "disable_functions=$disabled" -d ffi.enable=0 \
  tests/artifacts/runtime.php /tmp/spp-protected-artifacts
```

For the optional real WordPress checks, append the path to a WordPress core checkout to the runtime test command. The hosted workflow runs the build suite on PHP 8.2–8.5 and tests the same deployment bytes on PHP 8.0–8.5. [Compatibility workflow](../../.github/workflows/protected-artifacts.yml) · [Observed results](../IMPLEMENTATION-STATUS.md)
