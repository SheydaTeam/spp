# ADR-006 · PHP compatibility and phase acceptance

**Status** · Proposed

## Context

The first signed fixture and runtime must agree across PHP 8.0 through 8.5. The build environment can differ from hosting.

## Problem

Tests on a single PHP release or separately rebuilt artifacts can hide runtime and wire compatibility differences.

## Available options

Test only the newest PHP, rebuild the artifact for each PHP minor, or build once and run the full runtime suite on identical bytes across all six.

## Recommended decision

Build and sign once. Use one locked artifact across the six required runtime jobs and test the assembled PHP-only archive.

## Advantages

A consistent artifact exposes runtime differences and catches use of unavailable PHP APIs.

## Disadvantages

The matrix and pinned dependency setup cost CI time. WordPress and optional product dependencies have separate version ranges.

## Security implications

Exercise absence of native crypto and compiler dependencies. Enforce authenticated loading and reject tampering in the shipped bundle.

## Performance implications

Measure cold and warm runtime costs in a controlled environment and keep timing benchmarks distinct from functional pass criteria.

## Compatibility implications

PHP 8.0 syntax and API compatibility applies to the shipped verifier too. Host integer width and minimum patch versions remain explicit decisions.

## Consequences

The signed PoC requires six passing jobs. Product qualification additionally needs installed plugin and theme workflows. [Test strategy](../TEST-STRATEGY.md)

## Runtime loading

The supported PHP range is 8.0–8.5. Runtime PHP, including bundled verification code, must parse on PHP 8.0. Use APIs available in PHP 8.0 or supply a tested fallback for the older versions. Build on PHP 8.2 or later with a Composer lockfile, keeping Composer and development dependencies on the build side. Ship a self-contained runtime with relative loading of bundled PHP files. The VM interprets SPB instructions directly in PHP without `eval()` or generated PHP. Customer deployment consists of the PHP runtime and protected package files, with no binary loader, native extension dependency, DLL, SO, or shell access. The PoC's proposed 64-bit integer model is a separate platform decision. [Signing and verification providers](ADR-002-signing-and-key-rotation.md)

SPP's trust configuration authenticates packages using public verification keys. Product licensing remains with the existing راست‌چین integration, outside the compiler, package format, VM, and runtime storage. Product-side licensing tests use the official integration contract when available.

A trusted product bootstrap passes the expected product, verification keyring, native policy, and configured package paths relative to its canonical release root. Validate paths before opening a stream. Reject absolute paths, wrappers, NUL bytes, dot/dot-dot components, non-regular files, and symlink descendants below the configured canonical root. Validate containment by comparing path components. Operate in a trusted deployment directory. Local writers with control over that directory or the PHP process are outside the integrity boundary. Open read-only, verify the opened file type, and read at most the package cap plus one byte from the same handle. Authenticate and decode the resulting snapshot. Store decoded data in bounded request-local state and discard the encoded buffer. Bound total retained state across modules as well as per package, with a default of 32,768 decoded instructions and 4 MiB of raw constant string bytes per request. Persist no runtime cache for the first profile.

Initialize the runtime and each configured module idempotently within a request. A repeated load with the same trusted entry returns the ready module. Failed loads publish no entry point. Trusted bootstrap can hold opaque handles and use only configured class/method entry points from the same module. Runtime errors carry stable codes such as `SPP_FORMAT`, `SPP_DIGEST`, `SPP_SIGNATURE`, `SPP_COMPATIBILITY`, `SPP_BYTECODE`, `SPP_NATIVE_UNAVAILABLE`, and `SPP_LIMIT`. Before package authentication, diagnostics use trusted product configuration and the executing PHP/runtime versions. After authentication, they may add package UUID, compiler version and build ID. The product failure handler logs and presents these structured diagnostics and explicitly approved public messages. PHP error display and stack traces are controlled by the host. Source locations stay in build diagnostics in the first profile.

## Verification

**First WordPress fixture.** An inventory plugin adds a configurable storefront prefix to its translated `Inventory` label. `Sheyda\Spp\Fixture\LabelFilter` takes the prefix as a constructor argument. It registers a two-argument callback on `gettext_spp-poc`, and WordPress supplies the translated and original labels through `translate()`. The callback uses the original label to decide when to decorate the translation. Other labels and text domains retain their normal translations. A zero-argument refresh action invokes a captured static closure, which emits the prefix through a native WordPress action. The harness exercises registration, refresh, and removal through WordPress. An empty prefix triggers the declared constructor exception before registration. [Reference class](../../../packages/test-fixtures/wordpress/LabelFilter.php)

Run the native oracle with a WordPress core directory and the desired PHP binary:

```sh
php tests/integration-wordpress/reference-poc.php /path/to/wordpress
```

