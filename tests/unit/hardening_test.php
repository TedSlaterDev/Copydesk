<?php
/**
 * 1.16.0 pre-release review fixes, carried into 2.0.0: upgrade keeps a
 * never-saved site's model, stale model lists from older versions are
 * ignored, unknown GPT-6.x minors don't get `none`, typo-check truncation
 * advice, part locks sized to the request and owned by the check id,
 * fast-only notes retries, and link markers in the notes input.
 * Run: php tests/unit/hardening_test.php   (or bash tests/run.sh)
 */
require dirname(__DIR__) . '/bootstrap.php';

function selected($a, $b, $echo = true) { $r = ((string)$a === (string)$b) ? " selected='selected'" : ''; if ($echo) echo $r; return $r; }
$GLOBALS['cd_get'] = null;
function wp_remote_get($url, $args = []) { return $GLOBALS['cd_get']; }

function body_of($i = 0) { return json_decode($GLOBALS['cd_http_log'][$i]['args']['body'], true); }
function oai_typos_ok() { return ['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"issues":[]}']]]], 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]]; }
function oai_truncated() { return ['status' => 'incomplete', 'incomplete_details' => ['reason' => 'max_output_tokens'], 'output' => [], 'usage' => ['input_tokens' => 900, 'output_tokens' => 25000]]; }
function ant_truncated() { return ['stop_reason' => 'max_tokens', 'content' => [], 'usage' => ['input_tokens' => 900, 'output_tokens' => 33000]]; }
function scan_post() { return cd_add_post(['ID' => 7, 'post_title' => 'A headline', 'post_content' => '<p>Some text with a typo teh.</p>', 'post_type' => 'post', 'post_status' => 'future']); }
function scan_settings(array $over = []) {
    update_option('ogm_eqa_settings', $over + ['provider' => 'openai', 'openai_api_key' => 'k', 'openai_model' => 'gpt-6-luna', 'anthropic_api_key' => 'k', 'anthropic_model' => 'claude-haiku-5-5', 'post_types' => ['post']]);
}
// One typo check of post 7, as a part request runs it (the run-once and
// limit rules are check_test.php's).
function scan() { cd_call('run_typos', 7, 0, '', 0); }
function click($post_id, $part) {
    $s  = cd_ajax('ajax_check', ['nonce' => 'n', 'post_id' => $post_id]);
    $id = (string)($s['payload']['data']['check_id'] ?? '');
    return ['id' => $id, 'r' => cd_ajax('ajax_check_' . $part, ['nonce' => 'n', 'post_id' => $post_id, 'check_id' => $id])];
}
$NO_NONE  = ['low', 'medium', 'high', 'xhigh', 'max'];
$FULL_OAI = ['none', 'low', 'medium', 'high', 'xhigh', 'max'];

/* ---------------------------------------- unknown GPT-6.x minors: no none --- */
cd_reset();
foreach (['gpt-6.1-luna', 'gpt-6.2-terra', 'gpt-6.2-luna', 'gpt-6.5-sol', 'gpt-6.1-sol', 'gpt-6-astra', 'gpt-6-nova'] as $m) {
    check(cd_call('effort_levels', 'openai', $m) === $NO_NONE, "levels: $m starts at low", json_encode(cd_call('effort_levels', 'openai', $m)));
}
foreach (['gpt-6-luna', 'gpt-6-sol', 'gpt-6-terra', 'gpt-6.1-terra', 'gpt-6-luna-2026-10-01', 'gpt-6.1-terra-2026-11-01'] as $m) {
    check(cd_call('effort_levels', 'openai', $m) === $FULL_OAI, "levels: $m keeps none", json_encode(cd_call('effort_levels', 'openai', $m)));
}
$out = cd_call('sanitize_settings', ['provider' => 'openai', 'openai_model' => 'gpt-6.2-terra', 'openai_effort' => 'none']);
check($out['openai_effort'] === 'low', 'save: None on an unknown 6.x minor is stored as Low');
check(cd_call('resolve_effort', 'openai', 'gpt-6.2-luna', 'minimal', 'scan') === 'low', 'resolve: Minimal on an unknown 6.x minor → Low, never none');

