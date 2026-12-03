<?php
/**
 * 2.9.0: one record of each AI request — a row of the cost table with what
 * it cost and how it went — instead of the table plus two options (the
 * request log, 2.6.2, and the check times, 2.7.1). The writer, billing once,
 * the Costs page's counts, the schema upgrade and moving the old options in.
 * Runs on a real (SQLite) table: cd_sql().
 * Run: php tests/unit/requests_test.php   (or bash tests/run.sh)
 */
require dirname(__DIR__) . '/bootstrap.php';

$GLOBALS['cd_gets'] = [];
function cd_get_reply($code, $body) { $GLOBALS['cd_gets'][] = ['code' => $code, 'body' => is_string($body) ? $body : json_encode($body)]; }
function wp_remote_get($url, $args = []) {
    $r = array_shift($GLOBALS['cd_gets']);
    return $r === null ? new WP_Error('http_request_failed', 'No scripted GET') : $r;
}
function selected($a, $b, $echo = true) { return ''; }
if (!function_exists('add_query_arg')) { function add_query_arg(...$a) { return is_string($a[1] ?? null) ? $a[1] : ''; } }
if (!function_exists('wp_die')) { function wp_die($m = '') { throw new Exception('wp_die: ' . $m); } }

const T = 'wp_ogm_eqa_costs';
const SCAN_HTML = '<p>Some text with a typo teh in it.</p>'; // too short for notes: a check runs typos only
const STORY = "<p>The council voted 5-2 on Tuesday to approve the parking ordinance, according to meeting minutes released Wednesday.</p>\n<p>The new fee starts in March and applies to every downtown meter, officials said at the meeting.</p>\n<p>“This is long overdue,” Mayor Jane Doe said, adding that revenue would go to street repairs.</p>";

function rq_reset($provider = 'openai', $level = 3, array $settings = []) {
    cd_reset();
    $GLOBALS['cd_gets'] = [];
    $GLOBALS['cd_filters']['ogm_eqa_background'] = function ($on) { return true; };
    $GLOBALS['cd_filters']['ogm_eqa_inline_wait'] = function ($w) { return 0; };
    if ($level !== null) cd_sql($level);
    update_option('ogm_eqa_version', OGM_EQA_VERSION);
    update_option('ogm_eqa_settings', $settings + ['provider' => $provider, 'openai_api_key' => 'k', 'openai_model' => 'gpt-6-luna',
        'anthropic_api_key' => 'ak', 'anthropic_model' => 'claude-haiku-5-5', 'notes_enabled' => 1, 'post_types' => ['post'], 'check_limit' => 0]);
    cd_add_post(['ID' => 7, 'post_title' => 'A headline', 'post_content' => SCAN_HTML, 'post_type' => 'post', 'post_status' => 'draft']);
    cd_add_post(['ID' => 42, 'post_title' => 'Council approves parking fee', 'post_content' => STORY, 'post_type' => 'post']);
}
function click_part($part, $post_id) {
    $s  = cd_ajax('ajax_check', ['nonce' => 'n', 'post_id' => $post_id]);
    $id = (string)($s['payload']['data']['check_id'] ?? '');
    return $id !== '' ? cd_ajax('ajax_check_' . $part, ['nonce' => 'n', 'post_id' => $post_id, 'check_id' => $id]) : null;
}
function check_status($post_id) { return cd_ajax('ajax_check_status', ['nonce' => 'n', 'post_id' => $post_id]); }
function queued($id = 'resp_1') { return ['id' => $id, 'object' => 'response', 'status' => 'queued', 'background' => true]; }
function oai_done($text, $id = 'resp_1', $in = 900, $out = 120) {
    return ['id' => $id, 'status' => 'completed', 'service_tier' => 'default', 'created_at' => time() - 3, 'completed_at' => time() - 1,
        'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $text]]]], 'usage' => ['input_tokens' => $in, 'output_tokens' => $out, 'output_tokens_details' => ['reasoning_tokens' => 40]]];
}
function anth_done($text, $in = 10, $out = 5) { return ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => $text]], 'usage' => ['input_tokens' => $in, 'output_tokens' => $out]]; }
$ISSUES = '{"issues":[{"type":"spelling","original":"teh","suggestion":"the","explanation":"Typo."}]}';
$NOTES  = '{"add":[],"notes":[]}';
function age_job($post_id, $key, $secs) { $j = $GLOBALS['cd_meta'][$post_id][$key]; $j['started'] = time() - $secs; $GLOBALS['cd_meta'][$post_id][$key] = $j; }
function rows() { return cd_rows(); }
function cols() { return array_map(function ($r) { return $r['name']; }, $GLOBALS['wpdb']->pdo->query('PRAGMA table_info(' . T . ')')->fetchAll(PDO::FETCH_ASSOC)); }
function micros($m, $in, $out) { return cd_call('cost_micros', $m, $in, $out); }
function row_at($t, array $r) {
    $GLOBALS['wpdb']->insert(T, $r + ['created_gmt' => gmdate('Y-m-d H:i:s', $t), 'provider' => 'openai', 'model' => 'gpt-6-luna', 'post_id' => 42,
        'input_tokens' => 900, 'output_tokens' => 120, 'cost_micros' => 150, 'kind' => 'scan']);
    return $GLOBALS['wpdb']->insert_id;
}
function costs_page() { ob_start(); OGM_Editorial_QA::render_costs_page(); return ob_get_clean(); }
function stat_of($h, $label) { return preg_match('~<div class="k">' . preg_quote($label, '~') . '</div><div class="v">([^<]*)</div>~', $h, $m) ? $m[1] : null; }

