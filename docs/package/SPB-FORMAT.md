# SPB 1.0 binary format

SPB 1.0 stores authenticated plaintext bytecode. License state and private signing material stay outside the format. Encryption, compression, exception regions, and shipped source maps have no enabled wire representation in 1.0. [Approved container layout](../architecture/ADR/ADR-001-spb-container.md) · [Approved signing policy](../architecture/ADR/ADR-002-signing-and-key-rotation.md)

| Header offset | Width in bytes | Field |
| --- | --- | --- |
| 0 | 8 | Magic `53 50 42 00 0d 0a 1a 0a` |
| 8 | 4 | Two big-endian 16-bit format components, `1.0` |
| 12 | 4 | Total header length |
| 16 | 4 | Flags, zero |
| 20 | 4 | Product and signing key ID byte lengths, two 16-bit values |
| 24 | 16 | Version 4 UUID in network byte order |
| 40 | 24 | Runtime minimum and maximum, then PHP minimum and maximum. Each is three 16-bit integers. |
| 64 | 2 | Section count |
| 66 | variable | Product ID, key ID, then sorted 48-byte directory records |

A directory record holds four big-endian 32-bit integers for type, flags, file offset, and stored length, followed by a 32-byte digest. Flags are zero. Sections are contiguous through EOF and all stored lengths are positive. Product, key, and build identifiers use lowercase ASCII with digits and the permitted punctuation `._-`. PHP range endpoints cover whole minors in 8.0–8.5.

| ID | Section | Presence |
| --- | --- | --- |
| 1 | META | Required. Mirrors the signed product, UUID, format and version ranges, and directory IDs. Also carries compiler version, build ID, and zero feature flags. |
| 2 | CONST | Required |
| 3 | SYMB | Required |
| 4 | CLAS | Present for classes |
| 5 | FUNC | Required |
| 6 | CODE | Required |
| 8 | IMPT | Present for imports |
| 10 | SIGN | Required, last, and exactly 64 bytes |

IDs 7 and 9 are reserved. All other unfamiliar IDs are invalid. The first profile allows up to 8 MiB per package, 4 MiB per section, eight sections, and 1 KiB for META. The reader checks each length against remaining bytes before addition or slicing. Trusted deployments may lower the package and section limits.

Stored sections use raw SHA-256 digests. The SIGN directory digest is 32 zero bytes. Ed25519 signs the ASCII domain string `Sheyda PHP Protector SPB signature v1`, one NUL byte, and the exact stored header through the last directory record. The signature authenticates the digests and therefore the executable payload. [Container codec](../../packages/format/src/Spb/Container.php) · [Golden package](../../tests/package/golden.spb)
