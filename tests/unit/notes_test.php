<?php
/**
 * Editor's Notes (1.16.0; a part of every check since 2.0.0): material,
 * schema, provider calls, validation, storage, ledger, rendering, settings,
 * and the notes part of the check flow.
 * Run: php tests/unit/notes_test.php   (or bash tests/run.sh)
 */
require dirname(__DIR__) . '/bootstrap.php';

const STORY = "<!-- wp:paragraph -->\n<p>The city council voted 5-2 on Tuesday to approve a new parking fee downtown.</p>\n<!-- /wp:paragraph -->\n"
    . "<!-- wp:paragraph -->\n<p>Supporters said the fee will fund road repairs across the city.</p>\n<!-- /wp:paragraph -->\n"
    . "<!-- wp:quote -->\n<blockquote class=\"wp-block-quote\"><p>“This is long overdue,” Mayor Jane Doe said.</p></blockquote>\n<!-- /wp:quote -->\n"
    . "<!-- wp:paragraph -->\n<p>Opponents argued that small businesses downtown would lose customers to the suburbs.</p>\n<!-- /wp:paragraph -->\n"
    . "<!-- wp:paragraph -->\n<p>The fee takes effect next year, according to the city manager's office.</p>\n<!-- /wp:paragraph -->";

function story_post(array $over = []) {
    return cd_add_post($over + ['ID' => 42, 'post_title' => 'Council approves parking fee', 'post_content' => STORY, 'post_type' => 'post']);
}
function openai_ok(array $payload, $in = 1200, $out = 300) {
    return ['id' => 'resp_1', 'status' => 'completed',
        'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode($payload)]]]],
        'usage' => ['input_tokens' => $in, 'output_tokens' => $out]];
}
function anthropic_ok(array $payload, $in = 1200, $out = 300) {
    return ['id' => 'msg_1', 'type' => 'message', 'stop_reason' => 'end_turn',
        'content' => [['type' => 'text', 'text' => json_encode($payload)]],
        'usage' => ['input_tokens' => $in, 'output_tokens' => $out]];
}
function settings_on(array $over = []) {
    // 2.8.0: these cases write notes on every click, over any stored ones
    // (the 'new' setting); recheck_test.php covers 'keep', the default.
    update_option('ogm_eqa_settings', $over + ['provider' => 'openai', 'openai_api_key' => 'test-key-openai', 'openai_model' => 'gpt-4o-mini',
        'anthropic_api_key' => 'test-key-anthropic', 'anthropic_model' => 'claude-haiku-4-5', 'notes_enabled' => 1, 'post_types' => ['post'], 'notes_recheck' => 'new']);
}
function sample_notes() {
    return ['notes' => [
        ['type' => 'question', 'paragraph' => 5, 'note' => 'Say how much the fee is.', 'why' => 'Readers will want the cost.'],
        ['type' => 'perspective', 'paragraph' => 4, 'note' => 'Include a response from a downtown business owner.', 'why' => 'The affected side is only summarized.'],
        ['type' => 'source', 'paragraph' => 0, 'note' => 'Link the ordinance text if it is public.', 'why' => 'Lets readers check the details.'],
    ]];
}
function body_of($i = 0) { return json_decode($GLOBALS['cd_http_log'][$i]['args']['body'], true); }

/* ---------------------------------------------------------------- material */
cd_reset();
$m = cd_call('notes_material', story_post());
check(count($m['paragraphs']) === 5, 'material: 5 paragraphs (quote kept as its own paragraph)', json_encode($m['paragraphs']));
check(($m['paragraphs'][2] ?? '') === '“This is long overdue,” Mayor Jane Doe said.', 'material: blockquote text kept verbatim', $m['paragraphs'][2] ?? '');
check(strpos(implode(' ', $m['paragraphs']), 'wp:') === false, 'material: block comments gone');
check($m['title'] === 'Council approves parking fee', 'material: title');
$m2 = cd_call('notes_material', story_post(['post_content' => STORY . "\n\n\n"]));
check($m['hash'] === $m2['hash'], 'material: hash ignores trailing whitespace');
$m3 = cd_call('notes_material', story_post(['post_content' => str_replace('5-2', '6-1', STORY)]));
check($m['hash'] !== $m3['hash'], 'material: hash changes when the story changes');

// The typo scan still drops quotes (shared clean_body, different flag).
$scan = cd_call('prepare_text_for_scan', 'T', STORY, true);
check(strpos($scan, 'long overdue') === false, 'typo prep: quotes still removed');

$in = cd_call('notes_input', $m);
check(strpos($in, "Today's date: ") === 0, 'input: starts with the date line');
check(strpos($in, "Headline: Council approves parking fee\n") !== false, 'input: headline line');
check(strpos($in, "[1] The city council voted") !== false && strpos($in, "[5] The fee takes effect") !== false, 'input: numbered paragraphs');

