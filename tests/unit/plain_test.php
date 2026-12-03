<?php
/**
 * 2.5.0: paragraphs to paste, and emoji-safe storage.
 *
 * - How many paragraphs to add each check asks for (the notes_adds setting,
 *   1–3, default 2): the fixed count line, the cap, the request.
 * - Only the paragraphs to add are drafted: a 2.5 job's notes carry no
 *   wording (2.9.0: so does any job, the 2.4 branch is gone).
 * - The smaller notes fold under "More suggestions (n)".
 * - Characters outside the Basic Multilingual Plane (emoji, flags) are
 *   stored as entities and restored on read: an older site's utf8mb3 table
 *   refuses them, which lost the notes job of every story with an emoji in
 *   an embedded tweet and showed "the server may have cut the request off".
 *   A job or record the database still refuses is stopped and reported.
 * Run: php tests/unit/plain_test.php   (or bash tests/run.sh)
 */
require dirname(__DIR__) . '/bootstrap.php';

// Scripted GETs (status checks of a background job).
$GLOBALS['cd_gets'] = []; $GLOBALS['cd_get_log'] = [];
function cd_get_reply($code, $body) { $GLOBALS['cd_gets'][] = ['code' => $code, 'body' => is_string($body) ? $body : json_encode($body)]; }
function wp_remote_get($url, $args = []) {
    $GLOBALS['cd_get_log'][] = ['url' => $url, 'args' => $args];
    $r = array_shift($GLOBALS['cd_gets']);
    return $r === null ? new WP_Error('http_request_failed', 'No scripted GET') : $r;
}

function pl_reset(array $settings = [], $background = true) {
    cd_reset();
    $GLOBALS['cd_gets'] = []; $GLOBALS['cd_get_log'] = [];
    $GLOBALS['cd_filters']['ogm_eqa_background'] = function ($on) use ($background) { return $background; };
    $GLOBALS['cd_filters']['ogm_eqa_inline_wait'] = function ($w) { return 0; };
    update_option('ogm_eqa_db_version', '2');
    update_option('ogm_eqa_settings', $settings + ['provider' => 'openai', 'openai_api_key' => 'k', 'openai_model' => 'gpt-6-luna',
        'anthropic_api_key' => 'ak', 'anthropic_model' => 'claude-haiku-5-5', 'notes_enabled' => 1, 'notes_wording' => 1,
        'post_types' => ['post'], 'check_limit' => 0]);
}
function meta($id, $k) { return $GLOBALS['cd_meta'][$id][$k] ?? null; }
function post_body($i) { return json_decode($GLOBALS['cd_http_log'][$i]['args']['body'], true); }
function queued($id = 'resp_1') { return ['id' => $id, 'object' => 'response', 'status' => 'queued', 'background' => true]; }
function done_with(array $payload, $id = 'resp_1') {
    return ['id' => $id, 'status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode($payload)]]]],
        'usage' => ['input_tokens' => 1500, 'output_tokens' => 500]];
}
function check_start($post_id) { return cd_ajax('ajax_check', ['nonce' => 'n', 'post_id' => $post_id]); }
function check_part($part, $post_id, $check_id) { return cd_ajax('ajax_check_' . $part, ['nonce' => 'n', 'post_id' => $post_id, 'check_id' => $check_id]); }
function check_status($post_id) { return cd_ajax('ajax_check_status', ['nonce' => 'n', 'post_id' => $post_id]); }
function click_notes($post_id) {
    $s  = check_start($post_id);
    $id = (string)($s['payload']['data']['check_id'] ?? '');
    return ['id' => $id, 'part' => $id !== '' ? check_part('notes', $post_id, $id) : null];
}
function notes_text($r) { return trim(preg_replace('/\s+/', ' ', strip_tags((string)($r['payload']['data']['notes']['html'] ?? '')))); }

// A story shaped like the one that failed on staging: a tweet whose emoji
// WordPress stored as an entity, and a flag pair in a later paragraph.
const EMOJI_STORY = "<p>Three attorneys representing the rapper in the defamation suit have filed a motion to withdraw over alleged unpaid legal fees.</p>\n"
    . "<p>The rapper has pushed back, saying the lawyers were overcharging him for work he never approved.</p>\n"
    . "<blockquote class=\"twitter-tweet\"><p lang=\"en\" dir=\"ltr\">He is reportedly being dropped by 3 of his attorneys over 6 months of unpaid fees &#x1f440; <a href=\"https://t.co/x\">pic.twitter.com/x</a></p>&mdash; A Fan (@fan) <a href=\"https://x.com/fan/status/1\">September 16, 2026</a></blockquote>\n"
    . "<p>The case is pending in federal court in New York, where the firm says it is owed a substantial balance &#x1f1ea;&#x1f1fa;.</p>";
