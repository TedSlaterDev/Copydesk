<?php
/**
 * OpenAI background jobs (1.16.0), driven by the Copydesk box (2.0.0): each
 * part of a check — typos & grammar, Editor's Notes — starts a
 * `background: true` response and is finished by short checks (the page's
 * status polls, or the ogm_eqa_job_poll backstop), so no PHP request
 * outlives a host's request limit (~40 s on some hosts). Also the check id a
 * 502 uses to free a part's lock.
 * Run: php tests/unit/background_test.php   (or bash tests/run.sh)
 */
require dirname(__DIR__) . '/bootstrap.php';

// Scripted GETs (status checks).
$GLOBALS['cd_gets'] = []; $GLOBALS['cd_get_log'] = [];
function cd_get_reply($code, $body) { $GLOBALS['cd_gets'][] = ['code' => $code, 'body' => is_string($body) ? $body : json_encode($body)]; }
$GLOBALS['cd_on_get'] = null; // optional: runs during a status check (another request acting meanwhile)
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
    cd_sql(3); // 2.9.0: a real (SQLite) ledger table at schema 3 — the request log and times are its rows
    update_option('ogm_eqa_settings', $settings + ['provider' => 'openai', 'openai_api_key' => 'k', 'openai_model' => 'gpt-6-luna',
        'anthropic_api_key' => 'ak', 'anthropic_model' => 'claude-haiku-5-5', 'notes_enabled' => 1, 'post_types' => ['post'],
        'check_limit' => 0]); // the limit has its own suite (check_test.php)
}
function post_body($i) { return json_decode($GLOBALS['cd_http_log'][$i]['args']['body'], true); }
function meta($id, $k) { return $GLOBALS['cd_meta'][$id][$k] ?? null; }
/** A run without its start time (2.7.1: 't', checked in progress_test.php). */
function bare($run) { return is_array($run) ? array_diff_key($run, ['t' => 1]) : $run; }
function queued($id = 'resp_1') { return ['id' => $id, 'object' => 'response', 'status' => 'queued', 'background' => true]; }
function running($id = 'resp_1') { return ['id' => $id, 'status' => 'in_progress']; }
function oai_done($text, $id = 'resp_1', $in = 900, $out = 120) {
    return ['id' => $id, 'status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $text]]]], 'usage' => ['input_tokens' => $in, 'output_tokens' => $out]];
}
/** The billed ledger rows written (2.9.0: every request has a row; these are the ones with tokens, as every row was before). */
function ledger() {
    return array_values(array_filter(array_map(function ($r) { return $r['data']; }, $GLOBALS['wpdb']->inserts), function ($d) { return $d['input_tokens'] > 0 || $d['output_tokens'] > 0; }));
}

// The box's requests.
function check_start($post_id) { return cd_ajax('ajax_check', ['nonce' => 'n', 'post_id' => $post_id]); }
function check_part($part, $post_id, $check_id) { return cd_ajax('ajax_check_' . $part, ['nonce' => 'n', 'post_id' => $post_id, 'check_id' => $check_id]); }
function check_status($post_id) { return cd_ajax('ajax_check_status', ['nonce' => 'n', 'post_id' => $post_id]); }
/** A Check this post click that sends only $part (the other part's request isn't made). */
function click_part($part, $post_id) {
    $s  = check_start($post_id);
    $id = (string)($s['payload']['data']['check_id'] ?? '');
    return ['start' => $s, 'id' => $id, 'part' => $id !== '' ? check_part($part, $post_id, $id) : null];
}
function box_html($post_id) { ob_start(); cd_call('render_meta_box', get_post($post_id)); return ob_get_clean(); }

const SCAN_HTML = '<p>Some text with a typo teh in it.</p>'; // too short for notes: a check runs typos only
function scan_post7(array $over = []) { return cd_add_post($over + ['ID' => 7, 'post_title' => 'A headline', 'post_content' => SCAN_HTML, 'post_type' => 'post', 'post_status' => 'draft']); }
$ISSUES = json_encode(['issues' => [
    ['location' => 'BODY', 'type' => 'spelling', 'bad' => 'teh', 'good' => 'the'],
    ['location' => 'BODY', 'type' => 'spelling', 'bad' => 'recieve', 'good' => 'receive'], // not in the text: dropped
]]);

/* ================================================================ typos === */

/* --- the typos part starts a background job and hands it to status checks --- */
bg_reset();
scan_post7();
update_post_meta(7, '_ogm_eqa_error', 'old error');
cd_http_reply(200, queued());
cd_get_reply(200, running());
$c = click_part('typos', 7);
$sd = $c['start']['payload']['data'];
check($sd['parts'] === ['typos' => 'run', 'notes' => 'short'] && strlen($c['id']) === 32 && ctype_xdigit($c['id']), 'start: typos run, notes too short to send', json_encode($sd['parts']));
check(strpos((string)($sd['messages']['notes'] ?? ''), 'enough here to review') !== false, 'start: says why notes were skipped');
$r = $c['part'];
$b = post_body(0);
check(count($GLOBALS['cd_http_log']) === 1 && ($b['background'] ?? null) === true && $b['model'] === 'gpt-6-luna' && ($b['text']['format']['name'] ?? '') === 'typo_report', 'typos part: one background request, the usual typo body', json_encode(array_intersect_key($b, ['background' => 1, 'model' => 1])));
check(!empty($r['payload']['success']) && $r['payload']['data']['pending'] === true, 'typos part: answers pending while the AI works', json_encode($r['payload']));
$job = meta(7, '_ogm_eqa_scan_job');
check(is_array($job) && $job['id'] === 'resp_1' && strpos($job['text'], 'teh') !== false && $job['model'] === 'gpt-6-luna' && strlen($job['hash']) === 64 && $job['started'] >= time() - 2 && $job['check_id'] === $c['id'] && strlen($job['sig']) === 64, 'typos part: job stored with the checked text, check id and signature', json_encode(array_keys($job)));
check(strpos($job['text'], "Today's date") === false && strpos($b['input'], "Today's date: ") === 0, 'typos part: the date line is sent, but isn\'t part of the checked text');
check(strpos($GLOBALS['cd_get_log'][0]['url'], 'https://api.openai.com/v1/responses/resp_1') === 0 && ($GLOBALS['cd_get_log'][0]['args']['headers']['Authorization'] ?? '') === 'Bearer k', 'typos part: checked on the job once (GET, with the key)');
check(meta(7, '_ogm_eqa_error') === null && meta(7, '_ogm_eqa_report') === null, 'typos part: old error cleared, no report yet');
check(count($GLOBALS['cd_sched']) === 1 && $GLOBALS['cd_sched'][0]['hook'] === 'ogm_eqa_job_poll' && $GLOBALS['cd_sched'][0]['args'] === [7] && $GLOBALS['cd_sched'][0]['ts'] > time(), 'typos part: the job_poll backstop is scheduled');
check(get_transient('ogm_eqa_typos_lock_7') === false, 'typos part: lock released when the request ends');
check(bare(meta(7, '_ogm_eqa_typos_run')) === ['id' => $c['id'], 'done' => false], 'typos part: run recorded, not done while the job runs', json_encode(meta(7, '_ogm_eqa_typos_run')));

// A second click while it runs: no paid request, not counted — it waits on the same job.
$GLOBALS['cd_http_log'] = [];
$s2 = check_start(7)['payload']['data'];
check(!$GLOBALS['cd_http_log'] && $s2['parts']['typos'] === 'attach' && $s2['check_id'] === '' && count(meta(7, '_ogm_eqa_checks')) === 1 && $s2['state']['typos']['pending'] === true, 'check again while it runs: attaches — nothing sent, not counted', json_encode($s2['parts']));

// The page's status check finds it finished: report + cost stored, job gone.
cd_get_reply(200, oai_done($ISSUES));
$r = check_status(7);
$d = $r['payload']['data'];
check($d['pending'] === false && $d['typos']['pending'] === false && $d['typos']['status'] === 'issues' && $d['typos']['issues'] === 1 && strpos($d['typos']['badge'], '1 to fix') !== false, 'status: result stored once finished', json_encode($d['typos']));
check(meta(7, '_ogm_eqa_report') === "1. BODY: change 'teh' to 'the'", 'status: hallucination guard ran against the checked text', (string)meta(7, '_ogm_eqa_report'));
check(meta(7, '_ogm_eqa_scan_job') === null && meta(7, '_ogm_eqa_model') === 'gpt-6-luna' && meta(7, '_ogm_eqa_scanned_hash') === $job['hash'] && meta(7, '_ogm_eqa_typos_sig') === $job['sig'], 'status: job removed; hash, model and signature recorded');
check(meta(7, '_ogm_eqa_typos_run') === ['id' => $c['id'], 'done' => true], 'status: the run is done');
$l = ledger();
check(count($l) === 1 && $l[0]['input_tokens'] === 900 && $l[0]['output_tokens'] === 120 && $l[0]['model'] === 'gpt-6-luna' && $l[0]['kind'] === 'scan', 'status: cost recorded once', json_encode($l));
// Nothing left to do on the next check.
check_status(7);
check(count(ledger()) === 1 && count($GLOBALS['cd_get_log']) === 2, 'status with no job: no request, nothing re-recorded');
check(strpos(box_html(7), 'data-pending') === false, 'box: no pending flag once finished');
// The same post, unchanged: the stored result is reused — free and uncounted.
$GLOBALS['cd_http_log'] = [];
$s3 = check_start(7)['payload']['data'];
check($s3['parts']['typos'] === 'reuse' && $s3['check_id'] === '' && !$GLOBALS['cd_http_log'] && count(meta(7, '_ogm_eqa_checks')) === 1 && strpos($s3['state']['typos']['html'], 'teh') !== false, 'unchanged post: typo result reused, nothing sent or counted', json_encode($s3['parts']));

/* --- the backstop finishes a job after the page has left --- */
bg_reset();
scan_post7();
cd_http_reply(200, queued('resp_2'));
cd_get_reply(200, running('resp_2'));
click_part('typos', 7);
check(meta(7, '_ogm_eqa_scan_job')['id'] === 'resp_2' && meta(7, '_ogm_eqa_scan_job')['user_id'] === 1 && count($GLOBALS['cd_sched']) === 1, 'typos part: job started, backstop scheduled');
check(strpos(box_html(7), 'data-part="typos" data-pending="1"') !== false, 'box: a running typo check is flagged for the page to watch');

$GLOBALS['cd_sched'] = []; // WP-Cron removes an event before running it
cd_get_reply(200, running('resp_2'));
cd_call('job_poll', 7);
check(count($GLOBALS['cd_sched']) === 1 && $GLOBALS['cd_sched'][0]['hook'] === 'ogm_eqa_job_poll' && meta(7, '_ogm_eqa_scan_job'), 'backstop: still running → checks again later');
$GLOBALS['cd_sched'] = [];
cd_get_reply(200, oai_done('{"issues":[]}', 'resp_2', 500, 20));
cd_call('job_poll', 7);
check(!$GLOBALS['cd_sched'] && meta(7, '_ogm_eqa_scan_job') === null && (int)meta(7, '_ogm_eqa_issue_count') === 0 && meta(7, '_ogm_eqa_last_scanned_gmt') && meta(7, '_ogm_eqa_last_trigger_user_id') === null && meta(7, '_ogm_eqa_report') === 'No typos or grammar errors found.', 'backstop: finished → clean report stored, no more checks (2.7.3: no user id kept)', (string)meta(7, '_ogm_eqa_report'));
check(meta(7, '_ogm_eqa_typos_run')['done'] === true, 'backstop: the run is done');

// New content while an older version is still being checked: stop the old job, start fresh.
bg_reset();
scan_post7();
cd_http_reply(200, queued('resp_old'));
cd_get_reply(200, running('resp_old'));
$c1 = click_part('typos', 7);
$GLOBALS['cd_posts'][7]->post_content = '<p>Rewritten text with a new typo thier.</p>';
cd_http_reply(200, ['id' => 'resp_old', 'status' => 'cancelled', 'usage' => ['input_tokens' => 800, 'output_tokens' => 0]]);
cd_http_reply(200, queued('resp_new'));
cd_get_reply(200, running('resp_new'));
$c2 = click_part('typos', 7);
$urls = array_column($GLOBALS['cd_http_log'], 'url');
check($c2['start']['payload']['data']['parts']['typos'] === 'run', 'new content: the start decides run, not attach');
check($urls[1] === 'https://api.openai.com/v1/responses/resp_old/cancel' && $urls[2] === 'https://api.openai.com/v1/responses' && meta(7, '_ogm_eqa_scan_job')['id'] === 'resp_new' && strpos(meta(7, '_ogm_eqa_scan_job')['text'], 'thier') !== false, 'new content: old job cancelled, new one started', json_encode($urls));
check(count(ledger()) === 1 && ledger()[0]['input_tokens'] === 800, 'new content: what the cancelled job used is recorded');
check(bare(meta(7, '_ogm_eqa_typos_run')) === ['id' => $c2['id'], 'done' => false], 'new content: the new check owns the run');
// …but the same content again just waits on the running job.
$n = count($GLOBALS['cd_http_log']);
check(check_start(7)['payload']['data']['parts']['typos'] === 'attach' && count($GLOBALS['cd_http_log']) === $n && meta(7, '_ogm_eqa_scan_job')['id'] === 'resp_new', 'same content: attaches, no new request');
// Even if a part request for it is made anyway (a race), it waits on the job.
$GLOBALS['cd_meta'][7]['_ogm_eqa_checks'][] = ['id' => str_repeat('e', 32), 't' => time(), 'u' => 1, 'parts' => ['typos']];
cd_get_reply(200, running('resp_new'));
$r = check_part('typos', 7, str_repeat('e', 32));
check(count($GLOBALS['cd_http_log']) === $n && $r['payload']['data']['pending'] === true && meta(7, '_ogm_eqa_typos_run') === ['id' => str_repeat('e', 32), 'done' => true], 'same content, raced part: waits on the running job, its own run closed');
// A cancel that finds the job already finished: every caller claims the job first, so this is the only record of it.
check(cd_call('openai_cancel', 'k', 'x') === ['input_tokens' => 0, 'output_tokens' => 0, 'reasoning_tokens' => 0, 'searches' => 0, 'status' => '', 'tier' => ''], 'cancel with no reply: no usage');
cd_http_reply(200, ['service_tier' => 'default'] + oai_done('{"issues":[]}', 'x', 5, 5));
check(cd_call('openai_cancel', 'k', 'x') === ['input_tokens' => 5, 'output_tokens' => 5, 'reasoning_tokens' => 0, 'searches' => 0, 'status' => 'completed', 'tier' => 'default'], 'cancel of an already-finished job: its usage is reported (2.1.1: the caller claimed the job, so no one else will record it)');
cd_http_reply(200, ['id' => 'x', 'status' => 'cancelled', 'service_tier' => 'auto', 'usage' => ['input_tokens' => 7, 'output_tokens' => 9303, 'output_tokens_details' => ['reasoning_tokens' => 9303]]]);
check(cd_call('openai_cancel', 'k', 'x') === ['input_tokens' => 7, 'output_tokens' => 9303, 'reasoning_tokens' => 9303, 'searches' => 0, 'status' => 'cancelled', 'tier' => 'auto'], 'cancel (2.6.2): status, tier and thinking tokens reported for the request log');
cd_http_reply(200, ['id' => 'x', 'status' => 'in_progress', 'service_tier' => 'auto', 'usage' => ['input_tokens' => 7, 'output_tokens' => 3]]);
check(cd_call('openai_cancel', 'k', 'x') === ['input_tokens' => 0, 'output_tokens' => 0, 'reasoning_tokens' => 0, 'searches' => 0, 'status' => 'in_progress', 'tier' => 'auto'], 'cancel still in progress: no usage counted yet');

/* --- outcomes: truncated / failed / lost / too slow / check failed --- */
function started_job($id = 'resp_1', $age = 0) {
    bg_reset(['openai_effort' => 'xhigh']); // notes only: typo checks stay at Auto
    scan_post7();
    cd_http_reply(200, queued($id));
    cd_get_reply(200, running($id));
    click_part('typos', 7);
    if ($age) { $j = meta(7, '_ogm_eqa_scan_job'); $j['started'] = time() - $age; $GLOBALS['cd_meta'][7]['_ogm_eqa_scan_job'] = $j; }
}
started_job();
check(post_body(0)['reasoning']['effort'] === 'low', 'typo check: Auto (Low) effort even with Extra high chosen', json_encode(post_body(0)['reasoning'] ?? null));
cd_get_reply(200, ['id' => 'resp_1', 'status' => 'incomplete', 'incomplete_details' => ['reason' => 'max_output_tokens'], 'output' => [], 'usage' => ['input_tokens' => 900, 'output_tokens' => 25000]]);
cd_call('job_poll', 7);
check(strpos((string)meta(7, '_ogm_eqa_error'), 'reasoning used up') !== false && meta(7, '_ogm_eqa_typos_sig') === null && count(ledger()) === 1 && ledger()[0]['output_tokens'] === 25000 && meta(7, '_ogm_eqa_typos_run')['done'] === true, 'job truncated: message, no reuse signature, cost recorded, run done', (string)meta(7, '_ogm_eqa_error'));
check(strpos(cd_call('render_typos_html', 7), 'reasoning used up') !== false, 'job truncated: the box shows the error');

started_job();
cd_get_reply(200, ['id' => 'resp_1', 'status' => 'failed', 'error' => ['code' => 'server_error', 'message' => 'The server had an error.'], 'output' => [], 'usage' => null]);
cd_call('job_poll', 7);
check(meta(7, '_ogm_eqa_error') === 'OpenAI couldn’t finish this request: The server had an error.' && meta(7, '_ogm_eqa_scan_job') === null && !ledger(), 'job failed: OpenAI\'s reason shown, nothing billed recorded', (string)meta(7, '_ogm_eqa_error'));

started_job();
cd_get_reply(404, ['error' => ['message' => 'Response not found']]);
cd_call('job_poll', 7);
check(strpos((string)meta(7, '_ogm_eqa_error'), 'no longer has this request') !== false, 'job lost (404): error stored', (string)meta(7, '_ogm_eqa_error'));
check(meta(7, '_ogm_eqa_scan_job') === null, 'job lost: not checked again');

started_job();
cd_get_reply(401, ['error' => ['message' => 'Incorrect API key provided.']]);
cd_call('job_poll', 7);
check(strpos((string)meta(7, '_ogm_eqa_error'), 'Incorrect API key') !== false && meta(7, '_ogm_eqa_scan_job') === null, 'job check refused (401): error stored, not retried forever');

started_job();
$GLOBALS['cd_sched'] = [];
cd_get_reply(503, 'Service Unavailable');
cd_call('job_poll', 7);
check(meta(7, '_ogm_eqa_scan_job') && meta(7, '_ogm_eqa_error') === null && count($GLOBALS['cd_sched']) === 1, 'a failed check (503): job kept, checked again later');
$GLOBALS['cd_sched'] = [];
cd_call('job_poll', 7); // no scripted reply = transport error
check(meta(7, '_ogm_eqa_scan_job') && count($GLOBALS['cd_sched']) === 1, 'a failed check (transport): job kept');

started_job('resp_1', 181);
cd_get_reply(200, running());
cd_http_reply(200, ['id' => 'resp_1', 'status' => 'cancelled', 'usage' => ['input_tokens' => 900, 'output_tokens' => 3000]]);
$GLOBALS['cd_sched'] = [];
cd_call('job_poll', 7);
$last = end($GLOBALS['cd_http_log']);
check($last['url'] === 'https://api.openai.com/v1/responses/resp_1/cancel' && strpos((string)meta(7, '_ogm_eqa_error'), 'still working after 3 minutes') !== false && meta(7, '_ogm_eqa_scan_job') === null && !$GLOBALS['cd_sched'], 'typo job past 3 min (2.6.3; 15 before): cancelled, error stored, no more checks', (string)meta(7, '_ogm_eqa_error'));
check(strpos((string)meta(7, '_ogm_eqa_error'), 'a faster model') !== false && strpos((string)meta(7, '_ogm_eqa_error'), 'Effort') === false, 'typo job too slow: advises a faster model — Effort is for notes only', (string)meta(7, '_ogm_eqa_error'));
check(count(ledger()) === 1 && ledger()[0]['output_tokens'] === 3000, 'typo job past 3 min: what it used is recorded');

// Two checkers at once (two tabs, or a tab and cron): only one records it.
started_job();
set_transient('ogm_eqa_fin_' . md5('resp_1'), 'other-request', 60);
cd_get_reply(200, oai_done('{"issues":[]}'));
$r = check_status(7);
check($r['payload']['data']['typos']['pending'] === true && meta(7, '_ogm_eqa_report') === null && !ledger(), 'finish already claimed elsewhere: this request backs off');

// While this request was checking, another one finished the job and a newer
// check started: the re-read after claiming makes this one back off.
started_job();
cd_get_reply(200, oai_done($ISSUES));
$GLOBALS['cd_on_get'] = function () { $GLOBALS['cd_meta'][7]['_ogm_eqa_scan_job'] = ['id' => 'resp_newer', 'started' => time(), 'hash' => 'h', 'model' => 'gpt-6-luna']; };
check_status(7);
$GLOBALS['cd_on_get'] = null;
check(meta(7, '_ogm_eqa_scan_job')['id'] === 'resp_newer' && meta(7, '_ogm_eqa_report') === null && !ledger(), 'job replaced mid-check: the newer job is left alone, the old result not recorded twice');

// The post became password-protected while it was checked: no report kept, cost still recorded.
started_job();
$GLOBALS['cd_posts'][7]->post_password = 'secret';
cd_get_reply(200, oai_done($ISSUES));
cd_call('job_poll', 7);
check(meta(7, '_ogm_eqa_report') === null && meta(7, '_ogm_eqa_scan_job') === null && count(ledger()) === 1 && meta(7, '_ogm_eqa_typos_run')['done'] === true, 'password-protected meanwhile: result dropped, cost recorded, run done');

/* --- a quick model finishes inside the part's own wait --- */
bg_reset();
$GLOBALS['cd_filters']['ogm_eqa_inline_wait'] = function ($w, $ctx) { return $ctx === 'typos' ? 3 : 0; };
scan_post7();
cd_http_reply(200, queued());
cd_get_reply(200, running());
cd_get_reply(200, oai_done($ISSUES));
$t0 = microtime(true);
$r = click_part('typos', 7)['part'];
// 2.7.3: the backstop is scheduled before the wait (a host may kill the request
// during it); here it will find nothing left to do.
check($r['payload']['data']['pending'] === false && $r['payload']['data']['status'] === 'issues' && count($GLOBALS['cd_sched']) === 1 && microtime(true) - $t0 < 4, 'quick result: returned by the part itself (the backstop finds nothing to do)');
check(cd_call('inline_wait', 'notes') === 0 && (function () { $GLOBALS['cd_filters'] = []; return cd_call('inline_wait', 'typos') === 10 && cd_call('inline_wait', 'notes') === 10; })(), 'inline waits: 10 s for a part, well under a 40 s host limit (2.7.3: the backstop no longer waits)');

/* --- models/accounts that refuse background mode fall back to a direct request --- */
bg_reset();
scan_post7();
cd_http_reply(400, ['error' => ['message' => 'Background mode is not supported for this model.', 'type' => 'invalid_request_error', 'param' => 'background']]);
cd_http_reply(200, oai_done('{"issues":[]}'));
$r = click_part('typos', 7)['part'];
check(count($GLOBALS['cd_http_log']) === 2 && !isset(post_body(1)['background']) && (int)meta(7, '_ogm_eqa_issue_count') === 0 && meta(7, '_ogm_eqa_last_scanned_gmt') && meta(7, '_ogm_eqa_error') === null && $r['payload']['data']['status'] === 'clean', 'background refused: same check sent directly, result stored');
check(get_transient('ogm_eqa_no_bg_' . md5('gpt-6-luna')) && cd_call('use_background', 'openai', 'gpt-6-luna') === false && cd_call('use_background', 'openai', 'gpt-6-sol') === true, 'background refused: remembered for that model only');

bg_reset();
scan_post7();
cd_http_reply(401, ['error' => ['message' => 'Incorrect API key provided: k.']]);
$r = click_part('typos', 7)['part'];
check(count($GLOBALS['cd_http_log']) === 1 && strpos((string)meta(7, '_ogm_eqa_error'), 'Incorrect API key') !== false && meta(7, '_ogm_eqa_scan_job') === null && $r['payload']['data']['status'] === 'error' && meta(7, '_ogm_eqa_typos_run')['done'] === true, 'start refused (401): error stored and returned, no job, no retry');

bg_reset(['provider' => 'anthropic']);
scan_post7();
cd_http_reply(200, ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => '{"issues":[]}']], 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]]);
$r = click_part('typos', 7)['part'];
$ab = post_body(0);
check(count($GLOBALS['cd_http_log']) === 1 && strpos($GLOBALS['cd_http_log'][0]['url'], 'anthropic.com/v1/messages') !== false && !isset($ab['background']) && !$GLOBALS['cd_get_log'] && $r['payload']['data']['pending'] === false, 'Anthropic: direct request, done at once (no background mode there)');
check(strpos($ab['messages'][0]['content'], "Today's date: ") === 0, 'Anthropic: the date line leads the typo input');
check(cd_call('use_background', 'openai', 'gpt-4o-mini') === true && (function () { $GLOBALS['cd_filters']['ogm_eqa_background'] = function () { return false; }; return cd_call('use_background', 'openai', 'gpt-6-luna') === false; })(), 'filter ogm_eqa_background turns it off');

