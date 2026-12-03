# ADR 009 · Runtime packaging, loading, and autoloading

**Status** · Proposed

## Context

Protected products carry a self-contained PHP runtime, the shared format code, bundled verifier, and the public verification configuration beside their packages.

## Problem

Relying on host Composer or native libraries restricts deployment. Unscoped copies of the same library can collide when WordPress loads several protected products together.

## Available options

- Use a host-wide runtime or require a shared WordPress plugin with its own version negotiation.
- Ship isolated product bundles with a fixed local autoload map.
- Include a fixed ordered set of files from a private scoped namespace without autoloading.

## Recommended decision

Use a build-time file allowlist and a deterministic local bootstrap. Load owned components and the reviewed verifier through fixed relative paths or a fixed scoped class map. Scope bundled symbols to the product and runtime ABI major so two products can coexist. PHP that represents the product's ordinary native bootstrap and framework integration remains native. Protected instructions execute only in the VM. Load a configured local SPB as a bounded snapshot, and authenticate that snapshot with the product's public keyring. Prevent same-product module mixups by pinning an expected artifact digest or signed UUID in trusted configuration when a release entry expects a particular artifact. [Runtime loading](ADR-006-compatibility-and-acceptance.md#runtime-loading)

## Advantages

The product can be installed through usual WordPress deployment with its own PHP code and SPB. Declared runtime namespaces and paths make loading predictable.

## Disadvantages

Several products can ship duplicate verifier and format code. Prefixing a dependency requires checking how it uses dynamic symbols and initialization.

## Security implications

Keep package paths and verification configuration under trusted deployment control. Reject unexpected symlinks and traversal according to the loader contract. Admit only intended files into archives. Exclude protected source, compiler tooling, private diagnostics, and signing keys.

## Performance implications

Deterministic local loading eliminates a customer-side dependency discovery step. Measure cold bootstrap and repeated loads with two independently bundled products enabled.

## Compatibility implications

The loader, shared code, generated class map if used, and the bundled provider must parse on PHP 8.0. Run mixed-product load order tests and native framework lifecycle tests. Standard PHP-only deployment and the six-version runtime suite remain mandatory.

## Consequences

Packaging follows the implementation plan. Finalize the concrete namespace, class map, expected artifact binding, and provider isolation before freezing the distribution ABI. [Test strategy](../TEST-STRATEGY.md)
