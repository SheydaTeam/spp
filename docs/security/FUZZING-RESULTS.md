# Phase 7 input robustness results

The deterministic corpus combines generated source and codec contract checks with existing format, bytecode, package and VM suites. Each run uses fixed bounded local fixtures. Release scripts verify the fixture digests, set a 128 MiB limit for the runtime checks, and run hosted matrix jobs with a ten-minute timeout.

| Suite | Observed result on PHP 8.3.6 and 8.5.13 |
| --- | --- |
| Source compiler | 128 generated supported PHP units and 128 incomplete variants handled with stable compilation outcomes. |
| Wire primitives | 192 unsigned integer round trips across the three field widths, with a checked short read for each. |
| Module decoding and verification | 405 strict prefixes of valid bytecode sections rejected. Existing tests cover all 24 opcode codecs, record bounds, indexes, branches, reserved exception structures, import policy, stack and verifier work limits. |
| Package reader | 1,424 malformed, truncated or altered cases per version, plus targeted format, compatibility, digest, signature and key cases. The reader passes RFC 8032 and the binary golden artifact with native verification functions disabled. |
| Runtime, build and WordPress | Existing suites check symlink and path handling, malformed configuration, VM limits and recursion, native re-entry and callback registration and removal. Missing-provider checks require a closed failure with no protected hooks installed. |

No unexpected parser, codec, reader or verifier outcomes were observed in the recorded runs. Generated coverage is bounded and deterministic. It covers specified input contracts and the checked-in fixtures. Hosted coverage on the four unavailable runtimes is pending.

```sh
bash tests/release/prepare.sh /tmp/spp-phase7-fixtures
bash tests/release/run.sh /tmp/spp-phase7-fixtures /path/to/wordpress
```

Keep failing corpus inputs in private test storage until triage is complete. Record the failing case identifier, PHP version, expected code and smallest safe test fixture that preserves the checked contract. [Release workflow](../../.github/workflows/release.yml) · [Generated contract cases](../../tests/fuzz/contracts.php)
