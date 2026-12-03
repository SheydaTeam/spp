# First signed WordPress PoC design

**Status** · Proposed design. The native reference exists; the signed PoC is planned.

## Product workflow and exact source

An inventory plugin adds a configured storefront prefix to the translated `Inventory` label in its own text domain. WordPress resolves translations and owns hook dispatch. The protected class owns the decision to decorate the label, the state used by that decision, and registration and removal of its callbacks. A refresh action dispatches the configured prefix to native observers.

The exact compiler input is the existing file linked below. Its SHA-256 is `18bf7e9726bc3d99004d41c5b066d6314994dcceeaa6d2d5404afc0548377841`. The native runner provides the catalog, hook observers, and expected values and stays outside the compiler input set. [LabelFilter.php](../../packages/test-fixtures/wordpress/LabelFilter.php) · [Native reference runner](../../tests/integration-wordpress/reference-poc.php)

| Declaration | Required behavior |
| --- | --- |
| `Sheyda\Spp\Fixture\LabelFilter` | Final namespaced class with private `string $prefix` and private `\Closure $onRefresh`. |
| `__construct(string $prefix)` | Empty input throws `\InvalidArgumentException` with `The label prefix must be non-empty.` Other inputs initialize both properties. The static closure captures the prefix by value. |
| `register(): void` | Add `[$this, 'decorate']` to `gettext_spp-poc` at priority `10` with `2` accepted arguments. Add the zero-argument closure to `spp_poc_refresh_labels` at priority `10` with `0` accepted arguments. |
| `decorate(string $translated, string $original): string` | Prefix the already translated text when the original is exactly `Inventory`. Return the existing translation in other cases. |
| Refresh closure | Call native `do_action('spp_poc_labels_refreshed', $prefix)`. Preserve one closure identity per class instance. |
| `unregister(): void` | Remove the exact method and closure identities at the corresponding hook names and priority `10`. |

The trusted native bootstrap supplies the prefix, package path, expected product, public keyring, and the narrow import policy. It constructs the verified module instance and calls the exported `register` and `unregister` operations. The VM returns an opaque instance handle to bootstrap. WordPress receives typed native wrappers under the approved callback policy. The plugin's release archive will contain the native bootstrap, the PHP runtime, and signed SPB. The compiler source and the native reference runner are private build and test inputs. [Native bridge ADR](ADR/ADR-005-native-bridge-and-wordpress.md) · [Packaging ADR](ADR/ADR-009-runtime-packaging.md)

## Expected observations

Use the native runner's in-memory catalog for `spp-poc`, with `Inventory → Stock` and `Orders → Order history`. A native priority-9 filter uppercases the existing translation of `Inventory`. Register instances with prefixes `Retail: ` and `Warehouse: ` at priority 10 in that order.

| Scenario | Expected outcome |
| --- | --- |
| Register the first instance twice, then the second once | `translate('Inventory', 'spp-poc')` returns `Warehouse: Retail: STOCK` with each prefix applied once. |
| Translate `Orders` in the product domain and `Inventory` in a different domain | Returns `Order history` and `Inventory` respectively. |
| Invoke the hook with integer translation `42` and string original `Inventory` | The native weak-call wrapper binds the translation as a string and produces `Warehouse: Retail: 42`. |
| Dispatch refresh with an extra argument | Each zero-argument wrapper runs once. The observer receives `Retail: ` followed by `Warehouse: ` and synchronously sees `Warehouse: Retail: STOCK` on each re-entrant translation. |
| Unregister the first instance | Translation returns `Warehouse: STOCK`. Refresh invokes only the second closure. |
| Unregister both instances and remove the native priority control | Translation returns `Stock`. Further refresh leaves the observations unchanged. |
| Construct with an empty prefix | The expected type and message reach the trusted caller and no hook is registered. |
| Load an altered package or disable a declared import | The loader reports a stable refusal before any protected class or hook has been published. Covered by the signed integration suite. |

## End-to-end acceptance

1. Parse the exact class with PHP-Parser. Validate all nodes under the first profile and produce actionable diagnostics for unsupported edits.
2. Lower to parser-independent IR and emit deterministic, structurally valid bytecode. Confirm the IR and disassembly cover construction, the branch, both callback forms, the approved native calls, and the exception.
3. Package and sign once with a test key. Record the artifact SHA-256. Verify the container and package policy before publishing entries.
4. Execute through the actual bounded PHP VM and WordPress bridge, compare against the native observations, and exercise the signed failure cases. Run the same artifact and runtime suite on PHP 8.0, 8.1, 8.2, 8.3, 8.4, and 8.5. [Test strategy](TEST-STRATEGY.md)

The local reference run loads real WordPress core translation and hook code with an in-memory catalog. The signed PoC additionally needs the compiler, package verifier, VM, and bridge. Qualification of installed Sheyda products follows the project phase gates. [Phase gates](ADR/ADR-006-compatibility-and-acceptance.md#implementation-and-phase-gates)
