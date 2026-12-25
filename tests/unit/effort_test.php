<?php
/**
 * Model picker + reasoning effort (1.16.0): per-model effort tables, Auto and
 * clamping, the request bodies both providers receive, thinking headroom,
 * timeouts, saving, prices, and model-list ranking.
 * Run: php tests/unit/effort_test.php   (or bash tests/run.sh)
 */
require dirname(__DIR__) . '/bootstrap.php';

// Stubs this suite needs beyond the bootstrap.
function selected($a, $b, $echo = true) { $r = ((string)$a === (string)$b) ? " selected='selected'" : ''; if ($echo) echo $r; return $r; }
$GLOBALS['cd_get'] = null;
function wp_remote_get($url, $args = []) { $GLOBALS['cd_get_url'] = $url; return $GLOBALS['cd_get']; }

const BODY_TEXT = "TITLE:\nA headline\n\nBODY:\nSome text with a typo teh.\n";
function body_of($i = 0) { return json_decode($GLOBALS['cd_http_log'][$i]['args']['body'], true); }
function args_of($i = 0) { return $GLOBALS['cd_http_log'][$i]['args']; }
function typo_reply_openai() { return ['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"issues":[]}']]]], 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]]; }
function typo_reply_anthropic() { return ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => '{"issues":[]}']], 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]]; }
function levels($p, $m) { return cd_call('effort_levels', $p, $m); }
function eff($s, $job) { return cd_call('request_effort', $s, $job); }

$FULL_OAI = ['none', 'low', 'medium', 'high', 'xhigh', 'max'];
$NO_NONE  = ['low', 'medium', 'high', 'xhigh', 'max'];
$CLAUDE5  = ['low', 'medium', 'high', 'xhigh', 'max'];

/* ------------------------------------------------------- OpenAI levels --- */
cd_reset();
foreach ([
    'gpt-6-luna' => $FULL_OAI, 'gpt-6-sol' => $FULL_OAI, 'gpt-6.1-terra' => $FULL_OAI,
    'gpt-6-astra' => $NO_NONE, 'gpt-6.1-sol' => $NO_NONE, 'gpt-7-nova' => $NO_NONE,
    'gpt-6-luna-2026-10-01' => $FULL_OAI,
    'gpt-5.6-luna' => $FULL_OAI, 'gpt-5.6-sol' => $FULL_OAI, 'gpt-5.6-terra' => $FULL_OAI,
    'gpt-5.5' => ['none', 'low', 'medium', 'high', 'xhigh'], 'gpt-5.4-mini' => ['none', 'low', 'medium', 'high', 'xhigh'],
    'gpt-5.2' => ['none', 'low', 'medium', 'high', 'xhigh'], 'gpt-5.1' => ['none', 'low', 'medium', 'high'],
    'gpt-5' => ['minimal', 'low', 'medium', 'high'], 'gpt-5-mini' => ['minimal', 'low', 'medium', 'high'], 'gpt-5-nano' => ['minimal', 'low', 'medium', 'high'],
    'o3' => ['low', 'medium', 'high'], 'o4-mini' => ['low', 'medium', 'high'],
    'gpt-4o-mini' => [], 'gpt-4.1' => [], 'gpt-4o' => [], 'gpt-5-chat-latest' => [], 'GPT-6-LUNA' => $FULL_OAI,
] as $model => $want) {
    check(levels('openai', $model) === $want, "openai levels: $model", json_encode(levels('openai', $model)));
}

