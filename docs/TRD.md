# Sheyda PHP Protector (SPP)

## Technical Requirements & Architecture

**Document status:** Revised architecture baseline\
**Specification version:** 1.1\
**Runtime target:** PHP 8.0--8.5\
**Execution model:** Pure PHP runtime; no proprietary extension, binary
loader, or shell access\
**Licensing:** Externalized to راست‌چین (RTL-Theme); SPP does not
implement license validation

## 1. Purpose and scope

Sheyda PHP Protector protects the implementation of PHP products
distributed to customer-controlled WordPress hosting environments. Its
purpose is code protection, not licensing, entitlement management,
activation control, or payment enforcement.

SPP compiles an explicitly supported subset of PHP into a versioned
proprietary bytecode package (`.spb`) and executes it using a PHP
Virtual Machine implemented in PHP.

The system aims to: - prevent direct reading and straightforward copying
of original PHP source; - increase the cost of static analysis and
reverse engineering; - make automated reconstruction less reliable by
distributing bytecode rather than source; - detect package corruption
and unauthorized modification; - integrate with WordPress, WooCommerce,
and Elementor through a controlled native-PHP bridge.

SPP must not claim that reverse engineering is impossible. A customer
who controls the server can inspect or modify the PHP runtime and
observe execution. The design raises the effort and skill required; it
does not create a tamper-proof environment.

## 2. Explicit non-goals

The following are outside SPP: - license activation, license
verification, lease issuance, offline license grace, domain binding,
installation identity, revocation, entitlement checks, and license
recovery; - payment, customer account, subscription, or marketplace
order logic; - a remote execution service required for core product
functionality; - a complete implementation of the PHP language; - a
security sandbox for running untrusted third-party code; - protection of
public assets such as CSS, JavaScript, images, fonts, and translation
files unless a separate product requirement is approved.

**Licensing boundary:** Products continue to use the official راست‌چین
licensing mechanism. The product's normal integration with that
mechanism remains a product/marketplace concern. SPP must neither
duplicate nor replace it. The exact راست‌چین API, SDK, hooks, and failure
semantics must be taken from its official integration documentation;
this specification intentionally does not invent endpoints or protocol
details.

## 3. Fixed architectural decisions

  -----------------------------------------------------------------------
  Concern                             Decision
  ----------------------------------- -----------------------------------
  Minimum customer PHP version        PHP 8.0

  Maximum supported customer PHP      PHP 8.5
  version                             

  Runtime implementation              Pure PHP

  Required PHP extension              No SPP-specific extension

  Required binary loader              No

  Required shell access on customer   No
  host                                

  Core execution location             Customer server (local)

  Remote execution                    Not required

  PHP language coverage               Explicit, tested subset

  Executable representation           SPP bytecode in `.spb` package

  VM execution                        Interpreter written in PHP; no
                                      `eval()`

  Package integrity                   SHA-256 digests and Ed25519
                                      signature

  Payload confidentiality             Optional authenticated encryption,
                                      subject to key-management ADR

  Licensing                           راست‌چین, external to SPP
  -----------------------------------------------------------------------

PHP 8.0--8.5 support means the same supported product package must run
correctly on each declared PHP minor version, unless a package manifest
explicitly narrows its compatibility range. It does not mean every PHP
8.x language feature is supported by the compiler.

## 4. System components

1.  **Compiler** --- parses source, checks the supported PHP subset,
    lowers AST to IR, and emits bytecode.
2.  **Package builder** --- assembles metadata, bytecode, symbol tables,
    imports, optional source maps, hashes, and signature.
3.  **Runtime bootstrap** --- loads the SPP runtime and registers
    protected modules.
4.  **Package reader/verifier** --- validates bounds, format version,
    digests, and signature before execution.
5.  **Virtual Machine** --- interprets bytecode in request-scoped
    execution contexts.
6.  **Native bridge** --- mediates calls to approved PHP functions,
    classes, objects, and WordPress APIs.
7.  **WordPress adapter** --- integrates plugin/theme lifecycle, hooks,
    callbacks, and diagnostics.
8.  **Build/key infrastructure** --- holds release signing keys and
    produces reproducible protected packages.

There is no SPP licensing server or licensing subsystem.