/* ------------------------------------ upgrade keeps never-saved site's model --- */
cd_reset();
check(cd_call('settings')['openai_model'] === 'gpt-6-luna', 'fresh install: recommended OpenAI model');
check(cd_call('settings')['anthropic_model'] === 'claude-haiku-5-5', 'fresh install: recommended Anthropic model');

// A 1.15 site that never saved Settings ran on 1.15's built-in models. From
// 2.9.0 the first upgrade writes them into its settings (fold_old_settings());
// settings() itself no longer guesses.
cd_reset();
update_option('ogm_eqa_db_version', '1'); // a 1.15 site, ledger not yet upgraded
check(cd_call('settings')['openai_model'] === 'gpt-6-luna', '2.9.0: settings() alone no longer guesses old models');
set_transient('ogm_eqa_db_retry', 1, 3600); // stop before dbDelta (not under test here)
cd_call('maybe_upgrade');
check(cd_call('settings')['openai_model'] === 'gpt-4o-mini' && cd_call('settings')['anthropic_model'] === 'claude-haiku-4-5', 'pre-1.16 never-saved site: keeps the old built-in models (now saved)');
update_option('ogm_eqa_db_version', '2');
check(cd_call('settings')['openai_model'] === 'gpt-4o-mini' && get_option('ogm_eqa_legacy_defaults') === false, 'after the schema upgrade: still the old model; no marker left');

cd_reset();
update_option('ogm_eqa_db_version', '1');
update_option('ogm_eqa_settings', ['openai_model' => 'gpt-5.4-mini']);
set_transient('ogm_eqa_db_retry', 1, 3600);
cd_call('maybe_upgrade');
check(cd_call('settings')['openai_model'] === 'gpt-5.4-mini' && cd_call('settings')['anthropic_model'] === 'claude-haiku-4-5', 'pre-1.16 site: a saved model wins; only the missing one falls back');

cd_reset();
update_option('ogm_eqa_db_version', '1');
update_option('ogm_eqa_settings', ['openai_model' => 'gpt-4.1-mini', 'anthropic_model' => 'claude-sonnet-4-5']);
set_transient('ogm_eqa_db_retry', 1, 3600);
cd_call('maybe_upgrade');
check(get_option('ogm_eqa_settings') === ['openai_model' => 'gpt-4.1-mini', 'anthropic_model' => 'claude-sonnet-4-5'], 'maybe_upgrade: nothing written when both models were saved');

// The never-saved legacy site's typo check goes to the old model, as in 1.15.
cd_reset();
define('OGM_EQA_OPENAI_API_KEY', 'from-wp-config');
update_option('ogm_eqa_db_version', '1');
set_transient('ogm_eqa_db_retry', 1, 3600);
cd_call('maybe_upgrade');
scan_post();
cd_http_reply(200, oai_typos_ok());
scan();
$b = body_of();
check(($b['model'] ?? '') === 'gpt-4o-mini' && !isset($b['reasoning']) && array_key_exists('temperature', $b), 'legacy site: gpt-4o-mini, sampling model request', json_encode([$b['model'] ?? null, $b['reasoning'] ?? null]));

/* --------------------------------- model lists from older versions ignored --- */
cd_reset();
update_option('ogm_eqa_settings', ['provider' => 'openai', 'openai_model' => 'gpt-5.4-mini']);
$old = ['o3', 'o3-pro', 'gpt-5', 'gpt-5-chat-latest', 'gpt-5-codex', 'gpt-5-mini', 'gpt-5-nano', 'gpt-5-pro', 'gpt-5.1', 'gpt-5.1-codex', 'gpt-5.2', 'gpt-5.2-pro'];
update_option('ogm_eqa_models', ['openai' => ['ids' => $old, 'updated' => time() - 30 * 86400]]); // 1.15 shape: no 'v'
$choices = cd_call('get_model_choices', 'openai');
check(in_array('gpt-6-luna', $choices, true) && !in_array('o3-pro', $choices, true) && !in_array('gpt-5-codex', $choices, true), 'old cache: seed list shown instead (recommended present, -pro/codex gone)', json_encode($choices));
check($choices[0] === 'gpt-5.4-mini' || in_array('gpt-5.4-mini', $choices, true), 'old cache: saved model still selectable');
ob_start(); cd_call('render_provider_section', cd_call('settings'), 'openai'); $html = ob_get_clean();
check(strpos($html, '>gpt-6-luna — recommended<') !== false, 'old cache: recommended option tagged');
check(strpos($html, 'Showing a default list') !== false && strpos($html, 'refreshed') === false, 'old cache: page says it shows the default list');

