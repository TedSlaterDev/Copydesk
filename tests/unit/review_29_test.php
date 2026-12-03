<?php
/**
 * The review of 2.8.0 and 2.9.0 (fixes in 2.8.1 and 2.9.1). Each case
 * fails on the 2.9.0 build:
 *  - the post's list of checks keeps enough entries for the all-checks
 *    cap, so a limit of 7 or more still stops, and quick re-checks can't
 *    push a counted check out early (2.8.1);
 *  - a lock the page releases seconds into a request doesn't make the
 *    check free (2.8.1), while a run cut off after half a minute still
 *    does, as in 2.8.0;
 *  - two requests moving the old records in at once move each entry once
 *    (2.9.1);
 *  - the old log or times written again after the move, by a request
 *    still running 2.8.0's code, are moved in by the Costs page (2.9.1).
 * (The classic editor's Text-tab case is in admin_js_test.js.)
 * Run: php tests/unit/review_29_test.php   (or bash tests/run.sh)
 */
require dirname(__DIR__) . '/bootstrap.php';

$GLOBALS['cd_gets'] = [];
function wp_remote_get($url, $args = []) { $r = array_shift($GLOBALS['cd_gets']); return $r ?: new WP_Error('http_request_failed', 'No scripted GET'); }
function selected($a, $b, $echo = true) { return ''; }
if (!function_exists('add_query_arg')) { function add_query_arg(...$a) { return is_string($a[1] ?? null) ? $a[1] : ''; } }
if (!function_exists('wp_die')) { function wp_die($m = '') { throw new Exception('wp_die: ' . $m); } }

const T = 'wp_ogm_eqa_costs';
const STORY = "<p>The council voted 5-2 on Tuesday to approve the parking ordinance, according to meeting minutes released Wednesday.</p>\n<p>The new fee starts in March and applies to every downtown meter, officials said at the meeting.</p>\n<p>“This is long overdue,” Mayor Jane Doe said, adding that revenue would go to street repairs.</p>";

