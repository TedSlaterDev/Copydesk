<?php
/**
 * Fixes from the review of 2.0 + 2.1 (2.1.1): a part can't be replayed with
 * an older check id; suggested-wording guards see decimals, HTML entities,
 * invisible characters, more contact phrasings and more quote marks; a run
 * the host killed shows as an error, not as the older result; a click while
 * another check's part holds the lock attaches instead of being counted for
 * nothing; a replaced job that had already finished is still billed; a
 * registered default doesn't make a fresh site look like a 1.x upgrade; an
 * old CRLF copy of the 1.x built-in prompt counts as the default; uninstall
 * cleans every site of a network; the limit's retry time is never early.
 * Run: php tests/unit/review_test.php   (or bash tests/run.sh)
 */
require dirname(__DIR__) . '/bootstrap.php';

const STORY = "<p>The council voted 5-2 on Tuesday to approve the $4.5 million parking ordinance, according to meeting minutes released Wednesday.</p>\n<p>The new fee starts in March and applies to every downtown meter, officials said at the meeting.</p>\n<p>“This is long overdue,” Mayor Jane Doe said, adding that revenue would go to street repairs.</p>";
function story(array $over = []) { return cd_add_post($over + ['ID' => 42, 'post_title' => 'Council approves parking fee', 'post_content' => STORY, 'post_type' => 'post', 'post_status' => 'draft']); }
function setup(array $s = []) {
    cd_reset();
    update_option('ogm_eqa_db_version', '2');
    update_option('ogm_eqa_settings', $s + ['provider' => 'openai', 'openai_api_key' => 'k', 'openai_model' => 'gpt-6-luna',
        'anthropic_api_key' => 'ak', 'anthropic_model' => 'claude-haiku-5-5', 'notes_enabled' => 1, 'post_types' => ['post']]);
}
function typos_ok() { return ['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"issues":[]}']]]], 'usage' => ['input_tokens' => 100, 'output_tokens' => 10]]; }
function start($id = 42) { return cd_ajax('ajax_check', ['nonce' => 'n', 'post_id' => $id]); }
function part($part, $check_id, $id = 42) { return cd_ajax('ajax_check_' . $part, ['nonce' => 'n', 'post_id' => $id, 'check_id' => $check_id]); }
function status($id = 42) { return cd_ajax('ajax_check_status', ['nonce' => 'n', 'post_id' => $id]); }
function checks($id = 42) { $c = get_post_meta($id, '_ogm_eqa_checks', true); return is_array($c) ? $c : []; }
function sent() { return count($GLOBALS['cd_http_log']); }
function nums($text) { return cd_call('story_numbers', '', [$text]); }
/** A drafted paragraph through clean_wording() (2.9.0: a paragraph to add's rules, the only ones left): [kept text or '', why]. */
function wording($w) { $why = 'unset'; $args = [$w, &$why]; $out = (new ReflectionMethod('OGM_Editorial_QA', 'clean_wording'))->invokeArgs(null, $args); return [$out, $why]; }
/** Numbers a kept draft has that the story doesn't (flagged for the writer). */
function flagged($w) { return cd_call('unlisted_numbers', $w, nums(strip_tags(STORY))); }

/* ================================================ run once per check === */
setup(['notes_enabled' => 0]);
story();
cd_http_reply(200, typos_ok());
$a = start()['payload']['data']['check_id'];
check(part('typos', $a)['payload']['success'] === true, 'replay: check A runs its typo part');
story(['post_content' => STORY . "\n<p>One more paragraph about the meters.</p>"]);
cd_http_reply(200, typos_ok());
$b = start()['payload']['data']['check_id'];
check($b !== '' && $b !== $a && part('typos', $b)['payload']['success'] === true && count(checks()) === 2, 'replay: check B (new text) runs its typo part');
$n = sent();
$refused = 0;
for ($i = 0; $i < 6; $i++) {
    $r = part('typos', $i % 2 ? $b : $a);
    if ($r['status'] === 409) $refused++;
}
check($refused === 6 && sent() === $n, 'replay: alternating A, B, A, B… is refused every time and sends nothing', "refused $refused, sent " . (sent() - $n));
check(strpos(part('typos', $a)['payload']['data']['message'], 'expired') !== false, 'replay: an older check reads as expired once a newer one includes the part');

