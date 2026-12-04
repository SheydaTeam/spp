# AST transformation

Lexical normalization retains the spelling and parser range of every name. The analyzer indexes all selected class and function declarations before validating routine bodies. It resolves aliases via PHP-Parser and binds references to canonical declared symbols or enabled native capabilities. Unqualified function calls bind to a selected function in that namespace when one exists. Unresolved runtime fallback causes a diagnostic.

| Accepted AST form | Lowered representation |
| --- | --- |
| Named namespace and ordinary imports | Module and ordered import declarations. |
| Free function, final class, constructor, public method, private property | Typed declarations with explicit names, kinds, owners and source ranges. |
| Literal and integer literal negation | Typed literal retaining the original byte span. |
| Variable and standalone assignment | Slot read, local store, or private property store. The right-hand side is evaluated once. |
| Strict identity, concatenation, bounded integer arithmetic | Binary expression with left and right children in AST order. |
| Unkeyed array and dimension read | Ordered list or list read with evaluated offset and its proven exact index. |
| Direct function and method call, protected construction | Symbolic call or object creation with ordered arguments and receiver where applicable. |
| Approved hook call and callback argument | Fixed native capability, with a method callback or closure operation/value where required by the signature. |
| Static closure with by-value captures | Nested routine and closure creation with ordered initialized string reads. |
| Conditional and blocks | Forward branch blocks for each `if`/`elseif` condition, jumps, and a continuation block when control can reach it. |
| Return and approved constructor throw | Explicit terminators. An allowed void fallthrough becomes a bare return. |
| Optional strict-types directive and empty statements | Validated file metadata and empty statements with no executable operation. The directive selects the unit's recorded weak or strict typing mode; weak units lower PHP-compatible coercible boundaries while strict units lower exact-type boundaries. |

The transformer uses the checked AST and its semantic facts. It preserves source ranges, expression nesting, argument and capture order, and the declared spelling of class, function, method, and property symbols. A missing transformer is an internal invariant failure. The compiler returns no partial IR on error. [Transformer](../../packages/compiler/src/Analysis/Transformer.php)
