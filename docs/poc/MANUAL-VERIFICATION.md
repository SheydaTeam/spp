# Manual verification of the WordPress end-to-end PoC

**Status · BLOCKED.** Persian Calendar 1.5.2 passed the native WordPress baseline on six PHP versions. The official Build API rejected all 13 unchanged PHP source units and published no deployment files. Protected installation, behavior parity, and package verification for Persian Calendar are **NOT TESTED**. The Phase 6 control packages provide separate evidence about the loader, hashes, and signatures. [Readiness decision](PHASE-8-READINESS.md) · [Recorded tests](TEST-RESULTS.md)

## 1. Locate the inputs and outputs

| Item | Exact path or result |
| --- | --- |
| Original WordPress installation used as a copy source | `/var/www/html/wordpress` |
| Original plugin directory | `/var/www/html/wordpress/wp-content/plugins/persian-calendar` |
| Original entry file | `/var/www/html/wordpress/wp-content/plugins/persian-calendar/persian-calendar.php` |
| Retained, unchanged input copy used for the Build API run | `/tmp/spp-calendar-evidence.Bbi7rfTX/source` |
| Full Build API result | `/tmp/spp-calendar-evidence.Bbi7rfTX/attempt/build-report.json` |
| Protected Persian Calendar directory | None. The rejected build issued no deployment. |
| Generated Persian Calendar bootstraps, SPBs, Runtime files and manifest | None. The report records the planned mappings for all 13 PHP inputs. |

Use `diff -qr` to compare the entire original plugin with the retained source copy. Exit `0` with no output means they match. `jq` lists the planned bootstrap and SPB paths relative to a product root. [Recorded file mappings and source digests](PERSIAN-CALENDAR-BUILD-ATTEMPT.json)

```bash
diff -qr -- /var/www/html/wordpress/wp-content/plugins/persian-calendar \
  /tmp/spp-calendar-evidence.Bbi7rfTX/source
jq -r '.units[] | [.source, .plannedBootstrap, .plannedPackage] | @tsv' \
  /var/www/html/spp/docs/poc/PERSIAN-CALENDAR-BUILD-ATTEMPT.json
```

The separate Phase 6 controls remain under `/tmp/spp-real-poc-preflight.qLLlHNOu/fresh/deployment`. Paths in this table are relative to that exact directory.

| Control | Generated bootstraps | Signed SPBs | Runtime entry |
| --- | --- | --- | --- |
| Single | `single/plugin.php` | `single/plugin.spb` | `single/spp-runtime/bootstrap.php` |
| Multiple independent units | `multi/plugin.php`, `multi/A/Admin.PHP`, `multi/Z/Admin.php` | `multi/plugin.spb`, `multi/A/Admin.spb`, `multi/Z/Admin.spb` | `multi/spp-runtime/bootstrap.php` |
| Separate product | `other/plugin.php` | `other/plugin.spb` | `other/spp-runtime/bootstrap.php` |
| WordPress bridge control | `wordpress/Labels.php` | `wordpress/Labels.spb` | `wordpress/spp-runtime/bootstrap.php` |
| Compatibility rejection fixture | — | `future.spb` | — |

Each of the four product directories contains a `report.json` with its manifest. These commands print absolute paths for every file in the controls, including all 152 files in the four Runtime directories, and verify the retained 169-file digest inventory. The final command prints the inventory file's own SHA-256. The recorded value is `d1fe73203dffc8e9a2d54612c7da6908538d9a419b78c53a0d3d6d571ade168a`. [Artifact inspection](ARTIFACT-INSPECTION.md) · [Phase 6 inventory evidence](../build/PHP-COMPATIBILITY.md)

```bash
control=/tmp/spp-real-poc-preflight.qLLlHNOu/fresh
find "$control/deployment" -type f -print | LC_ALL=C sort
(cd "$control/deployment" && sha256sum --quiet -c "$control/DEPLOYMENT-SHA256SUMS")
sha256sum "$control/DEPLOYMENT-SHA256SUMS"
```

## 2. Reproduce the native WordPress installation and tests

The recorded environment used KDE neon 24.04 x86-64, WordPress 7.1.4, MariaDB 10.11.14, `fa_IR` locale files, the `SPP Calendar Fixture` theme, and a fresh test database per PHP version. Persian Calendar was the only ordinarily active plugin. A fixture must-use plugin disabled update checks. The harness used PHP CLI for installation and lifecycle operations and `cgi-fcgi` for page requests with a 128 MiB request limit. `WP_DEBUG` was enabled, display was disabled, and debugging went to the evidence directory. [Environment and timings](WORDPRESS-E2E-POC.md) · [Harness](../../tests/poc/run-persian-calendar.sh)

