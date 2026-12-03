# Operand and descriptor encoding

All multi-byte operands are big-endian. Unsigned operands are exactly one, two, or four bytes with no length prefix. Signed constants use eight-byte two's-complement. Strings use a two-byte byte count followed by that exact number of bytes. Every table starts with a two-byte record count. The profile uses zero-based indexes and reserves `0xffff` for an absent optional class owner. [Descriptor wire layouts](../architecture/ADR/ADR-004-bytecode-and-validation.md#representation)

| Section | Contents |
| --- | --- |
| `CONST` | Typed tags for null, false, true, signed integers, and byte strings. Binary strings retain all bytes, including NUL. |
| `SYMB` | Symbol kind and canonical qualified spelling. Class/function names and methods use ASCII case-insensitive lookup. Properties retain exact spelling. |
| `CLAS` | Class, its constructor function index, and private property entries with type and callback shape. Emitted for modules containing classes. |
| `FUNC` | Symbol, owner, kind flag, result type, parameter and capture counts, local count, code offset and length, then ordered type IDs. |
| `CODE` | Contiguous nonempty function streams in descriptor order. Branch operands are absolute offsets relative to their own function. |
| `IMPT` | Enabled capability IDs once each in ascending order. Emitted when at least one native capability is used. |

The generator assigns indexes after validated IR is ordered by source path and declaration location. It preserves operand order and deduplicates constants by exact type and value in first-use order. Labels are patched with bounded four-byte offsets once their function streams are complete. List reads evaluate their original offset expression and discard it before using the proven immediate index. Source ranges are stored separately in a private build file indexed by function and relative instruction offset.

Profile 1.0 describes the raw section files. The artifact directory stores each section as `NAME.bin` and can carry `locations.json` for inspection. Signing, SPB headers and directories, and shipped source maps belong to other phases. The codecs run on 64-bit PHP 8.0–8.5. [Section codec](../../packages/format/src/ModuleCodec.php)
