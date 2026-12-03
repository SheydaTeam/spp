# ADR 010 · Failure reporting and private source maps

**Status** · Proposed

## Context

Build operators need source-level compilation diagnostics. Hosts need deterministic runtime failure categories and the ability to report a failing artifact safely.

## Problem

Unverified packages can forge identifying fields. PHP errors, native exceptions, and shipped source maps can expose sensitive arguments, paths, or protected implementation details.

## Available options

- Ship in-band maps and display rich exception messages on the host.
- Keep maps in private build storage and report a bounded authenticated location coordinate.
- Use stable error codes alone, with no way to resolve a protected source location.

## Recommended decision

Use file and line information for private build diagnostics. Emit a private build-side map from function index and instruction byte offset to source file and line. Resolve the map offline under the SHA-256 digest of the exact signed artifact. A checked runtime error includes a stable SPP code and trusted product/runtime context. It may add authenticated package and compiler build IDs after authentication, and the function index and offset only if a verified instruction is implicated and the product opts into the coordinate. Keep `SMAP` reserved in v1. Report through the normal host integration using approved messages and structured fields. Map unexpected native failures to a stable bridge error; preserve intentionally declared public exceptions only where the source contract specifies their ABI. [Signing and verification](ADR-001-spb-container.md#reader-order)

## Advantages

A support team can map a protected failure to the exact build without distributing source locations or trusting package-provided identifiers on early errors.

## Disadvantages

Private maps require storage and access control. Public error codes contain less context for direct troubleshooting on customer hosts.

## Security implications

Keep caught native exception text, raw payloads, keys, and customer data out of public diagnostics. Host PHP error display and externally collected traces are outside SPP's control. A checked failure must stop protected execution at the defined boundary and must not retry an effectful native operation automatically.

## Performance implications

Resolve source locations offline. Runtime reporting uses small structured fields on failure paths.

## Compatibility implications

Keep codes stable across PHP 8.0–8.5 and test equivalent failures under different PHP error settings. PHP can terminate the process for host memory exhaustion or other fatal conditions before SPP can emit a diagnostic.

## Consequences

Freeze the code list, public message policy, coordinate schema, and exception translation at the corresponding implementation milestones. Tests exercise pre-authentication errors, authenticated metadata fields, checked VM and native failures, and archive exclusions. [Test strategy](../TEST-STRATEGY.md)
