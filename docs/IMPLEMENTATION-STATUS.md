# SPP implementation status

## Current phase and acceptance

**Phase 0 · Architecture review pending.** The architecture records retain their proposed status. [ADR index](architecture/ADR/README.md)

**Phase 1 · Source-to-IR implementation and local matrix complete.** The compiler implements the proposed PoC profile. The hosted CI workflow and recorded architecture approval remain pending acceptance. [Compiler architecture](compiler/COMPILER-ARCHITECTURE.md) · [Phase 1 compiler contract](architecture/ADR/ADR-011-phase-1-compiler-contract.md)

**Phase 2 · Awaiting the approved opcode and operand contract.** The generator, bytecode verifier, and disassembler remain pending. [Bytecode ADR](architecture/ADR/ADR-004-bytecode-and-validation.md)

## Completed Phase 0 tasks

- Inspected the working tree, source, dependencies, test infrastructure, conventions, CI configuration, and documentation. Audited all four baseline specifications together. [Architecture audit](architecture/ARCHITECTURE-AUDIT.md)
- Consolidated seven existing ADR drafts and added decisions covering compiler dependencies, runtime packaging, and diagnostics/source maps. Each record includes alternatives, trade-offs, and security, performance and compatibility implications. [ADR index](architecture/ADR/README.md)
- Specified the initial PHP feature classifications, constraints and tests, and pinned the exact native source and behavior for the PoC design. [PHP subset](architecture/PHP-SUBSET.md) · [PoC design](architecture/POC-DESIGN.md)
- Designed the test suites, fixture signing, matrix, artifact checks, fuzzing, and performance measurement. Reran the existing native reference case. [Test strategy](architecture/TEST-STRATEGY.md)

## Approved architecture decisions

The project specifications and explicit user requirements set the baseline. They require a PHP-only interpreter targeting PHP 8.0–8.5, a self-contained customer runtime, the versioned SPB contract, signed-package verification, and a controlled Native Bridge. Licensing remains the responsibility of the external product integration. The new Phase 0 ADRs are proposals awaiting review.

## Implemented Phase 1 components

- Compiler-only Composer manifest and lockfile in `Libs` pin PHP-Parser 5.10.0. The parser targets PHP 8.0, retains source ranges and lexical names, and reads selected PHP as data.
- The feature registry and recursive analyzer reject unmapped or disallowed AST forms, check declarations and cross-file names, and verify initialization, type and value facts, call targets, and the WordPress policy.
- The transformer returns deterministic typed IR with explicit forward blocks and terminators. The independent validator checks scope, flow, references, types, and policy from IR alone. [Feature registry](compiler/FEATURE-REGISTRY.md) · [IR contract](compiler/IR-SPEC.md) · [AST transformation](compiler/AST-TRANSFORMATION.md) · [Diagnostics](compiler/DIAGNOSTICS.md)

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
| Dependency installation | Clean Composer install resolved PHP-Parser 5.10.0. `composer audit --locked` reported no advisories. |
| Compiler and IR | `php tests/compiler/run.php` passed 128 checks on 64-bit PHP 8.2.36, 8.3.6, 8.4.28, and 8.5.13. Checks include the WordPress reference IR digest, parser acceptance and rejection, linking, flow, and invalid IR. |
| Native semantic fixtures | `php tests/compatibility/native.php` passed on 64-bit PHP 8.0.30, 8.1.34, 8.2.36, 8.3.6, 8.4.28, and 8.5.13. |
| WordPress native reference | `php tests/integration-wordpress/reference-poc.php /var/www/html/wordpress` passed on the same six PHP builds against the local WordPress 7.1.4 tree. An approved upstream archive and digest are still needed for reproducible WordPress CI evidence. |
| Hosted CI | Added the compiler and native compatibility jobs. The hosted run remains unverified. [Workflow](../.github/workflows/compiler.yml) |
| Signed runtime, cryptography, performance | Bundled-provider, signed-format, VM, fuzz and benchmark evidence remain pending. |

## Next recommended action

Record the Phase 0 and Phase 1 architecture review, then verify the hosted compiler and native jobs. Approve the opcode IDs, operand widths, descriptor layout, and verifier rules in ADR 004 before translating validated IR into bytecode. [Phase 1 compiler contract](architecture/ADR/ADR-011-phase-1-compiler-contract.md) · [Bytecode ADR](architecture/ADR/ADR-004-bytecode-and-validation.md)
