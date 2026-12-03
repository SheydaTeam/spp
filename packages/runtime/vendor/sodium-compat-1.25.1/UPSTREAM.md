# Sodium Compat Ed25519 subset

Upstream is v1.25.1 at commit 9f6b94ba8c26e0a76ca25068437377058ca6c6d0. The commit archive SHA-256 is e572cae79058e91417d42a9050db15c2d3d4de10c834fb45daeee2f940dc2814. [Upstream release](https://github.com/paragonie/sodium_compat/releases/tag/v1.25.1)

The build tool copies the listed source files and ISC license. It prefixes the class and exception names and redirects the upstream compatibility-class reference to SPP's private verification state. The adapter calls only the upstream detached verification method. Neither the upstream compatibility facade nor its global polyfills is loaded. [Import tool](../../../../tools/vendor-ed25519.php) · [Verifier adapter](../../src/Crypto/PurePhpEd25519.php)