/* ----------------------------------------------------- Anthropic levels --- */
foreach ([
    'claude-haiku-5-5' => $CLAUDE5, 'claude-sonnet-5-5' => $CLAUDE5, 'claude-sonnet-5' => $CLAUDE5, 'claude-opus-5-5' => $CLAUDE5,
    'claude-opus-5' => $CLAUDE5, 'claude-fable-5-2' => $CLAUDE5, 'claude-mythos-5-1' => $CLAUDE5,
    'claude-opus-4-8' => $CLAUDE5, 'claude-opus-4-7' => $CLAUDE5,
    'claude-opus-4-6' => ['low', 'medium', 'high', 'max'], 'claude-sonnet-4-6' => ['low', 'medium', 'high', 'max'],
    'claude-opus-4-5' => ['low', 'medium', 'high'], 'claude-opus-4-5-20251101' => ['low', 'medium', 'high'],
    'claude-haiku-4-5' => [], 'claude-haiku-4-5-20251001' => [], 'claude-sonnet-4-5' => [],
    'claude-opus-4-20250514' => [], 'claude-3-5-haiku-20241022' => [], 'gpt-4o' => [],
] as $model => $want) {
    check(levels('anthropic', $model) === $want, "anthropic levels: $model", json_encode(levels('anthropic', $model)));
}
check(cd_call('anthropic_thinking_opt_in', 'claude-opus-4-8') && cd_call('anthropic_thinking_opt_in', 'claude-sonnet-4-6')
    && !cd_call('anthropic_thinking_opt_in', 'claude-haiku-5-5') && !cd_call('anthropic_thinking_opt_in', 'claude-opus-4-5'), 'thinking opt-in: only Opus 4.6–4.8 / Sonnet 4.6');

/* ------------------------------------------- live caps + filter override --- */
update_option('ogm_eqa_models', ['anthropic' => ['ids' => ['claude-haiku-5-5'], 'updated' => time(), 'v' => 2, 'effort' => ['claude-haiku-5-5' => ['low', 'high']]]]);
check(levels('anthropic', 'claude-haiku-5-5') === ['low', 'high'], 'live capability data from the last refresh wins over the table');
check(levels('anthropic', 'Claude-Haiku-5-5') === ['low', 'high'], 'live capability lookup is case-insensitive');
check(levels('anthropic', 'claude-opus-5-5') === $CLAUDE5, 'models without live data fall back to the table');
$GLOBALS['cd_filters']['ogm_eqa_effort_levels'] = function ($l, $p, $m) { return $m === 'gpt-4o-mini' ? ['high', 'bogus', 'low'] : $l; };
check(levels('openai', 'gpt-4o-mini') === ['low', 'high'], 'filter: unknown levels dropped, canonical order restored');
cd_reset();

/* ------------------------------------------------- resolve + clamping --- */
foreach ([
    ['openai', 'gpt-6-luna', '', 'scan', 'low'], ['openai', 'gpt-6-luna', '', 'notes', 'medium'],
    ['openai', 'gpt-6-luna', 'xhigh', 'scan', 'xhigh'], ['openai', 'gpt-6-astra', 'none', 'scan', 'low'],
    ['openai', 'gpt-6-luna', 'minimal', 'scan', 'none'],   // tie none/low → lower
    ['openai', 'gpt-6-astra', 'minimal', 'scan', 'low'],
    ['openai', 'gpt-5.5', 'max', 'notes', 'xhigh'], ['openai', 'gpt-5', 'none', 'scan', 'minimal'],
    ['openai', 'gpt-5.1', 'xhigh', 'scan', 'high'], ['openai', 'gpt-4o-mini', 'high', 'scan', ''],
    ['openai', 'gpt-6-luna', 'bogus', 'notes', 'medium'],
    ['anthropic', 'claude-opus-4-6', 'xhigh', 'scan', 'high'], // tie high/max → lower
    ['anthropic', 'claude-opus-4-5', 'max', 'scan', 'high'], ['anthropic', 'claude-haiku-5-5', '', 'scan', 'low'],
    ['anthropic', 'claude-haiku-4-5', 'high', 'notes', ''],
] as [$p, $m, $chosen, $job, $want]) {
    $got = cd_call('resolve_effort', $p, $m, $chosen, $job);
    check($got === $want, "resolve: $p $m chosen='$chosen' $job → '$want'", "got '$got'");
}

$s = ['provider' => 'openai', 'openai_model' => 'gpt-6-luna', 'openai_effort' => 'xhigh', 'anthropic_model' => 'claude-opus-4-8', 'anthropic_effort' => ''];
check(eff($s, 'notes') === ['effort' => 'xhigh', 'explicit' => true], 'request_effort: explicit OpenAI choice, for notes');
check(eff($s, 'scan') === ['effort' => 'low', 'explicit' => false], 'request_effort: typo checks ignore the choice — always Auto (Low) (2.0.0)');
check(eff(['provider' => 'anthropic'] + $s, 'notes') === ['effort' => 'medium', 'explicit' => false], 'request_effort: Anthropic Auto for notes');
check(eff(['provider' => 'openai', 'openai_model' => '', 'openai_effort' => ''], 'scan') === ['effort' => 'low', 'explicit' => false], 'request_effort: empty model → recommended model, Auto');
check(eff(['provider' => 'openai', 'openai_model' => 'gpt-6-luna', 'openai_effort' => 'turbo'], 'scan') === ['effort' => 'low', 'explicit' => false], 'request_effort: junk stored value = Auto');

