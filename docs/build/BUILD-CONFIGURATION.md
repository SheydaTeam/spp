# Build configuration

`BuildConfig::fromArray` accepts the fields below. The CLI accepts the same map under `build` with a separate public `keys` map and explicit file lists.

| Field | Contract |
| --- | --- |
| `productId`, `moduleId`, `buildId`, `keyId` | Required SPB identifiers, 1–64 ASCII characters matching `[a-z0-9][a-z0-9._-]*`. |
| `uuid` | Required canonical lowercase v4 UUID. Retain it when reproducing a release. |
| `target` | `spb-1.0`, the default. |
| `phpMin`, `phpMax` | Default to `8.0.0` and `8.5.65535`. Ranges cover whole supported minors, starting at patch 0 and ending at patch 65535. |
| `runtimeMin`, `runtimeMax` | Default to `1.0.0`. The range must include the runtime used by the build validator. |
| `hooks` | Optional map of approved WordPress capability names to lists of permitted literal names. Supply hook names for hook capabilities and transient names for `delete_transient`. |
| `exceptionMessages` | Optional list of literal messages allowed by the constructor throw contract. |

The default policy denies imports. Policy lists accept up to 64 entries each. Entries are nonempty UTF-8 strings of up to 255 bytes without control characters. The programmatic API accepts public keys through `Keyring`. CLI JSON provides a map from key ID to 64 hexadecimal characters. Release signing credentials arrive through the trusted signer or CLI standard input.

The CLI requires the `protected` file list. The optional `native` and `assets` lists default to empty. Paths are relative to the product root, with portable ASCII components, exact case, and slash separators. SPP rejects duplicates, case collisions, file/directory collisions, symlink aliases, unsupported asset extensions, and selections under the reserved `spp/` output directory. Each request takes 1–64 protected PHP files up to 256 KiB each and 1 MiB combined. The native and asset lists can contain up to 128 pass-through files up to 4 MiB each and 16 MiB combined.

The supported asset extensions cover CSS, JS, MJS, JSON, text, HTML, common images and web fonts, and WordPress PO, POT, and MO files. Select only approved public files. The pipeline copies declared files byte for byte and disregards other files in the checkout. [Test configuration](../../tests/build/wordpress.json)
