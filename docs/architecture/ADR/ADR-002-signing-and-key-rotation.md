# ADR-002 · Signing, key distribution, and encryption

**Status** · Proposed

## Context

SPB must authenticate local packages without a customer-side native crypto dependency.

## Problem

Ed25519 verification must work on PHP 8.0–8.5. A local decryption secret cannot protect executable content against a host administrator.

## Available options

Require host Sodium, bundle an independently reviewed PHP verifier, or implement crypto in-house. For payload policy, keep signed plaintext or introduce a separately reviewed encrypted profile.

## Recommended decision

Bundle a vetted PHP-only Ed25519 verifier, keep release signing separate, distribute a trusted product-specific keyring, and defer encryption.

## Advantages

Verification remains available without native extensions. A local public keyring permits planned rotation and offline loading.

## Disadvantages

Pure PHP verification adds packaging and cold-load cost. Distribution of new keys depends on the trusted product update channel.

## Security implications

Keep private release keys outside shipped artifacts. Verify against an independently configured public key. An older signed artifact may remain valid unless trusted configuration pins an expected artifact or retires its key.

## Performance implications

Benchmark the bundled provider and charge verification work once per configured module per request.

## Compatibility implications

Check the exact provider bundle without Sodium or OpenSSL on every PHP minor. The candidate and its integration are still under review.

## Consequences

The signing representation stays provider-independent. Provider selection, isolation, security review, and compatibility evidence are required before approving this decision.

## Provider and signing details

Use Ed25519 for package signatures and PHP's built-in `hash()` for SHA-256. Hash is part of the PHP 8 baseline. Release tooling may use ext-sodium's `sodium_crypto_sign_detached()` on the canonical message. The distributed verifier must validate the same raw signature using a bundled, reviewed PHP implementation and the configured 32-byte public key. Keep the runtime path independent of ext-sodium, OpenSSL, FFI, and shared native libraries. A failure to initialize the bundled provider or complete verification stops loading. [PHP Hash documentation](https://www.php.net/manual/en/hash.installation.php)

Evaluate `paragonie/sodium_compat` 1.x as a provider candidate. Its manifest includes PHP 8.0 and its detached verifier has a PHP path. The public wrapper may delegate to an installed extension, so review a scoped integration that uses the PHP path without changing process-wide settings or installing global polyfills. Pin the provider release and its required PHP sources in the build, include its license in the shipped runtime, and test the exact bundled files. Provider approval requires checking its security support and verifying the selected path on PHP 8.0–8.5. [Candidate manifest](https://github.com/paragonie/sodium_compat/blob/v1.25.0/composer.json) · [Detached verification implementation](https://github.com/paragonie/sodium_compat/blob/v1.25.0/src/Compat.php)

The 2.x dependency line requires PHP 8.1 or newer. The 1.x verification path needs review for dependency scoping, security support, and canonical Ed25519 behavior. If a supported isolated path is unavailable, evaluate another maintained pure PHP verifier such as the internal engine in phpseclib. Evaluate key parsing, provider state, package size, and interoperability with build-side Sodium for any candidate. [Sodium Compat package metadata](https://packagist.org/packages/paragonie/sodium_compat) · [phpseclib engine source](https://github.com/phpseclib/phpseclib/blob/3.0/phpseclib/Crypt/Common/AsymmetricKey.php)

Verify the provider against RFC 8032 known-answer vectors and the SPB golden fixture. Exercise a changed message, malformed signatures and public keys, and signatures from a different key. Test the same files where native crypto functions are absent. Report an unavailable provider as `SPP_CRYPTO_UNAVAILABLE` and an invalid signature as `SPP_SIGNATURE`.

The release pipeline supplies the signing key through release-only secret storage. The build command receives a path to a restricted secret file or an already-open input stream. For a Sodium-backed build, validate the 64-byte secret key and confirm that its corresponding public key matches the configured key ID. The builder verifies each generated signature with that configured public key before publishing. The build system keeps release signing keys out of argument text, fixtures, working tree, diagnostics, and shipped artifacts. Deterministic test keys are public test data and carry distinct test IDs. Crypto diagnostics contain stable error codes and approved identifiers only.

Public keys are provisioned in trusted product release configuration. Each loaded product has its own keyring, of at most eight entries, indexed by key ID. The application identifies the expected product and keyring independently of every SPB package. An SPB declares only which configured key authenticated it. New public keys arrive through the product update channel.

## Rotation

1. Release a runtime/configuration update with the old and new verification keys.
2. Publish a package signed by the new key after the corresponding keyring can be deployed. Distribute a compatible package and trusted configuration together when updating both.
3. Remove the old public key from later configurations after supported product versions can move forward. For compromise recovery, issue trusted replacement configuration and a package signed by a different key; loading with the updated configuration rejects old signatures from the removed key.

Key IDs are immutable and unreused. The runtime accepts any configured key for the expected product. Old signed packages can run while their key remains trusted and compatibility bounds match. Customers controlling the host can keep old configuration or patch it. Product distribution owns version rollout and local trust in the loader and public keyring.

## Payload policy

SPB `1.0` stores plaintext bytecode and contains zero container and feature flags. The signing key provides publisher authenticity and data integrity. Bytecode raises the work needed to recover implementation details. A hosting administrator can recover executable bytecode, observe it at runtime, and modify the runtime. Encryption requires a separate approved key-provisioning design with these assumptions. This profile has no encryption envelope or encryption key provisioning.