| PHP | CLI used for the WordPress run | CGI used for the WordPress run | Native requests passed | Protected Persian Calendar |
| --- | --- | --- | --- | --- |
| 8.0.30 | `php-cli8.0` wrapper | `php-cgi8.0` wrapper | 12 | NOT TESTED |
| 8.1.34 | `php-cli8.1` wrapper | `php-cgi8.1` wrapper | 12 | NOT TESTED |
| 8.2.36 | `php-cli8.2` wrapper | `php-cgi8.2` wrapper | 12 | NOT TESTED |
| 8.3.6 | `/usr/bin/php8.3` | `/usr/bin/php-cgi8.3` | 12 | NOT TESTED |
| 8.4.28 | `php-cli8.4` wrapper | `php-cgi8.4` wrapper | 12 | NOT TESTED |
| 8.5.13 | `/usr/bin/php8.5` | `php-cgi8.5` wrapper | 12 | NOT TESTED |

All wrappers in the table are in `/tmp/spp-poc-php.I2f1V6dR/bin`. If the temporary wrappers have expired, supply matching CLI and CGI binaries with `mysqli` enabled. Run the following blocks in one Bash session. The native harness needs MariaDB command-line tools and access to a private Unix socket. The Build API and package inspector use the locked dependencies already installed at `/var/www/html/spp/Libs/vendor/autoload.php`.

```bash
cd /var/www/html/spp
set -o pipefail
scratch=$(mktemp -d /tmp/spp-manual-verify.XXXXXXXX)
wp_source=/var/www/html/wordpress
php_wrappers=/tmp/spp-poc-php.I2f1V6dR/bin
printf 'Reproduction evidence directory %s\n' "$scratch"
(
  set -e
  for version in 8.0 8.1 8.2 8.3 8.4 8.5; do
    cli="$php_wrappers/php-cli$version"
    cgi="$php_wrappers/php-cgi$version"
    if [[ "$version" == 8.3 || "$version" == 8.5 ]]; then
      cli="/usr/bin/php$version"
    fi
    if [[ "$version" == 8.3 ]]; then
      cgi=/usr/bin/php-cgi8.3
    fi
    SPP_TEST_PHP="$cli" SPP_TEST_WEB_PHP="$cgi" \
      bash /var/www/html/spp/tests/poc/run-persian-calendar.sh "$wp_source" "$scratch/php$version" \
      2>&1 | tee "$scratch/php$version.log"
  done
)
```

The harness copies the exact core and plugin files into `/tmp/spp-calendar-site.XXXXXXXX/site/wp-content/plugins/persian-calendar`, with `XXXXXXXX` selected by `mktemp`. It creates a private database, installs WordPress, verifies plugin discovery and activation, and makes five frontend and five authenticated admin requests per version. It makes one more frontend request after deactivation and one after reactivation. It removes each disposable site and database on exit and retains logs and timing samples. Successful output includes `PASS: five fresh frontend and authenticated admin requests, one date callback per frontend request and CSS emitted`, `PASS: frontend returns Gregorian output after deactivation and Jalali after reactivation` and `PASS: WP_DEBUG log is empty`. Each `requests.jsonl` should contain 12 lines and each `wp-debug.log` should be empty. [Actual six-version output](PERSIAN-CALENDAR-TEST-LOG.txt) · [72 recorded samples](PERSIAN-CALENDAR-BASELINE-SAMPLES.jsonl)

For an interactive install, provision a fresh, locally served WordPress 7.1.4 site with its own database. Set Site Language to Persian (`fa_IR`) and enable `WP_DEBUG` and `WP_DEBUG_LOG` on that site. WordPress writes the default debug log to `wp-content/debug.log` if there are messages. Use a theme that renders publication dates. Set `native_site` to the disposable site's absolute document root, then copy the plugin into its normal WordPress location. The site under `/var/www/html/wordpress` is the read-only copy source for this procedure.

```bash
read -er -p 'Absolute document root of the disposable browser site: ' native_site
native_site=$(realpath -e -- "$native_site")
if [[ -f "$native_site/wp-load.php" && -d "$native_site/wp-content/plugins" \
      && "$native_site" != /var/www/html/wordpress \
      && ! -e "$native_site/wp-content/plugins/persian-calendar" ]]; then
  cp -R -- /var/www/html/wordpress/wp-content/plugins/persian-calendar \
    "$native_site/wp-content/plugins/"
else
  printf '%s\n' 'Choose a fresh WordPress site with an empty Persian Calendar destination.' >&2
fi
```

