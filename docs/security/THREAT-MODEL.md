# SPP threat model

SPP protects selected PHP source by distributing signed bytecode and executing it through the approved VM and native import profile. Protected assets include original source, private build diagnostics and maps, release signing keys, and the publisher's package identity.

## Trust boundaries

| Boundary | Assumption and enforcement |
| --- | --- |
| Build checkout and release infrastructure | An authorized operator selects source and native files. The compiler reads source as data and checks the supported PHP subset. The release job uses a stable checkout, a trusted staging parent, and a release-only signer. |
| Package bytes | Treat files as untrusted. Bound snapshots, validate the canonical SPB 1.0 layout, check section digests and the Ed25519 signature, then validate authenticated metadata and bytecode. |
| Runtime and WordPress host | Trust the installed runtime, configured public keyring, expected package digest, native adapter, and WordPress bootstrap for verification and execution. Only explicit imports cross into native PHP. |
| VM request state | Enforce stack, frame, work, allocation, and registration bounds. Keep handles and WordPress callback identity scoped to a runtime request. Native code and the enclosing process retain their own resource use. |

A customer administrator controls the deployed PHP files, public verification configuration, filesystem, process and WordPress hooks. That administrator can observe memory and VM values, inspect the signed plaintext bytecode, or change what the runtime enforces. Under an intact runtime and trust configuration, package authentication detects corruption and unauthorized changes. Distribution through SPP raises the cost of reconstructing the source.

Package signing provides publisher authentication and content integrity. Encryption remains disabled under the approved key-management decision. SPP verification has no licensing function. The product's external راست‌چین integration owns licensing. [Key-management ADR](../architecture/ADR/ADR-002-signing-and-key-rotation.md)

## Residual exposure

- Symbol names, literals, instruction structure, and native call behavior can reveal implementation details. Keep actual credentials and private data outside protected modules.
- Path checks and file snapshots complement authentication. A concurrently writable checkout or runtime tree remains outside the stable deployment assumptions.
- A signed but defective product may invoke approved native hooks and change WordPress state before a later failure. The runtime cleans up tracked callbacks. Host-side operations can already have taken effect.
- PHP settings determine stack-trace display, error logs and memory termination. Release bootstrap should report stable codes and leave detailed build diagnostics with authorized operators.
- The compiler and VM serve trusted product development and configured deployments. Running arbitrary third-party projects in a service requires separate process isolation and resource policy. [Technical requirements](../TRD.md) · [Security review](SECURITY-REVIEW.md)