// Two tabs: A starts, B starts, then A's part arrives — only B's runs.
setup(['notes_enabled' => 0]);
story();
$a = start()['payload']['data']['check_id'];
$b = start()['payload']['data']['check_id'];
$n = sent();
check(part('typos', $a)['status'] === 409 && sent() === $n, 'two tabs: the older check\'s part is refused once a newer check includes it');
cd_http_reply(200, typos_ok());
check(part('typos', $b)['payload']['success'] === true && sent() === $n + 1, 'two tabs: the newer check\'s part runs');

// A newer check that doesn't include the part (typos reused) leaves it alone.
setup();
story();
cd_http_reply(200, typos_ok());
cd_http_reply(200, ['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"notes":[]}']]]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
$a = start()['payload']['data'];
check($a['parts']['typos'] === 'run' && part('typos', $a['check_id'])['payload']['success'] === true, 'mixed: A runs typos');
$b = start()['payload']['data'];
check($b['parts']['typos'] === 'reuse' && $b['parts']['notes'] === 'run', 'mixed: B reuses typos, runs notes');
check(part('notes', $a['check_id'])['status'] === 409, 'mixed: A\'s notes part is refused (B includes notes)');
check(part('typos', $a['check_id'])['status'] === 409 && strpos(part('typos', $a['check_id'])['payload']['data']['message'], 'already run') !== false, 'mixed: A\'s typo part still can\'t run twice');

/* ========================================== wording: numbers as tokens === */
// (2.9.0: drafts are flagged, never dropped, for a number the story doesn't
// have — the 2.1 rule that dropped them went with the jobs that used it.)
check(flagged('The plan costs $5.4 million, according to city records released this week.') === ['5.4'], 'numbers: $5.4 million is flagged when the story says $4.5 million');
check(flagged('The plan costs $4.5 million, according to city records released this week.') === [], 'numbers: $4.5 million isn\'t');
check(flagged('Turnout had been 2.4% a year earlier, the city clerk said on Tuesday.') === ['2.4'], 'numbers: 2.4% is flagged (the story has a 2 and a 4, not 2.4)');
check(flagged('The ordinance passed 5-2 after a long debate at the meeting on Tuesday.') === [], 'numbers: 5-2 isn\'t');

/* ======================================== wording: entities, invisibles === */
$cases = [
    'Doe said &ldquo;we will double the fee&rdquo; at the meeting.' => ['named curly quotes', 'quote'],
    'Doe said &quot;we will double the fee&quot; at the meeting.'   => ['&quot;', 'quote'],
    'Doe said &#8220;we will double the fee&#8221; at the meeting.' => ['numeric curly quotes', 'quote'],
    'Doe said &amp;ldquo;we will double the fee&amp;rdquo; at the meeting.' => ['double-encoded quotes', 'quote'],
    'Doe didn&rsquo;t respond to questions about the fee on Tuesday.'          => ['&rsquo; contact claim', 'contact'],
    'Doe did&nbsp;not respond to questions about the fee on Tuesday.'          => ['&nbsp; contact claim', 'contact'],
    "Doe did\u{00A0}not respond to questions about the fee on Tuesday."        => ['raw NBSP contact claim', 'contact'],
    "Doe didn\u{200B}’t respond to questions about the fee on Tuesday."        => ['zero-width space in a contact claim', 'contact'],
];
foreach ($cases as $w => [$what, $code]) {
    check(wording($w) === ['', $code], "entities: dropped ($what)", json_encode(wording($w)));
}
[$kept] = wording('The AT&amp;T store on Main Street will lose about a dozen parking spaces.');
check($kept === 'The AT&T store on Main Street will lose about a dozen parking spaces.', 'entities: an entity that\'s fine is decoded, and the wording kept', $kept);
[$kept] = wording('The fee rises to &#57;&#57; cents an hour at every downtown meter.');
check($kept !== '' && flagged($kept) === ['99'], 'entities: a number written as entities is decoded, then flagged (2.9.0: never dropped)', $kept);
check(wording('Doe said ＂we will double the fee＂ at the meeting on Tuesday.') === ['', 'quote'] && wording('Doe said „we will double the fee‟ at the meeting on Tuesday.') === ['', 'quote'], 'quotes: fullwidth and low-9 double quotes are dropped');
check(wording("Doe's office said the fee will help the city's repairs.")[0] !== '', 'quotes: apostrophes are fine');

