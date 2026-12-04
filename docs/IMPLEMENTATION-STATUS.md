# SPP implementation status

## Current phase and acceptance

**Phase 0 · Architecture decisions for later milestones remain in review.** ADR 001 and ADR 002 govern SPB 1.0. ADR 011 and the Phase 2 scope of ADR 004 govern the compiler. [ADR index](architecture/ADR/README.md)

**Phase 1 · Source-to-IR implementation and local matrix pass.** ADR 011 records approval of the compiler contract. Hosted CI remains unverified. [Compiler architecture](compiler/COMPILER-ARCHITECTURE.md) · [Phase 1 compiler contract](architecture/ADR/ADR-011-phase-1-compiler-contract.md)

**Scalar typing policy · IMPLEMENTED.** The compiler records each source unit's `weak`/`strict` mode in IR and in bit 2 of the `FUNC` descriptor flags. Protected calls, returns, and typed-property stores use the applicable mode. The untyped WordPress import parameters receive the original values under the approved capability contract. The local test runs cover PHP 8.3.6 and 8.5.13. PHP 8.0, 8.1, 8.2, and 8.4 remain unverified for this revision. [Policy](STRICT-TYPING-POLICY.md) · [Bytecode spec](BYTECODE-SPEC.md#php-scalar-typing-mode)

**Phase 2 · Complete against the local acceptance criteria.** The version 1.0 generator, verifier, and disassembler passed the applicable PHP 8.0–8.5 checks. Hosted CI remains unverified. [Bytecode ADR](architecture/ADR/ADR-004-bytecode-and-validation.md) · [Verifier and command usage](bytecode/VERIFIER.md)

**Phase 3 · SPB package implementation and local matrix pass.** The signed package builder, bounded reader, structural validator, and inspection CLI are implemented. The runtime verifier pins Sodium Compat v1.25.1. SPB 1.0 stores signed plaintext bytecode. Hosted CI remains unverified. [SPB format](package/SPB-FORMAT.md) · [Signing workflow](package/SIGNING-WORKFLOW.md)

**Phase 4 · VM implementation and local matrix pass.** The pure-PHP runtime executes verified packages, including the signed reference with a controlled native dispatcher. All 24 approved opcodes are covered. Hosted CI remains unverified. [VM architecture](runtime/VM-ARCHITECTURE.md) · [Execution semantics](runtime/EXECUTION-SEMANTICS.md)

**Phase 5 · Native bridge implemented for the approved SPB 1.0 profile.** Genuine WordPress hooks and the disposable installed-site fixture pass locally on PHP 8.0–8.5. General-purpose native PHP object operations require an approved capability contract. [Native imports](bridge/NATIVE-IMPORTS.md) · [WordPress hooks](bridge/WORDPRESS-HOOKS.md) · [Compatibility limitations](bridge/COMPATIBILITY-LIMITATIONS.md)

**Phase 6 · READY.** The maintainer confirmed the hosted PHP matrix passed for the Phase 6 push. The installed WordPress reference plugin passed locally on PHP 8.3.6 and 8.5.13. [Build API](build/BUILD-API.md) · [Product integration](build/PRODUCT-INTEGRATION.md) · [CLI and CI](build/CLI-AND-CI.md)

**Phase 7 · Production release BLOCKED.** Hardening, bounded robustness checks, release artifact inspection, and reference performance measurements are implemented. The Phase 7 standalone and installed suites passed locally on PHP 8.3.6 and 8.5.13, including a web-SAPI check via PHP 8.3 CGI. The remaining matrix, production product qualification, and agreed performance thresholds are open. [Security review](security/SECURITY-REVIEW.md) · [Release checklist](release/RELEASE-CHECKLIST.md)

**Phase 6 protected artifact revision · READY.** The complete local compiler, Build API and runtime matrix passed on the exact versions recorded below. All four build versions produced byte-identical protected deployment fixtures. Hosted Actions results remain unavailable. [PHP compatibility evidence](build/PHP-COMPATIBILITY.md) · [Artifact contract](build/PROTECTED-PHP-ARTIFACT.md) · [Runtime loader](runtime/PROTECTED-ARTIFACT-LOADER.md)