/* ================================================================ notes === */
const STORY = "<p>The council voted 5-2 on Tuesday to approve the parking ordinance, according to meeting minutes released Wednesday.</p>\n<p>The new fee starts in March and applies to every downtown meter, officials said at the meeting.</p>\n<p>“This is long overdue,” Mayor Jane Doe said, adding that revenue would go to street repairs.</p>";
function notes_post() { return cd_add_post(['ID' => 42, 'post_title' => 'Council approves parking fee', 'post_content' => STORY, 'post_type' => 'post']); }
// 2.2.0: a paragraph to add, then the smaller notes. A Verify note is never kept (no corrections).
$NOTES = json_encode(['add' => [
    ['paragraph' => 1, 'add' => 'Explain what the ordinance replaces and when that began.', 'check' => 'The meeting minutes.', 'wording' => ''],
], 'notes' => [
    ['type' => 'question', 'paragraph' => 2, 'note' => 'Say how much the fee is per hour.', 'why' => 'Readers will want the cost.'],
    ['type' => 'verify', 'paragraph' => 1, 'note' => 'Confirm the 5-2 vote against the minutes.', 'why' => 'Tallies are easy to transpose.'],
    ['type' => 'perspective', 'paragraph' => 1, 'note' => 'Include a response from a downtown business owner.', 'why' => 'Opponents are not heard.'],
]]);