/* =============================================== one row per request === */
// An OpenAI background typo check: one row, billed once, with how it went.
rq_reset();
cd_http_reply(200, queued());
cd_get_reply(200, ['id' => 'resp_1', 'status' => 'in_progress']);
click_part('typos', 7);
check(rows() === [], 'a running job has no row yet');
$GLOBALS['cd_meta'][7]['_ogm_eqa_typos_run']['t'] = microtime(true) - 4.2;
cd_get_reply(200, oai_done($ISSUES));
check_status(7);
$r = rows();
check(count($r) === 1 && count($GLOBALS['wpdb']->inserts) === 1, 'a finished job: exactly one row (2.8.0 wrote the ledger row and a log entry)', json_encode($r));
$r = $r[0];
check($r['provider'] === 'openai' && $r['model'] === 'gpt-6-luna' && $r['kind'] === 'scan' && (int)$r['post_id'] === 7 && (int)$r['input_tokens'] === 900 && (int)$r['output_tokens'] === 120
    && (int)$r['cost_micros'] === micros('gpt-6-luna', 900, 120) && (int)$GLOBALS['cd_meta'][7]['_ogm_eqa_cost_micros'] === (int)$r['cost_micros'],
    'the row: cost as before, and the post\'s cost the same', json_encode($r));
check($r['outcome'] === 'completed' && $r['effort'] === 'low' && $r['started_by'] === 'administrator' && (int)$r['user_id'] === 1 && preg_match('/^[0-9a-f]{12}$/', $r['fp'])
    && $r['tier'] === 'default' && (int)$r['think_tokens'] === 40 && (int)$r['ai_secs'] === 2 && $r['took_secs'] !== null && abs((float)$r['wait_secs'] - 4.2) < 0.3,
    'the row: how it went — result, effort, who, fingerprint, tier, thinking, OpenAI\'s time and the writer\'s wait', json_encode($r));

// A notes job: its own kind, the notes effort.
rq_reset();
cd_http_reply(200, queued('resp_n'));
cd_get_reply(200, ['id' => 'resp_n', 'status' => 'in_progress']);
click_part('notes', 42);
cd_get_reply(200, oai_done($NOTES, 'resp_n', 1500, 400));
check_status(42);
$r = rows();
check(count($r) === 1 && $r[0]['kind'] === 'notes' && $r[0]['effort'] === 'medium' && $r[0]['outcome'] === 'completed' && (int)$r[0]['cost_micros'] === micros('gpt-6-luna', 1500, 400) && $r[0]['wait_secs'] !== null,
    'a notes job: one row, kind notes, Medium effort', json_encode($r));