update_option('ogm_eqa_models', ['openai' => ['ids' => ['gpt-6-sol', 'gpt-6-luna'], 'updated' => time(), 'v' => 2]]);
check(array_slice(cd_call('get_model_choices', 'openai'), -2) === ['gpt-6-sol', 'gpt-6-luna'], 'current cache: used as fetched');

$GLOBALS['cd_get'] = ['code' => 200, 'body' => json_encode(['data' => [['id' => 'gpt-6-luna'], ['id' => 'gpt-6-sol'], ['id' => 'gpt-5.2-pro']]])];
update_option('ogm_eqa_settings', ['provider' => 'openai', 'openai_api_key' => 'k']);
update_option('ogm_eqa_models', []);
$r = cd_ajax('ajax_refresh_models', ['nonce' => 'n', 'provider' => 'openai']);
$cache = get_option('ogm_eqa_models');
check(!empty($r['payload']['success']) && ($cache['openai']['v'] ?? null) === 2 && !in_array('gpt-5.2-pro', $cache['openai']['ids'], true), 'refresh: stores the cache version', json_encode($r['payload']));

/* -------------------------------------------- typo-check truncation advice --- */
cd_reset();
scan_settings(['openai_effort' => 'xhigh']); // Effort is for notes: typo checks stay at Auto (Low)
scan_post();
cd_http_reply(200, oai_truncated());
scan();
$err = (string)get_post_meta(7, '_ogm_eqa_error', true);
check(body_of()['reasoning']['effort'] === 'low', 'typo check at Auto (Low) whatever Effort says', json_encode(body_of()['reasoning'] ?? null));
check(strpos($err, 'reasoning used up') !== false && strpos($err, 'different model') !== false && strpos($err, 'Max output tokens') === false && strpos($err, 'Effort') === false, 'openai truncation with reasoning: advice is about the model, not Effort', $err);
check(count($GLOBALS['wpdb']->inserts) === 1, 'truncated check still billed to the ledger');
check(get_post_meta(7, '_ogm_eqa_typos_sig', true) === '', 'truncated check: no reuse signature (the next click sends it again)');

cd_http_reply(200, oai_typos_ok());
scan();
check(count($GLOBALS['cd_http_log']) === 2 && get_post_meta(7, '_ogm_eqa_error', true) === '' && strlen((string)get_post_meta(7, '_ogm_eqa_typos_sig', true)) === 64, 'a good check clears the error and stores the signature');

cd_reset();
scan_settings(['openai_model' => 'gpt-4o-mini']);
scan_post();
cd_http_reply(200, oai_truncated());
scan();
$err = (string)get_post_meta(7, '_ogm_eqa_error', true);
check(strpos($err, 'Raise "Max output tokens"') !== false, 'truncation without reasoning: raise Max output tokens', $err);

cd_reset();
scan_settings(['provider' => 'anthropic', 'anthropic_effort' => 'max']);
scan_post();
cd_http_reply(200, ant_truncated());
scan();
$err = (string)get_post_meta(7, '_ogm_eqa_error', true);
check(strpos($err, 'reasoning used up') !== false && strpos($err, 'Max effort') === false, 'anthropic truncation: Max effort isn\'t used for typos, so it isn\'t blamed', $err);

update_post_meta(7, '_ogm_eqa_typos_sig', 'sig');
$p = scan_post(); $p->post_password = 'secret';
scan();
check(get_post_meta(7, '_ogm_eqa_typos_sig', true) === '' && get_post_meta(7, '_ogm_eqa_error', true) === '', 'password-protected: signature cleared with the rest');

/* -------------------------------------------------- request wall time --- */
$wt = function ($e, $job) { return cd_call('request_wall_time', cd_call('effort_request_options', $e, $job)); };
check($wt('max', 'notes') === 186 && $wt('', 'notes') === 106 && $wt('high', 'notes') === 136, 'wall time: notes = fast retry window + one full attempt + 1 s', json_encode([$wt('max', 'notes'), $wt('', 'notes'), $wt('high', 'notes')]));
check($wt('max', 'scan') === 361 && $wt('', 'scan') === 138 && $wt('low', 'scan') === 138, 'wall time: typo checks = every attempt + backoff', json_encode([$wt('max', 'scan'), $wt('', 'scan')]));
check($wt('max', 'notes') + 30 < 240 && $wt('max', 'notes') < 210, 'notes at Max finish inside the browser’s 210 s wait');