bg_reset(['openai_effort' => 'high']);
notes_post();
cd_http_reply(200, queued('resp_n'));
cd_get_reply(200, running('resp_n'));
$seen = null;
$GLOBALS['cd_on_http'] = function () use (&$seen) { $seen = $GLOBALS['cd_transients']['ogm_eqa_notes_lock_42'] ?? null; };
$c = click_part('notes', 42);
$GLOBALS['cd_on_http'] = null;
check($c['start']['payload']['data']['parts'] === ['typos' => 'run', 'notes' => 'run'], 'start: both parts run for a full story');
$r = $c['part'];
$b = post_body(0);
check(($b['background'] ?? null) === true && ($b['text']['format']['name'] ?? '') === 'editor_notes' && ($b['reasoning']['effort'] ?? '') === 'high', 'notes part: one background request, with the chosen effort', json_encode(['bg' => $b['background'] ?? null, 'effort' => $b['reasoning'] ?? null]));
check($r['payload']['success'] === true && $r['payload']['data']['pending'] === true, 'notes part: answers pending', json_encode($r['payload']));
check(is_array($seen) && $seen['v'] === $c['id'], 'notes part: locked with the check id', json_encode($seen));
check(get_transient('ogm_eqa_notes_lock_42') === false, 'notes part: lock released — the running job guards from here');
$job = meta(42, '_ogm_eqa_notes_job');
check($job['id'] === 'resp_n' && count($job['paragraphs']) === 3 && $job['effort'] === 'high' && strlen($job['hash']) === 64 && strpos($job['truncated_message'], 'ran out of room') !== false && $job['check_id'] === $c['id'] && $job['wording'] === true && $job['title'] !== '', 'notes part: job keeps what the result needs', json_encode(array_keys($job)));
check(count($GLOBALS['cd_sched']) === 1 && $GLOBALS['cd_sched'][0]['hook'] === 'ogm_eqa_job_poll', 'notes part: the backstop covers notes jobs too');
check(strpos(box_html(42), 'data-part="notes" data-pending="1"') !== false, 'box: a running notes job is flagged for the page to pick up');

// Clicking again while it runs: notes attach (nothing new sent for them).
$GLOBALS['cd_http_log'] = [];
$s2 = check_start(42)['payload']['data'];
check(!$GLOBALS['cd_http_log'] && $s2['parts']['notes'] === 'attach', 'check again: notes attach to the running job, nothing sent');

cd_get_reply(200, running('resp_n'));
$r = check_status(42);
check($r['payload']['data']['notes']['pending'] === true && $r['payload']['data']['pending'] === true && $GLOBALS['cd_last_nonce_action'] === 'ogm_eqa_check', 'status: notes still pending');

cd_get_reply(200, oai_done($NOTES, 'resp_n', 1500, 400));
$r = check_status(42);
$d = $r['payload']['data']['notes'];
check($d['pending'] === false && $d['status'] === 'done' && $d['count'] === 3 && $d['adds'] === 1 && strpos($d['html'], 'business owner') !== false && strpos($d['html'], 'Add after ¶1') !== false && strpos($d['html'], 'Confirm the 5-2 vote') === false, 'status: finished → notes shown (a paragraph to add + 2 notes; the Verify note dropped)', json_encode($d));
$rec = meta(42, '_ogm_eqa_notes');
check(array_column($rec['notes'], 'paragraph') === [2, 1] && $rec['notes'][1]['excerpt'] !== '' && $rec['order'] === 'rank' && $rec['layout'] === 'grow' && count($rec['add']) === 1 && $rec['add'][0]['excerpt'] !== '' && $rec['effort'] === 'high' && $rec['model'] === 'gpt-6-luna' && $rec['paragraphs'] === 3 && $rec['hash'] === $job['hash'], 'status: record built from the job\'s paragraphs', json_encode($rec['notes'][0]));
$l = ledger();
check(count($l) === 1 && $l[0]['kind'] === 'notes' && $l[0]['input_tokens'] === 1500, 'status: billed once, as notes', json_encode($l));
check(meta(42, '_ogm_eqa_notes_job') === null && meta(42, '_ogm_eqa_notes_run') === ['id' => $c['id'], 'done' => true], 'status: job removed, run done');
$r = check_status(42);
check($r['payload']['data']['notes']['status'] === 'done' && strpos($r['payload']['data']['notes']['html'], 'business owner') !== false && count(ledger()) === 1, 'status, nothing running: the stored notes, nothing re-billed');

bg_reset();
notes_post();
$r = check_status(42);
check($r['payload']['data']['notes']['status'] === 'none' && strpos($r['payload']['data']['notes']['html'], 'Paragraphs to paste into this story') !== false && !$GLOBALS['cd_get_log'], 'status, no job, no notes: what notes are for');
$GLOBALS['cd_caps']['edit_post'] = false;
$r = check_status(42);
check($r['status'] === 403, 'status: per-post edit rights required');

// Notes job outcomes.
function notes_started($age = 0, array $settings = []) {
    bg_reset($settings);
    notes_post();
    cd_http_reply(200, queued('resp_n'));
    cd_get_reply(200, running('resp_n'));
    click_part('notes', 42);
    if ($age) { $j = meta(42, '_ogm_eqa_notes_job'); $j['started'] = time() - $age; $GLOBALS['cd_meta'][42]['_ogm_eqa_notes_job'] = $j; }
}
notes_started();
cd_get_reply(200, ['id' => 'resp_n', 'status' => 'incomplete', 'incomplete_details' => ['reason' => 'max_output_tokens'], 'output' => [], 'usage' => ['input_tokens' => 1500, 'output_tokens' => 12000]]);
$d = check_status(42)['payload']['data']['notes'];
check($d['status'] === 'error' && strpos($d['html'], 'ran out of room') !== false && count(ledger()) === 1 && ledger()[0]['kind'] === 'notes' && meta(42, '_ogm_eqa_notes_run')['done'] === true, 'notes job truncated: message + cost, run done', json_encode($d));

notes_started(181);
check(meta(42, '_ogm_eqa_notes_job')['effort'] === 'medium', 'notes at Auto run at Medium', (string)meta(42, '_ogm_eqa_notes_job')['effort']);
cd_get_reply(200, running('resp_n'));
cd_http_reply(200, ['id' => 'resp_n', 'status' => 'cancelled', 'usage' => null]);
$d = check_status(42)['payload']['data']['notes'];
check($d['status'] === 'error' && strpos($d['html'], 'still working after 3 minutes') !== false && meta(42, '_ogm_eqa_notes_job') === null, 'notes job past 3 min at Medium (2.6.2): cancelled with an explanation', $d['html']);

// 2.6.2: the notes cutoff by Effort; typo jobs stop at 3 minutes (2.6.3).
notes_started(170);
cd_get_reply(200, running('resp_n'));
$n = count($GLOBALS['cd_http_log']);
$d = check_status(42)['payload']['data']['notes'];
check($d['pending'] === true && $d['status'] === 'none' && meta(42, '_ogm_eqa_notes_job') && count($GLOBALS['cd_http_log']) === $n, 'notes at Medium, under 3 min: still running, not cancelled', json_encode($d['status']));
foreach ([['high', 290, 310, '5 minutes'], ['xhigh', 590, 610, '10 minutes'], ['max', 890, 910, '15 minutes']] as [$eff, $under, $over, $words]) {
    notes_started($under, ['openai_effort' => $eff]);
    cd_get_reply(200, running('resp_n'));
    $d = check_status(42)['payload']['data']['notes'];
    check($d['pending'] === true && meta(42, '_ogm_eqa_notes_job'), "notes at $eff, {$under} s: still running");
    notes_started($over, ['openai_effort' => $eff]);
    cd_get_reply(200, running('resp_n'));
    cd_http_reply(200, ['id' => 'resp_n', 'status' => 'cancelled', 'usage' => null]);
    $d = check_status(42)['payload']['data']['notes'];
    check($d['status'] === 'error' && strpos($d['html'], "still working after $words") !== false, "notes at $eff, {$over} s: stopped after $words", $d['html']);
}
started_job('resp_1', 170);
cd_get_reply(200, running());
cd_call('job_poll', 7);
check(meta(7, '_ogm_eqa_scan_job') && meta(7, '_ogm_eqa_error') === null, 'typo job at 170 s: still running (2.6.3: typo jobs stop at 3 minutes)');
// The filter, clamped to 1–60 minutes.
notes_started(400);
$GLOBALS['cd_filters']['ogm_eqa_job_max_age'] = function ($s, $kind, $effort) { return $kind === 'notes' && $effort === 'medium' ? 600 : $s; };
cd_get_reply(200, running('resp_n'));
check(check_status(42)['payload']['data']['notes']['pending'] === true && meta(42, '_ogm_eqa_notes_job'), 'filter: notes cutoff raised to 10 min');
notes_started(61);
$GLOBALS['cd_filters']['ogm_eqa_job_max_age'] = function ($s) { return 5; };
cd_get_reply(200, running('resp_n'));
cd_http_reply(200, ['id' => 'resp_n', 'status' => 'cancelled', 'usage' => null]);
$d = check_status(42)['payload']['data']['notes'];
check($d['status'] === 'error' && strpos($d['html'], 'still working after 1 minute,') !== false, 'filter: at least 1 minute', $d['html']);
check(cd_call('job_max_age', '_ogm_eqa_notes_job', ['effort' => 'medium']) === 60, 'filter: 5 s raised to 60');
$GLOBALS['cd_filters']['ogm_eqa_job_max_age'] = function ($s) { return 99999; };
check(cd_call('job_max_age', '_ogm_eqa_scan_job', ['effort' => 'low']) === 3600, 'filter: at most 60 minutes');
unset($GLOBALS['cd_filters']['ogm_eqa_job_max_age']);
check(cd_call('job_max_age', '_ogm_eqa_notes_job', []) === 180 && cd_call('job_max_age', '_ogm_eqa_notes_job', ['effort' => 'low']) === 180 && cd_call('job_max_age', '_ogm_eqa_scan_job', ['effort' => 'max']) === 180 && cd_call('job_max_age', '_ogm_eqa_scan_job', []) === 180, 'cutoffs: notes 3 min at Auto/Low, typos 3 min whatever the effort (2.6.3)');

notes_started();
cd_get_reply(404, ['error' => ['message' => 'not found']]);
$d = check_status(42)['payload']['data']['notes'];
check($d['status'] === 'error' && strpos($d['html'], 'no longer has this request') !== false && meta(42, '_ogm_eqa_notes_job') === null, 'notes job lost: says so, job dropped');

// New content while notes for an older version run: the old job is stopped.
notes_started();
$GLOBALS['cd_posts'][42]->post_content = STORY . "\n<p>A fourth paragraph added later on by the writer.</p>";
cd_http_reply(200, ['id' => 'resp_n', 'status' => 'cancelled', 'usage' => ['input_tokens' => 700, 'output_tokens' => 0]]);
cd_http_reply(200, queued('resp_n2'));
cd_get_reply(200, running('resp_n2'));
$c2 = click_part('notes', 42);
$urls = array_column($GLOBALS['cd_http_log'], 'url');
check($c2['start']['payload']['data']['parts']['notes'] === 'run' && end($urls) === 'https://api.openai.com/v1/responses' && in_array('https://api.openai.com/v1/responses/resp_n/cancel', $urls, true) && meta(42, '_ogm_eqa_notes_job')['id'] === 'resp_n2', 'notes, new content: old job cancelled, new one started', json_encode($urls));
check(count(ledger()) === 1 && ledger()[0]['kind'] === 'notes' && ledger()[0]['input_tokens'] === 700, 'notes, new content: the cancelled job\'s usage recorded as notes');

// Background refused → direct request, locked for its full length.
bg_reset();
notes_post();
cd_http_reply(400, ['error' => ['message' => "Unsupported parameter: 'background'.", 'param' => 'background']]);
cd_http_reply(200, oai_done($NOTES, 'resp_d'));
$seen = null;
$GLOBALS['cd_on_http'] = function ($url, $args) use (&$seen) { if (strpos((string)$args['body'], '"background"') === false) $seen = $GLOBALS['cd_transients']['ogm_eqa_notes_lock_42'] ?? null; };
$c = click_part('notes', 42);
$GLOBALS['cd_on_http'] = null;
$d = $c['part']['payload']['data'];
check($d['pending'] === false && $d['status'] === 'done' && $d['count'] === 3 && count($GLOBALS['cd_http_log']) === 2 && !isset(post_body(1)['background']), 'notes, background refused: direct request, notes shown');
check(is_array($seen) && $seen['v'] === $c['id'] && $seen['exp'] - time() >= 106 + 29, 'notes direct request: locked for its full length with the check id', json_encode($seen));

// Anthropic: direct.
bg_reset(['provider' => 'anthropic']);
notes_post();
cd_http_reply(200, ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => $NOTES]], 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]]);
$d = click_part('notes', 42)['part']['payload']['data'];
check($d['status'] === 'done' && !$GLOBALS['cd_get_log'] && strpos($GLOBALS['cd_http_log'][0]['url'], 'anthropic') !== false, 'notes, Anthropic: direct request, done at once');

