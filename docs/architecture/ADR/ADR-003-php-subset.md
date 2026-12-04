# ADR-003 · Initial PHP subset

**Status** · Proposed

## Context

The first protected WordPress class needs a small, explicit source-language contract and native-equivalent behavior.

## Problem

Parser support exceeds VM semantics. Silent omission, loose coercion, and unsupported PHP object behavior can change a product's behavior.

## Available options

Accept a broad parsed subset and fill semantics gradually, start with a narrow analyzed profile, or require a separate product DSL.

## Recommended decision

Use the narrow, strict PHP profile below. Statically validate types, name resolution, control flow, callback shape, and constructor effects.

## Advantages

Each enabled construct can be traced to its lowering and differential tests. The PoC stays close to ordinary WordPress code.

## Disadvantages

Products may need a native integration class or a smaller protected module. Some safe programs will be rejected when the analyzer cannot prove the required facts.

## Security implications

Reject unsupported syntax and ambiguous calls at compile time, including unused declarations. Keep native effects behind imports.

## Performance implications

Forward-only control flow and explicit types simplify verifier work. Analysis and verification still need independent bounds.

## Compatibility implications

Use PHP 8.0 source semantics and test both successful and rejected cases against the PHP minor matrix. State any host-width limit separately.

## Consequences

Every profile expansion needs documented semantics, lowering, verifier behavior, and tests. The detailed classifications are in the [PHP subset](../PHP-SUBSET.md).

## Source contract

The build tool uses a pinned `nikic/php-parser` release and its PHP 8.0 parser target and name resolver. Source is parsed as PHP, then checked independently against this profile. A feature registry records supported, limited support, unsupported, and deferred states according to the detailed subset. Outside the explicit grammar below, compilation fails with a stable diagnostic, file, line, and reason. The compiler checks all declarations and all source branches, including unreachable code. Diagnostic details stay in the build environment. [PHP subset](../PHP-SUBSET.md)

| Construct | First profile |
| --- | --- |
| Source files | A standard PHP opening tag, an optional leading `declare(strict_types=0)` or `declare(strict_types=1)`, one named namespace, ordinary class/function aliases, and unconditional function and final class declarations. Declarations from all selected files are linked before lowering. The conventional `if (!defined('ABSPATH')) exit;` guard is recognized at file scope or directly inside the namespace block, kept as native bootstrap glue, and adds no IR operation. No other executable top-level statements. |
| Names | Resolve explicit function/class names at build time. Native function references must be fully qualified or use an explicit `use function` alias. Protected calls can use a resolved fully qualified name or an unqualified name that resolves to a known local declaration. Preserve PHP's case-insensitive class, function, and method lookup and case-sensitive property and local names. Restrict declared identifiers to ASCII PHP identifiers for this profile. |
| Values | `null`, booleans, signed 64-bit integers, byte strings, and arrays formed by unkeyed list literals. List element reads with a statically known, present integer index have native PHP value semantics. Closed arrays contain only nulls, booleans, integers, strings, and closed arrays. PHP class and closure values have explicit VM identities and are opaque outside permitted call sites. |
| Expressions | Literals, local reads, calls with positional arguments, list literals and reads, `===`, string `.` with two string operands, and integer `+`, `-`, `*` when bounded integer operands and a 64-bit result can be proven at build time. Unary negation is limited to integer literals whose positive operand parses as an integer. Assignments are allowed as standalone statements. |
| Control flow | Statement blocks, `if`/`else` with a proven boolean condition, expression statements, and `return`. Return values obey the declared type. Reject recursion and loops in the first source profile. The runtime also enforces depth and step limits. |
| Functions and methods | Required parameters typed `string`, `int`, `bool`, or `array`, in a fixed order. The same return types plus `void` are accepted. Arrays entering protected calls must meet the closed-value contract. Calls use declared arity. Argument and return binding follows the caller and callee typing modes, so weak sources may coerce supported scalars while strict sources require exact types. No argument introspection. |
| Classes | Final classes, public instance methods, a public `__construct` without a return type annotation, and private properties typed `string` or `\Closure` without declaration defaults. Constructors initialize all properties on every successful path and have no native or protected calls. A property can be read only after initialization and only within its declaring class. Protected objects are instantiated and invoked through statically bound methods or through explicitly configured trusted host entries. |
| Callbacks | Literal `[$this, 'methodName']` for a permitted public method, or a static closure with an explicit by-value `use` list of initialized string locals. Captures are copied when the closure is created. Permitted signatures and usage are in [ADR 005](ADR-005-native-bridge-and-wordpress.md#wordpress-callbacks). |
| Exceptions | The constructor may explicitly `throw new \InvalidArgumentException('literal message')`. The product policy approves that literal as a public error message. A throw-enabled constructor is entered only from the trusted host boundary. On this path, the runtime exports the same exception type and approved message and publishes no partial instance. |

The 2026-12-04 [strict typing policy](../../STRICT-TYPING-POLICY.md) amends the call-boundary rule in this table: `declare(strict_types=1)` is optional, and each source unit's typing mode plus each call site's effective mode is preserved across files, VM calls, and Native Bridge calls. Weak sources use PHP scalar coercion; strict sources keep exact types.

The compiler also lowers conditional evaluation on closed values to the existing boolean branch instructions. PHP treats `null`, `false`, zero integers, the empty string, the exact string `"0"`, and empty lists as false. Short-circuit operators evaluate and convert the right operand only when needed. Shorthand ternary evaluates its condition once and preserves its value when truthy. Both ternary arms must join to the same closed type. [Differential tests](../../../tests/runtime/execute.php)

The analyzer checks definite assignment, return coverage, types and statically bound call targets before lowering. Reject a construct when PHP permits evaluation-order-dependent side effects that the compiler cannot order equivalently, including mutations in value operands and arguments. Standalone assignment evaluates the right side once before the store. A call evaluates each accepted, side-effect-free argument once in source order. The internal object representation preserves instance identity for direct dispatch and callback registration. VM objects are exposed to trusted bootstrap code only as opaque handles associated with their originating runtime and package. The initial profile supports products whose protected classes are internal to the bootstrap and callback path.

Initial exclusions include top-level side effects, executable includes, generators, references and aliasing, dynamic calls and members, instance inheritance, interfaces, traits, user constants, floats and implicit numeric conversions, keyed or mutating array operations, optional or variadic parameters, argument unpacking, named arguments, anonymous classes, arrow functions, attributes, enums, non-constructor magic methods, and `try`/`catch`/`finally`. User-written `eval`, runtime code generation, unrestricted reflection, serialization of VM values, and arbitrary native object access are outside this profile. The verifier independently enforces the relevant bytecode rules. Runtime checks cover data-dependent value limits and host inputs.

This profile expands only when a feature has a documented semantic contract, fixture, and matrix results. The [first WordPress fixture](../../../packages/test-fixtures/wordpress/LabelFilter.php) exercises the class, branch, strict string concatenation, constructor exception, both callback forms, and static native imports.
