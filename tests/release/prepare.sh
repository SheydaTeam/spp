#!/usr/bin/env bash
set -euo pipefail
if [[ $# -ne 1 ]]; then
    echo 'Usage: prepare.sh <new-fixtures-directory>' >&2
    exit 2
fi
mkdir -- "$1"
fixture=$(realpath "$1")
cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.."
spp_php=${SPP_TEST_PHP:-php}
"$spp_php" tests/compiler/run.php
"$spp_php" tests/fuzz/contracts.php source
"$spp_php" tests/bytecode/compiler.php "$fixture/bytecode"
"$spp_php" tests/package/builder.php
"$spp_php" tests/runtime/build.php "$fixture/vm"
"$spp_php" tests/build/run.php "$fixture/build"
"$spp_php" tests/release/stage.php "$fixture/build" "$fixture/isolation"
(
    cd "$fixture"
    find . -type f ! -name SHA256SUMS -print0 | sort -z | xargs -0 sha256sum > SHA256SUMS
)