/* ======================================================== lock release === */
bg_reset();
notes_post();
$id = str_repeat('ab12', 8);
set_transient('ogm_eqa_notes_lock_42', $id, 200);
$r = cd_ajax('ajax_release_lock', ['kind' => 'notes', 'nonce' => 'n', 'post_id' => 42, 'check_id' => strtoupper($id)]);
check($r['payload']['success'] === true && get_transient('ogm_eqa_notes_lock_42') === false && $GLOBALS['cd_last_nonce_action'] === 'ogm_eqa_check', 'release: the owner\'s check id frees the notes lock');
set_transient('ogm_eqa_notes_lock_42', $id, 200);
cd_ajax('ajax_release_lock', ['kind' => 'notes', 'nonce' => 'n', 'post_id' => 42, 'check_id' => str_repeat('cd34', 8)]);
check(get_transient('ogm_eqa_notes_lock_42') === $id, 'release: any other id leaves it alone');
cd_ajax('ajax_release_lock', ['kind' => 'notes', 'nonce' => 'n', 'post_id' => 42]);
check(get_transient('ogm_eqa_notes_lock_42') === $id, 'release: no id, no release');
set_transient('ogm_eqa_typos_lock_7', $id, 200);
scan_post7();
$r = cd_ajax('ajax_release_lock', ['kind' => 'typos', 'nonce' => 'n', 'post_id' => 7, 'check_id' => $id]);
check(get_transient('ogm_eqa_typos_lock_7') === false, 'release: the typos lock too');
foreach (['rescan', 'db_retry', ''] as $k) {
    $r = cd_ajax('ajax_release_lock', ['kind' => $k, 'nonce' => 'n', 'post_id' => 7, 'check_id' => $id]);
    check($r['status'] === 400, "release: kind '$k' refused (typos and notes only)");
}
set_transient('ogm_eqa_notes_lock_42', $id, 200);
$GLOBALS['cd_caps']['edit_post'] = false;
$r = cd_ajax('ajax_release_lock', ['kind' => 'notes', 'nonce' => 'n', 'post_id' => 42, 'check_id' => $id]);
check($r['status'] === 403 && get_transient('ogm_eqa_notes_lock_42') === $id, 'release: needs edit rights on the post');
$GLOBALS['cd_caps']['edit_post'] = true;
$GLOBALS['cd_nonce_ok'] = false;
$r = cd_ajax('ajax_release_lock', ['kind' => 'notes', 'nonce' => 'bad', 'post_id' => 42, 'check_id' => $id]);
check($r['payload'] === -1 && get_transient('ogm_eqa_notes_lock_42') === $id, 'release: bad nonce refused');

// Malformed check ids are ignored.
$_POST = ['check_id' => 'not-hex!' . str_repeat('a', 24)];
check(cd_call('client_check_id') === '', 'check id: junk ignored');
$_POST = ['check_id' => 'abc'];
check(cd_call('client_check_id') === '', 'check id: too short ignored');
$_POST = ['check_id' => str_repeat('a', 33)];
check(cd_call('client_check_id') === '', 'check id: too long ignored');
$_POST = [];
$t = cd_call('acquire_post_lock', 'ogm_eqa_test_lock', 30);
check(strlen($t) === 16 && ctype_xdigit($t), 'no check id: a random lock token');

/* ============================================= request log (2.6.2) === */
/**
 * The request log as 2.6.2–2.8.0 kept it (newest first, the same keys),
 * read from the ledger rows that say how a request went (2.9.0).
 */
function rlog() {
    $n = function ($v) { return $v === null ? null : (int)$v; };
    return array_map(function ($r) use ($n) {
        return ['t' => strtotime($r['created_gmt'] . ' UTC'), 'post' => (int)$r['post_id'], 'part' => $r['kind'] === 'notes' ? 'notes' : 'typos', 'model' => $r['model'], 'effort' => $r['effort'],
            'by' => $r['started_by'], 'uid' => (int)$r['user_id'], 'fp' => $r['fp'], 'took' => $n($r['took_secs']), 'waited' => $n($r['queued_secs']), 'oa' => $n($r['ai_secs']), 'tier' => $r['tier'],
            'in' => (int)$r['input_tokens'], 'out' => (int)$r['output_tokens'], 'think' => $n($r['think_tokens']), 'end' => $r['outcome'],
            'cost' => (int)$r['cost_micros'], 'provider' => $r['provider'], 'wait' => $r['wait_secs'] === null ? null : (float)$r['wait_secs']];
    }, array_reverse(array_values(array_filter(cd_rows(), function ($r) { return $r['outcome'] !== ''; }))));
}
/** Write old-style log entries as rows (oldest last in $entries, as the option kept them). */
function seed_log(array $entries) {
    foreach (array_reverse($entries) as $e) {
        $GLOBALS['wpdb']->insert('wp_ogm_eqa_costs', ['created_gmt' => gmdate('Y-m-d H:i:s', $e['t'] ?? time()), 'provider' => 'openai', 'model' => $e['model'] ?? '', 'post_id' => $e['post'] ?? 0,
            'input_tokens' => $e['in'] ?? 0, 'output_tokens' => $e['out'] ?? 0, 'cost_micros' => 0, 'kind' => ($e['part'] ?? '') === 'notes' ? 'notes' : 'scan', 'effort' => $e['effort'] ?? '',
            'outcome' => $e['end'] ?? '', 'started_by' => $e['by'] ?? '', 'user_id' => $e['uid'] ?? 0, 'fp' => $e['fp'] ?? '', 'tier' => $e['tier'] ?? '',
            'think_tokens' => $e['think'] ?? null, 'took_secs' => $e['took'] ?? null, 'queued_secs' => $e['waited'] ?? null, 'ai_secs' => $e['oa'] ?? null]);
    }
    $GLOBALS['wpdb']->inserts = [];
}
function age_job($post_id, $key, $secs) { $j = meta($post_id, $key); $j['started'] = time() - $secs; $GLOBALS['cd_meta'][$post_id][$key] = $j; }

// Who started a job, and what it sent.
notes_started();
$job  = meta(42, '_ogm_eqa_notes_job');
$sent = post_body(0); unset($sent['background']);
check($job['by'] === 'administrator' && $job['uid'] === 1 && $job['fp'] === substr(hash('sha256', json_encode($sent)), 0, 12), 'notes job: starter\'s role, user id and request fingerprint stored', json_encode(array_intersect_key($job, ['by' => 1, 'uid' => 1, 'fp' => 1])));
$admin_fp = $job['fp'];
check(!rlog() && get_transient('ogm_eqa_run_' . md5('resp_n')) !== false, 'a running job: not logged yet; seen running at the first check');

// The same post checked by an editor: the same request, so the same fingerprint.
bg_reset();
notes_post();
$GLOBALS['cd_users'][5] = ['roles' => ['editor'], 'display_name' => 'Pat <b>Editor</b>'];
$GLOBALS['cd_user_id'] = 5;
cd_http_reply(200, running('resp_e')); // the start reply: already working
cd_get_reply(200, queued('resp_e'));     // (a status check that wouldn't mark it)
$at_check = null;
$GLOBALS['cd_on_get'] = function () use (&$at_check) { if ($at_check === null) $at_check = get_transient('ogm_eqa_run_' . md5('resp_e')); };
click_part('notes', 42);
$GLOBALS['cd_on_get'] = null;
$job = meta(42, '_ogm_eqa_notes_job');
check($job['by'] === 'editor' && $job['uid'] === 5 && $job['fp'] === $admin_fp, 'editor: same request, same fingerprint, role editor', json_encode(array_intersect_key($job, ['by' => 1, 'uid' => 1, 'fp' => 1])));
check($at_check !== null && $at_check !== false && get_transient('ogm_eqa_run_' . md5('resp_e')) !== false, 'start reply in progress: seen running at once, before any status check (no queue)', json_encode($at_check));
age_job(42, '_ogm_eqa_notes_job', 20);
$GLOBALS['cd_transients']['ogm_eqa_run_' . md5('resp_e')]['v'] = time() - 20; // marked when it started
cd_get_reply(200, ['service_tier' => 'default', 'created_at' => 1000, 'completed_at' => 1012] + oai_done($NOTES, 'resp_e', 1500, 700));
check_status(42);
$e = rlog()[0] ?? [];
check(count(rlog()) === 1 && $e['part'] === 'notes' && $e['post'] === 42 && $e['model'] === 'gpt-6-luna' && $e['effort'] === 'medium' && $e['by'] === 'editor' && $e['uid'] === 5 && $e['fp'] === $admin_fp && $e['end'] === 'completed' && $e['tier'] === 'default' && $e['in'] === 1500 && $e['out'] === 700 && $e['oa'] === 12 && $e['took'] >= 20 && $e['took'] <= 22, 'finished notes job: logged with who, what and OpenAI\'s report', json_encode($e));
check($e['waited'] !== null && $e['waited'] <= 1, 'start reply in progress: waited 0', json_encode($e['waited']));
check(get_transient('ogm_eqa_run_' . md5('resp_e')) === false, 'logged: the seen-running mark is removed');
$flat = json_encode(rlog());
check(strpos($flat, 'parking') === false && strpos($flat, 'business owner') === false && strpos($flat, 'Council') === false, 'the log keeps numbers only: no story text, no AI output');

// Queued, then seen running at a status check: the wait is the time until then.
// (The 2.6.3 rescue would resend it after 30 s: given longer here.)
bg_reset();
$GLOBALS['cd_filters']['ogm_eqa_queue_max_wait'] = function () { return 120; };
notes_post();
cd_http_reply(200, queued('resp_q'));
cd_get_reply(200, queued('resp_q'));
click_part('notes', 42);
age_job(42, '_ogm_eqa_notes_job', 40);
cd_get_reply(200, queued('resp_q'));
check_status(42);
check(get_transient('ogm_eqa_run_' . md5('resp_q')) === false, 'still queued: not marked running');
cd_get_reply(200, running('resp_q'));
check_status(42);
check(meta(42, '_ogm_eqa_notes_job') && get_transient('ogm_eqa_run_' . md5('resp_q')) !== false, 'seen running: marked (the job itself untouched)');
$j = meta(42, '_ogm_eqa_notes_job');
check(!isset($j['seen']) && !isset($j['waited']), 'polls never write the job\'s meta');
age_job(42, '_ogm_eqa_notes_job', 55);
$GLOBALS['cd_transients']['ogm_eqa_run_' . md5('resp_q')]['v'] = time() - 15; // seen 40 s after it started
cd_get_reply(200, ['usage' => ['input_tokens' => 1500, 'output_tokens' => 4283, 'output_tokens_details' => ['reasoning_tokens' => 3500]]] + oai_done($NOTES, 'resp_q'));
check_status(42);
$e = rlog()[0];
check($e['waited'] === 40 && $e['took'] >= 55 && $e['think'] === 3500 && $e['out'] === 4283 && $e['oa'] === null && $e['tier'] === '', 'queued 40 s: waited 40, thinking tokens kept, no OpenAI time without timestamps', json_encode($e));

// Never seen running (finished between checks): no wait figure.
bg_reset();
notes_post();
cd_http_reply(200, queued('resp_f'));
cd_get_reply(200, oai_done($NOTES, 'resp_f'));
click_part('notes', 42);
check(rlog()[0]['waited'] === null && rlog()[0]['end'] === 'completed', 'never seen running: waited unknown', json_encode(rlog()[0] ?? null));

// Stopped for taking too long: what the cancel reported.
notes_started(200);
cd_get_reply(200, running('resp_n'));
cd_http_reply(200, ['id' => 'resp_n', 'status' => 'cancelled', 'service_tier' => 'auto', 'usage' => ['input_tokens' => 1500, 'output_tokens' => 9303, 'output_tokens_details' => ['reasoning_tokens' => 9303]]]);
check_status(42);
$e = rlog()[0];
check($e['end'] === 'stopped' && $e['tier'] === 'auto' && $e['out'] === 9303 && $e['think'] === 9303 && $e['in'] === 1500 && $e['took'] >= 200 && $e['waited'] !== null, 'too slow: logged as stopped, with the tier and thinking OpenAI reported', json_encode($e));

// Lost, and replaced by a newer version's check.
notes_started();
cd_get_reply(404, ['error' => ['message' => 'not found']]);
check_status(42);
check(rlog()[0]['end'] === 'lost' && rlog()[0]['out'] === 0, 'lost: logged as lost');
notes_started();
$GLOBALS['cd_posts'][42]->post_content = STORY . "\n<p>A fourth paragraph added later on by the writer.</p>";
cd_http_reply(200, ['id' => 'resp_n', 'status' => 'cancelled', 'usage' => ['input_tokens' => 700, 'output_tokens' => 50]]);
cd_http_reply(200, queued('resp_n2'));
cd_get_reply(200, running('resp_n2'));
click_part('notes', 42);
$rl = array_values(array_filter(rlog(), function ($e) { return $e['end'] !== 'completed'; }));
check(count($rl) === 1 && $rl[0]['end'] === 'replaced' && $rl[0]['in'] === 700 && $rl[0]['by'] === 'administrator' && $rl[0]['cost'] > 0, 'stopped for a newer version: logged as replaced, its cost on the same row (2.9.0)', json_encode(rlog()));

