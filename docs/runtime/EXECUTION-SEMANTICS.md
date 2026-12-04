# Execution semantics

The runtime follows the compiler's tested subset. PHP values are represented directly where their behavior matches the profile. Objects and callbacks have separate VM identities. [Source subset](../architecture/PHP-SUBSET.md) · [Opcode reference](../bytecode/OPCODE-REFERENCE.md)

| Area | Executed behavior |
| --- | --- |
| Literals and locals | Null, booleans, signed 64-bit integers, and byte strings use PHP values. An uninitialized local has no entry. An initialized local may hold null. Each frame owns its locals and stack. |
| Arithmetic and comparison | Addition, subtraction, and multiplication require integers and check the native result is still an integer. Concatenation takes two byte strings and checks the resulting byte length before allocation. Strict identity preserves PHP type distinctions and compares lists recursively in order. |
| Arrays | Lists contain only null, booleans, integers, strings, and closed lists. Construction preserves order and zero-based indexes. Reads use a checked immediate index. |
| Branches | A conditional consumes one boolean. The compiler emits existing instructions to match PHP truthiness for closed condition values. A false value takes the recorded target. Jumps and ordinary successors use decoded instruction boundaries in the current function. |
| Calls and returns | Fixed positional arity. Argument binding follows the caller's recorded weak or strict mode and returns follow the callee's mode. Strict calls require exact types; weak calls use PHP scalar coercion. Instance frames reserve local 0 for the receiver. Closure captures follow parameters. Void calls return null to the caller. The host ABI accepts scalar parameters and returns. Closed lists can pass through internal protected calls. |
| Objects | Class-owned properties use exact symbol IDs and declared types. A constructor can read initialized properties on its own instance. Each successful construction produces a distinct object. Method names use ASCII case folding. |
| Callbacks | A static closure captures its checked string arguments by value. A method callback refers to one receiver and its declared method. The verified import ID determines the hook contract and expected callback shape. |
| Exceptions | A policy-approved literal constructor throw reaches the trusted constructor caller as `InvalidArgumentException`. The failed object is never published. Native exceptions become stable runtime failures. |

Typing mode is recorded in bit 2 of each function descriptor. Protected call arguments use the caller's mode, returns use the callee's mode, and typed-property stores use the enclosing function's mode. Current WordPress imports check and forward exact capability argument types because WordPress leaves those parameters untyped. The explicit host entry API requires exact argument types. Native WordPress callback wrappers receive values already bound by PHP. [Strict typing policy](../STRICT-TYPING-POLICY.md)

Floats, keyed array coercion, object truthiness, loose comparison, recursive protected call graphs, and catch/finally regions remain outside the current profile. The source and invalid signed fixture tests exercise these rejection paths. [Fixture builder](../../tests/runtime/build.php) · [Differential execution tests](../../tests/runtime/execute.php)
