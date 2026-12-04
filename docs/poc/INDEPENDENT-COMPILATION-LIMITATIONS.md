# Independent compilation limitations

> **Historical record.** The diagnostics and requirement statements below describe the compiler revision before the 2026-12-04 source-contract amendments. The strict-types declaration is now optional and the conventional `ABSPATH` guard is recognized, so the recorded header diagnostic and message no longer match current behavior. The cross-file, top-level, constant, inheritance, and callback limitations remain.

The unchanged entry starts its executable body with an `ABSPATH` check. That compiler revision required `declare(strict_types=1)` before the named namespace and rejected it with `SPP_C_DECLARATION` at line 13, column 1. Its public Build API message was “A declaration or call target could not be linked.” The compiler diagnostic for the same location said “Start the source with <?php and declare(strict_types=1);.” Individual Build API checks rejected all 13 files with the same first code. Changing the header alone would leave the required dependencies below.

| Dependency | Classification | Evidence and effect |
| --- | --- | --- |
| Same-unit namespace imports and final-class instantiation | SUPPORTED | Independent profile probes compiled an alias calling its local declaration and a final class constructed inside its own unit. |
| Cross-file class resolution | UNSUPPORTED | The provider compiled in isolation and the consumer failed with `SPP_C_UNSUPPORTED_SEMANTICS` for `class`. Persian Calendar constructs a converter defined in another file. |
| Cross-file function resolution | UNSUPPORTED | The provider compiled in isolation and the consumer failed with `SPP_C_UNSUPPORTED_SEMANTICS` for `function`. Persian Calendar loads a shared integration helper in a different file. |
| Shared constants | UNSUPPORTED | A typed unit's reference to a plugin constant failed with `SPP_C_UNSUPPORTED_SEMANTICS` for `constant`. Persian Calendar shares location, version and options constants. |
| Inheritance, interfaces, traits and static methods | UNSUPPORTED | Each dedicated probe failed with `SPP_C_UNSUPPORTED_SYNTAX`. The actual plugin uses static startup and lifecycle methods. |
| WordPress callbacks and closures | LIMITED | The approved bridge supports fixed method and closure signatures. The real `wp_date` filter takes four arguments. A probe with that accepted count failed with `SPP_C_UNSUPPORTED_SEMANTICS` for `callback`. |
| Autoloading, `include`, `require` and dependency paths | UNSUPPORTED | Autoload was rejected as a native function call. Both relative file-loading expressions were rejected as `source-execution`. Keeping release paths intact cannot establish symbol linkage. |
| Startup and initialization order | BLOCKED | Persian Calendar defines constants, requires files, registers activation and starts the plugin at top level. A top-level call was rejected. Loading a generated bootstrap verifies and returns a handle. The integration must explicitly invoke exports, and WordPress does not use the plugin file's return value to start a VM. |
| Duplicate declarations | UNSUPPORTED | The duplicate declaration probe failed with `SPP_C_DECLARATION`. The Phase 6 artifact regression also checks duplicate qualified declarations across independent units. |

Repeated inclusion and independent package identity passed for the control fixture. Each include returns a separate verified handle, and it binds only its own module. There is no protected constructor or lifecycle invocation implied by a file load. These properties do not reproduce Persian Calendar's native setup. [Probe log](PERSIAN-CALENDAR-TEST-LOG.txt) · [Protected artifact loader](../runtime/PROTECTED-ARTIFACT-LOADER.md)

For a subsequent compatibility evaluation, select an existing product boundary that keeps native WordPress startup and dependent PHP files in the host and delegates a standalone eligible module through explicit exports. Qualifying an unchanged full plugin with these dependencies would require a separately approved architecture decision. No source or compiler changes were made to turn this rejection into an acceptance.