Sign in as administrator, open `/wp-admin/plugins.php`, find Persian Calendar 1.5.2 and click **Activate**. Open `/wp-admin/options-general.php?page=persian-calendar`. Use this site for the manual cases below. **Protected WordPress installation is blocked** because there is no protected Persian Calendar package or bootstrap to copy. [Build evidence](PERSIAN-CALENDAR-BUILD-ATTEMPT.json)

## 3. Reproduce the Build API call

This copies the plugin, calls `ProtectedArtifactService::build()` with one `ProtectedSourceUnit` per input using the published RFC 8032 test key pair for fixture signing, then performs individual builds to collect diagnostics for every file. The command uses PHP 8.5.13 and requires native Sodium for fixture signing. [Build API harness](../../tests/poc/build-persian-calendar.php)

```bash
cp -R -- "$wp_source/wp-content/plugins/persian-calendar" "$scratch/source"
rc=0
/usr/bin/php8.5 /var/www/html/spp/tests/poc/build-persian-calendar.php \
  "$scratch/source" "$scratch/build" 2>&1 | tee "$scratch/build.log" || rc=$?
printf 'Build exit %s\n' "$rc"
test "$rc" -eq 3
jq -e '
  (.wholeSet.success == false) and (.wholeSet.manifest == null) and
  (.publishedFiles == []) and ((.units | length) == 13) and
  all(.units[]; .individuallyAccepted == false) and
  (.wholeSet.diagnostics[0] |
    .code == "SPP_C_DECLARATION" and .source == "persian-calendar.php" and
    .line == 13 and .column == 1)
' "$scratch/build/build-report.json"
/usr/bin/php8.5 /var/www/html/spp/tests/poc/independent-profile.php \
  2>&1 | tee "$scratch/independent-profile.log"
```

Expected evidence is `BLOCKED: complete-set Build API result for 13 unchanged units on PHP 8.5.13`, process exit `3`, and `true` from `jq`. The first diagnostic says `A declaration or call target could not be linked.` The underlying source check in that recorded run requires an initial `declare(strict_types=1)`; the 2026-12-04 amendment makes the declaration optional, so the current first diagnostic may differ while the cross-file dependency limitations remain. The profile probe prints `SUPPORTED` or `UNSUPPORTED` for each case and exits `0` when all classifications match. The recorded cases include cross-file classes and functions, shared constants, relative includes, and the four-argument WordPress date callback. [Observed diagnostics](PERSIAN-CALENDAR-BUILD-ATTEMPT.json) · [Observed probe output](PERSIAN-CALENDAR-TEST-LOG.txt)

## 4. Verify the separate SPB control artifacts

Create a trusted JSON file in your scratch directory with the checked-in **public** RFC 8032 fixture key. The inspector validates stored section hashes, the Ed25519 signature, runtime compatibility, and bytecode before returning JSON. The full-file SHA-256 is a separate comparison against each build report. If the retained control directory has expired, first run `SPP_TEST_PHP=/usr/bin/php8.5 bash /var/www/html/spp/tests/artifacts/matrix.sh build "$scratch/rebuilt-control"` and set `control="$scratch/rebuilt-control"` for the rest of the guide. [Public fixture values](../../tests/package/fixtures.php) · [Package verification order](../package/VALIDATION-ERRORS.md)

```bash
control=${control:-/tmp/spp-real-poc-preflight.qLLlHNOu/fresh}
cat > "$scratch/trusted.json" <<'JSON'
{
  "productId": "spp-fixture",
  "runtimeVersion": "1.0.0",
  "keys": {
    "test-rfc8032": "d75a980182b10ab7d54bfed3c964073a0ee172f3daa62325af021a68f707511a"
  }
}
JSON
/usr/bin/php8.5 /var/www/html/spp/tools/spp-package inspect \
  "$control/deployment" single/plugin.spb "$scratch/trusted.json" | tee "$scratch/single-inspect.json"
/usr/bin/php8.5 /var/www/html/spp/tools/spp-package --wordpress-reference inspect \
  "$control/deployment" wordpress/Labels.spb "$scratch/trusted.json" | tee "$scratch/labels-inspect.json"
(
  set -e
  for pair in 'single/plugin.spb single-inspect.json' 'wordpress/Labels.spb labels-inspect.json'; do
    read -r relative summary <<< "$pair"
    expected=$(jq -er --arg path "${relative##*/}" \
      '.manifest.units[] | select(.package.path == $path) | .package.sha256' \
      "$control/deployment/${relative%/*}/report.json")
    actual=$(jq -er '.sha256' "$scratch/$summary")
    test "$actual" = "$expected"
    printf '%s  %s\n' "$expected" "$control/deployment/$relative" | sha256sum -c -
  done
)
```

