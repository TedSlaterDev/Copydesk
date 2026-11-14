<?php
/**
 * Editor's Notes, ranked, with suggested wording (2.1.0): the prompt and
 * schema with the setting on and off, clean_wording()'s checks (one case per
 * rule, plus the keep cases), rendering and escaping, the "Most important
 * first." line, leftover [TK: …] blanks in the saved post (box + start /
 * status replies), the typo prompt's TK line, the setting, and a background
 * job started before 2.1.0.
 * Run: php tests/unit/wording_test.php   (or bash tests/run.sh)
 */
require dirname(__DIR__) . '/bootstrap.php';

$GLOBALS['cd_gets'] = [];
function wp_remote_get($url, $args = []) { $r = array_shift($GLOBALS['cd_gets']); return $r ?: new WP_Error('http_request_failed', 'none'); }

const STORY = "<p>The city council voted 5-2 on Tuesday to remove Mayor Jane Doe, who has led the city since 2019.</p>\n"
    . "<p>The vote followed a $4,000 audit of the mayor's travel spending.</p>\n"
    . "<p>“This is long overdue,” council member Sam Lee said.</p>";
function story_post(array $over = []) {
    return cd_add_post($over + ['ID' => 42, 'post_title' => 'Council removes mayor in 5-2 vote', 'post_content' => STORY, 'post_type' => 'post', 'post_status' => 'draft']);
}
function settings_on(array $over = []) {
    update_option('ogm_eqa_db_version', '2');
    update_option('ogm_eqa_settings', $over + ['provider' => 'openai', 'openai_api_key' => 'k', 'openai_model' => 'gpt-4o-mini',
        'anthropic_api_key' => 'ak', 'anthropic_model' => 'claude-haiku-4-5', 'notes_enabled' => 1, 'post_types' => ['post']]);
}
function openai_ok(array $payload) {
    return ['id' => 'resp_1', 'status' => 'completed',
        'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode($payload)]]]],
        'usage' => ['input_tokens' => 1200, 'output_tokens' => 300]];
}
function body_of($i = 0) { return json_decode($GLOBALS['cd_http_log'][$i]['args']['body'], true); }
function box_html($id = 42) { ob_start(); cd_call('render_meta_box', get_post($id)); return ob_get_clean(); }

$PARAS = ['The city council voted 5-2 on Tuesday to remove Mayor Jane Doe, who has led the city since 2019.',
          'The vote followed a $4,000 audit of the mayor\'s travel spending.',
          '“This is long overdue,” council member Sam Lee said.'];
$TITLE = 'Council removes mayor in 5-2 vote';
/** One note with $wording, through build_notes() with wording on; returns its stored wording. */
function w($wording, $type = 'context') {
    global $PARAS, $TITLE;
    $b = cd_call('build_notes', [['type' => $type, 'paragraph' => 1, 'note' => 'Give the vote details.', 'why' => 'Readers ask.', 'wording' => $wording]], $PARAS, true, $TITLE);
    return count($b) === 1 ? $b[0]['wording'] : 'NOTE DROPPED';
}

/* ------------------------------------------------------- prompt + schema */
cd_reset(); settings_on();
$def = OGM_Editorial_QA::default_notes_instructions();
// 2.2.0: paragraphs to add, then smaller notes, each list most useful first (grow_test.php has the rest).
// 2.5.0: paragraphs to paste in; the count is a fixed line after the prompt.
check(strpos($def, 'add: new paragraphs for the writer to paste in, the best first.') !== false && strpos($def, 'notes: up to 5 smaller suggestions, the most useful first') !== false, 'prompt: two ranked lists');
check(strpos($def, 'Never correct the story') !== false && strpos($def, 'verify:') === false && strpos($def, 'Anything that would be an error') === false, 'prompt: no corrections (2.2.0)');
$count = OGM_Editorial_QA::adds_instruction(2);
check(cd_call('notes_instructions', false) === $def . "\n\n" . $count, 'instructions: wording off → the notes prompt + the count line');
check(cd_call('notes_instructions', true) === $def . "\n\n" . $count . "\n\n" . OGM_Editorial_QA::wording_instructions(), 'instructions: wording on → + the wording block');
$wi = OGM_Editorial_QA::wording_instructions();
// 2.4.0: drafts are complete or left empty — the block no longer offers [TK: …] blanks.
check(strpos($wi, '[TK') === false && strpos($wi, 'at most four blanks') === false, 'wording block (2.4.0): no blanks offered');
// 2.5.0: paragraphs only, always written, in plain words.
foreach (['Never leave a blank, placeholder, or bracket to fill in.', 'leave every wording empty ("")', 'write a quotation', 'declined to comment', 'at about a 5th-grade reading level', 'Always write it', 'Make it read as if the writer wrote it'] as $frag) {
    check(strpos($wi, $frag) !== false, 'wording block: ' . $frag);
}
settings_on(['notes_instructions' => 'HOUSE RULES']);
check(cd_call('notes_instructions', true) === "HOUSE RULES\n\n" . $count . "\n\n" . $wi, 'instructions: a custom prompt still gets the fixed count line and block');
settings_on();

