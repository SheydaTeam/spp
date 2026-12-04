# Feature registry

The registry maps stable feature IDs to their status, PHP-Parser forms, semantic constraints, PHP version notes, implementation dependencies, and test references. The syntax preflight uses it for every visited node. Semantic checks use the same feature IDs for diagnostics. Unrecognized syntax maps to `outside-profile`. [Registry source](../../packages/compiler/src/Analysis/FeatureRegistry.php)

| Status | Implemented behavior |
| --- | --- |
| Supported | `literal.keyword` admits the PHP built-ins `true`, `false`, and `null`. |
| Limited | Files use one named namespace with ordinary class and function imports and may start with `declare(strict_types=0)` or `declare(strict_types=1)`. The source unit's typing mode is recorded in IR and the package: weak sources use PHP scalar coercion at calls, returns, and typed-property stores, while strict sources require exact types. Linked declarations can span namespaces and files. [Strict typing policy](../STRICT-TYPING-POLICY.md) |
| Limited | Named functions and public instance methods have required positional parameters and supported return types. Protected dispatch requires a provable target and matching arity and types. |
| Limited | Selected concrete classes have explicit constructors and private string or closure properties. Access must match the lexical owner and receiver. Constructors initialize all properties on every normal exit and allow local work and static capture, with separately checked literal throws. Public integer and string class constants and resolved `::class` references lower to literals. |
| Limited | String and integer literals, initialized locals, standalone stores, strict identity, string concatenation, and provably non-overflowing integer arithmetic. |
| Limited | Unkeyed closed lists of at most 256 elements and nesting depth 8. Offsets require proof of a present, exact integer index. Internal array parameters and results obey the closed-value contract. |
| Limited | `if`/`elseif`/`else`, `!`, short-circuit logical operators, and ternary conditions apply PHP truthiness to closed value types. Ternary arms must have the same closed type. Ordinary statement blocks, typed returns, and static closures with explicit by-value captures of initialized strings are supported. |
| Limited | Explicit native imports in the configured WordPress policy. Callback arguments use literal method identity or an approved closure signature. The exception policy admits an approved literal `InvalidArgumentException` in a constructor. |
| Deferred | Interfaces, traits, inheritance, static members, magic methods other than constructors, composite types, user constants, other scalar forms, loops, switch/match, arrow functions, exception regions, generators, enums, attributes, and anonymous classes. |
| Unsupported | References, dynamic names or calls, arbitrary properties, reflection, source execution, and unmapped syntax. |

Calls and allocations with observable effects are rejected in operand positions where evaluation order cannot be preserved. Pass their results through separately initialized locals when the type rules permit it. Methods and properties require local receivers. Closure values stay in a declared callback property or an approved hook argument. Callback spelling and accepted argument counts are checked.

Flow analysis preserves only facts established on all incoming paths. It can reject ordinary PHP programs with inconsistent or unproven types, list bounds, or integer ranges. List shapes from an externally unconstrained array parameter are unknown. The all-node syntax walk checks unused declarations and dead branches, and the semantic walk rejects statements after a terminating path.

The parser can structurally parse newer PHP and files with multiple namespace blocks. Acceptance is governed by the PHP 8.0 policy and the registry, including a check for explicit `0o` octal tokens introduced in PHP 8.1. [Subset contract](../architecture/PHP-SUBSET.md) · [Compiler checks](../../tests/compiler/run.php)