// Typo jobs are logged too (part typos), and the first job's origin is stored.
started_job();
$j = meta(7, '_ogm_eqa_scan_job');
check($j['by'] === 'administrator' && $j['uid'] === 1 && strlen($j['fp']) === 12 && ctype_xdigit($j['fp']), 'typo job: origin stored');
cd_get_reply(200, oai_done('{"issues":[]}'));
cd_call('job_poll', 7);
check(rlog()[0]['part'] === 'typos' && rlog()[0]['effort'] === 'low' && rlog()[0]['end'] === 'completed', 'typo job: logged as typos', json_encode(rlog()[0] ?? null));
started_job();
scan_post7(['post_content' => SCAN_HTML . '<p>More words.</p>']);
cd_http_reply(200, ['id' => 'resp_1', 'status' => 'cancelled', 'usage' => null]);
cd_http_reply(200, queued('resp_2'));
cd_get_reply(200, running('resp_2'));
click_part('typos', 7);
check(rlog()[0]['part'] === 'typos' && rlog()[0]['end'] === 'replaced', 'typo job for an older version: logged as replaced', json_encode(rlog()[0] ?? null));

// Newest first; the Costs page shows the newest 50 (2.9.0: every row is kept,
// with its cost — the old option kept 50 and dropped the rest).
notes_started();
$old = [];
for ($i = 59; $i >= 0; $i--) $old[] = ['t' => 1763000000 + $i, 'post' => 1, 'part' => 'typos', 'end' => 'completed', 'fp' => sprintf('%012x', $i)];
seed_log($old);
cd_get_reply(200, oai_done($NOTES, 'resp_n'));
check_status(42);
check(count(rlog()) === 61 && rlog()[0]['post'] === 42 && rlog()[1]['fp'] === sprintf('%012x', 59) && rlog()[60]['fp'] === sprintf('%012x', 0), 'log: newest first, nothing dropped', count(rlog()));
ob_start(); cd_call('render_request_log'); $h = ob_get_clean();
check(substr_count($h, '<tr>') === 51 && strpos($h, sprintf('%012x', 59)) !== false && strpos($h, sprintf('%012x', 11)) !== false && strpos($h, sprintf('%012x', 10)) === false, 'Costs page: the newest 50 listed', (string)substr_count($h, '<tr>'));
$billed = array_values(array_filter(cd_rows(), function ($r) { return $r['outcome'] === ''; }));
check(!$billed, 'every 2.9.0 row says how it went');

// The Costs page lists them, escaped; editors never see it.
bg_reset();
notes_post();
$GLOBALS['cd_posts'][42]->post_title = 'Council <script>x</script> & fees';
$GLOBALS['cd_users'][5] = ['roles' => ['editor'], 'display_name' => 'Pat <b>Editor</b>'];
seed_log([
    ['t' => 1763000000, 'post' => 42, 'part' => 'notes', 'model' => 'gpt-6-sol', 'effort' => 'medium', 'by' => 'editor', 'uid' => 5, 'fp' => 'abcdef012345', 'took' => 303, 'waited' => 280, 'oa' => null, 'tier' => 'auto', 'in' => 1500, 'out' => 9303, 'think' => 9303, 'end' => 'stopped'],
    ['t' => 1763000000, 'post' => 42, 'part' => 'notes', 'model' => 'gpt-6-sol', 'effort' => 'medium', 'by' => 'administrator', 'uid' => 1, 'fp' => 'abcdef012345', 'took' => 15, 'waited' => 0, 'oa' => 12, 'tier' => 'default', 'in' => 1500, 'out' => 4283, 'think' => 3500, 'end' => 'completed'],
    ['t' => 1763000000, 'post' => 7, 'part' => 'typos', 'model' => 'gpt-6-luna', 'effort' => 'low', 'by' => '', 'uid' => 0, 'fp' => '', 'took' => 9, 'waited' => null, 'oa' => null, 'tier' => '', 'in' => 0, 'out' => 0, 'think' => 0, 'end' => 'lost'],
]);
ob_start(); cd_call('render_request_log'); $h = ob_get_clean();
check(strpos($h, 'Recent AI requests') !== false && substr_count($h, '<tr>') === 4, 'costs: the requests table, one row each', substr_count($h, '<tr>'));
check(strpos($h, '<script') === false && strpos($h, '&lt;script') === false && strpos($h, ' Council  &amp; fees</td>') !== false, 'costs: the post title stripped and escaped');
check(strpos($h, 'Pat &lt;b&gt;Editor&lt;/b&gt; (Editor)') !== false && strpos($h, 'Site Admin (Administrator)') !== false, 'costs: who started each, with the role, escaped');
check(strpos($h, '>4 min 40 s<') !== false && strpos($h, '>5 min 3 s<') !== false && strpos($h, '>15 s (12 s)<') !== false && strpos($h, '>0 s<') !== false, 'costs: waited and took in words, OpenAI\'s own time in brackets');
check(strpos($h, '9,303 (9,303)') !== false && strpos($h, 'Stopped: too slow') !== false && strpos($h, '>auto<') !== false && substr_count($h, 'abcdef012345') === 2 && strpos($h, '>Lost<') !== false, 'costs: output (thinking), result, tier and fingerprint shown');
check(strpos($h, 'post.php?post=42&action=edit') !== false && strpos($h, '>Typos<') !== false && strpos($h, '>Notes<') !== false, 'costs: rows link to the post and name the part');
cd_sql(3);
ob_start(); cd_call('render_request_log'); $h = ob_get_clean();
check(strpos($h, 'No AI requests recorded yet') !== false && strpos($h, '<table') === false, 'costs: an empty log says so');
$GLOBALS['wpdb']->insert('wp_ogm_eqa_costs', ['created_gmt' => gmdate('Y-m-d H:i:s'), 'provider' => 'openai', 'model' => 'gpt-6-luna', 'post_id' => 42, 'input_tokens' => 900, 'output_tokens' => 120, 'cost_micros' => 150, 'kind' => 'scan']);
ob_start(); cd_call('render_request_log'); $h = ob_get_clean();
check(strpos($h, 'No AI requests recorded yet') !== false, 'costs: a row from before 2.9.0 (no outcome) isn\'t listed');
update_option('ogm_eqa_db_version', '2');
$GLOBALS['wpdb']->sql = [];
ob_start(); cd_call('render_request_log'); $h = ob_get_clean();
check(strpos($h, 'No AI requests recorded yet') !== false && $GLOBALS['wpdb']->sql === [], 'costs: before schema 3, nothing is asked of the table', json_encode($GLOBALS['wpdb']->sql));
update_option('ogm_eqa_db_version', '3');
if (!function_exists('add_query_arg')) { function add_query_arg(...$a) { return is_string($a[1] ?? null) ? $a[1] : ''; } }
if (!function_exists('wp_die')) { function wp_die($m = '') { throw new Exception('wp_die: ' . $m); } }
seed_log([['t' => 1763000000, 'post' => 42, 'part' => 'notes', 'model' => 'gpt-6-sol', 'effort' => 'medium', 'by' => 'editor', 'uid' => 5, 'fp' => 'abcdef012345', 'took' => 303, 'end' => 'stopped']]);
ob_start(); OGM_Editorial_QA::render_costs_page(); $h = ob_get_clean();
check(strpos($h, 'Recent AI requests') !== false && strpos($h, 'abcdef012345') !== false && strpos($h, 'By model') < strpos($h, 'Recent AI requests'), 'costs page: the requests table, after the spend tables');
$GLOBALS['cd_caps']['manage_options'] = false;
ob_start();
try { OGM_Editorial_QA::render_costs_page(); $died = false; } catch (Exception $x) { $died = strpos($x->getMessage(), 'wp_die') === 0; }
$h = ob_get_clean();
check($died && strpos($h, 'abcdef012345') === false, 'costs page: admins only — an editor sees no request log');
$GLOBALS['cd_caps']['manage_options'] = true;
check(cd_call('duration_phrase', 60) === '1 min' && cd_call('duration_phrase', 59) === '59 s' && cd_call('duration_phrase', null) === '—' && cd_call('minutes_phrase', 300) === '5 minutes', 'durations in words');

/* ============================ never started: sent again directly (2.6.3) === */
/** A typo job OpenAI hasn't started, $age seconds old; the logs emptied (the start body kept in q_start). */
function queued_typos($age = 31) {
    bg_reset();
    scan_post7();
    cd_http_reply(200, queued());
    cd_get_reply(200, queued());
    $c = click_part('typos', 7);
    $GLOBALS['q_start'] = post_body(0);
    $GLOBALS['q_run_t'] = meta(7, '_ogm_eqa_typos_run')['t'] ?? null;
    age_job(7, '_ogm_eqa_scan_job', $age);
    $GLOBALS['cd_http_log'] = []; $GLOBALS['cd_get_log'] = []; $GLOBALS['cd_sched'] = [];
    return $c['id'];
}
function queued_notes($age = 31, array $settings = []) {
    bg_reset($settings);
    notes_post();
    cd_http_reply(200, queued('resp_n'));
    cd_get_reply(200, queued('resp_n'));
    $c = click_part('notes', 42);
    $GLOBALS['q_start'] = post_body(0);
    age_job(42, '_ogm_eqa_notes_job', $age);
    $GLOBALS['cd_http_log'] = []; $GLOBALS['cd_get_log'] = []; $GLOBALS['cd_sched'] = [];
    return $c['id'];
}
function cancelled($id = 'resp_1', $usage = null) { return ['id' => $id, 'status' => 'cancelled', 'usage' => $usage]; }
function bare_start() { $b = $GLOBALS['q_start']; unset($b['background']); return $b; }
/** What the box and the lock look like while the direct request is out (the first non-cancel POST). */
function spy_direct($post_id, $part) {
    $GLOBALS['q_seen'] = null;
    $GLOBALS['cd_on_http'] = function ($url, $args) use ($post_id, $part) {
        if (strpos($url, '/cancel') !== false || $GLOBALS['q_seen'] !== null) return;
        $GLOBALS['q_seen'] = [
            'lock'    => $GLOBALS['cd_transients']['ogm_eqa_' . $part . '_lock_' . $post_id] ?? null,
            'run'     => meta($post_id, $part === 'typos' ? '_ogm_eqa_typos_run' : '_ogm_eqa_notes_run'),
            'job'     => meta($post_id, $part === 'typos' ? '_ogm_eqa_scan_job' : '_ogm_eqa_notes_job'),
            'pending' => cd_call('part_state', $post_id, $part)['pending'],
        ];
    };
}

// A typo job still queued after 31 s: cancelled and sent directly, while the box keeps waiting.
$id  = queued_typos();
$job = meta(7, '_ogm_eqa_scan_job');
cd_get_reply(200, queued());
cd_http_reply(200, cancelled());
cd_http_reply(200, oai_done($ISSUES, 'resp_d'));
spy_direct(7, 'typos');
$d = check_status(7)['payload']['data']['typos'];
$GLOBALS['cd_on_http'] = null;
$urls = array_column($GLOBALS['cd_http_log'], 'url');
$seen = $GLOBALS['q_seen'];
check($urls === ['https://api.openai.com/v1/responses/resp_1/cancel', 'https://api.openai.com/v1/responses'], 'queued 31 s: cancelled, then sent directly', json_encode($urls));
check(json_encode(post_body(1)) === json_encode(bare_start()) && !isset(post_body(1)['background']), 'sent again: exactly the same request, not in the background');
check(($GLOBALS['cd_http_log'][1]['args']['timeout'] ?? null) === 45, 'sent again: the usual typo timeout', json_encode($GLOBALS['cd_http_log'][1]['args']['timeout'] ?? null));
check($seen['job'] === null && bare($seen['run']) === ['id' => $id, 'done' => false] && $seen['pending'] === true, 'while it\'s out: the job is claimed, the run open, the box still shows it running', json_encode($seen));
check(is_float($seen['run']['t'] ?? null) && $seen['run']['t'] === $GLOBALS['q_run_t'], 'while it\'s out (2.7.1): the run keeps its first start, so its time includes the queue', json_encode([$seen['run'], $GLOBALS['q_run_t'] ?? null]));
check(is_array($seen['lock']) && $seen['lock']['v'] === $id && $seen['lock']['exp'] - time() >= 85 && $seen['lock']['exp'] - time() <= 86, 'while it\'s out: the part locked with the check id, for the request\'s length (56 s + 30)', json_encode($seen['lock']));
check($d['pending'] === false && $d['status'] === 'issues' && meta(7, '_ogm_eqa_report') === "1. BODY: change 'teh' to 'the'" && meta(7, '_ogm_eqa_scanned_hash') === $job['hash'] && meta(7, '_ogm_eqa_typos_sig') === $job['sig'], 'the direct reply: guarded against the checked text and stored as the result', json_encode($d['status']));
check(meta(7, '_ogm_eqa_typos_run') === ['id' => $id, 'done' => true] && get_transient('ogm_eqa_typos_lock_7') === false && meta(7, '_ogm_eqa_scan_job') === null && !$GLOBALS['cd_sched'], 'done: run closed, lock freed, nothing left to check');
check(count(ledger()) === 1 && ledger()[0]['input_tokens'] === 900 && ledger()[0]['output_tokens'] === 120 && ledger()[0]['kind'] === 'scan', 'billed once: the direct request (the cancelled one never started)', json_encode(ledger()));
$e0 = rlog()[0] ?? []; $e1 = rlog()[1] ?? [];
check(count(rlog()) === 2 && $e0['end'] === 'direct' && $e0['part'] === 'typos' && $e0['in'] === 900 && $e0['out'] === 120 && $e0['think'] === null && $e0['waited'] === null && $e0['tier'] === '' && $e0['fp'] === $job['fp'] && $e0['by'] === 'administrator' && $e0['uid'] === 1 && $e0['model'] === 'gpt-6-luna' && $e0['effort'] === 'low' && $e0['took'] <= 1, 'log: the direct request, same fingerprint as the job', json_encode($e0));
check($e1['end'] === 'resent' && $e1['took'] >= 31 && $e1['waited'] === null && $e1['out'] === 0, 'log: the job, as sent again', json_encode($e1));

