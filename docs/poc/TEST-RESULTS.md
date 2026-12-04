# WordPress PoC test results

The final native baseline used WordPress 7.1.4, MariaDB 10.11.14, Persian Calendar 1.5.2, the `fa_IR` core locale files and a fresh fixture theme. Tests ran under KDE neon 24.04, x86-64, using PHP CLI for lifecycle operations and `cgi-fcgi` for page requests. The PHP request limit was 128 MiB, `WP_DEBUG` was enabled and display was disabled. Each run creates a private site and database, records `wp-debug.log` and `requests.jsonl` in the supplied evidence directory, and cleans up its site and database afterward.

| PHP | Native plugin baseline | Phase 6 control Runtime and artifacts | Protected Persian Calendar installation |
| --- | --- | --- | --- |
| 8.0.30 | PASSED | PASSED | NOT TESTED |
| 8.1.34 | PASSED | PASSED | NOT TESTED |
| 8.2.36 | PASSED | PASSED | NOT TESTED |
| 8.3.6 | PASSED | PASSED | NOT TESTED |
| 8.4.28 | PASSED | PASSED | NOT TESTED |
| 8.5.13 | PASSED | PASSED | NOT TESTED |

The protected column is untested because the complete 13-unit build failed before artifacts or an installation existed. The separate PHP 8.5.13 compiler probes verified 4 accepted and 13 rejected language cases. Artifact preflight re-ran the six standalone regressions and compared the rebuilt control against the previous deployment SHA-256 inventory. The historical GitHub HTTP 404 remains unresolved. The evidence is from local executions.

Earlier harness attempts hit a reused WordPress variable name, the canonical frontend redirect, blocked core updater requests and shared MariaDB temporary files. The final harness isolates those test concerns. All 72 recorded CGI requests in the final six runs passed the assertions. Their WordPress debug logs were empty. [Test log](PERSIAN-CALENDAR-TEST-LOG.txt) · [Raw timings](PERSIAN-CALENDAR-BASELINE-SAMPLES.jsonl) · [Compatibility preflight](../build/PHP-COMPATIBILITY.md)

## Reproduce

Use a WordPress source tree containing the Persian Calendar plugin and the Persian core locale catalogs. The test reads this tree as a source for copies. It needs MariaDB's command-line tools, permission to use a private Unix socket, and matching PHP CLI and CGI executables with `mysqli`. Run with test credentials and a new evidence directory.

```sh
composer --working-dir=Libs install --no-interaction --prefer-dist --no-progress
root=$(mktemp -d)
wordpress=/path/to/wordpress
SPP_TEST_PHP=php8.3 SPP_TEST_WEB_PHP=php-cgi8.3 \
  bash tests/poc/run-persian-calendar.sh "$wordpress" "$root/php8.3"
```

Repeat with each version's CLI and CGI. The native harness activates the copy through WordPress, renders the real authenticated settings page and a frontend fixture page, and rechecks the frontend after deactivation and reactivation. Check the reported semantic assertions and the per-run debug log.

After the baseline, copy the original plugin for the Build API probe. The expected exit is 3. The complete machine-readable report with every diagnostic is written to `$root/build/build-report.json`.

```sh
cp -R "$wordpress/wp-content/plugins/persian-calendar" "$root/source"
php8.5 tests/poc/independent-profile.php
php8.5 tests/poc/build-persian-calendar.php "$root/source" "$root/build"
```

For isolation and loader checks independent of the plugin, run the Phase 6 compatibility matrix on the approved positive and negative fixtures. [Phase 6 commands](../build/PHP-COMPATIBILITY.md#reproduce-locally)