/* ------------------------------------------------------------------ schema */
$schema = cd_call('notes_schema');
$bad_kw = [];
$strict_ok = true;
$walk = function ($node, $path) use (&$walk, &$bad_kw, &$strict_ok) {
    if (!is_array($node)) return;
    foreach (['maxLength', 'minLength', 'minimum', 'maximum', 'maxItems', 'minItems', 'pattern'] as $kw) {
        if (array_key_exists($kw, $node)) $bad_kw[] = "$path.$kw";
    }
    if (($node['type'] ?? '') === 'object') {
        $props = array_keys($node['properties'] ?? []);
        $req = $node['required'] ?? [];
        sort($props); sort($req);
        if (($node['additionalProperties'] ?? null) !== false || $props !== $req) $strict_ok = false;
    }
    foreach ($node as $k => $v) $walk($v, "$path.$k");
};
$walk($schema, 'schema');
check(!$bad_kw, 'schema: no keywords Anthropic rejects', implode(', ', $bad_kw));
check($strict_ok, 'schema: OpenAI strict (every object closed, all properties required)');
check($schema['properties']['notes']['items']['properties']['type']['enum'] === ['context', 'question', 'perspective', 'source'], 'schema: type enum (2.2.0: no verify)');

/* ------------------------------------------------------------- build_notes */
$paras = ['First paragraph has several words in it for the excerpt test.', 'Second.', 'Third paragraph.'];
$raw = [
    ['type' => 'question', 'paragraph' => 3, 'note' => 'Check the vote count.', 'why' => 'Numbers get garbled.'],
    ['type' => 'verify', 'paragraph' => 2, 'note' => 'Is the date right?', 'why' => 'A correction.'],
    ['type' => 'bogus', 'paragraph' => 1, 'note' => 'Explain who the <b>council</b> members are.', 'why' => 'Context.'],
    ['type' => 'question', 'paragraph' => 99, 'note' => 'When does it start?', 'why' => 'Timing.'],
    ['type' => 'question', 'paragraph' => -2, 'note' => 'Who pays?', 'why' => 'Cost.'],
    ['type' => 'source', 'paragraph' => '2', 'note' => 'CHECK the vote count!', 'why' => 'dup'],
    ['type' => 'context', 'paragraph' => 1, 'note' => '   ', 'why' => 'empty'],
    'not-an-array',
    ['type' => 'context', 'paragraph' => 2, 'note' => str_repeat('word ', 100), 'why' => str_repeat('reason ', 60)],
];
$b = cd_call('build_notes', $raw, $paras);
check(count($b) === 5, 'build: dedupe + skip empty + skip junk → 5', (string)count($b));
check(array_column($b, 'paragraph') === [3, 1, 0, 0, 2], 'build: the model\'s order is kept (no re-sort, whole-story notes not pinned first)', json_encode(array_column($b, 'paragraph')));
$by_note = array_column($b, null, 'note');
check(isset($by_note['Explain who the council members are.']) && $by_note['Explain who the council members are.']['type'] === 'context', 'build: tags stripped + unknown type → context');
check(isset($by_note['When does it start?']) && $by_note['When does it start?']['paragraph'] === 0, 'build: out-of-range paragraph → whole story');
check(isset($by_note['Who pays?']) && $by_note['Who pays?']['paragraph'] === 0, 'build: negative paragraph → whole story');
check(!isset($by_note['CHECK the vote count!']), 'build: near-duplicate dropped (first wins)');
check(!isset($by_note['Is the date right?']), 'build: a Verify note dropped (2.2.0: never a correction; 2.9.0: always)');
check(array_unique(array_map(function ($n) { return $n['wording'] . json_encode($n['flags']); }, $b)) === ['[]'] && !array_filter(array_column($b, 'nodraft')), 'build: no wording on notes (2.5.0), flags [] for the record\'s shape');
$long = $b[4];
check(mb_strlen($long['note']) <= 301 && substr($long['note'], -3) === '…', 'build: long note capped at a word boundary with …', (string)mb_strlen($long['note']));
check(mb_strlen($long['why']) <= 241, 'build: long why capped');
$p1 = $b[1];
check($p1['excerpt'] === 'First paragraph has several words in it for…', 'build: 8-word excerpt', $p1['excerpt']);
$many = [];
for ($i = 1; $i <= 12; $i++) $many[] = ['type' => 'context', 'paragraph' => 1, 'note' => "Distinct note number $i here.", 'why' => 'x'];
$b12 = cd_call('build_notes', $many, $paras);
check(count($b12) === 5, 'build: capped at MORE_NOTES_MAX (5; 2.9.0: the 2.1 cap of 8 is gone)');
check($b12[0]['note'] === 'Distinct note number 1 here.' && $b12[4]['note'] === 'Distinct note number 5 here.', 'build: cap keeps the model\'s top-ranked notes in order');

