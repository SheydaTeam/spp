#!/usr/bin/env bash
set -euo pipefail

if [[ $# -ne 2 ]]; then
    echo 'Usage: SPP_TEST_PHP=php SPP_TEST_WEB_PHP=php-cgi bash run-persian-calendar.sh <WordPress tree> <new-evidence-dir>' >&2
    exit 2
fi
core=$(realpath "$1")
mkdir -- "$2"
evidence=$(realpath "$2")
repo=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)
cli=${SPP_TEST_PHP:-php}
cgi=${SPP_TEST_WEB_PHP:-php-cgi}
plugin="$core/wp-content/plugins/persian-calendar"
test -f "$plugin/persian-calendar.php"
test -f "$core/wp-content/languages/fa_IR.mo"
"$cli" -r 'exit(extension_loaded("mysqli") ? 0 : 1);'

umask 077
stage=$(mktemp -d /tmp/spp-calendar-site.XXXXXXXX)
server_pid=
cleanup() {
    if [[ -n "$server_pid" ]]; then
        kill "$server_pid" 2>/dev/null || true
        wait "$server_pid" 2>/dev/null || true
    fi
    rm -rf -- "$stage"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

site=$stage/site
theme=$site/wp-content/themes/spp-calendar-fixture
mkdir -p "$site/wp-content/plugins" "$site/wp-content/mu-plugins" "$site/wp-content/languages" "$theme" "$stage/data" "$stage/db-tmp"
touch "$site/.spp-test-site" "$evidence/wp-debug.log"
cp -RL -- "$core/wp-includes" "$core/wp-admin" "$site/"
cp -- "$core/"{index,wp-load,wp-settings,wp-blog-header}.php "$site/"
cp -R -- "$plugin" "$site/wp-content/plugins/"
copy="$site/wp-content/plugins/persian-calendar"
diff -qr -- "$plugin" "$copy"
cp -- "$core/wp-content/languages/"{fa_IR,admin-fa_IR}.{mo,l10n.php} "$site/wp-content/languages/"
cat > "$site/wp-content/mu-plugins/spp-test-offline.php" <<'PHP'
<?php
add_action('admin_init', static function (): void {
    remove_action('admin_init', '_maybe_update_core');
    remove_action('admin_init', '_maybe_update_plugins');
    remove_action('admin_init', '_maybe_update_themes');
}, 0);
PHP
printf '/* Theme Name: SPP Calendar Fixture */\n' > "$theme/style.css"
cat > "$theme/index.php" <<'PHP'
<!doctype html>
<html <?php language_attributes(); ?>>
<head><?php wp_head(); ?></head>
<body>
<?php
$count = 0;
foreach (($GLOBALS['wp_filter']['wp_date']->callbacks[10] ?? []) as $entry) {
    $function = $entry['function'];
    if (is_array($function) && $function[0] instanceof PERSCA_Plugin && $function[1] === 'filter_wp_date') {
        ++$count;
    }
}
$fixed = new DateTimeImmutable('2024-03-20T12:00:00Z');
printf(
    '<time id="poc-date" data-calendar-callbacks="%d" data-init-count="%d" data-integration-loaded="%d">%s</time>',
    $count, did_action('init'), (int) function_exists('persca_get_converter'),
    esc_html(wp_date('Y/m/d', $fixed->getTimestamp(), new DateTimeZone('UTC'))),
);
wp_footer();
?>
</body></html>
PHP
cat > "$site/wp-config.php" <<'PHP'
<?php
define('DB_NAME', 'spp_calendar');
define('DB_USER', 'root');
define('DB_PASSWORD', '');
define('DB_HOST', 'localhost:' . getenv('SPP_POC_SOCKET'));
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');
define('WP_HOME', 'http://spp.test');
define('WP_SITEURL', WP_HOME);
define('WP_DEFAULT_THEME', 'spp-calendar-fixture');
define('WP_HTTP_BLOCK_EXTERNAL', true);
define('DISABLE_WP_CRON', true);
define('AUTOMATIC_UPDATER_DISABLED', true);
define('WP_ENVIRONMENT_TYPE', 'local');
define('WP_DEBUG', true);
define('WP_DEBUG_DISPLAY', false);
define('WP_DEBUG_LOG', getenv('SPP_POC_DEBUG_LOG'));
$table_prefix = 'poc_';
require ABSPATH . 'wp-settings.php';
PHP

cat > "$stage/timing.php" <<'PHP'
<?php
$start = hrtime(true);
register_shutdown_function(static function () use ($start): void {
    file_put_contents(getenv('SPP_POC_TIMING_LOG'), json_encode([
        'php' => PHP_VERSION, 'sapi' => PHP_SAPI, 'scenario' => getenv('SPP_POC_REQUEST'),
        'ms' => round((hrtime(true) - $start) / 1e6, 3), 'peakBytes' => memory_get_peak_usage(),
    ], JSON_THROW_ON_ERROR) . "\n", FILE_APPEND);
});
PHP

export SPP_POC_SOCKET="$stage/db.sock" SPP_POC_DEBUG_LOG="$evidence/wp-debug.log" SPP_POC_TIMING_LOG="$evidence/requests.jsonl"
mariadb-install-db --no-defaults --datadir="$stage/data" --tmpdir="$stage/db-tmp" \
    --auth-root-authentication-method=normal --skip-test-db \
    > "$stage/install.log" 2>&1 || { cat "$stage/install.log" >&2; exit 1; }
mariadbd --no-defaults --user="$(id -un)" --datadir="$stage/data" --tmpdir="$stage/db-tmp" --socket="$SPP_POC_SOCKET" \
    --pid-file="$stage/db.pid" --skip-networking --skip-log-bin --innodb-buffer-pool-size=32M > "$stage/db.log" 2>&1 &
server_pid=$!
db=(mariadb --no-defaults --protocol=socket --socket="$SPP_POC_SOCKET" -u root)
ready=false
for ((attempt=0; attempt<100; ++attempt)); do
    if "${db[@]}" -e 'SELECT 1' >/dev/null 2>&1; then ready=true; break; fi
    kill -0 "$server_pid" 2>/dev/null || break
    sleep .1
done
if [[ "$ready" != true ]]; then cat "$stage/db.log" >&2; exit 1; fi
"${db[@]}" -e 'CREATE DATABASE spp_calendar CHARACTER SET utf8mb4'
"${db[@]}" -N -e 'SELECT VERSION()'

"$cli" -d memory_limit=128M "$repo/tests/integration-wordpress/site.php" install "$site"
"$cli" -d memory_limit=128M "$repo/tests/poc/persian-calendar-site.php" activate "$site"
cookie=$("$cli" -d memory_limit=128M "$repo/tests/poc/persian-calendar-site.php" cookie "$site")

request() {
    local label=$1 script=$2 query=${3:-} auth=${4:-} uri="/$2"
    if [[ "$script" == index.php ]]; then uri=/; fi
    SPP_POC_REQUEST="$label" REQUEST_METHOD=GET QUERY_STRING="$query" REQUEST_URI="$uri${query:+?$query}" \
        SCRIPT_NAME="/$script" SCRIPT_FILENAME="$site/$script" DOCUMENT_ROOT="$site" HTTP_COOKIE="$auth" \
        HTTP_HOST=spp.test SERVER_NAME=spp.test SERVER_PORT=80 SERVER_PROTOCOL=HTTP/1.1 REDIRECT_STATUS=200 \
        "$cgi" -d memory_limit=128M -d auto_prepend_file="$stage/timing.php" > "$stage/response"
    if rg -q '^Status: [345]' "$stage/response"; then
        rg -m2 '^(Status|Location):' "$stage/response" >&2
        return 1
    fi
}

frontend() {
    request "$1" index.php
    rg -Fq "data-calendar-callbacks=\"$2\" data-init-count=\"1\" data-integration-loaded=\"$2\"" "$stage/response"
    rg -Fq ">$3</time>" "$stage/response"
}

for run in 1 2 3 4 5; do
    frontend "frontend-$run" 1 '۱۴۰۳/۰۱/۰۱'
    request "admin-$run" wp-admin/options-general.php page=persian-calendar "$cookie"
    rg -Fq 'id="persian-calendar-form"' "$stage/response"
    rg -Fq 'name="persca_options[enable_jalali]"' "$stage/response"
    rg -Fq 'persian-calendar/assets/css/admin.css' "$stage/response"
done
echo 'PASS: five fresh frontend and authenticated admin requests, one date callback per frontend request and CSS emitted'
"$cli" "$repo/tests/poc/persian-calendar-site.php" deactivate "$site"
frontend 'inactive' 0 '2024/03/20'
"$cli" "$repo/tests/poc/persian-calendar-site.php" reactivate "$site"
frontend 'reactivated' 1 '۱۴۰۳/۰۱/۰۱'
echo 'PASS: frontend returns Gregorian output after deactivation and Jalali after reactivation'
if [[ -s "$evidence/wp-debug.log" ]]; then
    echo "Unexpected WordPress diagnostics in $evidence/wp-debug.log" >&2
    exit 1
fi
echo 'PASS: WP_DEBUG log is empty'
diff -qr -- "$plugin" "$copy"
echo 'PASS: copied plugin and assets remain byte-identical'
