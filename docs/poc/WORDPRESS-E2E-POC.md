# Real WordPress plugin PoC

**Result · BLOCKED.** Persian Calendar 1.5.2 works natively on the six PHP versions tested. Phase 6 rejected all 13 original PHP units. The complete-set build stopped at the main plugin entry and returned no protected deployment.

## Plugin and environment

Persian Calendar is an existing multi-file WordPress plugin. Its entry loads three classes, registers lifecycle callbacks and starts the plugin on `init`. The classes implement a date converter, plugin configuration and an admin settings page. The plugin filters actual WordPress date output, registers a callback on an object instance and enqueues CSS. It includes optional integrations and assets. These dependencies exercise a normal WordPress loading model.

The harness copied the installed plugin and WordPress 7.1.4 core into a disposable filesystem and used a new MariaDB 10.11.14 database on a private Unix socket. It used the `fa_IR` locale, a fixture theme and an authenticated test administrator. The final runs executed real front and admin PHP CGI requests on KDE neon 24.04 x86-64. Persian Calendar was the only ordinarily active plugin. A test-only must-use plugin disabled remote core update checks. WordPress debugging was enabled and the final debug logs were empty. [Test commands and evidence](TEST-RESULTS.md)

```text
persian-calendar/
  persian-calendar.php
  includes/
    class-persca-admin.php
    class-persca-date-converter.php
    class-persca-plugin.php
  integrate/
    nine integration PHP files
  assets/
  readme.txt
```

## Behavior comparison

| Scenario | Unprotected | Protected | Result |
| --- | --- | --- | --- |
| Plugin discovery | WordPress found Persian Calendar 1.5.2 through its real header. | No artifact set issued. | Blocked |
| Activation and initialization | Native lifecycle call persisted Jalali and Persian digit options. One `init` action fired per request. | No install candidate. | Blocked |
| Admin page | The authenticated Settings page rendered the plugin form and Jalali option. | No install candidate. | Blocked |
| Frontend | All five requests rendered `۱۴۰۳/۰۱/۰۱` for the fixed date. | No install candidate. | Blocked |
| Hook and callback execution | One live date filter callback per request transformed the original date. | No install candidate. | Blocked |
| Cross-file initialization | Required classes and the integration helper loaded through native PHP. | The source profile and independent linkage reject required behavior. | Blocked |
| Asset loading | The settings response emitted the plugin CSS URL. The copied plugin and assets matched the source byte for byte. | No assets published. | Blocked |
| Deactivation and reactivation | Options persisted. A fresh inactive request returned `2024/03/20` with no plugin date callback. Reactivation restored the Jalali result and a single callback. | No install candidate. | Blocked |

The build submitted all 13 unchanged PHP files to `ProtectedArtifactService::build()`, independently within one set. The API returned `SPP_C_DECLARATION` at `persian-calendar.php:13:1` (recorded before the 2026-12-04 amendment). The compiler identifies this as the absence of the initial strict-types declaration in that revision. The plugin also depends on executable top-level setup, relative file loading, shared constants, cross-file class instantiation and a four-argument date callback. The separate compiler probes reject these dependency patterns under the approved profile. [Build and artifact inspection](ARTIFACT-INSPECTION.md) · [Independent compilation findings](INDEPENDENT-COMPILATION-LIMITATIONS.md)

## Performance

Each baseline has five fresh frontend and five fresh authenticated admin requests. An auto-prepended test script measured elapsed time from the start of PHP request execution to shutdown, with no HTTP transfer time. The first request and median of the next four are reported per route. Peak heap is the highest observed allocation for that route. Performance varies with PHP configuration and process caches.

| PHP | Frontend first / repeated median, ms | Admin first / repeated median, ms | Max heap front / admin, MiB |
| --- | ---: | ---: | ---: |
| 8.0.30 | 85.04 / 83.07 | 94.44 / 96.79 | 34.59 / 39.56 |
| 8.1.34 | 87.98 / 85.49 | 97.08 / 97.98 | 34.54 / 39.53 |
| 8.2.36 | 83.82 / 84.03 | 96.40 / 94.46 | 33.86 / 38.84 |
| 8.3.6 | 85.05 / 84.22 | 96.52 / 164.86 | 36.08 / 40.18 |
| 8.4.28 | 85.97 / 87.17 | 96.35 / 100.66 | 33.57 / 38.50 |
| 8.5.13 | 88.22 / 149.71 | 96.83 / 169.52 | 35.89 / 40.01 |

The native baseline loaded zero SPP Runtime files and zero SPBs. Protected request latency, Runtime files loaded, SPBs loaded, signature verification time, and VM time could not be measured for this plugin. [Raw request samples](PERSIAN-CALENDAR-BASELINE-SAMPLES.jsonl) · [Version matrix and reproduction](TEST-RESULTS.md)
