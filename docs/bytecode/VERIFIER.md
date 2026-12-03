# Static bytecode verifier and inspection

`Spp\Format\Verifier::verify()` takes the raw section bytes and a trusted import policy. It decodes and bounds every table before indexing it, checks descriptor kinds and uniqueness, checks class and routine ownership, then decodes every function before analyzing any instruction flow. Descriptor offsets must cover the code exactly. Unknown sections, including the reserved exception region section, are rejected.

The verifier follows forward byte offsets. Each successor must be a real instruction boundary in the same function. At each join it combines typed facts for the stack, locals, closed lists, initialized properties, and declared callback shapes. It checks argument and result types, private receiver ownership, array indexes, signed arithmetic bounds, constructor exits, native policy, and protected call cycles. It also checks unused routines and rejects dead instructions. Eligible constructors can terminate with the approved literal throw instruction. The profile has no catch or finally regions.

Limits include 4,096 constants and symbols, 512 functions, 128 classes, 32 imports, 4,096 instructions per function, and 32,768 per module. Frames have at most 64 locals and 256 stack slots. Verification is metered against a one-million-unit budget. The shared verifier runs with the local format autoloader on PHP 8.0+ and depends only on PHP. [Verifier implementation](../../packages/format/src/Verifier.php) · [Approved limits](../architecture/ADR/ADR-004-bytecode-and-validation.md#verifier-and-budgets)

The generator independently validates the IR and verifies the emitted bytes before returning them. The disassembler also re-verifies its input. A verification failure identifies the function and instruction offset where available. The compiler associates the offset with the private source range from emission.

```sh
composer --working-dir=Libs install
tools/spp-bytecode --wordpress-reference build /tmp/spp-reference . packages/test-fixtures/wordpress/LabelFilter.php
tools/spp-bytecode --wordpress-reference disassemble /tmp/spp-reference
```

Use a new output directory. The disassembly displays version, section sizes, pools, descriptors, offsets, branch destinations, symbolic operands, and optional source ranges. Keep the artifact directory and listing in build storage.

```sh
php tests/bytecode/compiler.php
php tests/bytecode/format.php /tmp/spp-reference
```

CI builds the fixtures on PHP 8.5 and verifies those same raw section files on all six PHP minors. The compiler and golden disassembly tests run on PHP 8.2–8.5. The test workflow uploads the raw section files. [Bytecode workflow](../../.github/workflows/bytecode.yml)

The format suite accepts programs at the local-slot, operand-stack, per-function instruction, and per-module instruction caps. It rejects one unit over each cap and separately checks exhaustion of the verification work budget while instruction and stack use are within bounds. [Verifier limit tests](../../tests/bytecode/format.php)
