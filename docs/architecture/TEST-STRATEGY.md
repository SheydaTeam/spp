# SPP test and CI strategy

**Status** · Proposed. Phase 0 has one standalone native reference runner. The suites and jobs below are design deliverables for their assigned implementation phases.

## Suites and phase evidence

| Suite | Evidence required | Phase |
| --- | --- | --- |
| Compiler unit tests | Feature registry dispatch and stable diagnostics. Positive and negative fixtures for each accepted source form, including rejection of unsupported nodes in unused declarations and dead source. | 1 |
| AST compatibility | Pin the PHP-Parser release and target PHP 8.0 syntax. Exercise namespace aliases, fallback rejection, declaration collisions and newer AST forms. Compare checked constructs with the documented language contracts. | 1 |
| IR tests | Verify typed locals, basic blocks, control flow, captures and source locations. Compare golden IR for the reference class and assert parser object types never cross the boundary. | 2 |
| Bytecode generation | Verify every opcode encoding and operand width, deterministic pool ordering, branch offsets, stack effects, and preservation of signed integer and binary string values. Check golden disassembly and negative verifier tests. | 2 |
| Package format | Golden SPB with exact signed bytes and SHA-256. Test length boundaries, truncation, canonical ordering, directory shape, duplicate sections, metadata mismatches and unsupported flags. Check rejection before module publication. | 3 |
| Signature verification | Run RFC 8032 known-answer vectors and the SPB golden fixture through the exact bundled provider. Include malformed signature and key encodings, changed messages, wrong key, unknown key ID, lost provider, rotation and altered sections. Cover valid signatures over structurally invalid payloads using public test keys. | 3 |
| VM instruction tests | Exercise success and failure per implemented opcode. Include stack and frame boundaries, initialization, arithmetic/concat bounds, object lifetime, invalid entry handles, resource limits, and exception behavior. | 4 |
| PHP semantic differential tests | Identity, control flow, declaration and name resolution, strict values, host guards and safe exception behavior. Compare values, type, declared exception class/message, and observable side effects with native PHP. Record intentionally excluded inputs as compiler rejection cases. | 1 defines native baselines, 4 exercises VM core, 5 exercises bridge |
| Native bridge | Validate exact import binding, arity, argument types and order, disabled/unavailable capability behavior, return mapping, and sanitized native errors. Verify the active budget across re-entry and failure handling for effects that have already occurred. | 5 |
| WordPress integration | Run the agreed reference scenarios against the signed fixture with genuine core APIs. Verify accepted args 0 and 2, weak binding, distinct callback identity, duplicate registration, wrong priority, removal, re-entry, failed construction, and request cleanup. Separately exercise installed products and pinned framework workflows. | 5–6 |
| Fuzz testing | Run bounded mutation and structure-aware generation over the reader, decoder and verifier. Test the authenticated inner validation path with generated test artifacts signed with fixture keys. Save and minimize failures for deterministic regression tests. | 3 starts the corpus, 7 qualifies it |
| Performance benchmarks | Record cold load, verification, decode, warm VM and bridge calls, instruction throughput, and peak memory. Compare against equivalent native execution for the same fixture and installed product workflows. | 4 baseline measurements, 7 release evidence |

Group tests by contract and keep malformed-byte fixtures separate from real product workflow fixtures. A source construct earns a release support claim after its syntax, lowering, validation, runtime behavior, and exclusions have tests. Use dedicated public test keys, never release keys, in golden and generated artifacts. [PHP subset](PHP-SUBSET.md) · [First PoC](POC-DESIGN.md)

## CI matrix and shipped artifact

| Job | Input and required result |
| --- | --- |
| Build and fixture generation | Use the pinned build PHP and Composer lockfile. Run compiler/IR/emitter checks, produce the signed PoC and the agreed positive and negative artifacts once, and publish their SHA-256 digests with runtime and fixture versions. |
| Runtime · PHP 8.0, 8.1, 8.2, 8.3, 8.4, 8.5 | Six required jobs run the same runtime test command and test inventory with the same artifact bytes, WordPress core hook fixture, and runtime files. Verify digests before tests. Lint all shipped PHP, including the provider, on each version. Exercise the reader, crypto, verifier, VM, bridge, resource limits, and differential tests. All six jobs must pass to support the range. |
| Self-contained runtime | In each PHP minor job launch the shipped artifact in isolation with compiler/vendor tooling absent and no customer Composer. Assert host Sodium and OpenSSL verification facilities are absent and verify valid and invalid packages with the bundled PHP path. PHP's `-n` alone does not establish this property. Simulate a missing bundled provider in a separate negative test. |
| Installed product | Test through a web SAPI on an actual site with pinned WordPress and applicable WooCommerce/Elementor versions. Verify archive contents, bootstrap/lifecycle, protected workflow, product-specific bindings, and independent coexistence of two bundles. Record dependency support ranges separately from the base runtime. |
| Fuzz and benchmark | Use a versioned corpus with per-input caps, timeouts, reproducible seeds, retained failures and word-size/engine labels. Run longer fuzz jobs and use dedicated benchmark runners with recorded configuration. |

Record exact PHP patch, platform width, extension availability, WordPress artifact digest, and test counts in CI results. Agree and test any patch floors before broad compatibility claims. Stage-specific jobs can exercise compiler or package contracts before the VM exists. The complete matrix becomes release evidence when it includes the full runtime suite. [Compatibility ADR](ADR/ADR-006-compatibility-and-acceptance.md)

Provide a standalone PHP 8.0-compatible runtime test entry point, proposed as `php tests/run-runtime.php <artifact-directory> <wordpress-core-directory>`. Each matrix job unpacks the same build artifacts, checks their digests, and invokes that entry point with its own PHP binary. The runner loads the shipped bootstrap and executes a fixed suite inventory. Missing fixtures, skipped required suites, or mismatched digests fail the job. The native and signed variants exercise the same WordPress assertions with their own entry adapters.

## Fuzz and performance review

The reader and verifier should reject malformed input with a stable failure under their configured limits. Fuzz monitors process exit, time, and memory. Publish concise counts and inputs for reproducible failures without private package contents.

Measure cold load in separate processes and warm dispatch after an explicit warm-up using the same package, host configuration, and WordPress scenario. Record PHP/SAPI, CPU, memory limit, OPcache, dependency versions, sample counts, median and p95 latency, and peak PHP heap. Report incremental cost for structure parsing, hashing, Ed25519, verification, and bridge dispatch where measurable. Compare outputs first. Define the acceptable cold, warm, and memory budgets for the chosen release products before using measurements as a release gate. [Architecture audit](ARCHITECTURE-AUDIT.md)

## Phase 0 evidence

The native runner exercises actual WordPress translation and hook APIs with PHP 8.3.6 and 8.5.13 on WordPress 7.1.4. It is the behavior baseline for the signed test. The [implementation status](../IMPLEMENTATION-STATUS.md) records observed checks and matrix work still pending.