The native reference tests domain isolation, translation preservation, filter order, registration identity across two instances, weak string binding, re-entry through a native observer, both removal APIs, and the empty-prefix exception. It invokes the core translation and hook APIs with an in-memory translation catalog. The signed version must pass the same scenarios with the VM-backed class and add package verification and failure cases. Phase 1 pins the upstream WordPress core fixture and its digest. Phase 5 pins the full-site WordPress/WooCommerce/Elementor combinations independently and records their own platform support.

### First end-to-end acceptance

| Stage | Required evidence |
| --- | --- |
| 1 · Parse PHP | The compiler parses the reference class using the real PHP parser and preserves source locations for diagnostics. |
| 2 · Validate supported PHP | The analyzer accepts each construct under the documented subset and rejects an unsupported change with a file, line, and reason. |
| 3 · Transform to SPP IR | The IR represents construction, property initialization, both callback forms, the selective label branch, the constructor exception, and the declared native calls. |
| 4 · Generate bytecode | The emitted code and descriptors pass the structural verifier. Repeated emission from the same input produces the same bytes. |
| 5 · Build SPB | The package builder emits one signed test `.spb` under the frozen format and records its SHA-256 digest. |
| 6 · Load the SPB | The distributed runtime loads that artifact using the trusted public keyring, validates the signed contents and binds the imports. Modified artifacts fail before any protected hook is registered. |
| 7 · Execute the VM | The VM constructs the class and executes its protected methods and callbacks with bounded frames and request-scoped state. |
| 8 · Exercise WordPress | Native WordPress calls traverse the Native Bridge and produce the same translated values, action observations, removal behavior, and expected exception as the reference. |

Build the signed PoC once and use those same bytes in the PHP 8.0, 8.1, 8.2, 8.3, 8.4, and 8.5 jobs. The milestone passes when all six jobs satisfy the end-to-end assertions. Expand the subset in later increments when each new feature has a defined PHP semantic contract, lowering and runtime behavior, rejection cases, and differential coverage.

**CI matrix.** Produce the test SPB artifacts once using the locked compiler, a public test signing key, and fixed UUID/build metadata. Publish their SHA-256 digests in the build job. Required PHP 8.0, 8.1, 8.2, 8.3, 8.4, and 8.5 jobs check the same artifact bytes, lint the actual shipped files, and run the complete runtime suite, including bridge and differential tests. Run the release archive in an isolated PHP configuration without customer-side Composer or native crypto providers. Assert that the Sodium and OpenSSL verification facilities are unavailable in the isolated test environment. `php -n` by itself can leave compiled-in extensions available. Valid packages must still verify and run, while corrupted packages must be rejected. Test failure separately with the bundled verifier unavailable. Include at least one web SAPI in release qualification in addition to CLI and run approved core hook fixtures on all six PHP jobs.

**Release evidence.** Gate the declared compatibility range on observed test results. Publish the verified subset, platform requirements, stable diagnostics, and threat model. Record median and 95th percentile cold load/verification and warm protected hook execution, native baseline timings, peak memory, and the fixture and machine configuration. Review resource defaults on an installed WordPress fixture before a production release. Full-site lifecycle and dependency tests, parser/verifier fuzzing, and signing-key rotation exercises are separate acceptance gates.

## Sheyda product acceptance

Select a versioned Sheyda plugin and theme for release qualification. Record the source revision, protected modules, exercised workflows, and supported WordPress and dependency versions for each. Use the original product as the behavior baseline and install the protected release archive on a comparable WordPress site. Exercise the same WordPress entry points with equivalent inputs and site state. Candidate workflows below should be matched to the selected products before making compatibility claims.

| Integration | Evidence from the installed release |
| --- | --- |
| Sheyda plugin | Exercise activation and deactivation where the plugin defines them and invoke a real admin or frontend workflow that passes through protected code. Compare returned values, hook effects and callbacks, and any user-visible state changes with the native release. |
| Sheyda theme | Switch to the packaged theme on a test site and exercise a real render path that uses a protected decision or transformation. Compare rendered output and relevant theme settings or hook effects. Keep theme bootstrap, templates required by WordPress, and public assets in the distribution. |
| WooCommerce and Elementor | Run representative workflows on the supported versions of each dependency. Preserve the native PHP types used by framework discovery and dispatch. Where a framework requires a native class or callback, keep that entry point in PHP and delegate eligible implementation logic through the protected boundary. |

For each protected release candidate, retain evidence for the complete path from selected PHP source to installed product.