**Pre-Phase 8 real WordPress PoC · BLOCKED.** Persian Calendar 1.5.2 passed native WordPress lifecycle, admin, frontend and asset checks on PHP 8.0–8.5. The unchanged plugin could not be built under the approved independent compilation profile. All 13 source units were rejected and no protected deployment was produced. [PoC report](poc/WORDPRESS-E2E-POC.md) · [Readiness decision](poc/PHASE-8-READINESS.md)

**HamArz four-file build · BLOCKED.** The full input set still fails before linking. The signed static callback and two-package preload fixtures passed on PHP 8.3.6 and 8.5.13. The full build requires cross-file linking and PHP class publication as well as expanded language support. [Build evidence and blockers](poc/HAMARZ-ENCODING-STATUS.md) · [Proposed ADR](architecture/ADR/ADR-012-hamarz-native-abi.md)

**Phase 8 · Pending.** The real-plugin PoC gate remains blocked. Upload, ZIP assembly, web UI and download presentation belong to Phase 8.

## Completed Phase 0 tasks

- Inspected the working tree, source, dependencies, test infrastructure, conventions, CI configuration, and documentation. Audited all four baseline specifications together. [Architecture audit](architecture/ARCHITECTURE-AUDIT.md)
- Consolidated seven existing ADR drafts and added decisions covering compiler dependencies, runtime packaging, and diagnostics/source maps. Each record includes alternatives, trade-offs, and security, performance and compatibility implications. [ADR index](architecture/ADR/README.md)
- Specified the initial PHP feature classifications, constraints and tests, and pinned the exact native source and behavior for the PoC design. [PHP subset](architecture/PHP-SUBSET.md) · [PoC design](architecture/POC-DESIGN.md)
- Designed the test suites, fixture signing, matrix, artifact checks, fuzzing, and performance measurement. Reran the existing native reference case. [Test strategy](architecture/TEST-STRATEGY.md)

## Approved architecture decisions

The project specifications and explicit user requirements set the baseline. They require a PHP-only interpreter targeting PHP 8.0–8.5, a self-contained customer runtime, the versioned SPB contract, signed-package verification, and a controlled Native Bridge. Licensing remains the responsibility of the external product integration. ADR 011 approves the source subset and IR milestone. ADR 004 approves the numeric opcode table, operand widths, descriptors, import contract references, and verifier rules for Phase 2.

## Implemented Phase 1 components

- Compiler-only Composer manifest and lockfile in `Libs` pin PHP-Parser 5.10.0. The parser targets PHP 8.0, retains source ranges and lexical names, and reads selected PHP as data.
- Source inputs may omit the strict-types directive or specify `0` or `1`; the compiler accepts all three forms and does not emit `SPP_C_DECLARATION` for an omitted declaration. Each unit's mode is classified and carried through IR, the `FUNC` descriptor, VM calls, and the Native Bridge. Weak sources apply PHP scalar coercion; strict sources keep exact-type proofs. Build and standalone Runtime regression suites pass on PHP 8.3.6 and 8.5.13, and the existing deployment inventory matched byte for byte. [Source contract](architecture/ADR/ADR-011-phase-1-compiler-contract.md#consequences)
- The feature registry and recursive analyzer reject unmapped or disallowed AST forms, check declarations and cross-file names, and verify initialization, type and value facts, call targets, and the WordPress policy.
- The transformer returns deterministic typed IR with explicit forward blocks and terminators. The independent validator checks scope, flow, references, types, and policy from IR alone. [Feature registry](compiler/FEATURE-REGISTRY.md) · [IR contract](compiler/IR-SPEC.md) · [AST transformation](compiler/AST-TRANSFORMATION.md) · [Diagnostics](compiler/DIAGNOSTICS.md)

## Implemented Phase 2 components

- The compiler independently validates the IR, assigns deterministic pool and descriptor indexes, emits instruction streams, resolves forward labels, and attaches private source ranges. [Operand encoding](bytecode/OPERAND-ENCODING.md)
- The PHP 8.0-compatible format package decodes all 24 approved opcodes and verifies the raw sections, references, calls, instruction boundaries, stack joins, initialization, callback proofs, constructor throws, and work limits. [Opcode reference](bytecode/OPCODE-REFERENCE.md) · [Stack effects](bytecode/STACK-EFFECTS.md)
- The build CLI writes verified raw section files and disassembles them with symbolic operands and optional private source locations. [Verifier and command usage](bytecode/VERIFIER.md)

## Implemented Phase 3 components