// Never started: cancelled (no cost) and sent directly (billed) — two requests, two rows, billed once.
rq_reset();
cd_http_reply(200, queued());
cd_get_reply(200, queued());
click_part('typos', 7);
age_job(7, '_ogm_eqa_scan_job', 31);
cd_get_reply(200, queued());
cd_http_reply(200, ['id' => 'resp_1', 'status' => 'cancelled', 'usage' => null]);
cd_http_reply(200, oai_done($ISSUES, 'resp_d', 950, 130));
check_status(7);
$r = rows();
check(count($r) === 2 && $r[0]['outcome'] === 'resent' && (int)$r[0]['cost_micros'] === 0 && $r[0]['wait_secs'] === null
    && $r[1]['outcome'] === 'direct' && (int)$r[1]['cost_micros'] === micros('gpt-6-luna', 950, 130) && $r[1]['think_tokens'] === null && $r[1]['wait_secs'] !== null && $r[0]['fp'] === $r[1]['fp'],
    'sent again: a zero row for the cancelled job, the direct request billed once, the same fingerprint', json_encode($r));
check(array_sum(array_column($r, 'cost_micros')) === micros('gpt-6-luna', 950, 130), 'sent again: the month\'s spend counts the direct request only');

// Anthropic (direct only): its row, with a time and a fingerprint (2.8.0 logged none).
rq_reset('anthropic');
cd_http_reply(200, anth_done('{"issues":[]}', 300, 50));
click_part('typos', 7);
$r = rows();
check(count($r) === 1 && $r[0]['provider'] === 'anthropic' && $r[0]['model'] === 'claude-haiku-5-5' && $r[0]['outcome'] === 'direct' && (int)$r[0]['cost_micros'] === micros('claude-haiku-5-5', 300, 50)
    && preg_match('/^[0-9a-f]{12}$/', $r[0]['fp']) && $r[0]['wait_secs'] !== null && (float)$r[0]['wait_secs'] < 5 && $r[0]['started_by'] === 'administrator',
    'Anthropic typo check: one row — cost, result, fingerprint, time', json_encode($r));

// A failed direct request: a zero row, no time; one the provider billed (cut off): its cost.
rq_reset('anthropic');
cd_http_reply(500, '{"type":"error","error":{"type":"api_error","message":"Internal"}}');
click_part('typos', 7);
$r = rows();
check(count($r) === 1 && $r[0]['outcome'] === 'direct_error' && (int)$r[0]['input_tokens'] === 0 && (int)$r[0]['cost_micros'] === 0 && $r[0]['wait_secs'] === null, 'a failed direct request: a zero row, no time', json_encode($r));
rq_reset('anthropic');
cd_http_reply(200, ['stop_reason' => 'max_tokens', 'content' => [['type' => 'text', 'text' => '{"issues":[{"type"']], 'usage' => ['input_tokens' => 800, 'output_tokens' => 2800]]);
click_part('typos', 7);
$r = rows();
check(count($r) === 1 && $r[0]['outcome'] === 'direct_error' && (int)$r[0]['output_tokens'] === 2800 && (int)$r[0]['cost_micros'] === micros('claude-haiku-5-5', 800, 2800), 'a cut-off direct reply: its row carries what the provider billed', json_encode($r));

/* =============================== the columns a table can take (levels) === */
// Before the upgrade could add 2.9.0's columns, a request still records its
// cost — with only the columns already verified (a write naming a missing
// column would fail and lose the cost the budget depends on).
foreach ([2 => 8, 1 => 7] as $level => $n) {
    rq_reset('anthropic', $level);
    set_transient('ogm_eqa_db_retry', 1, 3600); // the upgrade failed within the hour
    cd_http_reply(200, anth_done('{"issues":[]}', 300, 50));
    click_part('typos', 7);
    $r = rows();
    check(count($r) === 1 && count($GLOBALS['wpdb']->inserts[0]['data']) === $n && (int)$r[0]['cost_micros'] === micros('claude-haiku-5-5', 300, 50) && ($level < 2 || $r[0]['kind'] === 'scan'),
        "schema $level: the row written with its $n columns, cost kept", json_encode($r));
}