The read-only spot check returned exit `0` and JSON with product `spp-fixture` and key `test-rfc8032` for both packages. `single/plugin.spb` had SHA-256 `40cc0b51aa00d551076be10b21e056e6671a08ca2a070be6167f77d336cfa88c`; `wordpress/Labels.spb` had SHA-256 `c8e1459836dab4ce78e5d27a2f3fdc9fbbfde13ef6daa6842d003f1a91d292cd`. Expected `sha256sum -c` output is `OK` for each path. [Recorded control matrix](../build/PHP-COMPATIBILITY-RESULTS.txt)

## 5. Reproduce tamper rejection safely

The reader test mutates the golden SPB in memory. It checks rejection of a changed stored section (`SPP_DIGEST`), changed signature (`SPP_SIGNATURE`), and malformed header (`SPP_FORMAT`), among other cases. The bootstrap suite temporarily replaces files inside the disposable deployment copy supplied as its argument. The retained deployment is used only as a copy source and the post-test hash check confirms the copied files were restored. [Reader assertions](../../tests/package/reader.php) · [Bootstrap assertions](../../tests/artifacts/runtime.php)

```bash
disabled=$(/usr/bin/php8.5 -n -r 'echo implode(",", array_merge(get_extension_funcs("sodium") ?: [], get_extension_funcs("openssl") ?: []));')
/usr/bin/php8.5 -n -d "disable_functions=$disabled" -d ffi.enable=0 \
  /var/www/html/spp/tests/package/reader.php --no-native 2>&1 | tee "$scratch/tamper-reader.log"

cp -a -- "$control/deployment" "$scratch/tamper-deployment"
SPP_TEST_NO_NATIVE=1 /usr/bin/php8.5 -n -d "disable_functions=$disabled" \
  -d ffi.enable=0 -d memory_limit=128M /var/www/html/spp/tests/artifacts/runtime.php \
  "$scratch/tamper-deployment" 2>&1 | tee "$scratch/tamper-bootstrap.log"
(cd "$scratch/tamper-deployment" && sha256sum --quiet -c "$control/DEPLOYMENT-SHA256SUMS")
```

The reader spot check returned `PASS: RFC 8032 vectors, golden SPB, 1424 malformed or tampered inputs on PHP 8.5.13 with native verification functions disabled`. The prior control logs record `PASS: isolated generated bootstraps, pure-PHP verification, execution and failure cases on PHP 8.5.13` and equivalent output for the other five versions. The bootstrap test checks a missing Runtime, missing or invalid package path, bad signature, corrupt or unsupported format, and a signed package with incompatible runtime or module identity. [Recorded outputs](../build/PHP-COMPATIBILITY-RESULTS.txt) · [Error codes](../package/VALIDATION-ERRORS.md)

To rerun the full control matrix, use a separate scratch copy of the deployment and regression fixtures. Run the tests sequentially because the bootstrap test temporarily replaces files in that copy. A successful run ends with `PASS: verified deployment digest inventory before and after execution` for each PHP version. [Matrix runner](../../tests/artifacts/matrix.sh)

```bash
cp -a -- "$control" "$scratch/control-matrix"
(
  set -e
  for version in 8.0 8.1 8.2 8.3 8.4 8.5; do
    cli="/tmp/spp-matrix-apt.0ZSwzDsu/wrappers/php$version"
    if [[ "$version" == 8.3 || "$version" == 8.5 ]]; then
      cli="/usr/bin/php$version"
    fi
    SPP_TEST_PHP="$cli" bash /var/www/html/spp/tests/artifacts/matrix.sh \
      runtime "$scratch/control-matrix" 2>&1 | tee "$scratch/control-php$version.log"
  done
)
```

## 6. Compare behavior and run manual cases