- The shared format encoder and reader implement the signed header, bounded directory, manifest mirrors, SHA-256 digests, and mandatory Ed25519 verification. Compatibility and bytecode checks use authenticated data. [Validation errors](package/VALIDATION-ERRORS.md)
- The runtime reads configured regular files as bounded snapshots and uses product-scoped keyrings with the independently loaded pure-PHP verifier. The release signer takes a private key stream. Publication reopens and verifies the staged bytes before making a new file visible. [Key management](package/KEY-MANAGEMENT.md) · [Signing workflow](package/SIGNING-WORKFLOW.md)

## Implemented Phase 4 components

- The request runtime verifies and binds configured SPB exports before creating execution state. The VM uses the verified instruction streams, bounded call frames, and exact scalar and closed-list semantics. [VM architecture](runtime/VM-ARCHITECTURE.md)
- The request owns instance and callback identities. Constructor failures deliver their approved exception without publishing an instance. Native re-entry shares the root execution budget. Checked errors expose stable codes and optional authenticated instruction coordinates. [Runtime limits](runtime/RESOURCE-LIMITS.md) · [Error model](runtime/ERROR-MODEL.md)
- The signed reference passes with a controlled host dispatcher. Phase 5 adds the dispatcher for real WordPress hooks. [Phase plan](IMPLEMENTATION-PLAN.md)

## Implemented Phase 5 components

