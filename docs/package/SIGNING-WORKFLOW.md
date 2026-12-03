# SPB release signing

The release CLI uses native Sodium to sign. The runtime reader uses the bundled pure-PHP Ed25519 verifier and the local format autoloader. Compiler dependencies stay on the build side. [Runtime adapter](../../packages/runtime/src/Crypto/PurePhpEd25519.php)

1. Build verified raw bytecode and provide trusted product configuration from release infrastructure.
2. Feed the raw 64-byte Ed25519 signing key on standard input from the configured secret store or an already-open private file. Use the public key map to bind the signer to its expected product and key ID.
3. The builder validates bytecode, emits META and the sorted directory, hashes the sections, and signs the canonical header. It verifies the completed bytes with the independent package reader.
4. The publisher writes a private staging file, closes and reopens it, compares the snapshot to the build, and independently validates it again. It publishes the checked file atomically through a hard link on the same release filesystem. The destination must be new.
5. Inspect the artifact with trusted configuration and record its output SHA-256, package UUID, and build ID with the release. Transfer the verified package through the product release channel.

```sh
composer --working-dir=Libs install
tools/spp-bytecode build /tmp/spp-bytecode . path/to/selected-source.php
tools/spp-package build /tmp/spp-bytecode /path/to/release/module.spb /path/to/trusted.json < /run/secrets/spp-signing-key
tools/spp-package inspect /path/to/release module.spb /path/to/trusted.json
```

The JSON file carries `productId`, `runtimeVersion`, and `keys`, a mapping from key IDs to 64 hex characters representing each raw public key. Its `build` record contains `keyId`, `compilerVersion`, `buildId`, `runtimeMin`, `runtimeMax`, `phpMin`, and `phpMax`. Versions are strings such as `1.0.0`. The full PHP range is `8.0.0` to `8.5.65535`. Optional `uuid` fixes a recorded v4 UUID for a reproducible rebuild. Omit it to assign a fresh UUID. Inspection uses the host PHP version. A release targeting an earlier PHP minor is built and independently checked at its declared minimum.

The reference fixture uses `--wordpress-reference` before the subcommand on both tools. Production policy is injected through the trusted builder and reader APIs. The distribution contains the verified SPB, runtime code and verifier license, and public verification configuration. Keep the release key, compiler, and bytecode source locations in build infrastructure. Public RFC 8032 test seeds used by the test builder are fixture data. [Release CLI](../../tools/spp-package) · [Builder tests](../../tests/package/builder.php)