Record the native results first. When a protected build exists, install its complete product output into a second disposable WordPress site using the same PHP patch version, database version, locale, theme, and settings. Preserve the generated paths and include the Runtime with the deployment. Repeat the same actions and compare the results in the table. Mark the protected column **NOT TESTED** today. The current report contains the recorded native versus protected comparison. [Behavior comparison and performance](WORDPRESS-E2E-POC.md)

These cases add browser and operator observations beyond the original CGI assertions. They are instructions for your run. The existing evidence does not record browser execution of these cases.

| Case | What to do | What to observe | Success | Failure |
| --- | --- | --- | --- | --- |
| Admin discovery and activation | Open `/wp-admin/plugins.php`, locate Persian Calendar, activate it, and open the Settings menu. | Plugin name and version, activation state, settings page link and any notice. | Version 1.5.2 is listed, activation succeeds and the settings page opens. | Entry missing, unexpected activation error, incorrect version, or settings page inaccessible to the administrator. |
| Settings form and layout | Open `/wp-admin/options-general.php?page=persian-calendar` under `fa_IR`. Toggle Persian digits, save, reload, and restore the original setting. Check at desktop and narrow widths. | Actual form submission, persisted checkbox state, labels, focus and right-to-left layout. | Saved state persists and labels and controls stay readable and usable at both widths. | State reverts, the form fails to submit, or clipping or overlap makes a control unusable. |
| CSS delivery | Disable the browser cache in Developer Tools and reload the settings page. Filter Network by `persian-calendar/assets/css/admin.css`. | Response status, content type, and visible styling. | HTTP `200`, CSS content, and styles applied. | `404` or other request error, an HTML response, or blocked or unapplied styles. The native CGI run only checked the emitted URL. |
| Frontend date in a real theme | Publish a test post with a displayed publication date. Record it with Jalali and Persian digits enabled, deactivate the plugin and reload, then reactivate and reload again. | Calendar and digits in rendered content. Use a theme that renders WordPress dates. | The post switches to Gregorian while inactive and restores the original Jalali display on reactivation. | Date stays wrong or changes unexpectedly, the page breaks, or repeated reloads show inconsistent dates. |
| Repeated navigation and lifecycle | With logs captured, reload the frontend and settings page five times, then deactivate and reactivate from the Plugins screen. | Visible duplicate UI or output, settings retention, and any unexpected notices or errors. | Output is consistent, settings survive, and no new plugin-related errors appear. | Duplicate visible output, lost settings, a fatal error, or repeated plugin diagnostics. The automated counterpart measures the callback count directly. |

The deterministic frontend probe uses `2024-03-20T12:00:00Z` with format `Y/m/d`. Its recorded expectations are `۱۴۰۳/۰۱/۰۱` with exactly one `wp_date` callback while active or reactivated and `2024/03/20` with zero while inactive. Use the CGI harness for that exact comparison. A browser theme may render another date format. [Frontend assertions](../../tests/poc/run-persian-calendar.sh)

## 7. Evidence locations

| Evidence | Retained path or repository record |
| --- | --- |
| Native run output | `/tmp/spp-calendar-final.6qYbsJ9R/php8.0.log` through `php8.5.log`. Each contains the activation, admin/frontend, deactivation, reactivation, debug log, and copy checks. [Combined output](PERSIAN-CALENDAR-TEST-LOG.txt) |
| Native timing and WordPress debug logs | For each minor version, `/tmp/spp-calendar-final.6qYbsJ9R/php8.N/requests.jsonl` and `/tmp/spp-calendar-final.6qYbsJ9R/php8.N/wp-debug.log`, where `N` is `0` through `5`. All six debug logs were empty. [Combined timings](PERSIAN-CALENDAR-BASELINE-SAMPLES.jsonl) |
| Build stdout, full diagnostics and profile probes | `/tmp/spp-calendar-evidence.Bbi7rfTX/build.log`, `/tmp/spp-calendar-evidence.Bbi7rfTX/attempt/build-report.json`, and `/tmp/spp-calendar-evidence.Bbi7rfTX/independent-profile.log`. [Build summary](PERSIAN-CALENDAR-BUILD-ATTEMPT.json) |
| Phase 6 control preflight | `/tmp/spp-real-poc-preflight.qLLlHNOu/build.log` and `/tmp/spp-real-poc-preflight.qLLlHNOu/runtime-8.0.log` through `runtime-8.5.log`. [Compatibility output](../build/PHP-COMPATIBILITY-RESULTS.txt) |
| Protected Persian Calendar WordPress logs | No run exists. The Build API stopped before installation. [Readiness decision](PHASE-8-READINESS.md) |
