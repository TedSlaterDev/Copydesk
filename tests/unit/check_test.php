<?php
/**
 * The Copydesk box's check flow (2.0.0): start → parts → status. Preflight,
 * what each part does (run / reuse / attach / off / short), the per-post
 * limit and what counts toward it, check ids and run-once parts, the
 * prompt's grammar scope, the box markup, settings, the admin menu, and the
 * upgrade from 1.x.
 * Run: php tests/unit/check_test.php   (or bash tests/run.sh)
 */
require dirname(__DIR__) . '/bootstrap.php';

$GLOBALS['cd_gets'] = [];
function wp_remote_get($url, $args = []) { $r = array_shift($GLOBALS['cd_gets']); return $r ?: new WP_Error('http_request_failed', 'none'); }
function selected($a, $b, $echo = true) { return ''; }
$GLOBALS['cd_menu'] = [];
function add_menu_page(...$a) { $GLOBALS['cd_menu'][] = ['menu', $a]; return 'toplevel_page_' . $a[3]; }
function add_submenu_page(...$a) { $GLOBALS['cd_menu'][] = ['sub', $a]; return 'copydesk_page_' . $a[4]; }
class CD_Redirect extends Exception {}
function wp_safe_redirect($to) { throw new CD_Redirect($to); }

const STORY = "<p>The council voted 5-2 on Tuesday to approve the parking ordinance, according to meeting minutes released Wednesday.</p>\n<p>The new fee starts in March and applies to every downtown meter, officials said at the meeting.</p>\n<p>“This is long overdue,” Mayor Jane Doe said, adding that revenue would go to street repairs.</p>";
function story(array $over = []) { return cd_add_post($over + ['ID' => 42, 'post_title' => 'Council approves parking fee', 'post_content' => STORY, 'post_type' => 'post', 'post_status' => 'draft']); }
function setup(array $s = []) {
    cd_reset();
    update_option('ogm_eqa_db_version', '2');
    // 2.8.0: these cases are about checks that write new notes every time
    // (the 2.0–2.7 behaviour, now the 'new' setting); recheck_test.php covers 'keep'.
    update_option('ogm_eqa_settings', $s + ['provider' => 'openai', 'openai_api_key' => 'k', 'openai_model' => 'gpt-6-luna',
        'anthropic_api_key' => 'ak', 'anthropic_model' => 'claude-haiku-5-5', 'notes_enabled' => 1, 'post_types' => ['post'], 'notes_recheck' => 'new']);
}
function typos_ok() { return ['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"issues":[]}']]]], 'usage' => ['input_tokens' => 100, 'output_tokens' => 10]]; }
function notes_ok() { return ['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"notes":[]}']]]], 'usage' => ['input_tokens' => 100, 'output_tokens' => 10]]; }
function start($id = 42) { return cd_ajax('ajax_check', ['nonce' => 'n', 'post_id' => $id]); }
function part($part, $check_id, $id = 42) { return cd_ajax('ajax_check_' . $part, ['nonce' => 'n', 'post_id' => $id, 'check_id' => $check_id]); }
function status($id = 42) { return cd_ajax('ajax_check_status', ['nonce' => 'n', 'post_id' => $id]); }
function checks($id = 42) { $c = get_post_meta($id, '_ogm_eqa_checks', true); return is_array($c) ? $c : []; }
/** A full click: start, then every part that runs (typos reply, then notes reply, as scripted). */
function click($id = 42) {
    $s = start($id);
    $d = $s['payload']['data'] ?? [];
    $out = ['start' => $s, 'id' => (string)($d['check_id'] ?? '')];
    foreach ((array)($d['parts'] ?? []) as $p => $how) {
        if ($how === 'run') $out[$p] = part($p, $out['id'], $id);
    }
    return $out;
}
function age_checks($secs, $id = 42) {
    $c = checks($id);
    foreach ($c as &$e) $e['t'] -= $secs;
    update_post_meta($id, '_ogm_eqa_checks', $c);
}

/* ============================================================ preflight === */
setup();
story();
$GLOBALS['cd_nonce_ok'] = false;
check(start()['payload'] === -1 && $GLOBALS['cd_last_nonce_action'] === 'ogm_eqa_check', 'start: nonce ogm_eqa_check');
$GLOBALS['cd_nonce_ok'] = true;
check(start(999)['status'] === 404, 'start: unknown post → 404');
$GLOBALS['cd_caps']['edit_post'] = false;
check(start()['status'] === 403, 'start: needs edit rights on this post');
$GLOBALS['cd_caps'] = ['edit_post' => true]; // a writer: no edit_others_posts, no manage_options
check(start()['payload']['success'] === true, 'start: a writer with edit rights on the post may check it');

