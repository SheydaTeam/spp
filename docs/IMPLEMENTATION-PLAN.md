# Sheyda PHP Protector --- Implementation Plan

**Status:** Revised plan\
**Target runtime:** PHP 8.0--8.5\
**Priority:** Code protection and runtime correctness\
**Licensing:** راست‌چین; explicitly outside SPP

## 1. Implementation strategy

Do not start by implementing a complete PHP VM. That scope is too large
and the semantic edge cases will make early progress misleading.

Build a narrow vertical slice that compiles and runs one realistic
WordPress plugin class, then expand the supported subset based on actual
product code.

The first milestone is not "encrypt PHP files." It is proving that a
small, precisely specified PHP subset can be compiled into SPB bytecode
and executed correctly through a PHP-only runtime on PHP 8.0--8.5.

## 2. Fixed decisions

-   Project name: Sheyda PHP Protector (SPP).
-   Runtime language: pure PHP.
-   Customer PHP support: 8.0, 8.1, 8.2, 8.3, 8.4, 8.5.
-   No SPP-specific extension or binary loader.
-   No Composer or shell requirement on customer hosting.
-   Executable format: SPB.
-   Runtime: custom bytecode interpreter written in PHP.
-   Licensing: use راست‌چین's existing licensing integration; do not
    build license activation, validation, leases, offline grace, or a
    licensing server in SPP.
-   Core product logic executes locally.
-   Compiler must reject unsupported syntax and semantics.
-   No `eval()` as VM execution.

## 3. Repository layout

Suggested monorepo:

``` text
sheyda-php-protector/
  docs/
    TRD.md
    BYTECODE-SPEC.md
    RUNTIME-SPEC.md
    IMPLEMENTATION-PLAN.md
    ADR/
  packages/
    compiler/
    runtime/
    format/
    test-fixtures/
  tools/
    spp-build/
    spp-inspect/
  tests/
    compiler/
    runtime/
    integration-wordpress/
    compatibility/
    fuzz/
  examples/
    wordpress-plugin-poc/
```

Compiler/build dependencies may use Composer. The distributed runtime
must be self-contained and must not require Composer on the customer
server.

## 4. Phase 0 --- Freeze unresolved architecture decisions

Before substantial implementation, write and approve ADRs for: 1. exact
SPB magic/header/directory binary encoding; 2. canonical signing
representation and Ed25519 provider; 3. package key rotation and
public-key distribution; 4. whether encryption is enabled at all in MVP;
5. if encryption is enabled, key provisioning/wrapping and threat-model
limits; 6. PHP subset semantics and unsupported constructs; 7. native
import policy and dynamic call restrictions; 8. callback wrapper
identity and lifecycle; 9. PHP 8.0--8.5 CI/runtime compatibility matrix.

Do not add a license-server ADR. راست‌چین owns the license-validation
workflow. If its official integration must be invoked from product code,
document that integration separately using its official API/SDK
documentation.

**Important security decision:** Signed bytecode is the minimum
integrity baseline. Encryption must not be enabled merely to make the
package look more secure. A decryption key embedded in the distributed
runtime is extractable. If a credible key strategy is not available,
keep payload encryption out of MVP.

## 5. Phase 1 --- PHP subset and semantic test suite

### Tasks

-   Integrate `nikic/PHP-Parser` in the compiler.
-   Create a feature registry with `supported`, `limited`, and
    `unsupported` states.
-   Define exact semantics for each supported construct.
-   Build fixtures from representative Sheyda/WordPress plugin code.
-   Reject unsupported AST nodes with file, line, and actionable
    explanation.
-   Add differential tests where equivalent native PHP and VM execution
    results can be compared.

### Required scalar typing semantics

`declare(strict_types=1)` is optional. Files without it must compile using PHP's default weak scalar typing; files with it must preserve strict call-site behavior.