- **Compilation and execution.** The build report accounts for every source file selected for protection and names its SPB output. Unsupported constructs stop the build with an actionable diagnostic. On the installed site, the native entry point invokes the verified package through the PHP VM and produces the expected result through the approved bridge. Exercise the shipped runtime without build dependencies, shell access, or an SPP-specific extension. [PHP subset](ADR-003-php-subset.md) · [Native bridge](ADR-005-native-bridge-and-wordpress.md)
- **Distribution contents.** Inspect the actual release archive against the selected-source inventory and the list of intended shippable files. Check for copies of selected source under other paths, source maps, compiler and build artifacts, and signing material. The archive ships the SPB, runtime, trusted public verification configuration, native integration PHP, and intended assets. Review the bytecode symbol and constant pools for exposed names and literals. This review records what remains visible to someone analyzing the distributed product. [Signing and key rotation](ADR-002-signing-and-key-rotation.md) · [Bytecode format](ADR-004-bytecode-and-validation.md)
- **Integrity and bridge rejections.** The installed workflow accepts the intended signed artifact. Tests using an altered copy and an artifact signed by an untrusted key verify that loading fails before protected instructions run or register hooks. Test that a valid signature cannot authorize an import disabled by the product policy. [SPB container](ADR-001-spb-container.md) · [Native bridge](ADR-005-native-bridge-and-wordpress.md)

The signed core-hook PoC supplies early evidence for compilation, verification, execution, and callback behavior. Product qualification supplies the deployment and behavior evidence for a plugin or theme release.

## Implementation and phase gates

Follow the phase order in the project plan. For each phase, record the following alongside its deliverables and acceptance results. [Implementation plan](../../IMPLEMENTATION-PLAN.md)

1. Inspect the existing source, tests, and documentation. Identify dependencies and prerequisites.
2. List the files and components to change, the implementation steps, and the acceptance tests. If a dependency requires work from a later phase, document the current consumer, the minimum work needed, and the reason before doing it.
3. Implement the current scope, write and run its automated tests, and record the environments and results.
4. Review security and compatibility, update the relevant documentation, and summarize completed work, unmet criteria, and remaining issues. Close the phase when its acceptance criteria are met.

| Phase | Main files and work | Tests and acceptance | Compatibility, security, and performance |
| --- | --- | --- | --- |
| 0 · Decisions | `docs/architecture/ADR/`, `packages/test-fixtures/wordpress/`, `tests/integration-wordpress/reference-poc.php` | Approve the format, crypto, subset, bridge, platform constraints and PoC. Confirm the native oracle on available runtimes. | Review the wire layout and authentication order before implementation. |
| 1 · Source analysis | `packages/compiler/`, build `composer.json` and lockfile, `tests/compiler/` | PHP-Parser front end and feature registry produce actionable errors. Positive and rejection fixtures cover every accepted syntax form. | Parse at the 8.0 feature baseline, validate namespace resolution and unsupported semantics, cap input size and AST work. |
| 2 · IR and bytecode | `packages/compiler/`, `packages/format/`, `tools/spp-inspect`, `tests/compiler/` and verifier tests | IR, emitter, verifier and disassembler agree on golden bytes and reject invalid references, calls, branches and stack states. | Shared format code parses on PHP 8.0. Test signed integer and binary-string boundaries, canonical output and verifier work limits. |
| 3 · Signed SPB | `packages/format/`, runtime package/crypto classes, package tools, `tests/fuzz/` | Golden fixture, RFC 8032 vector, mutation/truncation tests and malformed signed cases pass. | Test key separation and rotation, fail closed, bound byte reads and hash work across the matrix. |
| 4 · VM | `packages/runtime/`, `tests/runtime/`, `tests/compatibility/` and CI | Every opcode, expected throw, runtime failure, and hard limit is exercised. Differential tests for the VM core pass on all six PHP versions. Test bridge opcodes through controlled dispatch fixtures until Phase 5. | Validate frame isolation and opcode/allocator budgets. Measure package decode and dispatch overhead. |
| 5 · Native bridge | Runtime bridge, WordPress example, `tests/integration-wordpress/` | Native and signed PoCs agree. Full-site tests cover lifecycle, callback identity, and re-entry. Separate fixtures exercise supported WooCommerce and Elementor combinations. | Keep policy per product, exercise disabled capabilities and blocked re-entry after budget exhaustion, and measure callback overhead. |
| 6 · Packaging | `tools/spp-build`, example product bootstrap and staging workflow | Build and install the example from release artifacts. The loader verifies using only shipped PHP and the trusted public keyring. | Check package allowlists, path handling, private build data exclusions, and unchanged public asset handling. |
| 7 · Release | Release workflow, `tests/fuzz/`, performance and compatibility reports | Fuzz regression corpus, rotation, deployment, benchmarks, and all matrix jobs pass. | Tune bounded allocation defaults and record platform, dependencies, and measured overhead before publishing. |

### Current checkpoint

The [implementation status](../../IMPLEMENTATION-STATUS.md) records current evidence and the remaining Phase 0 review items.