// One cron request with two posts' backstops due (2.7.0): WP-Cron runs them
// all in one request, which still sends only one job again directly; the
// other stays queued until its next backstop (a new request).
queued_typos();
scan_post7(['ID' => 8, 'post_title' => 'Another headline']);
cd_http_reply(200, queued('resp_8'));
cd_get_reply(200, queued('resp_8'));
click_part('typos', 8);
age_job(8, '_ogm_eqa_scan_job', 31);
$GLOBALS['cd_http_log'] = []; $GLOBALS['cd_get_log'] = []; $GLOBALS['cd_sched'] = [];
cd_get_reply(200, queued());
cd_http_reply(200, cancelled());
cd_http_reply(200, oai_done($ISSUES, 'resp_d'));
cd_get_reply(200, queued('resp_8'));
cd_call('job_poll', 7);
cd_call('job_poll', 8);
$urls = array_column($GLOBALS['cd_http_log'], 'url');
check($urls === ['https://api.openai.com/v1/responses/resp_1/cancel', 'https://api.openai.com/v1/responses'], 'one cron request, two jobs left queued: only one is sent again directly', json_encode($urls));
$again8 = array_values(array_filter($GLOBALS['cd_sched'], function ($e) { return $e['hook'] === 'ogm_eqa_job_poll' && $e['args'] === [8]; }));
check(meta(7, '_ogm_eqa_report') === "1. BODY: change 'teh' to 'the'" && (meta(8, '_ogm_eqa_scan_job')['id'] ?? '') === 'resp_8' && count($again8) === 1, 'the first one\'s result stored; the other left queued, its backstop set again', json_encode($GLOBALS['cd_sched']));
cd_new_request();
$GLOBALS['cd_http_log'] = [];
cd_get_reply(200, queued('resp_8'));
cd_http_reply(200, cancelled('resp_8'));
cd_http_reply(200, oai_done($ISSUES, 'resp_d8'));
cd_call('job_poll', 8);
$urls = array_column($GLOBALS['cd_http_log'], 'url');
check($urls === ['https://api.openai.com/v1/responses/resp_8/cancel', 'https://api.openai.com/v1/responses'] && meta(8, '_ogm_eqa_scan_job') === null, 'its next backstop, a new request: sent again directly', json_encode($urls));

// Not before 30 s; not once it has started; at exactly 30 s, yes.
queued_typos(28);
cd_get_reply(200, queued());
check(check_status(7)['payload']['data']['typos']['pending'] === true && !$GLOBALS['cd_http_log'] && meta(7, '_ogm_eqa_scan_job'), 'queued 28 s: left in the queue');
queued_typos(60);
cd_get_reply(200, running());
check(check_status(7)['payload']['data']['typos']['pending'] === true && !$GLOBALS['cd_http_log'] && meta(7, '_ogm_eqa_scan_job'), 'running at 60 s: left alone (OpenAI started on it)');
queued_typos(30);
cd_get_reply(200, queued()); cd_http_reply(200, cancelled()); cd_http_reply(200, oai_done('{"issues":[]}', 'resp_d'));
check_status(7);
check(count($GLOBALS['cd_http_log']) === 2 && meta(7, '_ogm_eqa_report') === 'No typos or grammar errors found.', 'queued 30 s: sent again');
// A part's own request never does it (it holds the lock; the page's checks do).
check(cd_call('advance_scan_job', 7, 0) === 'none', 'nothing left once done');

// Notes: the same request again, at the notes timeout for its effort.
$id  = queued_notes();
$job = meta(42, '_ogm_eqa_notes_job');
cd_get_reply(200, queued('resp_n'));
cd_http_reply(200, cancelled('resp_n', ['input_tokens' => 1500, 'output_tokens' => 0]));
cd_http_reply(200, oai_done($NOTES, 'resp_d', 1500, 700));
spy_direct(42, 'notes');
$d = check_status(42)['payload']['data']['notes'];
$GLOBALS['cd_on_http'] = null;
check($d['status'] === 'done' && $d['count'] === 3 && $d['pending'] === false && meta(42, '_ogm_eqa_notes_job') === null, 'notes queued 31 s: sent again, notes shown', json_encode($d['status']));
check(json_encode(post_body(1)) === json_encode(bare_start()) && ($GLOBALS['cd_http_log'][1]['args']['timeout'] ?? null) === 90, 'notes sent again: the same request, Medium\'s 90 s timeout');
check($GLOBALS['q_seen']['pending'] === true && bare($GLOBALS['q_seen']['run']) === ['id' => $id, 'done' => false] && $GLOBALS['q_seen']['lock']['v'] === $id && $GLOBALS['q_seen']['lock']['exp'] - time() >= 130, 'notes: shown running while it\'s out, locked for 101 s + 30', json_encode($GLOBALS['q_seen']));
check(meta(42, '_ogm_eqa_notes_run') === ['id' => $id, 'done' => true] && get_transient('ogm_eqa_notes_lock_42') === false, 'notes: run closed, lock freed');
check(count(ledger()) === 2 && ledger()[0]['input_tokens'] === 1500 && ledger()[0]['output_tokens'] === 0 && ledger()[1]['output_tokens'] === 700 && ledger()[1]['kind'] === 'notes' && ledger()[0]['kind'] === 'notes', 'notes: anything the cancelled job reported is billed, then the direct request', json_encode(ledger()));
check(rlog()[0]['end'] === 'direct' && rlog()[0]['part'] === 'notes' && rlog()[0]['fp'] === $job['fp'] && rlog()[0]['out'] === 700 && rlog()[0]['effort'] === 'medium' && rlog()[1]['end'] === 'resent' && rlog()[1]['in'] === 1500, 'notes: logged as sent again, then direct', json_encode(rlog()));
queued_notes(31, ['openai_effort' => 'high']);
cd_get_reply(200, queued('resp_n')); cd_http_reply(200, cancelled('resp_n')); cd_http_reply(200, oai_done($NOTES, 'resp_d'));
check_status(42);
check(($GLOBALS['cd_http_log'][1]['args']['timeout'] ?? null) === 120 && post_body(1)['reasoning']['effort'] === 'high', 'notes at High: sent again at High, 120 s timeout');
// Wording off: still exactly the request the job sent. A filter's longer timeout doesn't
// apply — the direct request keeps to what its lock was sized for.
queued_notes(31, ['notes_wording' => 0]);
$GLOBALS['cd_filters']['ogm_eqa_notes_request_options'] = function ($o) { return ['timeout' => 300] + $o; };
cd_get_reply(200, queued('resp_n')); cd_http_reply(200, cancelled('resp_n')); cd_http_reply(200, oai_done($NOTES, 'resp_d'));
check_status(42);
unset($GLOBALS['cd_filters']['ogm_eqa_notes_request_options']);
check(json_encode(post_body(1)) === json_encode(bare_start()), 'wording off: the same request again');
check(($GLOBALS['cd_http_log'][1]['args']['timeout'] ?? null) === 90, 'a filter\'s 300 s notes timeout: not used when sent again (90 s, what the lock covers)', json_encode($GLOBALS['cd_http_log'][1]['args']['timeout'] ?? null));

// Both parts stuck: one direct request per status check, so neither runs past a host's limit.
bg_reset();
notes_post();
$id = check_start(42)['payload']['data']['check_id'];
cd_http_reply(200, queued('resp_t')); cd_get_reply(200, queued('resp_t'));
check_part('typos', 42, $id);
cd_http_reply(200, queued('resp_n')); cd_get_reply(200, queued('resp_n'));
check_part('notes', 42, $id);
age_job(42, '_ogm_eqa_scan_job', 40); age_job(42, '_ogm_eqa_notes_job', 40);
$GLOBALS['cd_http_log'] = [];
cd_get_reply(200, queued('resp_t')); cd_http_reply(200, cancelled('resp_t')); cd_http_reply(200, oai_done('{"issues":[]}', 'resp_dt'));
cd_get_reply(200, queued('resp_n'));
$d = check_status(42)['payload']['data'];
check($d['typos']['pending'] === false && $d['notes']['pending'] === true && count($GLOBALS['cd_http_log']) === 2 && meta(42, '_ogm_eqa_notes_job'), 'both queued: typos sent again; notes wait for the next status check', json_encode(array_column($GLOBALS['cd_http_log'], 'url')));
cd_get_reply(200, queued('resp_n')); cd_http_reply(200, cancelled('resp_n')); cd_http_reply(200, oai_done($NOTES, 'resp_dn'));
$d = check_status(42)['payload']['data'];
check($d['notes']['status'] === 'done' && $d['pending'] === false && count($GLOBALS['cd_http_log']) === 4, '…which sends the notes');
// The backstop too, one per run.
queued_typos();
cd_get_reply(200, queued()); cd_http_reply(200, cancelled()); cd_http_reply(200, oai_done('{"issues":[]}', 'resp_d'));
cd_call('job_poll', 7);
check(meta(7, '_ogm_eqa_report') === 'No typos or grammar errors found.' && !$GLOBALS['cd_sched'] && rlog()[0]['end'] === 'direct', 'the backstop sends a never-started job again too');

// Left alone: a new check of the part holds its lock; another request took the job.
queued_typos();
set_transient('ogm_eqa_typos_lock_7', str_repeat('c', 32), 200);
cd_get_reply(200, queued());
check(check_status(7)['payload']['data']['typos']['pending'] === true && !$GLOBALS['cd_http_log'] && meta(7, '_ogm_eqa_scan_job') && get_transient('ogm_eqa_typos_lock_7') === str_repeat('c', 32), 'lock held by a new check: the job is left alone');
queued_typos();
cd_get_reply(200, queued());
$GLOBALS['cd_on_get'] = function () { unset($GLOBALS['cd_meta'][7]['_ogm_eqa_scan_job']); };
check_status(7);
$GLOBALS['cd_on_get'] = null;
check(!$GLOBALS['cd_http_log'] && get_transient('ogm_eqa_typos_lock_7') === false, 'another request finished the job meanwhile: nothing cancelled or sent, lock freed');

// The cancel finds it finished after all: kept, billed once, nothing sent again.
queued_typos();
cd_get_reply(200, queued());
cd_http_reply(200, oai_done($ISSUES)); // the cancel's reply: already completed
cd_get_reply(200, oai_done($ISSUES));  // collected the usual way
check_status(7);
check(meta(7, '_ogm_eqa_report') === "1. BODY: change 'teh' to 'the'" && count($GLOBALS['cd_http_log']) === 1 && count(ledger()) === 1 && count(rlog()) === 1 && rlog()[0]['end'] === 'completed' && meta(7, '_ogm_eqa_typos_run')['done'] === true && get_transient('ogm_eqa_typos_lock_7') === false, 'finished just as it was cancelled: its result kept, billed once, not sent again', json_encode(rlog()));

// Not sent again: a post made password-protected since, or the budget spent.
queued_typos();
$GLOBALS['cd_posts'][7]->post_password = 'pw';
cd_get_reply(200, queued()); cd_http_reply(200, cancelled());
check_status(7);
check(count($GLOBALS['cd_http_log']) === 1 && meta(7, '_ogm_eqa_typos_run')['done'] === true && meta(7, '_ogm_eqa_report') === null && get_transient('ogm_eqa_typos_lock_7') === false, 'typos, password-protected since: cancelled, never sent again');
queued_notes();
$GLOBALS['cd_posts'][42]->post_password = 'pw';
cd_get_reply(200, queued('resp_n')); cd_http_reply(200, cancelled('resp_n'));
$d = check_status(42)['payload']['data']['notes'];
check(count($GLOBALS['cd_http_log']) === 1 && $d['status'] === 'error' && strpos($d['html'], 'never sent') !== false && meta(42, '_ogm_eqa_notes_run')['done'] === true, 'notes, password-protected since: cancelled, never sent again, says why', $d['html']);
queued_typos();
update_option('ogm_eqa_settings', ['monthly_budget_usd' => 1] + get_option('ogm_eqa_settings'));
$GLOBALS['wpdb']->month_spend = 1000000;
cd_get_reply(200, queued()); cd_http_reply(200, cancelled());
check_status(7);
check(count($GLOBALS['cd_http_log']) === 1 && strpos((string)meta(7, '_ogm_eqa_error'), 'monthly AI budget of $1.00') !== false && meta(7, '_ogm_eqa_typos_run')['done'] === true, 'typos, budget spent: not sent again, says why', (string)meta(7, '_ogm_eqa_error'));
queued_notes(31, ['monthly_budget_usd' => 1]);
$GLOBALS['wpdb']->month_spend = 1000000;
cd_get_reply(200, queued('resp_n')); cd_http_reply(200, cancelled('resp_n'));
$d = check_status(42)['payload']['data']['notes'];
check(count($GLOBALS['cd_http_log']) === 1 && strpos($d['html'], 'monthly AI budget') !== false, 'notes, budget spent: not sent again, says why');
$GLOBALS['wpdb']->month_spend = 0;