/* ----------------------------------------------- typo scan request bodies --- */
cd_reset();
cd_http_reply(200, typo_reply_openai());
cd_call('call_openai_for_typos', BODY_TEXT, 'k', 'gpt-6-luna', 1000);
$b = body_of();
check(($b['reasoning']['effort'] ?? '') === 'low' && !isset($b['temperature']), 'typo openai gpt-6-luna Auto: reasoning low, no temperature', json_encode($b['reasoning'] ?? null));
check($b['max_output_tokens'] === 3000, 'typo openai gpt-6-luna: 1000 report + 2000 thinking headroom', (string)$b['max_output_tokens']);
check(args_of()['timeout'] === 45, 'typo openai Auto: 45 s timeout');

cd_reset();
cd_http_reply(200, typo_reply_openai());
cd_call('call_openai_for_typos', BODY_TEXT, 'k', 'gpt-4o-mini', 1000);
$b = body_of();
check(($b['temperature'] ?? null) === 0 && !isset($b['reasoning']) && $b['max_output_tokens'] === 1000, 'typo openai gpt-4o-mini: temperature 0, no reasoning, no headroom', json_encode($b));

cd_reset();
cd_http_fail('cURL error 28: timed out'); cd_http_fail('cURL error 28: timed out'); cd_http_fail('x');
cd_call('call_openai_for_typos', BODY_TEXT, 'k', 'gpt-6-luna', 1000, ['effort' => 'xhigh', 'explicit' => true]);
$b = body_of();
check(($b['reasoning']['effort'] ?? '') === 'xhigh' && $b['max_output_tokens'] === 25000, 'typo openai xhigh: effort sent, 24000 headroom', json_encode([$b['reasoning'] ?? null, $b['max_output_tokens']]));
check(count($GLOBALS['cd_http_log']) === 1 && args_of()['timeout'] === 150, 'typo openai xhigh: 150 s, a timeout is not retried', count($GLOBALS['cd_http_log']) . ' calls');

cd_reset();
cd_http_reply(200, typo_reply_anthropic());
cd_call('call_anthropic_for_typos', BODY_TEXT, 'k', 'claude-haiku-5-5', 1000);
$b = body_of();
check(($b['output_config']['effort'] ?? '') === 'low' && isset($b['output_config']['format']['schema']), 'typo anthropic haiku-5-5 Auto: effort low next to the schema', json_encode(array_keys($b['output_config'])));
check(!isset($b['thinking']) && !isset($b['temperature']) && $b['max_tokens'] === 3000, 'typo anthropic haiku-5-5: no thinking param, no temperature, 3000 cap', (string)$b['max_tokens']);

cd_reset();
cd_http_reply(200, typo_reply_anthropic());
cd_call('call_anthropic_for_typos', BODY_TEXT, 'k', 'claude-opus-4-8', 1000, ['effort' => 'high', 'explicit' => true]);
$b = body_of();
check(($b['thinking'] ?? null) === ['type' => 'adaptive'] && ($b['output_config']['effort'] ?? '') === 'high' && $b['max_tokens'] === 13000, 'typo anthropic opus-4-8 explicit High: adaptive thinking on + effort high', json_encode([$b['thinking'] ?? null, $b['max_tokens']]));
check(args_of()['timeout'] === 90, 'typo anthropic High: 90 s timeout');

cd_reset();
cd_http_reply(200, typo_reply_anthropic());
cd_call('call_anthropic_for_typos', BODY_TEXT, 'k', 'claude-opus-4-8', 1000);
$b = body_of();
check(!isset($b['thinking']) && ($b['output_config']['effort'] ?? '') === 'low', 'typo anthropic opus-4-8 Auto: effort low, thinking left off');

