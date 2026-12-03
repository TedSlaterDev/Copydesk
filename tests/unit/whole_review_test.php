<?php
/**
 * The fixes from the first whole-plugin review (2.7.3): a long quote no
 * longer empties the typo check (and a text-preparation failure stops the
 * check instead of sending an empty body), backslashes survive in the typo
 * report, a status check that loses the finish race keeps waiting instead of
 * reporting a cut-off, the backstop is scheduled as soon as a job is stored,
 * the backstop checks each job once instead of sleeping in the cron run, no
 * write-only user ids are kept on posts, and the Settings page never prints
 * a stored API key.
 * Run: php tests/unit/whole_review_test.php   (or bash tests/run.sh)
 */
require dirname(__DIR__) . '/bootstrap.php';

// Scripted GETs (status checks), as in background_test.php.
$GLOBALS['cd_gets'] = []; $GLOBALS['cd_get_log'] = [];
function cd_get_reply($code, $body) { $GLOBALS['cd_gets'][] = ['code' => $code, 'body' => is_string($body) ? $body : json_encode($body)]; }
$GLOBALS['cd_on_get'] = null;
function wp_remote_get($url, $args = []) {
    $GLOBALS['cd_get_log'][] = ['url' => $url, 'args' => $args];
    if ($GLOBALS['cd_on_get']) ($GLOBALS['cd_on_get'])();
    $r = array_shift($GLOBALS['cd_gets']);
    return $r === null ? new WP_Error('http_request_failed', 'No scripted GET') : $r;
}
function selected($a, $b, $echo = true) { return ''; }

