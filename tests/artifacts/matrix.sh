#!/usr/bin/env bash
set -euo pipefail

if [[ $# -ne 2 || ( "$1" != build && "$1" != runtime ) ]]; then
    printf 'Usage: matrix.sh build|runtime <fixture directory>\n' >&2
    exit 2
fi

spp_php=${SPP_TEST_PHP:-php}
mode=$1
if [[ $mode == build ]]; then
    mkdir -- "$2"
fi
fixture=$(realpath "$2")
cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.."
"$spp_php" -r 'printf("PHP %s, %d-bit, %s\n", PHP_VERSION, PHP_INT_SIZE * 8, PHP_SAPI); if (PHP_INT_SIZE !== 8) exit(1);'

if [[ $mode == build ]]; then
    SPP_TEST_PHP="$spp_php" bash tests/release/prepare.sh "$fixture/regression"
    "$spp_php" tests/artifacts/build.php "$fixture/deployment"
    (
        cd "$fixture/deployment"
        find . -type f -print0 | sort -z | xargs -0 sha256sum > ../DEPLOYMENT-SHA256SUMS
    )
    exit 0
fi

(cd "$fixture/deployment" && sha256sum --quiet -c ../DEPLOYMENT-SHA256SUMS)
while IFS= read -r -d '' file; do
    "$spp_php" -n -l "$file" >/dev/null
done < <(find "$fixture/deployment" -type f -iname '*.php' -print0)
printf 'PASS: deployed bootstrap and bundled PHP syntax\n'

SPP_TEST_PHP="$spp_php" bash tests/release/run.sh "$fixture/regression"
disabled=$("$spp_php" -n -r 'echo implode(",", array_merge(get_extension_funcs("sodium") ?: [], get_extension_funcs("openssl") ?: []));')
SPP_TEST_NO_NATIVE=1 "$spp_php" -n -d "disable_functions=$disabled" -d ffi.enable=0 -d memory_limit=128M \
    tests/artifacts/runtime.php "$fixture/deployment"
(cd "$fixture/deployment" && sha256sum --quiet -c ../DEPLOYMENT-SHA256SUMS)
printf 'PASS: verified deployment digest inventory before and after execution\n'