$off = cd_call('notes_schema');
$on  = cd_call('notes_schema', true);
$item_off = $off['properties']['notes']['items'];
$item_on  = $on['properties']['notes']['items'];
check(!isset($item_off['properties']['wording']) && $item_off['required'] === ['type', 'paragraph', 'note', 'why'], 'schema off: exactly 2.0\'s');
$add_on = $on['properties']['add']['items'];
check(($add_on['properties']['wording'] ?? null) === ['type' => 'string'] && $add_on['required'] === ['paragraph', 'add', 'check', 'wording'] && $add_on['additionalProperties'] === false, 'schema on: a paragraph\'s wording is a required string (OpenAI strict)');
check($item_on === $item_off, 'schema on (2.5.0): notes are never drafted');
check(strpos(json_encode($on), 'maxLength') === false && strpos(json_encode($on), 'pattern') === false, 'schema on: no length/pattern keywords (Anthropic)');

/* ------------------------------------------------------ clean_wording keeps */
check(w('The council voted [TK: vote count] to remove the mayor under [TK: rule or charter section].') === 'The council voted [TK: vote count] to remove the mayor under [TK: rule or charter section].', 'keep: two blanks');
check(w('The council voted [tk:vote count] to remove the mayor under [ TK :  the rule ].') === 'The council voted [TK: vote count] to remove the mayor under [TK: the rule].', 'keep: blanks normalized to [TK: label]');
check(w('[TK: name], a downtown business owner, said [TK: response].', 'perspective') === '[TK: name], a downtown business owner, said [TK: response].', 'keep: a perspective template');
check(w('Doe can appeal the removal by [TK: date], [TK: body] said in [TK: document].') !== '', 'keep: exactly three blanks');
check(w('The council voted 5-2 on Tuesday, the first removal since 2019.') !== '', 'keep: numbers that are in the story');
check(w('The audit cost 4000 dollars, according to [TK: source].') !== '', 'keep: 4000 matches the story\'s $4,000');
check(w('The council plans to hold [TK: 2027 special election date] next.') !== '', 'keep: a number inside a blank isn\'t checked');
check(w("The city manager's office will set the date of [TK: the special election].") !== '', 'keep: apostrophes are fine');
check(w('Who replaces Doe until [TK: date of the special election]?') !== '', 'keep: a question mark ends it');
check(w('<b>The council</b> voted [TK: vote count] on   Tuesday.') === 'The council voted [TK: vote count] on Tuesday.', 'keep: tags stripped, spaces collapsed');
check(w('Doe became mayor in 2019 and was removed after [TK: number] years.', 'nonsense') !== '', 'keep: an unknown type falls back to Context, which may have wording');