- Never require or auto-insert `declare(strict_types=1)`.
- Phase 1 must identify the typing mode of each source unit and add native-PHP differential fixtures for weak and strict behavior.
- Phase 2 must carry typing mode through IR routines and callable descriptors so each call site inherits its enclosing function's mode.
- Phase 3 must serialize the required per-callable typing metadata in SPB without ambiguity; SPB 1.0 uses bit 2 of the `FUNC` flags.
- Phases 4–6 must preserve the mode across VM execution, Native Bridge calls, callbacks, and generated artifacts.
- WordPress bridge tests must check that approved values reach untyped native parameters unchanged and that native callbacks bind arguments according to PHP's call-site rules.
- Phase 7 must include weak/strict cross-file and native-boundary regression tests on PHP 8.0–8.5.
- If a specific typing case is not implemented faithfully, reject only that case with a dedicated diagnostic. Do not reject a file merely because it lacks a `declare` statement, and do not emit `SPP_C_DECLARATION` for that reason.

### Initial feature scope

-   namespace and imports;
-   functions and constants;
-   classes, interfaces, traits, inheritance;
-   methods, properties, visibility, static members;
-   constructors and destructors;
-   scalar and array literals;
-   local variables and assignments;
-   supported operators and control flow;
-   exceptions;
-   closures/arrow functions with explicitly bounded capture behavior;
-   selected magic methods.

### Deferred

-   references and aliasing;
-   generators;
-   enums and attributes until fully specified;
-   anonymous classes;
-   variable variables;
-   `eval()` and runtime code generation;
-   unrestricted reflection;
-   dynamic properties and arbitrary dynamic member resolution.

### Exit criteria

-   Every accepted AST node has tests.
-   Unsupported syntax fails during build, not at customer runtime.
-   PHP 8.0--8.5 behavior is covered by the compatibility suite.

## 6. Phase 2 --- IR and bytecode core

### Tasks

-   Define IR independent of parser node classes.
-   Implement constant and symbol pools.
-   Implement function and class descriptors.
-   Implement a small initial opcode set.
-   Define stack effects and operand validation.
-   Add bytecode verifier for instruction boundaries and branch targets.
-   Add a disassembler for developer diagnostics.

### Exit criteria

-   Simple functions, branches, arrays, and calls compile into
    deterministic bytecode.
-   Invalid bytecode is rejected by verifier tests.
-   Compiler output is stable for identical inputs where practical.

## 7. Phase 3 --- SPB package format and signatures

### Tasks

-   Implement fixed-width header and section directory.
-   Freeze endianness, integer widths, length limits, and canonical
    serialization.
-   Implement section digests using SHA-256.
-   Implement Ed25519 signing in release tooling and verification in
    runtime.
-   Add key IDs and documented public-key rotation.
-   Implement package inspector and malformed-package tests.
-   Fuzz the parser and validator.

### Exit criteria

-   Any byte-level package modification causes verification failure.
-   Oversized, truncated, overlapping, and malformed sections are
    rejected.
-   Private signing keys never appear in source repositories or customer
    packages.

## 8. Phase 4 --- PHP-only runtime and VM

### Tasks

-   Implement bounded package reader.
-   Implement signature verification before execution.
-   Implement request-scoped execution context and call frames.
-   Implement operand stack, locals, dispatch loop, and exception
    handling.
-   Implement the defined PHP value semantics.
-   Implement resource limits.
-   Add source-map-aware diagnostics.
-   Run tests on PHP 8.0 through 8.5.

### Exit criteria

-   Runtime source parses on PHP 8.0.
-   Full runtime suite passes on all six PHP versions.
-   No `eval()` or generated-source execution.
-   No SPP-specific extension or binary loader is needed.

## 9. Phase 5 --- Native PHP and WordPress bridge

### Tasks

-   Implement explicit import descriptors.
-   Implement native function and class dispatch.
-   Implement callable adapters.
-   Integrate `add_action`, `add_filter`, `remove_action`, and
    `remove_filter`.
-   Verify accepted argument counts and filter return values.
-   Test closure lifetime and callback identity.
-   Add WooCommerce and Elementor integration fixtures.

### Exit criteria

-   A protected WordPress plugin can register, execute, and remove
    callbacks correctly.
-   Bridge access is constrained to declared imports.
-   Representative real-world plugin code passes integration tests.

## 10. Phase 6 --- Product packaging and developer workflow

### Tasks

