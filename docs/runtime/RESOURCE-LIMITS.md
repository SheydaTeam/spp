# Runtime resource limits

SPB structural and static verification limits apply before dispatch. Trusted configuration may lower the package reader's byte caps and the execution limits in `ExecutionLimits`. Named execution caps accept positive integers up to their defaults. [SPB caps](../package/SPB-FORMAT.md) · [Static verifier caps](../bytecode/VERIFIER.md)

| Cap | Default and accounting |
| --- | --- |
| Root work | 100,000 units. Each dispatched instruction consumes one. Nested list validation and comparisons also consume units per visited value. A synchronous re-entry uses the current root's budget. |
| Active protected frames | 32, including synchronous callback re-entry. Static call cycles are rejected during bytecode verification. |
| Frame | Up to 256 operand slots, 64 locals, 16 arguments, 16 captures. The operand cap may be lowered per runtime. |
| String and list values | 16 KiB per string, 256 slots per closed list, and eight levels of list nesting. |
| Managed allocations | 4,096 object, closure, callback or list creations per root. |
| Logical value storage | 2 MiB per root. Charge new string bytes and eight logical bytes per created list slot before allocation. |
| Request state | 16 modules, 32,768 retained instructions in total, 4 MiB retained constant string bytes, 256 live objects, and 256 live callback tokens. |

A checked limit failure stops execution with `SPP_LIMIT`. The current root remains exhausted if a dispatcher catches and suppresses the exception. A subsequent root starts with fresh counters. Weak handle registries release unreachable objects and tokens. `close()` releases request-owned references.

The limits cover protected execution and retained runtime data. Native PHP calls and the enclosing process have their own resource use. Logical storage counts differ from PHP allocator memory measurements. [Execution budgets](../../packages/runtime/src/ExecutionLimits.php) · [Limit tests](../../tests/runtime/execute.php)

## Local performance baseline

The benchmark called the native and protected versions of the same four-instruction binary string concatenation fixture. It used PHP 8.5.13 CLI with `-n` on an AMD Ryzen 9 9900X. Each cold measurement used a fresh request runtime in one PHP process. The separate load and cold-call sample sets include package verification. Warm calls reused an already verified module.

| Measurement | Local result |
| --- | --- |
| Verified package load, 30 samples | 18.13 ms median, 18.84 ms p95 |
| Cold call including load, 30 samples | 17.10 ms median, 18.37 ms p95 |
| Warm protected call, 20,000 samples | 2.99 µs mean |
| Native PHP call, 20,000 samples | 0.043 µs mean |
| Warm instruction throughput | 1.34 million instructions per second |
| Peak PHP heap above starting usage | 2,126,384 bytes, including provider initialization and the benchmark harness |

The warm call was about 70 times the native call for this small fixture. These measurements describe this CLI workload. [Benchmark command](VM-ARCHITECTURE.md) · [Benchmark runner](../../tests/runtime/benchmark.php)
