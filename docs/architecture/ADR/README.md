# SPP architecture decision records

Each record states its approval status and scope. ADR 001 and ADR 002 govern SPB 1.0. ADR 004 and ADR 011 are approved for the compiler milestones. [Implementation status](../../IMPLEMENTATION-STATUS.md)

| ADR | Decision |
| --- | --- |
| [001 · SPB container and verification](ADR-001-spb-container.md) | Freeze a canonical binary layout and signing representation. |
| [002 · Signing, key distribution, and encryption](ADR-002-signing-and-key-rotation.md) | Verify with a bundled PHP provider, provision public keys through trusted product releases, and defer encryption. |
| [003 · Initial PHP subset](ADR-003-php-subset.md) | Compile and reject source according to an explicit semantic profile. |
| [004 · Bytecode, validation, and limits](ADR-004-bytecode-and-validation.md) | Define opcode encodings, descriptors, static checks, and runtime budgets. |
| [005 · Native imports and callback identity](ADR-005-native-bridge-and-wordpress.md) | Bind fixed capabilities and reuse WordPress wrappers for the request. |
| [006 · PHP compatibility and phase acceptance](ADR-006-compatibility-and-acceptance.md) | Test one artifact across PHP 8.0–8.5 and qualify installed products separately. |
| [007 · Component boundaries](ADR-007-component-boundaries.md) | Keep compiler and runtime independent through the shared format contract. |
| [008 · Compiler dependencies](ADR-008-compiler-dependencies.md) | Pin PHP-Parser and build tooling with Composer on the build side. |
| [009 · Runtime packaging and autoloading](ADR-009-runtime-packaging.md) | Ship a self-contained PHP bundle with deterministic local loading. |
| [010 · Diagnostics and source maps](ADR-010-diagnostics-and-source-maps.md) | Report stable runtime codes and resolve source mappings privately against the exact artifact. |
| [011 · Phase 1 compiler contract](ADR-011-phase-1-compiler-contract.md) | Approve the PoC source profile, exact parser release, IR milestone, and compatibility evidence. |
| [012 · HamArz native class compatibility](ADR-012-hamarz-native-abi.md) | Propose signed group loading and PHP-facing class adapters for HamArz. |

The [architecture audit](../ARCHITECTURE-AUDIT.md) explains the issues these records address. The [PHP subset](../PHP-SUBSET.md), [PoC design](../POC-DESIGN.md), and [test strategy](../TEST-STRATEGY.md) specify review and acceptance evidence.