$refusals = [
    'no key'   => [function () { setup(['openai_api_key' => '']); story(); }, 'Add an OpenAI API key'],
    'password' => [function () { setup(); story(['post_password' => 'pw']); }, 'doesn’t check password-protected posts'],
    'auto-draft' => [function () { setup(); story(['post_status' => 'auto-draft']); }, 'Save the post first'],
    'empty'    => [function () { setup(); story(['post_title' => '', 'post_content' => '<!-- wp:paragraph --><p></p><!-- /wp:paragraph -->']); }, 'Save the post first'],
    'budget'   => [function () { setup(['monthly_budget_usd' => 1]); story(); $GLOBALS['wpdb']->month_spend = 1000000; }, 'monthly AI budget of $1.00'],
];
foreach ($refusals as $what => [$arrange, $msg]) {
    $arrange();
    $r = start();
    check($r['payload']['success'] === false && strpos((string)$r['payload']['data']['message'], $msg) !== false && !checks() && !$GLOBALS['cd_http_log'], "preflight ($what): refused, nothing sent, not counted", json_encode($r['payload']));
}
setup(['provider' => 'anthropic', 'anthropic_api_key' => '']); story();
check(strpos(start()['payload']['data']['message'], 'Add an Anthropic API key') !== false, 'preflight: names the active provider');
setup(); story(['post_type' => 'page']);
check(start()['status'] === 403, 'start: post type not enabled → refused');

/* ============================================================ decisions === */
setup();
story();
$c = click(); // no replies scripted: both parts fail
check($c['start']['payload']['data']['parts'] === ['typos' => 'run', 'notes' => 'run'] && strlen($c['id']) === 32, 'decide: a new post runs both parts');
check($c['typos']['payload']['data']['status'] === 'error' && $c['notes']['payload']['data']['status'] === 'error', 'decide: with no reply scripted, both parts fail and say so');
check(get_post_meta(42, '_ogm_eqa_typos_run', true)['done'] === true && get_post_meta(42, '_ogm_eqa_notes_run', true)['done'] === true, 'a failed part still closes its run');

setup(['check_limit' => 0]);
story();
cd_http_reply(200, typos_ok()); cd_http_reply(200, notes_ok());
$c = click();
check($c['typos']['payload']['data']['status'] === 'clean' && $c['notes']['payload']['data']['status'] === 'done', 'a full check: typos clean, notes done');
$sig = get_post_meta(42, '_ogm_eqa_typos_sig', true);
check(strlen($sig) === 64 && $sig === cd_call('typos_sig', cd_call('settings'), get_post_meta(42, '_ogm_eqa_scanned_hash', true)), 'typos: the signature of what was checked is stored');

$GLOBALS['cd_http_log'] = [];
cd_http_reply(200, notes_ok());
$c = click();
check($c['start']['payload']['data']['parts'] === ['typos' => 'reuse', 'notes' => 'run'] && count($GLOBALS['cd_http_log']) === 1 && strpos($GLOBALS['cd_http_log'][0]['args']['body'], 'editor_notes') !== false, 'unchanged post: typos reused (no request), notes run fresh');
check(count(checks()) === 2, 'a check where only notes run still counts');

// Anything in the signature changes → typos run again.
$variants = [
    'content'    => function () { $GLOBALS['cd_posts'][42]->post_content = STORY . '<p>More.</p>'; },
    'title'      => function () { $GLOBALS['cd_posts'][42]->post_title = 'Council approves parking fees'; },
    'model'      => function () { update_option('ogm_eqa_settings', ['openai_model' => 'gpt-6-sol'] + get_option('ogm_eqa_settings')); },
    'provider'   => function () { update_option('ogm_eqa_settings', ['provider' => 'anthropic'] + get_option('ogm_eqa_settings')); },
    'max tokens' => function () { update_option('ogm_eqa_settings', ['max_output_tokens' => 1500] + get_option('ogm_eqa_settings')); },
    'prompt'     => function () { update_option('ogm_eqa_settings', ['custom_instructions' => 'Only flag misspellings.'] + get_option('ogm_eqa_settings')); },
    'strip HTML' => function () { update_option('ogm_eqa_settings', ['strip_html' => 0] + get_option('ogm_eqa_settings')); $GLOBALS['cd_posts'][42]->post_content = STORY . '<p class="x">Mark-up.</p>'; },
];
$base = get_option('ogm_eqa_settings');
foreach ($variants as $what => $change) {
    update_option('ogm_eqa_settings', $base); story();
    check(start()['payload']['data']['parts']['typos'] === 'reuse', "reuse baseline before '$what'");
    $change();
    check(start()['payload']['data']['parts']['typos'] === 'run', "changed $what → typos run again");
}
update_option('ogm_eqa_settings', $base); story();
update_option('ogm_eqa_settings', ['openai_effort' => 'xhigh'] + $base);
check(start()['payload']['data']['parts']['typos'] === 'reuse', 'a different Effort doesn\'t touch typos (it\'s for notes) → still reused');
update_option('ogm_eqa_settings', $base);
update_post_meta(42, '_ogm_eqa_error', 'last check failed');
check(start()['payload']['data']['parts']['typos'] === 'run', 'a stored error is never "reused"');
delete_post_meta(42, '_ogm_eqa_error');
$rep = get_post_meta(42, '_ogm_eqa_report', true);
delete_post_meta(42, '_ogm_eqa_report');
check(start()['payload']['data']['parts']['typos'] === 'run', 'a matching signature with no stored report is never "reused"');
update_post_meta(42, '_ogm_eqa_report', $rep);
// A direct request still in flight (lock held with its run's id): attach.
update_post_meta(42, '_ogm_eqa_typos_run', ['id' => str_repeat('b', 32), 'done' => false]);
set_transient('ogm_eqa_typos_lock_42', str_repeat('b', 32), 100);
$d = start()['payload']['data'];
check($d['parts']['typos'] === 'attach' && $d['state']['typos']['pending'] === true, 'typos request in flight → attach, shown as pending');
set_transient('ogm_eqa_typos_lock_42', 'someone-else', 100);
$sig = get_post_meta(42, '_ogm_eqa_typos_sig', true);
// (2.1.1) Not in flight and no job: the run was cut off — its error shows, and the click runs the part again.
$d = start()['payload']['data'];
check($d['parts']['typos'] === 'run' && strpos((string)get_post_meta(42, '_ogm_eqa_error', true), 'stopped before it finished') !== false, 'a lock not holding the run\'s id isn\'t "in flight": that run was cut off, so the part runs again', json_encode($d['parts']));
delete_transient('ogm_eqa_typos_lock_42');
foreach (['_ogm_eqa_error', '_ogm_eqa_error_gmt'] as $k) delete_post_meta(42, $k);
update_post_meta(42, '_ogm_eqa_typos_sig', $sig);
$GLOBALS['cd_meta'][42]['_ogm_eqa_checks'] = array_slice(checks(), 0, -1); // that click's count, undone
update_post_meta(42, '_ogm_eqa_notes_run', ['id' => str_repeat('c', 32), 'done' => false]);
set_transient('ogm_eqa_notes_lock_42', str_repeat('c', 32), 100);
check(start()['payload']['data']['parts']['notes'] === 'attach', 'notes request in flight → attach');
delete_transient('ogm_eqa_notes_lock_42');