function bg_reset(array $settings = []) {
    cd_reset();
    $GLOBALS['cd_gets'] = []; $GLOBALS['cd_get_log'] = []; $GLOBALS['cd_on_get'] = null;
    $GLOBALS['cd_filters']['ogm_eqa_background'] = function ($on) { return true; };
    $GLOBALS['cd_filters']['ogm_eqa_inline_wait'] = function ($w) { return 0; };
    update_option('ogm_eqa_db_version', '2');
    update_option('ogm_eqa_settings', $settings + ['provider' => 'openai', 'openai_api_key' => 'k', 'openai_model' => 'gpt-6-luna',
        'anthropic_api_key' => 'ak', 'anthropic_model' => 'claude-haiku-5-5', 'notes_enabled' => 1, 'post_types' => ['post'],
        'check_limit' => 0]);
}
function meta($id, $k) { return $GLOBALS['cd_meta'][$id][$k] ?? null; }
function queued($id = 'resp_1') { return ['id' => $id, 'object' => 'response', 'status' => 'queued', 'background' => true]; }
function running($id = 'resp_1') { return ['id' => $id, 'status' => 'in_progress']; }
function oai_done($text, $id = 'resp_1') {
    return ['id' => $id, 'status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $text]]]], 'usage' => ['input_tokens' => 900, 'output_tokens' => 120]];
}
function check_start($post_id) { return cd_ajax('ajax_check', ['nonce' => 'n', 'post_id' => $post_id]); }
function check_part($part, $post_id, $check_id) { return cd_ajax('ajax_check_' . $part, ['nonce' => 'n', 'post_id' => $post_id, 'check_id' => $check_id]); }
function check_status($post_id) { return cd_ajax('ajax_check_status', ['nonce' => 'n', 'post_id' => $post_id]); }
function click_part($part, $post_id) {
    $s  = check_start($post_id);
    $id = (string)($s['payload']['data']['check_id'] ?? '');
    return ['start' => $s, 'id' => $id, 'part' => $id !== '' ? check_part($part, $post_id, $id) : null];
}
const SCAN_HTML = '<p>Some text with a typo teh in it.</p>'; // too short for notes: a check runs typos only
function scan_post7(array $over = []) { return cd_add_post($over + ['ID' => 7, 'post_title' => 'A headline', 'post_content' => SCAN_HTML, 'post_type' => 'post', 'post_status' => 'draft']); }
$ISSUES = json_encode(['issues' => [['location' => 'BODY', 'type' => 'spelling', 'bad' => 'teh', 'good' => 'the']]]);
function polls_scheduled() { return count(array_filter($GLOBALS['cd_sched'], function ($e) { return $e['hook'] === 'ogm_eqa_job_poll'; })); }

/* ============================================ a long quote (pipeline 1) === */
bg_reset();
check(ini_get('pcre.jit') === '1', 'precondition: PCRE JIT is on (the PHP default, and what the failure needs)');
$para  = '<p>' . str_repeat('The court finds that the statute applies to every party named in the complaint. ', 2) . '</p>';
$typo1 = '<p>The govenor signed the bil on Tuesday.</p>';
$typo2 = '<p>Officials recieved the letter.</p>';
$long  = '<!-- wp:quote --><blockquote class="wp-block-quote">' . str_repeat($para, 250) . '</blockquote><!-- /wp:quote -->';
check(strlen($long) > 40000, 'the quote is over 40,000 characters');
$t = cd_call('prepare_text_for_scan', 'Statement released', $typo1 . $long . $typo2, true);
check(is_string($t) && strpos($t, 'govenor') !== false && strpos($t, 'recieved') !== false, 'long quote: the text before and after it is still sent', substr((string)$t, 0, 120));
check(is_string($t) && strpos($t, 'court finds') === false, 'long quote: the quote itself is still left out');
$nested = '<blockquote><p>Outer quoted words.</p><blockquote>' . str_repeat($para, 250) . '</blockquote><p>More outer quoted.</p></blockquote>';
$t = cd_call('prepare_text_for_scan', 'T', $typo1 . $nested . $typo2, true);
check(is_string($t) && strpos($t, 'govenor') !== false && strpos($t, 'recieved') !== false && strpos($t, 'court finds') === false && strpos($t, 'Outer quoted') === false && strpos($t, 'More outer') === false, 'long nested quote: both levels left out, the text around them kept');
// What the old pattern did, unchanged (plus a space before the closing tag's >).
$t = cd_call('prepare_text_for_scan', 'T', '<p>Before.</p><BLOCKQUOTE cite="x"><p>Quoted <b>bold</b> words.</p></BLOCKQUOTE><p>Between.</p><blockquote>Second</blockquote ><p>After.</p>', true);
check(strpos($t, 'Before.') !== false && strpos($t, 'Between.') !== false && strpos($t, 'After.') !== false && strpos($t, 'Quoted') === false && strpos($t, 'Second') === false, 'short quotes: any case, attributes and inner tags, all left out', $t);
$t = cd_call('prepare_text_for_scan', 'T', '<p>Open <blockquote>never closed teh</p>', true);
check(strpos($t, 'never closed teh') !== false, 'an unclosed quote is left as text (as before)');
// Invalid UTF-8 used to empty the body the same way (every /u pattern returns null).
$t = cd_call('prepare_text_for_scan', 'Bad bytes', "<p>The mayor said \xC3\x28 the wrold is fine.</p>", true);
check(is_string($t) && strpos($t, 'wrold') !== false, 'invalid UTF-8: the rest of the text is still sent', var_export($t, true));
$n = cd_call('notes_material', cd_add_post(['ID' => 70, 'post_title' => "Title \xC3\x28 here", 'post_content' => "<p>The mayor said \xC3\x28 the wrold is fine.</p>"]));
check(strpos(implode(' ', $n['paragraphs']), 'wrold') !== false && strpos($n['title'], 'here') !== false, 'invalid UTF-8: notes keep the text too');

// A preparation failure that still happens: tests/unit/unreadable_test.php
// (it needs PCRE's JIT off from the start of the process).

/* ============================================ backslashes (pipeline 2) === */
bg_reset();
scan_post7(['post_content' => '<p>Save it to C:\\Users\\docs and teh file opens.</p>']);
cd_http_reply(200, queued());
cd_get_reply(200, running());
$c = click_part('typos', 7);
cd_get_reply(200, oai_done(json_encode(['issues' => [['location' => 'BODY', 'type' => 'spelling', 'bad' => 'C:\\Users\\docs and teh', 'good' => 'C:\\Users\\docs and the']]])));
check_status(7);
$rep = (string)meta(7, '_ogm_eqa_report');
check(strpos($rep, 'C:\\Users\\docs and teh') !== false && strpos($rep, 'C:\\Users\\docs and the') !== false, 'a fix quoting a backslash is stored as written', $rep);
cd_call('store_error', 7, 'Failed near C:\\temp');
check(meta(7, '_ogm_eqa_error') === 'Failed near C:\\temp', 'an error message keeps its backslash too', (string)meta(7, '_ogm_eqa_error'));

/* =========================================== the finish race (jobs 1) === */
bg_reset();
scan_post7();
cd_http_reply(200, queued());
cd_get_reply(200, running());
$c = click_part('typos', 7);
check(is_array(meta(7, '_ogm_eqa_scan_job')), 'race: the job is stored and running');
// The writer's status check sees the job done, but the cron backstop claims it first
// (during this request's GET) and is still writing the result.
cd_get_reply(200, oai_done($ISSUES));
$GLOBALS['cd_on_get'] = function () { $GLOBALS['cd_on_get'] = null; cd_call('claim_job', 7, '_ogm_eqa_scan_job', 'resp_1'); };
$d = check_status(7)['payload']['data']['typos'];
check($d['pending'] === true && $d['status'] !== 'error', 'race: the losing status check keeps waiting', json_encode(['pending' => $d['pending'], 'status' => $d['status']]));
check(meta(7, '_ogm_eqa_error') === null && is_array(meta(7, '_ogm_eqa_typos_run')) && empty(meta(7, '_ogm_eqa_typos_run')['done']), 'race: no cut-off error stored, the run stays open for the finisher', (string)meta(7, '_ogm_eqa_error'));
// If the finisher dies, its mark expires and the run is settled as cut off, as before.
foreach ($GLOBALS['cd_transients'] as $k => $v) if (strpos($k, '_finishing_') !== false) $GLOBALS['cd_transients'][$k]['exp'] = time() - 1;
$d = check_status(7)['payload']['data']['typos'];
check($d['pending'] === false && $d['status'] === 'error' && strpos((string)meta(7, '_ogm_eqa_error'), 'stopped before it finished') !== false, 'race: a finisher that died still ends in the cut-off error');
// A normal finish leaves no mark behind.
bg_reset();
scan_post7();
cd_http_reply(200, queued());
cd_get_reply(200, running());
click_part('typos', 7);
cd_get_reply(200, oai_done($ISSUES));
$d = check_status(7)['payload']['data']['typos'];
$marks = array_filter(array_keys($GLOBALS['cd_transients']), function ($k) { return strpos($k, '_finishing_') !== false && get_transient($k) !== false; });
check($d['pending'] === false && $d['status'] === 'issues' && !$marks, 'race: a normal finish shows the result and clears its mark', json_encode(array_values($marks)));

/* ================================= backstop before the wait (jobs 2) === */
bg_reset();
scan_post7();
$GLOBALS['cd_filters']['ogm_eqa_inline_wait'] = function ($w) { return 10; };
cd_http_reply(200, queued());
$GLOBALS['cd_on_get'] = function () { throw new RuntimeException('the host killed the request'); };
$s = check_start(7);
$killed = false;
try { check_part('typos', 7, (string)$s['payload']['data']['check_id']); } catch (RuntimeException $e) { $killed = true; }
$GLOBALS['cd_on_get'] = null;
check($killed && is_array(meta(7, '_ogm_eqa_scan_job')), 'killed during the wait: the job was stored');
check(polls_scheduled() === 1, 'killed during the wait: the backstop was already scheduled', (string)polls_scheduled());

/* ===================================== the cron backstop's wait (host) === */
bg_reset();
scan_post7();
cd_http_reply(200, queued());
cd_get_reply(200, running());
click_part('typos', 7);
unset($GLOBALS['cd_filters']['ogm_eqa_inline_wait']); // the real waits: 10 s a click, 20 s cron
for ($i = 0; $i < 8; $i++) cd_get_reply(200, running());
$GLOBALS['cd_get_log'] = []; $GLOBALS['cd_sched'] = [];
$t0 = microtime(true);
OGM_Editorial_QA::job_poll(7);
$took = microtime(true) - $t0;
check($took < 1.5 && count($GLOBALS['cd_get_log']) === 1, 'backstop: checks a running job once and moves on (no sleeping in the cron run)', sprintf('%.1f s, %d GETs', $took, count($GLOBALS['cd_get_log'])));
check(polls_scheduled() === 1, 'backstop: checks again later while the job runs');

/* ================================== no write-only user ids (security) === */
bg_reset();
$GLOBALS['cd_user_id'] = 5;
scan_post7();
cd_http_reply(200, queued());
cd_get_reply(200, running());
click_part('typos', 7);
cd_get_reply(200, oai_done($ISSUES));
check_status(7);
$list = (array)meta(7, '_ogm_eqa_checks');
check($list && !array_filter($list, function ($e) { return array_key_exists('u', $e); }), 'checks list: no user id kept per check', json_encode($list));
check(meta(7, '_ogm_eqa_last_trigger_user_id') === null && (string)meta(7, '_ogm_eqa_report') !== '', 'typo result: no "last checked by" user id kept on the post');
$GLOBALS['cd_user_id'] = 1;

/* ================================ the stored API key (security) === */
bg_reset(['openai_api_key' => 'sk-test-SECRETVALUE-wxyz']);
ob_start(); cd_call('render_provider_section', cd_call('settings'), 'openai'); $html = ob_get_clean();
check(strpos($html, 'SECRETVALUE') === false, 'settings: the stored key is never printed into the page');
check(strpos($html, 'wxyz') !== false && strpos($html, 'value=""') !== false, 'settings: the field is empty and says which key is saved (its last 4)', $html);
check(strpos($html, '[openai_api_key_remove]') !== false, 'settings: a Remove key box clears it');
$o = OGM_Editorial_QA::sanitize_settings(['provider' => 'openai', 'openai_api_key' => '', 'anthropic_api_key' => '']);
check($o['openai_api_key'] === 'sk-test-SECRETVALUE-wxyz' && $o['anthropic_api_key'] === 'ak', 'save: an empty field keeps the saved key');
$o = OGM_Editorial_QA::sanitize_settings(['provider' => 'openai']);
check($o['openai_api_key'] === 'sk-test-SECRETVALUE-wxyz', 'save: a save without the field keeps it too');
$o = OGM_Editorial_QA::sanitize_settings(['provider' => 'openai', 'openai_api_key' => '  sk-new-1111 ']);
check($o['openai_api_key'] === 'sk-new-1111', 'save: a new key replaces it');
$o = OGM_Editorial_QA::sanitize_settings(['provider' => 'openai', 'openai_api_key' => '', 'openai_api_key_remove' => '1']);
check($o['openai_api_key'] === '' && $o['anthropic_api_key'] === 'ak' && !isset($o['openai_api_key_remove']), 'save: Remove key clears only that key, and the box isn\'t stored');
bg_reset(['openai_api_key' => '']);
ob_start(); cd_call('render_provider_section', cd_call('settings'), 'openai'); $html = ob_get_clean();
check(strpos($html, '[openai_api_key_remove]') === false && strpos($html, 'ends in') === false, 'settings: with no key saved, no Remove box and no "ends in"');

cd_done('whole_review_test');