// The direct request fails: shown, logged, lock freed. (One quick retry, as for any fast 5xx.)
queued_typos();
cd_get_reply(200, queued()); cd_http_reply(200, cancelled());
cd_http_reply(500, ['error' => ['message' => 'Boom']]); cd_http_reply(500, ['error' => ['message' => 'Boom']]);
check_status(7);
check(count($GLOBALS['cd_http_log']) === 3 && (string)meta(7, '_ogm_eqa_error') !== '' && rlog()[0]['end'] === 'direct_error' && meta(7, '_ogm_eqa_typos_run')['done'] === true && get_transient('ogm_eqa_typos_lock_7') === false, 'sent again and failed: error shown, logged, lock freed', json_encode([count($GLOBALS['cd_http_log']), meta(7, '_ogm_eqa_error')]));

// A later check waiting on the job (its run closed): the box still shows it running.
$id = queued_typos();
$GLOBALS['cd_meta'][7]['_ogm_eqa_typos_run'] = ['id' => str_repeat('e', 32), 'done' => true];
cd_get_reply(200, queued()); cd_http_reply(200, cancelled()); cd_http_reply(200, oai_done('{"issues":[]}', 'resp_d'));
spy_direct(7, 'typos');
check_status(7);
$GLOBALS['cd_on_http'] = null;
check($GLOBALS['q_seen']['pending'] === true && meta(7, '_ogm_eqa_typos_run') === ['id' => $id, 'done' => true], 'a later check waiting on it: shown running while it\'s out; the job\'s own check closes', json_encode($GLOBALS['q_seen']));
// A job without a usable check id: a fresh token, and its run still closes.
queued_typos();
$j = meta(7, '_ogm_eqa_scan_job'); $j['check_id'] = ''; $GLOBALS['cd_meta'][7]['_ogm_eqa_scan_job'] = $j;
cd_get_reply(200, queued()); cd_http_reply(200, cancelled()); cd_http_reply(200, oai_done('{"issues":[]}', 'resp_d'));
check_status(7);
$run = meta(7, '_ogm_eqa_typos_run');
check(strlen($run['id']) === 32 && ctype_xdigit($run['id']) && $run['done'] === true && meta(7, '_ogm_eqa_error') === null && meta(7, '_ogm_eqa_report') === 'No typos or grammar errors found.', 'no check id on the job: a fresh token; the run still closes, no "cut off" error', json_encode($run));

// Turned off (filter 0): still queued at the cutoff → "never started", no settings advice.
queued_typos(181);
$GLOBALS['cd_filters']['ogm_eqa_queue_max_wait'] = function () { return 0; };
cd_get_reply(200, queued()); cd_http_reply(200, cancelled());
check_status(7);
$err = (string)meta(7, '_ogm_eqa_error');
check(count($GLOBALS['cd_http_log']) === 1 && strpos($GLOBALS['cd_http_log'][0]['url'], '/cancel') !== false && strpos($err, 'OpenAI still hadn’t started on this after 3 minutes') !== false && strpos($err, 'Settings') === false && strpos($err, 'Effort') === false, 'rescue off, still queued at 3 min: stopped as never started, no settings advice', $err);
check(rlog()[0]['end'] === 'unstarted', 'logged as never started');
queued_notes(181);
$GLOBALS['cd_filters']['ogm_eqa_queue_max_wait'] = function ($s, $kind) { return $kind === 'notes' ? 0 : $s; };
cd_get_reply(200, queued('resp_n')); cd_http_reply(200, cancelled('resp_n'));
$d = check_status(42)['payload']['data']['notes'];
check(strpos($d['html'], 'still hadn’t started on this after 3 minutes') !== false && strpos($d['html'], 'Effort') === false, 'notes too, by kind', $d['html']);
$GLOBALS['cd_filters']['ogm_eqa_queue_max_wait'] = function () { return 5; };
check(cd_call('queue_max_wait', '_ogm_eqa_scan_job') === 10, 'filter: at least 10 s');
unset($GLOBALS['cd_filters']['ogm_eqa_queue_max_wait']);
check(cd_call('queue_max_wait', '_ogm_eqa_notes_job') === 30 && cd_call('queue_max_wait', '_ogm_eqa_scan_job') === 30, 'default: 30 s for both');
check(cd_call('cutoff_message', '_ogm_eqa_notes_job', 180, false) === 'The AI was still working after 3 minutes, so Copydesk stopped it. Try again, or choose a lower Effort in Copydesk → Settings.', 'notes still working at the cutoff: the Effort advice stays');

// The Costs page names them.
bg_reset();
scan_post7();
seed_log([
    ['t' => 1763000000, 'post' => 7, 'part' => 'typos', 'model' => 'gpt-6-luna', 'effort' => 'low', 'by' => 'administrator', 'uid' => 1, 'fp' => '111111111111', 'took' => 4, 'waited' => null, 'oa' => null, 'tier' => '', 'in' => 900, 'out' => 120, 'think' => null, 'end' => 'direct'],
    ['t' => 1763000000, 'post' => 7, 'part' => 'typos', 'model' => 'gpt-6-luna', 'effort' => 'low', 'by' => 'administrator', 'uid' => 1, 'fp' => '111111111111', 'took' => 31, 'waited' => null, 'oa' => null, 'tier' => '', 'in' => 0, 'out' => 0, 'think' => 0, 'end' => 'resent'],
    ['t' => 1763000000, 'post' => 7, 'part' => 'notes', 'model' => 'gpt-6-luna', 'effort' => 'medium', 'by' => 'administrator', 'uid' => 1, 'fp' => '', 'took' => 40, 'waited' => null, 'oa' => null, 'tier' => '', 'in' => 0, 'out' => 0, 'think' => null, 'end' => 'direct_error'],
    ['t' => 1763000000, 'post' => 7, 'part' => 'notes', 'model' => 'gpt-6-luna', 'effort' => 'medium', 'by' => 'administrator', 'uid' => 1, 'fp' => '', 'took' => 181, 'waited' => null, 'oa' => null, 'tier' => '', 'in' => 0, 'out' => 0, 'think' => 0, 'end' => 'unstarted'],
]);
ob_start(); cd_call('render_request_log'); $h = ob_get_clean();
check(strpos($h, 'Done (sent directly)') !== false && strpos($h, 'Sent again: never started') !== false && strpos($h, 'Failed (sent directly)') !== false && strpos($h, 'Stopped: never started') !== false, 'costs: the 2.6.3 results named');
check(strpos($h, '<td class="r">120</td>') !== false && strpos($h, '120 (') === false, 'costs: a direct reply\'s output without a thinking count');
check(strpos($h, 'hadn’t started within 30 seconds is cancelled (it isn’t billed) and sent again directly') !== false, 'costs: the page explains the pair of rows');
$GLOBALS['cd_filters']['ogm_eqa_queue_max_wait'] = function () { return 0; };
ob_start(); cd_call('render_request_log'); $h = ob_get_clean();
check(strpos($h, 'sent again directly') === false, 'costs: no such sentence with the rescue off');
unset($GLOBALS['cd_filters']['ogm_eqa_queue_max_wait']);

/* =========================== 2.7.1: check times, for the progress bar === */
/** The kept times as 2.7.1–2.8.0 listed them (newest first), read from the rows with one (2.9.0). */
function timings() {
    $all = ['typos' => [], 'notes' => []];
    foreach (array_reverse(cd_rows()) as $r) {
        if ($r['wait_secs'] !== null) $all[$r['kind'] === 'notes' ? 'notes' : 'typos'][] = ['m' => $r['model'], 'e' => $r['effort'], 's' => (float)$r['wait_secs']];
    }
    return $all;
}
function no_timings() {} // 2.9.0: a fresh table has none (bg_reset())
/** A finished request's row with a time, as a check writes one. */
function seed_time($part, $secs, $m = 'gpt-6-luna', $e = 'low') {
    $GLOBALS['wpdb']->insert('wp_ogm_eqa_costs', ['created_gmt' => gmdate('Y-m-d H:i:s'), 'provider' => 'openai', 'model' => $m, 'post_id' => 7, 'input_tokens' => 900, 'output_tokens' => 120,
        'cost_micros' => 150, 'kind' => $part === 'notes' ? 'notes' : 'scan', 'effort' => $e, 'outcome' => 'completed', 'wait_secs' => (float)$secs]);
}
function backstop_flag() { return (new ReflectionProperty('OGM_Editorial_QA', 'backstop'))->getValue(); }

// A typo job the page's status check finishes: its time kept, with model and effort.
bg_reset(); no_timings(); scan_post7();
$eff_t = cd_call('request_effort', OGM_Editorial_QA::settings(), 'scan')['effort'];
$eff_n = cd_call('request_effort', OGM_Editorial_QA::settings(), 'notes')['effort'];
cd_http_reply(200, queued());
cd_get_reply(200, running());
$c = click_part('typos', 7);
$run = meta(7, '_ogm_eqa_typos_run');
check(is_float($run['t'] ?? null) && abs($run['t'] - microtime(true)) < 5 && $run['id'] === $c['id'] && $run['done'] === false, 'times: the part\'s run notes when it started', json_encode($run));
$GLOBALS['cd_meta'][7]['_ogm_eqa_typos_run']['t'] = microtime(true) - 6.5;
cd_get_reply(200, oai_done($ISSUES));
check_status(7);
$tm = timings()['typos'];
check(count($tm) === 1 && $tm[0]['m'] === 'gpt-6-luna' && $tm[0]['e'] === $eff_t && abs($tm[0]['s'] - 6.5) < 0.3 && timings()['notes'] === [],
    'times: a result the page picked up → its seconds kept on its row, with model and effort', json_encode(timings()));
check(meta(7, '_ogm_eqa_typos_run') === ['id' => $c['id'], 'done' => true], 'times: the closed run drops its start');

// The cron backstop finished it (the page had left): not kept.
bg_reset(); no_timings(); scan_post7();
cd_http_reply(200, queued());
cd_get_reply(200, running());
click_part('typos', 7);
cd_get_reply(200, oai_done($ISSUES));
OGM_Editorial_QA::job_poll(7);
check(strpos((string)meta(7, '_ogm_eqa_report'), 'teh') !== false && timings()['typos'] === [] && backstop_flag() === false, 'times: a result the backstop stored isn\'t kept (no one was waiting); the flag is cleared after', json_encode(timings()));

// A failed check: not kept.
bg_reset(); no_timings(); scan_post7();
cd_http_reply(200, queued());
cd_get_reply(200, running());
click_part('typos', 7);
cd_get_reply(200, ['id' => 'resp_1', 'status' => 'failed', 'error' => ['code' => 'server_error', 'message' => 'The server had an error.'], 'output' => [], 'usage' => null]);
check_status(7);
check((string)meta(7, '_ogm_eqa_error') !== '' && timings()['typos'] === [], 'times: a failed check isn\'t kept');

// A check that joined a job already running: timed from the job's start.
bg_reset(); no_timings(); scan_post7();
cd_http_reply(200, queued());
cd_get_reply(200, running());
click_part('typos', 7);
age_job(7, '_ogm_eqa_scan_job', 9);
$GLOBALS['cd_meta'][7]['_ogm_eqa_typos_run'] = ['id' => str_repeat('f', 32), 'done' => true]; // the joining check's run, closed at once
cd_get_reply(200, oai_done($ISSUES));
check_status(7);
check(count(timings()['typos']) === 1 && abs(timings()['typos'][0]['s'] - 9) <= 1.5, 'times: a joined job → timed from when the job started', json_encode(timings()));
$GLOBALS['cd_meta'][7]['_ogm_eqa_typos_run'] = ['id' => str_repeat('e', 32), 'done' => false, 't' => microtime(true) - 2];
$t0 = cd_call('run_started', 7, 'typos', ['check_id' => str_repeat('d', 32), 'started' => time() - 30]);
check(abs($t0 - (time() - 30)) < 1, 'times: another check\'s open run doesn\'t lend its start — the job\'s is used', $t0);

// Notes: kept apart, with the notes effort.
notes_started(); no_timings();
$GLOBALS['cd_meta'][42]['_ogm_eqa_notes_run']['t'] = microtime(true) - 21;
cd_get_reply(200, oai_done($NOTES, 'resp_n', 1500, 400));
check_status(42);
$tn = timings()['notes'];
check(count($tn) === 1 && $tn[0]['e'] === $eff_n && abs($tn[0]['s'] - 21) < 0.3 && timings()['typos'] === [], 'times: notes kept on their own list, with their effort', json_encode(timings()));

// A direct request (no background): timed too.
bg_reset(); no_timings(); scan_post7();
$GLOBALS['cd_filters']['ogm_eqa_background'] = function ($on) { return false; };
cd_http_reply(200, oai_done($ISSUES), 1200);
click_part('typos', 7);
unset($GLOBALS['cd_filters']['ogm_eqa_background']);
check(count(timings()['typos']) === 1 && timings()['typos'][0]['s'] >= 1.1 && timings()['typos'][0]['s'] < 5, 'times: a direct request\'s time kept', json_encode(timings()));