update_option('ogm_eqa_settings', ['notes_enabled' => 0] + $base);
$GLOBALS['cd_http_log'] = [];
$n = count(checks());
$d = start()['payload']['data'];
check($d['parts'] === ['typos' => 'reuse', 'notes' => 'off'] && $d['check_id'] === '' && count(checks()) === $n && !$GLOBALS['cd_http_log'] && strpos($d['state']['typos']['badge'], 'Clean') !== false, 'notes off + unchanged post: the stored result again — free, uncounted');

update_option('ogm_eqa_settings', $base);
story(['post_content' => '<p>Just one short line.</p>']);
$d = start()['payload']['data'];
check($d['parts']['notes'] === 'short' && strpos($d['messages']['notes'], 'enough here to review') !== false, 'short post: notes skipped with a reason');

/* ================================================================ limit === */
setup(); // defaults: 3 per 20 minutes
story();
for ($i = 1; $i <= 3; $i++) {
    cd_http_reply(200, notes_ok()); // typos reused after the first check; notes always run
    if ($i === 1) array_unshift($GLOBALS['cd_http'], ['code' => 200, 'body' => json_encode(typos_ok()), 'delay_ms' => 0]);
    $c = click();
    check($c['id'] !== '', "limit: check $i of 3 allowed");
}
$n = count($GLOBALS['cd_http_log']);
$r = start();
$d = $r['payload']['data'];
check($r['status'] === 429 && $r['payload']['success'] === false && $d['limited'] === true && count($GLOBALS['cd_http_log']) === $n && count(checks()) === 3, 'limit: the 4th check in 20 minutes is refused (429), nothing sent or counted', json_encode($r));
$first = min(array_column(checks(), 't'));
check($d['retry_at_gmt'] === gmdate('Y-m-d H:i:s', $first + 1200) && $d['retry_in'] >= 1195 && $d['retry_in'] <= 1200, 'limit: retry when the oldest check leaves the window', json_encode($d));
// Same day: just the time. Past midnight: the date too ("Nov 11, 12:19 am").
// The time shown is rounded up to the minute (2.1.1), so it's never early.
$shown = (int) ceil(($first + 1200) / 60) * 60;
$retry_fmt = gmdate('Y-m-d', $shown) === gmdate('Y-m-d') ? 'g:i a' : 'M j, g:i a';
check($d['message'] === 'This post was checked 3 times in the last 20 minutes. You can check it again at ' . gmdate($retry_fmt, $shown) . '.', 'limit: the message', $d['message']);
$st = status()['payload']['data'];
check($st['limit']['limited'] === true && $st['limit']['used'] === 3 && $st['limit']['max'] === 3, 'status: carries the limit');
ob_start(); cd_call('render_meta_box', get_post(42)); $box = ob_get_clean();
check(strpos($box, 'ogm-eqa-check" disabled data-retry-in="') !== false && strpos($box, '<p class="ogm-eqa-limit" role="status" aria-live="polite" tabindex="-1">This post was checked 3 times') !== false, 'box: button off and the limit line shown', $box);
// Free things still work while limited: reuse with notes off.
update_option('ogm_eqa_settings', ['notes_enabled' => 0] + get_option('ogm_eqa_settings'));
$r = start();
check($r['payload']['success'] === true && $r['payload']['data']['parts']['typos'] === 'reuse', 'limited, but nothing would be sent: the stored result still shows');
update_option('ogm_eqa_settings', ['notes_enabled' => 1] + get_option('ogm_eqa_settings'));
// A part can't be re-run to get around it.
$last = end($GLOBALS['cd_meta'][42]['_ogm_eqa_checks'])['id'];
$r = part('notes', $last);
check($r['status'] === 409 && strpos($r['payload']['data']['message'], 'already run') !== false, 'run-once: a finished part of a counted check won\'t run again');
$r = part('typos', $last);
check($r['status'] === 409 && strpos($r['payload']['data']['message'], 'expired') !== false, 'a part the check didn\'t include is refused');
// The window moves on.
age_checks(1200 - 30);
check(start()['status'] === 429, 'limit: still refused 30 s before the oldest check leaves');
age_checks(31);
cd_http_reply(200, notes_ok());
check(click()['id'] !== '', 'limit: allowed once the oldest check is out of the window');
check(count(checks()) === 1, 'trim: checks that left the window (and the 10-minute part life) are dropped', (string)count(checks()));