cd_reset();
cd_http_reply(200, typo_reply_anthropic());
cd_call('call_anthropic_for_typos', BODY_TEXT, 'k', 'claude-haiku-4-5', 1000, ['effort' => '', 'explicit' => true]);
$b = body_of();
check(!isset($b['output_config']['effort']) && !isset($b['thinking']) && $b['max_tokens'] === 1000, 'typo anthropic haiku-4-5: no effort, no thinking, no headroom');

/* ---------------------------------------- a typo check uses the settings --- */
cd_reset();
update_option('ogm_eqa_settings', ['provider' => 'anthropic', 'anthropic_api_key' => 'ak', 'anthropic_model' => 'claude-sonnet-5-5', 'anthropic_effort' => 'max', 'post_types' => ['post'], 'max_output_tokens' => 800]);
cd_add_post(['ID' => 7, 'post_title' => 'Title here', 'post_content' => '<p>Body text teh end.</p>', 'post_type' => 'post']);
cd_http_reply(200, typo_reply_anthropic());
cd_call('run_typos', 7, 0, '', 0);
$b = body_of();
$low = cd_call('effort_request_options', 'low', 'scan');
check(($b['output_config']['effort'] ?? '') === 'low' && $b['max_tokens'] === 2800 && args_of()['timeout'] === $low['timeout'] && !isset($b['thinking']), 'typo check: saved Max effort is for notes — typos send low, 800+2000 cap, the Low timeout, no thinking param on Claude 5', json_encode([$b['output_config']['effort'] ?? null, $b['max_tokens'], args_of()['timeout']]));
check(strpos($b['messages'][0]['content'], "Today's date: " . gmdate('F j, Y') . "\n\nTITLE:") === 0, 'typo check: today\'s date leads the input', substr($b['messages'][0]['content'], 0, 40));

/* ------------------------------------------------ Editor's Notes requests --- */
function notes_reply_openai() { return ['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"notes":[]}']]]], 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]]; }
$story = str_repeat('<p>This is a reasonably long paragraph of news copy that says several things about the topic at hand.</p>', 4);
cd_reset();
update_option('ogm_eqa_settings', ['provider' => 'openai', 'openai_api_key' => 'k', 'openai_model' => 'gpt-6-luna', 'openai_effort' => '', 'notes_enabled' => 1, 'post_types' => ['post']]);
$p = cd_add_post(['ID' => 9, 'post_title' => 'T', 'post_content' => $story, 'post_type' => 'post']);
cd_http_reply(200, notes_reply_openai());
$rec = cd_call('generate_editor_notes', $p, cd_call('settings'));
$b = body_of();
check(!is_wp_error($rec) && ($b['reasoning']['effort'] ?? '') === 'medium' && !isset($b['temperature']) && $b['max_output_tokens'] === 10000 && args_of()['timeout'] === 90, 'notes gpt-6-luna Auto: medium, 4000+6000 cap, 90 s', is_wp_error($rec) ? $rec->get_error_message() : json_encode([$b['reasoning'] ?? null, $b['max_output_tokens'], args_of()['timeout']]));
check(is_array($rec) && $rec['effort'] === 'medium', 'notes record stores the effort used');

cd_reset();
update_option('ogm_eqa_settings', ['provider' => 'openai', 'openai_api_key' => 'k', 'openai_model' => 'gpt-6-luna', 'openai_effort' => 'max', 'notes_enabled' => 1, 'post_types' => ['post']]);
cd_add_post(['ID' => 9, 'post_title' => 'T', 'post_content' => $story, 'post_type' => 'post']);
cd_http_reply(200, notes_reply_openai());
cd_call('generate_editor_notes', get_post(9), cd_call('settings'));
check(args_of()['timeout'] === 170 && body_of()['max_output_tokens'] === 36000, 'notes Max: 170 s timeout, 4000+32000 cap');

cd_reset();
update_option('ogm_eqa_settings', ['provider' => 'anthropic', 'anthropic_api_key' => 'k', 'anthropic_model' => 'claude-haiku-5-5', 'anthropic_effort' => '', 'notes_enabled' => 1, 'post_types' => ['post']]);
cd_add_post(['ID' => 9, 'post_title' => 'T', 'post_content' => $story, 'post_type' => 'post']);
cd_http_reply(200, ['stop_reason' => 'end_turn', 'content' => [['type' => 'thinking', 'thinking' => ''], ['type' => 'text', 'text' => '{"notes":[]}']], 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]]);
$rec = cd_call('generate_editor_notes', get_post(9), cd_call('settings'));
$b = body_of();
check(!is_wp_error($rec) && ($b['output_config']['effort'] ?? '') === 'medium' && !isset($b['temperature']) && $b['max_tokens'] === 10000, 'notes haiku-5-5 Auto: effort medium, no temperature, a thinking block before the text is skipped', is_wp_error($rec) ? $rec->get_error_message() : json_encode($b['output_config']['effort'] ?? null));

