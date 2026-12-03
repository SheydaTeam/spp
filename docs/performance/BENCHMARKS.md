# Phase 7 benchmarks

Local results use an AMD Ryzen 9 9900X, 64-bit Linux, PHP CLI, OPcache disabled and a 128 MiB PHP memory limit. The 1,113-byte reference source generates a 1,436-byte signed VM fixture. Genuine WordPress 7.1.4 hook and translation functions dispatch six label translations and one inventory refresh action. The benchmark checks equal outputs from the native and protected implementations before timing.

Each row reports median and p95 elapsed milliseconds per operation over 25 samples, after one warmup. Fast operations are batched to reduce timer noise. The cold protected path creates and closes a fresh runtime per operation and uses a new package validation. The PHP process, crypto classes and WordPress core hook code are already loaded, and measured WordPress work excludes HTTP transport and database work.

| Operation | PHP 8.3.6 median / p95 ms | PHP 8.5.13 median / p95 ms |
| --- | ---: | ---: |
| Compile reference source | 0.569 / 0.628 | 0.563 / 0.618 |
| Generate and verify bytecode | 0.230 / 0.307 | 0.219 / 0.230 |
| Build, sign and reverify SPB | 17.689 / 18.171 | 18.899 / 18.992 |
| Inspect canonical header | 0.008 / 0.008 | 0.008 / 0.008 |
| Verify bytecode alone | 0.099 / 0.100 | 0.101 / 0.102 |
| Verify Ed25519 alone | 17.050 / 17.425 | 18.701 / 18.715 |
| Verify complete SPB | 18.061 / 18.218 | 19.035 / 19.179 |
| Load and bind fresh runtime | 17.717 / 17.938 | 18.978 / 19.032 |
| Native hook request with registration | 0.00481 / 0.00505 | 0.00483 / 0.00485 |
| Protected cold hook request with registration | 18.103 / 18.484 | 18.998 / 19.124 |
| Native warm hook request | 0.00350 / 0.00354 | 0.00355 / 0.00357 |
| Protected warm hook request | 0.04106 / 0.04166 | 0.03929 / 0.03948 |

At this fixture size compiler throughput is about 1,760–1,778 modules per second in the reused build process. Peak PHP heap above the baseline was 7,357,824 bytes on PHP 8.3 and 7,436,440 bytes on PHP 8.5 across the combined benchmark. The separate four-instruction VM call averaged 3.01 and 2.94 µs versus about 0.040 µs for native PHP. It measured about 1.33 and 1.36 million instructions per second and roughly 2.13 MB of peak heap above baseline.

Ed25519 dominated cold request time. The warm comparison includes VM calls, typed callback wrappers and WordPress dispatch. No new cache or provider optimization was introduced. These are reference measurements. Production-specific workload thresholds and performance on representative installed products remain open.

```sh
php -d memory_limit=128M tests/performance/run.php /tmp/spp-phase7-fixtures/vm /path/to/wordpress
php -n -d memory_limit=128M tests/runtime/benchmark.php /tmp/spp-phase7-fixtures/vm
```

[Raw sample data](PHASE-7-SAMPLES.json) · [Benchmark runner](../../tests/performance/run.php)
