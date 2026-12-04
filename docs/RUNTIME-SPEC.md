# Sheyda PHP Protector --- Runtime Specification

**Status:** Revised MVP draft\
**Runtime target:** PHP 8.0--8.5\
**Implementation:** Pure PHP\
**Licensing:** Not part of this runtime; راست‌چین integration remains
external

## 1. Purpose

The SPP Runtime loads and executes signed SPB bytecode packages on
customer WordPress hosting. It must not require a proprietary PHP
extension, binary loader, Composer, or shell access.

The runtime protects code by executing bytecode rather than distributed
original PHP source. It is not a sandbox and cannot prevent a host
administrator from patching or instrumenting the runtime.

## 2. Compatibility contract

-   Minimum supported PHP: 8.0.
-   Maximum supported PHP: 8.5.
-   CI must run the full runtime suite on PHP 8.0, 8.1, 8.2, 8.3, 8.4,
    and 8.5.
-   Runtime source must parse and execute on PHP 8.0.
-   Use no PHP API introduced after 8.0 unless capability-checked with a
    tested fallback.
-   No SPP-specific extension is mandatory.
-   Standard PHP facilities required by the selected crypto provider
    must be documented. If the chosen provider needs an unavailable
    capability, verification must fail clearly rather than silently
    downgrade.

## Scalar typing compatibility

The Runtime must not assume that protected source files use `declare(strict_types=1)`.

- The absence of the declaration represents PHP's default weak scalar typing mode.
- The package/module execution context must retain the source unit's typing mode and, critically, the effective mode of each call site. SPB 1.0 realizes this as bit 2 of each function descriptor: a call inherits the enclosing function's recorded mode.
- VM-to-VM and VM-to-native calls must apply the caller's effective scalar typing mode in accordance with PHP semantics.
- The current WordPress imports accept the exact types in their capability definitions. WordPress declares these parameters without scalar types, so the bridge forwards the approved arguments unchanged.
- The callee's own source-file declaration must not silently determine the caller's argument coercion behavior.
- Runtime/bootstrap code's own `strict_types` declaration, if any, must not change the semantics of protected user code.
- Unsupported boundary cases must fail explicitly before an incorrect result is returned; they must not be silently coerced under a different mode.
- Runtime tests must compare weak and strict scalar parameter/return behavior against native PHP on PHP 8.0–8.5.

## 3. Runtime package structure

Suggested shipped structure:

``` text
sheyda-protector/
  Bootstrap.php
  Loader.php
  Runtime.php
  Package/
    Reader.php
    Validator.php
    Manifest.php
    Section.php
  Crypto/
    CryptoProviderInterface.php
    Ed25519Verifier.php
    Sha256.php
    AesGcmProvider.php        # optional, only after key-management approval
  VM/
    VirtualMachine.php
    ExecutionContext.php
    CallFrame.php
    OperandStack.php
    Opcode.php
    InstructionDecoder.php
    ExceptionDispatcher.php
  Bridge/
    NativeCallDispatcher.php
    SymbolResolver.php
    CallableAdapter.php
    WordPressAdapter.php
  Diagnostics/
    RuntimeException.php
    ErrorMapper.php
```

No `Licensing/`, `LicenseClient`, `LeaseStore`, activation endpoint, or
license state is part of SPP Runtime.

## 4. Bootstrap and loading

The bootstrap must: 1. load runtime classes using a deterministic local
mechanism; 2. register protected package entry points; 3. resolve
package paths only from trusted product configuration; 4. reject path
traversal and unexpected symlinks where relevant; 5. initialize
request-scoped runtime state; 6. avoid executing package instructions
before verification completes.

Runtime initialization must be idempotent within a PHP request.

## 5. Package verification pipeline

1. Read a bounded snapshot and validate the canonical header and section directory.
2. Select the trusted public key, verify section digests, and verify the Ed25519 signature.
3. Check the authenticated product identity, manifest mirrors, and Runtime and PHP compatibility ranges.
4. Verify bytecode and native import policy before creating an execution context.

