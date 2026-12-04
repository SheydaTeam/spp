# HamArz encoding status

**Status: not encoded.** The four target units are `Init.php`, `Utils.php`, `ApplyPrice.php`, and `Panel.php` under `example/sheyda-hamarz`.

Run the repeatable probe:

```sh
php tests/poc/build-hamarz.php
```

Observed on 2026-12-04:

| Unit | Result | First blocker |
| --- | --- | --- |
| `Init.php` | Blocked | Conditional class declaration and top-level `if` execution at line 10 |
| `Utils.php` | Blocked | Static class declaration at line 18 |
| `ApplyPrice.php` | Blocked | Public untyped properties with defaults at line 7 |
| `Panel.php` | Blocked | Include guard execution and inheritance at line 12 |

Each unit is capped at 50 diagnostics, so the probe reports the first blocker rather than a complete count.

## Supported increment

`if`/`elseif`/`else` now lowers to one forward branch per condition and a merged join. This removes `elseif` from the Deferred syntax set. Compiler checks cover a returning chain, a joining assignment chain, and an incomplete chain that must be rejected.

## Remaining profile gaps

The four units still depend on features the current profile defers:

- conditional class declarations and other executable top-level statements;
- static classes, static methods, static properties, and `self::`/`static::` calls;
- class inheritance and `parent::` calls;
- untyped or defaulted instance properties;
- loops, `foreach`, `switch`, `try`/`catch`/`finally`, and `break`/`continue`;
- class constants, user constants, keyed arrays, and dynamic array access;
- includes and other source-execution forms;
- the wider WordPress native surface used by the plugin.

Encoding all four therefore requires phased compiler work, not a source-header change. The probe is the acceptance gate for each increment: a unit remains blocked until it completes the protected build without diagnostics.