/* ------------------------------------------- notes retry: fast failures only --- */
cd_reset();
cd_http_reply(503, '{}', 120); cd_http_reply(200, '{}');
cd_call('request_json', 'https://x.test', [], [], ['timeout' => 5, 'attempts' => 2, 'retry_transport' => false, 'retry_within' => 0.05]);
check(count($GLOBALS['cd_http_log']) === 1, 'retry_within: a slow 503 is not retried');
cd_reset();
cd_http_reply(503, '{}'); cd_http_reply(200, '{}');
$resp = cd_call('request_json', 'https://x.test', [], [], ['timeout' => 5, 'attempts' => 2, 'retry_transport' => false, 'retry_within' => 0.05]);
check(count($GLOBALS['cd_http_log']) === 2 && $resp['code'] === 200, 'retry_within: a fast 503 is retried');
cd_reset();
cd_http_reply(503, '{}', 120); cd_http_reply(200, '{}');
cd_call('request_json', 'https://x.test', [], [], ['timeout' => 5, 'attempts' => 2]);
check(count($GLOBALS['cd_http_log']) === 2, 'no retry_within (typo checks): a slow 503 is still retried');
check((cd_call('effort_request_options', 'max', 'notes')['retry_within'] ?? 0) === 15 && !isset(cd_call('effort_request_options', 'max', 'scan')['retry_within']), 'notes requests carry retry_within; typo checks do not');

/* ------------------------------------------- notes part lock: TTL + owner --- */
const STORY_LINKED = "<p>The council voted 5-2 on Tuesday to approve <a href=\"https://city.example/ordinance-42.pdf\">the parking ordinance</a>, according to meeting minutes.</p>\n<p>The new fee starts in March and applies to every downtown meter, officials said.</p>\n<p>“This is long overdue,” Mayor Jane Doe said at the meeting.</p>";
function notes_settings(array $over = []) {
    update_option('ogm_eqa_settings', $over + ['provider' => 'openai', 'openai_api_key' => 'k', 'openai_model' => 'gpt-6-luna', 'notes_enabled' => 1, 'post_types' => ['post']]);
}
function notes_ok() { return ['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"notes":[]}']]]], 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]]; }

cd_reset();
notes_settings(['openai_effort' => 'max']);
cd_add_post(['ID' => 42, 'post_title' => 'Council approves parking fee', 'post_content' => STORY_LINKED, 'post_type' => 'post']);
$seen = null;
// Read the lock while the AI request is in flight.
$GLOBALS['cd_on_http'] = function () use (&$seen) { $seen = $GLOBALS['cd_transients']['ogm_eqa_notes_lock_42'] ?? null; };
cd_http_reply(200, notes_ok());
$c = click(42, 'notes');
$r = $c['r'];
check(!empty($r['payload']['success']) && $r['payload']['data']['status'] === 'done', 'notes part at Max: succeeds');
check(is_array($seen) && $seen['exp'] - time() >= 186 + 29 && $seen['v'] === $c['id'] && strlen($c['id']) === 32, 'notes lock at Max outlives the request (≥ 215 s) and holds the check id', json_encode($seen));
check(get_transient('ogm_eqa_notes_lock_42') === false, 'notes lock released after the request');

// A lock that expired mid-request and was retaken by another click is left alone.
cd_reset();
notes_settings();
cd_add_post(['ID' => 42, 'post_title' => 'Council approves parking fee', 'post_content' => STORY_LINKED, 'post_type' => 'post']);
$GLOBALS['cd_on_http'] = function () { set_transient('ogm_eqa_notes_lock_42', 'someone-else', 100); };
cd_http_reply(200, notes_ok());
$r = click(42, 'notes')['r'];
check(!empty($r['payload']['success']) && count($GLOBALS['cd_http_log']) === 1, 'notes: the request ran (lock taken, then retaken mid-request)');
check(get_transient('ogm_eqa_notes_lock_42') === 'someone-else', 'notes: never deletes a lock another request now owns');

