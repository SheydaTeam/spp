# WordPress hooks

Create a request runtime after WordPress loads its hook functions. In the native plugin bootstrap, configure trusted keys, module paths, exported methods, and hook policy. Construct the protected object and call its registration method. Retain the runtime until the final hook dispatch and close it on shutdown. The fixture registers activation and deactivation hooks in the plugin file and starts the runtime from `plugins_loaded`. It closes after a partial registration failure and on deactivation.

WordPress manages hook priority, repeated registration, argument slicing, and filter chaining. Protected callers supply the same callback and priority to remove a registration. Closing the runtime removes the registrations owned by that dispatcher, including callbacks whose registrations succeeded before a later operation failed. Finish dispatch before closing a runtime in a long-running worker.

## Run the integration suites

Use an unmodified local WordPress core tree. Build the signed fixtures using the compiler's Composer dependencies and a build PHP with Sodium.

```sh
php tests/runtime/build.php /tmp/spp-fixtures
php tests/integration-wordpress/reference-poc.php /path/to/wordpress
php tests/integration-wordpress/signed-poc.php /path/to/wordpress /tmp/spp-fixtures
```

The signed suite uses real `WP_Hook` and translation code. It covers both callback identities, repeated registration, matching and wrong-priority removal, argument counts, weak binding, hook order, filter results, callback registration during dispatch, synchronous re-entry, cleanup after partial registration, import rejection, and signature rejection.

For the installed fixture, provide WooCommerce and Elementor source directories under the supplied tree's `wp-content/plugins/`. Use a PHP CLI with `mysqli`, `curl`, `dom`, and `mbstring`, and MariaDB command-line tools with permission to create a private Unix socket.

```sh
SPP_TEST_PHP=php bash tests/integration-wordpress/run-site.sh /path/to/wordpress /tmp/spp-fixtures
```

The harness copies core and the two plugin dependencies into a disposable directory and installs WordPress against a temporary socket-only MariaDB database. It verifies activation, the persisted Options API value used by the protected method and closure, a WooCommerce product getter, Elementor widget registration and rendering, shutdown cleanup, and deactivation across requests. The [implementation status](../IMPLEMENTATION-STATUS.md) records tested versions.
