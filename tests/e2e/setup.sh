#!/usr/bin/env bash
# Copydesk E2E: a throwaway WordPress + MySQL 8.4 built from Local's binaries.
# Touches none of the Local sites (core files are copied, never linked).
#
#   bash tests/e2e/setup.sh <scratch-dir> [port]
#   FROM_ZIP=~/copydesk-site/copydesk.zip bash tests/e2e/setup.sh …   (start on an
#     older release, to test the upgrade: swap to this repo afterwards with
#     ln -sfn <repo> <scratch-dir>/wp/wp-content/plugins/copydesk)
#
# Keep <scratch-dir> short: MySQL's socket (<scratch-dir>/m.sock) must stay
# under ~104 characters. Seeds a 1.15-era (v1) cost ledger so activating the
# plugin exercises the ledger migration. Serve with tests/e2e/router.php:
#   php -S localhost:<port> -t <scratch-dir>/wp tests/e2e/router.php
# Teardown: mysqladmin --no-defaults -S <scratch-dir>/m.sock -u root shutdown,
# then rm -rf the scratch dir (removes only the plugin symlink, not the repo).
set -euo pipefail
E="${1:?usage: setup.sh <scratch-dir> [port]}"; PORT="${2:-8830}"
REPO="$(cd "$(dirname "$0")/../.." && pwd)"
LSV=/Applications/Local.app/Contents/Resources/extraResources/lightning-services
PHP="$LSV/php-8.2.29+0/bin/darwin-arm64/bin/php"
MYBIN="$LSV/mysql-8.4.0+2/bin/darwin-arm64/bin"
WPCLI=/Applications/Local.app/Contents/Resources/extraResources/bin/wp-cli/wp-cli.phar
CORE="$HOME/Local Sites/sleeksearch-test/app/public"
SOCK="$E/m.sock"
[ ${#SOCK} -lt 100 ] || { echo "socket path too long (${#SOCK}): $SOCK"; exit 1; }
[ ! -e "$E/wp" ] || { echo "$E/wp already exists - tear down first"; exit 1; }
wp() { OBJC_DISABLE_INITIALIZE_FORK_SAFETY=YES "$PHP" -d memory_limit=512M "$WPCLI" --path="$E/wp" "$@"; }

echo "== core"
mkdir -p "$E/wp" "$E/db"
rsync -a --exclude wp-content --exclude '*.txt' --exclude '*.sql' --exclude wp-config.php --exclude local-xdebuginfo.php "$CORE/" "$E/wp/"
mkdir -p "$E/wp/wp-content/plugins" "$E/wp/wp-content/themes" "$E/wp/wp-content/mu-plugins" "$E/wp/wp-content/uploads"
cp -R "$CORE/wp-content/themes/twentytwentyfive" "$E/wp/wp-content/themes/"
if [ -n "${FROM_ZIP:-}" ]; then
  mkdir -p "$E/old" && unzip -q "$FROM_ZIP" -d "$E/old"
  ln -s "$E/old/copydesk" "$E/wp/wp-content/plugins/copydesk"
  echo "plugin from $FROM_ZIP: $(grep -m1 'Version:' "$E/old/copydesk/copydesk.php" | tr -s ' ')"
else
  ln -s "$REPO" "$E/wp/wp-content/plugins/copydesk"
fi
ln -s "$REPO/tests/e2e/fake-provider.php" "$E/wp/wp-content/mu-plugins/copydesk-fake-provider.php"

echo "== mysql"
"$MYBIN/mysqld" --no-defaults --initialize-insecure --datadir="$E/db" > "$E/mysqld-init.log" 2>&1
nohup "$MYBIN/mysqld" --no-defaults --datadir="$E/db" --socket="$SOCK" --skip-networking --mysqlx=OFF --pid-file="$E/m.pid" --log-error="$E/mysqld.err" > /dev/null 2>&1 &
for _ in $(seq 1 40); do [ -S "$SOCK" ] && break; sleep 0.5; done
[ -S "$SOCK" ] || { echo "mysqld did not start"; tail -20 "$E/mysqld.err"; exit 1; }
"$MYBIN/mysql" --no-defaults -S "$SOCK" -u root -e "CREATE DATABASE wp"

echo "== wp-config"
cat > "$E/wp/wp-config.php" <<CFG
<?php
define('DB_NAME', 'wp');
define('DB_USER', 'root');
define('DB_PASSWORD', '');
define('DB_HOST', 'localhost:$SOCK');
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');
foreach (['AUTH_KEY','SECURE_AUTH_KEY','LOGGED_IN_KEY','NONCE_KEY','AUTH_SALT','SECURE_AUTH_SALT','LOGGED_IN_SALT','NONCE_SALT'] as \$k) define(\$k, 'copydesk-e2e-' . \$k);
\$table_prefix = 'wp_';
define('WP_DEBUG', true);
define('WP_DEBUG_LOG', '$E/debug.log');
define('WP_DEBUG_DISPLAY', false);
define('WP_HTTP_BLOCK_EXTERNAL', true);
define('DISABLE_WP_CRON', true);
define('WP_ENVIRONMENT_TYPE', 'local');
if (!defined('ABSPATH')) define('ABSPATH', __DIR__ . '/');
require_once ABSPATH . 'wp-settings.php';
CFG
[ "$(wp config get DB_HOST 2>/dev/null)" = "localhost:$SOCK" ] || { echo "wp-cli is not pointed at the scratch DB"; exit 1; }

echo "== install"
wp core install --url="http://localhost:$PORT" --title="Copydesk E2E" --admin_user=admin --admin_password="$(openssl rand -hex 12)" --admin_email=admin@example.test --skip-email
wp theme activate twentytwentyfive >/dev/null

echo "== v1 ledger (as 1.15.x left it) + settings"
cat > "$E/seed.php" <<'PHPSEED'
<?php
global $wpdb;
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
$t = $wpdb->prefix . 'ogm_eqa_costs';
dbDelta("CREATE TABLE $t (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_gmt datetime NOT NULL,
  provider varchar(20) NOT NULL DEFAULT '',
  model varchar(100) NOT NULL DEFAULT '',
  post_id bigint(20) unsigned NOT NULL DEFAULT 0,
  input_tokens int unsigned NOT NULL DEFAULT 0,
  output_tokens int unsigned NOT NULL DEFAULT 0,
  cost_micros bigint(20) DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY created_gmt (created_gmt),
  KEY model (model),
  KEY post_id (post_id)
) " . $wpdb->get_charset_collate() . ";");
foreach ([3, 2, 1, 0] as $d) {
    $wpdb->insert($t, ['created_gmt' => gmdate('Y-m-d H:i:s', time() - $d * DAY_IN_SECONDS - 600), 'provider' => 'openai', 'model' => 'gpt-4o-mini',
        'post_id' => 1, 'input_tokens' => 2100, 'output_tokens' => 140, 'cost_micros' => 399]);
}
update_option('ogm_eqa_db_version', '1');
update_option('ogm_eqa_settings', ['provider' => 'openai', 'openai_api_key' => 'test-key-e2e', 'openai_model' => 'gpt-4o-mini',
    'post_types' => ['post'], 'trigger_statuses' => ['future'], 'monthly_budget_usd' => 10]);
update_user_meta(1, $wpdb->prefix . 'persisted_preferences', ['core/edit-post' => ['welcomeGuide' => false], 'core' => ['welcomeGuide' => false], '_modified' => gmdate('c')]);
echo "seeded v1 ledger: " . $wpdb->get_var("SELECT COUNT(*) FROM $t") . " rows\n";
PHPSEED
wp eval-file "$E/seed.php"

echo "== activate (runs maybe_upgrade)"
wp plugin activate copydesk

echo "== story post"
cat > "$E/story.html" <<'HTML'
<!-- wp:paragraph -->
<p>The city council voted 5-2 on Tuesday to approve a new parking fee downtown.</p>
<!-- /wp:paragraph -->

<!-- wp:paragraph -->
<p>Supporters said the fee will fund road repairs across the city, and the measure passed after a short debate.</p>
<!-- /wp:paragraph -->

<!-- wp:quote -->
<blockquote class="wp-block-quote"><!-- wp:paragraph -->
<p>“This is long overdue,” Mayor Jane Doe said.</p>
<!-- /wp:paragraph --></blockquote>
<!-- /wp:quote -->

<!-- wp:paragraph -->
<p>Opponents argued that small businesses downtown would lose customers to the suburbs.</p>
<!-- /wp:paragraph -->

<!-- wp:paragraph -->
<p>The fee takes effect next year, according to the city manager's office.</p>
<!-- /wp:paragraph -->
HTML
wp post create "$E/story.html" --post_type=post --post_status=draft --post_title="Council approves parking fee" --porcelain > "$E/post_id"
echo "post $(cat "$E/post_id")"

echo "== auth cookies"
cat > "$E/cookies.php" <<'PHPCK'
<?php
$exp = time() + 2 * DAY_IN_SECONDS;
$tok = WP_Session_Tokens::get_instance(1)->create($exp);
echo json_encode(['auth' => [AUTH_COOKIE, wp_generate_auth_cookie(1, $exp, 'auth', $tok)],
                  'logged_in' => [LOGGED_IN_COOKIE, wp_generate_auth_cookie(1, $exp, 'logged_in', $tok)]]);
PHPCK
wp eval-file "$E/cookies.php" > "$E/cookies.json"
echo "== ready: http://localhost:$PORT"
