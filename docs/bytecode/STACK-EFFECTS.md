# Stack effects

Stack counts below use values. Arguments and captures are pushed in program order and consumed as an ordered group. Binary operators consume left then right from the group's order, with the right value at the top of the stack. [Central metadata](../../packages/format/src/Opcode.php)

| Instructions | Consumes | Produces |
| --- | --- | --- |
| CONST, LOCAL_GET | 0 | 1 |
| LOCAL_SET, POP | 1 | 0 |
| DUP | 1 | 2 |
| ADD, SUB, MUL, CONCAT, IDENTICAL | 2 | 1 |
| JUMP | 0 | 0 |
| JUMP_IF_FALSE | 1 boolean | 0 |
| ARRAY_NEW | Operand count | 1 list |
| ARRAY_GET, PROPERTY_GET | 1 receiver | 1 value |
| PROPERTY_SET | Receiver then value | 0 |
| OBJECT_NEW, FUNCTION_CALL, NATIVE_CALL | Operand arity | 1 |
| METHOD_CALL | Receiver plus operand arity | 1 |
| CLOSURE_CREATE | Target's capture count | 1 closure |
| METHOD_CALLBACK | 1 receiver | 1 callback |
| RETURN | 0 for bare, 1 for value | 0 and terminates |
| THROW | 0 | 0 and terminates |

Void calls produce PHP null. Returns and throws require an empty residual stack. Instance frames initialize slot 0 with the receiver, followed by typed parameters. Free functions and static closures start with parameters, followed by any closure captures. Other slots begin uninitialized.

At each control-flow join, incoming stacks must agree in height and compatible types. Integer ranges widen to cover both inputs. A literal, list element, owner, callback shape, or initialized local can justify an operation only when the incoming proof establishes it. The format suite checks fixed and descriptor-dependent effects, including join mismatches and underflow. [Stack-effect tests](../../tests/bytecode/format.php)
