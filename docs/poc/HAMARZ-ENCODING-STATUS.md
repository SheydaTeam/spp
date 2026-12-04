# HamArz encoding status

**Status · Blocked.** The four unchanged inputs are `Init.php`, `Utils.php`, `ApplyPrice.php`, and `Panel.php` under `example/sheyda-hamarz`. The complete build emitted zero deployment files. A protected WordPress installation and ZIP are pending.

Run the repeatable probe:

```sh
php8.5 tests/poc/build-hamarz.php
```

Observed on 2026-12-05 with PHP 8.3.6 and 8.5.13. The complete build exits `3` at `Init.php:10:1` with `SPP_C_UNSUPPORTED_SYNTAX`. Individual probes report the following first diagnostics.

| Unit | Result | First blocker |
| --- | --- | --- |
| `Init.php` | `source` at 10:1 | Conditional native class declaration and file-scope execution |
| `Utils.php` | `static-member` at 21:2 | Static property with an associative array default |
| `ApplyPrice.php` | `property` at 9:2 | Public untyped property with a default |
| `Panel.php` | `source` at 12:1 | Dependency guard before declaring a class that extends `Sheyda\Panel` |

Syntax inspection reports up to 50 diagnostics per unit. The first failure occurs before name linking. The independent Build API would also reject references between the selected files after those syntax and semantic gaps are addressed. [Build probe](../../tests/poc/build-hamarz.php) · [Independent artifact contract](../build/PROTECTED-PHP-ARTIFACT.md#independent-compilation)

## Supported increment

- The compiler supports public integer and string class constants and resolves `::class` to a string literal. VM-only concrete classes still have statically bound instance dispatch. [Compiler checks](../../tests/compiler/run.php)
- Conditions in the typed subset use PHP truthiness for booleans, integers, strings, null and closed lists. Signed differential tests compare both result and operand evaluation order for `if`/`elseif`, `!`, short-circuit operators and ternaries. The existing build and runtime suites passed on PHP 8.3.6 and 8.5.13 for this increment. [Differential tests](../../tests/runtime/execute.php)
- A test compiles the cache-reset body from `Init.php` to a signed SPB and invokes it through a native test adapter. The WordPress test verifies native callback identity and removal and a two-package preload. Missing, modified, or substituted peer packages fail before the test class is published. Both PHP 8.3.6 and 8.5.13 passed. [Signed callback and group fixture](../../tests/poc/hamarz-static-callback.php)
- The original plugin passed lifecycle, class compatibility, Panel registration, WooCommerce price persistence, and price-update hook checks on PHP 8.3.6, WordPress 7.1.5, WooCommerce 11.2.1, Elementor 4.3.5, and Sheyda Panel 2.5.0.0. The disposable WordPress harness records the four source hashes before staging and verifies the staged copies. [Installed-site harness](../../tests/poc/hamarz-wordpress.sh)

## Remaining profile gaps

The four units still depend on features the current profile defers:

- conditional class declarations and other executable top-level statements;
- static methods, static properties, cross-file calls, and late static binding;
- class inheritance and `parent::` calls;
- untyped or defaulted instance properties;
- loops, `foreach`, `switch`, `try`/`catch`/`finally`, and `break`/`continue`;
- native class constants, user constants, keyed arrays, and dynamic array access;
- scoped includes for the shipped templates and fixed widget set;
- the wider WordPress native surface used by the plugin.

The next format decision must define signed linking of the protected units and the PHP class boundary. Implement the smallest linked fixture with a static callback, a public mutable property, and a private method reached through a subclass before expanding to the full set. Then run the same installed-site checks on the verified protected plugin. [Proposed native class decision](../architecture/ADR/ADR-012-hamarz-native-abi.md)