// Lowered limit: wait for enough checks to age out.
setup(['check_limit' => 3]);
story();
$now = time();
update_post_meta(42, '_ogm_eqa_checks', array_map(function ($t) { return ['id' => bin2hex(random_bytes(16)), 't' => $t, 'u' => 1, 'parts' => ['notes']]; }, [$now - 600, $now - 300, $now - 60, $now - 30]));
update_option('ogm_eqa_settings', ['check_limit' => 2] + get_option('ogm_eqa_settings'));
$d = start()['payload']['data'];
check($d['limited'] && $d['retry_at_gmt'] === gmdate('Y-m-d H:i:s', $now - 60 + 1200), 'limit lowered to 2 with 4 in the window: retry when the 2nd-newest leaves (1 left, room for 1 more)', json_encode($d));
$lim = cd_call('limit_state', 42, cd_call('settings'), 1);
check($lim['used'] === 4 && strpos($lim['message'], 'checked 4 times') !== false, 'limit: counts what\'s in the window');

// 0 = no limit; the filter can lift or tighten it per user.
setup(['check_limit' => 0]);
story();
update_post_meta(42, '_ogm_eqa_checks', array_map(function ($i) { return ['id' => bin2hex(random_bytes(16)), 't' => time() - $i, 'u' => 1, 'parts' => ['notes']]; }, range(1, 19)));
cd_http_reply(200, typos_ok()); cd_http_reply(200, notes_ok());
check(click()['id'] !== '', 'limit 0: never refused');
check(count(checks()) === 20, 'trim: at most 20 checks kept');
cd_http_reply(200, notes_ok());
click();
check(count(checks()) === 20, 'trim: still 20 after another');
$GLOBALS['cd_filters']['ogm_eqa_check_limit'] = function ($limit, $post_id, $user_id) { return ($post_id === 42 && $user_id === 1) ? 1 : $limit; };
check(start()['status'] === 429, 'filter ogm_eqa_check_limit: can tighten it for a user');
setup(['check_limit' => 1]);
story();
update_post_meta(42, '_ogm_eqa_checks', [['id' => str_repeat('d', 32), 't' => time(), 'u' => 9, 'parts' => ['notes']]]);
check(start()['status'] === 429, 'the limit is per post: another user\'s check counts');
$GLOBALS['cd_filters']['ogm_eqa_check_limit'] = function ($limit) { return 0; };
check(start()['payload']['success'] === true, 'filter ogm_eqa_check_limit: 0 lifts it');
$GLOBALS['cd_filters']['ogm_eqa_check_limit'] = function () { return -5; };
check(start()['payload']['success'] === true, 'filter: a negative limit means none');
unset($GLOBALS['cd_filters']['ogm_eqa_check_limit']);
setup(['check_limit' => 1]);
story(['ID' => 43]);
update_post_meta(42, '_ogm_eqa_checks', [['id' => str_repeat('d', 32), 't' => time(), 'u' => 1, 'parts' => ['notes']]]);
check(start(43)['payload']['success'] === true, 'the limit is per post: another post\'s checks don\'t count');
check(cd_call('window_text', 20) === '20 minutes' && cd_call('window_text', 1) === 'minute' && cd_call('window_text', 60) === 'hour' && cd_call('window_text', 1440) === '24 hours' && cd_call('window_text', 90) === '90 minutes', 'window wording');

