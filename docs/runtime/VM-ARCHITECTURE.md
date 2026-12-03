# Phase 4 runtime architecture

The PHP 8.0-compatible runtime executes the 24 opcodes in the approved SPB 1.0 bytecode profile. Product bootstrap supplies its trusted local root, module configurations, and native dispatcher, all scoped to one request. [Approved bytecode contract](../architecture/ADR/ADR-004-bytecode-and-validation.md)

```php
require '/installed/product/packages/runtime/autoload.php';

use Spp\Format\Spb\Keyring;
use Spp\Runtime\ModuleConfig;
use Spp\Runtime\Runtime;

$runtime = new Runtime($releaseRoot, [
    'module' => new ModuleConfig('modules/main.spb', new Keyring($productId, $publicKeys), ['Product\\feature']),
]);
$result = $runtime->invoke('module', 'Product\\feature', [true]);
$runtime->close();
```

`ModuleConfig` declares exported functions and classes, the host-callable methods of each exported class, trusted keys and native policies, and optional artifact digest and diagnostic offset settings. The reader obtains a bounded snapshot under the configured root, checks its canonical structure, digests and signature, and verifies compatibility, bytecode, and imports. The runtime resolves exports and checks native capability availability and aggregate retention caps before publishing request-local decoded state. Repeated loads in one request reuse the verified module. The runtime discards the package snapshot and raw code bytes after loading.

The VM uses the verifier's decoded, function-relative instruction streams. Each call owns a frame with bounded locals and operand stack. The dispatcher consumes operands in program order, checks stack effects, guards value types, and follows only valid forward offsets. Each root execution and its synchronous re-entry share one execution budget. [Frame and module state](../../packages/runtime/src/VM/State.php) · [Machine](../../packages/runtime/src/VM/Machine.php)

Constructors commit objects only on successful completion. Host callers receive opaque instance handles resolved by the same runtime. Internal objects use declared class, property and method slots. The native dispatcher receives capability IDs and validated arguments, including opaque callback handles for the two approved shapes. The runtime maintains method identity by receiver and function and gives each closure creation its own capture identity. The test dispatcher exercises repeated registration, removal, weak binding at the fixture's native boundary, and synchronous re-entry. Native WordPress wrappers and registration bookkeeping are assigned to Phase 5. [Dispatcher interface](../../packages/runtime/src/NativeDispatcher.php)

Call `close()` after the final dispatch when a worker reuses its PHP process for another request. The method drops loaded modules, instance and callback references, and the dispatcher. The host owns any effects or references retained by its native dispatcher.

```sh
composer --working-dir=Libs install
php tests/runtime/build.php /tmp/spp-vm-fixtures
php tests/runtime/execute.php /tmp/spp-vm-fixtures
php -n tests/runtime/benchmark.php /tmp/spp-vm-fixtures
```

The build command needs a new directory and uses only the public test signing seed. The execution and benchmark paths load runtime code through fixed relative files. CI builds one fixture set and tests those bytes on all six PHP minors. [Runtime workflow](../../.github/workflows/runtime.yml)
