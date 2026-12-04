# Artifact inspection

The primary build used `ProtectedProductConfig::fromArray()`, one `ProtectedSourceUnit` per copied PHP source, and `ProtectedArtifactService::build($product, $units, $keys, $signer)`. The signer used the public RFC 8032 fixture vector. The harness would call `validate($set, $product, $keys)` on success. The failed set contained a null manifest, a null runtime, and an empty deployment file map.

Expected sibling mappings followed the official path contract.

| Source and planned PHP bootstrap | Planned SPB | Observed |
| --- | --- | --- |
| `persian-calendar.php` | `persian-calendar.spb` | Rejected |
| `includes/class-persca-admin.php` | `includes/class-persca-admin.spb` | Rejected |
| `includes/class-persca-date-converter.php` | `includes/class-persca-date-converter.spb` | Rejected |
| `includes/class-persca-plugin.php` | `includes/class-persca-plugin.spb` | Rejected |
| Nine `integrate/*.php` inputs | Sibling `.spb` for each | All rejected |

The machine-readable report records all 13 original paths, SHA-256 source digests, planned output mappings, first exact API diagnostics and counts. It also records SHA-256 for all 28 non-PHP files in the unchanged source copy. Native installation copied those files unchanged, and the settings page emitted the CSS link. No PHP bootstraps, SPBs, shared runtime, or assets were published from this build. [Machine-readable build attempt](PERSIAN-CALENDAR-BUILD-ATTEMPT.json)

The independent Phase 6 control regenerated the signed reference artifacts and checked their digests against the prior matrix. Their generated PHP called the official loader. The deployment inventory matched, verified on all six PHP runtimes and returned expected exports with native verification and Composer disabled. Runtime tests rejected missing companions, malformed containers, invalid signatures, incompatible packages and invalid paths. The Phase 6 build fixture also checked that generated PHP contained no application logic or `eval()` and that its customer deployable bundles contained no private signing material. These findings apply to the control artifacts. Persian Calendar signature, integrity, bootstrap, asset packaging and Runtime inspection were blocked by the failed build. [Control bootstrap and manifest examples](../build/PROTECTED-PHP-ARTIFACT.md#generated-bootstrap-example) · [Control qualification](../build/PHP-COMPATIBILITY.md)