/* ====================================================== parts: check ids === */
setup(['check_limit' => 0]);
story();
foreach (['' => 'missing', 'zz' => 'malformed', str_repeat('f', 32) => 'unknown'] as $bad => $what) {
    $r = part('typos', $bad);
    check($r['status'] === 409 && strpos($r['payload']['data']['message'], 'expired') !== false && !$GLOBALS['cd_http_log'], "part: $what check id → 409, nothing sent");
}
$id = start()['payload']['data']['check_id'];
age_checks(601);
$r = part('typos', $id);
check($r['status'] === 409 && !$GLOBALS['cd_http_log'], 'part: a check over 10 minutes old has expired');
$id = start()['payload']['data']['check_id'];
$r = part('typos', $id, 43);
check($r['status'] === 404, 'part: another post\'s id (and a missing post) → refused');
story(['ID' => 43]);
$r = part('typos', $id, 43);
check($r['status'] === 409, 'part: a check id belongs to its own post');
cd_http_reply(200, typos_ok());
$seen = null;
$GLOBALS['cd_on_http'] = function () use (&$seen) { $seen = $GLOBALS['cd_transients']['ogm_eqa_typos_lock_42']['v'] ?? null; };
$r = part('typos', $id);
$GLOBALS['cd_on_http'] = null;
check($r['payload']['success'] === true && $seen === $id && get_post_meta(42, '_ogm_eqa_typos_run', true) === ['id' => $id, 'done' => true], 'part: runs with the check id as its lock, run recorded and done');
$n = count($GLOBALS['cd_http_log']);
$r = part('typos', $id);
check($r['status'] === 409 && strpos($r['payload']['data']['message'], 'already run') !== false && count($GLOBALS['cd_http_log']) === $n && get_transient('ogm_eqa_typos_lock_42') === false, 'run-once: the same part again → 409, nothing sent, lock released');
check(strpos($GLOBALS['cd_http_log'][0]['args']['body'], 'Today') !== false, 'the typo request carries the date line');
// The two parts of one check don't block each other.
cd_http_reply(200, notes_ok());
$r = part('notes', $id);
check($r['payload']['data']['status'] === 'done', 'run-once is per part: notes for the same check still run');

/* ================================================================ status === */
setup();
story();
$d = status()['payload']['data'];
check($d['pending'] === false && $d['typos']['status'] === 'none' && strpos($d['typos']['html'], 'Not checked yet.') !== false && $d['notes']['status'] === 'none' && $d['limit']['used'] === 0, 'status: a never-checked post', json_encode($d));
check(!$GLOBALS['cd_http_log'], 'status: sends nothing to the provider');
update_post_meta(42, '_ogm_eqa_report', 'No obvious typos detected.');
update_post_meta(42, '_ogm_eqa_issue_count', 0);
update_post_meta(42, '_ogm_eqa_last_scanned_gmt', '2026-11-09 12:00:00');
update_post_meta(42, '_ogm_eqa_scanned_hash', 'old-hash');
$t = status()['payload']['data']['typos'];
check($t['status'] === 'clean' && strpos($t['badge'], 'Clean') !== false && strpos($t['html'], 'No obvious typos detected.') === false && strpos($t['html'], 'changed since this check') !== false && strpos($t['html'], 'Checked Nov 9, 12:00 pm') !== false, 'status: a 1.x report shows as the last check (2.6.0: the Clean pill, no clean line), with the stale warning', $t['html']);
update_post_meta(42, '_ogm_eqa_report', "1. BODY: change 'teh' to 'the'\n2. TITLE: change 'Concil' to 'Council'");
update_post_meta(42, '_ogm_eqa_issue_count', 2);
update_post_meta(42, '_ogm_eqa_cost_micros', 1234);
$t = status()['payload']['data']['typos'];
check($t['status'] === 'issues' && $t['issues'] === 2 && strpos($t['badge'], '2 to fix') !== false && substr_count($t['html'], '<li class="ogm-eqa-fix" data-where=') === 2 && strpos($t['html'], 'AI can be wrong — skip any that aren’t really mistakes.') !== false && strpos($t['html'], 'est. cost $0.0012') !== false, 'status: fixes listed, the pill, the reminder and (for an admin) the cost', $t['html']);
update_post_meta(42, '_ogm_eqa_report', "1. BODY: <img src=x onerror=alert(1)>");
check(strpos(status()['payload']['data']['typos']['html'], '<img') === false, 'status: report text escaped');
update_post_meta(42, '_ogm_eqa_error', 'Provider <b>down</b>.');
update_post_meta(42, '_ogm_eqa_error_gmt', '2026-11-10 09:30:00');
$t = status()['payload']['data']['typos'];
check($t['status'] === 'error' && strpos($t['html'], 'Provider &lt;b&gt;down&lt;/b&gt;.') !== false && strpos($t['html'], '<li') === false && strpos($t['badge'], '>Error<') !== false, 'status: an error replaces the older report', $t['html']);
setup(['notes_enabled' => 0]);
story();
check(status()['payload']['data']['notes'] === null, 'status: notes null when they\'re off');