function setup(array $s = []) {
    cd_reset();
    cd_sql(3);
    update_option('ogm_eqa_version', OGM_EQA_VERSION);
    update_option('ogm_eqa_db_version', '3');
    update_option('ogm_eqa_settings', $s + ['provider' => 'openai', 'openai_api_key' => 'k', 'openai_model' => 'gpt-6-luna',
        'notes_enabled' => 1, 'post_types' => ['post']]);
    cd_add_post(['ID' => 42, 'post_title' => 'Council approves parking fee', 'post_content' => STORY, 'post_type' => 'post', 'post_status' => 'draft', 'post_author' => 1]);
}
function reply($text, $in = 100, $out = 10) { return ['code' => 200, 'body' => json_encode(['id' => 'resp_x', 'status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $text]]]], 'usage' => ['input_tokens' => $in, 'output_tokens' => $out]])]; }
function typos_ok() { return reply('{"issues":[]}'); }
function notes_one() { return reply(json_encode(['notes' => [['type' => 'source', 'paragraph' => 1, 'note' => 'Link the meeting minutes so readers can check the vote.', 'why' => 'Primary source.']]])); }
function start(array $extra = []) { return cd_ajax('ajax_check', $extra + ['nonce' => 'n', 'post_id' => 42]); }
function part($part, $check_id) { return cd_ajax('ajax_check_' . $part, ['nonce' => 'n', 'post_id' => 42, 'check_id' => $check_id]); }
/** A click: start, then every part that runs. Returns the start's data (empty when refused). */
function click(array $extra = []) {
    $s = start($extra);
    $d = !empty($s['payload']['success']) ? (array)($s['payload']['data'] ?? []) : [];
    foreach ((array)($d['parts'] ?? []) as $p => $how) {
        if ($how === 'run') part($p, (string)$d['check_id']);
    }
    return $d;
}
function edit($n) { $GLOBALS['cd_posts'][42]->post_content = STORY . "<p>Update $n: the vote was confirmed.</p>"; }
function checks() { $c = get_post_meta(42, '_ogm_eqa_checks', true); return is_array($c) ? $c : []; }
function limit() { return cd_call('limit_state', 42, OGM_Editorial_QA::settings(), 1, true); }

/* ======================== the all-checks cap at a limit over 6 (2.8.1) === */
setup(['check_limit' => 10, 'check_window' => 60]);
$full = 0;
for ($i = 1; $i <= 10; $i++) {
    edit("f$i");
    $GLOBALS['cd_http'] = [typos_ok(), notes_one()];
    $d = click(['notes' => 'new']);
    if (($d['parts']['notes'] ?? '') === 'run') $full++;
}
$d = click(['notes' => 'new']);
check($full === 10 && !$d, 'limit 10: ten full checks, the eleventh refused', json_encode([$full, $d]));
$quick = 0;
for ($i = 1; $i <= 30; $i++) {
    edit("q$i");
    $GLOBALS['cd_http'] = [typos_ok()];
    $d = click();
    if (($d['parts']['typos'] ?? '') === 'run') $quick++;
}
check($quick === 20 && limit()['all'] === 30, 'limit 10: typo-only re-checks stop at the cap of 30 checks in the window (20 after the ten full ones)', json_encode([$quick, limit()]));
check(count(checks()) === 30, 'limit 10: the post keeps all 30 checks of the window', (string)count(checks()));
edit('n');
$GLOBALS['cd_http'] = [typos_ok(), notes_one()];
$d = click(['notes' => 'new']);
check(!$d && limit()['used'] === 10, 'limit 10: Write new notes still refused — the quick re-checks pushed no counted check out', json_encode(limit()));
check(cd_call('checks_kept', 42, OGM_Editorial_QA::settings()) === 30, 'kept: three times a limit of 10');
setup(['check_limit' => 3]);
check(cd_call('checks_kept', 42, OGM_Editorial_QA::settings()) === 20, 'kept: never fewer than 20 (a limit of 3)');
setup(['check_limit' => 3]);
$GLOBALS['cd_filters']['ogm_eqa_check_limit'] = function ($l) { return 15; };
check(cd_call('checks_kept', 42, OGM_Editorial_QA::settings()) === 45, 'kept: a filtered limit (15) counts too');
// Failure marks: as many as the cap, so a failed check in the window stays free.
setup(['check_limit' => 10]);
for ($i = 1; $i <= 25; $i++) cd_call('mark_check_part', 42, sprintf('%032d', $i), 'typos', true);
$marks = get_post_meta(42, '_ogm_eqa_typos_failed', true);
check(count($marks) === 25 && $marks[0] === sprintf('%032d', 1), 'limit 10: 25 failure marks all kept', (string)count($marks));
for ($i = 26; $i <= 35; $i++) cd_call('mark_check_part', 42, sprintf('%032d', $i), 'typos', true);
$marks = get_post_meta(42, '_ogm_eqa_typos_failed', true);
check(count($marks) === 30 && $marks[0] === sprintf('%032d', 6), 'limit 10: 35 marks → the last 30 kept', (string)count($marks));
setup(['check_limit' => 3]);
for ($i = 1; $i <= 25; $i++) cd_call('mark_check_part', 42, sprintf('%032d', $i), 'typos', true);
$marks = get_post_meta(42, '_ogm_eqa_typos_failed', true);
check(count($marks) === 20 && $marks[0] === sprintf('%032d', 6), 'limit 3: the last 20 marks kept, as before');

/* ========= a lock released while the request still runs (2.8.1) === */
// check_limit 1, direct requests. While check 1's notes request is still
// out, the same browser releases both locks with its own check id (as
// after a 502), asks for the status, and starts another check.
setup(['check_limit' => 1, 'check_window' => 20, 'notes_recheck' => 'new']);
$s1 = start();
$id1 = (string)$s1['payload']['data']['check_id'];
$GLOBALS['second'] = null; $GLOBALS['spied'] = 0;
$GLOBALS['cd_on_http'] = function ($url, $args) use ($id1) {
    $n = ++$GLOBALS['spied'];
    $save = $_POST;
    if ($n === 1) {          // the typos request is out: the notes part starts
        part('notes', $id1);
        array_unshift($GLOBALS['cd_http'], typos_ok());
    } elseif ($n === 2) {    // the notes request is out too
        foreach (['typos', 'notes'] as $p) cd_ajax('ajax_release_lock', ['nonce' => 'n', 'post_id' => 42, 'kind' => $p, 'check_id' => $id1]);
        cd_ajax('ajax_check_status', ['nonce' => 'n', 'post_id' => 42]);
        $GLOBALS['mid'] = limit();
        $GLOBALS['second'] = start();
        array_unshift($GLOBALS['cd_http'], notes_one());
    }
    $_POST = $save;
};
part('typos', $id1);
$GLOBALS['cd_on_http'] = null;
$sec = $GLOBALS['second'];
check(empty($sec['payload']['success']) && $GLOBALS['mid']['used'] === 1, 'released seconds in: the check still counts — the next full check is refused at a limit of 1', json_encode([$GLOBALS['mid'], $sec['payload'] ?? null]));
check(count($GLOBALS['cd_http_log']) === 2, 'released seconds in: no second check sent', (string)count($GLOBALS['cd_http_log']));
check(get_post_meta(42, '_ogm_eqa_typos_failed', true) === '' && get_post_meta(42, '_ogm_eqa_notes_failed', true) === '', 'released seconds in: no failure marks left (the results arrived)');
// A run cut off after half a minute is still free (2.8.0).
setup(['check_limit' => 1, 'check_window' => 20, 'notes_recheck' => 'new']);
$s1 = start();
$id1 = (string)$s1['payload']['data']['check_id'];
foreach (['typos', 'notes'] as $p) update_post_meta(42, '_ogm_eqa_' . $p . '_run', ['id' => $id1, 'done' => false, 't' => microtime(true) - 41]);
$st = cd_ajax('ajax_check_status', ['nonce' => 'n', 'post_id' => 42]);
$d = $st['payload']['data'] ?? [];
check(($d['typos']['status'] ?? '') === 'error' && limit()['used'] === 0 && !limit()['limited'], 'cut off at 41 s: the error shown, and the check doesn\'t count', json_encode([$d['typos']['status'] ?? null, limit()]));
// …and one cut off 5 s in shows the error but counts.
setup(['check_limit' => 1, 'check_window' => 20, 'notes_recheck' => 'new']);
$s1 = start();
$id1 = (string)$s1['payload']['data']['check_id'];
foreach (['typos', 'notes'] as $p) update_post_meta(42, '_ogm_eqa_' . $p . '_run', ['id' => $id1, 'done' => false, 't' => microtime(true) - 5]);
$st = cd_ajax('ajax_check_status', ['nonce' => 'n', 'post_id' => 42]);
$d = $st['payload']['data'] ?? [];
check(($d['typos']['status'] ?? '') === 'error' && strpos((string)($d['notes']['html'] ?? ''), 'stopped before it finished') !== false && limit()['used'] === 1 && limit()['limited'], 'cut off 5 s in: the errors shown, but the check counts', json_encode([$d['typos']['status'] ?? null, limit()]));
check(get_post_meta(42, '_ogm_eqa_typos_failed', true) === '' && get_post_meta(42, '_ogm_eqa_notes_failed', true) === '', 'cut off 5 s in: neither part marked failed');
check(get_post_meta(42, '_ogm_eqa_typos_run', true)['done'] === true && get_post_meta(42, '_ogm_eqa_notes_run', true)['done'] === true, 'cut off 5 s in: both runs closed');

// A run with no start time (left from before 2.7.1) counts as long gone: free.
setup(['check_limit' => 1, 'check_window' => 20, 'notes_recheck' => 'new']);
$s1 = start();
$id1 = (string)$s1['payload']['data']['check_id'];
foreach (['typos', 'notes'] as $p) update_post_meta(42, '_ogm_eqa_' . $p . '_run', ['id' => $id1, 'done' => false]);
cd_ajax('ajax_check_status', ['nonce' => 'n', 'post_id' => 42]);
check(limit()['used'] === 0, 'cut off, no start time kept: free', json_encode(limit()));

/* ======== two requests moving the old records in at once (2.9.1) === */
function old_records() {
    setup();
    update_option('ogm_eqa_db_version', '3');
    $t0 = time() - 3600;
    $ids = [];
    foreach ([0, 40] as $dt) {
        $GLOBALS['wpdb']->insert(T, ['created_gmt' => gmdate('Y-m-d H:i:s', $t0 + $dt), 'provider' => 'openai', 'model' => 'gpt-6-luna', 'post_id' => 42,
            'input_tokens' => 900, 'output_tokens' => 120, 'cost_micros' => 150, 'kind' => 'scan']);
        $ids[] = $GLOBALS['wpdb']->insert_id;
    }
    $e = function ($t, $fp) { return ['t' => $t, 'post' => 42, 'part' => 'typos', 'model' => 'gpt-6-luna', 'effort' => 'low', 'by' => 'editor', 'uid' => 5, 'fp' => $fp,
        'took' => 6, 'waited' => 1, 'oa' => 4, 'tier' => 'default', 'in' => 900, 'out' => 120, 'think' => 30, 'end' => 'completed']; };
    update_option('ogm_eqa_request_log', [$e($t0 + 41, 'bbbbbbbbbbbb'), $e($t0 + 1, 'aaaaaaaaaaaa')]);
    update_option('ogm_eqa_timings', ['typos' => [['m' => 'gpt-6-luna', 'e' => 'low', 's' => 5.5], ['m' => 'gpt-6-luna', 'e' => 'low', 's' => 4.0]]]);
    return $ids;
}
old_records();
// This request has read both options; before its delete, the other request moves them, start to end.
$GLOBALS['raced'] = false;
$GLOBALS['cd_before_delete_option'] = function ($k) {
    if ($GLOBALS['raced'] || $k !== 'ogm_eqa_request_log') return;
    $GLOBALS['raced'] = true;
    cd_call('migrate_request_records');
};
cd_call('migrate_request_records');
$GLOBALS['cd_before_delete_option'] = null;
$rows = cd_rows();
check($GLOBALS['raced'] && count($rows) === 2, 'moving at once: each entry moved once — no second, $0 copy of each request', json_encode(array_column($rows, 'fp')));
check(count(array_filter($rows, function ($r) { return $r['outcome'] === 'completed' && $r['wait_secs'] !== null; })) === 2, 'moving at once: both rows joined and timed', json_encode($rows));
check(get_option('ogm_eqa_request_log', 'gone') === 'gone' && get_option('ogm_eqa_timings', 'gone') === 'gone', 'moving at once: both options gone');
// The other request took only the times: this one moves the log, and takes no times from it.
old_records();
$GLOBALS['raced'] = false;
$GLOBALS['cd_before_delete_option'] = function ($k) {
    if ($GLOBALS['raced'] || $k !== 'ogm_eqa_timings') return;
    $GLOBALS['raced'] = true;
    $tim = get_option('ogm_eqa_timings');
    delete_option('ogm_eqa_timings');
    $GLOBALS['taken'] = $tim;
};
cd_call('migrate_request_records');
$GLOBALS['cd_before_delete_option'] = null;
$rows = cd_rows();
check(count($rows) === 2 && count(array_filter($rows, function ($r) { return $r['outcome'] === 'completed'; })) === 2 && !array_filter($rows, function ($r) { return $r['wait_secs'] !== null; }),
    'times taken by the other request: the log joined here, and no times made up from it', json_encode($rows));

/* ========= old records written again after the move (2.9.1) === */
setup();
$t = time() - 30;
// A 2.8.0 request still running at the update writes its row (no outcome) and its old log entry and time.
$GLOBALS['wpdb']->insert(T, ['created_gmt' => gmdate('Y-m-d H:i:s', $t), 'provider' => 'openai', 'model' => 'gpt-6-luna', 'post_id' => 42,
    'input_tokens' => 900, 'output_tokens' => 120, 'cost_micros' => 150, 'kind' => 'scan']);
update_option('ogm_eqa_request_log', [['t' => $t + 1, 'post' => 42, 'part' => 'typos', 'model' => 'gpt-6-luna', 'effort' => 'low', 'by' => 'editor', 'uid' => 5,
    'fp' => 'cccccccccccc', 'took' => 6, 'waited' => 1, 'oa' => 4, 'tier' => 'default', 'in' => 900, 'out' => 120, 'think' => 30, 'end' => 'completed']]);
update_option('ogm_eqa_timings', ['typos' => [['m' => 'gpt-6-luna', 'e' => 'low', 's' => 6.0]]]);
OGM_Editorial_QA::maybe_upgrade();
check(is_array(get_option('ogm_eqa_request_log')), 'leftovers: an admin page doesn\'t look for them (schema 3 recorded)');
ob_start(); OGM_Editorial_QA::render_costs_page(); $h = ob_get_clean();
$rows = cd_rows();
check(count($rows) === 1 && $rows[0]['outcome'] === 'completed' && $rows[0]['fp'] === 'cccccccccccc' && (float)$rows[0]['wait_secs'] === 6.0, 'leftovers: the Costs page moves them onto the request\'s row', json_encode($rows));
check(strpos($h, 'cccccccccccc') !== false, 'leftovers: …and lists the request');
check(get_option('ogm_eqa_request_log', 'gone') === 'gone' && get_option('ogm_eqa_timings', 'gone') === 'gone' && get_transient('ogm_eqa_db_migrating') === false, 'leftovers: options gone, lock released');
// A log entry left with no times option: no time made up from the log (the 2.8.0 request kept none).
setup();
$GLOBALS['wpdb']->insert(T, ['created_gmt' => gmdate('Y-m-d H:i:s', $t), 'provider' => 'openai', 'model' => 'gpt-6-luna', 'post_id' => 42,
    'input_tokens' => 900, 'output_tokens' => 120, 'cost_micros' => 150, 'kind' => 'scan']);
update_option('ogm_eqa_request_log', [['t' => $t + 1, 'post' => 42, 'part' => 'typos', 'model' => 'gpt-6-luna', 'effort' => 'low', 'fp' => 'dddddddddddd', 'took' => 6, 'oa' => 4, 'in' => 900, 'out' => 120, 'end' => 'completed']]);
ob_start(); OGM_Editorial_QA::render_costs_page(); ob_end_clean();
$rows = cd_rows();
check(count($rows) === 1 && $rows[0]['fp'] === 'dddddddddddd' && $rows[0]['wait_secs'] === null, 'leftover log alone: joined, with no time from it', json_encode($rows));
// Nothing left: the Costs page writes nothing.
setup();
ob_start(); OGM_Editorial_QA::render_costs_page(); ob_end_clean();
check(cd_rows() === [] && get_transient('ogm_eqa_db_migrating') === false, 'no leftovers: nothing written, no lock taken');
// The table not yet at schema 3 (its columns couldn't be added): the options stay for the upgrade.
cd_reset();
cd_sql(2);
update_option('ogm_eqa_version', OGM_EQA_VERSION);
update_option('ogm_eqa_db_version', '2');
update_option('ogm_eqa_settings', ['provider' => 'openai', 'openai_api_key' => 'k', 'openai_model' => 'gpt-6-luna', 'post_types' => ['post']]);
update_option('ogm_eqa_timings', ['typos' => [['m' => 'gpt-6-luna', 'e' => 'low', 's' => 6.0]]]);
$GLOBALS['cd_dbdelta_off'] = true;
ob_start(); OGM_Editorial_QA::render_costs_page(); ob_end_clean();
check(get_option('ogm_eqa_db_version') === '2' && is_array(get_option('ogm_eqa_timings')), 'schema 2 (upgrade refused): the Costs page leaves the old times for the upgrade');
$GLOBALS['cd_dbdelta_off'] = false;
// Another request is moving them: left alone.
setup();
update_option('ogm_eqa_timings', ['typos' => [['m' => 'gpt-6-luna', 'e' => 'low', 's' => 6.0]]]);
set_transient('ogm_eqa_db_migrating', 'other', 300);
ob_start(); OGM_Editorial_QA::render_costs_page(); ob_end_clean();
check(is_array(get_option('ogm_eqa_timings')), 'leftovers while another request holds the lock: left for it');

cd_done('review_29_test');
