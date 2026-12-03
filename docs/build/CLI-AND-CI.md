# Build CLI and CI

Install the locked build dependencies. Use the CLI with trusted local paths and an approved key source.

```sh
composer --working-dir=Libs install --no-interaction
tools/spp-build /path/to/build.json /path/to/product /path/to/releases/new-release \
  < /run/secrets/spp-ed25519-key > /path/to/private/build-report.json
```

The CLI is a JSON and filesystem adapter to `BuildService::build`. It emits a structured result on standard output. Exit codes are 0 for success, 1 for an internal error, 2 for usage or invalid input, 3 for compiler or bytecode generation errors, 4 for signing errors, 5 for package validation errors, and 6 for I/O. Use a new destination in a trusted release parent. [CLI](../../tools/spp-build) · [Configuration](BUILD-CONFIGURATION.md)

Local API and runtime verification can share one artifact directory across all target interpreters.

```sh
php tests/build/run.php /tmp/spp-build-artifacts
php tests/build/read-release.php /tmp/spp-build-artifacts /path/to/wordpress
```

Omit the WordPress path to run the standalone runtime test. Pass a Sheyda Wallet checkout as the optional second argument to `run.php` to test the selected production-source rejection and stylesheet digest. To run the installed reference plugin test, build the existing VM fixtures and provide the release path and expected digest to the disposable site harness.

```sh
php tests/runtime/build.php /tmp/spp-vm-fixtures
export SPP_TEST_RELEASE=/tmp/spp-build-artifacts/reference
export SPP_TEST_RELEASE_SHA256="$(sha256sum "$SPP_TEST_RELEASE/spp/labels.spb" | cut -d' ' -f1)"
SPP_TEST_PHP=php bash tests/integration-wordpress/run-site.sh /path/to/wordpress /tmp/spp-vm-fixtures
```

For deployments obtain the expected digest from trusted release metadata. The digest command above is for the disposable test using a freshly built local artifact. The site's prerequisites are the Phase 5 WordPress, WooCommerce, Elementor, PHP extensions and socket-only MariaDB setup. CI builds on PHP 8.2–8.5 and verifies the same PHP 8.5 artifacts on PHP 8.0–8.5 without Composer or native verification functions. The local WordPress checkout tests run separately. [CI workflow](../../.github/workflows/build.yml) · [WordPress prerequisites](../bridge/WORDPRESS-HOOKS.md#run-the-integration-suites)