/* ---------------------------------------------------- call_structured: OpenAI */
cd_reset();
cd_http_reply(200, openai_ok(['notes' => []], 500, 40));
$r = cd_call('call_structured', 'openai', ' k1 ', 'gpt-4o-mini', 'INSTR', 'INPUT', 'editor_notes', $schema, 4000, ['temperature' => 0.3, 'timeout' => 90, 'attempts' => 2, 'retry_transport' => false]);
$req = body_of();
check(!is_wp_error($r) && $r['payload'] === ['notes' => []] && $r['input_tokens'] === 500 && $r['output_tokens'] === 40, 'openai: payload + usage');
check($GLOBALS['cd_http_log'][0]['url'] === 'https://api.openai.com/v1/responses', 'openai: endpoint');
check($GLOBALS['cd_http_log'][0]['args']['headers']['Authorization'] === 'Bearer k1', 'openai: trimmed bearer key');
check($GLOBALS['cd_http_log'][0]['args']['timeout'] === 90, 'openai: notes timeout passed through');
check($req['text']['format']['type'] === 'json_schema' && $req['text']['format']['strict'] === true && $req['text']['format']['name'] === 'editor_notes', 'openai: strict json_schema format');
check($req['instructions'] === 'INSTR' && $req['input'] === 'INPUT' && $req['max_output_tokens'] === 4000, 'openai: instructions/input/max tokens');
check(abs($req['temperature'] - 0.3) < 1e-9 && !isset($req['reasoning']), 'openai: temperature for non-reasoning model');

cd_reset();
cd_http_reply(200, openai_ok(['notes' => []]));
cd_call('call_structured', 'openai', 'k', 'gpt-5-mini', 'I', 'X', 'n', $schema, 4000, ['effort' => 'low', 'temperature' => 0.3]);
$req = body_of();
check(($req['reasoning']['effort'] ?? '') === 'low' && !isset($req['temperature']), 'openai: reasoning effort (no temperature) for gpt-5');

cd_reset();
cd_http_reply(200, ['status' => 'incomplete', 'incomplete_details' => ['reason' => 'max_output_tokens'], 'output' => [], 'usage' => ['input_tokens' => 900, 'output_tokens' => 4000]]);
$r = cd_call('call_structured', 'openai', 'k', 'gpt-4o-mini', 'I', 'X', 'n', $schema, 4000, ['truncated_message' => 'TRUNC']);
check(is_wp_error($r) && $r->get_error_code() === 'ogm_eqa_truncated' && $r->get_error_message() === 'TRUNC', 'openai: truncation → custom message');
check(is_wp_error($r) && $r->get_error_data() === ['input_tokens' => 900, 'output_tokens' => 4000], 'openai: truncation carries usage');