/* 2.12.4: the newest names get the levels their docs accept (`none` is a 400). */
foreach (['gpt-6.2-sol', 'gpt-6.2-astra', 'gpt-6.3-astra'] as $m) check(levels('openai', $m) === $NO_NONE, "levels: $m, no none", json_encode(levels('openai', $m)));
foreach (['claude-opus-5-6', 'claude-sonnet-5-6'] as $m) check(levels('anthropic', $m) === $CLAUDE5, "levels: $m, all five", json_encode(levels('anthropic', $m)));

/* ------------------------------------------------------------- saving --- */
cd_reset();
function save_effort($p, $model, $effort) {
    $out = cd_call('sanitize_settings', ['provider' => $p, $p . '_model' => $model, $p . '_effort' => $effort]);
    return $out[$p . '_effort'];
}
check(save_effort('openai', 'gpt-5.5', 'max') === 'xhigh', 'save: Max on gpt-5.5 is stored as Extra high');
check(save_effort('openai', 'gpt-6-astra', 'none') === 'low', 'save: None on gpt-6-astra is stored as Low');
check(save_effort('openai', 'gpt-6-luna', 'xhigh') === 'xhigh', 'save: Extra high on gpt-6-luna kept');
check(save_effort('openai', 'gpt-4o-mini', 'high') === '', 'save: a model without effort stores Auto');
check(save_effort('anthropic', 'claude-haiku-5-5', 'XHIGH') === 'xhigh', 'save: value is lowercased');
check(save_effort('anthropic', 'claude-haiku-5-5', 'ultra') === '', 'save: unknown level → Auto');
check(save_effort('anthropic', 'claude-haiku-5-5', '') === '', 'save: Auto kept');
$out = cd_call('sanitize_settings', ['provider' => 'openai']);
check($out['openai_effort'] === '' && $out['anthropic_effort'] === '', 'save: missing fields (disabled select) → Auto');
$d = cd_call('defaults');
check($d['openai_model'] === 'gpt-6-luna' && $d['anthropic_model'] === 'claude-haiku-5-5' && $d['openai_effort'] === '', 'defaults: recommended models, Auto effort');

/* ------------------------------------------------------------- prices --- */
function price($m) { return cd_call('price_for', $m); }
check(price('gpt-6-luna') === ['in' => 0.10, 'out' => 0.50] && price('gpt-6-luna-2026-10-01') === ['in' => 0.10, 'out' => 0.50], 'price: gpt-6-luna (+ dated snapshot)');
check(price('gpt-5.6-luna') === ['in' => 0.20, 'out' => 1.20] && price('gpt-5-mini') === ['in' => 0.25, 'out' => 2.00] && price('gpt-5.4-mini') === ['in' => 0.75, 'out' => 4.50], 'price: longest prefix picks the right GPT-5 tier');
check(price('claude-haiku-5-5') === ['in' => 0.10, 'out' => 0.50] && price('claude-sonnet-5-5') === ['in' => 2.00, 'out' => 10.00] && price('claude-opus-5-5') === ['in' => 4.00, 'out' => 20.00], 'price: Claude 5.5 models');
check(price('claude-opus-4-7') === ['in' => 5.00, 'out' => 25.00] && price('claude-fable-5-2') === ['in' => 8.00, 'out' => 40.00] && price('claude-fable-5-1') === ['in' => 10.00, 'out' => 50.00], 'price: Opus 4.7, Fable 5.2 vs 5.1');
// 2.12.4: prices re-read from both providers' price pages on 2026-12-23.
check(price('gpt-6.3-astra') === ['in' => 8.00, 'out' => 40.00] && price('gpt-6.2-astra') === ['in' => 8.00, 'out' => 40.00] && price('gpt-6-astra') === ['in' => 10.00, 'out' => 50.00], 'price: GPT-6.2 and 6.3 Astra have their own price, not the lower fallback', json_encode([price('gpt-6.3-astra'), price('gpt-6.2-astra')]));
check(price('gpt-6.2-sol') === ['in' => 2.00, 'out' => 10.00] && price('gpt-6.2-sol-2026-12-01') === ['in' => 2.00, 'out' => 10.00], 'price: GPT-6.2 Sol (+ dated snapshot)', json_encode(price('gpt-6.2-sol')));
check(price('gpt-5.6-sol') === ['in' => 5.00, 'out' => 30.00], 'price: GPT-5.6 Sol', json_encode(price('gpt-5.6-sol')));
check(price('claude-opus-5-6') === ['in' => 4.00, 'out' => 20.00] && price('claude-opus-5') === ['in' => 5.00, 'out' => 25.00], 'price: Opus 5.6 has its own price, not Opus 5\'s', json_encode(price('claude-opus-5-6')));
check(price('claude-sonnet-5-6') === ['in' => 2.00, 'out' => 10.00], 'price: Sonnet 5.6');
check(cd_call('cost_micros', 'gpt-6.3-astra', 10000, 3000) === 200000, 'cost: gpt-6.3-astra 10k in + 3k out = $0.20, what the budget counts');
check(price('gpt-5.5-pro') === null && price('gpt-5-pro-2025-10-06') === null, 'price: -pro never inherits the base model price');
check(cd_call('cost_micros', 'gpt-6-luna', 10000, 3000) === 2500, 'cost: gpt-6-luna 10k in + 3k out = $0.0025');

