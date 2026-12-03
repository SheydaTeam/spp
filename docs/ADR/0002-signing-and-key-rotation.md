# ADR 002 · Release signing and encryption

**Status** · Proposed

## Decision

Use SHA-256 through PHP's standard Hash facility and Ed25519 through the standard PHP Sodium extension. The signer calls `sodium_crypto_sign_detached()` on the canonical message. The runtime calls `sodium_crypto_sign_verify_detached()` with a configured 32-byte public key. Check the capabilities at bootstrap and fail closed with `SPP_CRYPTO_UNAVAILABLE` when verification is unavailable. Verify the provider against RFC 8032 test vector 1 and test key-ID selection and argument lengths independently of the SPB golden fixture.

The release pipeline supplies the signing key through release-only secret storage. The build command receives a path to a restricted secret file or an already-open input stream. It validates the 64-byte Sodium secret key and confirms its corresponding public key matches the configured key ID. The builder verifies each generated signature with that configured public key before publishing. The build system keeps release signing keys out of argument text, fixtures, working tree, diagnostics, and shipped artifacts. Deterministic test keys are public test data and carry distinct test IDs. Crypto diagnostics contain stable error codes and approved identifiers only.

Public keys are provisioned in trusted product release configuration. Each loaded product has its own keyring, of at most eight entries, indexed by key ID. The application identifies the expected product and keyring independently of every SPB package. An SPB declares only which configured key authenticated it. New public keys arrive through the product update channel.

## Rotation

1. Release a runtime/configuration update with the old and new verification keys.
2. Publish a package signed by the new key after the corresponding keyring can be deployed. Distribute a compatible package and trusted configuration together when updating both.
3. Remove the old public key from later configurations after supported product versions can move forward. For compromise recovery, issue trusted replacement configuration and a package signed by a different key; loading with the updated configuration rejects old signatures from the removed key.

Key IDs are immutable and unreused. The runtime accepts any configured key for the expected product. Old signed packages can run while their key remains trusted and compatibility bounds match. Customers controlling the host can keep old configuration or patch it. Product distribution owns version rollout and local trust in the loader and public keyring.

## Payload policy

SPB `1.0` stores plaintext bytecode and contains zero container and feature flags. The signing key provides publisher authenticity and data integrity. Bytecode raises the work needed to recover implementation details. A hosting administrator can recover executable bytecode, observe it at runtime, and modify the runtime. Encryption requires a separate approved key-provisioning design with these assumptions. This profile has no encryption envelope or encryption key provisioning.
