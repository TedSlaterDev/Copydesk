<?php
/**
 * 2.8.0: a re-check keeps the post's Editor's Notes and checks typos only
 * (the notes_recheck setting, and the box's Write new notes button), such
 * a re-check and a check that failed don't use up the post's limit (every
 * check still counts toward three times it), a failed notes request leaves
 * the earlier notes showing, a long post says it was only partly checked
 * (the max_input_chars setting), the admin's own price for a model, and
 * the box markup the editor script reads (data-autosave-saves, the
 * "Check the saved version anyway" row).
 * Run: php tests/unit/recheck_test.php   (or bash tests/run.sh)
 */
require dirname(__DIR__) . '/bootstrap.php';

// Scripted GETs (background status checks), as in background_test.php.
$GLOBALS['cd_gets'] = [];
function wp_remote_get($url, $args = []) { $r = array_shift($GLOBALS['cd_gets']); return $r ?: new WP_Error('http_request_failed', 'No scripted GET'); }
function cd_get_reply($code, $body) { $GLOBALS['cd_gets'][] = ['code' => $code, 'body' => is_string($body) ? $body : json_encode($body)]; }
function selected($a, $b, $echo = true) { return ''; }
if (!function_exists('get_post_types')) { function get_post_types($a = [], $o = 'names') { return ['post' => (object)['name' => 'post', 'label' => 'Posts', 'labels' => (object)['name' => 'Posts', 'singular_name' => 'Post']]]; } }
if (!function_exists('settings_fields')) { function settings_fields($g) {} }
if (!function_exists('submit_button')) { function submit_button(...$a) {} }
if (!function_exists('add_query_arg')) { function add_query_arg(...$a) { return is_string($a[0] ?? null) ? $a[0] : ''; } }