/* ======================================= the Costs page's counts (2.9.0) === */
// Every request has a row now; the checks counted are the billed ones.
rq_reset();
$now = time();
row_at($now, ['outcome' => 'completed', 'cost_micros' => 200]);
row_at($now, ['outcome' => 'direct', 'cost_micros' => 300]);
row_at($now, ['outcome' => 'resent', 'input_tokens' => 0, 'output_tokens' => 0, 'cost_micros' => 0]);
row_at($now, ['outcome' => 'lost', 'input_tokens' => 0, 'output_tokens' => 0, 'cost_micros' => 0]);
row_at($now, ['kind' => 'notes', 'outcome' => 'completed', 'input_tokens' => 1500, 'output_tokens' => 400, 'cost_micros' => 1000]);
row_at($now, ['kind' => 'notes', 'outcome' => 'direct_error', 'input_tokens' => 0, 'output_tokens' => 0, 'cost_micros' => 0]);
row_at($now, ['cost_micros' => 100]); // from before 2.9.0: no outcome
$h = costs_page();
check(stat_of($h, 'Typo checks (30d)') === '3' && stat_of($h, 'Avg / typo check') === '$0.000200' && stat_of($h, 'Editor’s Notes (30d)') === '1', 'Costs: typo checks and notes counted only where tokens were used; the average over those', json_encode([stat_of($h, 'Typo checks (30d)'), stat_of($h, 'Avg / typo check'), stat_of($h, 'Editor’s Notes (30d)')]));
check(stat_of($h, 'Month to date') === '$0.0016', 'Costs: the spend is every row\'s cost (zero rows add nothing)', (string)stat_of($h, 'Month to date'));
check(strpos($h, '>Sent again: never started<') !== false && strpos($h, '>Lost<') !== false && strpos($h, '>Failed (sent directly)<') !== false, 'Costs: the zero rows listed as recent requests');
check(strpos($h, '<td>Typos & grammar</td><td class="r">3</td><td class="r">2,700</td><td class="r">360</td><td class="r">$0.000600</td>') !== false
    && strpos($h, '<td>Editor’s Notes</td><td class="r">1</td><td class="r">1,500</td><td class="r">400</td><td class="r">$0.0010</td>') !== false, 'Costs: by model, the billed requests counted (3 typo checks, 1 notes)', substr($h, strpos($h, 'By model'), 900));

/* ================================================ moving the old records in === */
// A 2.8.0 site: the table at schema 2 (cost only), the log and the times in options.
function old_site() {
    rq_reset('openai', 2);
    $t0 = 1763000000;
    $ids = [
        'r1' => row_at($t0, []),                                                  // a typo job
        'r2' => row_at($t0 + 5, ['kind' => 'notes', 'input_tokens' => 1500, 'output_tokens' => 400, 'cost_micros' => 900]),
        'r3' => row_at($t0 + 600, []),                                            // the same tokens, ten minutes later
        'r4' => row_at($t0 + 30, []),                                             // the same tokens again, 30 s after r1
        'r5' => row_at($t0 + 900, ['post_id' => 9, 'model' => 'gpt-6-sol']),        // no log entry (a direct Anthropic-era… or pruned entry)
    ];
    $e = function ($t, $over = []) { return $over + ['t' => $t, 'post' => 42, 'part' => 'typos', 'model' => 'gpt-6-luna', 'effort' => 'low', 'by' => 'editor', 'uid' => 5, 'fp' => 'abcdef012345',
        'took' => 6, 'waited' => 1, 'oa' => 4, 'tier' => 'default', 'in' => 900, 'out' => 120, 'think' => 30, 'end' => 'completed']; };
    update_option('ogm_eqa_request_log', [ // newest first, as 2.8.0 kept it
        'junk',
        $e(0),                                                         // no time: skipped
        $e($t0 + 2000),                                                // tokens, but no row within 2 minutes
        $e($t0 + 700, ['in' => 0, 'out' => 0, 'end' => 'lost', 'think' => null, 'oa' => null]),
        $e($t0 + 601, ['effort' => 'xhigh', 'fp' => '333333333333']),
        $e($t0 + 31, ['fp' => '444444444444']),
        $e($t0 + 3, ['in' => 0, 'out' => 0, 'end' => 'unstarted', 'think' => null, 'oa' => null, 'fp' => '555555555555']),
        $e($t0 + 6, ['part' => 'notes', 'effort' => 'medium', 'in' => 1500, 'out' => 400, 'fp' => '222222222222', 'took' => 25, 'oa' => 21]),
        $e($t0 + 1, ['fp' => '111111111111']),
    ]);
    update_option('ogm_eqa_timings', [
        'typos' => [['m' => 'gpt-6-luna', 'e' => 'low', 's' => 5.5], ['m' => 'gpt-6-luna', 'e' => 'low', 's' => 4.0], ['m' => 'gpt-6-luna', 'e' => 'low', 's' => 9999], ['m' => 'gpt-other', 'e' => 'low', 's' => 3.0], 'junk'],
        'notes' => [['m' => 'gpt-6-luna', 'e' => 'medium', 's' => 21.3]],
    ]);
    return $ids;
}
function by_id() { $o = []; foreach (cd_rows() as $r) $o[(int)$r['id']] = $r; return $o; }

