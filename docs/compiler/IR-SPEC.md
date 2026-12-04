# Phase 1 IR

A `Program` contains an ordered list of `Module` nodes. Each module owns one source namespace and contains lexical imports and its selected declarations. Every source node has a `SourceRange` with the product-relative file, a zero-based half-open byte range, and one-based lines and byte columns when available. Program order is bytewise by path. Declarations, parameters, captures, and operands preserve source order. The representation uses readonly classes, typed fields, backed enums, and ordered child lists. [Node model](../../packages/compiler/src/IR/Nodes.php)

| Node family | Fields and invariants |
| --- | --- |
| Module and import | A module stores its namespace, import list, and function and class declarations. An import stores its class/function kind, alias, and canonical target spelling. |
| Class and property | A class has its canonical symbol, private properties, and public instance routines including one constructor. A property has its exact spelling, declared type, and a callback shape when typed `Closure`. Every IR class is final. |
| Routine and parameter | A routine stores its symbol, kind, optional declaring class, typed parameters and captures, return type, local slot names, blocks, and directly nested closures. Parameters and captures own their source ranges. Receiver slot 0 comes first on instance routines, followed by parameters, captures, and then locals in discovery order. Member symbols use `Class::member`. Closure symbols append `#` and a zero-based ordinal to their enclosing routine. |
| Block | A block has a local integer ID, ordered operations, and a single terminator. ID 0 is the entry. Edges name existing blocks later in emission order. |
| Operations | `StoreLocal` carries a writable slot and a value. `StoreProperty` carries a declared property target and a value. `Discard` evaluates and discards an expression. |
| Terminators | `Branch` has a closed condition expression and two successor IDs. The emitter lowers the condition to a boolean before branching. `Jump` has one successor. `ReturnValue` carries a typed value or a bare return. `ThrowInvalidArgument` carries the configured literal message. |
| Values and computation | `Literal` stores a tagged scalar or null. `LocalRead` names an initialized slot and its proven type. `Binary` stores an operator and ordered operands. `ListValue` stores ordered closed values. `ListRead` stores the receiver list, its offset expression, and the proven immediate integer index. |
| Calls and members | Function and method calls carry a resolved symbolic target and ordered arguments. A method call includes its receiver. A native call carries a fixed capability. Object creation names a selected class with a callable constructor. A property access carries receiver, owner, and exact property name. |
| Callback values | `ClosureCreate` names the nested routine and ordered reads of capture slots. `MethodCallback` names the exact public method and current receiver. |

`bool`, `int`, `string`, closed `array`, and `null` are value kinds. `void` denotes a return declaration and produces `null` at the call site. Instance, closure, and method callback values are statically constrained handles. Local slots may be reused for different types where the individual reads and control-flow joins prove the correct type. Constructors and the two closure signatures have specialized rules.

The validator independently indexes declarations, checks forward block structure, recomputes facts at every join, checks slot initialization and type proofs, and verifies call targets, owner/receiver relationships, constructor exits, callback captures, and native policies. Hand-built IR is subject to the same validation. [IR validator](../../packages/compiler/src/IR/Validator.php)

`Serializer::serialize()` writes deterministic JSON for validated IR. The root has version `1`, each source node has a class-based `node` tag, and byte strings in literals use a `base64` field. This is a build-side inspection format. SPB encoding is specified separately. [Bytecode specification](../BYTECODE-SPEC.md)