- The request-scoped dispatcher binds the approved capability IDs to fixed WordPress calls, checks trusted hook and callable policy, and retains stable wrapper identities for tracked registrations. Request close removes remaining registrations, including partial registrations. [Callable model](bridge/CALLABLE-MODEL.md)
- The signed fixture exercises the protected method and closure through real WordPress dispatch. The installed native fixture calls exported protected logic from WordPress Options API, WooCommerce product, and Elementor widget workflows. [Test setup](bridge/WORDPRESS-HOOKS.md#run-the-integration-suites)

## Implemented Phase 6 components

- Build Application API v1 compiles selected sources as one module and uses the existing bytecode generator, SPB builder and independent verifier. The thin CLI and CI build job call the same service. [Architecture](build/BUILD-ARCHITECTURE.md) · [API](build/BUILD-API.md)
- The product build stages a signed package and explicit native and asset selections before an atomic local publish. Build diagnostics and the manifest stay in the build environment. [Configuration](build/BUILD-CONFIGURATION.md) · [Manifest](build/BUILD-MANIFEST.md)
- The reference WordPress release uses the approved runtime and product-scoped public keys. The build selects an approved signing capability and verifies before returning or publishing bytes. [Product integration](build/PRODUCT-INTEGRATION.md) · [Signing](build/SIGNING-INTEGRATION.md)

## Pending decisions and known risks

| Review item | Remaining decision or risk |
| --- | --- |
| Platform | The Phase 1 and bytecode profiles are approved for 64-bit PHP. Choose release patch floors and a pinned WordPress archive for hosted fixture runs. |
| Runtime and product boundaries | Freeze bundle namespace isolation, artifact binding, hook failure cleanup, diagnostic exposure, and the representative Sheyda plugin, theme, WooCommerce and Elementor workflows during the responsible phases. |
| Security limits | The unmodified runtime can detect unauthorized package modification. Host administrators control runtime code, trust anchors, and observation. Native calls can change WordPress state before failure, and PHP cannot guarantee a diagnostic after host termination or memory exhaustion. |
| Performance | Phase 7 measured compiler, package verification and actual WordPress core hook dispatch. Release thresholds and measurements with representative installed applications remain open. |
| Scalar typing matrix | The PHP 8.0, 8.1, 8.2, and 8.4 differential runs for the current typing implementation remain open. [Policy](STRICT-TYPING-POLICY.md) · [Bytecode spec](BYTECODE-SPEC.md#php-scalar-typing-mode) |

## Test status

| Verification | Observed result |
| --- | --- |
| Dependency installation | Clean Composer install resolved PHP-Parser 5.10.0. `composer audit --locked` reported no advisories. |
| Compiler and IR | `php tests/compiler/run.php` passed 160 checks on 64-bit PHP 8.3.6 and 8.5.13. The tests cover source-mode validation, coercion across protected calls and returns, strict type rejection, and rejected conversions for untyped WordPress arguments. |
| Scalar typing mode | The runtime suite on PHP 8.3.6 and 8.5.13 compares protected scalar calls, return values and numeric-string boundaries with PHP. Signed WordPress 7.1.5 tests confirm that an approved string action argument reaches native hooks unchanged. The other four PHP minor versions were unavailable locally. |
| Native semantic fixtures | `php tests/compatibility/native.php` passed on 64-bit PHP 8.0.30, 8.1.34, 8.2.36, 8.3.6, 8.4.28, and 8.5.13. |
| WordPress native reference | `php tests/integration-wordpress/reference-poc.php /var/www/html/wordpress` passed on the same six PHP builds against the local WordPress 7.1.4 tree. An approved upstream archive and digest are still needed for reproducible WordPress CI evidence. |
| Phase 2 generator and disassembler | `php tests/bytecode/compiler.php` passed on 64-bit PHP 8.2.36, 8.3.6, 8.4.28, and 8.5.13. Checks cover deterministic bytes, descriptors, label patching, binary strings, private source map round trip, and golden disassembly. |
| Phase 2 format and verifier | `php tests/bytecode/format.php <artifact-directories>` passed on the same six PHP builds as the native fixtures. PHP 8.5.13 built the three shared artifact directories once. Every PHP version verified those same bytes and ran the opcode, frame, instruction count, work budget, and malformed-section checks. |
| Phase 2 developer CLI | Built the WordPress reference and compared its CLI disassembly byte for byte with the checked golden listing. [Golden disassembly](../tests/bytecode/golden/wordpress.txt) |
| Phase 3 package reader | `php tests/package/reader.php --no-native` with native crypto functions disabled passed on 64-bit PHP 8.0.30, 8.1.34, 8.2.36, 8.3.6, 8.4.28, and 8.5.13. Each run checked RFC 8032 vectors, the same golden SPB, and 1,424 truncation and mutation cases, plus targeted failures. |
| Phase 3 signing and publication | `php tests/package/builder.php` passed on PHP 8.2.36, 8.3.6, 8.4.28, and 8.5.13. It checked deterministic builds, overlap and retirement of keys, signed malformed metadata and bytecode, the WordPress reference, and publication guards. The release CLI built and re-inspected a signed reference package. An independent wire serializer matched the binary golden, and OpenSSL verified its signature. |
| Phase 4 execution | One signed fixture set built on PHP 8.5.13 passed all 24 opcode, native differential, signed controlled PoC, malformed package, and resource-limit checks on 64-bit PHP 8.0.30, 8.1.34, 8.2.36, 8.3.6, 8.4.28, and 8.5.13. The runner loaded without Composer and with native verification functions disabled. [Commands](runtime/VM-ARCHITECTURE.md) |
| Phase 4 performance | The PHP 8.5.13 CLI fixture measured 18.13 ms median verification and load, 17.10 ms median cold call including load, and 2.99 µs mean warm call. Native PHP took 0.043 µs per call. [Method and results](runtime/RESOURCE-LIMITS.md#local-performance-baseline) |
| Phase 5 signed and native WordPress hooks | Both PoC runners passed against WordPress 7.1.4 on 64-bit PHP 8.0.30, 8.1.34, 8.2.36, 8.3.6, 8.4.28, and 8.5.13. The signed runner reused one signed fixture set with native verification functions disabled. It checked disabled, missing, and unknown imports, signature rejection, callback identity, removal followed by dispatch, and request cleanup. [Commands](bridge/WORDPRESS-HOOKS.md#run-the-integration-suites) |
| Phase 5 installed integration | The disposable MariaDB-backed site passed on the same six PHP builds with WordPress 7.1.4, WooCommerce 11.2.1, and Elementor 4.3.5. It covered real activation, the persisted Options API value, protected hooks, a WooCommerce product getter, Elementor widget registration and escaped rendering, shutdown cleanup, and deactivation across requests. The run used local dependency trees and the CLI SAPI. [Harness](../tests/integration-wordpress/run-site.sh) |
| Phase 6 build and runtime | The API and CLI build tests, runtime release execution, and real WordPress 7.1.4 hook tests passed on PHP 8.3.6 and 8.5.13. Runtime verification ran without Composer or native crypto verification. The API tests covered cross-file linkage, deterministic bytes and reports, signer and verifier failures, key rotation, publication failure and unchanged assets. [Commands](build/CLI-AND-CI.md) |
| Phase 6 installed integration | The built reference plugin activated, ran its signed filter and closure, cleaned up at shutdown, and deactivated on both PHP 8.3.6 and 8.5.13 in disposable WordPress 7.1.4 sites. The separate Sheyda Wallet selection test rejected a production PHP class outside the supported subset and verified its selected CSS digest. [Product integration](build/PRODUCT-INTEGRATION.md) |
| Phase 6 hosted CI | The maintainer confirmed that the workflow passed for the Phase 6 push on `main` (`a596de7`). The workflow builds on PHP 8.2–8.5 and verifies and runs the signed fixtures on PHP 8.0–8.5. [Phase 6 workflow](../.github/workflows/build.yml) |
| Phase 7 robustness and runtime | PHP 8.3.6 and 8.5.13 passed the compiler, binary robustness, verified package, full VM and isolated release checks. Each runtime passed 1,424 malformed package cases with native verification functions disabled. The deployed runtime failed closed without the bundled provider. [Robustness results](security/FUZZING-RESULTS.md) |
| Phase 7 installed reference | WordPress 7.1.4 with WooCommerce 11.2.1 and Elementor 4.3.5 passed the disposable-site suites on PHP 8.3.6 and 8.5.13 using the audited reference deployment. PHP 8.3 CGI also passed the protected filter and closure request. [Release checklist](release/RELEASE-CHECKLIST.md) |
| Phase 7 performance | Median cold protected hook request took 18.10 ms on PHP 8.3.6 and 19.00 ms on PHP 8.5.13. Median warm hook request took 41.06 and 39.29 µs. Ed25519 verification dominated the cold path. [Measurements and raw data](performance/BENCHMARKS.md) |
| Phase 6 protected artifact revision | Build API and determinism passed on PHP 8.2.36, 8.3.6, 8.4.28 and 8.5.13. Generated PHP lint, SPB validation and execution, controlled native bridge and the full runtime regression suite passed on those same versions plus PHP 8.0.30 and 8.1.34. Native verification functions and Composer were unavailable in the isolated consumer. Earlier WordPress 7.1.4 core tests on PHP 8.3.6 and 8.5.13 recognized generated headers and exercised the generated artifact’s bridge. This compatibility run left the installed WordPress PoC pending. The workflow gaps were fixed and no runtime compatibility defect was found. [Workflow](../.github/workflows/protected-artifacts.yml) · [Logs](build/PHP-COMPATIBILITY-RESULTS.txt) |
| Phase 8 preflight | The existing Phase 6 build and runtime release tests passed on PHP 8.3.6 and 8.5.13. The single-unit and linked multi-unit builds each emitted one SPB. The reference emitted a signed SPB alongside its selected native bootstrap and stylesheet. Compiler, bytecode, and package builder tests also passed on PHP 8.5.13. [Build and runtime tests](build/CLI-AND-CI.md) |
| Pre-Phase 8 real WordPress PoC | Persian Calendar 1.5.2 passed 72 observed native CGI requests across six PHP versions. The official Build API rejected the unchanged entry with `SPP_C_DECLARATION` at `persian-calendar.php:13:1` (recorded before the 2026-12-04 source-contract amendment). No protected installation, integrity test or performance comparison was possible for the selected plugin. Phase 6 signed control artifacts passed separately on all six versions. [Test results](poc/TEST-RESULTS.md) · [Build attempt](poc/PERSIAN-CALENDAR-BUILD-ATTEMPT.json) |
| Hosted CI for Phases 1–4 | GitHub returned 404 for workflow lookups on the Phase 1 and Phase 2 commits. The Phase 3 and Phase 4 workflows are configured. Their hosted results remain unverified. [Phase 3 workflow](../.github/workflows/package.yml) · [Phase 4 workflow](../.github/workflows/runtime.yml) |

## Next recommended action

Run the Phase 7 hosted matrix and complete the installed checks using pinned dependency trees. Select versioned production products for qualification, agree workload thresholds, and approve the final deployment and key-management evidence before release. [Qualification workflow](../.github/workflows/release.yml) · [Release checklist](release/RELEASE-CHECKLIST.md)

For real-product qualification, approve a compatible native integration boundary with an explicitly exported independent module, or approve a separate architecture decision for unchanged cross-file plugin behavior. Phase 8 remains pending. [Pre-Phase 8 decision](poc/PHASE-8-READINESS.md)