/* --------------------------------------------------- model list ranking --- */
$oai = ['gpt-6-astra', 'gpt-6.1-sol', 'gpt-6.1-terra', 'gpt-6-sol', 'gpt-6-luna', 'gpt-5.6-sol', 'gpt-5.6-terra', 'gpt-5.6-luna',
    'gpt-5.5', 'gpt-5.4', 'gpt-5.4-mini', 'gpt-5.4-nano', 'gpt-5.2', 'gpt-5.1', 'gpt-5', 'gpt-5-mini', 'gpt-5-nano', 'o3',
    'gpt-4.1', 'gpt-4.1-mini', 'gpt-4o', 'gpt-4o-mini', 'gpt-4o-mini-2024-07-18', 'gpt-6-luna-2026-10-01'];
$r = cd_call('rank_openai_models', $oai);
check(count($r) === 12, 'rank openai: capped at 12', (string)count($r));
check($r[0] === 'gpt-6.1-sol' || $r[0] === 'gpt-6-astra', 'rank openai: newest flagship first', $r[0]);
check(in_array('gpt-6-luna', $r, true) && !in_array('gpt-6-luna-2026-10-01', $r, true), 'rank openai: recommended kept, its dated snapshot collapsed');
check(in_array('gpt-5.6-luna', $r, true) && in_array('gpt-5.4-mini', $r, true) && in_array('gpt-5.4-nano', $r, true), 'rank openai: newest low-cost models survive the cap', json_encode($r));
check(array_search('gpt-6-luna', $r, true) < array_search('gpt-5.6-sol', $r, true), 'rank openai: newer generation sorts before older');

$ant = ['claude-fable-5-2', 'claude-fable-5-1', 'claude-fable-5', 'claude-opus-5-5', 'claude-opus-5', 'claude-opus-4-8', 'claude-opus-4-7',
    'claude-opus-4-6', 'claude-opus-4-5-20251101', 'claude-sonnet-5-5', 'claude-sonnet-5', 'claude-sonnet-4-6', 'claude-sonnet-4-5-20250929',
    'claude-haiku-5-5', 'claude-haiku-4-5-20251001'];
$r = cd_call('rank_anthropic_models', $ant);
check(count($r) === 12 && $r[0] === 'claude-fable-5-2', 'rank anthropic: 12, Fable first', json_encode($r));
check(in_array('claude-haiku-5-5', $r, true) && in_array('claude-haiku-4-5-20251001', $r, true), 'rank anthropic: Haiku models survive the cap', json_encode($r));

