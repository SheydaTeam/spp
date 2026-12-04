# ADR-005 · Native imports and WordPress callback identity

**Status** · Proposed

## Context

Protected logic can register callbacks and invoke a small native API surface through WordPress.

## Problem

Unrestricted runtime symbol resolution changes the trust boundary. Treating each callback adaptation as a new closure breaks WordPress removal.

## Available options

Resolve arbitrary names from bytecode, use a fixed capability registry with trusted product policy, or hard-code all WordPress behavior in the VM. For callbacks, reuse request-local wrappers or reconstruct them at each operation.

## Recommended decision

Use registered import IDs and product policy. Reuse a wrapper for the VM method or closure identity and keep the native hook and priority.

## Advantages

Maintains native WordPress dispatch and removal behavior. Packages can be verified against a finite capability set.

## Disadvantages

Every callable shape and new native capability needs design and testing. Native inspection of wrappers cannot see the original VM object as a PHP class.

## Security implications

The loader must reject missing or disallowed imports before publishing executable entries. Native effects can survive failure and require a defined application-boundary policy.

## Performance implications

Bound wrapper and registration caches. Meter synchronous re-entry and benchmark host-call overhead.

## Compatibility implications

Preserve WordPress argument counts, weak scalar binding, callback return values, and hook ordering using the agreed PHP-compatible wrapper shapes.

## Consequences

Business logic runs in the VM. Native framework entry points keep their PHP identity. Phase 5 verifies real WordPress lifecycle and removal.

## Imports

The shared capability registry defines each numeric ID and call shape. The compiler links an explicit source symbol to an enabled registry capability. The verifier binds it only if trusted product configuration enables it. A package cannot install or extend the registry, choose a callable by name at runtime, or bypass product policy by signing an import. Module load fails for disabled or unavailable capabilities. Runtime handlers call the fixed PHP symbols through explicit dispatcher cases. Validate arguments at the bridge and pass them in their original order.

| ID | Kind and native symbol | Contract |
| --- | --- | --- |
| 1 | WordPress `\add_filter` | `(hook, callback, priority, acceptedArgs)` returns `bool`. |
| 2 | WordPress `\remove_filter` | `(hook, callback, priority)` returns `bool`. |
| 3 | WordPress `\add_action` | `(hook, callback, priority, acceptedArgs)` returns `bool`. |
| 4 | WordPress `\remove_action` | `(hook, callback, priority)` returns `bool`. |
| 5 | WordPress `\do_action` | `(hook, string)` invokes the named action for the approved one-string case and returns void. |
| 6 | Exception `\InvalidArgumentException` | One string literal approved by product policy. This capability is available to `THROW` only. |
| 7 | WordPress `\delete_transient` | One transient name from the product's literal allowlist. Returns the WordPress `bool` result. |

Hook names are literal byte strings constrained to the product's configured hook names per capability. The proof of concept allows the WordPress translation filter `gettext_spp-poc` for filter registration and removal, `spp_poc_refresh_labels` for action registration and removal, and `spp_poc_labels_refreshed` for dispatch. Priority and accepted-argument count are integers. The first profile takes explicit positional arguments for every import. Generic native functions, objects, methods, properties, constants, and caller-supplied arbitrary callables require additional registry definitions and compatibility tests.

Capability 7 extends the SPB 1.0 capability registry using existing `IMPT` and `NATIVE_CALL` encodings. Earlier runtimes reject this unknown ID. Enable the transient operation explicitly in trusted product configuration. Its one string must match a configured literal exactly. HamArz uses `sheyda_hamarz-cron-test-ok`.

An unexpected native exception becomes `SPP_NATIVE_FAILURE` without retaining the underlying message, trace, or arguments in public diagnostics. A failure from a reentrant protected entry preserves its stable SPP error code. A root marked exhausted stays exhausted if native code catches an exception and attempts to re-enter or resume execution. An explicit approved constructor throw at a trusted host entry preserves its declared exception type and public message.

## WordPress callbacks

The protected forms are a literal public method callable on `$this` and a static closure with explicit by-value string captures. The first filter signature is `(string, string): string` with exactly two accepted arguments. The first action signature is `(): void` with zero accepted arguments. Callback handles may be stored in a property of the declared closure type or passed to the approved hook imports according to their form. Other signatures and first-class access from native code are deferred.

Represent each accepted callback using a predefined native `Closure` with the corresponding PHP parameter list and return type. A native call enters through that closure's PHP argument binding, preserving WordPress's weak string coercion, argument errors, and ignored extra arguments under the supported shapes. The wrapper forwards its bound parameters and returns the protected result. WordPress owns priority ordering, accepted-argument slicing, and applying the filter's result. Enforce the same callback shape for removal as for registration.

The request runtime keeps a stable wrapper for each callback identity. Scope identity to the verified package/module. A method identity is the instance plus the resolved function index. The supported callable array uses the declared method spelling so the same method descriptor corresponds to the same native identity behavior at both call sites. A closure identity is the individual VM closure object, including its captures. Each executed closure creation produces a distinct identity. Reuse the same wrapper across registration, replacement and removal of one identity. Pass the original hook name and priority unchanged to native WordPress. Same-priority re-registration replaces; a different priority or instance is a separate registration. Track registrations by hook, priority, and wrapper, consistent with WordPress's shared action/filter store.

A synchronous callback entered while a protected execution is active shares the root budget and nesting depth, including when a native observer re-enters a different SPP package managed by the same runtime. A later callback with no active execution receives a new root budget and its own frame. Request cleanup drops wrapper/instance references after the final dispatch. Normal PHP request teardown releases request data. Long-running workers must explicitly remove tracked registrations and dispose of the registry at the request boundary, after WordPress finishes dispatching. Registration accounting is conservative if native code removes a hook without going through the bridge.

Load after WordPress's hook API is available. Native product bootstrap owns initialization, activation and deactivation registration and failure reporting. It calls explicitly exported protected entry points and retains intended instances for the request. Core hook tests use genuine `WP_Hook`. Phase 5 adds full-site lifecycle and representative WooCommerce and Elementor integration tests before broader compatibility claims.
