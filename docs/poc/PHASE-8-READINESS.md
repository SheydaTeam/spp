# Pre-Phase 8 readiness

**Decision · BLOCKED.**

The current Phase 6 artifact format and Runtime work on the approved independent control fixtures across PHP 8.0–8.5. The real Persian Calendar 1.5.2 native baseline also passes across those PHP versions.

The real-plugin gate failed at compilation. The official API rejected the main plugin and every other PHP file. Required native startup and cross-file semantics are outside the approved independent profile. Protected installation, page behavior, artifact verification and performance comparison have no candidate to test. Selecting a different artifact contract or combining inputs would change the approved PoC scope.

Keep Phase 8 pending. To continue real-product qualification under this contract, approve a workflow in which an existing native WordPress product calls a standalone protected module through explicit exports, then compare that deployment with its native baseline. Full independent protection of an unchanged plugin with these dependencies needs a separate decision. [Real plugin report](WORDPRESS-E2E-POC.md) · [Artifact inspection](ARTIFACT-INSPECTION.md) · [Dependency findings](INDEPENDENT-COMPILATION-LIMITATIONS.md)