function emoji_post() { return cd_add_post(['ID' => 31, 'post_title' => 'Lawyers drop the rapper over unpaid fees', 'post_content' => EMOJI_STORY, 'post_type' => 'post', 'post_status' => 'draft']); }
const PARAS3 = ['The city council voted 5 to 2 on Tuesday night to approve a new parking fee for the downtown blocks around the courthouse.', 'The mayor said the fee was needed now because the roads downtown have gone years without repair and the budget has no room left.', 'The meters go live on the first of next month and will cost two dollars an hour on weekdays, with Sundays still free.'];

/* ------------------------------------------------------------- settings */
pl_reset();
check(cd_call('defaults')['notes_adds'] === 2 && OGM_Editorial_QA::ADDS_CHOICES === [1, 2, 3], 'settings: notes_adds defaults to 2, choices 1–3');
$san = function ($v) { return OGM_Editorial_QA::sanitize_settings($v === null ? [] : ['notes_adds' => $v])['notes_adds']; };
check($san('3') === 3 && $san('1') === 1 && $san(2) === 2, 'sanitize: 1, 2, 3 kept');
check($san('0') === 1 && $san('-4') === 1 && $san('9') === 3 && $san('abc') === 2 && $san(null) === 2 && $san('') === 2, 'sanitize: out of range → the nearest end; junk or missing → 2');
foreach ([[1, 1, 2, '2 drafted paragraphs'], [1, 1, 1, '1 drafted paragraph'], [1, 0, 3, '3 paragraphs to suggest'], [1, 0, 1, '1 paragraph to suggest'], [0, 1, 2, 'Off']] as [$on, $wd, $n, $want]) {
    ob_start(); cd_call('render_settings_sidebar', ['notes_enabled' => $on, 'notes_wording' => $wd, 'notes_adds' => $n] + cd_call('defaults')); $side = ob_get_clean();
    check(strpos($side, '<span class="label">Editor’s Notes</span><span class="value">' . $want . '</span>') !== false, "sidebar (2.5.0): $want");
}

// The settings page: the saved count is the one selected.
if (!function_exists('get_post_types')) { function get_post_types($a = [], $o = 'names') { return ['post' => (object)['name' => 'post', 'label' => 'Posts', 'labels' => (object)['name' => 'Posts', 'singular_name' => 'Post']]]; } }
if (!function_exists('settings_fields')) { function settings_fields($g) {} }
if (!function_exists('submit_button')) { function submit_button(...$a) {} }
if (!function_exists('add_query_arg')) { function add_query_arg(...$a) { return is_string($a[0] ?? null) ? $a[0] : ''; } }
foreach ([3, 1] as $n) {
    pl_reset(['notes_adds' => $n]);
    ob_start(); OGM_Editorial_QA::render_settings_page(); $page = ob_get_clean();
    preg_match('/<select id="ogm-eqa-notes-adds" name="ogm_eqa_settings\[notes_adds\]">(.*?)<\/select>/s', $page, $sel);
    check(isset($sel[1]) && substr_count($sel[1], '<option ') === 3 && strpos($sel[1], '<option value="' . $n . '" selected=\'selected\'>' . $n . '</option>') !== false && substr_count($sel[1], "selected='selected'") === 1, "settings page: Paragraphs to add, 1–3, $n selected", $sel[1] ?? '');
}
check(strpos($page, '<label for="ogm-eqa-notes-adds">Paragraphs to add</label>') !== false, 'settings page: the select is labelled');

