#!/usr/bin/env bash
# After FROM_ZIP=<1.16 zip> bash tests/e2e/setup.sh <E>: put the site in the
# state a live 1.16 site is in when 2.0 arrives — an automatic scan scheduled
# for a future post, and a background scan of the story post still running —
# then swap the plugin to this repo. Next: serve it, run tests/e2e/check.mjs.
set -euo pipefail
E="${1:?usage: from-116.sh <scratch-dir>}"
REPO="$(cd "$(dirname "$0")/../.." && pwd)"
LSV=/Applications/Local.app/Contents/Resources/extraResources/lightning-services
PHP="$LSV/php-8.2.29+0/bin/darwin-arm64/bin/php"
WPCLI=/Applications/Local.app/Contents/Resources/extraResources/bin/wp-cli/wp-cli.phar
wp() { OBJC_DISABLE_INITIALIZE_FORK_SAFETY=YES "$PHP" -d memory_limit=512M "$WPCLI" --path="$E/wp" "$@"; }
grep -q "Version:           1.16" "$E/wp/wp-content/plugins/copydesk/copydesk.php" || { echo "the site isn't running 1.16"; exit 1; }
POST="$(cat "$E/post_id")"
wp option update cd_e2e_bg_delay 100000 >/dev/null
wp post create --post_type=post --post_status=future --post_date="$(date -v+2d '+%Y-%m-%d %H:%M:%S')" \
  --post_title="Scheduled story" --post_content="<p>The mayor said the plan was overdue and would start next month across the city.</p>" --porcelain > "$E/future_id"
wp eval "OGM_Editorial_QA::scan_post_job($POST, 1, 1); \$j = get_post_meta($POST, '_ogm_eqa_scan_job', true); echo 'running 1.16 job: ', is_array(\$j) ? \$j['id'] : 'NONE', \"\n\";"
wp cron event list --fields=hook,args --format=csv | grep ogm_eqa || true
ln -sfn "$REPO" "$E/wp/wp-content/plugins/copydesk"
echo "plugin now: $(grep -m1 'Version:' "$REPO/copydesk.php" | tr -s ' ')"
