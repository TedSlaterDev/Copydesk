<?php
/**
 * Copydesk unit-test bootstrap: just enough WordPress stubbed to load
 * copydesk.php and call its (mostly private) static methods.
 *
 * Dev-only — excluded from the public ZIP by copydesk-site/build.php.
 * Run everything with:  bash tests/run.sh
 */

error_reporting(E_ALL);
define('ABSPATH', __DIR__ . '/fixtures/wp/'); // wp-admin/includes/upgrade.php: a dbDelta() stand-in (2.9.0)
define('DAY_IN_SECONDS', 86400);
define('HOUR_IN_SECONDS', 3600);
define('MINUTE_IN_SECONDS', 60);
define('ARRAY_A', 'ARRAY_A');

// ---------------------------------------------------------------- state ---
$GLOBALS['cd_options']   = [];   // get_option / update_option
$GLOBALS['cd_meta']      = [];   // [post_id][key] => value (stored UNSLASHED, like WP)
$GLOBALS['cd_posts']     = [];   // [id] => WP_Post
$GLOBALS['cd_transients'] = [];
$GLOBALS['cd_http']      = [];   // queue of scripted wp_remote_post replies
$GLOBALS['cd_http_log']  = [];   // every wp_remote_post call (endpoint, args)
$GLOBALS['cd_caps']      = ['edit_post' => true, 'edit_others_posts' => true, 'manage_options' => true];
$GLOBALS['cd_filters']   = [];   // [hook] => callable($value, ...$args) — see cd_default_filters()
$GLOBALS['cd_nonce_ok']  = true; // check_ajax_referer() result
$GLOBALS['cd_sched']     = [];   // WP-Cron single events: [['ts', 'hook', 'args']]
$GLOBALS['cd_unscheduled'] = []; // hooks passed to wp_unschedule_hook()

// ------------------------------------------------------------- core API ---
function is_admin() { return false; }
function add_action() {}
function add_filter() {}
function remove_filter() { return false; }
function register_activation_hook() {}
function apply_filters($hook, $value, ...$args) {
    return isset($GLOBALS['cd_filters'][$hook]) ? $GLOBALS['cd_filters'][$hook]($value, ...$args) : $value;
}
function get_post_stati($a = []) { return ['draft' => 1, 'pending' => 1, 'future' => 1, 'publish' => 1, 'private' => 1]; }
function wp_create_nonce($a) { return 'nonce-' . $a; }
if (!function_exists('selected')) { function selected($a, $b, $echo = true) { $r = ((string)$a === (string)$b) ? " selected='selected'" : ''; if ($echo) echo $r; return $r; }}
function checked($a, $b, $echo = true) { $r = ((string)$a === (string)$b) ? " checked='checked'" : ''; if ($echo) echo $r; return $r; }
function get_bloginfo($k = '') { return 'UTF-8'; }
function get_option($k, $d = false) {
    if (array_key_exists($k, $GLOBALS['cd_options'])) return $GLOBALS['cd_options'][$k];
    // Like WP: with no default passed, a registered setting's default applies
    // (register_setting() hooks filter_default_option to default_option_{$k}).
    if (func_num_args() === 1 && isset($GLOBALS['cd_filters']['default_option_' . $k])) {
        return $GLOBALS['cd_filters']['default_option_' . $k](false, $k, false);
    }
    return $d;
}
function update_option($k, $v) { $GLOBALS['cd_options'][$k] = $v; return true; }
// Like WP: true only for the call that removed it. $GLOBALS['cd_before_delete_option']($k)
// runs first (2.9.1: another request deleting it in between).
function delete_option($k) {
    if (!empty($GLOBALS['cd_before_delete_option'])) ($GLOBALS['cd_before_delete_option'])($k);
    if (!array_key_exists($k, $GLOBALS['cd_options'])) return false;
    unset($GLOBALS['cd_options'][$k]);
    return true;
}
function wp_parse_args($a, $d = []) { return array_merge($d, (array)$a); }

function wp_cache_delete($k, $g = '') { return true; }
function get_transient($k) {
    $t = $GLOBALS['cd_transients'][$k] ?? null;
    return ($t && $t['exp'] > time()) ? $t['v'] : false;
}
function set_transient($k, $v, $ttl = 0) { $GLOBALS['cd_transients'][$k] = ['v' => $v, 'exp' => time() + ($ttl ?: 86400)]; return true; }
function delete_transient($k) { unset($GLOBALS['cd_transients'][$k]); return true; }