## PHP scalar typing and `strict_types` policy

`declare(strict_types=1)` is **optional**, never a prerequisite for compiling a PHP source file or a product.

- A source file without a `strict_types` declaration uses PHP's default weak scalar typing semantics.
- A source file with `declare(strict_types=1)` uses strict scalar typing semantics for calls made from that source file, according to PHP's call-site rules.
- The compiler must not inject, prepend, or require `declare(strict_types=1)` in user source.
- The compiler must preserve the original source unit's typing mode and the call-site typing mode for every relevant call. It must not infer strictness from the project, package, directory, or another source unit.
- Cross-file calls must preserve the typing mode of the caller, not silently inherit the callee file's mode.
- Calls crossing the VM/native PHP bridge must preserve PHP-compatible scalar argument and return-type behavior. If the current bridge cannot faithfully preserve a particular case, the compiler must reject that case with a dedicated, actionable diagnostic rather than changing behavior.
- Native parameters that PHP leaves untyped must receive their arguments unchanged. The current WordPress capabilities enforce their approved argument types before dispatch.
- The absence of `strict_types` is not an unsupported feature and must never produce a declaration/linking diagnostic.
- Tests must include weak-mode and strict-mode callers, weak-mode and strict-mode callees, cross-file calls, native PHP imports, scalar parameters, scalar return types, and boundary values. Compare observable behavior with native PHP on every supported PHP version.
- This policy does not require the compiler to support every PHP construct. Genuine unsupported syntax or semantics must still be rejected precisely.

The implementation must treat typing mode as a PHP semantic property, not as a source-format validation rule.

## 5. Build and deployment environments

### 5.1 Compiler/build environment

-   PHP 8.2+ is recommended for the compiler toolchain.
-   Composer may be used for development/build dependencies.
-   Use a real PHP parser such as `nikic/PHP-Parser`; never parse PHP
    with regular expressions.
-   Build dependencies are not required on customer hosting.
-   The release signing private key is available only in controlled
    release infrastructure.
-   Builds should be deterministic where practical.
-   CI must test generated packages against every supported runtime
    version: PHP 8.0, 8.1, 8.2, 8.3, 8.4, and 8.5.

### 5.2 Customer environment

-   PHP 8.0 through PHP 8.5.
-   Standard WordPress-compatible web server and PHP SAPI.
-   No proprietary PHP extension or binary loader.
-   No Composer or shell requirement.
-   Runtime files are shipped with the protected product.
-   Writable storage is not required for licensing by SPP. Any cache
    must be optional, bounded, and used only for runtime performance.
-   Outbound HTTPS is not required for SPP code execution.

### 5.3 Runtime compatibility policy

The runtime source must be syntactically valid on PHP 8.0. It may use
only APIs available in PHP 8.0 unless a feature is guarded by a reliable
capability check and has a fallback. CI must execute the complete
runtime test suite on PHP 8.0--8.5.

The compiler may understand newer syntax only when it can lower that
syntax into semantics supported by the runtime. The compiler must reject
syntax or semantics it cannot faithfully preserve.

## 6. High-level build and execution flow

1.  Developer selects source files and protection configuration.
2.  Compiler parses PHP source into AST.
3.  Compatibility analyzer validates syntax and semantic constraints.
4.  AST is lowered into a PHP-version-independent SPP IR.
5.  IR is validated and translated into bytecode.
6.  Package builder writes `.spb` sections and metadata.
7.  Package builder calculates section digests and signs the canonical
    package representation.
8.  Runtime validates package structure, compatibility, digests, and
    signature.
9.  Runtime decrypts protected sections if encryption is enabled and a
    valid key-delivery design exists.
10. VM executes bytecode and uses the native bridge for explicitly
    described native PHP interactions.

No license check appears in this flow. A product may independently run
its راست‌چین integration according to راست‌چین's official requirements.

## 7. Security model and trust boundaries

### 7.1 Protected assets

-   original PHP source and implementation details;
-   proprietary algorithms and business logic;
-   package integrity and authenticity;
-   release signing private keys;
-   build configuration and source maps.

### 7.2 Adversary assumptions