// What's shown (and copied) is exactly what was checked: a stored entity stays literal.
setup();
story();
update_post_meta(42, '_ogm_eqa_notes', ['notes' => [['type' => 'question', 'paragraph' => 1, 'note' => 'Say what it costs.', 'why' => 'Readers ask.', 'wording' => 'Doe said &ldquo;no&rdquo; to the plan on Tuesday.']], 'gmt' => gmdate('Y-m-d H:i:s'), 'hash' => 'h', 'order' => 'rank', 'wording' => 1, 'paragraphs' => 3]);
$html = cd_call('render_notes_html', 42);
check(strpos($html, '&amp;ldquo;no&amp;rdquo;') !== false && strpos($html, '&ldquo;no') === false, 'render: wording is escaped as text (an entity in it is never turned into a quote mark)', $html);

/* ===================== notes in three sections: Top 3, then Additional (≤5) === */
setup();
story();
$eight = [];
foreach (['verify', 'question', 'perspective', 'context', 'question', 'source', 'context', 'perspective'] as $i => $t) {
    $eight[] = ['type' => $t, 'paragraph' => 1, 'note' => 'Note number ' . ($i + 1) . '.', 'why' => 'Why ' . ($i + 1) . '.', 'wording' => ''];
}
$rec = ['notes' => $eight, 'gmt' => gmdate('Y-m-d H:i:s'), 'hash' => 'h', 'order' => 'rank', 'wording' => 1, 'paragraphs' => 3, 'cost' => 800];
update_post_meta(42, '_ogm_eqa_notes', $rec);
$html = cd_call('render_notes_html', 42);
$lists = explode('<h3 class="ogm-eqa-section-title ogm-eqa-notes-more">Additional notes</h3>', $html);
check(count($lists) === 2, 'sections: one "Additional notes" heading', $html);
check(substr_count($lists[0], 'class="ogm-eqa-note ') === 3 && strpos($lists[0], 'Note number 1.') < strpos($lists[0], 'Note number 3.') && strpos($lists[0], 'Note number 4.') === false, 'sections: the top three, in rank order, before it');
check(substr_count($lists[1], 'class="ogm-eqa-note ') === 5 && strpos($lists[1], 'Note number 4.') !== false && strpos($lists[1], 'Note number 8.') !== false, 'sections: notes 4–8 under Additional notes');
check(strpos($html, 'Most important first.') === false && strpos($html, 'ogm-eqa-disclaimer') < strpos($html, 'Note number 1.') && strrpos($html, 'ogm-eqa-foot') > strpos($html, 'Note number 8.'), 'sections: disclaimer first, footer last, no order line');
$rec['notes'] = array_slice($eight, 0, 3);
update_post_meta(42, '_ogm_eqa_notes', $rec);
check(strpos(cd_call('render_notes_html', 42), 'Additional notes') === false, 'sections: three notes — no Additional notes heading');
$rec['notes'] = array_slice($eight, 0, 4);
update_post_meta(42, '_ogm_eqa_notes', $rec);
$parts = explode('Additional notes</h3>', cd_call('render_notes_html', 42));
check(count($parts) === 2 && substr_count($parts[1], 'class="ogm-eqa-note ') === 1, 'sections: four notes — one under Additional notes');
ob_start(); cd_call('render_meta_box', get_post(42)); $box = ob_get_clean();
check(strpos($box, '<h3 class="ogm-eqa-section-title">Typos &amp; grammar <span class="ogm-eqa-section-badge">') !== false && strpos($box, '<h3 class="ogm-eqa-section-title">Editor’s Notes <span class="ogm-eqa-section-badge"></span></h3>') !== false, 'sections: the box titles — Typos & grammar, Editor’s Notes (2.2.0)');
check(count(cd_call('build_notes', array_map(function ($i) { return ['type' => 'context', 'paragraph' => 0, 'note' => "Add background point $i to the story.", 'why' => 'Context.', 'wording' => '']; }, range(1, 10)), ['A paragraph.'])) === 5, 'sections: a new record keeps at most 5 notes (2.9.0: 2.1\'s 8 went with its jobs; a stored record of 8 still shows 3 + 5, above)');