cd_reset();
cd_http_reply(200, ['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'refusal', 'refusal' => 'no']]]], 'usage' => ['input_tokens' => 10, 'output_tokens' => 2]]);
$r = cd_call('call_structured', 'openai', 'k', 'gpt-4o-mini', 'I', 'X', 'n', $schema, 4000);
check(is_wp_error($r) && $r->get_error_code() === 'ogm_eqa_refusal', 'openai: refusal part → refusal error');

cd_reset();
cd_http_reply(401, ['error' => ['message' => 'Incorrect API key provided.']]);
$r = cd_call('call_structured', 'openai', 'k', 'gpt-4o-mini', 'I', 'X', 'n', $schema, 4000);
check(is_wp_error($r) && $r->get_error_message() === 'Incorrect API key provided.', 'openai: provider error message surfaced');

cd_reset();
cd_http_reply(200, '<html>gateway</html>');
$r = cd_call('call_structured', 'openai', 'k', 'gpt-4o-mini', 'I', 'X', 'n', $schema, 4000);
check(is_wp_error($r) && $r->get_error_code() === 'ogm_eqa_bad_json', 'openai: non-JSON body → bad_json');

cd_reset();
cd_http_reply(200, ['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'not json']]]], 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]]);
$r = cd_call('call_structured', 'openai', 'k', 'gpt-4o-mini', 'I', 'X', 'n', $schema, 4000);
check(is_wp_error($r) && $r->get_error_code() === 'ogm_eqa_bad_structured' && ($r->get_error_data()['output_tokens'] ?? 0) === 5, 'openai: unparseable payload → error with usage');

cd_reset();
cd_http_fail('cURL error 28: Operation timed out');
cd_http_reply(200, openai_ok(['notes' => []]));
$r = cd_call('call_structured', 'openai', 'k', 'gpt-4o-mini', 'I', 'X', 'n', $schema, 4000, ['attempts' => 2, 'retry_transport' => false]);
check(is_wp_error($r) && count($GLOBALS['cd_http_log']) === 1, 'openai: timeout NOT retried for interactive requests');

cd_reset();
cd_http_reply(429, ['error' => ['message' => 'Rate limit']]);
cd_http_reply(200, openai_ok(['notes' => []]));
$r = cd_call('call_structured', 'openai', 'k', 'gpt-4o-mini', 'I', 'X', 'n', $schema, 4000, ['attempts' => 2, 'retry_transport' => false]);
check(!is_wp_error($r) && count($GLOBALS['cd_http_log']) === 2, 'openai: a 429 is retried once');

/* ------------------------------------------------- call_structured: Anthropic */
cd_reset();
cd_http_reply(200, anthropic_ok(sample_notes(), 700, 90));
$r = cd_call('call_structured', 'anthropic', ' ak ', 'claude-haiku-4-5', 'INSTR', 'INPUT', 'editor_notes', $schema, 4000, ['timeout' => 90]);
$req = body_of();
$h = $GLOBALS['cd_http_log'][0]['args']['headers'];
check(!is_wp_error($r) && count($r['payload']['notes']) === 3 && $r['output_tokens'] === 90, 'anthropic: payload + usage');
check($GLOBALS['cd_http_log'][0]['url'] === 'https://api.anthropic.com/v1/messages' && $h['x-api-key'] === 'ak' && $h['anthropic-version'] === '2023-06-01', 'anthropic: endpoint + headers');
check($req['system'] === 'INSTR' && $req['messages'] === [['role' => 'user', 'content' => 'INPUT']] && $req['max_tokens'] === 4000, 'anthropic: system/messages/max_tokens');
check(($req['output_config']['format']['type'] ?? '') === 'json_schema' && $req['output_config']['format']['schema'] === $schema, 'anthropic: output_config json_schema');
check(!isset($req['temperature']), 'anthropic: no temperature sent');

cd_reset();
cd_http_reply(200, ['stop_reason' => 'max_tokens', 'content' => [['type' => 'text', 'text' => '{"notes":[{"type"']], 'usage' => ['input_tokens' => 800, 'output_tokens' => 4000]]);
$r = cd_call('call_structured', 'anthropic', 'k', 'claude-haiku-4-5', 'I', 'X', 'n', $schema, 4000, ['truncated_message' => 'TRUNC']);
check(is_wp_error($r) && $r->get_error_code() === 'ogm_eqa_truncated' && ($r->get_error_data()['output_tokens'] ?? 0) === 4000, 'anthropic: max_tokens → truncated with usage');

cd_reset();
cd_http_reply(200, ['stop_reason' => 'refusal', 'content' => [], 'usage' => ['input_tokens' => 800, 'output_tokens' => 3]]);
$r = cd_call('call_structured', 'anthropic', 'k', 'claude-haiku-4-5', 'I', 'X', 'n', $schema, 4000);
check(is_wp_error($r) && $r->get_error_code() === 'ogm_eqa_refusal', 'anthropic: refusal');

/* ------------------------------------------------------ generate_editor_notes */
// Guards: none of these may reach the provider.
$guards = [
    'no key'        => [['openai_api_key' => ''], [], 'ogm_eqa_no_key'],
    'password'      => [[], ['post_password' => 'secret'], 'ogm_eqa_password'],
    'too short'     => [[], ['post_content' => '<p>Just one short line.</p>'], 'ogm_eqa_too_short'],
];
foreach ($guards as $label => [$sov, $pov, $code]) {
    cd_reset(); settings_on($sov);
    $r = cd_call('generate_editor_notes', story_post($pov), OGM_Editorial_QA::settings());
    check(is_wp_error($r) && $r->get_error_code() === $code && !$GLOBALS['cd_http_log'], "generate guard: $label", is_wp_error($r) ? $r->get_error_code() : 'no error');
}
cd_reset(); settings_on(['monthly_budget_usd' => 5]);
$GLOBALS['wpdb']->month_spend = 5000000;
$r = cd_call('generate_editor_notes', story_post(), OGM_Editorial_QA::settings());
check(is_wp_error($r) && $r->get_error_code() === 'ogm_eqa_budget' && !$GLOBALS['cd_http_log'], 'generate guard: budget reached');
cd_reset(); settings_on(['monthly_budget_usd' => 5]);
$GLOBALS['wpdb']->month_spend = 4999999;
cd_http_reply(200, openai_ok(sample_notes()));
$r = cd_call('generate_editor_notes', story_post(), OGM_Editorial_QA::settings());
check(!is_wp_error($r), 'generate: just under budget still runs');

// Success, ledger with the kind column (db version 2).
cd_reset(); settings_on();
update_option('ogm_eqa_db_version', '2');
$notes = sample_notes();
$notes['notes'][0]['note'] = 'Say how much the fee is (C:\\fees\\2027).';
cd_http_reply(200, openai_ok($notes, 1500, 250));
$r = cd_call('generate_editor_notes', story_post(), OGM_Editorial_QA::settings());
$stored = get_post_meta(42, '_ogm_eqa_notes', true);
check(!is_wp_error($r) && count($r['notes']) === 3, 'generate: 3 notes');
$q = array_values(array_filter((array)($stored['notes'] ?? []), function ($n) { return $n['type'] === 'question'; }));
check(isset($q[0]) && $q[0]['note'] === 'Say how much the fee is (C:\\fees\\2027).', 'generate: backslashes survive meta storage', $q[0]['note'] ?? '');
check(array_column($stored['notes'], 'paragraph') === [5, 4, 0], 'generate: stored in the model\'s order');
check(($stored['order'] ?? '') === 'rank' && ($stored['wording'] ?? null) === 1, 'generate: record says ranked, wording requested');
check($stored['hash'] === cd_call('notes_material', story_post())['hash'] && $stored['paragraphs'] === 5 && $stored['model'] === 'gpt-4o-mini', 'generate: record fields');
$ins = $GLOBALS['wpdb']->inserts;
check(count($ins) === 1 && ($ins[0]['data']['kind'] ?? '') === 'notes' && $ins[0]['data']['input_tokens'] === 1500 && $ins[0]['data']['post_id'] === 42, 'generate: ledger row kind=notes', json_encode($ins));
check($stored['cost'] === $ins[0]['data']['cost_micros'] && $stored['cost'] > 0, 'generate: stored cost = ledger cost');
$sent = body_of();
check($sent['instructions'] === OGM_Editorial_QA::default_notes_instructions() . "\n\n" . OGM_Editorial_QA::adds_instruction(2) . "\n\n" . OGM_Editorial_QA::wording_instructions() . "\n\n" . OGM_Editorial_QA::connection_instructions(4), 'generate: default prompt + the count line (2.5.0) + the wording block + the Reader connection block (2.12.0) sent');
check(strpos($sent['input'], '[3] “This is long overdue,” Mayor Jane Doe said.') !== false, 'generate: quote reaches the model as a numbered paragraph');
check($GLOBALS['cd_http_log'][0]['args']['timeout'] === 90, 'generate: 90 s timeout');

// Before the ledger upgrade is verified, rows go in WITHOUT kind (2.9.0: or
// any column not verified).
cd_reset(); settings_on();
update_option('ogm_eqa_db_version', '1');
cd_http_reply(200, openai_ok(sample_notes()));
cd_call('generate_editor_notes', story_post(), OGM_Editorial_QA::settings());
check(count($GLOBALS['wpdb']->inserts) === 1 && array_keys($GLOBALS['wpdb']->inserts[0]['data']) === ['created_gmt', 'provider', 'model', 'post_id', 'input_tokens', 'output_tokens', 'cost_micros'], 'generate: v1 ledger → no kind column written', json_encode(array_keys($GLOBALS['wpdb']->inserts[0]['data'])));
update_option('ogm_eqa_db_version', '2');
cd_call('generate_editor_notes', story_post(), OGM_Editorial_QA::settings());
check(array_keys($GLOBALS['wpdb']->inserts[1]['data']) === ['created_gmt', 'provider', 'model', 'post_id', 'input_tokens', 'output_tokens', 'cost_micros', 'kind'], 'generate: v2 ledger → up to kind (2.9.0: none of schema 3\'s)', json_encode(array_keys($GLOBALS['wpdb']->inserts[1]['data'])));

// Failed but billed: ledger yes, meta untouched.
cd_reset(); settings_on();
update_option('ogm_eqa_db_version', '2');
update_post_meta(42, '_ogm_eqa_notes', ['notes' => [], 'gmt' => '2026-01-01 00:00:00', 'hash' => 'old']);
cd_http_reply(200, ['status' => 'incomplete', 'incomplete_details' => ['reason' => 'max_output_tokens'], 'output' => [], 'usage' => ['input_tokens' => 900, 'output_tokens' => 4000]]);
$r = cd_call('generate_editor_notes', story_post(), OGM_Editorial_QA::settings());
check(is_wp_error($r) && strpos($r->get_error_message(), 'ran out of room') !== false, 'generate: truncation message');
check(count($GLOBALS['wpdb']->inserts) === 1 && $GLOBALS['wpdb']->inserts[0]['data']['output_tokens'] === 4000, 'generate: truncated request still recorded in ledger');
check(get_post_meta(42, '_ogm_eqa_notes', true)['hash'] === 'old', 'generate: failed request leaves previous notes alone');

// Unbilled failure (2.9.0): a row with no cost, saying it failed.
cd_reset(); settings_on();
update_option('ogm_eqa_db_version', '3');
cd_http_reply(401, ['error' => ['message' => 'bad key']]);
$r = cd_call('generate_editor_notes', story_post(), OGM_Editorial_QA::settings());
$row = $GLOBALS['wpdb']->inserts[0]['data'] ?? [];
check(is_wp_error($r) && count($GLOBALS['wpdb']->inserts) === 1 && $row['input_tokens'] === 0 && $row['cost_micros'] === 0 && $row['outcome'] === 'direct_error' && $row['kind'] === 'notes', 'generate: HTTP error → a row with no cost (direct_error)', json_encode($row));

// Wrong shape, custom prompt, Anthropic provider, filter.
cd_reset(); settings_on(['provider' => 'anthropic', 'notes_instructions' => 'MY CUSTOM PROMPT']);
$GLOBALS['cd_filters']['ogm_eqa_notes_request_options'] = function ($o) { $o['timeout'] = 33; return $o; };
cd_http_reply(200, anthropic_ok(['something' => 'else']));
$r = cd_call('generate_editor_notes', story_post(), OGM_Editorial_QA::settings());
check(is_wp_error($r) && $r->get_error_code() === 'ogm_eqa_bad_structured', 'generate: wrong shape → error');
check(body_of()['system'] === "MY CUSTOM PROMPT\n\n" . OGM_Editorial_QA::adds_instruction(2) . "\n\n" . OGM_Editorial_QA::wording_instructions() . "\n\n" . OGM_Editorial_QA::connection_instructions(4) && body_of()['model'] === 'claude-haiku-4-5', 'generate: custom prompt (+ the fixed count line, wording and Reader connection blocks) + anthropic model');
check($GLOBALS['cd_http_log'][0]['args']['timeout'] === 33, 'generate: request-options filter applies');

/* ------------------------------------------------------------- rendering */
cd_reset(); settings_on();
story_post();
check(cd_call('render_notes_html', 42) === '', 'render: nothing stored → empty');
$rec = ['notes' => [
    ['type' => 'verify', 'paragraph' => 1, 'excerpt' => 'The city council voted 5-2 on Tuesday to…', 'note' => 'Confirm the <script>alert(1)</script> vote & tally.', 'why' => 'Numbers "matter".'],
    ['type' => 'nonsense', 'paragraph' => 0, 'excerpt' => '', 'note' => 'Whole-story idea.', 'why' => ''],
], 'gmt' => '2026-11-10 15:04:00', 'hash' => cd_call('notes_material', get_post(42))['hash'], 'cost' => 1234];
update_post_meta(42, '_ogm_eqa_notes', wp_slash($rec));
$html = cd_call('render_notes_html', 42);
check(strpos($html, '<script>') === false && strpos($html, '&lt;script&gt;alert(1)&lt;/script&gt; vote &amp; tally.') !== false, 'render: note text escaped');
check(strpos($html, 'ogm-eqa-note-verify') !== false && strpos($html, '>Verify<') !== false, 'render: type class + label');
check(strpos($html, 'ogm-eqa-note-context') !== false && strpos($html, 'Whole story') !== false, 'render: unknown type shown as Context, whole-story label');
check(strpos($html, '¶1 · “The city council voted 5-2 on Tuesday to…”') !== false, 'render: paragraph + excerpt locator');
check(strpos($html, 'ogm-eqa-stale') === false, 'render: fresh notes not marked stale');
check(strpos($html, 'Written Nov 10, 3:04 pm') !== false && strpos($html, 'est. cost $0.0012') !== false, 'render: footer', strip_tags($html));
check(strpos($html, 'ogm-eqa-disclaimer') !== false, 'render: disclaimer');
check(substr_count($html, 'ogm-eqa-note-why') === 1, 'render: empty why omitted');
$GLOBALS['cd_posts'][42]->post_content = str_replace('Tuesday', 'Wednesday', STORY);
check(strpos(cd_call('render_notes_html', 42), 'ogm-eqa-stale') !== false, 'render: edited post → stale banner');
update_post_meta(42, '_ogm_eqa_notes', ['notes' => [], 'gmt' => '', 'hash' => '']);
$html = cd_call('render_notes_html', 42);
check(strpos($html, 'ogm-eqa-notes-none') !== false && strpos($html, 'ogm-eqa-disclaimer') === false, 'render: zero notes → "covers the bases"');

ob_start(); OGM_Editorial_QA::render_meta_box(get_post(42)); $box = ob_get_clean();
check(strpos($box, '>Check this post<') !== false && strpos($box, 'data-post-id="42"') !== false && strpos($box, 'aria-live="polite"') !== false, 'box: the button + live regions');
check(strpos($box, 'data-part="notes"') !== false && strpos($box, '>Editor’s Notes <span class="ogm-eqa-section-badge"></span></h3>') !== false && strpos($box, 'ogm-eqa-notes-none') !== false, 'box: the notes section shows the stored notes');
check(strpos($box, 'data-part="typos"') < strpos($box, 'data-part="notes"'), 'box: typos first, then notes');
delete_post_meta(42, '_ogm_eqa_notes');
ob_start(); OGM_Editorial_QA::render_meta_box(get_post(42)); $box = ob_get_clean();
check(strpos($box, 'Paragraphs to paste into this story') !== false && strpos($box, 'Not checked yet.') !== false, 'box: first run explains each section');
update_post_meta(42, '_ogm_eqa_notes_error', ['message' => 'Incorrect <b>key</b>.', 'gmt' => '2026-11-10 15:04:00']);
ob_start(); OGM_Editorial_QA::render_meta_box(get_post(42)); $box = ob_get_clean();
check(strpos($box, 'Incorrect &lt;b&gt;key&lt;/b&gt;.') !== false && strpos($box, 'Ideas for what') === false, 'box: the last notes error, escaped');
settings_on(['notes_enabled' => 0]);
ob_start(); OGM_Editorial_QA::render_meta_box(get_post(42)); $box = ob_get_clean();
check(strpos($box, 'data-part="notes"') === false && strpos($box, 'data-part="typos"') !== false, 'box: notes off → no notes section');

/* --------------------------------------------------------------- settings */
cd_reset();
$def = OGM_Editorial_QA::defaults();
check($def['notes_enabled'] === 1 && $def['notes_instructions'] === '', 'defaults: notes on for new installs (2.0.0), default prompt');
update_option('ogm_eqa_notes_off_default', '1');
check(cd_call('settings')['notes_enabled'] === 1, '2.9.0: settings() no longer reads the 2.0.0 flag (fold_old_settings() writes it into the settings once)');
delete_option('ogm_eqa_notes_off_default');
$o = OGM_Editorial_QA::sanitize_settings(['notes_enabled' => '1', 'notes_instructions' => OGM_Editorial_QA::default_notes_instructions()]);
check($o['notes_enabled'] === 1 && $o['notes_instructions'] === '', 'sanitize: enabled; default prompt stored as ""');
$o = OGM_Editorial_QA::sanitize_settings(['notes_instructions' => "  Only flag missing sources.  "]);
check($o['notes_enabled'] === 0 && $o['notes_instructions'] === 'Only flag missing sources.', 'sanitize: unchecked → off; custom prompt kept');
$o = OGM_Editorial_QA::sanitize_settings([]);
check($o['notes_enabled'] === 0 && $o['notes_instructions'] === '', 'sanitize: absent → off + default');

// Browsers submit textareas with CRLF line breaks (the pre-1.16 freeze bug).
$crlf = function ($s) { return str_replace("\n", "\r\n", $s); };
$o = OGM_Editorial_QA::sanitize_settings(['custom_instructions' => $crlf(OGM_Editorial_QA::default_typo_instructions()), 'notes_instructions' => $crlf(OGM_Editorial_QA::default_notes_instructions())]);
check($o['custom_instructions'] === '' && $o['notes_instructions'] === '', 'sanitize: CRLF copies of both defaults stored as ""');
$o = OGM_Editorial_QA::sanitize_settings(['notes_instructions' => "Line one\r\nLine two\r\n"]);
check($o['notes_instructions'] === "Line one\nLine two", 'sanitize: custom prompt stored with plain \n', json_encode($o['notes_instructions']));
// A site frozen by the old bug heals on read: stored CRLF default → default used.
update_option('ogm_eqa_settings', ['custom_instructions' => $crlf(OGM_Editorial_QA::default_typo_instructions()) . "\r\n", 'notes_instructions' => $crlf(OGM_Editorial_QA::default_notes_instructions())]);
check(cd_call('typo_instructions') === OGM_Editorial_QA::default_typo_instructions(), 'read: frozen CRLF typo prompt → live default');
check(cd_call('notes_instructions') === OGM_Editorial_QA::default_notes_instructions() . "\n\n" . OGM_Editorial_QA::adds_instruction(2), 'read: frozen CRLF notes prompt → live default (+ the count line)');
update_option('ogm_eqa_settings', ['custom_instructions' => "Only flag misspelled names.\r\n"]);
check(cd_call('typo_instructions') === 'Only flag misspelled names.', 'read: real custom prompt still wins');

/* ------------------------------------------------------- the notes part */
$ok_post = ['nonce' => 'n', 'post_id' => 42];
// A check whose notes part is then sent: [start reply, part reply or null].
function notes_click() {
    $s  = cd_ajax('ajax_check', ['nonce' => 'n', 'post_id' => 42]);
    $id = (string)($s['payload']['data']['check_id'] ?? '');
    return [$s, $id !== '' ? cd_ajax('ajax_check_notes', ['nonce' => 'n', 'post_id' => 42, 'check_id' => $id]) : null];
}
cd_reset(); settings_on(); story_post();
$GLOBALS['cd_nonce_ok'] = false;
$r = cd_ajax('ajax_check', $ok_post);
check($r['payload'] === -1 && $GLOBALS['cd_last_nonce_action'] === 'ogm_eqa_check', 'check: bad nonce → -1 (ogm_eqa_check action)');
$r = cd_ajax('ajax_check_notes', $ok_post + ['check_id' => str_repeat('a', 32)]);
check($r['payload'] === -1, 'notes part: bad nonce → -1');

cd_reset(); settings_on();
$r = cd_ajax('ajax_check', ['nonce' => 'n', 'post_id' => 999]);
check($r['payload']['success'] === false && $r['status'] === 404, 'check: missing post → 404');

cd_reset(); settings_on(); story_post();
$GLOBALS['cd_caps']['edit_post'] = false;
$r = cd_ajax('ajax_check', $ok_post);
$r2 = cd_ajax('ajax_check_notes', $ok_post + ['check_id' => str_repeat('a', 32)]);
check($r['status'] === 403 && $r2['status'] === 403 && !$GLOBALS['cd_http_log'], 'no edit rights → 403, no API call');

cd_reset(); settings_on(['notes_enabled' => 0]); story_post();
[$s, $p] = notes_click();
check($s['payload']['data']['parts']['notes'] === 'off' && $s['payload']['data']['state']['notes'] === null && !$GLOBALS['cd_http_log'], 'notes off → the notes part is off, nothing sent for it');
$r = cd_ajax('ajax_check_notes', $ok_post + ['check_id' => $s['payload']['data']['check_id']]);
check($r['status'] === 409 && !$GLOBALS['cd_http_log'], 'notes off → a notes part for that check is refused');

cd_reset(); settings_on(); story_post(['post_type' => 'page']);
$r = cd_ajax('ajax_check', $ok_post);
check($r['payload']['success'] === false && $r['status'] === 403 && !$GLOBALS['cd_http_log'], 'post type not enabled → refused');

cd_reset(); settings_on(); story_post();
set_transient('ogm_eqa_notes_lock_42', 1, 180);
[$s, $r] = notes_click();
check($r['payload']['success'] === false && strpos($r['payload']['data']['message'], 'already being checked') !== false && !$GLOBALS['cd_http_log'], 'notes part: concurrent request refused');

cd_reset(); settings_on(); story_post();
cd_http_reply(200, openai_ok(sample_notes()));
[$s, $r] = notes_click();
$d = $r['payload']['data'];
check($r['payload']['success'] === true && $d['status'] === 'done' && $d['count'] === 3 && $d['pending'] === false, 'notes part: success payload', json_encode(array_intersect_key($d, ['status' => 1, 'count' => 1])));
check(substr_count($d['html'], 'class="ogm-eqa-note ') === 3, 'notes part: html has 3 notes');
check(get_transient('ogm_eqa_notes_lock_42') === false, 'notes part: lock released after success');

cd_reset(); settings_on(); story_post();
cd_http_reply(200, openai_ok(['notes' => []]));
[$s, $r] = notes_click();
check(strpos($r['payload']['data']['html'], 'covers the bases') !== false && $r['payload']['data']['count'] === 0, 'notes part: zero notes');

cd_reset(); settings_on(); story_post();
update_post_meta(42, '_ogm_eqa_notes', ['notes' => [], 'gmt' => '2026-11-10 15:04:00', 'hash' => 'h']);
cd_http_reply(401, ['error' => ['message' => 'Incorrect API key provided.']]);
[$s, $r] = notes_click();
check($r['payload']['success'] === true && $r['payload']['data']['status'] === 'error' && strpos($r['payload']['data']['html'], 'Incorrect API key provided.') !== false, 'notes part: provider error shown in the section', json_encode($r['payload']));
check(get_post_meta(42, '_ogm_eqa_notes_error', true)['message'] === 'Incorrect API key provided.' && is_array(get_post_meta(42, '_ogm_eqa_notes', true)), 'notes part: the error is kept; the older notes aren\'t deleted');
check(get_transient('ogm_eqa_notes_lock_42') === false, 'notes part: lock released after failure');
cd_http_reply(200, openai_ok(sample_notes()));
[$s, $r] = notes_click();
check($r['payload']['data']['status'] === 'done' && get_post_meta(42, '_ogm_eqa_notes_error', true) === '', 'notes part: the next success clears the error');

/* -------------------------------------------- typo check request unchanged */
cd_reset();
cd_http_fail('t1'); cd_http_fail('t2'); cd_http_fail('t3');
$t0 = microtime(true);
cd_call('call_openai_for_typos', "TITLE:\nx\n\nBODY:\ny\n", 'k', 'gpt-4o-mini', 2000);
check(count($GLOBALS['cd_http_log']) === 3 && $GLOBALS['cd_http_log'][0]['args']['timeout'] === 45, 'typo check: still 3 attempts at 45 s, transport errors retried', count($GLOBALS['cd_http_log']) . ' calls');

cd_done('notes_test');
