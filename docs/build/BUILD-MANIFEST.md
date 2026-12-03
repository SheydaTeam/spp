# Build manifest v1

Successful builds return this report through PHP and the CLI JSON result. The report is release metadata. The authenticated SPB fields are covered by the signed container, and release tooling should store the report in trusted build storage. The product directory omits this report.

| Field | Meaning |
| --- | --- |
| `schemaVersion`, `format`, `compilerVersion` | Manifest schema 1, SPB wire target, and SPP compiler version. |
| `productId`, `packageUuid`, `buildId`, `keyId` | Identifiers read back from the authenticated package. |
| `moduleId` | Module name from trusted build configuration. |
| `php`, `runtime` | Minimum and maximum versions from signed metadata. |
| `artifact` | Release-relative SPB path, byte size and lowercase SHA-256. |
| `sections` | Verified section names mapped to byte sizes. |
| `sourceUnits` | Ordered product-relative protected source paths. |
| `passThrough` | Ordered records with a relative path, byte size and SHA-256 for each native PHP or asset file. |
| `diagnosticsSummary` | Error count for the successful build. |

The standalone verifier returns the metadata derived from SPB and the trusted module ID. Source inventory, pass-through entries and the build diagnostic summary belong to a build result. The report excludes timestamps, absolute paths, source bytes, signing secrets and source maps. Rebuilding the same selection and file bytes with the same compiler toolchain, configuration, UUID, and signer yields the same SPB bytes and report. Source and pass-through paths are sorted by bytes. Pass-through file hashes are report fields and do not extend the SPB signature to the product directory.

The JSON result wraps `apiVersion`, `success`, `manifest`, and `diagnostics`. Errors expose stable codes, stage, severity and safe text. Source paths are restricted to selected relative paths. Compiler messages that might contain private token text are replaced by bounded messages and remediation. Failed builds have a null manifest. [Build API](BUILD-API.md)