$ids = old_site();
OGM_Editorial_QA::maybe_upgrade();
check(get_option('ogm_eqa_db_version') === '3' && !array_diff(array_keys((new ReflectionClass('OGM_Editorial_QA'))->getConstant('LEDGER_COLUMNS')), cols()), 'upgrade: the columns added, schema 3 recorded', json_encode(cols()));
check(get_option('ogm_eqa_request_log', 'gone') === 'gone' && get_option('ogm_eqa_timings', 'gone') === 'gone' && get_transient('ogm_eqa_db_migrating') === false, 'upgrade: both options deleted, the lock released');
$b = by_id();
check($b[$ids['r1']]['fp'] === '111111111111' && $b[$ids['r4']]['fp'] === '444444444444' && $b[$ids['r3']]['fp'] === '333333333333' && $b[$ids['r2']]['fp'] === '222222222222',
    'upgrade: each entry joined to its own request\'s row (same post, part, model and tokens within 2 minutes; two alike → two rows)', json_encode(array_column($b, 'fp', 'id')));
check($b[$ids['r1']]['outcome'] === 'completed' && $b[$ids['r1']]['started_by'] === 'editor' && (int)$b[$ids['r1']]['user_id'] === 5 && (int)$b[$ids['r1']]['took_secs'] === 6 && (int)$b[$ids['r1']]['queued_secs'] === 1
    && (int)$b[$ids['r1']]['ai_secs'] === 4 && (int)$b[$ids['r1']]['think_tokens'] === 30 && $b[$ids['r1']]['tier'] === 'default' && (int)$b[$ids['r1']]['cost_micros'] === 150 && (int)$b[$ids['r1']]['input_tokens'] === 900,
    'upgrade: the joined row gains how it went, its cost and tokens untouched', json_encode($b[$ids['r1']]));
check($b[$ids['r5']]['outcome'] === '' && $b[$ids['r5']]['fp'] === '', 'upgrade: a row with no entry stays as it was');
$new = array_values(array_filter($b, function ($r) use ($ids) { return !in_array((int)$r['id'], $ids, true); }));
$new = array_values(array_filter($new, function ($r) { return $r['fp'] !== '555555555555'; }));
check(count($new) === 2 && $new[1]['outcome'] === 'completed' && (int)$new[1]['input_tokens'] === 0 && (int)$new[1]['cost_micros'] === 0 && $new[1]['created_gmt'] === gmdate('Y-m-d H:i:s', 1763002000)
    && $new[0]['outcome'] === 'lost' && (int)$new[0]['cost_micros'] === 0 && $new[0]['provider'] === 'openai' && $new[0]['created_gmt'] === gmdate('Y-m-d H:i:s', 1763000700),
    'upgrade: an entry with no row (or no tokens) becomes a row of its own with no cost, at its own time; junk and undated entries skipped', json_encode($new));