// Review fix: a job picked up long after OpenAI finished it (the page left and
// came back) keeps no time; one a waiting page picks up does.
bg_reset(); no_timings(); scan_post7();
cd_http_reply(200, queued());
cd_get_reply(200, running());
click_part('typos', 7);
$GLOBALS['cd_meta'][7]['_ogm_eqa_typos_run']['t'] = microtime(true) - 1500;
age_job(7, '_ogm_eqa_scan_job', 1500);
$late = oai_done($ISSUES); $late['created_at'] = time() - 1500; $late['completed_at'] = time() - 1484;
cd_get_reply(200, $late);
check_status(7);
check(strpos((string)meta(7, '_ogm_eqa_report'), 'teh') !== false && timings()['typos'] === [] && (rlog()[0]['oa'] ?? null) === 16, 'times (review fix): a typo job picked up 25 minutes after OpenAI finished it in 16 s → result stored and logged, time not kept', json_encode(timings()));
bg_reset(); no_timings(); scan_post7();
cd_http_reply(200, queued());
cd_get_reply(200, running());
click_part('typos', 7);
$GLOBALS['cd_meta'][7]['_ogm_eqa_typos_run']['t'] = microtime(true) - 20;
age_job(7, '_ogm_eqa_scan_job', 20);
$prompt = oai_done($ISSUES); $prompt['created_at'] = time() - 20; $prompt['completed_at'] = time() - 4;
cd_get_reply(200, $prompt);
check_status(7);
check(count(timings()['typos']) === 1 && abs(timings()['typos'][0]['s'] - 20) < 1, 'times: …picked up 4 s after OpenAI finished it (16 s) → its 20 s kept', json_encode(timings()));
notes_started(); no_timings();
$GLOBALS['cd_meta'][42]['_ogm_eqa_notes_run']['t'] = microtime(true) - 900;
$late = oai_done($NOTES, 'resp_n', 1500, 400); $late['created_at'] = time() - 900; $late['completed_at'] = time() - 879;
cd_get_reply(200, $late);
check_status(42);
check(!empty(meta(42, '_ogm_eqa_notes')) && timings()['notes'] === [], 'times (review fix): notes picked up 15 minutes after OpenAI finished them → stored, time not kept', json_encode(timings()));

// Only the newest 20 count; nothing out of all reason; nothing without a start.
bg_reset();
$s = OGM_Editorial_QA::settings();
for ($i = 1; $i <= 25; $i++) seed_time('typos', $i, 'gpt-6-luna', $eff_t);
check(cd_call('usual_times', $s)['typos'] === ['typical' => 15.5, 'expect' => 20.3], 'usual: from the newest 20 times only (2.9.0: every row is kept)', json_encode(cd_call('usual_times', $s)));
check(abs(cd_call('wait_secs', 7, 'typos', ['check_id' => '', 'started' => time() - 25], null) - 25) <= 1.5, 'times: seconds since the job started');
check(cd_call('wait_secs', 7, 'typos', ['check_id' => '', 'started' => time() - 7200], null) === null && cd_call('wait_secs', 7, 'typos', ['check_id' => ''], null) === null, 'times: two hours, or no start known → not kept');
check(cd_call('wait_secs', 7, 'typos', ['check_id' => '', 'started' => time() - 40], 9) === null && abs(cd_call('wait_secs', 7, 'typos', ['check_id' => '', 'started' => time() - 38], 9) - 38) <= 1.5, 'times: over 30 s past OpenAI\'s own time → not kept');

// The usual time: with the current model and effort only, once there are 3.
bg_reset();
$s = OGM_Editorial_QA::settings();
foreach ([[2], [4], [100, 'gpt-other'], [100, 'gpt-6-luna', 'xhigh']] as $a) seed_time('typos', $a[0], $a[1] ?? 'gpt-6-luna', $a[2] ?? $eff_t);
seed_time('notes', 3, 'gpt-6-luna', $eff_t === $eff_n ? 'xhigh' : $eff_t); seed_time('notes', 3, 'gpt-6-luna', $eff_t === $eff_n ? 'xhigh' : $eff_t); seed_time('notes', 3, 'gpt-6-luna', $eff_t === $eff_n ? 'xhigh' : $eff_t);
check(cd_call('usual_times', $s) === ['typos' => null, 'notes' => null], 'usual: none until 3 checks with this part, model and effort (other parts\', models\' and efforts\' don\'t count)', json_encode(cd_call('usual_times', $s)));
seed_time('typos', 3, 'gpt-6-luna', $eff_t);
check(cd_call('usual_times', $s)['typos'] === ['typical' => 3.0, 'expect' => 3.5], 'usual: 3 checks → median and 75th percentile', json_encode(cd_call('usual_times', $s)));
$GLOBALS['wpdb']->insert('wp_ogm_eqa_costs', ['created_gmt' => gmdate('Y-m-d H:i:s'), 'provider' => 'openai', 'model' => 'gpt-6-luna', 'post_id' => 7, 'input_tokens' => 0, 'output_tokens' => 0, 'kind' => 'scan', 'effort' => $eff_t, 'outcome' => 'lost']);
check(cd_call('usual_times', $s)['typos'] === ['typical' => 3.0, 'expect' => 3.5], 'usual: a row with no time doesn\'t count');
update_option('ogm_eqa_db_version', '2');
check(cd_call('usual_times', $s) === ['typos' => null, 'notes' => null], 'usual: none before the table has its 2.9.0 columns');
update_option('ogm_eqa_db_version', '3');
bg_reset();
$live = [8, 13, 13, 17, 19, 20, 20, 23, 23, 24, 25, 26, 26, 26, 27, 28, 29, 36, 37, 47];
shuffle($live);
foreach ($live as $v) seed_time('notes', $v, 'gpt-6-luna', $eff_n);
check(cd_call('usual_times', $s)['notes'] === ['typical' => 24.5, 'expect' => 27.3], 'usual: 20 notes times → 24.5 s usually, the bar aiming at 27.3 s', json_encode(cd_call('usual_times', $s)));
update_option('ogm_eqa_settings', ['openai_model' => 'gpt-6-sol'] + get_option('ogm_eqa_settings'));
check(cd_call('usual_times', OGM_Editorial_QA::settings())['notes'] === null, 'usual: a new model starts from nothing');

// A site that never kept times (before 2.7.1) gets them from its request log
// when 2.9.0 moves it into the table (migrate_request_records()), as 2.7.2
// started them: each finished OpenAI job's wait from sending to collecting.
bg_reset();
$le = function ($part, $end, $oa, $took, $model = 'gpt-6-luna', $effort = 'low') { return ['t' => 1763000000, 'post' => 7, 'part' => $part, 'model' => $model, 'effort' => $effort, 'by' => 'administrator', 'uid' => 1, 'fp' => '', 'took' => $took, 'waited' => 1, 'oa' => $oa, 'tier' => '', 'in' => 1, 'out' => 1, 'think' => 0, 'end' => $end]; };
update_option('ogm_eqa_request_log', [
    $le('typos', 'completed', 3, 5),
    $le('notes', 'completed', 21, 23, 'gpt-6-luna', 'medium'),
    $le('typos', 'completed', null, 4),                        // no OpenAI time: a late pickup can't be told
    $le('typos', 'direct', null, 3),
    $le('notes', 'stopped', null, 180),
    $le('notes', 'completed', 18, 357, 'gpt-6-luna', 'medium'), // collected 5 min 39 s after OpenAI finished
    $le('typos', 'completed', 2, null),                        // no wait recorded
    $le('notes', 'completed', 19, 49, 'gpt-6-luna', 'medium'),  // 30 s past OpenAI's time: kept
    $le('notes', 'completed', 19, 50, 'gpt-6-luna', 'medium'),  // 31 s past: not
    $le('typos', 'completed', 4, 4),
]);
cd_call('migrate_request_records');
$tm = timings();
check($tm === ['typos' => [['m' => 'gpt-6-luna', 'e' => 'low', 's' => 5.0], ['m' => 'gpt-6-luna', 'e' => 'low', 's' => 4.0]], 'notes' => [['m' => 'gpt-6-luna', 'e' => 'medium', 's' => 23.0], ['m' => 'gpt-6-luna', 'e' => 'medium', 's' => 49.0]]]
    && get_option('ogm_eqa_request_log', 'gone') === 'gone' && count(rlog()) === 10,
    'times, from the log (2.9.0, as 2.7.2): each finished job\'s wait from sending to collecting, newest first; no OpenAI time, no wait, or collected over 30 s after OpenAI finished → left out', json_encode($tm));
update_option('ogm_eqa_request_log', [$le('typos', 'completed', 50, 50)]);
update_option('ogm_eqa_timings', ['typos' => [], 'notes' => []]);
cd_call('migrate_request_records');
check(timings() === $tm && count(rlog()) === 11, 'times: a site that kept times (even none) takes none from its log');

// A live site's last 50 requests (2.7.2): OpenAI took 2–3 s on each typo
// check, writers waited 2–5 s; 17 of 26 notes were collected minutes after
// OpenAI finished. 2.7.1 started the bar at 3 / 3 s for typos.
bg_reset();
$typos = [[5, 2], [2, 2], [5, 3], [5, 2], [2, 2], [4, 3], [3, 2], [5, 3], [5, 3], [5, 3], [4, 3], [4, 3], [3, 2], [5, 3], [5, 3], [5, 3], [4, 3], [4, 3], [5, 3], [2, 3], [5, 3], [3, 2], [2, 2], [2, 2]];
$notes = [[109, 21], [357, 18], [19, 19], [164, 21], [245, 26], [19, 19], [23, 20], [23, 21], [198, 25], [124, 21], [16, 15], [373, 15], [72, 24], [308, 17], [574, 19], [591, 24], [21, 18], [12, 12], [13, 11], [121, 24], [155, 18], [173, 18], [188, 18], [19, 16], [96, 18], [121, 29]];
$log = [];
foreach ($typos as $i => $p) {
    $log[] = $le('typos', 'completed', $p[1], $p[0], 'gpt-6-luna', $eff_t);
    if (isset($notes[$i])) $log[] = $le('notes', 'completed', $notes[$i][1], $notes[$i][0], 'gpt-6-luna', $eff_n);
}
foreach (array_slice($notes, count($typos)) as $p) $log[] = $le('notes', 'completed', $p[1], $p[0], 'gpt-6-luna', $eff_n);
update_option('ogm_eqa_request_log', array_slice($log, 0, 50));
cd_call('migrate_request_records');
$u = cd_call('usual_times', OGM_Editorial_QA::settings());
check($u === ['typos' => ['typical' => 4.5, 'expect' => 5.0], 'notes' => ['typical' => 19.0, 'expect' => 21.0]] && count(timings()['typos']) === 24 && count(timings()['notes']) === 9,
    'a live site\'s log (2.7.2): typos usually 4.5 s from the newest 20, the bar aiming at 5 s (not 3); notes 19 / 21 s from the 9 collected on time', json_encode([$u, count(timings()['typos']), count(timings()['notes'])]));

// The box: data-usual, data-since while a part runs, and both in replies.
bg_reset(); no_timings(); scan_post7();
foreach ([2, 4, 3] as $v) seed_time('typos', $v, 'gpt-6-luna', $eff_t);
cd_http_reply(200, queued());
cd_get_reply(200, running());
$c = click_part('typos', 7);
check(($c['start']['payload']['data']['state']['usual']['typos'] ?? null) === ['typical' => 3.0, 'expect' => 3.5], 'box: the start reply carries the usual times', json_encode($c['start']['payload']['data']['state']['usual'] ?? null));
age_job(7, '_ogm_eqa_scan_job', 12);
$GLOBALS['cd_meta'][7]['_ogm_eqa_typos_run']['t'] = microtime(true) - 12;
$ps = cd_call('part_state', 7, 'typos');
check($ps['pending'] === true && $ps['since'] === 12, 'box: a running part says how long it\'s been at it', json_encode($ps['since']));
$h = box_html(7);
check(strpos($h, 'data-usual="' . esc_attr(json_encode(['typos' => ['typical' => 3.0, 'expect' => 3.5], 'notes' => null])) . '"') !== false && strpos($h, 'data-pending="1" data-since="12"') !== false, 'box: data-usual on the box, data-since on the running section', $h);
cd_get_reply(200, oai_done($ISSUES));
$st = check_status(7)['payload']['data'];
check($st['typos']['pending'] === false && $st['typos']['since'] === null && isset($st['usual']['typos']['expect']) && strpos(box_html(7), 'data-since') === false, 'box: done → no since, no data-since', json_encode($st['typos']['since']));
// A direct run (no background job): its own start.
bg_reset(); scan_post7();
$GLOBALS['cd_meta'][7]['_ogm_eqa_typos_run'] = ['id' => str_repeat('c', 32), 'done' => false, 't' => microtime(true) - 7];
check(cd_call('part_elapsed', 7, 'typos') === 7, 'box: a direct run (no job) → seconds since its own start', cd_call('part_elapsed', 7, 'typos'));

/* ============================================================ uninstall === */
$u = file_get_contents(dirname(__DIR__, 2) . '/uninstall.php');
check(strpos($u, "delete_option('ogm_eqa_timings')") !== false, 'uninstall (2.7.1): the kept check times removed (2.9.0: left only where never moved)');
check(strpos($u, "'_ogm_eqa_notes_job'") !== false && strpos($u, "'_ogm_eqa_scan_job'") !== false && strpos($u, "'ogm_eqa_job_poll'") !== false && strpos($u, "'ogm_eqa_scan_poll'") !== false && strpos($u, "'fin_'") !== false && strpos($u, "'no_bg_'") !== false && strpos($u, "'typos_lock_'") !== false, 'uninstall: job meta, backstop events and job transients removed');
check(strpos($u, "delete_option('ogm_eqa_request_log')") !== false && strpos($u, "'run_'") !== false, 'uninstall (2.6.2): the request log and seen-running marks removed');

cd_done('background_test');