/* -------------------------------------------------------------- request */
pl_reset(['notes_adds' => 3], false);
$p = cd_add_post(['ID' => 12, 'post_title' => 'Council approves parking fee', 'post_content' => '<p>' . implode('</p><p>', PARAS3) . '</p>', 'post_type' => 'post', 'post_status' => 'draft']);
$req = cd_call('notes_request', $p, cd_call('settings'));
check($req['adds'] === 3, 'request: asks for the set number of paragraphs');
$ctx = cd_call('notes_context', $req);
check($ctx['adds'] === 3 && !isset($ctx['style']) && !isset($ctx['layout']), 'context (2.5.0): the count travels with the job (2.9.0: no style / layout — every job is plain)');
$adds4 = [];
foreach ([1, 2, 3, 0] as $i => $para) {
    $adds4[] = ['paragraph' => $para, 'add' => "Sums up part $i of the story.", 'check' => '',
        'wording' => "So the fee is now set for part $i of downtown. Drivers will pay at the meters or with the app. The council says the money fixes roads."];
}
$notes2 = [['type' => 'question', 'paragraph' => 2, 'note' => 'Say who runs the meters.', 'why' => 'Readers will ask.', 'wording' => 'Council member Sam Lee runs the meter program.'],
           ['type' => 'source', 'paragraph' => 0, 'note' => 'Link the ordinance.', 'why' => 'Primary source.', 'wording' => '']];
cd_http_reply(200, done_with(['add' => $adds4, 'notes' => $notes2]));
$rec = cd_call('generate_editor_notes', $p, cd_call('settings'));
$b = post_body(0);
$ins = $b['instructions'] ?? ($b['input'][0]['content'] ?? '');
check(is_string($ins) && strpos($ins, OGM_Editorial_QA::adds_instruction(3) . "\n\n" . OGM_Editorial_QA::wording_instructions()) !== false, 'sent: the count line, then the drafts block');
$schema = $b['text']['format']['schema'] ?? null;
check(is_array($schema) && isset($schema['properties']['add']['items']['properties']['wording']) && !isset($schema['properties']['notes']['items']['properties']['wording']), 'sent: a schema with wording for the paragraphs only');
check(count($rec['add']) === 3 && array_column($rec['add'], 'paragraph') === [1, 2, 3], 'finish: at most the count asked for (3 of 4: the model\'s first three; 2.5.1 sorts them, already in story order here)');
check(array_column($rec['notes'], 'wording') === ['', ''] && !isset($rec['notes'][0]['nodraft']) && ($rec['style'] ?? '') === 'plain', 'finish (2.5.0): a note\'s wording is ignored — no wording, no no-draft code — and the record says plain');

pl_reset(['notes_adds' => 1], false);
$p = cd_add_post(['ID' => 12, 'post_title' => 'Council approves parking fee', 'post_content' => '<p>' . implode('</p><p>', PARAS3) . '</p>', 'post_type' => 'post', 'post_status' => 'draft']);
cd_http_reply(200, done_with(['add' => $adds4, 'notes' => $notes2]));
$rec = cd_call('generate_editor_notes', $p, cd_call('settings'));
check(count($rec['add']) === 1 && strpos(post_body(0)['instructions'] ?? '', 'Return exactly 1 item in add.') !== false, 'notes_adds 1: one paragraph asked for, one kept');

// 2.9.0: a job 2.4 started (no style, no count) can't still be running —
// a job lives 15 minutes at most — so it finishes like any other: no note
// wording, the record says plain; the count missing → the default, 2.
pl_reset();
cd_add_post(['ID' => 12, 'post_title' => 'Council approves parking fee', 'post_content' => '<p>' . implode('</p><p>', PARAS3) . '</p>', 'post_type' => 'post', 'post_status' => 'draft']);
$old = ['provider' => 'openai', 'model' => 'gpt-6-luna', 'effort' => '', 'hash' => 'h', 'title' => 'Council approves parking fee', 'paragraphs' => PARAS3,
    'wording' => true, 'layout' => 'grow', 'truncated_message' => '', 'check_id' => ''];
$r24 = cd_call('finish_notes', 12, $old, ['payload' => ['add' => $adds4, 'notes' => $notes2], 'input_tokens' => 0, 'output_tokens' => 0]);
check(count($r24['add']) === 2 && $r24['notes'][0]['wording'] === '' && ($r24['style'] ?? '') === 'plain' && ($r24['layout'] ?? '') === 'grow', 'a job with no style or count (2.9.0): finished as today\'s — two paragraphs, no note wording');