/* ======================================================== prompt + schema === */
$p = OGM_Editorial_QA::default_typo_instructions();
check(strpos($p, 'Clear grammar errors (type "grammar")') !== false && strpos($p, "its/it's") !== false && strpos($p, 'subject–verb agreement') !== false, 'prompt: clear-cut grammar is in scope');
check(strpos($p, 'never change a name') !== false && strpos($p, 'your knowledge may be out of date') !== false, 'prompt: names are never swapped for other names');
check(strpos($p, '"Youtube"') !== false && strpos($p, 'compound-word') !== false && strpos($p, 'passive voice') !== false, 'prompt: brand styling, compounds and style are out of scope');
check(strpos($p, 'word choice is out of scope') === false, 'prompt: the old blanket word-choice exclusion is gone (its/it\'s is a word choice)');
$ob = cd_call('openai_typo_body', 'TITLE:\nx\n\nBODY:\ny\n', 'gpt-6-luna', 1000, ['effort' => 'low', 'explicit' => false]);
$enum = $ob['text']['format']['schema']['properties']['issues']['items']['properties']['type']['enum'] ?? [];
check(in_array('grammar', $enum, true) && in_array('spelling', $enum, true), 'schema (OpenAI): type grammar allowed', json_encode($enum));
cd_reset();
cd_http_reply(200, ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => '{"issues":[]}']], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
cd_call('call_anthropic_for_typos', "TITLE:\nx\n\nBODY:\ny\n", 'k', 'claude-haiku-5-5', 1000);
$ab = json_decode($GLOBALS['cd_http_log'][0]['args']['body'], true);
$enum = $ab['output_config']['format']['schema']['properties']['issues']['items']['properties']['type']['enum'] ?? [];
check(in_array('grammar', $enum, true), 'schema (Anthropic): type grammar allowed', json_encode($enum));
$r = cd_call('build_report_from_issues', [['location' => 'BODY', 'type' => 'grammar', 'bad' => 'went the store', 'good' => 'went to the store']], "TITLE:\nT\n\nBODY:\nThey went the store.\n");
check($r === "1. BODY: change 'went the store' to 'went to the store'", 'a grammar fix reports like any other', $r);
$r = cd_call('build_report_from_issues', [['location' => 'BODY', 'type' => 'grammar', 'bad' => "Today's date", 'good' => 'x']], "TITLE:\nT\n\nBODY:\nNothing.\n");
check($r === OGM_Editorial_QA::NO_TYPOS, 'a "fix" to the date line (not in the checked text) is dropped; clean wording', $r);
check(cd_call('is_clean_report', 'No obvious typos detected.') && cd_call('is_clean_report', 'No typos or grammar errors found.') && !cd_call('is_clean_report', "1. BODY: No typos or grammar errors found."), 'clean report: both wordings, exact match only');
$m1 = cd_call('typos_material', story(), cd_call('settings'));
check(strpos($m1['text'], 'Today') === false && $m1['hash'] === hash('sha256', $m1['text']), 'the date line is never part of the checked text or its hash');

/* ============================================================== settings === */
$o = OGM_Editorial_QA::sanitize_settings(['check_limit' => '5', 'check_window' => '45', 'trigger_statuses' => ['future'], 'rescan_on_update' => '1']);
check($o['check_limit'] === 5 && $o['check_window'] === 45 && !isset($o['trigger_statuses']) && !isset($o['rescan_on_update']), 'sanitize: limit + window kept; the auto-scan settings dropped', json_encode($o));
$o = OGM_Editorial_QA::sanitize_settings(['check_limit' => '99', 'check_window' => '0']);
check($o['check_limit'] === 20 && $o['check_window'] === 1, 'sanitize: clamped to 0–20 and 1–1440 minutes');
$o = OGM_Editorial_QA::sanitize_settings(['check_limit' => '-3', 'check_window' => '99999']);
check($o['check_limit'] === 0 && $o['check_window'] === 1440, 'sanitize: clamped at the other ends');
$o = OGM_Editorial_QA::sanitize_settings(['check_limit' => '', 'check_window' => 'abc']);
check($o['check_limit'] === 3 && $o['check_window'] === 20, 'sanitize: blank or junk → the defaults');
$o = OGM_Editorial_QA::sanitize_settings(['check_limit' => '0']);
check($o['check_limit'] === 0, 'sanitize: 0 (no limit) is a real choice');
$d = OGM_Editorial_QA::defaults();
check($d['check_limit'] === 3 && $d['check_window'] === 20 && $d['notes_enabled'] === 1 && !isset($d['trigger_statuses']) && !isset($d['rescan_on_update']), 'defaults: 3 per 20 min, notes on, no auto-scan keys');

/* ============================================================ admin menu === */
cd_reset();
OGM_Editorial_QA::admin_menu();
$slugs = array_map(function ($m) { return $m[0] === 'menu' ? [$m[1][3], $m[1][2]] : [$m[1][4], $m[1][3]]; }, $GLOBALS['cd_menu']);
check($slugs === [['ogm-editorial-qa-settings', 'manage_options'], ['ogm-editorial-qa-settings', 'manage_options'], ['ogm-editorial-qa-costs', 'manage_options']], 'menu: Settings (top level) and Costs, admins only; no Reports page', json_encode($slugs));
// 2.7.2: the brand kit's owl as the menu icon — one colour, for WordPress to repaint per colour scheme.
$icon = $GLOBALS['cd_menu'][0][1][5];
$svg  = strpos($icon, 'data:image/svg+xml;base64,') === 0 ? base64_decode(substr($icon, 26), true) : false;
preg_match_all('/ fill="([^"]*)"/', (string)$svg, $fills);
check($svg !== false && strpos($svg, '<svg xmlns="http://www.w3.org/2000/svg"') === 0 && array_unique($fills[1]) === ['#a7aaad'] && substr_count($svg, 'fill-rule="evenodd"') === 1 && strpos($svg, 'M54 14 ') !== false && strpos($svg, 'M240 195 ') !== false && strpos($svg, 'M87 163') === false && strpos($svg, '<circle') === false,
    'menu icon (2.7.2): the owl as a one-colour SVG data URI, the face cut out, no eyebrow or eye highlights', (string)$svg);
