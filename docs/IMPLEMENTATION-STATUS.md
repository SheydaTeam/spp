# SPP implementation status

## Current phase and acceptance

**Phase 0 · Architecture decisions for later milestones remain in review.** ADR 011 and the Phase 2 scope of ADR 004 have been approved. [ADR index](architecture/ADR/README.md)

**Phase 1 · Source-to-IR implementation and local matrix pass.** ADR 011 records approval of the compiler contract. Hosted CI remains unverified. [Compiler architecture](compiler/COMPILER-ARCHITECTURE.md) · [Phase 1 compiler contract](architecture/ADR/ADR-011-phase-1-compiler-contract.md)

**Phase 2 · Complete against the local acceptance criteria.** The version 1.0 generator, verifier, and disassembler passed the applicable PHP 8.0–8.5 checks. Hosted CI remains unverified. [Bytecode ADR](architecture/ADR/ADR-004-bytecode-and-validation.md) · [Verifier and command usage](bytecode/VERIFIER.md)

## Completed Phase 0 tasks

- Inspected the working tree, source, dependencies, test infrastructure, conventions, CI configuration, and documentation. Audited all four baseline specifications together. [Architecture audit](architecture/ARCHITECTURE-AUDIT.md)
- Consolidated seven existing ADR drafts and added decisions covering compiler dependencies, runtime packaging, and diagnostics/source maps. Each record includes alternatives, trade-offs, and security, performance and compatibility implications. [ADR index](architecture/ADR/README.md)
- Specified the initial PHP feature classifications, constraints and tests, and pinned the exact native source and behavior for the PoC design. [PHP subset](architecture/PHP-SUBSET.md) · [PoC design](architecture/POC-DESIGN.md)
- Designed the test suites, fixture signing, matrix, artifact checks, fuzzing, and performance measurement. Reran the existing native reference case. [Test strategy](architecture/TEST-STRATEGY.md)

## Approved architecture decisions

The project specifications and explicit user requirements set the baseline. They require a PHP-only interpreter targeting PHP 8.0–8.5, a self-contained customer runtime, the versioned SPB contract, signed-package verification, and a controlled Native Bridge. Licensing remains the responsibility of the external product integration. ADR 011 approves the source subset and IR milestone. ADR 004 approves the numeric opcode table, operand widths, descriptors, import contract references, and verifier rules for Phase 2.

## Implemented Phase 1 components

- Compiler-only Composer manifest and lockfile in `Libs` pin PHP-Parser 5.10.0. The parser targets PHP 8.0, retains source ranges and lexical names, and reads selected PHP as data.
- The feature registry and recursive analyzer reject unmapped or disallowed AST forms, check declarations and cross-file names, and verify initialization, type and value facts, call targets, and the WordPress policy.
- The transformer returns deterministic typed IR with explicit forward blocks and terminators. The independent validator checks scope, flow, references, types, and policy from IR alone. [Feature registry](compiler/FEATURE-REGISTRY.md) · [IR contract](compiler/IR-SPEC.md) · [AST transformation](compiler/AST-TRANSFORMATION.md) · [Diagnostics](compiler/DIAGNOSTICS.md)

## Implemented Phase 2 components

- The compiler independently validates the IR, assigns deterministic pool and descriptor indexes, emits instruction streams, resolves forward labels, and attaches private source ranges. [Operand encoding](bytecode/OPERAND-ENCODING.md)
- The PHP 8.0-compatible format package decodes all 24 approved opcodes and verifies the raw sections, references, calls, instruction boundaries, stack joins, initialization, callback proofs, constructor throws, and work limits. [Opcode reference](bytecode/OPCODE-REFERENCE.md) · [Stack effects](bytecode/STACK-EFFECTS.md)
- The build CLI writes verified raw section files and disassembles them with symbolic operands and optional private source locations. SPB container assembly and VM execution remain future milestones. [Verifier and command usage](bytecode/VERIFIER.md)

## Pending decisions and known risks

| Review item | Remaining decision or risk |
| --- | --- |
| Container and signing | Review the exact SPB header, directory, authenticated bytes, and verification order for Phase 3. |
| Ed25519 verification | Select and approve a maintained PHP provider and isolated verification path. Verify compatibility and dependency isolation across PHP 8.0–8.5. [Signing ADR](architecture/ADR/ADR-002-signing-and-key-rotation.md) |
| Platform | The Phase 1 and bytecode profiles are approved for 64-bit PHP. Choose release patch floors and a pinned WordPress archive for hosted fixture runs. |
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
| Phase 2 generator and disassembler | `php tests/bytecode/compiler.php` passed on 64-bit PHP 8.2.36, 8.3.6, 8.4.28, and 8.5.13. Checks cover deterministic bytes, descriptors, label patching, binary strings, private source map round trip, and golden disassembly. |
| Phase 2 format and verifier | `php tests/bytecode/format.php <artifact-directories>` passed on the same six PHP builds as the native fixtures. PHP 8.5.13 built the three shared artifact directories once. Every PHP version verified those same bytes and ran the opcode, frame, instruction count, work budget, and malformed-section checks. |
| Phase 2 developer CLI | Built the WordPress reference and compared its CLI disassembly byte for byte with the checked golden listing. [Golden disassembly](../tests/bytecode/golden/wordpress.txt) |
| Hosted CI | GitHub returned 404 for workflow lookups on the Phase 1 and Phase 2 commits. Hosted results remain unverified. [Phase 1 workflow](../.github/workflows/compiler.yml) · [Phase 2 workflow](../.github/workflows/bytecode.yml) |
| Signed runtime, cryptography, performance | Bundled-provider, signed-format, VM, fuzz and benchmark evidence remain pending. |

## Next recommended action

Confirm the hosted compiler, native, and format jobs. Review and approve the SPB container and signing decisions before starting Phase 3. [SPB container](architecture/ADR/ADR-001-spb-container.md) · [Signing and key rotation](architecture/ADR/ADR-002-signing-and-key-rotation.md)