// Faithful copies of the WP behaviors the plugin depends on.
function wp_strip_all_tags($text, $remove_breaks = false) {
    $text = preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', (string)$text);
    $text = strip_tags($text);
    if ($remove_breaks) $text = preg_replace('/[\r\n\t ]+/', ' ', $text);
    return trim($text);
}
function strip_shortcodes($c) { return preg_replace('/\[\/?(?:gallery|embed|audio|video|playlist|my_sc)\b[^\]]*\]/i', '', (string)$c); }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function sanitize_text_field($s) { return trim(preg_replace('/[\r\n\t ]+/', ' ', wp_strip_all_tags((string)$s))); }
function sanitize_textarea_field($s) { return trim(strip_tags((string)$s)); }
function sanitize_key($k) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string)$k)); }
function absint($n) { return abs((int)$n); }
function wp_json_encode($v) { return json_encode($v); }
function wp_slash($v) { return is_array($v) ? array_map('wp_slash', $v) : (is_string($v) ? addslashes($v) : $v); }
function wp_unslash($v) { return is_array($v) ? array_map('wp_unslash', $v) : (is_string($v) ? stripslashes($v) : $v); }
function esc_html($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8', false); } // like WP: an existing entity isn't encoded again
function esc_attr($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function esc_textarea($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function esc_url($s) { return (string)$s; }
function number_format_i18n($n, $d = 0) { return number_format((float)$n, (int)$d); } // 2.8.0: the "first N words" lines
function admin_url($p = '') { return 'https://example.test/wp-admin/' . $p; }
function plugin_dir_url($f) { return 'https://example.test/wp-content/plugins/copydesk/'; }
function current_time($t) { return gmdate('Y-m-d H:i:s'); }
function wp_date($fmt, $ts = null) { return gmdate($fmt, $ts ?? time()); }
function get_date_from_gmt($d, $fmt = 'Y-m-d H:i:s') { return gmdate($fmt, strtotime($d . ' UTC')); }
function human_time_diff($from, $to = 0) { $m = max(1, (int)round((($to ?: time()) - $from) / 60)); return $m . ' min'; }
function current_user_can($cap) { return !empty($GLOBALS['cd_caps'][$cap]); }
function get_current_user_id() { return $GLOBALS['cd_user_id'] ?? 1; }
// Users (2.6.2 request log): [id] => ['roles' => [...], 'display_name' => '…'].
$GLOBALS['cd_users'] = [1 => ['roles' => ['administrator'], 'display_name' => 'Site Admin']];
function get_userdata($id) {
    $u = $GLOBALS['cd_users'][(int)$id] ?? null;
    return $u ? (object)($u + ['ID' => (int)$id]) : false;
}

// WP-Cron (Action Scheduler stubs live in the suites that need them).
function wp_next_scheduled($hook, $args = []) {
    foreach ($GLOBALS['cd_sched'] as $e) if ($e['hook'] === $hook && $e['args'] === $args) return $e['ts'];
    return false;
}
function wp_schedule_single_event($ts, $hook, $args = []) { $GLOBALS['cd_sched'][] = ['ts' => $ts, 'hook' => $hook, 'args' => $args]; return true; }
function wp_unschedule_hook($hook) {
    $GLOBALS['cd_unscheduled'][] = $hook;
    $GLOBALS['cd_sched'] = array_values(array_filter($GLOBALS['cd_sched'], function ($e) use ($hook) { return $e['hook'] !== $hook; }));
    return 0;
}

// ------------------------------------------------------------------ AJAX ---
// wp_send_json_*() and a failed check_ajax_referer() end the request in WP;
// here they throw, and cd_ajax() turns that into ['payload', 'status'].
class CD_Json_Exit extends Exception {
    public $payload; public $status;
    public function __construct($payload, $status = null) { parent::__construct('json exit'); $this->payload = $payload; $this->status = $status; }
}
function wp_send_json_success($data = null, $status = null) { throw new CD_Json_Exit(['success' => true, 'data' => $data], $status); }
function wp_send_json_error($data = null, $status = null) { throw new CD_Json_Exit(['success' => false, 'data' => $data], $status); }
function check_ajax_referer($action, $arg = false) {
    $GLOBALS['cd_last_nonce_action'] = $action;
    if (!$GLOBALS['cd_nonce_ok']) throw new CD_Json_Exit(-1, 403);
    return 1;
}
function cd_ajax($method, array $post) {
    $_POST = $post;
    try { cd_call($method); } catch (CD_Json_Exit $e) { return ['payload' => $e->payload, 'status' => $e->status]; }
    return null;
}

// ------------------------------------------------------------ post + meta ---
class WP_Post {
    public $ID; public $post_title = ''; public $post_content = ''; public $post_type = 'post';
    public $post_password = ''; public $post_status = 'draft'; public $post_author = 0; public $post_date_gmt = '';
    public function __construct(array $a) { foreach ($a as $k => $v) $this->$k = $v; }
}
function cd_add_post(array $a) { $p = new WP_Post($a); $GLOBALS['cd_posts'][$p->ID] = $p; return $p; }
function get_post($id) { return $GLOBALS['cd_posts'][(int)$id] ?? null; }
function get_post_field($f, $id) { $p = get_post($id); return $p ? $p->$f : ''; }
function get_post_meta($id, $k, $single = false) { return $GLOBALS['cd_meta'][(int)$id][$k] ?? ''; }
// Like WP: update_metadata() wp_unslash()es the value it is given. With
// $GLOBALS['cd_meta_utf8mb3'] on, a value holding a character outside the
// BMP (an emoji) is refused — false, nothing stored — as wpdb refuses it for
// an older site's utf8mb3 postmeta table (2.5.0). cd_meta_refuse_all refuses
// every write (a database that's gone away); cd_meta_refuse_keys, writes to
// the keys it lists.
function update_post_meta($id, $k, $v) {
    if (!empty($GLOBALS['cd_meta_refuse_all']) || in_array($k, (array)($GLOBALS['cd_meta_refuse_keys'] ?? []), true)) return false;
    if (!empty($GLOBALS['cd_meta_utf8mb3']) && preg_match('/[\x{10000}-\x{10FFFF}]/u', serialize($v))) return false;
    $GLOBALS['cd_meta'][(int)$id][$k] = wp_unslash($v);
    return true;
}
function delete_post_meta($id, $k) { unset($GLOBALS['cd_meta'][(int)$id][$k]); return true; }

// -------------------------------------------------------------- WP_Error ---
class WP_Error {
    private $code; private $message; private $data;
    public function __construct($code = '', $message = '', $data = '') { $this->code = $code; $this->message = $message; $this->data = $data; }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}
function is_wp_error($x) { return $x instanceof WP_Error; }

// ------------------------------------------------------------------ HTTP ---
// Script replies with cd_http_reply(); each wp_remote_post() consumes one.
// $delay_ms makes that reply arrive late (for elapsed-time retry rules).
function cd_http_reply($code, $body, $delay_ms = 0) { $GLOBALS['cd_http'][] = ['code' => $code, 'body' => is_string($body) ? $body : json_encode($body), 'delay_ms' => $delay_ms]; }
function cd_http_fail($msg) { $GLOBALS['cd_http'][] = new WP_Error('http_request_failed', $msg); }
function wp_remote_post($url, $args) {
    $GLOBALS['cd_http_log'][] = ['url' => $url, 'args' => $args];
    cd_http_spy($url, $args);
    $r = array_shift($GLOBALS['cd_http']);
    if ($r === null) return new WP_Error('http_request_failed', 'No scripted reply');
    if (is_array($r) && !empty($r['delay_ms'])) usleep((int)$r['delay_ms'] * 1000);
    return $r;
}
// Optional spy: called with (url, args) on every wp_remote_post(), before the reply.
$GLOBALS['cd_on_http'] = null;
function cd_http_spy($url, $args) { if ($GLOBALS['cd_on_http']) ($GLOBALS['cd_on_http'])($url, $args); }
function wp_remote_retrieve_response_code($r) { return is_array($r) ? $r['code'] : 0; }
function wp_remote_retrieve_body($r) { return is_array($r) ? $r['body'] : ''; }

// ------------------------------------------------------------------ wpdb ---
class CD_Fake_WPDB {
    public $prefix = 'wp_';
    public $inserts = [];
    public $month_spend = 0;
    public $col = [];      // what get_col() returns
    public $col_sql = [];  // every get_col() query
    public $postmeta = 'wp_postmeta';
    public $last_error = '';
    public $insert_id = 0;
    /**
     * 2.9.0: cd_sql() backs the cost table with in-memory SQLite, so a suite
     * can read back what the plugin wrote (the request log, the usual times,
     * the migration). Off, every read returns the stubs above, as before.
     */
    public $pdo = null;
    public $sql = [];      // every query run in SQLite
    public function get_col($q) {
        if (!$this->pdo) { $this->col_sql[] = $q; return $this->col; }
        if (preg_match('/^SHOW COLUMNS FROM `?(\w+)`?/i', $q, $m)) {
            return array_map(function ($r) { return $r['name']; }, $this->run("PRAGMA table_info({$m[1]})")->fetchAll(PDO::FETCH_ASSOC));
        }
        return $this->run($q)->fetchAll(PDO::FETCH_COLUMN, 0);
    }
    public function insert($table, $data, $fmt = null) {
        $this->inserts[] = ['table' => $table, 'data' => $data, 'fmt' => $fmt];
        if (!$this->pdo) return 1;
        $cols = array_keys($data);
        $st = $this->pdo->prepare('INSERT INTO ' . $table . ' (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')');
        try { $st->execute(array_values($data)); } catch (PDOException $e) { $this->last_error = $e->getMessage(); return false; }
        $this->insert_id = (int)$this->pdo->lastInsertId();
        return 1;
    }
    public function update($table, $data, $where, $fmt = null, $wfmt = null) {
        if (!$this->pdo) return 1;
        $set = implode(', ', array_map(function ($k) { return "$k = ?"; }, array_keys($data)));
        $w   = implode(' AND ', array_map(function ($k) { return "$k = ?"; }, array_keys($where)));
        $this->sql[] = "UPDATE $table SET $set WHERE $w";
        $st = $this->pdo->prepare("UPDATE $table SET $set WHERE $w");
        $st->execute(array_merge(array_values($data), array_values($where)));
        return $st->rowCount();
    }
    public function prepare($q, ...$a) {
        if (!$this->pdo) return $q;
        if (count($a) === 1 && is_array($a[0])) $a = $a[0];
        $i = 0;
        return preg_replace_callback('/%%|%[dfs]/', function ($m) use (&$i, $a) {
            if ($m[0] === '%%') return '%';
            $v = $a[$i++] ?? null;
            if ($m[0] === '%d') return (string)(int)$v;
            if ($m[0] === '%f') return (string)(float)$v;
            return $this->pdo->quote((string)$v);
        }, $q);
    }
    public function get_var($q) {
        if (!$this->pdo) return $this->month_spend;
        if (preg_match("/^SHOW TABLES LIKE '(.*)'$/i", $q, $m)) {
            return $this->run('SELECT name FROM sqlite_master WHERE type = \'table\' AND name = ' . $this->pdo->quote($m[1]))->fetchColumn() ?: null;
        }
        $v = $this->run($q)->fetchColumn();
        // A budget test's spend from rows it didn't write.
        if (stripos($q, 'SUM(cost_micros)') !== false) $v = (int)$v + (int)$this->month_spend;
        return $v === false ? null : $v;
    }
    public function get_results($q, $o = null) {
        if (!$this->pdo) return [];
        $rows = $this->run($q)->fetchAll(PDO::FETCH_ASSOC);
        return $o === ARRAY_A ? $rows : array_map(function ($r) { return (object)$r; }, $rows);
    }
    public function query($q) { if (!$this->pdo) return 0; return $this->run($q)->rowCount(); }
    public function get_charset_collate() { return ''; }
    public function esc_like($s) { return $s; }
    private function run($q) { $this->sql[] = $q; return $this->pdo->query($q); }
}
$GLOBALS['wpdb'] = new CD_Fake_WPDB();

/**
 * 2.9.0: back the cost table with in-memory SQLite (see CD_Fake_WPDB), at
 * schema $level: 3 = 2.9.0's columns, 2 = up to `kind`, 1 = the first ones.
 * Records the matching ogm_eqa_db_version (cd_reset() clears options: call
 * it after). Rows go with the next cd_sql() call.
 */
function cd_sql($level = 3) {
    $db = $GLOBALS['wpdb'];
    $db->pdo = new PDO('sqlite::memory:');
    $db->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true); // as MySQL returns them
    $cols = ['id INTEGER PRIMARY KEY AUTOINCREMENT', "created_gmt TEXT NOT NULL", "provider TEXT NOT NULL DEFAULT ''", "model TEXT NOT NULL DEFAULT ''",
             'post_id INTEGER NOT NULL DEFAULT 0', 'input_tokens INTEGER NOT NULL DEFAULT 0', 'output_tokens INTEGER NOT NULL DEFAULT 0', 'cost_micros INTEGER DEFAULT NULL'];
    if ($level >= 2) $cols[] = "kind TEXT NOT NULL DEFAULT 'scan'";
    if ($level >= 3) {
        array_push($cols, "effort TEXT NOT NULL DEFAULT ''", "outcome TEXT NOT NULL DEFAULT ''", "started_by TEXT NOT NULL DEFAULT ''", 'user_id INTEGER NOT NULL DEFAULT 0',
            "fp TEXT NOT NULL DEFAULT ''", "tier TEXT NOT NULL DEFAULT ''", 'think_tokens INTEGER DEFAULT NULL', 'took_secs INTEGER DEFAULT NULL',
            'queued_secs INTEGER DEFAULT NULL', 'ai_secs INTEGER DEFAULT NULL', 'wait_secs REAL DEFAULT NULL');
    }
    $db->pdo->exec('CREATE TABLE wp_ogm_eqa_costs (' . implode(', ', $cols) . ')');
    update_option('ogm_eqa_db_version', (string)$level);
}

/** Every row of the cost table, oldest first (cd_sql() mode). */
function cd_rows() {
    return $GLOBALS['wpdb']->pdo->query('SELECT * FROM wp_ogm_eqa_costs ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
}

require getenv('CD_SRC') ?: dirname(__DIR__) . '/copydesk.php'; // CD_SRC: a mutated copy (mutation testing)

// --------------------------------------------------------------- helpers ---
/** Call any (private) static method of the plugin class. */
function cd_call($method, ...$args) {
    // (Private methods are invokable via reflection without setAccessible() since PHP 8.1.)
    return (new ReflectionMethod('OGM_Editorial_QA', $method))->invoke(null, ...$args);
}

$GLOBALS['cd_pass'] = 0; $GLOBALS['cd_fail'] = 0;
function check($ok, $label, $detail = '') {
    if ($ok) { $GLOBALS['cd_pass']++; return; }
    $GLOBALS['cd_fail']++;
    echo "FAIL: $label" . ($detail !== '' ? " — $detail" : '') . "\n";
}
function cd_done($suite) {
    printf("%s: %d passed, %d failed\n", $suite, $GLOBALS['cd_pass'], $GLOBALS['cd_fail']);
    exit($GLOBALS['cd_fail'] ? 1 : 0);
}
/**
 * Filters every test starts with. Most suites exercise the direct request
 * path, so OpenAI background mode is off unless a test turns it on
 * (background_test.php and check_test.php do).
 */
function cd_default_filters() {
    return ['ogm_eqa_background' => function ($on) { return false; }];
}
$GLOBALS['cd_filters'] = cd_default_filters();

/** Reset per-test mutable state. */
function cd_reset() {
    $GLOBALS['cd_options'] = []; $GLOBALS['cd_meta'] = []; $GLOBALS['cd_posts'] = [];
    $GLOBALS['cd_transients'] = []; $GLOBALS['cd_http'] = []; $GLOBALS['cd_http_log'] = [];
    $GLOBALS['cd_caps'] = ['edit_post' => true, 'edit_others_posts' => true, 'manage_options' => true];
    $GLOBALS['cd_filters'] = cd_default_filters(); $GLOBALS['cd_nonce_ok'] = true; $_POST = [];
    $GLOBALS['cd_before_delete_option'] = null;
    $GLOBALS['cd_on_http'] = null; $GLOBALS['cd_meta_utf8mb3'] = false; $GLOBALS['cd_meta_refuse_all'] = false; $GLOBALS['cd_meta_refuse_keys'] = [];
    $GLOBALS['cd_sched'] = []; $GLOBALS['cd_unscheduled'] = [];
    $GLOBALS['cd_user_id'] = 1; $GLOBALS['cd_users'] = [1 => ['roles' => ['administrator'], 'display_name' => 'Site Admin']];
    $GLOBALS['wpdb']->inserts = []; $GLOBALS['wpdb']->month_spend = 0;
    $GLOBALS['wpdb']->col = []; $GLOBALS['wpdb']->col_sql = [];
    $GLOBALS['wpdb']->pdo = null; $GLOBALS['wpdb']->sql = []; // 2.9.0: cd_sql() again to use SQLite
    $GLOBALS['cd_dbdelta_off'] = false; $GLOBALS['cd_dbdelta_calls'] = 0;
    cd_new_request();
}

/** A new PHP request: the class's per-request state starts over (one rescue per request, 2.6.3). */
function cd_new_request() {
    if (!class_exists('OGM_Editorial_QA', false)) return;
    foreach (['resent', 'backstop'] as $k) { // 2.7.1: and the cron-backstop flag
        $p = new ReflectionProperty('OGM_Editorial_QA', $k);
        if (PHP_VERSION_ID < 80100) $p->setAccessible(true); // a no-op since 8.1, deprecated in 8.5
        $p->setValue(null, false);
    }
}