if (!function_exists('add_query_arg')) { function add_query_arg(...$a) { return is_string($a[1] ?? null) ? $a[1] : ''; } }
ob_start(); cd_call('render_admin_header', 'ogm-editorial-qa-costs'); $hd = ob_get_clean();
check(preg_match('#<span class="ogm-eqa-mark" aria-hidden="true"><svg viewBox="-6 -6 492 426" width="46" height="40" focusable="false"><path fill="\#244B43" d="M54 14 #', $hd) === 1 && substr_count($hd, 'fill="#D98143"') === 1
    && preg_match('#<h1 class="ogm-eqa-wordmark"><svg viewBox="0 0 515\.1 100\.8" role="img" aria-label="Copydesk" focusable="false"><g fill="\#244B43" transform="translate\(-3\.2 74\)">(<path d="[^"]+"/>){8}</g></svg></h1>#', $hd) === 1
    && strpos($hd, 'The AI copy desk for WordPress — by Orchard Grove Media') !== false && strpos($hd, '5b8c3e') === false,
    'header (2.7.2): the colour owl (hidden from screen readers), the outlined wordmark as the heading, named "Copydesk"; the tagline kept', $hd);
$GLOBALS['pagenow'] = 'admin.php';
$_GET = ['page' => 'ogm-editorial-qa'];
$to = null;
try { OGM_Editorial_QA::redirect_old_reports_page(); } catch (CD_Redirect $e) { $to = $e->getMessage(); }
check($to === 'https://example.test/wp-admin/admin.php?page=ogm-editorial-qa-settings', 'old Reports address → Settings for admins', (string)$to);
$GLOBALS['cd_caps']['manage_options'] = false;
$to = null;
try { OGM_Editorial_QA::redirect_old_reports_page(); } catch (CD_Redirect $e) { $to = $e->getMessage(); }
check($to === 'https://example.test/wp-admin/edit.php', 'old Reports address → Posts for everyone else', (string)$to);
$_GET = ['page' => 'ogm-editorial-qa-costs'];
$to = null;
try { OGM_Editorial_QA::redirect_old_reports_page(); } catch (CD_Redirect $e) { $to = $e->getMessage(); }
check($to === null, 'other pages are left alone');
check(strpos(file_get_contents(dirname(__DIR__, 2) . '/copydesk.php'), "add_action('admin_page_access_denied', [__CLASS__, 'redirect_old_reports_page']);") !== false, 'the redirect runs where WordPress refuses an unknown page (admin_init never runs for one)');
$_GET = [];

$src = file_get_contents(dirname(__DIR__, 2) . '/copydesk.php');
foreach (['ogm_eqa_rescan', 'ogm_eqa_scan_status', 'ogm_eqa_editor_notes', 'ogm_eqa_notes_status', 'ogm_eqa_clear_error', 'ogm_eqa_clear_all_errors'] as $gone) {
    check(strpos($src, "'wp_ajax_$gone'") === false, "removed AJAX action $gone isn't registered");
}
check(strpos($src, "'transition_post_status'") === false && strpos($src, 'manage_posts_columns') === false && strpos($src, 'class OGM_EQA_List_Table') === false, 'no auto-scan trigger, Posts column or Reports table');
foreach (['ogm_eqa_check', 'ogm_eqa_check_typos', 'ogm_eqa_check_notes', 'ogm_eqa_check_status', 'ogm_eqa_release_lock', 'ogm_eqa_refresh_models'] as $a) {
    check(strpos($src, "'wp_ajax_$a'") !== false, "AJAX action $a registered");
}

/* =============================================================== upgrade === */
// 2.9.0: 2.0.0's steps are gone; what settings() worked out from 1.x
// leftovers on every read is written into the saved settings once
// (fold_old_settings()), and the flags go.
function upgrade_from(?array $saved = null, $from = '2.8.0', array $flags = []) {
    cd_reset();
    update_option('ogm_eqa_db_version', $flags['db'] ?? '2');
    if ($from !== '') update_option('ogm_eqa_version', $from);
    if ($saved !== null) update_option('ogm_eqa_settings', $saved);
    if (!empty($flags['notes_off'])) update_option('ogm_eqa_notes_off_default', '1');
    if (!empty($flags['legacy'])) update_option('ogm_eqa_legacy_defaults', '1');
    set_transient('ogm_eqa_db_retry', 1, 3600); // the ledger step isn't under test here
    $GLOBALS['cd_sched'] = [
        ['ts' => time() + 5, 'hook' => 'ogm_eqa_scan_post', 'args' => [3, 0, 0]],
    ];
    cd_call('maybe_upgrade');
}
// A site 2.0.0 left with notes off (never chose): written as notes_enabled 0.
upgrade_from(['provider' => 'openai', 'trigger_statuses' => ['future']], '2.8.0', ['notes_off' => true]);
check(get_option('ogm_eqa_settings') === ['provider' => 'openai', 'trigger_statuses' => ['future'], 'notes_enabled' => 0] && cd_call('settings')['notes_enabled'] === 0, 'fold: a site that never chose keeps notes off, now in its settings', json_encode(get_option('ogm_eqa_settings')));
check(get_option('ogm_eqa_notes_off_default') === false && get_option('ogm_eqa_version') === OGM_EQA_VERSION, 'fold: the flag is gone; version recorded');
check(!$GLOBALS['cd_unscheduled'] && count($GLOBALS['cd_sched']) === 1, 'fold: 1.x scan events left alone (2.0.0 steps removed)');
update_option('ogm_eqa_settings', ['provider' => 'openai', 'notes_enabled' => 1]);
cd_call('maybe_upgrade');
check(get_option('ogm_eqa_settings')['notes_enabled'] === 1, 'fold: runs once (notes turned on later stay on)');