/* ------------------------------------------------ fetch: filters + caps --- */
cd_reset();
$GLOBALS['cd_get'] = ['code' => 200, 'body' => json_encode(['data' => array_map(function ($id) { return ['id' => $id]; },
    ['gpt-6-luna', 'gpt-5.5-pro', 'gpt-5.1-codex', 'gpt-5-chat-latest', 'chatgpt-4o-latest', 'o3-deep-research', 'computer-use-preview', 'gpt-image-2', 'gpt-4o-mini', 'text-embedding-3-small', 'o3'])])];
$ids = cd_call('fetch_openai_models', 'k');
check($ids === ['gpt-6-luna', 'gpt-4o-mini', 'o3'], 'fetch openai: pro / codex / chat-latest / chatgpt / research / image / embedding filtered', json_encode($ids));

$GLOBALS['cd_get'] = ['code' => 200, 'body' => json_encode(['data' => [
    ['id' => 'claude-haiku-5-5', 'capabilities' => ['effort' => ['supported' => true, 'low' => ['supported' => true], 'medium' => ['supported' => true], 'high' => ['supported' => true], 'xhigh' => ['supported' => false], 'max' => ['supported' => true]]]],
    ['id' => 'claude-haiku-4-5-20251001', 'capabilities' => ['effort' => ['supported' => false]]],
    ['id' => 'claude-opus-5-5'],
]])];
$live = null;
$ids = (new ReflectionMethod('OGM_Editorial_QA', 'fetch_anthropic_models'))->invokeArgs(null, ['k', &$live]);
check($ids === ['claude-haiku-5-5', 'claude-haiku-4-5-20251001', 'claude-opus-5-5'], 'fetch anthropic: ids');
check($live === ['claude-haiku-5-5' => ['low', 'medium', 'high', 'max'], 'claude-haiku-4-5-20251001' => []], 'fetch anthropic: live effort capabilities parsed (none recorded when absent)', json_encode($live));

/* ------------------------------------------------------ settings screen --- */
cd_reset();
update_option('ogm_eqa_settings', ['provider' => 'openai', 'openai_model' => 'gpt-5.5', 'openai_effort' => 'xhigh']);
ob_start(); cd_call('render_provider_section', cd_call('settings'), 'openai'); $html = ob_get_clean();
check(strpos($html, '>gpt-6-luna — recommended<') !== false, 'screen: recommended tag on the model option');
check(preg_match('/<select id="ogm-eqa-openai-effort"[^>]*>(.*?)<\/select>/s', $html, $sel) === 1, 'screen: effort select rendered');
$opts = isset($sel[1]) && preg_match_all('/value="([^"]*)"/', $sel[1], $mm) ? $mm[1] : [];
check($opts === ['', 'none', 'low', 'medium', 'high', 'xhigh'], 'screen: effort options = Auto + what gpt-5.5 accepts', json_encode($opts));
check(strpos($sel[1] ?? '', "value=\"xhigh\" selected='selected'>Extra high<") !== false, 'screen: saved Extra high selected');
check(preg_match('/data-effort-map="([^"]*)"/', $html, $mp) === 1 && (json_decode(html_entity_decode($mp[1]), true)['gpt-6-luna'] ?? null) === $FULL_OAI, 'screen: per-model effort map embedded for the JS');

update_option('ogm_eqa_settings', ['provider' => 'anthropic', 'anthropic_model' => 'claude-haiku-4-5', 'anthropic_effort' => '']);
ob_start(); cd_call('render_provider_section', cd_call('settings'), 'anthropic'); $html = ob_get_clean();
check(preg_match('/<select id="ogm-eqa-anthropic-effort"[^>]* disabled>/', $html) === 1 && strpos($html, 'class="description ogm-eqa-effort-none">') !== false, 'screen: model without effort → disabled select + explanation shown');

ob_start(); cd_call('render_settings_sidebar', ['provider' => 'openai', 'openai_model' => 'gpt-6-luna', 'openai_effort' => 'xhigh'] + cd_call('defaults')); $side = ob_get_clean();
check(strpos($side, '<span class="label">Effort (notes)</span><span class="value">Extra high</span>') !== false, 'sidebar: Effort row, for notes');
check(strpos($side, 'Auto-scan') === false && strpos($side, '<span class="label">Limit</span><span class="value">3 per post / 20 min</span>') !== false, 'sidebar: Limit row replaces Auto-scan', $side);

cd_done('effort_test');