const STORY = "<p>The council voted 5-2 on Tuesday to approve the parking ordinance, according to meeting minutes released Wednesday.</p>\n<p>The new fee starts in March and applies to every downtown meter, officials said at the meeting.</p>\n<p>“This is long overdue,” Mayor Jane Doe said, adding that revenue would go to street repairs.</p>";
function story(array $over = []) { return cd_add_post($over + ['ID' => 42, 'post_title' => 'Council approves parking fee', 'post_content' => STORY, 'post_type' => 'post', 'post_status' => 'draft', 'post_author' => 1]); }
/** Settings as a site has them after upgrading: notes_recheck and max_input_chars not saved yet (the defaults apply). */
function setup(array $s = []) {
    cd_reset();
    update_option('ogm_eqa_db_version', '2');
    update_option('ogm_eqa_settings', $s + ['provider' => 'openai', 'openai_api_key' => 'k', 'openai_model' => 'gpt-6-luna',
        'anthropic_api_key' => 'ak', 'anthropic_model' => 'claude-haiku-5-5', 'notes_enabled' => 1, 'post_types' => ['post']]);
}
function reply($text, $in = 100, $out = 10) { return ['id' => 'resp_x', 'status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $text]]]], 'usage' => ['input_tokens' => $in, 'output_tokens' => $out]]; }
function typos_ok() { return reply('{"issues":[]}'); }
function typos_one() { return reply(json_encode(['issues' => [['location' => 'BODY', 'type' => 'spelling', 'bad' => 'officals said', 'good' => 'officials said']]])); }
const NOTE_TEXT = 'Link the meeting minutes so readers can check the vote.';
function notes_one() { return reply(json_encode(['notes' => [['type' => 'source', 'paragraph' => 1, 'note' => NOTE_TEXT, 'why' => 'Primary source.']]])); }
function start($id = 42, array $extra = []) { return cd_ajax('ajax_check', $extra + ['nonce' => 'n', 'post_id' => $id]); }
function part($part, $check_id, $id = 42) { return cd_ajax('ajax_check_' . $part, ['nonce' => 'n', 'post_id' => $id, 'check_id' => $check_id]); }
function status($id = 42) { return cd_ajax('ajax_check_status', ['nonce' => 'n', 'post_id' => $id]); }
function checks($id = 42) { $c = get_post_meta($id, '_ogm_eqa_checks', true); return is_array($c) ? $c : []; }
function last_check($id = 42) { $c = checks($id); return $c ? end($c) : null; }
/** 2.8.0: the ids of checks whose $part failed (one list per part). */
function failed_ids($part, $id = 42) { $l = get_post_meta($id, '_ogm_eqa_' . $part . '_failed', true); return is_array($l) ? $l : []; }
function failed_parts($check_id, $id = 42) { return array_values(array_filter(['typos', 'notes'], function ($p) use ($check_id, $id) { return in_array($check_id, failed_ids($p, $id), true); })); }
/** A full click: start, then every part that runs (replies as scripted). */
function click($id = 42, array $extra = []) {
    $s = start($id, $extra);
    $d = $s['payload']['data'] ?? [];
    $out = ['start' => $s, 'id' => (string)($d['check_id'] ?? ''), 'parts' => $d['parts'] ?? null];
    foreach ((array)($d['parts'] ?? []) as $p => $how) {
        if ($how === 'run') $out[$p] = part($p, $out['id'], $id);
    }
    return $out;
}
function edit($n) { $GLOBALS['cd_posts'][42]->post_content = STORY . "<p>Update $n: the vote was confirmed.</p>"; }
function age_checks($secs, $id = 42) {
    $c = checks($id);
    foreach ($c as &$e) $e['t'] -= $secs;
    update_post_meta($id, '_ogm_eqa_checks', $c);
}
function box_html($id = 42) { ob_start(); cd_call('render_meta_box', get_post($id)); return ob_get_clean(); }
function sent($i = 0) { return (string)($GLOBALS['cd_http_log'][$i]['args']['body'] ?? ''); }

/* ===================================================== defaults === */
setup();
$s = cd_call('settings');
check($s['notes_recheck'] === 'keep' && $s['max_input_chars'] === 40000 && $s['prices'] === [], 'defaults: keep notes, 40,000 characters, no custom prices');

/* ============================================= keep notes, typos only === */
setup(['check_limit' => 0]);
story();
cd_http_reply(200, typos_ok()); cd_http_reply(200, notes_one());
$c = click();
check($c['parts'] === ['typos' => 'run', 'notes' => 'run'] && $c['notes']['payload']['data']['status'] === 'done', 'keep: the first check writes notes');
check(empty(last_check()['quick']), 'keep: the first check is a full one');
$html = box_html();
check(strpos($html, 'class="button button-small ogm-eqa-new-notes"') !== false && strpos($html, '>Write new notes</button>') !== false, 'keep: the notes section has a Write new notes button');

// Unchanged: nothing to send at all — free, not counted.
$GLOBALS['cd_http_log'] = [];
$d = start()['payload']['data'];
check($d['parts'] === ['typos' => 'reuse', 'notes' => 'keep'] && $d['check_id'] === '' && count(checks()) === 1 && !$GLOBALS['cd_http_log'], 'keep: an unchanged post sends nothing and isn’t counted', json_encode($d['parts']));
check(($d['messages']['notes'] ?? '') === 'Kept from the last check — click Write new notes for a fresh set.', 'keep: the notes section says they were kept', json_encode($d['messages'] ?? null));
check(strpos($d['state']['notes']['html'], NOTE_TEXT) !== false, 'keep: the kept notes still show');

// Edited: typos only, recorded as a quick re-check.
edit(1);
cd_http_reply(200, typos_ok());
$GLOBALS['cd_http_log'] = [];
$c = click();
check($c['parts'] === ['typos' => 'run', 'notes' => 'keep'] && count($GLOBALS['cd_http_log']) === 1 && strpos(sent(), 'editor_notes') === false, 'keep: an edited post runs typos only (one request)');
check(last_check()['quick'] === 1 && last_check()['parts'] === ['typos'], 'keep: the check is recorded as quick', json_encode(last_check()));
$notes_html = $c['start']['payload']['data']['state']['notes']['html'];
check(strpos($notes_html, NOTE_TEXT) !== false && strpos($notes_html, 'The post has changed since these notes were written.') !== false, 'keep: the kept notes say the post changed since');

// Write new notes: a full check, notes forced.
$GLOBALS['cd_http_log'] = [];
cd_http_reply(200, notes_one());
$c = click(42, ['notes' => 'new']);
check($c['parts'] === ['typos' => 'reuse', 'notes' => 'run'] && empty(last_check()['quick']) && count($GLOBALS['cd_http_log']) === 1 && strpos(sent(), 'editor_notes') !== false, 'Write new notes: notes run, typos reused, a full check');
check(strpos($c['notes']['payload']['data']['html'], 'The post has changed since') === false, 'Write new notes: the new notes match the post');
$_POST = [];
// Junk in the notes field is a plain check.
check(start(42, ['notes' => 'please'])['payload']['data']['parts']['notes'] === 'keep', 'notes=<anything else> keeps the notes');

// The 'new' setting: notes every time, no button.
setup(['check_limit' => 0, 'notes_recheck' => 'new']);
story();
cd_http_reply(200, typos_ok()); cd_http_reply(200, notes_one());
click();
check(strpos(box_html(), 'ogm-eqa-new-notes') === false, 'setting new: no Write new notes button');
cd_http_reply(200, notes_one());
$c = click();
check($c['parts'] === ['typos' => 'reuse', 'notes' => 'run'] && empty(last_check()['quick']) && count(checks()) === 2, 'setting new: an unchanged post writes notes again (2.7 behaviour), counted');

// Notes off: no button, every check full (as before).
setup(['check_limit' => 0, 'notes_enabled' => 0]);
story();
cd_http_reply(200, typos_ok());
$c = click();
check($c['parts'] === ['typos' => 'run', 'notes' => 'off'] && empty(last_check()['quick']), 'notes off: a check is a full one');

// A post with no notes yet: no button, the first check writes them.
setup(['check_limit' => 0]);
story();
check(strpos(box_html(), 'ogm-eqa-new-notes') === false, 'no notes yet: no Write new notes button');
check(start()['payload']['data']['parts']['notes'] === 'run', 'no notes yet: the check writes them');

// A failed notes request: the next check writes them again (no keep), and no button.
setup(['check_limit' => 0]);
story();
cd_http_reply(200, typos_ok()); cd_http_reply(200, notes_one());
click();
cd_http_reply(500, ['error' => ['message' => 'Server error']]);
$c = click(42, ['notes' => 'new']);
check($c['notes']['payload']['data']['status'] === 'error', 'notes failed (setup)', json_encode($c['notes']['payload']['data']['status'] ?? null));
check(start()['payload']['data']['parts']['notes'] === 'run', 'after a failed notes request the next check writes notes again');
$html = box_html();
check(strpos($html, 'ogm-eqa-new-notes') === false, 'after a failed notes request: no Write new notes button');

/* ====================================== failed notes: earlier notes stay === */
$nh = $c['notes']['payload']['data']['html'];
check(strpos($nh, '<p class="ogm-eqa-errline"><strong>Error:</strong>') !== false, 'notes error: the error shows', $nh);
check(strpos($nh, '<div class="ogm-eqa-earlier"><p class="ogm-eqa-earlier-label">Notes from an earlier check:</p>') !== false && strpos($nh, NOTE_TEXT) !== false, 'notes error: the earlier notes show under it');
check(strpos($nh, 'ogm-eqa-earlier') < strpos($nh, NOTE_TEXT) && strpos($nh, 'ogm-eqa-errline') < strpos($nh, 'ogm-eqa-earlier'), 'notes error: error first, then the earlier notes');
check(strpos($html, 'Notes from an earlier check:') !== false, 'notes error: the box on reload shows them too');
// A notes error with no earlier notes: just the error.
setup(['check_limit' => 0]);
story();
cd_http_reply(200, typos_ok()); cd_http_reply(500, ['error' => ['message' => 'Server error']]);
$c = click();
check($c['notes']['payload']['data']['status'] === 'error' && strpos($c['notes']['payload']['data']['html'], 'ogm-eqa-earlier') === false, 'notes error, no earlier notes: no earlier block');
// A typo error still hides the older report (unchanged).
setup(['check_limit' => 0, 'notes_enabled' => 0]);
story(['post_content' => str_replace('officials said', 'officals said', STORY)]);
cd_http_reply(200, typos_one());
click();
check(strpos(box_html(), 'officials said') !== false, 'typos report shows (setup)');
edit(1);
cd_http_reply(500, ['error' => ['message' => 'Server error']]);
$c = click();
check($c['typos']['payload']['data']['status'] === 'error' && strpos($c['typos']['payload']['data']['html'], 'officials said') === false, 'a typo error shows only the error, not the older report');

/* ============================================= the limit: what counts === */
// check_limit 1: the full check uses it; quick re-checks don't, up to 3 in all.
setup(['check_limit' => 1, 'check_window' => 20]);
story();
cd_http_reply(200, typos_ok()); cd_http_reply(200, notes_one());
$c = click();
// The start's state came before the notes existed: the full rule, limited.
// The parts' replies carry the limit as it stands after each ran (the
// browser keeps the last): with the notes now kept, not limited.
check($c['start']['payload']['data']['state']['limit']['limited'] === true, 'limit 1: the start reply’s limit (before the notes existed) says limited');
// (Here the typo part ran before the notes part started, so its reply still
// saw notes to write; in the browser both run at once.)
check(isset($c['typos']['payload']['data']['limit']['limited']) && ($c['notes']['payload']['data']['limit']['limited'] ?? null) === false, 'limit 1: the last part reply’s limit — not limited (the next click keeps the notes)', json_encode($c['notes']['payload']['data']['limit'] ?? null));
$lim = cd_call('limit_state', 42, cd_call('settings'), 1, true);
check($lim['used'] === 1 && $lim['all'] === 1 && $lim['limited'] === true, 'limit 1: a full check uses it (for another full check)');
$lim = cd_call('limit_state', 42, cd_call('settings'), 1, false);
check($lim['limited'] === false, 'limit 1: a quick re-check is still allowed');
$html = box_html();
check(strpos($html, '<button type="button" class="button button-primary ogm-eqa-check">') !== false, 'limit 1: the button stays enabled (the next click would keep the notes)');
check(start()['payload']['data']['state']['limit']['limited'] === false, 'limit 1: start state isn’t limited');

edit(1);
cd_http_reply(200, typos_ok());
$c = click();
check($c['parts']['typos'] === 'run' && $c['typos']['payload']['data']['status'] === 'clean' && count(checks()) === 2, 'limit 1: quick re-check #2 allowed');

// Write new notes is a full check: refused, nothing recorded.
$GLOBALS['cd_http_log'] = [];
$r = start(42, ['notes' => 'new']);
check($r['status'] === 429 && $r['payload']['data']['limited'] === true && strpos($r['payload']['data']['message'], 'This post was checked once in the last 20 minutes. You can check it again at ') === 0 && count(checks()) === 2 && !$GLOBALS['cd_http_log'], 'limit 1: Write new notes refused (429), not recorded', json_encode($r['payload']));
$_POST = [];

edit(2);
cd_http_reply(200, typos_ok());
$c = click();
check($c['typos']['payload']['data']['status'] === 'clean' && count(checks()) === 3, 'limit 1: quick re-check #3 allowed');
edit(3);
$r = start();
check($r['status'] === 429 && strpos($r['payload']['data']['message'], 'This post was checked 3 times in the last 20 minutes, counting typo-only re-checks and checks that didn’t finish. You can check it again at ') === 0 && count(checks()) === 3, 'limit 1: a 4th check is refused — three times the limit', json_encode($r['payload']));
check(strpos(box_html(), 'ogm-eqa-check" disabled') !== false, 'at the cap: the button is disabled');
age_checks(21 * 60);
cd_http_reply(200, typos_ok());
$c = click();
check($c['parts']['typos'] === 'run' && ($c['typos']['payload']['data']['status'] ?? '') === 'clean', 'after the window: allowed again');

// The 'new' setting: every check full, as before (limit 1 → the second is refused).
setup(['check_limit' => 1, 'notes_recheck' => 'new']);
story();
cd_http_reply(200, typos_ok()); cd_http_reply(200, notes_one());
$c = click();
check(($c['notes']['payload']['data']['limit']['limited'] ?? null) === true, 'setting new, limit 1: the last part reply says limited');
check(strpos(box_html(), 'ogm-eqa-check" disabled') !== false, 'setting new, limit 1: the button is disabled after one check');
edit(1);
check(start()['status'] === 429, 'setting new, limit 1: the second check is refused');

/* ========================================== the limit: failed checks === */
setup(['check_limit' => 1]);
story();
$c = click(); // nothing scripted: both parts fail
check($c['typos']['payload']['data']['status'] === 'error' && $c['notes']['payload']['data']['status'] === 'error', 'failed (setup): both parts failed');
check(($c['notes']['payload']['data']['limit']['limited'] ?? null) === false, 'a failed check: the last part reply says not limited (the button comes back)');
$e = last_check();
check(failed_parts($e['id']) === ['typos', 'notes'] && !isset($e['failed']), 'a failed check is marked, in each part’s own list (not in the checks list)', json_encode([failed_ids('typos'), failed_ids('notes'), $e]));
$lim = cd_call('limit_state', 42, cd_call('settings'), 1, true);
check($lim['used'] === 0 && $lim['all'] === 1 && !$lim['limited'], 'a check whose parts all failed doesn’t use up the limit');
$c = click();
check($c['parts'] === ['typos' => 'run', 'notes' => 'run'] && $c['id'] !== '', 'after a failed check: a full check is allowed');
$c = click();
check($c['id'] !== '' && count(checks()) === 3, 'a third failed check is allowed (3 = the cap)');
$r = start();
check($r['status'] === 429 && strpos($r['payload']['data']['message'], 'checked 3 times') !== false, 'failures stop at three times the limit', json_encode($r['payload']));

// A partial failure counts.
setup(['check_limit' => 1]);
story();
cd_http_reply(200, typos_ok()); // notes: nothing scripted, it fails
$c = click();
check($c['typos']['payload']['data']['status'] === 'clean' && $c['notes']['payload']['data']['status'] === 'error' && failed_parts(last_check()['id']) === ['notes'], 'partial failure (setup)', json_encode([failed_ids('typos'), failed_ids('notes')]));
$lim = cd_call('limit_state', 42, cd_call('settings'), 1, true);
check($lim['used'] === 1 && $lim['limited'], 'a check with one part done counts');
edit(1);
check(start()['status'] === 429, 'partial failure: the next full check is refused (notes would run again)');

// A failed typos-only (quick) check: free anyway; the mark is still kept.
setup(['check_limit' => 1, 'notes_enabled' => 0]);
story();
$c = click();
check($c['parts'] === ['typos' => 'run', 'notes' => 'off'] && failed_parts(last_check()['id']) === ['typos'], 'notes off: a failed typo check is marked');
check(cd_call('limit_state', 42, cd_call('settings'), 1, true)['used'] === 0, 'notes off: a failed typo check doesn’t count');

// A late result unmarks the part (apply_scan_result after a cut-off error).
$id = last_check()['id'];
cd_call('apply_scan_result', 42, ['provider' => 'openai', 'model' => 'gpt-6-luna', 'hash' => 'h', 'check_id' => $id], ['report' => 'No issues found.', 'input_tokens' => 0, 'output_tokens' => 0]);
check(failed_parts($id) === [] && get_post_meta(42, '_ogm_eqa_typos_failed', true) === '' && cd_call('limit_state', 42, cd_call('settings'), 1, true)['used'] === 1, 'a late result removes the failed mark (an empty list is deleted): the check counts again', json_encode(failed_ids('typos')));
// Another check's id leaves this one counted; an empty id or another part is ignored.
cd_call('mark_check_part', 42, str_repeat('f', 32), 'typos', true);
check(cd_call('limit_state', 42, cd_call('settings'), 1, true)['used'] === 1, 'mark_check_part: another id doesn’t free this check');
$before = failed_ids('typos');
cd_call('mark_check_part', 42, '', 'typos', true);
cd_call('mark_check_part', 42, $id, 'bogus', true);
check(failed_ids('typos') === $before && get_post_meta(42, '_ogm_eqa_bogus_failed', true) === '', 'mark_check_part: an empty id or an unknown part changes nothing');
// A mark never writes the checks list, which only a start writes: two
// parts failing at once, or a part failing while a new check is recorded,
// can't overwrite each other (2.8.0 before release: both marks lived in
// the checks list, and a browser test lost one when both parts failed).
$list = checks();
cd_call('mark_check_part', 42, $id, 'notes', true);
cd_call('mark_check_part', 42, $id, 'typos', true);
check(checks() === $list && failed_parts($id) === ['typos', 'notes'], 'marks leave _ogm_eqa_checks untouched');
// Both parts failed: the check is free.
delete_post_meta(42, '_ogm_eqa_typos_failed'); delete_post_meta(42, '_ogm_eqa_notes_failed');
cd_call('mark_check_part', 42, $id, 'typos', true);
cd_call('mark_check_part', 42, $id, 'notes', true);
check(failed_parts($id) === ['typos', 'notes'] && cd_call('limit_state', 42, cd_call('settings'), 1, true)['used'] === 0, 'both parts failed: both marks kept, the check is free');
// The list keeps the last 20 ids.
for ($i = 0; $i < 25; $i++) cd_call('mark_check_part', 42, sprintf('%032x', $i + 1), 'typos', true);
$l = failed_ids('typos');
check(count($l) === 20 && end($l) === sprintf('%032x', 25) && !in_array($id, $l, true), 'a part’s list keeps the last 20 ids');
cd_call('mark_check_part', 42, sprintf('%032x', 25), 'typos', true);
check(failed_ids('typos') === $l, 'marking an id already listed changes nothing');
// check_is_free on its own.
$F = ['typos' => ['a', 'b'], 'notes' => ['a']];
check(cd_call('check_is_free', ['id' => 'x', 'parts' => ['typos'], 'quick' => 1], $F) && cd_call('check_is_free', ['id' => 'a', 'parts' => ['typos', 'notes']], $F)
    && !cd_call('check_is_free', ['id' => 'b', 'parts' => ['typos', 'notes']], $F) && cd_call('check_is_free', ['id' => 'b', 'parts' => ['typos']], $F)
    && !cd_call('check_is_free', ['id' => 'c', 'parts' => ['typos']], $F) && !cd_call('check_is_free', ['id' => 'a', 'parts' => []], $F)
    && !cd_call('check_is_free', ['id' => 'a', 't' => 1], $F) && !cd_call('check_is_free', ['id' => 'a', 'parts' => ['typos']], []), 'check_is_free: quick, or every part it ran failed');
// Entries from 2.7 (no quick, no failed) count as before.
setup(['check_limit' => 2]);
story();
update_post_meta(42, '_ogm_eqa_checks', [['id' => str_repeat('a', 32), 't' => time() - 60, 'parts' => ['typos', 'notes']], ['id' => str_repeat('b', 32), 't' => time() - 30, 'parts' => ['notes']]]);
$lim = cd_call('limit_state', 42, cd_call('settings'), 1, true);
check($lim['used'] === 2 && $lim['limited'] && strpos($lim['message'], 'This post was checked 2 times in the last 20 minutes.') === 0, 'entries stored by 2.7 count as full checks', json_encode($lim));

/* ================================= kept notes and a job for older text === */
// Background on: Write new notes starts a job; the post is then edited.
setup(['check_limit' => 0]);
story();
cd_http_reply(200, typos_ok()); cd_http_reply(200, notes_one());
click();
$GLOBALS['cd_filters']['ogm_eqa_background'] = function ($on) { return true; };
$GLOBALS['cd_filters']['ogm_eqa_inline_wait'] = function ($w) { return 0; };
cd_http_reply(200, ['id' => 'resp_n', 'object' => 'response', 'status' => 'queued', 'background' => true]);
$c = click(42, ['notes' => 'new']);
$_POST = [];
check(is_array(get_post_meta(42, '_ogm_eqa_notes_job', true)), 'job (setup): a notes job is running', json_encode($c['notes']['payload'] ?? null));
edit(1);
$GLOBALS['cd_http_log'] = [];
cd_http_reply(200, ['id' => 'resp_t', 'object' => 'response', 'status' => 'queued', 'background' => true]);
$c = click();
check($c['parts'] === ['typos' => 'run', 'notes' => 'attach'] && last_check()['quick'] === 1, 'keep + a job for older text: notes attach (not replaced), the check is quick', json_encode($c['parts']));
check(count($GLOBALS['cd_http_log']) === 1 && strpos((string)$GLOBALS['cd_http_log'][0]['url'], '/cancel') === false, 'keep + job: the job isn’t cancelled');
$GLOBALS['cd_http_log'] = [];
$d = start(42, ['notes' => 'new'])['payload']['data'];
$_POST = [];
check($d['parts']['notes'] === 'run', 'Write new notes + a job for older text: notes run (the job is replaced)');

/* ================================================== long posts: the cut === */
function long_story($n = 600) {
    $p = [];
    for ($i = 1; $i <= $n; $i++) $p[] = "<p>Paragraph $i says the council met on Tuesday and talked about the parking plan downtown.</p>";
    return implode("\n", $p);
}
check(cd_call('max_input_chars') === 40000, 'max_input_chars: 40,000 by default');
foreach ([[500, 2000], [999999, 200000], ['abc', 40000], [60000, 60000]] as [$v, $want]) {
    setup(['max_input_chars' => $v]);
    check(cd_call('max_input_chars') === $want, "max_input_chars: stored $v → $want");
}

setup(['check_limit' => 0, 'notes_enabled' => 0]);
story(['post_content' => long_story()]);
$GLOBALS['cd_http_log'] = [];
cd_http_reply(200, typos_ok());
$c = click();
$cut = (int)get_post_meta(42, '_ogm_eqa_cut', true);
check($c['typos']['payload']['data']['status'] === 'clean' && $cut > 6000 && $cut < 8000, 'a 54,000-character post is cut near 40,000 characters; the words sent are stored', (string)$cut);
check(strpos(sent(), 'Paragraph 1 says') !== false && strpos(sent(), 'Paragraph 600 says') === false, 'only the start of the post is sent');
$line = 'Only the first ' . number_format($cut) . ' words were checked — the rest of this post wasn’t read.';
check(strpos($c['typos']['payload']['data']['html'], '<p class="description ogm-eqa-cut">' . $line . '</p>') !== false, 'the typos section says the post was only partly checked', $c['typos']['payload']['data']['html']);
check(strpos(box_html(), $line) !== false, 'the box on reload says so too');
ob_start(); OGM_Editorial_QA::render_posts_column('ogm_eqa_typos', 42); $cell = ob_get_clean();
check(strpos($cell, '<span class="ogm-eqa-col-cut">Partly checked</span>') !== false, 'the Posts list says Partly checked', $cell);
// The words counted are the words sent.
$words = count(preg_split('/\s+/u', trim(cd_call('clean_body', long_story(), true)), -1, PREG_SPLIT_NO_EMPTY));
check($cut === $words, 'the stored count is the number of words in the text sent', "$cut vs $words");
check(strpos(cd_call('typos_material', get_post(42), cd_call('settings'))['text'], 'words were checked') === false, 'the count isn’t part of the text sent');

// Shortened: re-checked whole, the line goes.
$GLOBALS['cd_posts'][42]->post_content = STORY;
cd_http_reply(200, typos_ok());
$c = click();
check(get_post_meta(42, '_ogm_eqa_cut', true) === '' && strpos($c['typos']['payload']['data']['html'], 'ogm-eqa-cut') === false, 'a re-check of the whole post clears the cut');
ob_start(); OGM_Editorial_QA::render_posts_column('ogm_eqa_typos', 42); $cell = ob_get_clean();
check(strpos($cell, 'Partly checked') === false, 'the Posts list no longer says Partly checked');

// A higher setting: not cut.
setup(['check_limit' => 0, 'notes_enabled' => 0, 'max_input_chars' => 100000]);
story(['post_content' => long_story()]);
$GLOBALS['cd_http_log'] = [];
cd_http_reply(200, typos_ok());
click();
check(get_post_meta(42, '_ogm_eqa_cut', true) === '' && strpos(sent(), 'Paragraph 600 says') !== false, 'max_input_chars 100,000: the whole post is sent, no cut');
// The filter still wins; 0 turns the cap off.
setup(['check_limit' => 0, 'notes_enabled' => 0]);
story(['post_content' => long_story()]);
$GLOBALS['cd_filters']['ogm_eqa_max_input_chars'] = function ($n) { return 0; };
$GLOBALS['cd_http_log'] = [];
cd_http_reply(200, typos_ok());
click();
check(get_post_meta(42, '_ogm_eqa_cut', true) === '' && strpos(sent(), 'Paragraph 600 says') !== false, 'filter 0: no cap');
$GLOBALS['cd_filters']['ogm_eqa_max_input_chars'] = function ($n) { return 10000; };
cd_http_reply(200, typos_ok());
$GLOBALS['cd_posts'][42]->post_content = long_story() . '<p>One more.</p>';
click();
$c10 = (int)get_post_meta(42, '_ogm_eqa_cut', true);
check($c10 > 1500 && $c10 < 2000, 'filter 10,000: cut there', (string)$c10);

// Notes for a long post say so.
setup(['check_limit' => 0]);
story(['post_content' => long_story()]);
cd_http_reply(200, typos_ok()); cd_http_reply(200, notes_one());
$c = click();
$rec = get_post_meta(42, '_ogm_eqa_notes', true);
check(($rec['cut'] ?? 0) > 6000, 'notes: the record keeps the words read', json_encode($rec['cut'] ?? null));
check(strpos($c['notes']['payload']['data']['html'], '<p class="description ogm-eqa-cut">These notes cover only the first ' . number_format($rec['cut']) . ' words of the post.</p>') !== false, 'notes: the section says they cover only the start');
// Notes for a short post: no line, no 'cut' key.
setup(['check_limit' => 0]);
story();
cd_http_reply(200, typos_ok()); cd_http_reply(200, notes_one());
$c = click();
check(!isset(get_post_meta(42, '_ogm_eqa_notes', true)['cut']) && strpos($c['notes']['payload']['data']['html'], 'ogm-eqa-cut') === false, 'notes for a short post: no cut');

// Background typo job: the job carries the cut, and its result stores it.
setup(['check_limit' => 0, 'notes_enabled' => 0]);
story(['post_content' => long_story()]);
$GLOBALS['cd_filters']['ogm_eqa_background'] = function ($on) { return true; };
$GLOBALS['cd_filters']['ogm_eqa_inline_wait'] = function ($w) { return 0; };
cd_http_reply(200, ['id' => 'resp_t', 'object' => 'response', 'status' => 'queued', 'background' => true]);
$c = click();
$job = get_post_meta(42, '_ogm_eqa_scan_job', true);
check(is_array($job) && ($job['cut'] ?? 0) > 6000, 'background: the typo job carries the cut', json_encode($job['cut'] ?? null));
cd_get_reply(200, reply('{"issues":[]}') + ['id' => 'resp_t']);
status();
check((int)get_post_meta(42, '_ogm_eqa_cut', true) === (int)$job['cut'], 'background: the finished job stores the cut');
// A job stored by 2.7 (no 'cut'): the whole post is assumed.
update_post_meta(42, '_ogm_eqa_cut', 123);
cd_call('apply_scan_result', 42, ['provider' => 'openai', 'model' => 'gpt-6-luna', 'hash' => 'h'], ['report' => 'No issues found.', 'input_tokens' => 0, 'output_tokens' => 0]);
check(get_post_meta(42, '_ogm_eqa_cut', true) === '', 'a job from 2.7 (no cut) clears the line');
// A password set later clears the cut with the rest of the typo meta.
update_post_meta(42, '_ogm_eqa_cut', 123);
$GLOBALS['cd_posts'][42]->post_password = 'pw';
cd_call('run_typos', 42, 1, '', 0);
check(get_post_meta(42, '_ogm_eqa_cut', true) === '', 'a password-protected post: the cut is cleared with the report');

/* ========================================================= settings === */
function san(array $in, array $stored = []) {
    update_option('ogm_eqa_settings', $stored + ['provider' => 'openai', 'openai_model' => 'gpt-6-luna', 'anthropic_model' => 'claude-haiku-5-5']);
    return OGM_Editorial_QA::sanitize_settings($in + ['provider' => 'openai', 'openai_model' => 'gpt-6-luna', 'anthropic_model' => 'claude-haiku-5-5']);
}
setup();
foreach ([['new', 'new'], ['keep', 'keep'], ['bogus', 'keep'], [null, 'keep']] as [$v, $want]) {
    $o = san($v === null ? [] : ['notes_recheck' => $v]);
    check($o['notes_recheck'] === $want, 'sanitize notes_recheck: ' . var_export($v, true) . " → $want");
}
foreach ([['60,000', 60000], ['60 000', 60000], ['1', 2000], ['', 40000], ['999999', 200000], ['lots', 40000], [null, 40000]] as [$v, $want]) {
    $o = san($v === null ? [] : ['max_input_chars' => $v]);
    check($o['max_input_chars'] === $want, 'sanitize max_input_chars: ' . var_export($v, true) . " → $want", (string)$o['max_input_chars']);
}

/* =========================================================== prices === */
setup();
$v = cd_call('price_view', 'gpt-6-luna');
check($v['line'] === 'Cost estimates for gpt-6-luna use Copydesk’s list price: $0.10 input / $0.50 output per million tokens.' && $v['warn'] === false && $v['in'] === '' && $v['out'] === '' && $v['pin'] === '0.10' && $v['pout'] === '0.50', 'price_view: a listed model', json_encode($v));
$v = cd_call('price_view', 'acme-writer-9');
check($v['warn'] === true && strpos($v['line'], 'Copydesk has no price for acme-writer-9, so its costs are estimated at $5.00 input / $25.00 output per million tokens, which may be far off.') === 0 && $v['pin'] === '5.00', 'price_view: an unlisted model warns (the fallback)', json_encode($v));

// Saving a price for the chosen model.
$o = san(['openai_price_in' => '0.2', 'openai_price_out' => '0.8']);
check($o['prices'] === ['gpt-6-luna' => ['in' => 0.2, 'out' => 0.8]], 'sanitize: a price for the chosen model is kept', json_encode($o['prices']));
$o = san(['openai_price_in' => '$0.2', 'openai_price_out' => '']);
check($o['prices'] === ['gpt-6-luna' => ['in' => 0.2, 'out' => 0.5]], 'sanitize: an empty half takes the list price ($ allowed)', json_encode($o['prices']));
$o = san(['openai_price_in' => '', 'openai_price_out' => '1,000']);
check($o['prices'] === ['gpt-6-luna' => ['in' => 0.1, 'out' => 1000.0]], 'sanitize: commas allowed', json_encode($o['prices']));
$o = san(['openai_model' => 'acme-writer-9', 'openai_price_in' => '3', 'openai_price_out' => '']);
check($o['prices'] === ['acme-writer-9' => ['in' => 3.0, 'out' => 25.0]], 'sanitize: an unlisted model’s empty half takes the fallback', json_encode($o['prices']));
$o = san(['openai_price_in' => '', 'openai_price_out' => ''], ['prices' => ['gpt-6-luna' => ['in' => 0.2, 'out' => 0.8], 'gpt-6-sol' => ['in' => 3, 'out' => 9]]]);
check($o['prices'] === ['gpt-6-sol' => ['in' => 3.0, 'out' => 9.0]], 'sanitize: both empty removes the chosen model’s price; others are kept', json_encode($o['prices']));
$o = san(['openai_price_in' => '-1', 'openai_price_out' => 'free']);
check($o['prices'] === [], 'sanitize: negative or text counts as empty', json_encode($o['prices']));
$o = san([], ['prices' => ['gpt-6-luna' => ['in' => 0.2, 'out' => 0.8]]]);
check($o['prices'] === ['gpt-6-luna' => ['in' => 0.2, 'out' => 0.8]], 'sanitize: a save without the fields keeps stored prices');
$o = san(['openai_model' => 'GPT-6-Luna', 'openai_price_in' => '0.3', 'openai_price_out' => '0.9']);
check(isset($o['prices']['gpt-6-luna']) && count($o['prices']) === 1, 'sanitize: the key is lowercase', json_encode($o['prices']));
$o = san(['openai_price_in' => '0.12345', 'openai_price_out' => '1']);
check($o['prices']['gpt-6-luna']['in'] === 0.1235, 'sanitize: rounded to 4 places', json_encode($o['prices']));
$o = san(['anthropic_price_in' => '2', 'anthropic_price_out' => '7']);
check(($o['prices']['claude-haiku-5-5'] ?? null) === ['in' => 2.0, 'out' => 7.0], 'sanitize: Anthropic’s model too', json_encode($o['prices']));
$many = [];
for ($i = 0; $i < 60; $i++) $many["m-$i"] = ['in' => 1, 'out' => 2];
$o = san([], ['prices' => $many]);
check(count($o['prices']) === 50 && isset($o['prices']['m-59']) && !isset($o['prices']['m-9']), 'sanitize: at most 50 prices, the newest kept');
$o = san(['prices' => ['x' => 'junk', 'ok' => ['in' => '1', 'out' => '2'], 'bad' => ['in' => 'a', 'out' => 1]]]);
check($o['prices'] === ['ok' => ['in' => 1.0, 'out' => 2.0]], 'sanitize: a whole settings array’s prices are cleaned', json_encode($o['prices']));

// The custom price is what costs use.
setup(['prices' => ['gpt-6-luna' => ['in' => 0.2, 'out' => 0.8]]]);
check(cd_call('cost_micros', 'gpt-6-luna', 1000000, 1000000) === 1000000, 'cost_micros: the custom price beats the list (0.2 + 0.8 per million)');
check(cd_call('cost_micros', 'gpt-6-luna-2026-10-01', 1000000, 0) === 100000, 'cost_micros: an override is for that exact model (a dated id keeps the list price)');
check(cd_call('cost_micros', 'gpt-6-sol', 1000000, 0) === 2000000, 'cost_micros: other models keep the list price');
$v = cd_call('price_view', 'gpt-6-luna');
check($v['line'] === 'Cost estimates for gpt-6-luna use your price: $0.20 input / $0.80 output per million tokens.' && $v['in'] === '0.20' && $v['out'] === '0.80' && $v['pin'] === '0.10' && !$v['warn'], 'price_view: the custom price', json_encode($v));
setup(['prices' => ['acme-writer-9' => ['in' => 1, 'out' => 3]], 'openai_model' => 'acme-writer-9']);
check(cd_call('cost_micros', 'acme-writer-9', 1000000, 1000000) === 4000000 && cd_call('price_view', 'acme-writer-9')['warn'] === false, 'an unlisted model with a custom price: no fallback, no warning');
setup(['prices' => ['gpt-6-luna' => ['in' => 0.2, 'out' => 0.8]], 'check_limit' => 0, 'notes_enabled' => 0]);
story();
cd_http_reply(200, reply('{"issues":[]}', 1000000, 0));
click();
$rows = array_map(function ($r) { return $r['data']; }, $GLOBALS['wpdb']->inserts);
check(count($rows) === 1 && $rows[0]['cost_micros'] === 200000, 'a check is billed at the custom price', json_encode($rows));
setup(['prices' => ['gpt-6-luna' => ['in' => 'x', 'out' => 0.8]]]);
check(cd_call('cost_micros', 'gpt-6-luna', 1000000, 0) === 100000, 'a malformed stored price is ignored');

// The Settings page: the price block under each model.
setup(['prices' => ['gpt-6-luna' => ['in' => 0.2, 'out' => 0.8]]]);
ob_start(); OGM_Editorial_QA::render_settings_page(); $page = ob_get_clean();
check(preg_match('/<div class="ogm-eqa-price" data-prices="([^"]*)">/', $page, $m) === 1, 'settings page: the price block');
$map = json_decode(html_entity_decode($m[1] ?? '', ENT_QUOTES), true);
check(is_array($map) && isset($map['gpt-6-luna']) && $map['gpt-6-luna']['in'] === '0.20' && strpos($map['gpt-6-luna']['line'], 'use your price') !== false, 'settings page: data-prices has each model’s view', json_encode($map['gpt-6-luna'] ?? null));
check(strpos($page, 'name="ogm_eqa_settings[openai_price_in]" type="text" inputmode="decimal" size="7" value="0.20" placeholder="0.10"') !== false, 'settings page: the OpenAI input price field shows the custom price, the list price as placeholder');
check(strpos($page, 'name="ogm_eqa_settings[anthropic_price_out]"') !== false, 'settings page: Anthropic has price fields too');
check(strpos($page, '<label for="ogm-eqa-openai-price-in">Your price per million tokens:</label>') !== false, 'settings page: the price fields are labelled');
check(strpos($page, 'name="ogm_eqa_settings[notes_recheck]" value="keep"  checked=\'checked\'') !== false || strpos($page, 'name="ogm_eqa_settings[notes_recheck]" value="keep" ' . " checked='checked'") !== false, 'settings page: Keep its notes is selected by default');
check(strpos($page, 'id="ogm-eqa-max-input" name="ogm_eqa_settings[max_input_chars]" type="number" min="2000" max="200000" step="1000" value="40000"') !== false, 'settings page: Longest text checked, 40,000');
check(strpos($page, 'About 6,700 words.') !== false, 'settings page: about how many words');
setup(['openai_model' => 'acme-writer-9']);
ob_start(); OGM_Editorial_QA::render_settings_page(); $page = ob_get_clean();
check(strpos($page, '<p class="description ogm-eqa-price-line is-warning">Copydesk has no price for acme-writer-9') !== false, 'settings page: an unlisted model shows the warning');

/* ======================================================= box markup === */
setup();
story(['post_author' => 1]);
$html = box_html();
check(strpos($html, ' data-autosave-saves="1"') !== false, 'box: the author’s own draft — an autosave saves the post');
check(strpos($html, '<p class="ogm-eqa-anyway-row" hidden><button type="button" class="button-link ogm-eqa-anyway">Check the saved version anyway</button></p>') !== false, 'box: the hidden “Check the saved version anyway” row');
story(['post_author' => 2]);
check(strpos(box_html(), 'data-autosave-saves') === false, 'box: someone else’s draft — an autosave is a revision');
story(['post_status' => 'publish']);
check(strpos(box_html(), 'data-autosave-saves') === false, 'box: a published post — an autosave is a revision');
story(['post_status' => 'pending']);
check(strpos(box_html(), 'data-autosave-saves') === false, 'box: a pending post — an autosave is a revision');

cd_done('recheck_test');
