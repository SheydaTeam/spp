# Bridge compatibility limits

SPB 1.0 permits the operations listed in [Native imports](NATIVE-IMPORTS.md). New native symbols and call shapes need an approved capability contract and tests.

| Area | Phase 5 scope |
| --- | --- |
| WordPress hooks | Explicit positional arguments for the registered operations. Filters take a public instance method with two string arguments. Actions take a zero-argument static closure with by-value string captures. |
| PHP functions and objects | Class construction, instance and static method dispatch, property access, and constants in native PHP have no general-purpose import in SPB 1.0. The runtime exposes its configured protected entry points through opaque handles. |
| Callable features | References, by-reference captures or returns, variadic and named native arguments, argument unpacking, dynamic callable names, invokable objects, arbitrary native closures, magic method dispatch, reflection, and generators are outside the profile. |
| Native objects and values | In the installed fixture WordPress, WooCommerce, and Elementor objects stay in native PHP. The native plugin reads its option and passes strings to the protected code, then uses its returned string in a product getter or escaped widget output. The core bridge has no dependency on either plugin. |
| Exceptions | The approved constructor throw and stable runtime errors are supported. Arbitrary native exceptions do not become protected objects and retain no private message or cause in bridge diagnostics. |
| Compatibility evidence | The local test matrix covers the signed bridge and genuine WordPress hooks. The installed-site fixture runs via CLI. Web SAPI, release archives, other dependency versions, and product-specific workflows require separate qualification. |

Use PHP's normal request teardown for process-local state. In workers that handle multiple requests, close the runtime after WordPress finishes dispatching and initialize a fresh instance for the next request.
