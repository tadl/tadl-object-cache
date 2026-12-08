#!/usr/bin/env bash
set -euo pipefail

if [[ $# -lt 2 || $# -gt 3 ]]; then
  printf '%s\n' 'Usage: tests/acceptance.sh WORDPRESS_ZIP SQLITE_PLUGIN_ZIP [SITE_VERSIONS_CHECKOUT]' >&2
  exit 2
fi

plugin_dir=$(cd "$(dirname "$0")/.." && pwd)
php_bin=${TADL_TEST_PHP:-php}
php_exec=("$php_bin")
if [[ -n ${TADL_TEST_REDIS_EXTENSION:-} ]]; then
  php_exec+=(-d "extension=$TADL_TEST_REDIS_EXTENSION")
fi
"${php_exec[@]}" -r 'exit(extension_loaded("redis") && extension_loaded("pdo_sqlite") ? 0 : 1);'
site_versions=${3:-"$plugin_dir/../tadl-site-versions"}
test_dir=$(mktemp -d)
redis_pid=
worker_pid=
cleanup() {
  if [[ -n $worker_pid ]]; then kill "$worker_pid" 2>/dev/null || true; fi
  if [[ -n $redis_pid ]]; then
    kill -CONT "$redis_pid" 2>/dev/null || true
    kill "$redis_pid" 2>/dev/null || true
    wait "$redis_pid" 2>/dev/null || true
  fi
  rm -rf -- "$test_dir"
}
trap cleanup EXIT

unzip -q "$1" -d "$test_dir"
wp_root="$test_dir/wordpress"
unzip -q "$2" -d "$wp_root/wp-content/plugins"
cp "$wp_root/wp-content/plugins/sqlite-database-integration/db.copy" "$wp_root/wp-content/db.php"
mkdir -p "$test_dir/database" "$wp_root/wp-content/plugins/tadl-object-cache"
cp -R "$plugin_dir/includes" "$plugin_dir/tadl-object-cache.php" "$wp_root/wp-content/plugins/tadl-object-cache/"
cp -R "$site_versions" "$wp_root/wp-content/plugins/tadl-site-versions"

redis_port=$("${php_exec[@]}" -r '$s = stream_socket_server("tcp://127.0.0.1:0"); echo substr(strrchr(stream_socket_get_name($s, false), ":"), 1);')
export TADL_TEST_REDIS_PORT="$redis_port"
cat > "$test_dir/redis.acl" <<'ACL'
user default on nopass ~* +@all
user fixture on >fixture-redis-password ~tadl:test-site:* -@all +ping +select +get +mget +set +del +exists +watch +unwatch +multi +exec
ACL
redis-server --bind 127.0.0.1 --port "$redis_port" --save '' --appendonly no --maxmemory 32mb \
  --maxmemory-policy allkeys-lru --aclfile "$test_dir/redis.acl" --dir "$test_dir" >"$test_dir/redis.log" 2>&1 &
redis_pid=$!
redis_admin() {
  redis-cli -h 127.0.0.1 -p "$redis_port" "$@"
}
for (( attempt=0; attempt<100; attempt++ )); do
  if [[ $(redis_admin ping 2>/dev/null) == PONG ]]; then break; fi
  sleep 0.02
done
if [[ $(redis_admin ping 2>/dev/null) != PONG ]]; then cat "$test_dir/redis.log" >&2; exit 1; fi

cat > "$wp_root/wp-config.php" <<'PHP'
<?php
define( 'DB_PATH', dirname( __DIR__ ) . '/database/wordpress.sqlite' );
define( 'DB_NAME', 'wordpress-test' );
define( 'DB_USER', 'fixture' );
define( 'DB_PASSWORD', 'fixture' );
define( 'DB_HOST', 'localhost' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'TADL_OBJECT_CACHE_ENABLED', '1' !== getenv( 'TADL_TEST_BYPASS' ) );
define( 'TADL_OBJECT_CACHE_PREFIX', 'test-site' );
define( 'TADL_OBJECT_CACHE_DATABASE', 1 );
define( 'TADL_OBJECT_CACHE_PORT', (int) getenv( 'TADL_TEST_REDIS_PORT' ) );
define( 'TADL_OBJECT_CACHE_USERNAME', 'fixture' );
define( 'TADL_OBJECT_CACHE_PASSWORD', 'fixture-redis-password' );
define( 'TADL_OBJECT_CACHE_STATE_DIR', dirname( __DIR__ ) . '/state' );
define( 'DISABLE_WP_CRON', true );
define( 'WP_HOME', 'http://wordpress.example.test' );
define( 'WP_SITEURL', 'http://wordpress.example.test' );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
$table_prefix = 'wp_';
require_once ABSPATH . 'wp-settings.php';
PHP

worker() {
  "${php_exec[@]}" "$plugin_dir/tests/fixture.php" "$wp_root" "$@"
}
wait_for_worker() {
  local marker=$1
  for (( attempt=0; attempt<500; attempt++ )); do
    if [[ -f "$marker.ready" ]]; then return; fi
    if ! kill -0 "$worker_pid" 2>/dev/null; then wait "$worker_pid"; return 1; fi
    sleep 0.02
  done
  printf '%s\n' 'Timed out waiting for fixture readiness.' >&2
  return 1
}
release_worker() {
  touch "$1.release"
  wait "$worker_pid"
  worker_pid=
}

worker install
drop_in="$wp_root/wp-content/object-cache.php"
printf '%s\n' '<?php /* Unrelated synthetic drop-in. */' > "$drop_in"
worker conflict
[[ $(cat "$drop_in") == '<?php /* Unrelated synthetic drop-in. */' ]]
rm -- "$drop_in"
worker enable "$test_dir/first-enable" &
worker_pid=$!
wait_for_worker "$test_dir/first-enable"
worker inactive
release_worker "$test_dir/first-enable"
worker seed "$test_dir/post-id"
sleep 1.05
worker api
worker stats-seed
worker stats-read
worker stats-screen
[[ $(REDISCLI_AUTH=fixture-redis-password redis_admin --user fixture -n 1 SCAN 0) == NOPERM* ]]
stats_file="$test_dir/state/.tadl-object-cache-stats.php"
stats_snapshot=$(< "$stats_file")
[[ $stats_snapshot != *fixture-stats-private-key* && $stats_snapshot != *fixture-stats-private-value* ]]
[[ $stats_snapshot != *fixture-stats-runtime* && $stats_snapshot != *'fixture stats private group'* ]]
mv -- "$stats_file" "$test_dir/stats-backup"
mkdir -- "$stats_file"
worker stats-unavailable-set
worker stats-unavailable-read
rmdir -- "$stats_file"
mv -- "$test_dir/stats-backup" "$stats_file"

[[ $(redis_admin -n 1 SET tadl:other-site:sentinel one) == OK ]]
[[ $(redis_admin -n 2 SET tadl:test-site:sentinel two) == OK ]]
worker group-writer "$test_dir/group" &
worker_pid=$!
wait_for_worker "$test_dir/group"
worker group-flush
release_worker "$test_dir/group"
worker group-check
worker flush
[[ $(redis_admin -n 1 GET tadl:other-site:sentinel) == one ]]
[[ $(redis_admin -n 2 GET tadl:test-site:sentinel) == two ]]

worker outage-writer "$test_dir/outage" "$test_dir/post-id" &
worker_pid=$!
wait_for_worker "$test_dir/outage"
# Pause the test server without clearing its data. Redis restarts that discard
# the old cache would hide bugs in the plugin's outage invalidation.
kill -STOP "$redis_pid"
release_worker "$test_dir/outage"
kill -CONT "$redis_pid"
[[ $(redis_admin -n 1 GET tadl:other-site:sentinel) == one ]]
worker inactive
worker fresh "$test_dir/post-id"

worker lease "$test_dir/lease" &
worker_pid=$!
wait_for_worker "$test_dir/lease"
worker resume
worker inactive
release_worker "$test_dir/lease"
worker active
worker fresh "$test_dir/post-id"

TADL_TEST_BYPASS=1 worker inactive
worker inactive
worker resume
worker active
worker disable
worker inactive
[[ ! -e $drop_in ]]
printf '%s\n' 'Object cache API, isolation, invalidation, outage fallback, recovery, and stats passed.'