/* --------------------------------------------------------------- render */
pl_reset();
cd_add_post(['ID' => 12, 'post_title' => 'Council approves parking fee', 'post_content' => '<p>' . implode('</p><p>', PARAS3) . '</p>', 'post_type' => 'post', 'post_status' => 'draft']);
$base = ['gmt' => '2026-11-11 20:00:00', 'hash' => 'x', 'provider' => 'openai', 'model' => 'm', 'cost' => null, 'paragraphs' => 3, 'order' => 'rank', 'wording' => 1, 'layout' => 'grow', 'style' => 'plain'];
$add1 = ['paragraph' => 2, 'excerpt' => 'Second paragraph', 'add' => 'Sums up the fee fight.', 'check' => '', 'wording' => 'So the fight is now about money. The mayor says the fee was needed now.', 'flags' => []];
$noteQ = ['type' => 'question', 'paragraph' => 2, 'excerpt' => 'Second paragraph', 'note' => 'Say who runs the meters.', 'why' => 'Readers will ask.', 'wording' => ''];
update_post_meta(12, '_ogm_eqa_notes', wp_slash($base + ['add' => [$add1], 'notes' => [$noteQ, $noteQ + ['note' => 'Link the ordinance.', 'type' => 'source']]]));
$html = cd_call('render_notes_html', 12);
check(strpos($html, '</ul><details class="ogm-eqa-more"><summary class="ogm-eqa-more-toggle">More suggestions (2)</summary><ul class="ogm-eqa-notes">') !== false && substr_count($html, '<li class="ogm-eqa-note ogm-eqa-note-') === 2
    && strpos($html, '<details') > strpos($html, 'So the fight is now about money.'), 'render: the paragraph first, then the notes folded under More suggestions (2)', $html);
check(strpos($html, '<details class="ogm-eqa-more" open') === false, 'render: folded (closed) by default');
check(strpos($html, 'Check:') === false, 'render: an empty check line isn\'t shown');
update_post_meta(12, '_ogm_eqa_notes', wp_slash($base + ['add' => [], 'notes' => [$noteQ]]));
$html = cd_call('render_notes_html', 12);
check(strpos($html, '<details') === false && strpos($html, 'Say who runs the meters.') !== false, 'render: no paragraphs → the notes show as they are, not folded');
update_post_meta(12, '_ogm_eqa_notes', wp_slash($base + ['add' => [$add1], 'notes' => []]));
check(strpos(cd_call('render_notes_html', 12), '<details') === false, 'render: no notes → no fold');
delete_post_meta(12, '_ogm_eqa_notes');
check(strpos(cd_call('render_notes_section', 12), 'Paragraphs to paste into this story, written out for you in plain words') !== false, 'render: the empty state says what the notes are now');

/* ------------------------------------------------- storable / restored */
$s = 'fees 👀 and flags 🇪🇺🇨🇦 — curly ’ ⟦link⟧ é 中';
$st = cd_call('storable', $s);
check($st === 'fees &#x1f440; and flags &#x1f1ea;&#x1f1fa;&#x1f1e8;&#x1f1e6; — curly ’ ⟦link⟧ é 中', 'storable: each character outside the BMP → a lowercase hex entity; everything else as is', $st);
check(cd_call('restored', $st) === $s, 'restored: the exact text back');
check(!preg_match('/[\x{10000}-\x{10FFFF}]/u', serialize(cd_call('storable', ['a' => [$s, 7, null, true], 'b' => $s]))), 'storable: through nested arrays (nothing outside the BMP left)');
check(cd_call('storable', ['a' => [$s, 7, null, true]]) === ['a' => [$st, 7, null, true]] && cd_call('restored', ['a' => [$st, 7, null, true]]) === ['a' => [$s, 7, null, true]], 'storable/restored: keys and non-strings kept');
check(cd_call('restored', 'a &#x2019; b &#x0001f440; &#xffff; &#X1F440;') === 'a &#x2019; b &#x0001f440; &#xffff; &#X1F440;', 'restored: only what storable() writes — no BMP entity, no zero-padded or upper-case form');
check(cd_call('restored', '&#x110000; &#x1f440;') === '&#x110000; 👀', 'restored: past U+10FFFF stays as is');
check(cd_call('restored', '&#x02019; &#x0fffd;') === '&#x02019; &#x0fffd;', 'restored: a zero-padded BMP entity stays as is');
$bad = "bad \xff byte 👀";
check(cd_call('storable', $bad) === $bad, 'storable: invalid UTF-8 is left alone (nothing to encode safely)');

