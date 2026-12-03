# Runtime diagnostics and errors

Returned package errors preserve the checked code from the reader. The runtime maps them to `RuntimeError` and public fixed messages. Its structured details may include the trusted product and runtime versions, plus authenticated UUID, build ID and an artifact digest once available. A verified instruction's function index and relative offset are included only for configured modules that opt in. Product support can resolve the coordinate against private source maps for the matching artifact. [Package validation errors](../package/VALIDATION-ERRORS.md) · [Compiler source maps](../bytecode/OPERAND-ENCODING.md)

| Execution code | Meaning |
| --- | --- |
| `SPP_ENTRY` | The requested export, runtime state, or request handle is unavailable. |
| `SPP_TYPE` | A protected value or argument violates the type contract. |
| `SPP_BYTECODE` | Static validation failed or a runtime invariant such as a local, stack, or branch check failed. |
| `SPP_ARITHMETIC` | A defensive checked integer operation exceeds the signed range. |
| `SPP_NATIVE_UNAVAILABLE` | The trusted dispatcher cannot bind a required capability. |
| `SPP_NATIVE_FAILURE` | An unexpected native error or native return contract failure occurred. |
| `SPP_LIMIT` | A checked package or execution resource cap was exceeded. |
| `SPP_INTERNAL` | An unexpected internal error interrupted execution. |

An explicitly approved constructor message is delivered through PHP's `InvalidArgumentException` type. Every other exception exposed by the native boundary gets a stable public runtime error. Protected code never receives a partially initialized instance. Normal diagnostic records omit source text, local paths, native exception messages, payloads, and arguments. PHP's own exception display, stack trace configuration, and fatal termination belong to the host process. [Runtime error type](../../packages/runtime/src/RuntimeError.php)