/* ------------------------------------------------------- typos part lock --- */
cd_reset();
scan_settings(['openai_effort' => 'max']);
scan_post();
set_transient('ogm_eqa_typos_lock_7', 'busy', 300);
$r = click(7, 'typos')['r'];
check($r['payload']['success'] === false && strpos($r['payload']['data']['message'], 'already being checked') !== false && !$GLOBALS['cd_http_log'], 'typos part: while another holds the lock, nothing is sent');
check(get_post_meta(7, '_ogm_eqa_typos_run', true) === '', 'typos part: a refused part records no run');

cd_reset();
scan_settings(['openai_effort' => 'max']);
scan_post();
$seen = null;
// The text is prepared at the start, in the part, and again for the reply: keep what the part saw.
$GLOBALS['cd_filters']['ogm_eqa_max_input_chars'] = function ($v) use (&$seen) { if (isset($GLOBALS['cd_transients']['ogm_eqa_typos_lock_7'])) $seen = $GLOBALS['cd_transients']['ogm_eqa_typos_lock_7']; return $v; };
cd_http_reply(200, oai_typos_ok());
$c = click(7, 'typos');
check(!empty($c['r']['payload']['success']) && count($GLOBALS['cd_http_log']) === 1, 'typos part: runs the check');
check(is_array($seen) && $seen['exp'] - time() >= $wt('low', 'scan') + 29 && $seen['v'] === $c['id'], 'typos lock covers every attempt at the typo effort (Low), and holds the check id', json_encode($seen));
check(get_transient('ogm_eqa_typos_lock_7') === false, 'typos lock released after the check');

/* ------------------------------------------------- link markers in notes --- */
cd_reset();
$linked   = cd_add_post(['ID' => 42, 'post_title' => 'Council approves parking fee', 'post_content' => STORY_LINKED, 'post_type' => 'post']);
$m1 = cd_call('notes_material', $linked);
check(strpos($m1['paragraphs'][0], 'approve ⟦the parking ordinance⟧, according') !== false, 'notes: linked text marked', $m1['paragraphs'][0]);
check(strpos(implode("\n", $m1['paragraphs']), 'city.example') === false && strpos(implode("\n", $m1['paragraphs']), 'http') === false, 'notes: the URL itself never sent');
$plain = cd_add_post(['ID' => 43, 'post_title' => 'Council approves parking fee', 'post_content' => strip_tags(str_replace('</p>', "</p>\n", STORY_LINKED)) , 'post_type' => 'post']);
check(cd_call('notes_material', $plain)['hash'] !== $m1['hash'], 'notes: adding a link changes the notes hash (stale banner)');

$odd = cd_add_post(['ID' => 44, 'post_title' => 'T', 'post_type' => 'post', 'post_content' =>
    '<p>Photo: <a href="https://x.test/a.jpg"><img src="https://x.test/a.jpg" alt=""></a> by staff.</p>'
    . '<p>An <abbr title="Federal">FAA</abbr> rule and an <a name="anchor">anchor</a> and a <A HREF=\'/rel\' class="x">Relative Link</A>.</p>']);
$m3 = cd_call('notes_material', $odd);
check(strpos($m3['paragraphs'][0], '⟦') === false, 'notes: a linked image leaves no empty marker', $m3['paragraphs'][0]);
check(strpos($m3['paragraphs'][1], '⟦FAA⟧') === false && strpos($m3['paragraphs'][1], '⟦anchor⟧') === false && strpos($m3['paragraphs'][1], '⟦Relative Link⟧') !== false, 'notes: only real links (any case/quotes) marked', $m3['paragraphs'][1]);

$in = cd_call('notes_input', $m1);
check(strpos($in, 'text in ⟦ ⟧ is already a link in the story') !== false, 'notes input explains the markers (also with a custom prompt)');
check(strpos(OGM_Editorial_QA::default_notes_instructions(), 'already linked') !== false, 'default notes prompt: don’t suggest linking linked text');
check(cd_call('paragraph_excerpt', 'Approve ⟦the parking ordinance⟧ now', 8) === 'Approve the parking ordinance now', 'excerpt: markers stripped for the UI');

$scan_text = cd_call('prepare_text_for_scan', 'T', STORY_LINKED, true);
check(strpos($scan_text, '⟦') === false && strpos($scan_text, 'the parking ordinance') !== false, 'typo check input: no markers');

cd_done('hardening_test');
