# ADR-001 · SPB container and verification

**Status** · Approved on 2026-12-03. The reader order below governs SPB 1.0.

## Context

Compiler and customer runtime share an authenticated binary contract. The bytecode draft defines conceptual fields and names.

## Problem

The drafts leave offsets, type widths, signature placement and digest coverage ambiguous. The signed representation must exclude self-referential signature bytes.

## Available options

Use a canonical fixed base header and bounded directory, a variable-length tagged format, or a standard container with a separately defined canonical signing scheme.

## Recommended decision

Adopt the fixed big-endian SPB 1.0 header, sorted numeric directory, and one detached signature section defined below.

## Advantages

Independent tools can reproduce signing bytes and check file boundaries before allocating section data.

## Disadvantages

Changing the format requires explicit versioning. Strict canonical encoding disallows optional padding and alternate layouts.

## Security implications

Authenticate all relevant header bytes and stored section digests before interpreting executable data. Reject unknown versions and flags before parsing section bodies.

## Performance implications

Directory checks are bounded by eight records. Hashing costs are linear in the bounded package size.

## Compatibility implications

Specify exact bytes regardless of CPU endianness. Reader integer arithmetic must be safe on the approved host profile.

## Consequences

Freeze the byte layout with a signed golden fixture before release. Do not select executable sections by untrusted offsets until they pass structural checks.

## Container profile

Use SPB wire format `1.0`, independent of the architecture document revision and the runtime version. Multi-byte fields are unsigned big-endian unless specified. The first profile supports exactly format `1.0`, zero flags, and the directory entries defined here. A version change is required for additions to this profile.

| Offset | Width | Field |
| --- | --- | --- |
| 0 | 8 | Magic `53 50 42 00 0d 0a 1a 0a` |
| 8 | 2 | Format major, `1` |
| 10 | 2 | Format minor, `0` |
| 12 | 4 | Header length, including variable fields and directory |
| 16 | 4 | Header flags, `0` |
| 20 | 2 | Product ID byte length |
| 22 | 2 | Signing key ID byte length |
| 24 | 16 | Package UUID, RFC 9562 version 4, in network byte order |
| 40 | 6 | Minimum runtime version, three `u16` components |
| 46 | 6 | Maximum runtime version, three `u16` components |
| 52 | 6 | Minimum PHP version, three `u16` components |
| 58 | 6 | Maximum PHP version, three `u16` components |
| 64 | 2 | Section count |
| 66 | variable | Product ID bytes, then key ID bytes, then directory |

Product ID and key ID each match `[a-z0-9][a-z0-9._-]{0,63}` over the entire ASCII byte sequence. Compare case-sensitively. Compare versions lexicographically and inclusively. PHP endpoints are `(8, minor, 0)` and `(8, minor, 65535)` with minor values in `0..5`. Validate that both version ranges are ordered. The builder generates the UUID from cryptographic randomness by default. It accepts an explicitly supplied valid v4 UUID for a release that needs reproducible builds. The release pipeline assigns a fresh UUID to each distinct package.

Each 48-byte directory record consists of `u32 type`, `u32 flags` (`0`), `u32 file offset`, `u32 stored length`, and 32 raw SHA-256 digest bytes. Records appear once each in increasing type order. The first section starts at `headerLength`. Each following section starts at the end of its predecessor, and the last section ends at EOF. All section lengths are positive. The format has no padding, compression, or alignment. `headerLength` equals `66 + productIdLength + keyIdLength + (48 * sectionCount)`.

| Type ID | Section | First-profile rule |
| --- | --- | --- |
| 1 | `META` | Required |
| 2 | `CONST` | Required, may encode zero records |
| 3 | `SYMB` | Required |
| 4 | `CLAS` | Present exactly when there is at least one class |
| 5 | `FUNC` | Required for this executable profile |
| 6 | `CODE` | Required |
| 8 | `IMPT` | Present exactly when there is at least one native import |
| 10 | `SIGN` | Required, the final section |

Type IDs 7 (`EXCP`) and 9 (`SMAP`) are reserved for a later profile. Reject all other type IDs and flag bits. Caps for the first profile are 8 MiB per file, 4 MiB per section, 8 directory records, and 1 KiB for `META`. Hosts may lower the limits. Validate a length by comparing it with the remaining byte count before adding it to an offset or slicing the input.

`META` encodes the following fields in order with no padding or trailing bytes. `str16` is a `u16` byte length followed by that many bytes.

1. `str16 productId`, the raw 16-byte package UUID, format major/minor (`u16` each), runtime minimum/maximum and PHP minimum/maximum (each three `u16` components). All fields exactly mirror the signed header.
2. Compiler version (three `u16` components), `str16 buildId` matching the product ID grammar, and `u32 requiredFeatureFlags` (`0`).
3. `u16 sectionCount` followed by each `u32 sectionType`, mirroring the signed directory in order.

## Signature input

`SIGN` consists of 64 raw Ed25519 signature bytes. Its directory digest field consists of 32 zero bytes. All other directory digests are SHA-256 of the exact stored section bytes. The signing and verification providers use plain Ed25519 over this exact concatenation. [Signing and verification providers](ADR-002-signing-and-key-rotation.md)

```text
ASCII("Sheyda PHP Protector SPB signature v1") || 0x00 || file[0:headerLength]
```

The authenticated header includes the `SIGN` record, the chosen signing key ID, the expected byte positions of all sections, and the digest of each non-signature section. Verifying these digests binds the signature to the entire executable payload. A known-answer test locks the wire bytes, signing message and signature with an openly identified test key.

## Reader order

1. Obtain a bounded snapshot of the configured package as specified in [ADR 006](ADR-006-compatibility-and-acceptance.md#runtime-loading). Check the fixed header, directory, flags, size, offsets, and mandatory records using bounded reads. Treat all names and version fields as untrusted.
2. Resolve the raw key ID only within the keyring for the product selected by trusted configuration. Verify each non-`SIGN` digest and verify the Ed25519 signature over the raw header. Unknown keys, mismatched digests, and invalid signatures abort loading.
3. Compare signed product ID with the configured product, validate `META` and its mirror fields, then compare the authenticated PHP and runtime ranges. Attach authenticated metadata to diagnostics from this point.
4. Decode and verify every bytecode section as specified in [ADR 004](ADR-004-bytecode-and-validation.md), including unreachable declarations, and bind all imports against trusted policy. Publish a ready module only after all steps succeed.

Golden format tests cover isolated edits to the header, section data, signature and key ID, every truncation offset of a small package, unsigned and freshly signed malformed payloads, and canonical directory rules. Build determinism is tested with a fixed UUID, compiler dependency lockfile, version fields, build ID, and test key.