SPB 1.0 stores plaintext bytecode. [Approved reader order](architecture/ADR/ADR-001-spb-container.md#reader-order)

Never execute partially verified bytecode. Never trust unverified
metadata to allocate unbounded memory or choose arbitrary files.

## 6. Cryptography

The runtime verifies package authenticity with Ed25519 and content
digests with SHA-256.

Crypto implementation policy: - use a maintained, reviewed
implementation; - do not implement Ed25519 or AES-GCM from scratch; -
document provider requirements and test vectors; - support the full PHP
8.0--8.5 matrix; - fail closed if verification cannot be completed; -
never silently skip signature verification.

Encryption is optional. Since the runtime executes locally, any key
available to it can potentially be recovered by a sufficiently capable
host administrator. Do not ship a universal secret and claim strong
confidentiality. AES-256-GCM must remain disabled in production until a
separate key-management ADR establishes a defensible provisioning model.

## 7. Virtual Machine

### 7.1 Execution model

-   Each execution uses an isolated request-scoped `ExecutionContext`.
-   Each function invocation creates a `CallFrame`.
-   Operand stack and local-variable storage are bounded.
-   VM instructions are decoded and validated before dispatch.
-   The VM must not use `eval()`, `assert()` with executable strings, or
    generated PHP source as its execution engine.
-   Native PHP interactions are dispatched only through `IMPT`
    descriptors and the bridge.

### 7.2 Required limits

Define configurable hard limits for: - maximum package size; - maximum
section size and count; - maximum instruction count per package and per
execution; - maximum operand-stack depth; - maximum call-frame depth; -
maximum recursion depth; - maximum array/object allocations attributable
to VM operations; - maximum constant/string size; - maximum execution
steps per entry point.

Limits must fail deterministically and must not be silently disabled in
production.

### 7.3 PHP value semantics

The VM must explicitly define: - null, boolean, integer, float, and
string representation; - array key coercion and ordering; - comparison
and arithmetic behavior; - truthiness; - argument/default handling; -
exception propagation; - object identity and property access; - type
checking and coercion rules.

PHP behavior must not be approximated casually. Where exact
compatibility is not implemented, the compiler must reject the
construct.

## 8. Native PHP bridge

The bridge allows protected code to interact with PHP and WordPress
without attempting to virtualize the host application.

Required capabilities for MVP: - approved function calls; - class
construction and method calls; - property access under declared
policy; - constants; - callable adaptation; - exception translation.

The bridge must: - resolve only declared imports; - preserve argument
count and ordering; - preserve return values; - propagate supported
Throwable types; - avoid arbitrary dynamic invocation based on untrusted
strings; - expose a deterministic diagnostic when a symbol is
unavailable.

## 9. WordPress callback behavior

This is a critical compatibility area.

Implement and test: - registration through `add_action()` and
`add_filter()`; - accepted argument counts; - callback argument
forwarding; - filter return-value propagation; - callback identity
stability; - successful removal through `remove_action()` and
`remove_filter()`; - closures and supported callable forms; - callback
lifecycle and reference cleanup at request end.

A wrapper that can register but cannot later be removed is not
compatible enough for production.

## 10. PHP version matrix

Every release candidate must run automated tests on:

  PHP version   Status
  ------------- ----------
  8.0           Required
  8.1           Required
  8.2           Required
  8.3           Required
  8.4           Required
  8.5           Required

Tests must include package loading, signature verification, all
implemented opcodes, exceptions, bridge calls, callback identity, and
representative WordPress integrations.

If a specific PHP minor version is temporarily unsupported, the product
metadata and documentation must say so explicitly. Do not advertise
8.0--8.5 until all six versions pass.

## 11. Diagnostics

Diagnostics may include: - SPP runtime version; - SPB format version; -
package ID and product ID; - compiler build ID; - active PHP version; -
stable error code; - protected source location when source maps are
enabled.

Diagnostics must not disclose original source code, private keys,
encryption keys, decrypted payloads, or sensitive customer data.

## 12. Caching and memory

-   Cache only verified metadata or decoded structures with explicit
    versioning.
-   Cache invalidation must be deterministic.
-   Do not write decrypted payloads to persistent disk by default.
-   PHP cannot guarantee secure memory erasure; clear temporary buffers
    where practical without claiming forensic erasure.
-   Keep caches bounded and avoid global mutable VM state across
    requests.

## 13. Error handling

  Condition                       Required behavior
  ------------------------------- ---------------------------------------
  Invalid signature/digest        Reject package
  Malformed SPB                   Reject before execution
  Unsupported opcode              Reject package
  PHP version mismatch            Clear compatibility error
  Missing crypto provider         Fail closed for required verification
  Missing native symbol           Deterministic bridge exception
  VM resource limit exceeded      Stop execution with stable error
  Unsupported language semantic   Build-time rejection preferred

License validation is not a runtime responsibility. If the product
requires a راست‌چین check, that check is performed by the product's
official integration outside the SPP VM and according to راست‌چین's own
documented API/SDK.

## 14. Runtime acceptance criteria

-   Runtime executes on PHP 8.0--8.5.
-   No proprietary extension or binary loader is required.
-   SPB signature and bounds are verified before execution.
-   No `eval()`-based execution exists.
-   All implemented instructions have unit tests.
-   Native bridge and WordPress callback tests pass.
-   Runtime does not contain license activation, lease, or offline grace
    logic.
-   Failure paths are deterministic and do not leak protected source.
