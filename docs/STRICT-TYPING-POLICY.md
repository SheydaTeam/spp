# SPP — Strict Typing Requirement Removal

## Decision

`declare(strict_types=1)` is not mandatory in SPP source files. A file without the declaration is valid input and has PHP's default weak scalar typing semantics.

## Required implementation behavior

1. Never inject or require `declare(strict_types=1)`.
2. Preserve each source unit's typing mode.
3. Preserve the effective caller/call-site mode for scalar-typed calls, including cross-file and Native Bridge calls.
4. Do not let the Runtime or Bootstrap's own declaration alter protected-code semantics.
5. Reject only genuinely unsupported typing cases with a dedicated diagnostic.
6. Absence of the declaration must never produce `SPP_C_DECLARATION`.

## Required regression coverage

- Weak caller → weak callee.
- Weak caller → strict callee.
- Strict caller → weak callee.
- Strict caller → strict callee.
- Cross-file calls in both directions.
- VM → native PHP calls and callbacks.
- Scalar parameter and return types, including coercible and non-coercible values.
- Differential comparison with native PHP on PHP 8.0, 8.1, 8.2, 8.3, 8.4, and 8.5.

## Phase gates

- Phase 1: parse and classify the declaration as optional; define and test semantics.
- Phase 2: carry typing mode in IR and call-site metadata.
- Phase 3: encode the metadata unambiguously in SPB.
- Phase 4: implement VM call semantics.
- Phase 5: implement Native Bridge and callback semantics.
- Phase 6: ensure generated Bootstrap/artifacts do not alter typing behavior.
- Phase 7: run full differential and compatibility tests.
- Phase 8: Web Build API must accept ordinary PHP files without `strict_types` and report only genuine unsupported constructs.

Do not mark a phase complete based solely on removing a validation check. Semantic parity with native PHP is required.
