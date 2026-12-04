# Bytecode profile 1.0 opcode reference

The registry is shared by encoding, decoding, verification, and disassembly. Each instruction starts with one opcode byte. The operand types and their widths are in the table. IDs outside this table are rejected. [Approved ADR 004](../architecture/ADR/ADR-004-bytecode-and-validation.md#instructions) · [Opcode registry](../../packages/format/src/Opcode.php)

| ID | Mnemonic | Operands | Meaning and verifier rule |
| --- | --- | --- | --- |
| 01 | CONST | constant u16 | Push an indexed tagged value. |
| 02 | LOCAL_GET | local u16 | Push a proven initialized local. |
| 03 | LOCAL_SET | local u16 | Store one value in a writable frame slot. |
| 04 | DUP | | Duplicate the top value. |
| 05 | POP | | Discard the top value. |
| 06 | ADD | | Add two bounded signed integers. |
| 07 | SUB | | Subtract right from left as bounded signed integers. |
| 08 | MUL | | Multiply two bounded signed integers. |
| 09 | CONCAT | | Concatenate left and right PHP byte strings. |
| 0a | IDENTICAL | | Compare closed values using PHP strict identity. |
| 0b | JUMP | target u32 | Go to a later instruction in the same function. |
| 0c | JUMP_IF_FALSE | target u32 | Consume a boolean and jump on false. |
| 0d | ARRAY_NEW | count u16 | Consume ordered closed values and make an unkeyed list. |
| 0e | ARRAY_GET | index u16 | Read a proven present immediate index from a closed list. |
| 0f | OBJECT_NEW | class u16, arity u8 | Construct a selected class using its nonthrowing constructor. |
| 10 | PROPERTY_GET | symbol u16 | Read an initialized private property through its owning class. |
| 11 | PROPERTY_SET | symbol u16 | Store the declared property type and callback shape. |
| 12 | METHOD_CALL | function u16, arity u8 | Invoke a public instance method with a matching receiver and parameters. |
| 13 | FUNCTION_CALL | function u16, arity u8 | Invoke a selected free function with matching parameters. |
| 14 | NATIVE_CALL | import u16, arity u8 | Invoke a fixed capability with the enabled literal name and declared arguments. |
| 15 | CLOSURE_CREATE | function u16 | Consume ordered string captures and create a closure at the declared site. |
| 16 | METHOD_CALLBACK | function u16 | Create a callback handle for the current instance and declared public method. |
| 17 | RETURN | value flag u8 | Terminate with the declared result or the empty stack for void. |
| 18 | THROW | import u16, constant u16 | Terminate a constructor with an empty stack and a policy-approved literal exception message. |

Runtime allocation limits, native effects, and exception delivery are specified for later phases. The Phase 2 verifier enforces the static preconditions. The format suite tests all 24 codecs and stack effects. The semantic PHP fixture establishes native values and emitted order for arithmetic, identity, list reads, branch joins, and void calls. The object and WordPress fixtures exercise member resolution, callback identity, property initialization, and the constructor throw descriptor. [Format tests](../../tests/bytecode/format.php) · [Generation tests](../../tests/bytecode/compiler.php) · [Native fixture](../../tests/compatibility/native.php)