/* ----------------------------------------------------- clean_wording drops */
$drops = [
    'verify type'                => ['The council voted [TK: vote count].', 'verify'],
    'source type'                => ['The ordinance is posted at [TK: link].', 'source'],
    'empty'                      => ['', 'context'],
    'not a string'               => [['The council voted.'], 'context'],
    'over 400 characters'        => [str_repeat('The council met again. ', 18) . 'Done.', 'context'],
    'no closing punctuation'     => ['The council voted [TK: vote count] to remove the mayor', 'context'],
    'fewer than 4 words outside' => ['[TK: name] said [TK: response].', 'perspective'],
    'four blanks'                => ['[TK: a] and [TK: b] met [TK: c] at [TK: d] today.', 'context'],
    'a stray bracket'            => ['The council [voted] to remove the mayor on Tuesday.', 'context'],
    'a half blank'               => ['The council voted [TK: vote count to remove the mayor.', 'context'],
    'an empty blank'             => ['The council voted [TK: ] to remove the mayor.', 'context'],
    'a 61-character label'       => ['The council voted [TK: ' . str_repeat('x', 61) . '] to remove her.', 'context'],
    'straight double quote'      => ['Doe called it "a coup" on [TK: day].', 'context'],
    'curly open quote'           => ['Doe called it “a coup on [TK: day].', 'context'],
    'curly close quote'          => ['Doe called it a coup” on [TK: day].', 'context'],
    'guillemets'                 => ['Doe called it «a coup» on [TK: day].', 'context'],
    'a number not in the story'  => ['The council voted 6-1 on Tuesday to remove the mayor.', 'context'],
    'a year not in the story'    => ['Doe was first elected mayor in 2015, records show.', 'context'],
    'a dollar figure not in it'  => ['The audit found $12,500 in questioned travel spending.', 'context'],
    'request for comment'        => ['Doe did not immediately respond to a request for comment.', 'perspective'],
    'declined to comment'        => ['A spokesperson for Doe declined to comment on [TK: day].', 'perspective'],
    'didn’t respond (curly)'     => ['Doe’s office didn’t respond to questions on [TK: day].', 'perspective'],
    "didn't reply"               => ["Doe's lawyer didn't reply to messages about the vote.", 'perspective'],
    'could not be reached'       => ['Doe could not be reached about the council vote.', 'perspective'],
    'reached out'                => ['The paper reached out to Doe about the vote.', 'perspective'],
    'no comment'                 => ['Doe said there would be no comment on the vote.', 'perspective'],
    'has not responded'          => ['Doe has not responded to the council vote yet.', 'perspective'],
];
foreach ($drops as $label => [$text, $type]) {
    check(w($text, $type) === '', "drop: $label", w($text, $type));
}
$b = cd_call('build_notes', [['type' => 'verify', 'paragraph' => 1, 'note' => 'Confirm the 5-2 tally.', 'why' => 'Tallies get garbled.', 'wording' => 'The council voted [TK: tally].']], $PARAS, true, $TITLE);
check(count($b) === 1 && $b[0]['note'] === 'Confirm the 5-2 tally.' && $b[0]['wording'] === '', 'drop: wording goes, the note stays');
$b = cd_call('build_notes', [['type' => 'context', 'paragraph' => 1, 'note' => 'Say what rule allowed it.', 'why' => 'x', 'wording' => 'The council acted under [TK: rule].']], $PARAS);
check($b[0]['wording'] === '', 'wording off: anything the model sent is ignored');
$b = cd_call('build_notes', [['type' => 'context', 'paragraph' => 1, 'note' => 'Say what rule allowed it.', 'why' => 'x']], $PARAS, true, $TITLE);
check($b[0]['wording'] === '', 'wording on, none sent → \'\'');
$b = cd_call('build_notes', [['type' => 'context', 'paragraph' => 0, 'note' => 'Say who leads now.', 'why' => 'x', 'wording' => 'The removal leaves [TK: who] in charge until 2019.']], $PARAS, true, '');
check($b[0]['wording'] !== '', 'numbers: paragraphs count without a title');
$b = cd_call('build_notes', [['type' => 'context', 'paragraph' => 0, 'note' => 'Say the vote.', 'why' => 'x', 'wording' => 'The council removed Doe in a 5-2 vote on Tuesday.']], ['No numbers here at all.'], true, 'Council removes mayor in 5-2 vote');
check($b[0]['wording'] !== '', 'numbers: the headline counts too');