// Times: newest billed row of the part and model with none, and no other effort.
check((float)$b[$ids['r4']]['wait_secs'] === 5.5 && (float)$b[$ids['r1']]['wait_secs'] === 4.0 && $b[$ids['r3']]['wait_secs'] === null && $b[$ids['r5']]['wait_secs'] === null,
    'upgrade: the typo times go to the newest typo rows of that model, skipping one at another effort (xhigh); 9999 s and another model\'s with no row dropped', json_encode(array_column($b, 'wait_secs', 'id')));
check((float)$b[$ids['r2']]['wait_secs'] === 21.3 && $b[$ids['r2']]['effort'] === 'medium', 'upgrade: the notes time to the notes row');
check(array_sum(array_column(cd_rows(), 'cost_micros')) === 150 * 4 + 900, 'upgrade: the spend unchanged');
$s = OGM_Editorial_QA::settings();
foreach ([7.0] as $v) row_at(time(), ['outcome' => 'completed', 'effort' => 'low', 'wait_secs' => $v]);
check(cd_call('usual_times', $s)['typos'] === ['typical' => 5.5, 'expect' => 6.3], 'upgrade: the moved times give the usual time', json_encode(cd_call('usual_times', $s)));
$before = cd_rows();
OGM_Editorial_QA::maybe_upgrade();
cd_call('migrate_request_records');
check(cd_rows() === $before && $GLOBALS['cd_dbdelta_calls'] === 1, 'upgrade: once — schema 3 recorded, nothing left to move');

// The rows a recent-requests list shows, newest first.
ob_start(); cd_call('render_request_log'); $h = ob_get_clean();
check(substr_count($h, '<tr>') === 9 && strpos($h, '111111111111') !== false && strpos($h, '>Lost<') !== false, 'upgrade: the Costs page lists the 8 requests that say how they went (the moved ones and a new one)', (string)substr_count($h, '<tr>'));
$pos = function ($x) use ($h) { return strpos($h, $x); };
check($pos('333333333333') < $pos('444444444444') && $pos('444444444444') < $pos('555555555555') && $pos('555555555555') < $pos('111111111111'),
    'upgrade: listed newest first by time — an entry moved in as a row of its own (never started, t+3) in its place, not first', json_encode([$pos('333333333333'), $pos('444444444444'), $pos('555555555555'), $pos('111111111111')]));

// Another request is moving them: this one leaves it (nothing twice).
old_site();
set_transient('ogm_eqa_db_migrating', 'other', 300);
OGM_Editorial_QA::maybe_upgrade();
check(get_option('ogm_eqa_db_version') === '2' && is_array(get_option('ogm_eqa_request_log')) && !array_filter(cd_rows(), function ($r) { return ($r['outcome'] ?? '') !== ''; }), 'upgrade: while another request holds the lock, nothing moved and schema 3 not yet recorded');
delete_transient('ogm_eqa_db_migrating');
OGM_Editorial_QA::maybe_upgrade();
check(get_option('ogm_eqa_db_version') === '3' && get_option('ogm_eqa_request_log', 'gone') === 'gone', 'upgrade: …and the next request does it');

// The columns couldn't be added: the options stay, the cost is still recorded,
// and it tries again within the hour.
old_site();
$GLOBALS['cd_dbdelta_off'] = true;
OGM_Editorial_QA::maybe_upgrade();
check(get_option('ogm_eqa_db_version') === '2' && get_transient('ogm_eqa_db_retry') && is_array(get_option('ogm_eqa_request_log')) && is_array(get_option('ogm_eqa_timings')), 'upgrade refused: schema 2 kept, the options kept, a retry set');
OGM_Editorial_QA::maybe_upgrade();
check($GLOBALS['cd_dbdelta_calls'] === 1, 'upgrade refused: not tried again on every request');
check(cd_call('usual_times', OGM_Editorial_QA::settings()) === ['typos' => null, 'notes' => null], 'upgrade refused: no usual time asked of the table');
delete_transient('ogm_eqa_db_retry');
$GLOBALS['cd_dbdelta_off'] = false;
OGM_Editorial_QA::maybe_upgrade();
check(get_option('ogm_eqa_db_version') === '3' && get_option('ogm_eqa_timings', 'gone') === 'gone', 'upgrade refused, then allowed: done an hour later');

