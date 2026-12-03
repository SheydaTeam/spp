# Build architecture

`Spp\Build\BuildService` is the shared application boundary for PHP consumers, the internal CLI, and CI. The build environment uses 64-bit PHP 8.2–8.5, the locked PHP-Parser dependency, and a trusted signing capability. The independently deployed runtime consumes the signed artifact on 64-bit PHP 8.0–8.5.

1. Validate target, product configuration, and source selection. Read a bounded snapshot when building from a directory.
2. Parse and analyze the selected PHP as one module. Resolve declarations and calls within the selected unit set. Lower the approved subset to validated IR.
3. Generate bytecode and verify the resulting sections. The package builder checks the sections before requesting a signature.
4. Create the canonical SPB header and section digests, sign the Ed25519 message, and verify the complete package with the independent reader.
5. Return the verified bytes and build report. When publishing, stage the package and reopen it with the same reader, write the selected native files and assets, and publish the complete directory with one same-filesystem rename.

Builds in memory have no output filesystem dependency. Product publication uses a trusted Unix release parent that supports hard links, directory locks and atomic rename. Concurrent SPP publishers coordinate the final rename with a directory lock and refuse an existing destination. Failed builds report no artifact and clean up their staging directory during normal process exit. A terminated job can leave a private `.spp-product-*` staging directory for the operator to remove.

The compiler, generator, package builder, and reader remain the implementations behind the application service. The bytecode and raw package tools remain available for inspecting individual stages. [Build API](BUILD-API.md) · [Release signing](../package/SIGNING-WORKFLOW.md)