Assume an attacker may: - download and inspect every distributed product
file; - read the complete PHP runtime; - run the product under a
debugger or instrumented PHP environment; - modify local files and
runtime code; - inspect inputs, outputs, memory-visible values, and
native bridge calls; - use static and AI-assisted reverse engineering.

Do not assume the customer host is trusted.

### 7.3 Security properties

SPP provides: - source transformation into non-source bytecode; - signed
package integrity and publisher authenticity; - bounded package parsing
and strict rejection of malformed input; - optional payload encryption
as defense-in-depth; - reduced exposure of source-level names and
structure, according to compiler policy.

SPP cannot guarantee: - secrecy from an administrator with full control
of the host; - prevention of runtime patching; - prevention of all
dynamic observation or reconstruction; - confidentiality of data that
must be exposed to PHP or WordPress APIs; - prevention of all copying
after a package has been legitimately delivered.

### 7.4 Cryptography

-   SHA-256 for content digests.
-   Ed25519 for package signatures.
-   AES-256-GCM only if a reviewed key-management design is approved.
-   Never invent cryptographic algorithms.
-   Signing and encryption keys are separate.
-   The private signing key must never be shipped.
-   A public verification key may be embedded in the runtime.
-   A signature authenticates the package; it does not hide bytecode.
-   Encryption is not a substitute for a sound key-delivery design. A
    universal decryption secret embedded in the distributed runtime is
    recoverable and must not be presented as strong protection.

## 8. PHP subset and semantics

The supported subset is defined in the approved source contract (`architecture/ADR/ADR-003-php-subset.md`, `architecture/PHP-SUBSET.md`) and reflected in `BYTECODE-SPEC.md`. Each feature must
have: - parser support status; - exact semantic contract; - lowering
rules; - runtime behavior; - PHP 8.0--8.5 compatibility tests; -
documented exclusions.

Initial scope should prioritize ordinary plugin architecture:
namespaces, classes, methods, properties, interfaces, traits,
scalar/array values, control flow, exceptions, closures within explicit
constraints, and WordPress callbacks.

Unsupported constructs must produce actionable build errors. Silent
semantic changes are forbidden.

## 9. WordPress integration

The VM does not virtualize WordPress. WordPress remains native PHP.
Protected code calls WordPress through the native bridge.

Required initial integration coverage: - `add_action()` /
`add_filter()`; - callback argument counts and return values; - callback
identity and `remove_action()` / `remove_filter()`; - closures and
callable wrappers; - plugin bootstrap and lifecycle hooks; - WordPress
error handling and logging; - representative WooCommerce and Elementor
integrations.

A passing simple hook test is not sufficient evidence of full WordPress
compatibility.

## 10. Performance and operational requirements

-   Runtime must avoid parsing PHP source at customer request time.
-   Package verification may be cached only with a defined integrity and
    invalidation strategy.
-   Execution contexts must be request-scoped.
-   Cache sizes, package sizes, instruction counts, stack depth,
    recursion, and allocations must be bounded.
-   Do not persist decrypted bytecode by default.
-   Diagnostics must identify product, package, compiler, runtime, PHP
    version, and a non-sensitive error code.
-   Never log private keys, plaintext secrets, or full decrypted
    payloads.

## 11. Failure behavior

-   Invalid signature or digest: reject package execution.
-   Unsupported SPB format: report a compatibility error.
-   Malformed or out-of-bounds section: reject before execution.
-   Unsupported bytecode opcode: reject package.
-   PHP version outside manifest range: report a clear compatibility
    error.
-   Missing required crypto capability: fail closed for the affected
    verification/encryption operation.
-   VM/native bridge failure: map to a deterministic protected-runtime
    exception without exposing source.
-   راست‌چین license failure: handled by the product's official راست‌چین
    integration, not by SPP.

## 12. Definition of done

MVP is complete only when: - a documented PHP subset compiles and
executes correctly; - unsupported syntax is rejected with useful
diagnostics; - package tampering is detected before execution; - runtime
passes the PHP 8.0--8.5 test matrix; - no SPP-specific extension, binary
loader, Composer, or shell is required on customer hosting; - WordPress
hook/callback integration passes automated tests; - representative real
plugin classes run correctly; - performance is measured against native
PHP; - threat model and known limitations are documented; - no SPP
licensing server, lease, activation, or offline-license code remains.