// A background job asks for the set count too.
pl_reset(['notes_adds' => 3]);
emoji_post();
cd_http_reply(200, queued());
click_notes(31);
check(strpos((string)(post_body(0)['instructions'] ?? ''), "\n\n" . OGM_Editorial_QA::adds_instruction(3) . "\n\n") !== false && (meta(31, '_ogm_eqa_notes_job')['adds'] ?? 0) === 3, 'background job: the count line sent, the count stored with the job');

/* ------------------------------------- the staging failure, end to end */
// Before 2.5.0 the job's paragraphs held the decoded 👀, a utf8mb3 table
// refused the whole value, no job was stored, and the next status check
// reported "the server may have cut the request off".
pl_reset();
$GLOBALS['cd_meta_utf8mb3'] = true;
emoji_post();
cd_http_reply(200, queued());
$c = click_notes(31);
$job = meta(31, '_ogm_eqa_notes_job');
check(is_array($job) && ($job['id'] ?? '') === 'resp_1', 'utf8mb3: the notes job is stored', json_encode($c['part']));
check(is_array($job) && strpos(json_encode($job['paragraphs'], JSON_UNESCAPED_UNICODE), '&#x1f440;') !== false && strpos(json_encode($job['paragraphs'], JSON_UNESCAPED_UNICODE), '👀') === false, 'utf8mb3: stored with the emoji as an entity');
$read = cd_call('read_job', 31, '_ogm_eqa_notes_job');
check(strpos(implode("\n", $read['paragraphs']), '👀') !== false && strpos(implode("\n", $read['paragraphs']), '🇪🇺') !== false, 'read_job: the emoji are back, as the request sent them');
check(strpos(post_body(0)['input'] ?? json_encode(post_body(0)), '👀') !== false || strpos(json_encode(post_body(0), JSON_UNESCAPED_UNICODE), '👀') !== false, 'the request itself still sends the emoji (only storage changes)');
$wording = 'So the fight is now about money 👀. The lawyers say the bills went unpaid. The rapper says they were too high.';
cd_get_reply(200, done_with(['add' => [['paragraph' => 2, 'add' => 'Sums up the fee fight.', 'check' => '', 'wording' => $wording]],
    'notes' => [['type' => 'source', 'paragraph' => 0, 'note' => 'Link the motion 🇪🇺.', 'why' => 'Primary source.']]]));
$st = check_status(31);
$rec = meta(31, '_ogm_eqa_notes');
check(($st['payload']['data']['notes']['status'] ?? '') === 'done' && is_array($rec), 'utf8mb3: the notes finish and are stored', notes_text($st));
check(is_array($rec) && $rec['add'][0]['wording'] === 'So the fight is now about money &#x1f440;. The lawyers say the bills went unpaid. The rapper says they were too high.', 'utf8mb3: the stored draft holds the emoji as an entity');
$html = cd_call('render_notes_html', 31);
check(strpos($html, 'So the fight is now about money 👀.') !== false && strpos($html, '&amp;#x1f440;') === false && strpos($html, '&#x1f440;') === false, 'render: the emoji shows as itself (restored, not an escaped entity)');
check(strpos($html, 'data-copy="' . htmlspecialchars($wording, ENT_QUOTES, 'UTF-8', true) . '"') !== false, 'render: Copy gets the exact text, emoji included');
check(strpos($html, 'Link the motion 🇪🇺.') !== false, 'render: a note\'s emoji too');
check(strpos(notes_text($st), 'cut the request off') === false, 'no "cut off" error');

