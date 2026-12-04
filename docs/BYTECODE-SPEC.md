# Sheyda PHP Protector --- Bytecode and SPB Format Specification

**Status:** Revised MVP draft\
**Format:** SPB (Sheyda Protected Binary)\
**Specification version:** 1.1-draft\
**Target runtime:** PHP 8.0--8.5

## 1. Scope

This document defines the bytecode model and package requirements shared
by the compiler and runtime. It does not define licensing. License
validation is performed independently by the product through راست‌چین.

Any behavior not specified here is unsupported. Compiler and runtime
implementations must not guess.

## 2. Design principles

-   Binary, versioned, deterministic, and unambiguous encoding.
-   No original PHP source as executable payload.
-   Explicit separation of metadata, constants, symbols, classes,
    functions, code, imports, and optional source maps.
-   Strict bounds checking before allocation, indexing, or execution.
-   Unknown mandatory structures and opcodes are rejected.
-   Bytecode is executable input, not a security sandbox.
-   The package format must remain compatible across PHP 8.0--8.5 when
    the manifest says that range is supported.

## 3. SPB outer container

The approved wire layout is defined in [ADR 001](architecture/ADR/ADR-001-spb-container.md#container-profile).

Conceptual header fields:

  -----------------------------------------------------------------------
  Field                   Encoding                Requirement
  ----------------------- ----------------------- -----------------------
  Magic                   8 bytes                 Fixed SPB identifier

  Format major/minor      uint16 + uint16         Explicit compatibility
                                                  rules

  Header length           uint32                  Exact serialized header
                                                  size

  Flags                   uint32                  Defined bits only

  Product ID              length-prefixed UTF-8   Stable product
                                                  identifier

  Package UUID            16 bytes                Random package
                                                  identifier

  Runtime min/max         fixed version tuple     SPP runtime
                                                  compatibility

  PHP min/max             fixed version tuple     Must be within
                                                  supported PHP 8.0--8.5

  Section count           uint16                  Strictly bounded

  Section directory       repeated records        Type, flags, offset,
                                                  length

  Signing key ID          length-prefixed UTF-8   Selects trusted public
                                                  key

  Signature               Ed25519 signature bytes Covers canonical
                                                  package representation
  -----------------------------------------------------------------------

All integers use network byte order (big-endian). Lengths and offsets
are unsigned. The reader must detect integer overflow and ensure every
section lies within the file bounds. Exact magic bytes, directory record
layout, maximum lengths, and canonical serialization must be frozen in
an implementation ADR before release.

Do not include license IDs, customer IDs, installation IDs, domains,
lease timestamps, entitlements, or activation state in the SPB format.

## 4. Section model

  Section   Purpose                                     Requirement
  --------- ------------------------------------------- ----------------------------------------
  `META`    Product/package/compiler/runtime metadata   Required
  `CONST`   Literal constant pool                       Required
  `SYMB`    Symbol table                                Required
  `CLAS`    Class/interface/trait descriptors           Required when used
  `FUNC`    Function and method descriptors             Required when used
  `CODE`    Bytecode instruction streams                Required
  `EXCP`    Exception-region tables                     Required when used
  `IMPT`    Native PHP import/call descriptors          Required when used
  `SMAP`    Source mapping                              Optional; policy-controlled
  `SIGN`    Signature envelope                          Required by selected container profile

Each section record includes type, flags, offset, encoded length, and
(if compression is supported) uncompressed length. Unknown mandatory
section types cause rejection. Unknown optional sections may be skipped
only when allowed by the format version.

Package paths must never be used for arbitrary filesystem writes.

## PHP scalar typing mode

The bytecode representation preserves PHP scalar typing semantics without requiring a strict-types declaration.

- The typing mode is recorded in bit 2 (`0x04`) of the `FUNC` descriptor flag byte. The bit is set for `weak` and clear for `strict`; the low bits keep the routine kind (`0` ordinary, `1` constructor, `2` static closure). This uses the existing `u8` and does not change the SPB 1.0 section layout or `FUNC` size.
- Every call instruction inherits the recorded mode of its enclosing function descriptor. That descriptor is the unambiguous execution-context field for the call site; a callee's mode never overwrites the caller's mode for argument binding.
- The VM uses the caller descriptor's bit for VM-to-VM argument binding and the enclosing routine's bit for typed-property stores and returns. A native capability with PHP scalar-typed parameters must bind them using the protected caller's mode. The current WordPress imports have untyped PHP parameters and enforce the types in the approved capability contract without coercion. Native callback wrappers bind incoming parameters using PHP's own call-site rules.
- A missing declaration means `weak`; it is not an error and is never normalized to `strict`. Strict sources leave bit 2 clear.
- The verifier accepts only the two kind bits plus the weak bit; all other `FUNC` flag bits are rejected. Older runtimes that do not understand the weak bit fail closed instead of silently assuming strict.
- The exact binary encoding for the mode is frozen in [ADR 004](architecture/ADR/ADR-004-bytecode-and-validation.md#representation). Do not silently change an already frozen SPB field layout; a different encoding requires a versioned format decision.

## 5. Package metadata

`META` must define: - product identifier and package identifier; - SPP
bytecode format version; - minimum and maximum compatible SPP runtime
versions; - minimum and maximum compatible PHP versions; - compiler
version and build identifier; - feature flags required by the package; -
section directory/profile metadata.

For the initial product line, PHP compatibility may be declared as `8.0`
through `8.5`. The runtime must reject a package if the active PHP
version is outside its declared range.

No licensing information belongs in this metadata.

## 6. Canonical signing and integrity

The signature covers: - interpretation-relevant header fields; - section
directory; - digest of every stored section; - product/package
identifiers; - runtime and PHP compatibility constraints; - encryption
metadata, when present.

The signature field itself is excluded from the signed message. The
serialization must have one canonical representation.

Recommended process: 1. Serialize header and directory canonically. 2.
Compute SHA-256 for each stored section. 3. Build the canonical signing
message. 4. Sign using Ed25519. 5. Verify the signature before trusting
section contents.

The signing private key remains in release infrastructure. Runtime
contains only trusted public keys and key identifiers. Key rotation must
be specified separately.

## 7. Encryption envelope

Encryption is optional and is not the foundation of code protection.

If encrypted sections are enabled, metadata must include: - algorithm
identifier; - key identifier; - nonce; - ciphertext length; -
authentication tag according to the crypto provider's defined
representation.

Use AES-256-GCM only through a reviewed implementation and with unique
nonces per key. Do not design a custom cipher.

**Critical limitation:** Because the customer runtime must execute the
protected logic locally, it must obtain the executable representation. A
decryption key embedded in the distributed runtime can be extracted. Do
not claim that such encryption makes local bytecode unrecoverable. The
key provisioning/wrapping design must be approved in a separate security
ADR before encryption is enabled in production. If no defensible key
strategy exists, ship signed but unencrypted bytecode rather than
inventing a false security guarantee.

## 8. Intermediate Representation (IR)

The compiler lowers PHP AST into an explicit IR independent of PHP
parser node classes.

Initial IR node families: - literal and constant; - local variable
read/write; - arithmetic, concatenation, and comparison; - array
construction/read/write; - branch and jump; - function and method
call; - native call descriptor; - object construction; - property
read/write; - return and throw; - try/catch/finally; - closure/callback
descriptor; - class/interface/trait/property/method declarations.

IR must preserve required source locations and semantic metadata. It
must not depend on PHP source text being present at runtime.

## 9. Initial instruction set

The approved numeric opcode table and descriptor encodings are defined in [ADR 004](architecture/ADR/ADR-004-bytecode-and-validation.md).

Opcode names are conceptual. Numeric opcode allocation and operand
encoding must be centralized and versioned.

  -----------------------------------------------------------------------
  Instruction             Operands                Semantics
  ----------------------- ----------------------- -----------------------
  `NOP`                   ---                     No operation

  `CONST`                 constant index          Push constant

  `LOCAL_GET`             local index             Push local

  `LOCAL_SET`             local index             Store top value

  `DUP`                   ---                     Duplicate top value

  `POP`                   ---                     Discard top value

  `ADD`, `SUB`, `MUL`,    ---                     Defined PHP-compatible
  `DIV`                                           operations

  `CONCAT`                ---                     String concatenation

  `EQ`                    mode                    Defined equality mode

  `IDENTICAL`             ---                     Strict identity
                                                  comparison

  `LT`                    ---                     Less-than

  `JUMP`                  instruction offset      Unconditional branch

  `JUMP_IF_FALSE`         instruction offset      Conditional branch

  `ARRAY_NEW`             element count           Build array from stack

  `ARRAY_GET`             ---                     Read key

  `ARRAY_SET`             ---                     Set key

  `OBJECT_NEW`            class symbol, argument  Instantiate class
                          count                   

  `PROPERTY_GET`          property symbol         Read property

  `PROPERTY_SET`          property symbol         Write property

  `METHOD_CALL`           method symbol, argument Invoke VM/native method
                          count                   

  `FUNCTION_CALL`         function symbol,        Invoke VM function
                          argument count          

  `NATIVE_CALL`           import index, argument  Call approved PHP
                          count                   function

  `CLOSURE_CREATE`        function index, capture Create callable bridge
                          descriptor              

  `RETURN`                value flag              Return from frame

  `THROW`                 ---                     Throw mapped Throwable

  `TRY_PUSH`              exception table index   Enter protected region

  `TRY_POP`               ---                     Leave protected region

  `TYPE_CHECK`            type descriptor         Enforce supported type

  `HALT`                  ---                     End top-level unit
  -----------------------------------------------------------------------

Every operand must be validated before execution. Branch targets must
point to instruction boundaries. Stack effects must be statically
verifiable where practical.

## 10. Function and class descriptors

Function descriptors include: - symbol ID; - internal symbol/name
representation; - parameter descriptors and default constant
references; - supported parameter and return type descriptors; -
local-variable count; - code offset and length; - exception table
reference; - optional source-map reference.

Class descriptors include: - class symbol ID; - parent class
reference; - implemented interfaces; - used traits and conflict
adaptations; - property descriptors, defaults, and visibility; - method
descriptors and visibility; - abstract/final/static flags; -
constructor/destructor references; - supported magic-method mappings.

The MVP must define inheritance, visibility, static access, late static
binding policy, trait precedence, and method dispatch. Any unsupported
PHP behavior must be rejected at compile time.

## 11. Native imports and WordPress bridge

`IMPT` declares every native function, class, interface, constant, or
method capability that protected code may access.

An import descriptor should contain: - stable import ID; - symbol
kind; - fully qualified symbol name or encoded symbol; - call mode; -
expected argument/return handling; - compatibility flags.

The runtime must not interpret arbitrary package strings as unrestricted
filesystem paths or arbitrary dynamic code. Native access must pass
through the bridge.

WordPress callback support must define: - VM callable wrapper
representation; - callback argument forwarding; - return-value handling
for filters; - identity mapping for removal APIs; - lifecycle of
callback references for the request.

Tests must cover `add_action`, `add_filter`, `remove_action`, and
`remove_filter`, including closures and accepted argument counts.

## 12. PHP 8.0--8.5 compatibility policy

The runtime compatibility range is PHP 8.0--8.5. Bytecode semantics must
not rely on an engine behavior that differs across those versions unless
version-gated behavior is explicit.

Compiler language support is independent of the runtime version range. A
syntax feature introduced after PHP 8.0 may be supported only if: 1. the
parser recognizes it; 2. the compatibility analyzer verifies its
semantics; 3. it can be lowered into the SPP IR without changing
behavior; 4. tests pass on all declared runtime versions.

Do not assume that supporting PHP 8.5 means accepting every PHP 8.5
syntax feature.

## 13. Initial subset policy

Recommended initial support: - namespaces, functions, constants; -
classes, interfaces, traits, inheritance; - methods, properties,
constructors, destructors; - visibility and static members; - scalar,
nullable, union, and intersection types only where precisely
implemented; - arrays and supported expressions; - conditionals, loops,
switch, match; - exceptions and finally; - closures and arrow functions
with explicitly specified capture semantics; - selected magic methods.

Defer until separately specified and tested: - generators and `yield`; -
enums; - attributes; - anonymous classes; - references and reference
aliasing; - dynamic properties and dynamic member names; - variable
variables; - `eval()` and runtime code generation; - unrestricted
reflection and serialization hooks.

This list is a planning baseline, not a claim that the features are
already implemented.

## 14. Validation and rejection

The package reader must reject: - invalid magic/version; - unsupported
mandatory flags or sections; - truncated headers or sections; -
overflowed offsets/lengths; - overlapping or out-of-file sections where
not explicitly allowed; - invalid UTF-8 where required; - invalid
symbol/constant indexes; - invalid branch targets; - unknown mandatory
opcodes; - invalid signature or digest; - PHP/runtime version
mismatch; - unreasonable resource declarations.

All validation occurs before execution. Fuzz the package reader and
bytecode verifier.