/* -------------------------------------------------------------- rendering */
cd_reset(); settings_on(); story_post();
$hash = cd_call('notes_material', get_post(42))['hash'];
$rec = ['notes' => [
    ['type' => 'question', 'paragraph' => 1, 'excerpt' => 'The city council voted 5-2 on Tuesday to…', 'note' => 'Say what rule allowed the removal.', 'why' => 'Readers will ask.',
     'wording' => 'The council acted under [TK: a < b & "c"] after <script>alert(1)</script> the audit.'],
    ['type' => 'verify', 'paragraph' => 2, 'excerpt' => 'The vote followed…', 'note' => 'Confirm the audit figure.', 'why' => 'Numbers matter.', 'wording' => ''],
], 'gmt' => '2026-11-10 15:04:00', 'hash' => $hash, 'cost' => 1200, 'order' => 'rank', 'wording' => 1];
update_post_meta(42, '_ogm_eqa_notes', wp_slash($rec));
$html = cd_call('render_notes_html', 42);
check(substr_count($html, 'class="ogm-eqa-note-wording"') === 1, 'render: one wording block (the empty one is left out)');
check(strpos($html, '<span class="ogm-eqa-note-wording-label">Suggested wording</span>') !== false, 'render: the label');
check(strpos($html, '<script>') === false && strpos($html, '&lt;script&gt;alert(1)&lt;/script&gt;') !== false, 'render: wording escaped');
check(strpos($html, '<mark class="ogm-eqa-blank">[TK: a &lt; b &amp; &quot;c&quot;]</mark>') !== false, 'render: blank marked after escaping (label inert)', $html);
check(strpos($html, '<button type="button" class="button button-small ogm-eqa-copy" aria-label="Copy suggested wording">Copy</button>') !== false, 'render: the Copy button');
check(strpos($html, 'Most important first.') === false && strpos($html, 'Additional notes') === false && substr_count($html, '<ul class="ogm-eqa-notes">') === 1, 'render (2.1.1): two ranked notes — both under the section title (Top Editor’s Notes), no Additional notes, no order line');
check(strpos($html, 'ogm-eqa-note-wording') > strpos($html, 'ogm-eqa-note-why'), 'render: wording after the why line');

$one = $rec; $one['notes'] = [$rec['notes'][1]];
update_post_meta(42, '_ogm_eqa_notes', wp_slash($one));
check(strpos(cd_call('render_notes_html', 42), 'Most important first.') === false, 'render: no order line with one note');
$old = $rec; unset($old['order'], $old['wording']);
foreach ($old['notes'] as &$n) unset($n['wording']);
unset($n);
update_post_meta(42, '_ogm_eqa_notes', wp_slash($old));
$html = cd_call('render_notes_html', 42);
check(strpos($html, 'In story order.') !== false && strpos($html, 'Additional notes') === false && strpos($html, 'ogm-eqa-note-wording') === false && substr_count($html, 'class="ogm-eqa-note ') === 2, 'render: a 2.0 record shows as stored — one list, "In story order.", no wording');

/* ---------------------------------------------- generate: on, off, Claude */
cd_reset(); settings_on(); story_post();
$payload = ['notes' => [
    ['type' => 'verify', 'paragraph' => 1, 'note' => 'The story gives two different years for when Doe took office.', 'why' => 'A contradiction would publish as an error.', 'wording' => 'Doe took office in [TK: year].'],
    ['type' => 'question', 'paragraph' => 1, 'note' => 'Say what rule the council used.', 'why' => 'Readers will ask how this is allowed.', 'wording' => 'The council acted under [TK: rule or charter section].'],
    ['type' => 'question', 'paragraph' => 0, 'note' => 'Say who leads the city now.', 'why' => 'The obvious next question.', 'wording' => 'Council member Sam Lee will serve as acting mayor until 2027.'],
]];
cd_http_reply(200, openai_ok($payload));
$r = cd_call('generate_editor_notes', get_post(42), OGM_Editorial_QA::settings());
$sent = body_of();
$st = get_post_meta(42, '_ogm_eqa_notes', true);
check(isset($sent['text']['format']['schema']['properties']['add']['items']['properties']['wording']) && !isset($sent['text']['format']['schema']['properties']['notes']['items']['properties']['wording']) && strpos($sent['instructions'], 'Drafts. Each item in add also has:') !== false, 'generate on: schema (wording for paragraphs only, 2.5.0) + block sent');
check(array_column($st['notes'], 'type') === ['question', 'question'] && $st['order'] === 'rank' && $st['wording'] === 1 && $st['layout'] === 'grow' && $st['add'] === [] && $st['style'] === 'plain', 'generate on (2.2.0): the Verify note dropped, the model\'s order kept, record flags');
check(array_column($st['notes'], 'wording') === ['', ''] && !isset($st['notes'][0]['nodraft']) && !isset($st['notes'][1]['nodraft']), 'generate on (2.5.0): a note\'s wording is ignored');
// A job 2.4 started (no style in its context) still finishes with its notes' wording.
$ctx24 = ['provider' => 'openai', 'model' => 'gpt-4o-mini', 'effort' => '', 'hash' => 'h', 'title' => $TITLE, 'paragraphs' => $PARAS, 'wording' => true, 'layout' => 'grow', 'truncated_message' => '', 'check_id' => ''];
$st = cd_call('finish_notes', 42, $ctx24, ['payload' => $payload, 'input_tokens' => 0, 'output_tokens' => 0]);
check(array_column($st['notes'], 'wording') === ['', 'Council member Sam Lee will serve as acting mayor until 2027.'] && array_column($st['notes'], 'flags') === [[], ['2027']], 'a 2.4 job (2.2.0): a number not in the story is kept and flagged to check; (2.4.0) wording with a blank dropped', json_encode(array_column($st['notes'], 'flags')));
check(($st['notes'][0]['nodraft'] ?? '') === 'placeholder' && !isset($st['notes'][1]['nodraft']) && !isset($st['style']), 'a 2.4 job (2.4.0): the dropped wording says why');

