# ADR-004 · Bytecode descriptors, validation, and VM limits

**Status** · Approved for the Phase 2 bytecode profile on 2026-12-03.

This approval freezes the descriptor and instruction encodings and static verification profile below. It includes the capability IDs and call shapes referenced from ADR 005. Container authentication, VM execution, and runtime release qualification have separate implementation and acceptance gates.

## Context

The compiler and runtime need precise instruction effects and a safe boundary between package data and VM state.

## Problem

The draft lists conceptual opcodes without a stable numeric encoding, descriptor schema, or verifier rules for stack joins and uninitialized state.

## Available options

Validate operands during execution only, perform bounded static validation with runtime guards, or adopt a general external VM or instruction format.

## Recommended decision

Use the versioned bounded stack-machine profile below with upfront decoding, static verification and runtime resource guards.

## Advantages

Malformed code fails before it reaches the dispatch loop. Build and runtime can share structural rules.

## Disadvantages

Flow analysis adds work at loading time and the conservative profile rejects some programs PHP would run.

## Security implications

Check all decoded streams, including unused declarations, and meter both verification and execution. Give re-entry the active execution budget.

## Performance implications

Measure verifier work, decoded memory, and interpreter overhead against native PHP before selecting release limits.

## Compatibility implications

Use PHP 8.0-compatible codecs and make integer and string semantics explicit at the wire and VM boundaries.

## Consequences

Opcode widths, operand meanings, type IDs, and descriptor rules must be versioned. Any pre-freeze changes require updated golden vectors.

## Representation

Lower analyzed AST into PHP-parser-independent functions, typed locals, symbolic calls, and basic blocks. Retain source file and line in build memory for diagnostics. Resolve labels and references when emitting bytes. Centralize the opcode table and use it for emission, decoding, verification, and disassembly. For deterministic emission, order selected files by the bytes of their normalized product-relative paths. Assign class, function, property, and symbol slots in source order within those files. Order synthetic closures by their source position and assign constant slots on first use in emitted function order. Key compiler path and AST metadata to source locations independently of those slots.

