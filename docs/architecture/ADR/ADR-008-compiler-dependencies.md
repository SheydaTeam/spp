# ADR 008 · Compiler dependencies and source analysis

**Status** · Proposed

## Context

The compiler processes selected PHP sources offline. The customer runtime has its own PHP 8.0 baseline and ships independently.

## Problem

Lexing alone cannot resolve PHP declarations, distinguish syntax from semantic support, or provide sufficient diagnostics. An uncontrolled parser upgrade can change the AST for the same source.

## Available options

- Use a maintained PHP parser with a locked toolchain and an independent allowlist.
- Use PHP's tokenizer or a PHP extension and implement the syntax tree and analysis around it.
- Adopt a language or framework that introduces another build toolchain and runtime boundary.

## Recommended decision

Use Composer on the build side to lock `nikic/php-parser` and build-only tooling. Choose a reviewed PHP-Parser 5.x release and declare PHP 8.2+ for the compiler. Select an explicit PHP 8.0 parser target and use its name resolver. An independent feature registry decides what compiles. Keep parser objects in source analysis and pass parser-independent data to the IR transformer. Pin the build PHP and parser version in CI and record both in build provenance. [PHP subset](../PHP-SUBSET.md)

## Advantages

A maintained grammar and source positions support actionable diagnostics. The feature registry, structural verifier, and tests establish a contract independent of parser recognition.

## Disadvantages

A proposed dependency update needs lockfile review and semantic fixture comparison. The compiler requires a separate build environment.

## Security implications

Analyze source as data. Bound source file count, bytes, and analyzer work. Inspect every accepted node and reject all unspecified behavior. Review dependency advisories and license notices when pinning releases.

## Performance implications

AST construction and analysis happen at build time. Bound input work before large AST allocation and keep analysis within the selected module.

## Compatibility implications

Parser support for newer syntax grants no runtime compatibility. Check the exact syntax and semantics against the PHP 8.0 target and the native differential suite.

## Consequences

Phase 1 creates the compiler manifest and lockfile and records the exact parser release. Runtime packaging excludes compiler and development dependencies. [Component boundaries](ADR-007-component-boundaries.md)
