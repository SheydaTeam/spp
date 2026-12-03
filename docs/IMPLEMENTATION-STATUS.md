# SPP implementation status

## Current phase and acceptance

**Phase 0 · Architecture review pending.** The requested documentation is prepared. The implementation plan requires review and approval of Phase 0 decisions before Phase 1. The compiler, bytecode generator, signed package, runtime and VM are later phase work. [Implementation plan](IMPLEMENTATION-PLAN.md)

**Phase 1 · Implementation blocked on architecture approval.** ADR 011 proposes the exact parser release, reconciles multi-namespace parsing with the proposed subset's one-namespace-per-file rule, and places validated IR in Phase 1. The existing Phase 0 prerequisite still applies. [Phase 1 compiler contract](architecture/ADR/ADR-011-phase-1-compiler-contract.md)

## Completed Phase 0 tasks

- Inspected the working tree, source, dependencies, test infrastructure, conventions, CI configuration, and documentation. Audited all four baseline specifications together. [Architecture audit](architecture/ARCHITECTURE-AUDIT.md)
- Consolidated seven existing ADR drafts and added decisions covering compiler dependencies, runtime packaging, and diagnostics/source maps. Each record includes alternatives, trade-offs, and security, performance and compatibility implications. [ADR index](architecture/ADR/README.md)
- Specified the initial PHP feature classifications, constraints and tests, and pinned the exact native source and behavior for the PoC design. [PHP subset](architecture/PHP-SUBSET.md) · [PoC design](architecture/POC-DESIGN.md)
- Designed the test suites, fixture signing, matrix, artifact checks, fuzzing, and performance measurement. Reran the existing native reference case. [Test strategy](architecture/TEST-STRATEGY.md)

## Approved architecture decisions

The project specifications and explicit user requirements set the baseline. They require a PHP-only interpreter targeting PHP 8.0–8.5, a self-contained customer runtime, the versioned SPB contract, signed-package verification, and a controlled Native Bridge. Licensing remains the responsibility of the external product integration. The new Phase 0 ADRs are proposals awaiting review.

## Pending decisions and known risks

| Review item | Remaining decision or risk |
| --- | --- |
| Container and semantics | Review the exact header, signing bytes, descriptor/opcode rules, source grammar, and callback signatures before those contracts are frozen. |
| Ed25519 verification | Select and approve a maintained PHP provider and isolated verification path. Verify compatibility and dependency isolation across PHP 8.0–8.5. [Signing ADR](architecture/ADR/ADR-002-signing-and-key-rotation.md) |
| Platform | Confirm whether first-profile deployment can be 64-bit only. Choose minimum tested PHP patches and the pinned WordPress fixture. |
| Runtime and product boundaries | Freeze bundle namespace isolation, artifact binding, hook failure cleanup, diagnostic exposure, and the representative Sheyda plugin, theme, WooCommerce and Elementor workflows during the responsible phases. |
| Security limits | The unmodified runtime can detect unauthorized package modification. Host administrators control runtime code, trust anchors, and observation. Native calls can change WordPress state before failure, and PHP cannot guarantee a diagnostic after host termination or memory exhaustion. |
| Performance | Measure the bundled verifier and bounded decode/dispatch behavior on representative workloads. Establish release thresholds for latency and memory against the native baseline. |

## Test status

| Verification | Observed result |
| --- | --- |
| PHP lint | Existing fixture and runner passed on PHP 8.3.6 and 8.5.13. |
| WordPress native reference | Reran the reference against the local WordPress 7.1.4 tree. Translation, isolated domain, callbacks, identity, removal, re-entry, and the declared exception passed on PHP 8.3.6 and 8.5.13. The reference class SHA-256 matched the PoC design. |
| Signed runtime and full matrix | Pending implementation. There is no signed PoC or complete runtime suite. The host lacks target PHP 8.0, 8.1, 8.2, and 8.4 binaries in the inspected toolchain. |
| Cryptography and performance | Bundled-provider, signed-format, fuzz and benchmark evidence remain pending. The earlier host Sodium vector check does not exercise the proposed bundled PHP verifier. |

## Next recommended action

Record the Phase 0 review and resolve ADR 011, including the first PHP profile, namespace policy, parser pin, and integer-width assumption. After approval, create the compiler-only Composer manifest and lockfile, then use the pinned parser and analyzer registry to accept the reference class and reject unsupported AST fixtures with a file, range, and reason. [Architecture audit](architecture/ARCHITECTURE-AUDIT.md) · [ADR index](architecture/ADR/README.md) · [Phase 1 compiler contract](architecture/ADR/ADR-011-phase-1-compiler-contract.md)
