# ADR-007 · Component boundaries and dependency direction

**Status** · Proposed

## Context

SPP includes separate compiler, format, runtime, WordPress, developer tooling, and test responsibilities.

## Problem

Sharing implementation details can import build dependencies into hosting or let execution occur before package validation.

## Available options

Use one coupled application, duplicate the format rules in compiler and runtime, or share only the versioned format contract and policy-independent validation.

## Recommended decision

Use separate compiler and runtime packages with dependencies on a neutral format package. Keep the public load-to-execute handoff explicit.

## Advantages

Tools can check SPB bytes without WordPress or the VM. Compiler parser objects stay in the front end.

## Disadvantages

Cross-component changes to the wire contract need coordinated fixtures and careful versioning.

## Security implications

Signature and product-policy checks belong at loading. The VM accepts a fully validated and bound module.

## Performance implications

Shared codecs avoid duplicating parsing logic. Runtime dispatch remains direct, with no extra service boundary.

## Compatibility implications

Shared format code follows the PHP 8.0 runtime baseline. Build-only tooling can use the compiler PHP target.

## Consequences

Enforce dependencies and verify independent clean build and clean runtime loading in CI.

The compiler and runtime are independent consumers of the versioned SPB contract. The first signed WordPress proof of concept uses the same boundaries as the product release. The table assigns responsibilities to components. The package paths follow the proposed repository layout. [Implementation plan](../../IMPLEMENTATION-PLAN.md)

| Component | Proposed location | Responsibility and output |
| --- | --- | --- |
| Compiler | `packages/compiler` | Orchestrate source selection, analysis, lowering, and generation. Return a compiled unit with build diagnostics and metadata for packaging. |
| PHP AST Analyzer | `packages/compiler` | Parse with `nikic/php-parser`, resolve supported names, and check syntax and semantics against the feature registry. Report rejected nodes with a stable code, file, line, and reason. |
| PHP-to-SPP IR Transformer | `packages/compiler` | Lower analyzed PHP to explicit operations and control flow. Keep PHP parser objects out of the IR and keep source locations as build metadata. |
| Bytecode Generator | `packages/compiler` | Resolve labels and pool references, emit instructions and descriptors defined by the format, and verify the result against the shared structural rules. |
| SPB Package Builder | `packages/compiler` | Assemble canonical package bytes, calculate section digests, and sign through the build-side signing provider. Publish the SPB only after the builder's integrity checks succeed. |
| SPB Package Reader and Validator | `packages/format`, wired by `packages/runtime` | Validate the bounded container layout, obtain and authenticate the expected snapshot, and validate the authenticated sections and bytecode before publication. Runtime loading supplies the public keyring, compatibility checks, and product import policy. |
| Signature Verification | `packages/runtime` | Invoke the bundled Ed25519 provider with the canonical signing bytes, detached signature, and configured public key. Distinguish an invalid signature from an unavailable verifier. |
| Virtual Machine | `packages/runtime` | Interpret verified SPP instructions directly in PHP. Dispatch declared native operations through the bridge. |
| Execution Context and Call Frames | `packages/runtime` | Hold request-local state and per-root execution budgets. Create a bounded frame for each protected invocation and share the active budget across synchronous re-entry. |
| Native PHP Bridge | `packages/runtime` | Bind declared import IDs to explicit native capabilities approved for the product. Apply the declared argument, result, and exception rules. |
| WordPress Integration Layer | `packages/runtime` | Supply the WordPress bindings and stable callback wrappers. Wire protected entry points into the native product lifecycle. |
| Developer CLI and Build Tools | `tools/spp-build`, `tools/spp-inspect` | Expose source selection, packaging, build reports, and bytecode inspection on the build side. Delegate validation to the components that own the rules. |
| Automated Tests | `tests`, `packages/test-fixtures` | Exercise component contracts, compatibility, malformed inputs, and equivalent behavior between installed native and protected WordPress workflows. |

## Shared SPB contract

`packages/format` owns the container and section encodings, version identifiers, instruction encoding and operand rules, and import IDs and call shapes. It can also provide PHP 8.0-compatible binary codecs and policy-independent bytecode validation. A tool that validates a compiler output and a runtime that validates a loaded package use the same wire definitions. Changes to serialized bytes, opcode semantics, or capability meanings follow the format's version rules. [SPB container](ADR-001-spb-container.md) · [Bytecode and validation](ADR-004-bytecode-and-validation.md) · [Native imports](ADR-005-native-bridge-and-wordpress.md#imports)

The dependency direction is compiler → format and runtime → format. Format code depends only on the PHP baseline. The compiler uses build-time inputs and shared wire definitions. It has no dependency on runtime dispatch, loading, callback wrapper identity, or WordPress registrations. The runtime ships its format code, verification provider, and runtime components as local PHP files. PHP-Parser, compiler IR, build tooling, Composer and the private signing key belong to the build environment. The developer inspector can use the shared reader and format rules without creating a VM or invoking a native capability. [Signing and verification](ADR-002-signing-and-key-rotation.md) · [Runtime loading](ADR-006-compatibility-and-acceptance.md#runtime-loading)

## Build and load handoffs

The compiler must account for every parsed source construct, including unsupported nodes in unreachable branches. Every accepted feature links its PHP semantic contract, lowering, runtime behavior, exclusions, and test cases. Reject unsupported source before creating a signed release artifact. [PHP subset](ADR-003-php-subset.md)

The package reader first validates section count, lengths, and offsets against the bounded snapshot. It then authenticates the stored bytes with SHA-256 section digests and Ed25519. After authentication, validate the metadata, compatibility ranges, instruction indexes and boundaries, branch targets, and symbol and import references. The runtime binds the verified imports under trusted product policy and publishes the executable module only after all checks succeed. The VM takes that verified, bound module as input and executes instructions in bounded frames. Package verification protects the deployed code when the runtime and trust anchors are intact. Host administrators control both. [SPB reader order](ADR-001-spb-container.md#reader-order) · [Verifier and budgets](ADR-004-bytecode-and-validation.md#verifier-and-budgets)

WordPress calls enter through the integration layer and its approved bridge bindings. The request-scoped adapter reuses the native wrapper for each protected closure or instance-method identity. It passes the hook name and priority through to WordPress so the matching removal call uses the same registration identity. WordPress controls accepted-argument slicing and receives the protected filter's returned value. [WordPress callback policy](ADR-005-native-bridge-and-wordpress.md#wordpress-callbacks)

## Boundary acceptance tests

- Build and inspect an SPB on the build side without loading VM or WordPress classes. Check that the compiler and runtime agree on golden bytes and reject the same structurally invalid bytecode.
- Load the shipped runtime without compiler dependencies, customer-side Composer, or native crypto. Verify that malformed boundaries, invalid signatures, bad instruction and symbol references, and disabled imports stop execution before protected side effects. Run the complete runtime suite on PHP 8.0–8.5. [Compatibility and acceptance](ADR-006-compatibility-and-acceptance.md#verification)
- Through real WordPress hook APIs, register and remove both actions and filters. Verify argument order and accepted counts, filter return values, identity for method and closure wrappers, removal at the original priority, and lifetime across the request. Test that a removed callback stops running and unrelated registrations still run. [WordPress callback policy](ADR-005-native-bridge-and-wordpress.md#wordpress-callbacks)
