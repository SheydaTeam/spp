# SPB validation errors

The reader parses the bounded snapshot and validates the canonical outer structure. It selects a product-scoped key, checks the stored digests, and verifies the signature. It then checks the authenticated product, signed META mirrors, PHP and runtime versions, and bytecode and import policy. A verified package is returned only after the last check. [Reader implementation](../../packages/format/src/Spb/PackageReader.php)

| Code | Meaning |
| --- | --- |
| `SPP_FORMAT` | Unsupported magic or format, invalid structure, directory record, identifier, or signed META. |
| `SPP_LIMIT` | Package or section exceeds the configured cap. |
| `SPP_DIGEST` | A stored section fails SHA-256 verification. |
| `SPP_SIGNATURE` | No trusted key matches the ID, the trusted key is invalid, or Ed25519 verification fails. |
| `SPP_CRYPTO_UNAVAILABLE` | The configured provider could not complete verification or initialize release signing. |
| `SPP_COMPATIBILITY` | Authenticated product or supported version range differs from trusted execution context, or the host is outside the 64-bit profile. |
| `SPP_BYTECODE` | Static verification or native import policy rejects executable sections. |
| `SPP_SIGNING` | The release key stream or signer does not satisfy the release configuration. |
| `SPP_PACKAGE_IO` | Reading the bounded snapshot, staging, or publishing failed. |

Applications can read the stable code through `PackageError::errorCode()`. `authenticatedContext()` is populated for compatibility and bytecode errors after the selected product and signed META have validated. Early failures use fixed messages without package identities, signing material, native exception text, or stack traces. The inspector displays metadata only after successful verification. [Stable error types](../../packages/format/src/Spb/Model.php)