Payload integers use the [container's byte order](ADR-001-spb-container.md). Every pool index is zero-based. A nullable `u16` reference uses `65535` for absence. All tables begin with a `u16` record count and are consumed exactly to the end of the section. `CODE` is a raw concatenation of nonempty function streams in `FUNC` order. The first code offset is zero, adjacent streams meet exactly, and the final stream ends at the end of `CODE`.

| Section | Record layout |
| --- | --- |
| `CONST` | One `u8` tag followed by its payload. `0` null, `1` false, `2` true have empty payloads. `3` has a signed two's-complement 64-bit payload. `4` has `u16 length` then raw string bytes. The empty string is valid. |
| `SYMB` | `u8 kind`, `str16 name`. Kinds `1` class, `2` free function, `3` method, `4` property, `5` synthetic closure. Classes and free functions use canonical ASCII qualified names without a leading separator. Methods and properties use `ClassName::member` with the canonical class spelling. Closures use `<enclosing function or method symbol>#<zero-based decimal ordinal>` ordered by source position within that declaration. |
| `CLAS` | `u16 classSymbol`, `u16 constructorFunction`, `u16 propertyCount`, then for each property `u16 propertySymbol`, `u8 propertyType`, and `u8 callbackShape`. Classes are final, properties are private, and methods belong to their class through `FUNC`. |
| `FUNC` | `u16 symbol`, `u16 ownerClassOrAbsent`, `u8 flags` (`0` ordinary, `1` constructor, `2` static closure; bit `2` weak typing), `u8 returnType`, `u8 parameterCount`, `u8 captureCount`, `u16 localCount`, `u32 codeOffset`, `u32 codeLength`, then one `u8` type for each parameter followed by each capture. Code offsets are relative to the start of `CODE`. |
| `IMPT` | `u16 capabilityId` from [ADR 005](ADR-005-native-bridge-and-wordpress.md#imports). IDs appear in ascending order, once each. The registry determines the import kind, fully qualified name, operation and call shape. |

Type IDs are `0` void, `1` bool, `2` int, `3` string, `4` closed list, and `5` VM closure. Type `5` is allowed on properties only. Constructor result type is `0`. An instance frame reserves local 0 for `$this`, then the declared parameters. Free functions and static closures start with parameters at local 0, followed by the closure's captures. Remaining locals start uninitialized. Closure captures use only type `3`. An ordinary owned function is a public method. A closure has no owner or implicit instance. All descriptors require a matching symbol kind and unique declaration. Class and function names use ASCII case folding for uniqueness, method names use ASCII case folding within a class, and property names use exact byte comparison. Symbols have exactly one descriptor.

Property types are `3` or `5`. The `callbackShape` field is `0` for strings. For a closure property it is `1` for `(): void` or `2` for `(string, string): string`. Infer the closure shape from its verified function descriptor. Require matching shape for every write and retain the declared shape on a read and at applicable control-flow joins. Reserve other values.

Bit `2` (`0x04`) of the `FUNC` flags records the declaring source unit's typing mode under the [strict typing policy](../../STRICT-TYPING-POLICY.md): set is weak, clear is strict. A call uses its enclosing function descriptor for argument binding and typed-property stores, and the callee descriptor for return binding. The verifier accepts a coercible scalar stack type only when the relevant descriptor is weak; strict descriptors keep the exact-type rule. All other flag bits are rejected. This reuses the frozen `u8` and does not change the record layout.

## Instructions

An instruction starts with a `u8` opcode followed by the operands shown. `u16` operands have no prefixes. Branch targets are absolute byte offsets within the current function stream. A local/property store consumes the value. A compiler can use `DUP` before a store when the assigned value must also remain on the stack. Function and method calls push one result, using null for `void`.

| Hex | Instruction and operands | Stack behavior and constraints |
| --- | --- | --- |
| `01` | `CONST u16` | Push the indexed constant. |
| `02` | `LOCAL_GET u16` | Push an initialized local. |
| `03` | `LOCAL_SET u16` | Pop into a local other than the implicit instance slot. |
| `04` | `DUP` | Duplicate the top value. |
| `05` | `POP` | Discard the top value. |
| `06`–`08` | `ADD`, `SUB`, `MUL` | Pop right then left integer operands. Push their signed integer result. |
| `09` | `CONCAT` | Pop right then left string operands. Check the sum of byte lengths before allocation and push the concatenated string. |
| `0a` | `IDENTICAL` | Pop right then left scalars, nulls, or closed lists. Push native PHP strict equality. VM handles are excluded from this instruction. |
| `0b` | `JUMP u32` | Branch forward. |
| `0c` | `JUMP_IF_FALSE u32` | Pop a boolean. Branch forward on false. |
| `0d` | `ARRAY_NEW u16` | Pop the specified number of values and make one list preserving source order. |
| `0e` | `ARRAY_GET u16` | Pop a list with a provably present immediate index and push that element. |
| `0f` | `OBJECT_NEW u16, u8` | Call the class-indexed constructor with the specified arguments. Push the instance on success. Reject constructor targets whose stream contains `THROW`. |
| `10` | `PROPERTY_GET u16` | Pop the instance, check declaring class and initialization, and push the indexed property symbol's value. |
| `11` | `PROPERTY_SET u16` | Pop value then instance, check declaring class and type, and store. |
| `12` | `METHOD_CALL u16, u8` | Pop arguments, then receiver. Call the method at the given function index on a receiver of its declared class. |
| `13` | `FUNCTION_CALL u16, u8` | Pop arguments and call the given free function by function index. |
| `14` | `NATIVE_CALL u16, u8` | Pop arguments, apply the rules for the given import index, and push one result, using null for `void`. The verifier checks the required literal name, such as a hook or transient name, and any callback shape against product policy. The bridge checks them again at the call site. |
| `15` | `CLOSURE_CREATE u16` | Pop the callee descriptor's declared captures and push a new closure identity using the given function index. |
| `16` | `METHOD_CALLBACK u16` | Pop the instance and push its callback handle for the given public method function index. |
| `17` | `RETURN u8` | `0` for void/constructor, with empty stack. `1` for a value return, with exactly one conforming stack value. |
| `18` | `THROW u16, u16` | Terminate a constructor with an empty stack. The import index selects the approved exception capability and the constant index supplies the approved public message. |

Arguments and captures are popped as ordered groups, preserving their push order. An object allocation commits only when its constructor returns successfully. A private property is accessible only to functions owned by its class, and VM closure functions cannot receive that class scope. A constructor can run through construction only. Bytecode has no implicit fallthrough to another function. Runtime-side handlers perform checked arithmetic and value guards even on verified code. Integer overflow, excessive value size, or a type violation in validated code is a deterministic runtime failure.

The verifier rejects `OBJECT_NEW`, `METHOD_CALL`, `FUNCTION_CALL`, `NATIVE_CALL` and `METHOD_CALLBACK` inside constructors. Constructor property access targets the implicit instance, and `CLOSURE_CREATE` accepts only approved string captures. These rules prevent a partially initialized instance from escaping. Constructors containing `THROW` are only callable by a trusted host entry.

## Verifier and budgets

Decode every function and validate instruction boundaries, exact instruction widths, section completeness, operand types and ranges, directory-to-descriptor consistency, static call arity and target kind, ownership and visibility, and imports. Verify all forward branch targets before flow analysis. Walk the instruction graph in byte-offset order, joining every predecessor at an instruction before checking it. Require equal incoming stack heights and compatible types. Keep initialization, literal values, integer ranges, and list-shape facts only when the joined state proves them along all incoming paths. Reject a use when its required fact is unknown. Reject dead instructions, cycles in statically bound protected calls, and invalid signatures, constructor initialization, or termination. Verify unused declarations too. Apply equivalent checks to compiler output before signing.

The proposed default caps below apply even to a correctly signed package. Trusted product configuration may lower them. Validate counts before expanding tables into PHP data structures.

| Cap | Default |
| --- | --- |
| Constants and symbols | 4,096 each, at most 255 bytes per symbol |
| Functions, classes, and imports | 512 functions, 128 classes, 32 imports, 64 properties per class |
| Code and verification | 32,768 instructions per package, 4,096 per function, 1,000,000 verifier work units, charged per abstract value examined, copied or merged |
| Frames | 32 simultaneous protected calls, including native re-entry, 64 locals per frame, 256 operand slots per frame, 16 arguments per call, 16 closure captures |
| Runtime instructions | 100,000 per root execution, shared with synchronous re-entry |
| VM values | 16 KiB per string, 256 entries per list, list nesting depth 8, with 4,096 aggregate object, closure, and list allocations and 2 MiB cumulative logical string/list storage per root execution |
| Request state | Up to 16 loaded packages, 256 live VM instances, 256 cached callback wrappers, and 256 tracked hook registrations per request |

Charge created list slots at eight logical bytes each and charge strings by byte length. Charge the root budget before allocations under VM control, including checked native callback-wrapper creation. Meter nested list validation, comparisons, and boundary marshalling by visited elements. Measure actual PHP heap and parser costs on the matrix because logical units represent deterministic work and storage, and PHP container overhead depends on the engine. Native function costs occur in the host and are reviewed per capability. Exhaustion stops the current root execution, including re-entry, with `SPP_LIMIT`. Cap verifier work before performing each work unit. The static and runtime budgets cover different stages and both apply.