/* ================================================ wording: contact claims === */
$drop = [
    'Doe has yet to respond to questions about the fee.',
    'Doe was not immediately available to comment on the fee.',
    'The authority wasn’t immediately available for comment on the fee Tuesday.',
    'Doe has not commented publicly on the lawsuit so far.',
    'A spokesperson for Doe declined to discuss the new fee.',
    'A spokesperson for Doe declined to elaborate on the plan.',
    'Messages left with the mayor’s office on Monday were not returned.',
    'Calls to the city parking authority went unanswered on Tuesday.',
    'Emails to the parking authority weren’t answered by Tuesday evening.',
];
foreach ($drop as $w) check(wording($w) === ['', 'contact'], "contact: dropped — $w", json_encode(wording($w)));
$keep = [
    'The governor declined to sign the parking bill on Tuesday.',
    'Police contacted the family of the driver early on Monday.',
    'Several questions about the city budget remain unanswered for now.',
    'The ballots were not returned by the county deadline last week.',
    'The council is not available to meet again until next month.',
];
foreach ($keep as $w) check(wording($w)[0] !== '', "contact: kept — $w", json_encode(wording($w)));

/* ======================================== a run the host cut off === */
setup(['provider' => 'anthropic']);
story();
update_post_meta(42, '_ogm_eqa_report', '1. "teh" → "the"');
update_post_meta(42, '_ogm_eqa_issue_count', 1);
update_post_meta(42, '_ogm_eqa_scanned_hash', 'older');
update_post_meta(42, '_ogm_eqa_typos_run', ['id' => 'aaaa', 'done' => false]);
set_transient('ogm_eqa_typos_lock_42', 'aaaa', 300);
$st = status()['payload']['data'];
check($st['typos']['pending'] === true && $st['typos']['status'] === 'issues', 'cut off: while its lock holds, the run is still pending');
delete_transient('ogm_eqa_typos_lock_42');
$st = status()['payload']['data'];
check($st['typos']['pending'] === false && $st['typos']['status'] === 'error' && strpos($st['typos']['html'], 'stopped before it finished') !== false, 'cut off: once the lock is gone, the box shows an error, not the older report', json_encode($st['typos']));
check(get_post_meta(42, '_ogm_eqa_typos_run', true) === ['id' => 'aaaa', 'done' => true], 'cut off: the run is closed');
$d = start()['payload']['data'];
check($d['parts']['typos'] === 'run', 'cut off: the next click runs the typo part again');
// PHP was in fact still going and finishes: its result replaces the error.
cd_call('apply_scan_result', 42, ['provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'hash' => 'h2', 'sig' => '', 'user_id' => 1, 'check_id' => 'aaaa'], ['report' => '1. "recieve" → "receive"', 'input_tokens' => 5, 'output_tokens' => 5]);
check(get_post_meta(42, '_ogm_eqa_error', true) === '' && status()['payload']['data']['typos']['status'] === 'issues', 'cut off: a result that arrives after all clears the error');
// A background job keeps it pending (the job finishes it), lock or not.
update_post_meta(42, '_ogm_eqa_typos_run', ['id' => 'bbbb', 'done' => false]);
update_post_meta(42, '_ogm_eqa_scan_job', ['id' => 'resp_1', 'hash' => 'h', 'model' => 'gpt-6-luna', 'check_id' => 'bbbb', 'started' => time()]);
check(cd_call('part_state', 42, 'typos')['pending'] === true && get_post_meta(42, '_ogm_eqa_error', true) === '', 'cut off: not while a background job holds the run');
delete_post_meta(42, '_ogm_eqa_scan_job');
// Notes too.
update_post_meta(42, '_ogm_eqa_notes_run', ['id' => 'cccc', 'done' => false]);
$st = status()['payload']['data'];
check($st['notes']['status'] === 'error' && strpos($st['notes']['html'], 'stopped before it finished') !== false, 'cut off: notes show the error too', json_encode($st['notes']));

/* =========================== a click while another part holds the lock === */
setup();
story();
$s = cd_call('settings');
update_post_meta(42, '_ogm_eqa_scan_job', ['id' => 'resp_x', 'hash' => 'older-text', 'model' => 'gpt-6-luna', 'check_id' => 'xxxx', 'started' => time()]);
update_post_meta(42, '_ogm_eqa_typos_run', ['id' => 'xxxx', 'done' => false]);
update_post_meta(42, '_ogm_eqa_notes_job', ['id' => 'resp_y', 'hash' => 'older-text', 'model' => 'gpt-6-luna', 'check_id' => 'xxxx', 'started' => time()]);
update_post_meta(42, '_ogm_eqa_notes_run', ['id' => 'xxxx', 'done' => false]);
set_transient('ogm_eqa_typos_lock_42', 'xxxx', 300);
set_transient('ogm_eqa_notes_lock_42', 'xxxx', 300);
check(cd_call('typos_decision', get_post(42), $s) === 'attach' && cd_call('notes_decision', get_post(42), $s) === 'attach', 'busy: while another check\'s part holds the lock, a new click attaches (not counted)');
$d = start()['payload']['data'];
check($d['check_id'] === '' && !checks(), 'busy: nothing counted');
delete_transient('ogm_eqa_typos_lock_42');
delete_transient('ogm_eqa_notes_lock_42');
check(cd_call('typos_decision', get_post(42), $s) === 'run' && cd_call('notes_decision', get_post(42), $s) === 'run', 'busy: once the lock is free, a job for older text is replaced (run)');

/* ================================== a replaced job that already finished === */
setup();
cd_http_reply(200, ['id' => 'resp_1', 'status' => 'completed', 'usage' => ['input_tokens' => 500, 'output_tokens' => 50]]);
$u = cd_call('openai_cancel', 'k', 'resp_1');
check($u['input_tokens'] === 500 && $u['output_tokens'] === 50, 'cancel: a job that had already finished still reports its usage (the caller claimed it)', json_encode($u));
cd_http_reply(200, ['id' => 'resp_2', 'status' => 'in_progress', 'usage' => null]);
$u = cd_call('openai_cancel', 'k', 'resp_2');
check($u['input_tokens'] === 0 && $u['output_tokens'] === 0, 'cancel: nothing to record while it still runs');

/* ===================== a registered default isn't a sign of an old install === */
cd_reset();
$GLOBALS['cd_filters']['default_option_ogm_eqa_settings'] = function ($v) { return OGM_Editorial_QA::defaults(); };
check(get_option('ogm_eqa_settings') !== false, 'harness: like WP, get_option() with no default returns a registered default');
cd_call('maybe_upgrade_version');
check(get_option('ogm_eqa_notes_off_default') === false && get_option('ogm_eqa_version') === OGM_EQA_VERSION, 'fresh site (e.g. a network subsite, no activation hook): not treated as a 1.x upgrade — notes keep the new-site default');
cd_reset();
update_option('ogm_eqa_settings', ['provider' => 'openai']);
cd_call('maybe_upgrade_version');
check(get_option('ogm_eqa_notes_off_default') === false && get_option('ogm_eqa_settings') === ['provider' => 'openai'], 'a 1.x site updated straight to 2.9.0 (saved settings, no notes choice): 2.0.0\'s notes-off step is gone, so notes are on');

/* ============================ an old CRLF copy of the 1.x built-in prompt === */
$old = rtrim(file_get_contents(dirname(__DIR__) . '/fixtures/typo-prompt-1.x.txt'), "\n");
$crlf = str_replace("\n", "\r\n", $old);
check(cd_call('custom_prompt', $crlf, OGM_Editorial_QA::default_typo_instructions()) === '', 'old prompt: a CRLF copy of the 1.x default counts as the default');
check(cd_call('custom_prompt', $old, OGM_Editorial_QA::default_typo_instructions()) === '', 'old prompt: so does a plain copy');
$v20 = rtrim(file_get_contents(dirname(__DIR__) . '/fixtures/typo-prompt-2.0.txt'), "\n");
check(cd_call('custom_prompt', str_replace("\n", "\r\n", $v20), OGM_Editorial_QA::default_typo_instructions()) === '', 'old prompt: and a copy of the 2.0 default');
check(cd_call('custom_prompt', $old . "\nAlso flag the word 'irregardless'.", OGM_Editorial_QA::default_typo_instructions()) !== '', 'old prompt: an edited copy is still custom');
setup(['custom_instructions' => $crlf]);
check(cd_call('typo_instructions') === OGM_Editorial_QA::default_typo_instructions(), 'old prompt: the site runs the current default (grammar scope, TK rule)');

/* =================================================== the limit's retry time === */
setup();
story();
$now = time();
update_post_meta(42, '_ogm_eqa_checks', [
    ['id' => str_repeat('1', 32), 't' => $now - 100, 'u' => 1, 'parts' => ['typos']],
    ['id' => str_repeat('2', 32), 't' => $now - 50, 'u' => 1, 'parts' => ['typos']],
    ['id' => str_repeat('3', 32), 't' => $now - 10, 'u' => 1, 'parts' => ['typos']],
]);
$lim = cd_call('limit_state', 42, cd_call('settings'), 1);
$retry = $now - 100 + 1200;
$shown = (int) ceil($retry / 60) * 60;
check($lim['retry_at_local'] === gmdate(gmdate('Y-m-d', $shown) === gmdate('Y-m-d', $now) ? 'g:i a' : 'M j, g:i a', $shown), 'limit: the time shown is rounded up to the minute (never before the check is allowed)', $lim['retry_at_local']);
check($lim['retry_at_gmt'] === gmdate('Y-m-d H:i:s', $retry) && $lim['retry_in'] >= 1099 && $lim['retry_in'] <= 1100, 'limit: the exact retry time and countdown are unchanged');

/* ======================================================= network uninstall === */
$GLOBALS['cd_blog'] = 1;
$GLOBALS['cd_uninstall'] = [];
// Defined only now (a conditional declaration isn't hoisted), so the
// sections above run without multisite or Action Scheduler.
if (!function_exists('is_multisite')) {
    function is_multisite() { return true; }
    function get_sites($a = []) { $GLOBALS['cd_uninstall'][] = ['get_sites', $a]; return [1, 2, 3]; }
    function switch_to_blog($id) { $GLOBALS['cd_blog'] = (int)$id; $GLOBALS['wpdb']->prefix = $id == 1 ? 'wp_' : 'wp_' . $id . '_'; $GLOBALS['wpdb']->options = $GLOBALS['wpdb']->prefix . 'options'; return true; }
    function restore_current_blog() { switch_to_blog(1); return true; }
    function delete_post_meta_by_key($k) { $GLOBALS['cd_uninstall'][] = ['meta', $GLOBALS['cd_blog'], $k]; return true; }
    function as_unschedule_all_actions($h) { $GLOBALS['cd_uninstall'][] = ['as', $GLOBALS['cd_blog'], $h]; }
}
$GLOBALS['wpdb'] = new class extends CD_Fake_WPDB {
    public $options = 'wp_options';
    public $queries = [];
    public function query($q) { $this->queries[] = [$GLOBALS['cd_blog'], $q]; return 1; }
};
$GLOBALS['cd_options'] = ['ogm_eqa_settings' => ['openai_api_key' => 'secret']];
define('WP_UNINSTALL_PLUGIN', 'copydesk/copydesk.php');
include dirname(__DIR__, 2) . '/uninstall.php';
$drops = array_values(array_filter($GLOBALS['wpdb']->queries, function ($q) { return strpos($q[1], 'DROP TABLE') !== false; }));
$tables = array_map(function ($q) { return preg_replace('/.*`([^`]+)`.*/', '$1', $q[1]); }, $drops);
check($tables === ['wp_ogm_eqa_costs', 'wp_2_ogm_eqa_costs', 'wp_3_ogm_eqa_costs'], 'network uninstall: every site\'s cost table is dropped', json_encode($tables));
$metaSites = array_values(array_unique(array_map(function ($e) { return $e[1]; }, array_filter($GLOBALS['cd_uninstall'], function ($e) { return $e[0] === 'meta' && $e[2] === '_ogm_eqa_notes'; }))));
check($metaSites === [1, 2, 3], 'network uninstall: every site\'s post meta is removed', json_encode($metaSites));
$gs = array_values(array_filter($GLOBALS['cd_uninstall'], function ($e) { return $e[0] === 'get_sites'; }));
check($gs && ($gs[0][1]['number'] ?? null) === 0 && ($gs[0][1]['fields'] ?? '') === 'ids', 'network uninstall: all sites, not the first 100', json_encode($gs));
check($GLOBALS['cd_blog'] === 1, 'network uninstall: back on the main site afterwards');

cd_done('review_test');
