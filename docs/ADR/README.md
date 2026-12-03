# SPP Phase 0 architecture decisions

These proposals apply to the first signed WordPress proof of concept. The larger PHP language baseline remains the scope for subsequent milestones. Phase 1 begins after approval of these decisions. [Implementation plan](../IMPLEMENTATION-PLAN.md)

| ADR | Decision for review |
| --- | --- |
| [001 · SPB container and verification](0001-spb-container.md) | Freeze the binary header, manifest, directory, signature input, and reader order. |
| [002 · Release signing and encryption](0002-signing-and-key-rotation.md) | Bundle PHP-only verification, distribute product-specific public keyrings, and ship signed plaintext bytecode. |
| [003 · First PHP subset](0003-php-subset.md) | Define exactly which PHP semantics the initial compiler may accept and the limits of native class compatibility. |
| [004 · Bytecode and static validation](0004-bytecode-and-validation.md) | Define the first instruction encoding, sections, verifier, and execution limits. |
| [005 · Native imports and WordPress](0005-native-bridge-and-wordpress.md) | Bind signed imports to product policy and preserve WordPress callback identity, arguments, and results. |
| [006 · Compatibility and acceptance](0006-compatibility-and-acceptance.md) | Run the complete runtime suite on PHP 8.0–8.5 with identical signed artifact bytes and verify self-contained deployment. |
| [007 · Component boundaries and dependency direction](0007-component-boundaries.md) | Assign the compiler, format, runtime, bridge, tooling, and test responsibilities and define the handoffs between them. |

## Specification gaps and proposed resolutions

The unified review records source requirements, proposed resolutions, and the decisions still needed at each milestone. [Specification review](SPECIFICATION-REVIEW.md)

| Baseline | Decision needed |
| --- | --- |
| The bytecode draft lists a header signature field and a `SIGN` section. The section mnemonics have no defined wire encoding. | Store the signature once in `SIGN`. Use numeric section identifiers and fix the one exception to the digest rule for `SIGN`. |
| Both header and `META` describe the product, package, compatibility, and format. | Define header fields as the binary authority, specify the required `META` mirror, and reject disagreement before loading code. |
| The runtime draft places compatibility checks before signature verification. The trust model bars acting on unverified metadata. | Perform structural checks on the bounded header up front. Report compatibility and include package-supplied identifiers in diagnostics after authentication. |
| The build plan calls for both random package UUIDs and reproducibility. | Generate a UUID by default. Allow release builds to supply a fixed UUID and build identifier for byte-for-byte reproduction. |
| The runtime must be self-contained and the PHP baseline leaves CPU width open. | Validate a bundled PHP verifier without native crypto dependencies. Confirm the proposed 64-bit PoC scope separately. |
| The PHP baseline includes inheritance, traits, and other features beyond the PoC. The bridge needs to represent VM classes and callables in native WordPress. | Start with final internal classes behind an explicit trusted application boundary and two WordPress callback signatures. Validate real WordPress behavior before extending class or callable coverage. |
| Runtime guidelines require allocations and reentrant calls to be bounded. The native host controls work done by imported functions. | Bound VM-owned work and values and share the budget across synchronous native re-entry. Document the cost and trust assumptions of the native functions permitted by product policy. |

The [native WordPress fixture](../../packages/test-fixtures/wordpress/LabelFilter.php) and [reference runner](../../tests/integration-wordpress/reference-poc.php) provide the first acceptance oracle. [Run instructions and expected results](0006-compatibility-and-acceptance.md#verification).
