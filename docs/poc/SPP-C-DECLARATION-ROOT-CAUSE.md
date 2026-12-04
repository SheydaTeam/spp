# Persian Calendar `SPP_C_DECLARATION` investigation

**`ROOT_CAUSE_FOUND_BUILD_STILL_BLOCKED`**

This report describes the compiler revision used for the original investigation. The [current source contract](../architecture/ADR/ADR-011-phase-1-compiler-contract.md#consequences) makes the strict-types declaration optional. Diagnostic assertions below apply to the original revision.

Persian Calendar 1.5.2 reached the compiler's source-profile check on PHP 8.5.13 with PHP-Parser 5.10.0. All 13 files parsed successfully. Each file's first AST statement is the WordPress `if (!defined('ABSPATH'))` guard, a `Stmt_If`. That compiler revision required a `Stmt_Declare` with `strict_types=1` as the first statement. The error points to the guard because it occupies that position. All 13 files also lack a named namespace. The namespace requirement remains part of the approved source profile; the declaration requirement was removed on 2026-12-04. [Source profile](../architecture/ADR/ADR-003-php-subset.md#source-contract) · [Compiler contract](../architecture/ADR/ADR-011-phase-1-compiler-contract.md) · [Header check](../../packages/compiler/src/Analysis/SyntaxAnalyzer.php#L25)

The original Build API mapped both errors to “A declaration or call target could not be linked.” That wording originated in the API's diagnostic formatter. The compiler rejected the files before lexical name normalization, semantic declaration registration, or call-target resolution. The change gives source-header and namespace diagnostics separate fixed public messages. It preserves the error code, severity, stage, feature, source coordinates, ordering, and source acceptance rules. Raw parser and compiler text remains private. [Build diagnostic formatter](../../packages/compiler/src/Build/BuildService.php#L155) · [Public diagnostic contract](../build/BUILD-MANIFEST.md)

## Exact failure sites

The supplied `/tmp/spp-manual-verify.iCjZSQvG/build/build-report.json` records the complete-set result and 13 separate single-unit attempts. Its whole-set diagnostic list exactly matches the entry file's individual list. The harness put `persian-calendar.php` first, followed by the other paths in byte order. After validating the selection, `ProtectedArtifactService` processed units in caller order and returned as soon as the first failed. [PoC harness](../../tests/poc/build-persian-calendar.php#L35) · [Artifact build loop](../../packages/compiler/src/Build/ProtectedArtifactService.php#L48)

The retained source copy matched the original plugin directory. Each source SHA-256 matched the supplied report. Running `ParserAdapter::parse()` and `SyntaxAnalyzer::inspect()` over every source reproduced the ordered `(code, feature, line, column)` entries of every individual attempt. Together the individual reports contain 17 declaration errors and 526 unsupported-syntax errors. The whole-set report repeats the first unit's 22 diagnostics. Every first diagnostic came from the same header check.

| Source unit | First `SPP_C_DECLARATION` (`source`) | Additional `SPP_C_DECLARATION` (`namespace`) | Total diagnostics |
| --- | --- | --- | ---: |
| `persian-calendar.php` | `13:1`, `Stmt_If` | `1:1`, no namespace node | 22 |
| `includes/class-persca-admin.php` | `14:1`, `Stmt_If` | Capped | 50 |
| `includes/class-persca-date-converter.php` | `14:1`, `Stmt_If` | Capped | 50 |
| `includes/class-persca-plugin.php` | `13:1`, `Stmt_If` | Capped | 50 |
| `integrate/acf.php` | `12:1`, `Stmt_If` | Capped | 50 |
| `integrate/edd.php` | `10:1`, `Stmt_If` | Capped | 50 |
| `integrate/jet-appointments-booking.php` | `13:1`, `Stmt_If` | Capped | 50 |
| `integrate/jet-booking.php` | `13:1`, `Stmt_If` | `1:1`, no namespace node | 20 |
| `integrate/jet-engine.php` | `6:1`, `Stmt_If` | Capped | 50 |
| `integrate/jet-form-builder.php` | `6:1`, `Stmt_If` | `1:1`, no namespace node | 18 |
| `integrate/jet-smart-filters.php` | `6:1`, `Stmt_If` | `1:1`, no namespace node | 33 |
| `integrate/persca-integration-helpers.php` | `11:1`, `Stmt_If` | Capped | 50 |
| `integrate/woocommerce.php` | `27:1`, `Stmt_If` | Capped | 50 |

The raw header message in that revision was “Start the source with `<?php` and `declare(strict_types=1);`.” The missing-namespace check emits “Declare a named namespace.” and anchors the range to byte zero (`1:1`) because there is no node to point to. The syntax pass appends that error after its traversal. In nine files the 50-diagnostic cap excludes that final entry. The full parsed AST confirms zero `Stmt_Namespace` nodes in all 13 files. [Inspection, cap, and location handling](../../packages/compiler/src/Analysis/SyntaxAnalyzer.php#L42)

## Where the declaration code can originate

| Origin | Conditions that produce `SPP_C_DECLARATION` | Persian Calendar evidence |
| --- | --- | --- |
| [`SyntaxAnalyzer::inspect()` header check](../../packages/compiler/src/Analysis/SyntaxAnalyzer.php#L29) | The opening token or first statement fails the strict-types header shape. The error attaches to the first statement when present. | All 13 first diagnostics. |
| [`SyntaxAnalyzer::inspect()` namespace checks](../../packages/compiler/src/Analysis/SyntaxAnalyzer.php#L42) | An unnamed or additional `Stmt_Namespace` is reported at its node. A missing namespace uses the file-start range. | Four reported missing namespaces. The other nine exceeded the cap. |
| [`ParserAdapter::normalize()`](../../packages/compiler/src/Source/ParserAdapter.php#L56) | The PHP-Parser `NameResolver` reports a lexical declaration or alias error, such as a duplicate import alias. Parser grammar failures are separately classified as `SPP_C_SYNTAX`. | The failed source preflight prevented normalization. |
| [`Analyzer::module()`](../../packages/compiler/src/Analysis/Analyzer.php#L83) | Invalid namespace, alias, import or declaration identifier, an alias/declaration collision, duplicate class or function, or a PHP-reserved class name. | Semantic analysis did not run. |
| [`Analyzer::classDeclaration()`, `signature()`, `declaredType()`](../../packages/compiler/src/Analysis/Analyzer.php#L138) | Invalid or duplicate property, method or parameter names, an annotated constructor return type, or missing or unsupported routine type metadata that reaches semantic analysis. | Semantic analysis did not run. |
| [`Analyzer::closure()`](../../packages/compiler/src/Analysis/Analyzer.php#L587) | An invalid or duplicate closure capture local. | Semantic analysis did not run. |

`BuildService::build()` catches `CompilationException` and maps each diagnostic to its public fields. `ProtectedArtifactService::build()` returns the first failed unit's list with an empty deployment. The `source` declaration feature currently comes only from the header check, so its public message can describe that check without copying raw source or parser text. Actual unresolved calls in a syntactically accepted routine use `SPP_C_UNSUPPORTED_SEMANTICS`, such as the isolated missing-function probe. [Compiler gate](../../packages/compiler/src/Compiler.php#L58) · [Diagnostic mapping](../../packages/compiler/src/Build/BuildService.php#L68) · [Function resolution](../../packages/compiler/src/Analysis/Analyzer.php#L467)

## Resolution and module boundaries

- Within a compiler invocation, paths are normalized and processed in byte-sorted order. Each clean file undergoes lexical resolution with PHP-Parser, which retains original spelling and records name attributes and qualified declaration names. Ordinary `use` and `use function` aliases apply only to their file's namespace block. The passing two-file compiler fixture indexes `Different\Label` and `Different\compute`, then binds them from a caller in `Test` through aliases. Reversing the input order produces identical IR. [Compiler ordering](../../packages/compiler/src/Compiler.php#L39) · [Cross-file fixture](../../tests/compiler/run.php#L158)
- The semantic analyzer first collects imports and registers top-level class and function declarations and their signatures for every selected file. Class and function keys use case-folded qualified names. Methods live in the owning class's table with case-folded keys. After registration, the analyzer checks constructor bodies and then function and method bodies. Call-graph checks run after body checks, before IR lowering. Constructor and signature restrictions apply during their respective phases. Conditional declarations cannot enter these tables because the syntax pass rejects functions and classes outside the direct namespace body. [Semantic pass order](../../packages/compiler/src/Analysis/Analyzer.php#L51) · [Declaration shapes](../../packages/compiler/src/Analysis/SyntaxAnalyzer.php#L94)
- Function calls bind to a selected declaration or an explicit approved native import. Unqualified calls have no dynamic PHP global fallback. A method requires a statically known receiver and a declared public instance method. Class construction selects a registered final class. The constant expression check accepts `true`, `false`, and `null`, and rejects user constants. A PHP `use` declaration names a target within the available compiler scope and cannot load another source file. [Function, method, and class resolution](../../packages/compiler/src/Analysis/Analyzer.php#L467) · [Constant expressions](../../packages/compiler/src/Analysis/Analyzer.php#L376)
- The protected Build API intentionally creates a one-source `BuildRequest` for each supplied unit. The aggregate check detects duplicate qualified declarations across verified packages and does not register symbols across them. The linked compiler and the lower-level `BuildService` can accept multiple selected files in one request. The two APIs have different approved module boundaries. The existing successful independent fixture uses aliases and objects within one unit. Its cross-unit reference fixture fails even when the provider comes first. Persian Calendar's first failure would occur under either selection model because the header requirement applies to every source. [Protected artifact contract](../build/PROTECTED-PHP-ARTIFACT.md#independent-compilation) · [Build request scope](../../packages/compiler/src/Build/BuildRequest.php#L26) · [Independent Build API controls](../../tests/artifacts/build.php)

## Independent blockers in Persian Calendar

These constructs are present in the unchanged inputs or were isolated in targeted profile probes. The observed reports are bounded by the diagnostic cap, and the whole plugin did not reach semantic analysis.

| Blocker | Observed example or isolated result |
| --- | --- |
| Executable file-scope code and runtime source loading | `persian-calendar.php:13` guards entry and calls `exit`. Lines 18–21 define product constants and lines 24–26 execute `require_once`. Lines 30–33 register static lifecycle methods. Moving any single declaration would leave these operations in the executable source. |
| Conditional function declarations | `integrate/persca-integration-helpers.php:19–24` defines `persca_enqueue_core_assets()` inside `if (!function_exists(...))`. |
| Cross-unit class and function dependencies | `includes/class-persca-plugin.php:38` expects `PERSCA_Date_Converter` from a different input, and line 41 reads `PERSCA_Admin::OPTIONS_KEY`. `integrate/acf.php:36–41` calls helpers defined in another input. Isolated cross-file class and function references in otherwise valid sources report `SPP_C_UNSUPPORTED_SEMANTICS`. |
| Constants, class forms, static members, and routine signatures | Product constants such as `PERSCA_PLUGIN_DIR`, class constants, non-final classes, static calls/properties/methods, non-public methods, property defaults, optional parameters and nullable types. Examples include the static timezone cache in `includes/class-persca-date-converter.php:98–101` and the admin constructor default at `includes/class-persca-admin.php:47`. |
| WordPress imports and callback ABI | `includes/class-persca-plugin.php:106` registers the four-argument `wp_date` filter. The date method starts at line 408. With `wp_date` explicitly allowed in an isolated probe, the four-argument registration still fails with `SPP_C_UNSUPPORTED_SEMANTICS` for `callback`. [Approved callback model](../architecture/ADR/ADR-005-native-bridge-and-wordpress.md#wordpress-callbacks) |
| Other unsupported forms visible in the syntax pass | Foreach, break, continue, elseif, keyed arrays and append-style access, nested assignments, captures/parameters/assignments by reference, dynamic calls and member access, and closures outside the approved form. The report also contains unsupported Boolean, comparison, coalescing, cast and ternary expressions, `empty`, `isset`, `instanceof`, `echo`, `global`, static locals, `unset`, and `__FILE__`. |

The existing independent-profile suite separately confirms exclusions for interfaces, traits, inheritance and runtime autoload registration. Those are standalone controls, rather than additional causes of the 17 declaration errors above. [Profile probes](../../tests/poc/independent-profile.php) · [Feature registry](../compiler/FEATURE-REGISTRY.md)

## Reproduction and observed result

The minimal fixture contains a named namespace and no calls or declarations to link. The compiler parses it and emits the single header diagnostic at `2:1`. A second synthetic case uses the `ABSPATH` guard and reproduces both declaration errors. The tests assert code, feature, range, public wording, caller ordering, and atomic failure through the protected API. [Minimal fixture](../../tests/compiler/fixtures/missing-strict-types.php) · [Compiler regression](../../tests/compiler/run.php#L84) · [Protected API regression](../../tests/artifacts/build.php#L160)

```bash
cd /var/www/html/spp
set -eo pipefail
investigation=$(mktemp -d /tmp/spp-declaration-verify.XXXXXXXX)
/usr/bin/php8.5 tools/spp-bytecode build "$investigation/minimal" "$PWD" \
  tests/compiler/fixtures/missing-strict-types.php || test "$?" -eq 1
/usr/bin/php8.5 tests/compiler/run.php
/usr/bin/php8.5 tests/poc/independent-profile.php
SPP_TEST_PHP=/usr/bin/php8.5 bash tests/artifacts/matrix.sh build "$investigation/control"
SPP_TEST_PHP=/usr/bin/php8.5 bash tests/artifacts/matrix.sh runtime "$investigation/control"

source_dir=/tmp/spp-manual-verify.iCjZSQvG/source
diff -qr -- /var/www/html/wordpress/wp-content/plugins/persian-calendar "$source_dir"
status=0
/usr/bin/php8.5 tests/poc/build-persian-calendar.php "$source_dir" "$investigation/persian-calendar" \
  2>&1 | tee "$investigation/persian-calendar-build.log" || status=$?
test "$status" -eq 3
jq -e '(.wholeSet.success == false) and (.wholeSet.manifest == null) and (.publishedFiles == [])
  and ((.units | length) == 13) and all(.units[]; .individuallyAccepted == false)' \
  "$investigation/persian-calendar/build-report.json"
```

The complete-set rerun on PHP 8.5.13 exited `3`, failed on `persian-calendar.php:13:1`, and produced no protected outputs. Its report is `/tmp/spp-declaration-repro.DeSJyhwC/build/build-report.json`, with console output in `/tmp/spp-declaration-repro.DeSJyhwC/build.log`. Compared with the supplied report, the source hashes, outcomes, diagnostic codes, features, ranges, and order were identical. Only declaration messages and remediation text changed.

The 132 compiler assertions, 17 independent-profile probes, and Phase 6 build and standalone runtime controls passed on PHP 8.5.13. The 8.5 control logs are under `/tmp/spp-declaration-controls.eDtn3rVx`. Phase 6 build controls also passed on PHP 8.3.6 with the same deployment hash inventory, with evidence in `/tmp/spp-declaration-php8.3.bGH5G1df/build.log`. The optional 8.2 and 8.4 control reruns did not start because the temporary interpreters from the previous matrix were absent. These controls provide test evidence for the diagnostic change and supported fixtures. Persian Calendar remains blocked by the approved profile and its independent unsupported dependencies. [PoC readiness](PHASE-8-READINESS.md)
