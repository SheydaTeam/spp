# Phase 7 security review

Reviewed the compiler, IR and bytecode validators, shared format and cryptography adapters, runtime and native bridge, and build and release paths. The approved SPB 1.0 encoding, opcode contract, signing provider and trust boundaries govern these checks.

## Findings and disposition

| Finding | Severity | Disposition |
| --- | --- | --- |
| The WordPress product example let exceptions escape startup and shutdown, leaving diagnostic display to the site's PHP settings. | Medium | The reference bootstrap reports a stable error code, cleans up tracked hooks, and leaves native WordPress behavior available on load failure. A provider-unavailable test asserts the log record and absence of protected hooks. |
| Snapshot checks did not verify that the file selected by path matched the opened regular file or that the observed length stayed consistent during the read. | Low | The package loader checks the opened identity and the read against descriptor metadata. Signature verification still authenticates the bytes. The stable and symlink-path tests continue to apply. |
| A public key supplied by reference could remain linked to the caller's configuration after validation. | Low | Keyring construction copies validated key values. Tests cover retained configuration and the rotation overlap, cutover and retirement paths. |

The reviewed paths yielded no outstanding critical or high finding. The residual risks in the threat model and release blockers below remain open. No security finding received formal risk acceptance. [Threat model](THREAT-MODEL.md)

## Review coverage

| Area | Checks and evidence |
| --- | --- |
| Input discovery and publication | Source selections and assets use bounded reads. Product assembly checks relative paths, symlink aliases and casing. Publishing stages and reopens SPB, then uses a same-filesystem rename under the release-parent lock. Legacy compiler inputs use a trusted stable checkout. |
| Parser, AST and IR | PHP-Parser targets the declared source profile. Independent syntax and semantic checks resolve selected declarations and reject unsupported constructs. IR validation checks bounded graph and value facts before emission. Generated and incomplete source cases exercise the front end. |
| Bytecode and reader | The decoder bounds record counts and operand widths. The verifier checks instruction boundaries, targets, references, joins, call graphs, frames, import policy and work. SPB checks contiguity, bounds and canonical directory fields before reading sections. |
| Cryptographic boundary | SHA-256 and Ed25519 use standard PHP facilities and the pinned Sodium Compat provider. The published adapter contains a scoped upstream subset. No primitive changed in Phase 7. RFC 8032 vectors, canonical package bytes, signature and digest failures, key mismatch and missing provider passed locally. |
| Runtime and bridge | Module registration follows verification and policy checks. VM limits and callback identity have regression coverage, including WordPress removal and request shutdown. Native dispatch uses the explicit capability registry. |
| Diagnostics | Build reports contain safe relative paths and codes. Runtime exposes bounded diagnostic data. The reference bootstrap logs a stable code. Source maps stay build-side. |
| Release content | The audited fixture contains the 36 allowlisted runtime files and the three selected reference product files. Native PHP and CSS match build inputs byte-for-byte. The protected source, build files, maps, and signing material are excluded from the fixture deployment. The bundled upstream license is a file notice. No SPP licensing subsystem was found in the reviewed build or runtime paths. |

The compiler's Composer advisory check returned no advisories. The separately vendored verifier is Sodium Compat v1.25.1, pinned to commit `9f6b94ba8c26e0a76ca25068437377058ca6c6d0`. The three Packagist advisories returned on December 4, 2026 exclude the pinned version from their affected ranges. Its provenance, scoped imports and license are recorded in the repository. Exercise the exact bundled adapter on the full release matrix and refresh the advisory checks at release approval. Release-key custody and production artifact inspection remain operator gates. [Provider provenance](../../packages/runtime/vendor/sodium-compat-1.25.1/UPSTREAM.md) · [Advisory feed](https://packagist.org/api/security-advisories/?packages%5B%5D=paragonie%2Fsodium_compat) · [Key management](../package/KEY-MANAGEMENT.md)