// The typo check's job carries the checked text: an emoji in the headline.
pl_reset();
$GLOBALS['cd_meta_utf8mb3'] = true;
cd_add_post(['ID' => 33, 'post_title' => 'Fans react &#x1f525; to the news', 'post_content' => '<p>Some text with a typo teh in it.</p>', 'post_type' => 'post', 'post_status' => 'draft']);
cd_http_reply(200, queued('resp_t'));
$s = check_start(33);
check_part('typos', 33, (string)($s['payload']['data']['check_id'] ?? ''));
$tj = meta(33, '_ogm_eqa_scan_job');
check(is_array($tj) && strpos((string)$tj['text'], '&#x1f525;') !== false, 'utf8mb3: the typo job is stored, its text\'s emoji as an entity');
$tr = cd_call('read_job', 33, '_ogm_eqa_scan_job');
check(is_array($tr) && strpos((string)$tr['text'], '🔥') !== false, 'read_job: the typo job\'s text is the text that was sent');
// A typo report quoting the emoji is stored and shown.
cd_call('apply_scan_result', 33, ['provider' => 'openai', 'model' => 'gpt-6-luna', 'effort' => '', 'hash' => 'h', 'sig' => 's', 'user_id' => 1, 'check_id' => ''],
    ['report' => "1. TITLE: change 'react 🔥 to' to 'react 🔥 to the'", 'issues' => 1, 'input_tokens' => 10, 'output_tokens' => 5]);
$rep = meta(33, '_ogm_eqa_report');
check(is_string($rep) && strpos($rep, '🔥') === false, 'utf8mb3: a report quoting an emoji is stored (as an entity)', (string)$rep);
$th = cd_call('render_typos_html', 33);
check(strpos($th, '🔥') !== false && strpos($th, '#x1f525') === false, 'render: the report shows the emoji itself', $th);

/* ---------------------------------------- the database still refuses */
// A job the database won't store is stopped, and the box says what happened.
pl_reset();
emoji_post();
$GLOBALS['cd_meta_refuse_keys'] = ['_ogm_eqa_notes_job'];
cd_http_reply(200, queued());
cd_http_reply(200, ['id' => 'resp_1', 'status' => 'cancelled', 'usage' => ['input_tokens' => 300, 'output_tokens' => 0]]);
$c = click_notes(31);
$urls = array_column($GLOBALS['cd_http_log'], 'url');
check(count($urls) === 2 && substr($urls[1], -strlen('/responses/resp_1/cancel')) === '/responses/resp_1/cancel', 'refused job: stopped at once (cancel sent)', json_encode($urls));
$err = meta(31, '_ogm_eqa_notes_error');
check(is_array($err) && $err['message'] === OGM_Editorial_QA::STORE_FAILED, 'refused job: the box says the database refused it — not that the server cut it off');
check(strpos(notes_text(check_status(31)), 'couldn’t save this check in the database') !== false, 'refused job: shown in the box');
$led = array_map(function ($r) { return $r['data']; }, $GLOBALS['wpdb']->inserts);
check(count($led) === 1 && $led[0]['kind'] === 'notes' && $led[0]['input_tokens'] === 300, 'refused job: what it used is in the cost ledger');

// A typo job likewise.
pl_reset();
cd_add_post(['ID' => 33, 'post_title' => 'A headline', 'post_content' => '<p>Some text with a typo teh in it.</p>', 'post_type' => 'post', 'post_status' => 'draft']);
$GLOBALS['cd_meta_refuse_keys'] = ['_ogm_eqa_scan_job'];
cd_http_reply(200, queued('resp_t'));
cd_http_reply(200, ['id' => 'resp_t', 'status' => 'cancelled']);
$s = check_start(33);
check_part('typos', 33, (string)($s['payload']['data']['check_id'] ?? ''));
check((string)meta(33, '_ogm_eqa_error') === OGM_Editorial_QA::STORE_FAILED && substr($GLOBALS['cd_http_log'][1]['url'] ?? '', -7) === '/cancel', 'refused typo job: stopped and reported');

// Finished notes the database won't store: reported, not lost silently.
pl_reset();
cd_add_post(['ID' => 12, 'post_title' => 'Council approves parking fee', 'post_content' => '<p>' . implode('</p><p>', PARAS3) . '</p>', 'post_type' => 'post', 'post_status' => 'draft']);
$GLOBALS['cd_meta_refuse_keys'] = ['_ogm_eqa_notes'];
$ctx = cd_call('notes_context', cd_call('notes_request', get_post(12), cd_call('settings')));
$fr = cd_call('finish_notes', 12, $ctx, ['payload' => ['add' => $adds4, 'notes' => []], 'input_tokens' => 10, 'output_tokens' => 10]);
check(is_wp_error($fr) && $fr->get_error_code() === 'ogm_eqa_store_failed' && (meta(12, '_ogm_eqa_notes_error')['message'] ?? '') === OGM_Editorial_QA::STORE_FAILED, 'refused notes: an error, shown in the box');

cd_done('plain_test');
