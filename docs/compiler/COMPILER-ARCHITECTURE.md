# Compiler architecture

The build-side compiler reads selected PHP files and returns a validated, parser-independent IR program. The code implements the PoC profile described by the Phase 1 proposal. [Phase 1 contract](../architecture/ADR/ADR-011-phase-1-compiler-contract.md)

Install the locked build dependencies from the repository root.

```sh
composer --working-dir=Libs install
php tests/compiler/run.php
php tests/compatibility/native.php
```

The compiler requires 64-bit PHP 8.2+ and uses `nikic/php-parser` 5.10.0 from `Libs/vendor`. Its source-language target is PHP 8.0. The native compatibility fixtures run independently on PHP 8.0–8.5.

```php
require 'Libs/vendor/autoload.php';

$compiler = new Spp\Compiler\Compiler(Spp\Compiler\NativePolicy::wordPressReference());
$program = $compiler->compileFiles(getcwd(), ['packages/test-fixtures/wordpress/LabelFilter.php']);
$json = (new Spp\Compiler\IR\Serializer())->serialize($program);
```

`compileFiles()` reads regular files inside the supplied local root using normalized product-relative paths. `compile()` accepts an array of named `SourceFile` snapshots. Both entry points compile a single linked program and order its modules by bytewise path. The default native policy permits no hooks or public exception messages. The reference policy enables only the documented fixture capabilities and message. [Native capabilities](../architecture/ADR/ADR-005-native-bridge-and-wordpress.md#imports)

| Stage | Responsibility |
| --- | --- |
| Source and parser | Read bounded bytes as data, parse with the explicit PHP 8.0 target, and record token and AST ranges. |
| Syntax preflight | Walk every AST child, check node forms and flags, and collect independent errors before recursive normalization. |
| Normalization | Resolve lexical names with PHP-Parser while preserving the original name and token ranges. |
| Compatibility analysis | Link declarations across files, prove types and initialization through branches, validate call targets and callback shapes, and detect direct protected call cycles. |
| Transformer | Lower checked nodes into typed declarations, expressions, operations, and forward basic blocks. |
| IR validator | Recheck ownership, references, types, flow, and policy from the detached representation. |

Input limits are 64 files, 256 KiB per file, and 1 MiB total. The AST walk caps each file at 50,000 nodes and depth 128. The profile caps class, routine, property, slot, argument, and capture counts. IR validation also bounds expression work. The build returns at most 50 diagnostics per attempt.

[Feature registry](FEATURE-REGISTRY.md) · [AST transformation](AST-TRANSFORMATION.md) · [IR contract](IR-SPEC.md) · [Diagnostics](DIAGNOSTICS.md)
