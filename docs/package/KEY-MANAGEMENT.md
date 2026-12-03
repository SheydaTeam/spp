# SPB trust and rotation

The product release provisions up to eight trusted Ed25519 public keys for one expected product ID. Each entry binds a case-sensitive key ID to a raw 32-byte public key. The reader uses the package key ID to look up a key in that already-selected keyring. The authenticated product ID must match the selected product before the package can be returned. [Approved key policy](../architecture/ADR/ADR-002-signing-and-key-rotation.md#rotation)

- Keep signing keys in controlled release secret storage or a dedicated signing service. Supply a key stream to the local signer. Keep private bytes out of CLI arguments, process listings, logs, fixtures, and distributions.
- Provision a new key with a fresh key ID through a trusted configuration release. Retain the old public key during rollout. Once the new key is deployed, publish packages signed with it and retire the old public key when affected products can move forward.
- If a key is compromised, distribute trusted replacement configuration removing its key ID and publish a package signed by a different key. A host with the updated keyring rejects packages under the removed key. Configure the product update path to deliver both items compatibly.
- Treat product release configuration as a trust anchor. A host can retain older configuration and continue accepting packages whose keys are still trusted there.

The verifier pins Sodium Compat v1.25.1, copies its verification dependency subset and license, and assigns private version-specific class names. It invokes the upstream pure-PHP detached verification core with a private scoped state flag. The loader has no Composer requirement. [Pinned source and isolation](../../packages/runtime/vendor/sodium-compat-1.25.1/UPSTREAM.md) · [Upstream release](https://github.com/paragonie/sodium_compat/releases/tag/v1.25.1)