// Schema 1 (before 1.16.0) straight to 3; and a schema-1 table that can't change stays 1.
rq_reset('openai', 1);
$GLOBALS['wpdb']->insert(T, ['created_gmt' => gmdate('Y-m-d H:i:s'), 'provider' => 'openai', 'model' => 'gpt-6-luna', 'post_id' => 7, 'input_tokens' => 900, 'output_tokens' => 120, 'cost_micros' => 150]);
$GLOBALS['cd_dbdelta_off'] = true;
OGM_Editorial_QA::maybe_upgrade();
check(get_option('ogm_eqa_db_version') === '1', 'schema 1, refused: still 1 (kind not there)');
delete_transient('ogm_eqa_db_retry');
$GLOBALS['cd_dbdelta_off'] = false;
OGM_Editorial_QA::maybe_upgrade();
check(get_option('ogm_eqa_db_version') === '3' && cd_rows()[0]['kind'] === 'scan', 'schema 1 → 3 in one go; the old row is a typo check');

// A fresh install: the table made, schema 3, a request recorded.
rq_reset('anthropic', null);
$GLOBALS['wpdb']->pdo = new PDO('sqlite::memory:');
$GLOBALS['wpdb']->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$GLOBALS['wpdb']->pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
OGM_Editorial_QA::maybe_upgrade();
cd_http_reply(200, anth_done('{"issues":[]}', 300, 50));
click_part('typos', 7);
check(get_option('ogm_eqa_db_version') === '3' && count(cd_rows()) === 1 && cd_rows()[0]['outcome'] === 'direct', 'fresh install: the table made at schema 3; a check recorded', json_encode(cd_rows()));

// Damaged options: nothing moved, both deleted.
rq_reset('openai', 3);
update_option('ogm_eqa_request_log', 'junk');
update_option('ogm_eqa_timings', 'junk');
cd_call('migrate_request_records');
check(cd_rows() === [] && get_option('ogm_eqa_request_log', 'gone') === 'gone' && get_option('ogm_eqa_timings', 'gone') === 'gone', 'damaged options: nothing moved, both deleted');

// An entry never joins a row that already says how it went (a 2.9.0 row).
rq_reset('openai', 3);
$id = row_at(1763000000, ['outcome' => 'direct', 'fp' => 'aaaaaaaaaaaa']);
update_option('ogm_eqa_request_log', [['t' => 1763000001, 'post' => 42, 'part' => 'typos', 'model' => 'gpt-6-luna', 'in' => 900, 'out' => 120, 'end' => 'completed', 'fp' => 'bbbbbbbbbbbb']]);
cd_call('migrate_request_records');
$r = cd_rows();
check(count($r) === 2 && $r[0]['fp'] === 'aaaaaaaaaaaa' && $r[1]['fp'] === 'bbbbbbbbbbbb' && (int)$r[1]['cost_micros'] === 0, 'an entry never overwrites a row that already has one', json_encode($r));

/* ==================================== what's no longer in the plugin === */
$src = file_get_contents(dirname(__DIR__, 2) . '/copydesk.php');
foreach (['function note_timing', 'function append_request_log', 'function log_request', 'function log_direct', 'function record_cost', 'function timings(', 'function is_legacy_install', 'function ledger_has_kind',
          'const NOTES_MAX', 'const WORDING_MAX_CHARS', 'const WORDING_MAX_BLANKS', 'const WORDING_NO_TYPES', 'LEGACY_SCAN_HOOK', 'LEGACY_POLL_HOOK'] as $gone) {
    check(preg_match('/' . preg_quote($gone, '/') . '\b/', $src) === 0, "removed: $gone");
}
check(preg_match_all("/update_option\\(self::OLD_(REQUEST_LOG|TIMINGS)/", $src) === 0 && strpos($src, "'ogm_eqa_request_log'") !== false, 'the old options are only read (and deleted) by the move');

cd_done('requests_test');
