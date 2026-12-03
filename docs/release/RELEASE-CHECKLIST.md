# Phase 7 release checklist

**Decision · BLOCKED.**

| Gate | Evidence or remaining work |
| --- | --- |
| Critical and high security findings | The reviewed paths yielded no outstanding critical or high finding. The Phase 7 fixes and residual risks are recorded. |
| Malformed input, verifier and feature regressions | Passed on PHP 8.3.6 and 8.5.13 with the locked toolchain and the same signed fixture set. |
| PHP 8.0–8.5 and installed product | The Phase 7 runtime and disposable site suites passed locally on PHP 8.3.6 and 8.5.13. Run the Phase 7 build jobs on PHP 8.2 and 8.4 and runtime and installed checks on PHP 8.0, 8.1, 8.2 and 8.4. Use reviewed, pinned dependency archives for reproducibility. |
| WordPress and representative products | The fixture exercises lifecycle and real hooks with WordPress 7.1.4, and the integration suite exercises WooCommerce 11.2.1 and Elementor 4.3.5. The reference CGI request passed on PHP 8.3.6. Select versioned production Sheyda plugin and theme workflows and qualify their deployed artifacts and runtime coexistence. |
| Performance | Reference benchmarks and raw samples are available. Agree on cold and warm latency and peak-memory thresholds for the chosen products and measure those workloads. |
| Signing and rotation | Test-key overlap, cutover, retirement and missing-provider failures pass. Release operators must confirm the production signer, credential custody and active public key configuration. |
| Artifact inventory and licensing | The fixture release allowlist excludes protected PHP source, maps, tests, compiler and signing keys. Repeat the expanded inventory review on the actual production release. Product licensing remains external. |

## Qualify a release

1. Record application and runtime revisions and the exact PHP, WordPress and dependency versions. Define the protected source selection, approved exports and host policy. Review the intended deployment layout and the trust configuration.
2. Build with the locked compiler and release-only Ed25519 signer. Retain the verified manifest and digest privately. Use `spp-package inspect` with trusted product configuration to verify the signed identity, compatible version ranges and key ID.
3. Inspect the final deployment inventory against the protected source list and approved pass-through files. Check for exact source copies, maps, debug artifacts, build tooling and secrets. Review intended visible SPB symbol names and literals.
4. Run the runtime matrix and installed CLI and web-SAPI tests with the same verified bytes. Run product benchmarks on the release workload and compare with approved thresholds. Record results, a rollout owner and a rollback target.
5. Publish after all gates pass. Keep the deployment copy, verification configuration, release evidence and rollback assets together under access control. [Build CLI](../build/CLI-AND-CI.md) · [Signing workflow](../package/SIGNING-WORKFLOW.md)

## Install, update and roll back

Install the approved runtime and public verification configuration on the trusted host. Put the signed package and the native bootstrap under the paths selected by the deployment. Pin the expected artifact digest in trusted configuration. Verify activation, a representative protected workflow and shutdown cleanup before completing rollout.

Stage an update under a new release path, verify its digest and key, and switch the product files and matching trusted configuration together. For planned key rotation, distribute both public keys during overlap, sign new releases with the new key and retire the old key after the rollback window. Roll back to a previously verified artifact with its matching bootstrap, digest and approved keyring. When a key is compromised, follow the compromise procedure and roll forward or roll back only to artifacts signed by keys that remain trusted. [Key management](../package/KEY-MANAGEMENT.md)

For support, capture the SPP error code and known product configuration first. Add only authenticated package UUID, compiler/build IDs and digest where available. Inspect compatibility, missing provider, key ID, digest and import policy in that order as applicable. Keep source locations and detailed traces in authorized build support. [Runtime errors](../runtime/ERROR-MODEL.md)

## Run the qualification suites

```sh
SPP_TEST_PHP=php8.5 bash tests/release/prepare.sh /tmp/spp-phase7-fixtures
SPP_TEST_PHP=php8.3 SPP_TEST_WEB_PHP=php-cgi8.3 \
  bash tests/release/run.sh /tmp/spp-phase7-fixtures /path/to/wordpress
```

The WordPress tree must include the reviewed WooCommerce and Elementor versions. The installed suite uses a disposable MariaDB Unix socket. The hosted qualification workflow runs the compiler and standalone runtime matrix. The WordPress dependency tree, installed suite and benchmark checks run separately. [Qualification workflow](../../.github/workflows/release.yml) · [Installed prerequisites](../bridge/WORDPRESS-HOOKS.md#run-the-integration-suites)