-   Build a CLI compiler/package command for release engineering.
-   Add protection configuration and include/exclude rules.
-   Generate a package manifest and build report.
-   Integrate the runtime bootstrap into a test plugin.
-   Preserve public assets and translation files as normal product files
    unless explicitly configured otherwise.
-   Document debugging, source maps, and error reporting.
-   Ensure product packaging does not interfere with the official
    راست‌چین licensing integration.

### Exit criteria

-   One complete test plugin can be built and installed from a release
    package.
-   The normal product-side راست‌چین licensing flow continues to work
    independently.
-   Build failures are actionable and reproducible.

## 11. Phase 7 --- Hardening and release

### Security tests

-   malformed and truncated package corpus;
-   invalid signatures and digests;
-   invalid indexes and branch targets;
-   resource exhaustion attempts;
-   native import abuse;
-   callback identity/removal cases;
-   source-map leakage review;
-   package key rotation;
-   runtime patching threat-model review.

### Performance tests

Measure: - package loading and verification time; - cold and warm
execution; - memory usage; - opcode throughput; - native bridge
overhead; - comparison against native PHP for representative plugin
workloads.

### Release gate

Do not advertise PHP 8.0--8.5 until CI passes on all six versions.
Publish the exact supported PHP subset and known limitations.

## 12. Proof of Concept acceptance target

The first end-to-end PoC should contain: - one namespaced class; -
constructor and properties; - two or three methods; - a WordPress hook
registration; - one filter callback returning a modified value; - one
call to a native WordPress function; - one exception path; - one SPB
package with a valid signature.

The same PoC must run on PHP 8.0, 8.1, 8.2, 8.3, 8.4, and 8.5.

## 13. AI Coding Agent execution prompt

Use the following prompt as the initial instruction for an
implementation agent:

> You are implementing Sheyda PHP Protector (SPP), a PHP-only bytecode
> compiler and runtime for protecting WordPress product code.
>
> Treat `TRD.md`, `BYTECODE-SPEC.md`, `RUNTIME-SPEC.md`, and this
> implementation plan as the project requirements. Read all documents
> before writing code. Do not invent missing specifications. If an
> implementation decision is not defined, stop and propose an ADR rather
> than silently choosing behavior.
>
> Fixed constraints: - Customer runtime must support PHP 8.0 through PHP
> 8.5. - Runtime must be pure PHP and parse on PHP 8.0. - No proprietary
> extension, binary loader, Composer, or shell may be required on
> customer hosting. - Compile only a documented PHP subset. Reject
> unsupported syntax and semantics. - Use a real PHP parser; never parse
> PHP with regular expressions. - Execute SPB bytecode through a custom
> PHP interpreter. - Never use `eval()` or generated PHP source as the
> VM execution mechanism. - Verify package structure, bounds, digests,
> and signature before execution. - Keep signing private keys outside
> source repositories and customer packages. - Do not implement
> licensing, activation, leases, offline grace, or a license server.
> راست‌چین is the external licensing authority; do not invent its API.
>
> Work phase by phase. Start with Phase 0: inspect the specifications,
> list ambiguities and contradictions, and propose the ADRs needed to
> freeze them. Do not begin the full VM until the PHP subset, bytecode
> encoding, signature model, and a realistic WordPress PoC are
> sufficiently specified.
>
> For each phase, provide: 1. a concise implementation plan; 2.
> files/classes to add or change; 3. tests to add; 4. compatibility
> considerations for PHP 8.0--8.5; 5. security and performance risks; 6.
> acceptance criteria.
>
> `declare(strict_types=1)` is optional. Absence of the declaration means PHP weak scalar typing and must not block compilation. Never inject the declaration. Preserve strict/weak call-site semantics across source units, VM calls, and Native Bridge calls; add differential tests. A typing case that cannot be preserved must receive a precise unsupported-semantics diagnostic, not a generic declaration/linking error.

> Never claim a feature is supported until tests demonstrate its
> behavior on all declared PHP versions.

## 14. Explicit exclusions checklist

The following must not be implemented inside SPP: - license server or
license API; - activation/deactivation workflow; - signed license tokens
or leases; - seven-day offline grace; - domain or installation
binding; - license revocation/recovery; - local license cache or license
clock rollback logic.

Those responsibilities remain with راست‌چین and the product's official
integration.