upgrade_from(['provider' => 'openai', 'notes_enabled' => 1], '2.8.0', ['notes_off' => true]);
check(get_option('ogm_eqa_settings') === ['provider' => 'openai', 'notes_enabled' => 1] && get_option('ogm_eqa_notes_off_default') === false, 'fold: a site that chose notes on keeps them on');
upgrade_from(['provider' => 'openai'], '2.8.0');
check(get_option('ogm_eqa_settings') === ['provider' => 'openai'] && cd_call('settings')['notes_enabled'] === 1, 'fold: no flag → settings untouched, notes on by default');

// ≤ 1.3.0 keys: api_key / model were OpenAI's.
upgrade_from(['provider' => 'openai', 'api_key' => 'sk-old', 'model' => 'gpt-4.1-mini'], '');
$saved = get_option('ogm_eqa_settings');
check(($saved['openai_api_key'] ?? '') === 'sk-old' && ($saved['openai_model'] ?? '') === 'gpt-4.1-mini' && !isset($saved['api_key']) && !isset($saved['model']), 'fold: ≤ 1.3.0 api_key / model saved as openai_*, old keys gone', json_encode(array_keys($saved)));
check(cd_call('settings')['openai_api_key'] === 'sk-old' && cd_call('settings')['openai_model'] === 'gpt-4.1-mini', 'fold: settings() reads them');
upgrade_from(['api_key' => 'sk-old', 'openai_api_key' => 'sk-new'], '1.16.0');
check(get_option('ogm_eqa_settings') === ['openai_api_key' => 'sk-new'], 'fold: a newer key wins; the old one goes');

// Before 1.16.0, never saved models: 1.15's built-in ones, now saved.
upgrade_from(['provider' => 'openai', 'notes_enabled' => 1], '2.8.0', ['legacy' => true]);
check(get_option('ogm_eqa_settings') === ['provider' => 'openai', 'notes_enabled' => 1, 'openai_model' => 'gpt-4o-mini', 'anthropic_model' => 'claude-haiku-4-5'] && get_option('ogm_eqa_legacy_defaults') === false, 'fold: a pre-1.16 site keeps 1.15\'s models, now saved', json_encode(get_option('ogm_eqa_settings')));
upgrade_from(['openai_model' => 'gpt-6-luna'], '', ['db' => '1']);
check(get_option('ogm_eqa_settings') === ['openai_model' => 'gpt-6-luna', 'anthropic_model' => 'claude-haiku-4-5'], 'fold: a ledger still at schema 1 counts as pre-1.16; a saved model kept', json_encode(get_option('ogm_eqa_settings')));
upgrade_from(null, '', ['db' => '1', 'notes_off' => true]);
check(get_option('ogm_eqa_settings') === ['notes_enabled' => 0, 'openai_model' => 'gpt-4o-mini', 'anthropic_model' => 'claude-haiku-4-5'], 'fold: a 1.x site that never saved Settings gets them written', json_encode(get_option('ogm_eqa_settings')));

cd_reset(); // a fresh install: nothing stored yet
set_transient('ogm_eqa_db_retry', 1, 3600);
cd_call('maybe_upgrade');
check(get_option('ogm_eqa_version') === OGM_EQA_VERSION && get_option('ogm_eqa_settings') === false && cd_call('settings')['notes_enabled'] === 1, 'fresh install: version recorded, nothing written, notes on');

upgrade_from(['provider' => 'openai'], '2.9.0', ['notes_off' => true]); // already 2.9.0: no fold
check(get_option('ogm_eqa_notes_off_default') === '1' && get_option('ogm_eqa_settings') === ['provider' => 'openai'], 'from 2.9.0: the fold doesn\'t run again');

/* ============================================================= uninstall === */
$u = file_get_contents(dirname(__DIR__, 2) . '/uninstall.php');
foreach (["'_ogm_eqa_typos_sig'", "'_ogm_eqa_checks'", "'_ogm_eqa_typos_run'", "'_ogm_eqa_notes_run'", "'_ogm_eqa_notes_error'", "'_ogm_eqa_truncated_sig'", "'ogm_eqa_version'", "'ogm_eqa_notes_off_default'", "'ogm_eqa_legacy_defaults'", "'ogm_eqa_request_log'", "'ogm_eqa_timings'", "'ogm_eqa_db_migrating'", "'typos_lock_'", "'rescan_lock_'", "'ogm_eqa_job_poll'", "'ogm_eqa_scan_post'"] as $k) {
    check(strpos($u, $k) !== false, "uninstall: removes $k");
}

cd_done('check_test');