cd_reset(); settings_on(['notes_wording' => 0]); story_post();
cd_http_reply(200, openai_ok($payload));
cd_call('generate_editor_notes', get_post(42), OGM_Editorial_QA::settings());
$sent = body_of();
$st = get_post_meta(42, '_ogm_eqa_notes', true);
check(!isset($sent['text']['format']['schema']['properties']['notes']['items']['properties']['wording']) && strpos($sent['instructions'], 'Suggested wording') === false, 'generate off: no wording in the schema or prompt');
check($st['wording'] === 0 && array_column($st['notes'], 'wording') === ['', ''] && $st['order'] === 'rank', 'generate off: nothing stored; still ranked');

cd_reset(); settings_on(['provider' => 'anthropic']); story_post();
cd_http_reply(200, ['id' => 'msg_1', 'type' => 'message', 'stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => json_encode($payload)]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
cd_call('generate_editor_notes', get_post(42), OGM_Editorial_QA::settings());
$sent = body_of();
check(in_array('wording', $sent['output_config']['format']['schema']['properties']['add']['items']['required'], true) && strpos($sent['system'], 'Drafts. Each item in add also has:') !== false, 'generate on, Claude: schema + block sent');

/* ------------------------------------------------- a job from before 2.1.0 */
cd_reset(); settings_on(); story_post();
$ctx = ['provider' => 'openai', 'model' => 'gpt-6-luna', 'effort' => '', 'hash' => 'h', 'paragraphs' => $PARAS, 'truncated_message' => '', 'check_id' => ''];
$rec = cd_call('finish_notes', 42, $ctx, ['payload' => $payload, 'input_tokens' => 0, 'output_tokens' => 0]);
check($rec['wording'] === 0 && array_column($rec['notes'], 'wording') === ['', '', ''], 'old job (no wording/title in its context): no wording');

/* ---------------------------------------------------------- leftover blanks */
cd_reset(); settings_on();
story_post();
check(cd_call('unfilled_blanks', 42) === [] && cd_call('blanks_state', 42) === ['count' => 0, 'message' => ''], 'blanks: none');
$html = box_html();
check(strpos($html, '<p class="ogm-eqa-blanks" role="status" aria-live="polite" hidden></p>') !== false, 'box: blanks line hidden at 0 (a live region)');
story_post(['post_content' => STORY . "\n<p>The council voted [TK: vote count] under [TK: rule].</p>"]);
check(cd_call('blanks_state', 42)['message'] === 'This post still has 2 blanks to fill in: [TK: vote count], [TK: rule].', 'blanks: two', cd_call('blanks_state', 42)['message']);
story_post(['post_content' => STORY . "\n<p>The council voted [TK: vote count].</p>"]);
check(cd_call('blanks_state', 42) === ['count' => 1, 'message' => 'This post still has a blank to fill in: [TK: vote count].'], 'blanks: one (singular)');
story_post(['post_title' => '[TK: headline number] voters', 'post_content' => "<p>[tk: vote count] and [TK:Vote Count] and [TK] and <strong>[TK: <em>date</em>]</strong> and [TK: R&amp;D budget].</p>"]);
check(cd_call('unfilled_blanks', 42) === ['[TK: headline number]', '[TK: vote count]', '[TK]', '[TK: date]', '[TK: R&D budget]'], 'blanks: title + content, any case, distinct, tags and entities cleaned', json_encode(cd_call('unfilled_blanks', 42)));
check(cd_call('blanks_state', 42) === ['count' => 5, 'message' => 'This post still has 5 blanks to fill in: [TK: headline number], [TK: vote count], [TK] and 2 more.'], 'blanks: first three, then "and N more"', cd_call('blanks_state', 42)['message']);
story_post(['post_content' => '<p>[tkwidget id="3"] [TKO] [TK Maxx] TK: not a blank, Atkins.</p>']);
check(cd_call('unfilled_blanks', 42) === [], 'blanks: shortcodes and look-alikes ignored');
story_post(['post_content' => '<p>Fill [TK: a &lt;b&gt; c] in.</p>']);
$html = box_html();
check(strpos($html, '<p class="ogm-eqa-blanks" role="status" aria-live="polite">This post still has a blank to fill in: [TK: a &lt;b&gt; c].</p>') !== false, 'box: blanks line shown, escaped', $html);

// In the start and status replies too (no request is sent for it).
story_post(['post_content' => STORY . "\n<p>The council voted [TK: vote count].</p>"]);
update_post_meta(42, '_ogm_eqa_checks', [['id' => 'x', 't' => time(), 'u' => 1, 'parts' => ['typos']], ['id' => 'y', 't' => time(), 'u' => 1, 'parts' => ['typos']], ['id' => 'z', 't' => time(), 'u' => 1, 'parts' => ['typos']]]);
$GLOBALS['cd_http_log'] = [];
$st = cd_ajax('ajax_check_status', ['nonce' => 'n', 'post_id' => 42]);
check($st['payload']['success'] === true && $st['payload']['data']['blanks']['count'] === 1 && !$GLOBALS['cd_http_log'], 'status reply: carries blanks; nothing sent');
update_post_meta(42, '_ogm_eqa_report', OGM_Editorial_QA::NO_TYPOS);
delete_post_meta(42, '_ogm_eqa_checks');
$s0 = cd_ajax('ajax_check', ['nonce' => 'n', 'post_id' => 42]);
check(($s0['payload']['data']['state']['blanks']['message'] ?? '') === 'This post still has a blank to fill in: [TK: vote count].', 'start reply: carries blanks', json_encode($s0['payload']['data']['state']['blanks'] ?? null));

/* ------------------------------------------------- typo prompt + the setting */
check(strpos(OGM_Editorial_QA::default_typo_instructions(), "Text in the form [TK: …] is a placeholder the writer hasn't filled in yet. Never flag it.") !== false, 'typo prompt: never flag a [TK: …] blank');
check(cd_call('defaults')['notes_wording'] === 1, 'setting: default on');
cd_reset(); update_option('ogm_eqa_settings', ['notes_enabled' => 1]);
check(OGM_Editorial_QA::settings()['notes_wording'] === 1, 'setting: an existing site without the key gets it on');
check(OGM_Editorial_QA::sanitize_settings(['notes_wording' => '1'])['notes_wording'] === 1 && OGM_Editorial_QA::sanitize_settings([])['notes_wording'] === 0, 'sanitize: checkbox → 1 / 0');
foreach ([[1, 1, '2 drafted paragraphs'], [1, 0, '2 paragraphs to suggest'], [0, 1, 'Off']] as [$on, $wd, $want]) { // 2.5.0 (plain_test.php has the rest)
    ob_start(); cd_call('render_settings_sidebar', ['notes_enabled' => $on, 'notes_wording' => $wd] + cd_call('defaults')); $side = ob_get_clean();
    check(strpos($side, '<span class="label">Editor’s Notes</span><span class="value">' . $want . '</span>') !== false, "sidebar: $want");
}

cd_done('wording_test');
