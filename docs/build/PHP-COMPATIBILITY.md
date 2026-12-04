# Phase 6 protected artifact PHP compatibility

**Status · READY.** The complete compatibility matrix passed locally using the same runner configured for GitHub Actions. These results cover the protected-artifact revision at commit `203706b6fd7ee7784356de38dc18124fb176f78e` and the updated test runner. Hosted execution results remain unverified. [Full logs](PHP-COMPATIBILITY-RESULTS.txt) · [Workflow](../../.github/workflows/protected-artifacts.yml)

| PHP version tested | Compiler and Build API | Shipped bootstrap and runtime lint | Verified SPB load and execution |
| --- | --- | --- | --- |
| 8.0.30 | Outside build support | Pass | Pass |
| 8.1.34 | Outside build support | Pass | Pass |
| 8.2.36 | Pass | Pass | Pass |
| 8.3.6 | Pass | Pass | Pass |
| 8.4.28 | Pass | Pass | Pass |
| 8.5.13 | Pass | Pass | Pass |

## Requirements

- Build with 64-bit PHP 8.2–8.5, the Composer lockfile in `Libs`, PHP-Parser 5.10.0 and its platform requirements, and the native Sodium release signer for this workflow. The Build API uses readonly value objects and Composer is build-side only.
- Deploy the generated PHP and SPB pairs and the complete bundled runtime on 64-bit PHP 8.0–8.5. The generated entry and bundled files were parsed by PHP 8.0 itself. Customer runtime uses the PHP core filesystem and stream APIs, integer and byte-string operations, PCRE and Hash, PHP 8.0 string predicates, and `WeakMap` and `WeakReference`. The bundled pure-PHP Ed25519 verifier supplies signature verification. Its guarded mbstring path is optional.
- The customer deployment requires neither shell access nor Composer, FFI or native cryptographic verification. The test runner uses Bash and GNU checksum utilities in the test environment. Customer execution happens through PHP and the bundled runtime.
- PHP 8.0 and 8.1 can consume protected artifacts. Compiling or signing using the Phase 6 build application requires PHP 8.2 or later. The test covers the exact patch releases above, Linux x86-64 CLI, and the approved artifact profile. Installed WordPress product qualification is a separate milestone.

## Verification method

Every build job runs the compiler, bytecode, package builder, linked Build API and independent protected-artifact tests. The independent suite checks source selection, exports, WordPress header generation, one shared runtime per product, caller ordering, deterministic signing and reports, invalid paths, cross-file references, duplicate symbols, case collisions and verification of generated sets. The build scans the deployment fixtures for private signing material.

All four builds produced identical relative file lists, file hashes, and file bytes for the 169-file deployment fixture. The canonical SHA-256 inventory digest was `d1fe73203dffc8e9a2d54612c7da6908538d9a419b78c53a0d3d6d571ade168a`. The 8.5 build supplies the same deployment bytes and regression fixtures to all six runtime jobs. Each job checks the inventory before and after running the artifact tests. The broader regression fixture uses separate authenticated test packages and can carry fresh test metadata.

Each runtime job lints shipped PHP, including the generated bootstraps, product loader and vendored verifier. It runs native PHP differential tests, bytecode and wire-format validation, the package reader, all VM opcodes, controlled native bridge callbacks, and an isolated test with the bundled provider absent. It loads actual generated bootstraps and signed SPBs to test exports, repeated loads, independent modules, exceptions and failure codes. Format, digest, signature and compatibility errors fail before protected execution. The test process starts with `-n`, disables available native Sodium/OpenSSL verification functions and FFI, and asserts that the deployed consumer has no Composer loader. Each version passed 1,424 malformed or tampered SPB cases plus targeted checks.

The four interpreters added for this run came from the configured APT source, with package digests verified against the installed package index. They were extracted into private temporary storage. The original system PHP installations provided 8.3.6 and 8.5.13.

## Reproduce locally

Use the matching PHP executable for each invocation. The build fixture destination must be new.

```sh
composer --working-dir=Libs install --no-interaction --prefer-dist --no-progress
evidence=$(mktemp -d)
for version in 8.2 8.3 8.4 8.5; do
    SPP_TEST_PHP="php$version" bash tests/artifacts/matrix.sh build "$evidence/php$version"
done

for version in 8.2 8.3 8.4; do
    diff -u "$evidence/php8.5/DEPLOYMENT-SHA256SUMS" "$evidence/php$version/DEPLOYMENT-SHA256SUMS"
    diff -qr "$evidence/php8.5/deployment" "$evidence/php$version/deployment"
done

for version in 8.0 8.1 8.2 8.3 8.4 8.5; do
    SPP_TEST_PHP="php$version" bash tests/artifacts/matrix.sh runtime "$evidence/php8.5"
done
```

Run the runtime loop sequentially or give each process its own copy. The rejection tests replace and restore disposable fixture files.

## Workflow findings

The previous workflow ran artifact-specific runtime tests and published the PHP 8.5 artifact. The updated workflow also runs the full runtime regression suite and has a separate four-version deployment comparison job. Each build installs locked dependencies. Missing inventories, differing deployment files and failed tests cause a job failure. The shared runner passed locally with every required interpreter. No PHP language, API or runtime compatibility defect was found. No product code changes were needed.

The GitHub Actions API returned HTTP 404 for the pushed revision. The hosted result remains unavailable, and the revised workflow has not been executed remotely. Phase 6 readiness is based on actual execution of all required jobs through the shared local runner. [Implementation status](../IMPLEMENTATION-STATUS.md)
