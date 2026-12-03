<?php
/**
 * 2.10.0: Check on the Posts list, for a post never checked.
 *
 * - The cell: a Check button (named for the post, for screen readers) on a
 *   post never checked, when an API key is set and the post isn't
 *   password-protected or in the trash; otherwise the dash.
 * - The start with only=typos: typos & grammar only, the notes left alone
 *   ('skip', nothing sent for them); counted like a quick re-check — toward
 *   the all-checks cap only, so the box's own check still has the limit.
 * - Replies with cell=1 carry the post's new cell (an error under its Error
 *   pill) and the result in words; replies without it are as before.
 * - Reused and running parts: nothing new sent, not counted.
 * Run: php tests/unit/list_check_test.php   (or bash tests/run.sh)
 */
require dirname(__DIR__) . '/bootstrap.php';

$GLOBALS['cd_gets'] = [];
function wp_remote_get($url, $args = []) { $r = array_shift($GLOBALS['cd_gets']); return $r ?: new WP_Error('http_request_failed', 'No scripted GET'); }
function cd_get_reply($code, $body) { $GLOBALS['cd_gets'][] = ['code' => $code, 'body' => is_string($body) ? $body : json_encode($body)]; }
function selected($a, $b, $echo = true) { return ''; }

const STORY = "<p>The council voted 5-2 on Tuesday to approve the parking ordinance, according to meeting minutes released Wednesday.</p>\n<p>The new fee starts in March and applies to every downtown meter, officals said at the meeting.</p>\n<p>“This is long overdue,” Mayor Jane Doe said, adding that revenue would go to street repairs.</p>";
function story(array $over = []) { return cd_add_post($over + ['ID' => 42, 'post_title' => 'Council approves parking fee', 'post_content' => STORY, 'post_type' => 'post', 'post_status' => 'draft', 'post_author' => 1]); }
function setup(array $s = []) {
    cd_reset();
    $GLOBALS['cd_gets'] = [];
    cd_sql(3);
    update_option('ogm_eqa_settings', $s + ['provider' => 'openai', 'openai_api_key' => 'k', 'openai_model' => 'gpt-6-luna',
        'anthropic_api_key' => 'ak', 'anthropic_model' => 'claude-haiku-5-5', 'notes_enabled' => 1, 'post_types' => ['post'], 'check_limit' => 3, 'check_window' => 20]);
}
function reply($text, $in = 100, $out = 10) { return ['id' => 'resp_x', 'status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $text]]]], 'usage' => ['input_tokens' => $in, 'output_tokens' => $out]]; }
function typos_ok() { return reply('{"issues":[]}'); }
function typos_one() { return reply(json_encode(['issues' => [['location' => 'BODY', 'type' => 'spelling', 'bad' => 'officals said', 'good' => 'officials said']]])); }
function notes_one() { return reply(json_encode(['notes' => [['type' => 'source', 'paragraph' => 1, 'note' => 'Link the minutes.', 'why' => 'Primary source.']]])); }
function cell($id = 42) { ob_start(); OGM_Editorial_QA::render_posts_column('ogm_eqa_typos', $id); return ob_get_clean(); }
function wrapped($inner, $id = 42) { return '<span class="ogm-eqa-col" data-post-id="' . $id . '">' . $inner . '</span>'; }
/** The list's Check: the start (only=typos, cell=1), then the typos part when it runs. */
function list_check($id = 42) {
    $s = cd_ajax('ajax_check', ['nonce' => 'n', 'post_id' => $id, 'only' => 'typos', 'cell' => '1']);
    $d = $s['payload']['data'] ?? [];
    $out = ['start' => $s, 'id' => (string)($d['check_id'] ?? ''), 'parts' => $d['parts'] ?? null, 'part' => null];
    if (($d['parts']['typos'] ?? '') === 'run') $out['part'] = cd_ajax('ajax_check_typos', ['nonce' => 'n', 'post_id' => $id, 'check_id' => $out['id'], 'cell' => '1']);
    return $out;
}
/** The box's Check this post: the start, then each part that runs (no cell). */
function box_check($id = 42) {
    $s = cd_ajax('ajax_check', ['nonce' => 'n', 'post_id' => $id]);
    $d = $s['payload']['data'] ?? [];
    $out = ['start' => $s, 'id' => (string)($d['check_id'] ?? ''), 'parts' => $d['parts'] ?? null];
    foreach ((array)($d['parts'] ?? []) as $p => $how) {
        if ($how === 'run') $out[$p] = cd_ajax('ajax_check_' . $p, ['nonce' => 'n', 'post_id' => $id, 'check_id' => $out['id']]);
    }
    return $out;
}
function checks($id = 42) { $c = get_post_meta($id, '_ogm_eqa_checks', true); return is_array($c) ? $c : []; }
function sent_kinds() { return array_map(function ($c) { return strpos((string)($c['args']['body'] ?? ''), '"notes"') !== false ? 'notes' : 'typos'; }, $GLOBALS['cd_http_log']); }
function edit($n) { $GLOBALS['cd_posts'][42]->post_content = STORY . "<p>Update $n: the vote was confirmed.</p>"; }

/* ============================================================ the cell === */
setup();
story(['post_title' => 'Q&amp;A: <b>"Big"</b> news']);
$c = cell();
check(strpos($c, 'data-title="Q&amp;A: &quot;Big&quot; news"') !== false && strpos($c, 'typos and grammar: Q&amp;A: &quot;Big&quot; news</span></button>') !== false && strpos($c, '<b>') === false, 'cell: the post\'s title in the button\'s name, as plain text, escaped', $c);
story(['post_title' => '']);
check(strpos(cell(), 'typos and grammar: (no title)</span>') !== false, 'cell: a post with no title is "(no title)"');
story(['post_title' => str_repeat('Long headline words ', 10)]);
check(preg_match('/typos and grammar: ([^<]*)<\/span>/u', cell(), $m) && mb_strlen($m[1], 'UTF-8') === 100 && substr($m[1], -3) === '…', 'cell: a long title is cut to 100 characters', $m[1] ?? '');
story(['post_password' => 'secret']);
check(cell() === wrapped('<span aria-hidden="true">—</span><span class="screen-reader-text">Not checked</span>'), 'cell: a password-protected post gets the dash (it can\'t be checked)', cell());
story(['post_status' => 'trash']);
check(strpos(cell(), 'ogm-eqa-col-check') === false, 'cell: a post in the trash gets the dash');
setup(['provider' => 'anthropic', 'openai_api_key' => '']);
story();
check(strpos(cell(), 'ogm-eqa-col-check') !== false, 'cell: Check with the active provider\'s key (Claude), whatever the other');
setup(['provider' => 'anthropic', 'anthropic_api_key' => '']);
story();
check(strpos(cell(), 'ogm-eqa-col-check') === false, 'cell: no Check when the active provider has no key');
setup();
story();
update_post_meta(42, '_ogm_eqa_report', OGM_Editorial_QA::NO_TYPOS);
check(strpos(cell(), 'ogm-eqa-col-check') === false && strpos(cell(), 'Clean') !== false, 'cell: a post already checked has no Check (never-checked rows only)');
delete_post_meta(42, '_ogm_eqa_report');
update_post_meta(42, '_ogm_eqa_error', 'The provider timed out.');
check(strpos(cell(), 'ogm-eqa-col-check') === false && strpos(cell(), '>Error<') !== false, 'cell: nor does one whose check failed');

/* ======================================================== typos only === */
setup();
story();
cd_http_reply(200, typos_one());
$l = list_check();
$sd = $l['start']['payload']['data'];
check($l['parts'] === ['typos' => 'run', 'notes' => 'skip'], 'start: typos run, the notes skipped (Editor\'s Notes are on, the post long enough)', $l['parts']);
check(count(checks()) === 1 && checks()[0]['parts'] === ['typos'] && !empty(checks()[0]['quick']), 'start: counted as a quick check of typos only', checks());
check(!isset($sd['cell']), 'start: a part to run — no cell yet (the part\'s reply has it)', $sd);
$pd = $l['part']['payload']['data'];
check($l['part']['payload']['success'] === true && $pd['status'] === 'issues', 'part: the typos ran');
check($pd['cell'] === wrapped('<span class="ogm-eqa-badge ogm-eqa-badge-bad">1 to fix</span>') && $pd['cell_text'] === '1 to fix', 'part: the reply carries the new cell and "1 to fix"', [$pd['cell'], $pd['cell_text']]);
check(sent_kinds() === ['typos'], 'one AI request, for typos — no notes', sent_kinds());
check(get_post_meta(42, '_ogm_eqa_notes', true) === '' && get_post_meta(42, '_ogm_eqa_notes_run', true) === '', 'the notes are left alone: none written, no notes run');
check(strpos(cell(), '1 to fix') !== false && strpos(cell(), 'ogm-eqa-col-check') === false, 'the list on reload shows the result, no Check');

// The box's own check of the same post: typos reused, notes written — a full check.
$GLOBALS['cd_http_log'] = [];
cd_http_reply(200, notes_one());
$b = box_check();
check($b['parts'] === ['typos' => 'reuse', 'notes' => 'run'] && sent_kinds() === ['notes'], 'then the box: the typo result reused (nothing sent for it), the notes written', [$b['parts'], sent_kinds()]);
$last = checks(); $last = end($last);
check(empty($last['quick']) && $last['parts'] === ['notes'], 'then the box: a full check', $last);
check(!isset($b['start']['payload']['data']['cell']) && !isset($b['notes']['payload']['data']['cell']), 'the box\'s replies carry no cell (it doesn\'t ask)');

/* ============================================================== limit === */
// A limit of 1: the list's check leaves it for the box; three checks in all is the cap.
setup(['check_limit' => 1]);
story();
cd_http_reply(200, typos_ok());
list_check();
cd_http_reply(200, notes_one());
$b = box_check();
check($b['start']['payload']['success'] === true && $b['parts']['notes'] === 'run', 'limit 1: after a list check the box\'s full check still runs', $b['start']);
edit(1);
$r = cd_ajax('ajax_check', ['nonce' => 'n', 'post_id' => 42, 'notes' => 'new']);
check($r['status'] === 429 && !empty($r['payload']['data']['limited']), 'limit 1: a second full check is refused (the list check didn\'t use it up)', $r);
cd_http_reply(200, typos_ok());
$l = list_check();
check($l['part'] && $l['part']['payload']['success'] === true && count(checks()) === 3, 'limit 1: an edited post\'s list check still runs (the third check in all)', count(checks()));
edit(2);
$l = list_check();
check($l['start']['status'] === 429 && !empty($l['start']['payload']['data']['limited']) && $l['part'] === null, 'limit 1: the fourth is refused — three times the limit, every check counted', $l['start']);
check(strpos((string)($l['start']['payload']['data']['message'] ?? ''), 'checked') !== false, 'limit: the refusal says why (the list shows it)', $l['start']['payload']['data']['message'] ?? '');

/* ================================================== reused and running === */
setup();
story();
cd_http_reply(200, typos_ok());
list_check();
$GLOBALS['cd_http_log'] = [];
$n = count(checks());
$l = list_check();
check($l['parts']['typos'] === 'reuse' && $l['id'] === '' && $l['part'] === null && !$GLOBALS['cd_http_log'] && count(checks()) === $n, 'an unchanged post: reused — nothing sent, not counted', $l['parts']);
check(($l['start']['payload']['data']['cell'] ?? '') === wrapped('<span class="ogm-eqa-badge ogm-eqa-badge-good">Clean</span>') && $l['start']['payload']['data']['cell_text'] === 'Clean', 'reused: the start\'s reply carries the cell (Clean)', $l['start']['payload']['data']);

setup();
story();
// The box's check holds the typos lock with its id, and its run isn't done.
update_post_meta(42, '_ogm_eqa_typos_run', ['id' => 'boxcheck', 'done' => false, 't' => microtime(true)]);
set_transient('ogm_eqa_typos_lock_42', 'boxcheck', 300);
$l = list_check();
check($l['parts']['typos'] === 'attach' && $l['id'] === '' && !checks(), 'a typo check already running (the box\'s): attach — the list waits for it, nothing counted', $l['parts']);
check(strpos($l['start']['payload']['data']['cell'] ?? '', 'ogm-eqa-col-check') !== false, 'attach: the reply\'s cell is still the never-checked one');
delete_transient('ogm_eqa_typos_lock_42');

/* ============================================ background job → status === */
setup();
$GLOBALS['cd_filters']['ogm_eqa_background'] = function ($on) { return true; };
$GLOBALS['cd_filters']['ogm_eqa_inline_wait'] = function ($w) { return 0; };
story();
cd_http_reply(200, ['id' => 'resp_1', 'object' => 'response', 'status' => 'queued', 'background' => true]);
$l = list_check();
$pd = $l['part']['payload']['data'];
check(!empty($pd['pending']) && strpos($pd['cell'], 'ogm-eqa-col-check') !== false, 'background: the part is pending; its cell still the never-checked one', $pd);
cd_get_reply(200, ['id' => 'resp_1', 'status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode(['issues' => [['location' => 'BODY', 'type' => 'spelling', 'bad' => 'officals said', 'good' => 'officials said']]])]]]], 'usage' => ['input_tokens' => 900, 'output_tokens' => 120]]);
$st = cd_ajax('ajax_check_status', ['nonce' => 'n', 'post_id' => 42, 'cell' => '1'])['payload']['data'];
check(empty($st['typos']['pending']) && $st['cell'] === wrapped('<span class="ogm-eqa-badge ogm-eqa-badge-bad">1 to fix</span>') && $st['cell_text'] === '1 to fix', 'background: the status check that collects it carries the new cell', $st['cell'] ?? null);
$st2 = cd_ajax('ajax_check_status', ['nonce' => 'n', 'post_id' => 42])['payload']['data'];
check(!isset($st2['cell']) && !isset($st2['cell_text']), 'status without cell=1: as before');

/* ================================================================ error === */
setup();
story();
cd_http_reply(500, ['error' => ['message' => 'Server overloaded']]);
cd_http_reply(500, ['error' => ['message' => 'Server overloaded']]);
cd_http_reply(500, ['error' => ['message' => 'Server overloaded']]);
$l = list_check();
$pd = $l['part']['payload']['data'];
$err = (string)get_post_meta(42, '_ogm_eqa_error', true);
check($pd['status'] === 'error' && $err !== '', 'error: the typo check failed', $pd['status']);
check($pd['cell'] === wrapped('<span class="ogm-eqa-badge ogm-eqa-badge-bad">Error</span><span class="ogm-eqa-col-status is-error">' . esc_html($err) . '</span>'), 'error: the new cell has the error under its Error pill', $pd['cell']);
check($pd['cell_text'] === 'Error: ' . $err, 'error: in words, "Error: " and why', $pd['cell_text']);
check(strpos(cell(), 'ogm-eqa-col-status') === false, 'error: the list on reload shows the pill alone (as before)');

/* ======================================================= partly checked === */
setup(['max_input_chars' => 2000]);
story(['post_content' => str_repeat('<p>The council met on Tuesday and talked about the parking fee for a long time, as councils do.</p>', 40)]);
cd_http_reply(200, typos_ok());
$l = list_check();
check(($l['part']['payload']['data']['cell_text'] ?? '') === 'Clean, partly checked' && strpos($l['part']['payload']['data']['cell'], 'Partly checked') !== false, 'a long post: "Clean, partly checked"', $l['part']['payload']['data']['cell_text'] ?? null);

/* ================================================================ gates === */
setup();
story();
$GLOBALS['cd_caps']['edit_post'] = false;
$r = cd_ajax('ajax_check', ['nonce' => 'n', 'post_id' => 42, 'only' => 'typos', 'cell' => '1']);
check($r['status'] === 403 && !isset($r['payload']['data']['cell']), 'gate: a user who can\'t edit the post is refused, and gets no cell', $r);
$GLOBALS['cd_caps']['edit_post'] = true;
story(['post_password' => 'secret']);
$r = cd_ajax('ajax_check', ['nonce' => 'n', 'post_id' => 42, 'only' => 'typos', 'cell' => '1']);
check($r['payload']['success'] === false && strpos($r['payload']['data']['message'], 'password-protected') !== false && !checks(), 'gate: the start still runs every test (a password-protected post: refused, nothing counted)', $r['payload']);
story();
$r = cd_ajax('ajax_check', ['nonce' => 'n', 'post_id' => 42, 'only' => 'notes', 'cell' => '1']);
check(($r['payload']['data']['parts']['notes'] ?? '') === 'run', 'only= anything but typos: an ordinary check', $r['payload']['data']['parts'] ?? null);

/* =============================== the review of 2.10.0 (fixes in 2.10.1) === */
// With Editor's Notes off, a typo check is the whole of a check: the list's
// counts toward the limit like the box's. (2.10.0 made every only=typos
// check quick, so a request with it got the cap, three times the limit.)
setup(['notes_enabled' => 0, 'check_limit' => 1]);
story();
cd_http_reply(200, typos_ok());
$l = list_check();
check($l['part'] && $l['part']['payload']['success'] === true && count(checks()) === 1 && empty(checks()[0]['quick']), 'notes off: the list check runs, counted in full', checks());
edit(1);
$r = cd_ajax('ajax_check', ['nonce' => 'n', 'post_id' => 42]);
check($r['status'] === 429, 'notes off, limit 1: the box\'s check is then refused', $r['status']);
edit(2);
$l = list_check();
check($l['start']['status'] === 429 && $l['part'] === null && count(checks()) === 1, 'notes off, limit 1: so is a second only=typos request', $l['start']['status']);
// A post too short for notes: the same.
setup(['check_limit' => 1]);
story(['post_content' => '<p>Short update: the council vote was 5-2 on Tuesday.</p>']);
cd_http_reply(200, typos_ok());
$l = list_check();
check($l['parts'] === ['typos' => 'run', 'notes' => 'skip'] && count(checks()) === 1 && empty(checks()[0]['quick']), 'a post too short for notes: the list check counted in full', checks());
$GLOBALS['cd_posts'][42]->post_content = '<p>Short update: the council vote was 5-3 on Tuesday.</p>';
$l = list_check();
check($l['start']['status'] === 429 && $l['part'] === null, 'a short post, limit 1: a second check is refused', $l['start']['status']);
// Notes on and the post long enough: still quick (the box keeps its limit).
setup(['check_limit' => 1]);
story();
cd_http_reply(200, typos_ok());
list_check();
check(!empty(checks()[0]['quick']), 'notes on, a long post: the list check is still quick', checks());

// A post moved to the trash after the list was drawn: its Check is refused
// at the start, nothing sent or counted. (2.10.0's start had no trash test.)
setup();
story(['post_status' => 'trash']);
$GLOBALS['cd_http_log'] = [];
$l = list_check();
check($l['start']['payload']['success'] === false && ($l['start']['payload']['data']['message'] ?? '') === 'Copydesk doesn’t check posts in the trash.' && !$GLOBALS['cd_http_log'] && !checks() && $l['part'] === null, 'trash: refused at the start, nothing sent, not counted', $l['start']['payload']);
update_post_meta(42, '_ogm_eqa_report', OGM_Editorial_QA::NO_TYPOS);
$l = list_check();
check($l['start']['payload']['success'] === false && !isset($l['start']['payload']['data']['cell']), 'trash: refused before reuse too (no cell)', $l['start']['payload']);

// A title with a "<" that isn't a tag: kept in the button's name. 2.10.0
// decoded entities first, so "&lt;5%" became a tag-like "<5%…" that tag
// stripping then cut to the end.
setup();
story(['post_title' => 'Profits &lt;5% of revenue, <em>up</em> from 2025']);
check(strpos(cell(), 'typos and grammar: Profits &lt;5% of revenue, up from 2025</span>') !== false && strpos(cell(), 'data-title="Profits &lt;5% of revenue, up from 2025"') !== false, 'title: an encoded "<" kept, real tags stripped', cell());
story(['post_title' => 'Profits <5% of revenue']);
check(strpos(cell(), 'typos and grammar: Profits &lt;5% of revenue</span>') !== false, 'title: a bare "<" (an admin\'s title) kept', cell());
story(['post_title' => 'A <script>alert(1)</script>safe <b class="x">title</b>']);
check(strpos(cell(), 'typos and grammar: A safe title</span>') !== false, 'title: a script and its text dropped, tags with attributes stripped', cell());

cd_done('list_check_test');
