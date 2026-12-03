# Build diagnostics

The compiler throws a `CompilationException` with an ordered non-empty list of `Diagnostic` records. Each record includes a code, error severity, message, source range, stable feature ID, explanation, and optional correction. Consuming tools should render these fields from the exception. Internal failures are reported as a stable diagnostic without stack details.

| Code | Meaning |
| --- | --- |
| `SPP_C_SOURCE` | Invalid source selection, unreadable file, or unsupported build host. |
| `SPP_C_LIMIT` | Source, AST, or declaration budget exceeded. |
| `SPP_C_SYNTAX` | PHP-Parser rejected the syntax. |
| `SPP_C_UNSUPPORTED_SYNTAX` | The parser recognized a construct or node form outside the profile. |
| `SPP_C_UNSUPPORTED_SEMANTICS` | A supported form lacks a required proof or uses a disallowed policy capability. |
| `SPP_C_DECLARATION` | Invalid or conflicting namespace, alias, type, or declaration metadata. |
| `SPP_C_IR` | The detached IR violated a structural or semantic invariant. |
| `SPP_C_BYTECODE` | Bytecode generation or static verification failed after IR validation. |
| `SPP_C_INTERNAL` | An unexpected compiler invariant failed. |

The syntax pass reports faults across branches and files up to the diagnostic cap. It stops before semantic linking when any selected input fails syntax checks. The semantic pass can collect independent declaration or routine failures. Each dependent proof stops at its first unsafe result. Ranges use one-based lines and byte columns with an exclusive end. Issues with no trustworthy position carry a file-only range. [Diagnostic types](../../packages/compiler/src/Diagnostics.php)
