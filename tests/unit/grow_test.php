<?php
/**
 * Editor's Notes that grow the story (2.2.0): the prompt and schema (two
 * ranked lists — paragraphs to add (2.5.0: 1–3, always drafted, plain words), up to 5 smaller notes — and no
 * corrections), the drafted paragraphs' checks (one or two paragraphs,
 * length, blanks, quotes, contact claims), numbers the story doesn't have
 * kept and highlighted instead of dropped, rendering (where each paragraph
 * goes, the draft, data-copy, the highlight never inside an entity), a job
 * 2.1 started still finishing under the 2.1 rules, the typo check's new
 * "conflict" finding, and the 2.1 built-in prompts counting as the default.
 * Run: php tests/unit/grow_test.php   (or bash tests/run.sh)
 */
require dirname(__DIR__) . '/bootstrap.php';

const STORY = "<p>The city council voted 5-2 on Tuesday to approve a $4.5 million parking plan for downtown.</p>\n"
    . "<p>The new fee starts in March and applies to every downtown meter, officials said.</p>\n"
    . "<p>“This is long overdue,” Mayor Jane Doe said.</p>";
$PARAS = ['The city council voted 5-2 on Tuesday to approve a $4.5 million parking plan for downtown.',
          'The new fee starts in March and applies to every downtown meter, officials said.',
          '“This is long overdue,” Mayor Jane Doe said.'];
$TITLE = 'Council approves parking plan';

function story_post(array $over = []) {
    return cd_add_post($over + ['ID' => 42, 'post_title' => 'Council approves parking plan', 'post_content' => STORY, 'post_type' => 'post', 'post_status' => 'draft']);
}
function settings_on(array $over = []) {
    update_option('ogm_eqa_db_version', '2');
    update_option('ogm_eqa_settings', $over + ['provider' => 'openai', 'openai_api_key' => 'k', 'openai_model' => 'gpt-6-luna',
        'anthropic_api_key' => 'ak', 'anthropic_model' => 'claude-haiku-5-5', 'notes_enabled' => 1, 'post_types' => ['post']]);
}
function openai_ok(array $payload) {
    return ['id' => 'resp_1', 'status' => 'completed',
        'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode($payload)]]]],
        'usage' => ['input_tokens' => 1200, 'output_tokens' => 600]];
}
function body_of($i = 0) { return json_decode($GLOBALS['cd_http_log'][$i]['args']['body'], true); }
/** One paragraph to add with $wording, through build_adds() with wording on. */
function draft($wording, $para = 1) {
    global $PARAS, $TITLE;
    $b = cd_call('build_adds', [['paragraph' => $para, 'add' => 'Explain the history of downtown parking.', 'check' => 'City records.', 'wording' => $wording]], $PARAS, true, $TITLE);
    return count($b) === 1 ? $b[0] : null;
}
const ONE = 'Downtown parking has been free since the council removed the old meters along Main Street. The plan approved Tuesday brings paid parking back to the whole business district for the first time in years.';
const TWO = "The council first debated paid parking in 1998, when 40 meters lined Main Street. That plan failed by a single vote.\n\nThe issue sat untouched for years until the city's budget shortfall revived it this spring, and the $4.5 million plan followed.";

check(OGM_EQA_VERSION === '2.6.3', 'version 2.6.3');

/* ------------------------------------------------------- prompt + schema */
cd_reset(); settings_on();
$def = OGM_Editorial_QA::default_notes_instructions();
// 2.5.0, from Ted's staging review: the paragraphs to add are the point —
// text to paste between paragraphs that reads fine on its own, and may simply
// move the story along (sum up, explain, connect) without new facts.
check(strpos($def, 'add: new paragraphs for the writer to paste in, the best first. Each one moves the story along for the reader:') !== false
    && strpos($def, 'it sums up where things stand, says what happens next or why it matters, says in plain words what something in the story means, connects one part of the story to the next, sets up the quote or section that follows, or gives background a reader needs') !== false
    && strpos($def, 'Add new facts only when you are sure of them.') !== false // 2.5.1: no longer "it can simply retell" (story_order_test)
    && strpos($def, 'each after a different paragraph') !== false
    && strpos($def, 'paragraph: the number of the paragraph the new one should follow. Use 0 to add it at the end.') !== false
    && strpos($def, 'check: where the writer can confirm any fact it adds that the story doesn\'t have') !== false
    && strpos($def, 'Leave it empty ("") when it uses only the story\'s facts.') !== false, 'prompt (2.5.0): paragraphs to paste that move the story along, where each goes, a check only for added facts');
check(strpos($def, 'up to 2 new paragraphs') === false && strpos($def, 'Skip textbook explainers') === false && strpos($def, 'Tie each one to this story\'s news') === false, 'prompt (2.5.0): no count in the editable prompt (a fixed line sets it), no news-only rule');
check(strpos($def, 'notes: up to 5 smaller suggestions, the most useful first, none repeating an item in add.') !== false, 'prompt: up to 5 smaller notes after them');
check(strpos($def, 'Never correct the story') !== false && strpos($def, '- verify:') === false && strpos($def, 'double-check') !== false, 'prompt: never a correction (and no Verify type)');
check(strpos($def, '- Never suggest a note about something the story already covers.') !== false && strpos($def, '- For notes, fewer, better suggestions beat many weak ones.') !== false, 'prompt (2.5.0): "already covers" and "fewer, better" are about notes — a paragraph may retell');
check(strpos($def, 'take a political side, or add opinions of your own.') !== false && strpos($def, 'Comment on substance only') === false, 'prompt (2.5.0): no opinions of its own; filler is allowed');
// The count: a fixed line after the (possibly custom) prompt.
check(OGM_Editorial_QA::adds_instruction(2) === 'Return exactly 2 items in add, each after a different paragraph.'
    && OGM_Editorial_QA::adds_instruction(1) === 'Return exactly 1 item in add.'
    && OGM_Editorial_QA::adds_instruction(3) === 'Return exactly 3 items in add, each after a different paragraph.', 'count line (2.5.0): 1, 2 or 3');
check(OGM_Editorial_QA::adds_instruction(0) === OGM_Editorial_QA::adds_instruction(1) && OGM_Editorial_QA::adds_instruction(9) === OGM_Editorial_QA::adds_instruction(3)
    && OGM_Editorial_QA::adds_instruction('x') === OGM_Editorial_QA::adds_instruction(2) && OGM_Editorial_QA::adds_instruction('3') === OGM_Editorial_QA::adds_instruction(3), 'count line: out of range → the nearest end; junk → the default 2');
check(cd_call('notes_instructions', false) === $def . "\n\n" . OGM_Editorial_QA::adds_instruction(2), 'instructions (2.5.0): the prompt, then the count line');
check(cd_call('notes_instructions', true, 3) === $def . "\n\n" . OGM_Editorial_QA::adds_instruction(3) . "\n\n" . OGM_Editorial_QA::wording_instructions(), 'instructions (2.5.0): prompt, count line, drafts block');
$wi = OGM_Editorial_QA::wording_instructions();
foreach (['wording: the new paragraph itself, written in full and ready to paste after the paragraph it names. It must read well on its own, with nothing to change: usually 3 to 6 short sentences, 40 to 90 words.',
          'separate them with a blank line', 'background you are sure of that doesn\'t change with the news', 'Copydesk highlights every number that isn\'t in the story',
          'a current title or office, a latest figure', 'Write around it with what you do know. Never leave a blank, placeholder, or bracket to fill in.', 'Never use quotation marks'] as $frag) {
    check(strpos($wi, $frag) !== false, 'drafts block: ' . $frag);
}
// 2.5.0: plain words, always written, filler fine, no note wording.
$plain = '- Write in plain words, at about a 5th-grade reading level: short sentences (most under 15 words), everyday words, one idea per sentence. If you need a word a 10-year-old wouldn\'t know, say what it means.';
check(strpos($wi, $plain) !== false && strpos($wi, $plain) < strpos($wi, '- Use only the facts in the story'), 'drafts block (2.5.0): plain words at about a 5th-grade level, first');
check(strpos($wi, '- Always write it, except in a first-person piece (below). It doesn\'t need new facts: saying what the story\'s facts add up to, or what they mean for the reader, is enough.') !== false, 'drafts block (2.5.0): always written; no new facts needed');
check(strpos($wi, 'Each item in notes also has') === false && strpos($wi, 'for source notes') === false, 'drafts block (2.5.0): no wording for notes');
foreach (['Never pad', 'Add facts, not caveats', 'leave its wording empty ("")', 'Match the style, not the slant', 'Do the heavy lifting', 'Be specific. Name the year'] as $gone) {
    check(strpos($wi, $gone) === false, 'drafts block (2.5.0): gone — ' . $gone);
}
// 2.2.1, from a staging test on a real story: drafts hedged ("does not mean
// charges have been filed"). Kept in 2.5.0.
check(strpos($wi, '- Don\'t hedge or argue with the story: no sentences about what its sources haven\'t shown, what something doesn\'t prove, or that two things are separate questions.') !== false, 'drafts block (2.2.1, 2.5.0): no hedging');
check(strpos($def, 'Use 0 to add it at the end. Never break up an exchange: when several paragraphs in a row trade questions and answers, or quote one back-and-forth, name the last of them.') !== false, 'prompt (2.2.1): a paragraph to add never splits an exchange');
// 2.2.2: two questions pressed for medical details.
check(strpos($def, "- Don't ask for private medical, family, or personal details that the people in the story haven't shared.") !== false
    && strpos($def, "- Don't ask for private medical") > strpos($def, "\nRules:"), 'prompt (2.2.2): no asking for private details (a rule for every list)');
// 2.2.3, from a staging test on a first-person guest post: drafts spoke in the
// guest's voice ("I released…").
$fp = '- If the piece is written in the first person by someone in it (a guest post, column, or personal essay), make each addition something to ask them for, and skip background their readers already know.';
check(strpos($def, $fp) !== false && strpos($def, $fp) > strpos($def, "\nRules:"), 'prompt (2.2.3): a first-person piece gets things to ask its author for (a rule for every list)');
check(strpos($wi, '[TK') === false && strpos($wi, 'as a blank') === false && strpos($wi, 'at most four blanks') === false && strpos($wi, 'a blank for it') === false && strpos($wi, 'paragraph with blanks') === false, 'drafts block (2.4.0): no blanks offered anywhere');
$voice = '- Never write in the voice of a piece\'s first-person author (a guest post, column, or personal essay): what they did, think, or plan is theirs to say. In such a piece, leave every wording empty ("").';
check(strpos($wi, $voice) !== false && strpos($wi, $voice) > strpos($wi, '- Never use quotation marks') && strpos($wi, $voice) < strpos($wi, '- Make it read as if the writer wrote it'), 'drafts block (2.2.3): never in a first-person author\'s voice (after the quote rule, before the voice-matching rule)');
check(strpos($wi, '- Make it read as if the writer wrote it: match the story\'s tense and tone, how it names people (the form the story uses), and how it attributes ("said" or "says"). Don\'t add opinions or claims of your own.') !== false, 'drafts block (2.5.0): reads as the writer\'s — tense, tone, names, attribution; no opinions of its own');
$on = cd_call('notes_schema', true);
check(array_keys($on['properties']) === ['add', 'notes'] && $on['required'] === ['add', 'notes'], 'schema: add first (written first), then notes; both required');
$ai = $on['properties']['add']['items'];
check($ai['required'] === ['paragraph', 'add', 'check', 'wording'] && $ai['additionalProperties'] === false && $ai['properties']['paragraph'] === ['type' => 'integer'], 'schema: each paragraph to add — paragraph, add, check, wording (OpenAI strict)');
check($on['properties']['notes']['items']['properties']['type']['enum'] === ['context', 'question', 'perspective', 'source'], 'schema: notes offer no Verify type');
$off = cd_call('notes_schema');
check($off['properties']['add']['items']['required'] === ['paragraph', 'add', 'check'] && !isset($off['properties']['notes']['items']['properties']['wording']), 'schema, wording off: no wording on either list');
check(!isset($on['properties']['notes']['items']['properties']['wording']) && $on['properties']['notes']['items']['required'] === ['type', 'paragraph', 'note', 'why'], 'schema on (2.5.0): only the paragraphs to add carry wording');
check(strpos(json_encode($on), 'maxLength') === false && strpos(json_encode($on), 'maxItems') === false && strpos(json_encode($on), 'pattern') === false, 'schema: no length/count keywords (Anthropic)');

/* --------------------------------------------------- the drafted paragraph */
$d = draft(ONE);
check($d['wording'] === ONE && $d['flags'] === [], 'draft: one paragraph kept as written; nothing to flag');
check($d['paragraph'] === 1 && $d['excerpt'] === 'The city council voted 5-2 on Tuesday to…' && $d['add'] === 'Explain the history of downtown parking.' && $d['check'] === 'City records.', 'draft: where it goes, what it covers, where to check', json_encode($d));
$d = draft(TWO);
check($d['wording'] === TWO, 'draft: two paragraphs, the break kept as one blank line');
check($d['flags'] === ['1998', '40'], 'draft: numbers the story doesn\'t have are kept and flagged (4.5 is in the story)', json_encode($d['flags']));
check(draft("First part of it is here with enough words to count for the check.\r\n\r\n\r\nSecond part follows on, also with a decent number of words.")['wording'] === "First part of it is here with enough words to count for the check.\n\nSecond part follows on, also with a decent number of words.", 'draft: CRLF and extra blank lines → one blank line');
check(draft('<p>First part of it is here with enough words to count for the check.</p><p>Second part follows on, also with a decent number of <b>words</b>.</p>')['wording'] === "First part of it is here with enough words to count for the check.\n\nSecond part follows on, also with a decent number of words.", 'draft: HTML paragraphs become paragraphs; tags stripped');
check(draft("One part with plenty of words in it to pass the check.\n\nA second part, also long enough.\n\nA third part is one too many.")['wording'] === '', 'drop: three paragraphs');
check(OGM_Editorial_QA::ADD_MIN_WORDS === 10, 'draft floor (2.2.3): 10 words outside blanks (was 20)');
check(draft('Parking has been free since the old meters went.')['wording'] === '', 'drop: under ' . OGM_Editorial_QA::ADD_MIN_WORDS . ' words (9)');
check(draft('Downtown parking has been free since the old meters went.')['wording'] !== '', 'keep (2.2.3): ' . OGM_Editorial_QA::ADD_MIN_WORDS . ' words, one short sentence');
// 2.4.0: any placeholder drops the draft — a blank of any form, TK: without
// brackets, or a run of underscores; "TKO" and two underscores are fine.
foreach (['Downtown parking was free from [TK: year] under [TK: ordinance] until [TK: official] proposed meters in [TK: month].',
          'Downtown parking has been free since [TK], when the council removed the old meters along Main Street.',
          'Downtown parking has been free since [tk:year], when the council removed the old meters along Main Street.',
          'Downtown parking has been free since TK: year, when the council removed the old meters along Main Street.',
          'Downtown parking has been free since ____, when the council removed the old meters along Main Street.',
          "Downtown parking has been free for years.\n\nThe plan approved Tuesday was written by [TK: who wrote the plan] and the city staff."] as $ph) {
    $d = draft($ph);
    check($d['wording'] === '' && $d['nodraft'] === 'placeholder' && $d['add'] === 'Explain the history of downtown parking.', 'drop (2.4.0): a placeholder — ' . $ph, json_encode($d));
}
check(draft('The boxer who owns the garage won by TKO in 2001, and the council named the lot snake_case_lot after him.')['wording'] !== '', 'keep (2.4.0): TKO and a two-underscore name aren\'t placeholders');
check(draft(str_repeat('The council has discussed parking for many years now. ', 23))['wording'] === '', 'drop: over ' . OGM_Editorial_QA::ADD_MAX_CHARS . ' characters');
check(draft("The council first debated paid parking in 1998, when 40 meters lined Main Street\n\nThat plan failed by a single vote, and the issue sat untouched for years.")['wording'] === '', 'drop: a paragraph that doesn\'t end in . ? ! (cut off)');
check(draft('Parking downtown has been free for years. The council called it a “gift to shoppers” when it removed the old meters along Main Street long ago.')['wording'] === '', 'drop: a quotation mark');
check(draft('Parking downtown has been free for years, and business owners have argued for keeping it that way. The group did not respond to a request for comment on the plan approved Tuesday.')['wording'] === '', 'drop: a claim that someone didn\'t respond');
check(draft('Parking downtown has been free for years [citation needed], and business owners have argued for keeping it that way across the whole district.')['wording'] === '', 'drop: a bracket that isn\'t a blank');
$d = draft('The council\'s last parking study, in 2016, counted 5.4 cars for every downtown space, and it found demand rising each year since the district reopened.');
check($d['flags'] === ['2016', '5.4'], 'flags: a decimal not in the story (4.5 is) is flagged whole', json_encode($d['flags']));
$d = draft('Parking downtown was free under an old ordinance until the council voted 5-2 on Tuesday, and the plan now covers every meter in the whole business district.');
check($d['flags'] === [], 'flags: numbers in the story aren\'t flagged', json_encode($d['flags']));
$b = cd_call('build_adds', [['paragraph' => 1, 'add' => 'X history.', 'check' => '', 'wording' => ONE]], $PARAS, false, $TITLE);
check($b[0]['wording'] === '' && $b[0]['flags'] === [], 'wording off: no draft stored');

$raw = [
    ['paragraph' => 2, 'add' => 'Explain what the fee replaces.', 'check' => 'Minutes.', 'wording' => ONE],
    ['paragraph' => 99, 'add' => 'Say what happens next.', 'check' => 'Agenda.', 'wording' => ''],
    ['paragraph' => 1, 'add' => 'Explain what the fee replaces!', 'check' => 'Dup.', 'wording' => ''],
    ['paragraph' => 0, 'add' => 'A third paragraph to add.', 'check' => '', 'wording' => ''],
    'junk',
];
$b = cd_call('build_adds', $raw, $PARAS, true, $TITLE);
check(count($b) === 2 && array_column($b, 'add') === ['Explain what the fee replaces.', 'Say what happens next.'], 'adds: at most 2, in the model\'s order, duplicates dropped', json_encode(array_column($b, 'add')));
check($b[1]['paragraph'] === 0 && $b[1]['excerpt'] === '', 'adds: a paragraph number out of range → at the end');

/* -------------------------------------------- the smaller notes (2.2.0) */
$notes = [];
foreach (['context', 'verify', 'question', 'perspective', 'source', 'context', 'question', 'context'] as $i => $t) {
    $notes[] = ['type' => $t, 'paragraph' => 1, 'note' => "Note number $i about the plan.", 'why' => 'Why.', 'wording' => $t === 'source' ? 'Link it.' : "The plan began in 2011 and grew over time, officials said."];
}
$n = cd_call('build_notes', $notes, $PARAS, true, $TITLE, true);
check(count($n) === 5 && !in_array('verify', array_column($n, 'type'), true), 'notes (grow): at most 5, never a Verify note', json_encode(array_column($n, 'type')));
check($n[0]['wording'] === 'The plan began in 2011 and grew over time, officials said.' && $n[0]['flags'] === ['2011'] && $n[3]['type'] === 'source' && $n[3]['wording'] === '', 'notes (grow): a number not in the story kept and flagged; source notes still no wording');
$n21 = cd_call('build_notes', $notes, $PARAS, true, $TITLE);
check(count($n21) === 8 && in_array('verify', array_column($n21, 'type'), true) && $n21[0]['wording'] === '' && !isset($n21[0]['flags']), 'notes (2.1 rules): up to 8, Verify kept, such wording dropped, no flags');

/* ------------------------------------------- finish: a 2.2 job, a 2.1 job */
cd_reset(); settings_on(); story_post();
$payload = ['add' => [
    ['paragraph' => 1, 'add' => 'Explain how downtown parking worked before.', 'check' => 'City records.', 'wording' => TWO],
    ['paragraph' => 3, 'add' => 'Add what happens next.', 'check' => 'The council agenda.', 'wording' => 'The fee takes effect in March, and the council will review it after a year. Officials said the first money collected will go to repaving the busiest downtown blocks, starting with Main Street.'],
    ['paragraph' => 2, 'add' => 'A third.', 'check' => '', 'wording' => ''],
], 'notes' => [
    ['type' => 'verify', 'paragraph' => 1, 'note' => 'Confirm the vote.', 'why' => 'Errors.', 'wording' => ''],
    ['type' => 'question', 'paragraph' => 2, 'note' => 'Say how much the fee is per hour.', 'why' => 'Readers ask.', 'wording' => 'The fee is [TK: hourly rate] an hour.'],
]];
cd_http_reply(200, openai_ok($payload));
cd_call('generate_editor_notes', get_post(42), OGM_Editorial_QA::settings());
$sent = body_of();
check(array_keys($sent['text']['format']['schema']['properties']) === ['add', 'notes'] && strpos($sent['instructions'], 'Return two lists.') !== false && strpos($sent['instructions'], 'Drafts. Each item in add also has:') !== false, 'request: the 2.2 prompt, drafts block and schema');
$rec = get_post_meta(42, '_ogm_eqa_notes', true);
check($rec['layout'] === 'grow' && count($rec['add']) === 2 && array_column($rec['notes'], 'type') === ['question'] && $rec['wording'] === 1 && $rec['order'] === 'rank', 'record: layout grow, 2 paragraphs to add, the Verify note dropped', json_encode(array_keys($rec)));
check($rec['add'][0]['flags'] === ['1998', '40'] && $rec['add'][1]['wording'] !== '' && $rec['add'][1]['flags'] === [], 'record: each draft checked and flagged');
$ps = cd_call('part_state', 42, 'notes');
check($ps['count'] === 3 && $ps['adds'] === 2 && $ps['status'] === 'done', 'part state: count includes the paragraphs to add; adds counted apart', json_encode(['count' => $ps['count'], 'adds' => $ps['adds']]));

$ctx = ['provider' => 'openai', 'model' => 'gpt-6-luna', 'effort' => '', 'hash' => 'h', 'title' => $TITLE, 'paragraphs' => $PARAS, 'wording' => true, 'truncated_message' => '', 'check_id' => ''];
$old = cd_call('finish_notes', 42, $ctx, ['payload' => ['notes' => [
    ['type' => 'verify', 'paragraph' => 1, 'note' => 'Confirm the vote.', 'why' => 'Errors.', 'wording' => ''],
    ['type' => 'question', 'paragraph' => 0, 'note' => 'Say who runs it.', 'why' => 'Next question.', 'wording' => 'Council member Sam Lee will run it until 2027.'],
]], 'input_tokens' => 0, 'output_tokens' => 0]);
check(!isset($old['layout']) && !isset($old['add']) && array_column($old['notes'], 'type') === ['verify', 'question'] && $old['notes'][1]['wording'] === '', 'a job 2.1 started: finished under the 2.1 rules (Verify kept, an unknown number drops the wording)');
$ctx['layout'] = 'grow';
check(cd_call('notes_context', ['provider' => 'openai', 'model' => 'm', 'opts' => [], 'm' => ['hash' => 'h', 'title' => 't', 'paragraphs' => []], 'wording' => true])['layout'] === 'grow', 'a 2.2 job remembers its layout');
$r = cd_call('finish_notes', 42, $ctx, ['payload' => ['notes' => []], 'input_tokens' => 0, 'output_tokens' => 0]);
check($r['layout'] === 'grow' && $r['add'] === [] && $r['notes'] === [], 'a reply without add (a custom prompt that ignores it): no paragraphs, no error');

/* --------------------------------------------------------------- render */
update_post_meta(42, '_ogm_eqa_notes', wp_slash($rec));
$html = cd_call('render_notes_html', 42);
check(strpos($html, '<p class="ogm-eqa-disclaimer">AI drafts — edit them, and check every fact before you publish.</p><ul class="ogm-eqa-notes ogm-eqa-adds">') !== false, 'render: the drafts disclaimer, then the paragraphs to add', $html);
check(strpos($html, '<span class="ogm-eqa-note-type">Add after ¶1</span> <span class="ogm-eqa-note-where">“The city council voted 5-2 on Tuesday to…”</span>') !== false, 'render: where it goes, with the paragraph\'s opening words');
check(substr_count($html, 'class="ogm-eqa-note ogm-eqa-add"') === 2 && strpos($html, '</ul><details class="ogm-eqa-more"><summary class="ogm-eqa-more-toggle">More suggestions (' . count($rec['notes']) . ')</summary><ul class="ogm-eqa-notes"><li class="ogm-eqa-note ogm-eqa-note-question"') !== false
    && strpos($html, 'Additional notes') === false && substr_count($html, '</details>') === 1, 'render (2.5.0): 2 paragraphs to add, then the notes folded under More suggestions (n)', $html);
check(strpos($html, '<span class="ogm-eqa-note-wording-label screen-reader-text">Suggested paragraphs</span><div class="ogm-eqa-note-wording-text"><p>The council first debated paid parking in <mark class="ogm-eqa-flag">1998</mark>, when <mark class="ogm-eqa-flag">40</mark> meters lined Main Street. That plan failed by a single vote.</p><p>The issue sat untouched') !== false, 'render: two <p>s, flagged numbers highlighted', $html);
check(strpos($html, '$4.5 million plan followed.') !== false && strpos($html, '<mark class="ogm-eqa-flag">4.5') === false, 'render: a number in the story isn\'t highlighted');
check(strpos($html, 'data-copy="' . htmlspecialchars(TWO, ENT_QUOTES, 'UTF-8', true) . '" aria-label="Copy suggested paragraphs">Copy</button>') !== false && strpos(TWO, "\n\n") !== false, 'render: data-copy holds the exact text, break included');
check(substr_count($html, 'Highlighted numbers aren’t in the story') === 1, 'render: the highlight explained once — only under the draft that has one');
check(strpos($html, '<span class="ogm-eqa-note-wording-label screen-reader-text">Suggested paragraph</span>') !== false && strpos($html, 'after a year.') !== false && strpos($html, 'ogm-eqa-blank') === false, 'render: one paragraph → singular label; no blanks');
$pre24 = $rec; $pre24['add'][1]['wording'] = 'The fee takes effect in March, and the council will review it after [TK: period].';
update_post_meta(42, '_ogm_eqa_notes', wp_slash($pre24));
check(strpos(cd_call('render_notes_html', 42), 'review it after <mark class="ogm-eqa-blank">[TK: period]</mark>.') !== false, 'render: a draft stored before 2.4.0 still shows its blank marked');
update_post_meta(42, '_ogm_eqa_notes', wp_slash($rec));
$html = cd_call('render_notes_html', 42);
check(strpos($html, '<div class="ogm-eqa-note-why ogm-eqa-add-check">Check: City records.</div>') !== false, 'render: where to check');
check(strpos($html, 'Add after ¶3') !== false, 'render: the second goes after ¶3');

$at_end = $rec; $at_end['add'] = [['paragraph' => 0, 'excerpt' => '', 'add' => 'Close with what\'s next.', 'check' => '', 'wording' => '', 'flags' => []]]; $at_end['notes'] = [];
update_post_meta(42, '_ogm_eqa_notes', wp_slash($at_end));
$html = cd_call('render_notes_html', 42);
check(strpos($html, '>Add at the end</span></div>') !== false && strpos($html, 'Additional notes') === false && strpos($html, 'ogm-eqa-note-wording') === false && strpos($html, 'Check:') === false, 'render: at the end; no draft or check line when empty; no Additional heading without notes');
$only_notes = $rec; $only_notes['add'] = [];
update_post_meta(42, '_ogm_eqa_notes', wp_slash($only_notes));
$html = cd_call('render_notes_html', 42);
check(strpos($html, 'Additional notes') === false && strpos($html, 'ogm-eqa-adds') === false && substr_count($html, 'class="ogm-eqa-note ') === 1, 'render: no paragraphs to add → the notes alone, no Additional heading');
$none = $rec; $none['add'] = []; $none['notes'] = [];
update_post_meta(42, '_ogm_eqa_notes', wp_slash($none));
check(strpos(cd_call('render_notes_html', 42), 'No suggestions — this story already covers the bases.') !== false, 'render: nothing at all → no suggestions');

// The highlight is cut out before escaping: never inside an entity's digits.
$ent = $rec;
$ent['add'] = [['paragraph' => 1, 'excerpt' => 'x', 'add' => 'y', 'check' => '', 'wording' => "Route 039 passes Doe's shop, and the plan charges more than the city's old rate & covers every meter downtown, which officials say will pay for repairs.", 'flags' => ['039']]];
update_post_meta(42, '_ogm_eqa_notes', wp_slash($ent));
$html = cd_call('render_notes_html', 42);
check(strpos($html, 'Route <mark class="ogm-eqa-flag">039</mark> passes Doe&#039;s shop') !== false && strpos($html, '&#<mark') === false && strpos($html, 'city&#039;s old rate &amp; covers') !== false, 'render: a flagged 039 marked — but not the 039 of an escaped apostrophe', $html);
// A note's wording with a flag (one paragraph, the shown text copied).
$nf = $rec; $nf['add'] = []; $nf['notes'] = [['type' => 'context', 'paragraph' => 1, 'excerpt' => 'x', 'note' => 'n', 'why' => '', 'wording' => 'The plan began in 2011, officials said.', 'flags' => ['2011']]];
update_post_meta(42, '_ogm_eqa_notes', wp_slash($nf));
$html = cd_call('render_notes_html', 42);
check(strpos($html, '<p class="ogm-eqa-note-wording-text">The plan began in <mark class="ogm-eqa-flag">2011</mark>, officials said.</p><p class="description ogm-eqa-flag-hint">') !== false && strpos($html, 'data-copy') === false, 'render: a note\'s flagged number; its Copy uses the shown text');
// Junk in stored flags is ignored, never echoed.
$nf['notes'][0]['flags'] = [['<script>'], '2011'];
update_post_meta(42, '_ogm_eqa_notes', wp_slash($nf));
check(strpos(cd_call('render_notes_html', 42), '<script>') === false, 'render: a non-scalar stored flag is ignored');

/* ------------------------------------------------- typo check: conflicts */
cd_reset(); settings_on();
$p = OGM_Editorial_QA::default_typo_instructions();
check(strpos($p, 'The text contradicting itself (type "conflict")') !== false && strpos($p, "and a conflict's 'good'") !== false, 'typo prompt: conflicts in scope, both sides verbatim');
$ob = cd_call('openai_typo_body', "TITLE:\nx\n\nBODY:\ny\n", 'gpt-6-luna', 1000, ['effort' => 'low', 'explicit' => false]);
check(in_array('conflict', $ob['text']['format']['schema']['properties']['issues']['items']['properties']['type']['enum'], true), 'typo schema (OpenAI): conflict allowed');
cd_http_reply(200, ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => '{"issues":[]}']], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
cd_call('call_anthropic_for_typos', "TITLE:\nx\n\nBODY:\ny\n", 'k', 'claude-haiku-5-5', 1000);
check(in_array('conflict', body_of()['output_config']['format']['schema']['properties']['issues']['items']['properties']['type']['enum'], true), 'typo schema (Anthropic): conflict allowed');

$hay = "TITLE:\nMayor Doe, 52, wins\n\nBODY:\nMayor Jane Doe, 52, said yes. Later, Doe, 54, said no. The vote was 5-2.\n";
$c = function ($bad, $good, $loc = 'BODY') { return ['location' => $loc, 'type' => 'conflict', 'bad' => $bad, 'good' => $good]; };
$r = cd_call('build_report_from_issues', [$c('Jane Doe, 52', 'Doe, 54')], $hay);
check($r === "1. BODY: 'Jane Doe, 52' doesn't match 'Doe, 54' — check which is right", 'conflict: both versions in the text → one line', $r);
check(cd_call('count_numbered_issues', $r) === 1, 'conflict: counts as one to fix');
check(cd_call('is_clean_report', cd_call('build_report_from_issues', [$c('Jane Doe, 52', 'Doe, 55')], $hay)), 'conflict: a side that isn\'t in the text → dropped (hallucination guard)');
check(cd_call('is_clean_report', cd_call('build_report_from_issues', [$c('Doe, 54', 'DOE, 54')], $hay)), 'conflict: two "versions" that differ only in case → dropped');
$r = cd_call('build_report_from_issues', [$c('Jane Doe, 52', 'Doe, 54'), $c('Doe, 54', 'Jane Doe, 52'), ['location' => 'BODY', 'type' => 'spelling', 'bad' => 'said no', 'good' => 'said No']], $hay);
check(substr_count($r, "doesn't match") === 1, 'conflict: the same pair either way round → reported once', $r);
$r = cd_call('build_report_from_issues', [$c('Mayor Doe, 52', 'Doe, 54', 'BODY')], $hay);
check($r === "1. TITLE: 'Mayor Doe, 52' doesn't match 'Doe, 54' — check which is right", 'conflict: the location follows where \'bad\' is (title vs body)', $r);
$r = cd_call('build_report_from_issues', [['location' => 'BODY', 'type' => 'spelling', 'bad' => 'Doe, 54', 'good' => 'Doe, 55']], $hay);
check($r === "1. BODY: change 'Doe, 54' to 'Doe, 55'", 'non-conflict findings unchanged (good needn\'t be in the text)');

/* ------------------------------------- 2.1 built-in prompts = the default */
$fx = dirname(__DIR__) . '/fixtures/';
foreach (['typo-prompt-2.1.txt' => 'typo', 'typo-prompt-2.2.txt' => 'typo', 'notes-prompt-2.1.txt' => 'notes', 'notes-prompt-1.16.txt' => 'notes', 'notes-prompt-2.2.txt' => 'notes', 'notes-prompt-2.2.1.txt' => 'notes', 'notes-prompt-2.2.2.txt' => 'notes', 'notes-prompt-2.2.3.txt' => 'notes', 'notes-prompt-2.5.0.txt' => 'notes', 'notes-prompt-2.5.1.txt' => 'notes'] as $f => $kind) {
    $stored = file_get_contents($fx . $f);
    $def = $kind === 'typo' ? OGM_Editorial_QA::default_typo_instructions() : OGM_Editorial_QA::default_notes_instructions();
    check(strpos($stored, "\r\n") !== false && cd_call('custom_prompt', $stored, $def) === '', "past default: $f (CRLF, as a browser saves it) reads as the default");
}
settings_on(['notes_instructions' => file_get_contents($fx . 'notes-prompt-2.1.txt')]);
$cur = OGM_Editorial_QA::default_notes_instructions() . "\n\n" . OGM_Editorial_QA::adds_instruction(2);
check(cd_call('notes_instructions', false) === $cur, 'past default: a site holding 2.1\'s notes prompt gets the current one');
settings_on(['notes_instructions' => file_get_contents($fx . 'notes-prompt-2.2.txt')]);
check(cd_call('notes_instructions', false) === $cur && strpos(cd_call('notes_instructions', false), 'Never break up an exchange') !== false, 'past default (2.2.1): a site holding 2.2.0\'s notes prompt gets the current one');
check(file_get_contents($fx . 'notes-prompt-2.2.txt') !== OGM_Editorial_QA::default_notes_instructions() && strpos(file_get_contents($fx . 'notes-prompt-2.2.txt'), 'Never break up an exchange') === false, 'fixture: notes-prompt-2.2.txt is 2.2.0\'s text, not the current one');
settings_on(['notes_instructions' => file_get_contents($fx . 'notes-prompt-2.2.1.txt')]);
check(cd_call('notes_instructions', false) === $cur, 'past default (2.2.2): a site holding 2.2.1\'s notes prompt gets the current one');
check(strpos(file_get_contents($fx . 'notes-prompt-2.2.1.txt'), 'Never break up an exchange') !== false && strpos(file_get_contents($fx . 'notes-prompt-2.2.1.txt'), 'Skip textbook explainers') === false, 'fixture: notes-prompt-2.2.1.txt is 2.2.1\'s text');
settings_on(['notes_instructions' => file_get_contents($fx . 'notes-prompt-2.2.2.txt')]);
check(cd_call('notes_instructions', false) === $cur, 'past default (2.2.3): a site holding 2.2.2\'s notes prompt gets the current one');
// 2.5.0: a site holding the 2.2.3–2.4.x default (saved from Settings) gets the new one.
settings_on(['notes_instructions' => file_get_contents($fx . 'notes-prompt-2.2.3.txt')]);
check(cd_call('notes_instructions', false) === $cur && strpos(cd_call('notes_instructions', false), 'moves the story along') !== false, 'past default (2.5.0): a site holding 2.2.3–2.4.x\'s notes prompt gets the current one');
check(strpos(file_get_contents($fx . 'notes-prompt-2.2.3.txt'), 'something to ask them for') !== false && strpos(file_get_contents($fx . 'notes-prompt-2.2.3.txt'), 'Skip textbook explainers') !== false && strpos(file_get_contents($fx . 'notes-prompt-2.2.3.txt'), 'moves the story along') === false, 'fixture: notes-prompt-2.2.3.txt is 2.2.3–2.4.x\'s text');
// A customized prompt keeps its words — and still gets the count line.
settings_on(['notes_instructions' => 'Suggest additions.', 'notes_adds' => 3]);
check(cd_call('notes_instructions', false, 3) === "Suggest additions.\n\n" . OGM_Editorial_QA::adds_instruction(3), 'custom prompt (2.5.0): used as written, then the count line');
check(strpos(file_get_contents($fx . 'notes-prompt-2.2.2.txt'), 'Skip textbook explainers') !== false && strpos(file_get_contents($fx . 'notes-prompt-2.2.2.txt'), 'something to ask them for') === false, 'fixture: notes-prompt-2.2.2.txt is 2.2.2\'s text');

/* ------------------------------- 2.2.2: a line that is only a web address */
// WordPress turns such a line into an embed (video, post or tweet card). It
// isn't text: the typo check drops it, Editor's Notes see only the site, and
// the address itself — path and query — is never sent.
$EMB = "<p>Intro paragraph about the fee.</p>\nhttps://www.youtube.com/watch?v=abc123&t=5\n<p>More text.</p>\r\nhttps://x.com/someone/status/12345?s=20\r\n"
     . "<p>Read it at https://example.com/page in the middle of a sentence.</p>\n"
     . "<!-- wp:embed {\"url\":\"https://cityhall.example.org/ordinance\"} -->\n<figure class=\"wp-block-embed\"><div class=\"wp-block-embed__wrapper\">\nHTTPS://WWW.CityHall.Example.org/ordinance?id=7\n</div></figure>\n<!-- /wp:embed -->\n"
     . "<p>&nbsp; https://news.example.net/a-story &nbsp;</p>\n<p>Last line.</p>";
$scan = cd_call('prepare_text_for_scan', 'Fee story', $EMB, true);
foreach (['youtube', 'watch', 'abc123', 'x.com', 'status', '12345', 'cityhall', 'ordinance', 'news.example.net'] as $gone) {
    check(stripos($scan, $gone) === false, "embed line, typo check: '$gone' never sent", $scan);
}
check(strpos($scan, 'Intro paragraph about the fee.') !== false && strpos($scan, 'More text.') !== false && strpos($scan, 'Last line.') !== false
    && strpos($scan, 'Read it at https://example.com/page in the middle of a sentence.') !== false, 'embed line, typo check: the text around it, and an address inside a sentence, are kept', $scan);
$mat = cd_call('notes_material', cd_add_post(['ID' => 77, 'post_title' => 'Fee story', 'post_content' => $EMB, 'post_type' => 'post', 'post_status' => 'draft']));
$joined = implode("\n", $mat['paragraphs']);
check(in_array('⟦embedded link from youtube.com⟧', $mat['paragraphs'], true) && in_array('⟦embedded link from x.com⟧', $mat['paragraphs'], true)
    && in_array('⟦embedded link from cityhall.example.org⟧', $mat['paragraphs'], true) && in_array('⟦embedded link from news.example.net⟧', $mat['paragraphs'], true), 'embed line, notes: marked as an embed from its site (lowercase, no www.)', $mat['paragraphs']);
check(strpos($joined, 'watch') === false && strpos($joined, 'status') === false && strpos($joined, '?') === false && strpos($joined, 'ordinance') === false && strpos($joined, 'a-story') === false, 'embed line, notes: no path or query is sent', $joined);
check(strpos($joined, 'Read it at https://example.com/page in the middle of a sentence.') !== false && count($mat['paragraphs']) === 8, 'embed line, notes: an address inside a sentence is text; each embed keeps its own paragraph number', $mat['paragraphs']);
check(strpos(cd_call('notes_material', cd_add_post(['ID' => 78, 'post_title' => 'T', 'post_content' => "<p>Text first.</p>\nSee https://x.com/a for more.\n<p>End.</p>", 'post_type' => 'post', 'post_status' => 'draft']))['paragraphs'][1], 'See https://x.com/a for more.') === 0, 'embed line: a line with words besides the address is left alone');
check(cd_call('custom_prompt', "Our own rules.\r\nTwo lines.", OGM_Editorial_QA::default_notes_instructions()) === "Our own rules.\nTwo lines.", 'a real custom prompt is still used');

/* ------------------------- 2.3.0: a typo that spells another real word */
// A one-letter slip like "lone" → "long" spells a real word, so the
// misspelling rule misses it and "when in doubt, leave it out" lets it go.
$p = OGM_Editorial_QA::default_typo_instructions();
$RW = '- A typo that spells another real word (type "spelling"): a word one or two letters off from the word the sentence clearly needs, especially when the text uses the right phrase elsewhere ("the sate budget" where the text elsewhere says "the state budget") or the sentence makes no sense as written ("form the start", "an untied front"). Never flag a word that makes sense as written.';
check(strpos($p, "Make the smallest change that fixes it.\n" . $RW . "\n- The text contradicting itself (type \"conflict\")") !== false, 'typo prompt (2.3.0): the real-word rule, its own line between grammar and conflicts');
check(strpos($p, 'holdout') === false, 'typo prompt: its examples aren\'t taken from a story it was tested on');
$fx22 = file_get_contents($fx . 'typo-prompt-2.2.txt');
check(strpos($fx22, 'The text contradicting itself') !== false && strpos($fx22, 'another real word') === false, 'fixture: typo-prompt-2.2.txt is 2.2\'s text (conflicts, no real-word rule)');
settings_on(['custom_instructions' => $fx22]);
check(cd_call('typo_instructions') === OGM_Editorial_QA::default_typo_instructions() && strpos(cd_call('typo_instructions'), 'another real word') !== false, 'past default (2.3.0): a site holding 2.2\'s typo prompt gets the current one');
settings_on(['custom_instructions' => $fx22 . "\r\n- Also flag the word irregardless."]);
check(strpos(cd_call('typo_instructions'), 'irregardless') !== false && strpos(cd_call('typo_instructions'), 'another real word') === false, 'an edited copy of 2.2\'s typo prompt stays as written (Reset to get the rule)');

/* ------------------------------- 2.3.0: why a draft or wording is missing */
// clean_wording() names the check that dropped it; the item stores that code
// as 'nodraft', and the box shows it only as data-no-draft — never the text.
function why_of($w, $kind = 'add', array $nums = []) {
    $why = 'unset';
    $args = [$w, $nums, $kind, &$why];
    $out = (new ReflectionMethod('OGM_Editorial_QA', 'clean_wording'))->invokeArgs(null, $args);
    return [$out, $why];
}
$NUMS = cd_call('story_numbers', $TITLE, $PARAS);
[$o, $y] = why_of(ONE);
check($o !== '' && $y === '', 'why: a kept draft → no reason', $y);
foreach ([
    'empty'      => [['', null, " \n\t "], 'add'],
    'paragraphs' => [["A first paragraph with enough words to clear the floor easily.\n\nA second one.\n\nA third one."], 'add'],
    'long'       => [[str_repeat('Parking downtown is busy every single day of the week. ', 25)], 'add'],
    'placeholder' => [['The plan began in [TK: year] with the council and grew over time.',
                       'The next hearing is [TK: the next scheduled hearing or trial date, if any, from the court docket entry], the clerk said this week.'], 'add'],
    'blanks'     => [['The plan began in [TK: a] with [TK: b], [TK: c] and [TK: d] on the council.'], ''],
    'bracket'    => [['The juror said [he] would not change his vote under any pressure from anyone.'], 'add'],
    'ending'     => [['Downtown parking has been free since the old meters were removed years ago'], 'add'],
    'short'      => [['Parking has been free since the old meters went.'], 'add'],
    'quote'      => [['The mayor called the plan “long overdue” at the meeting on Tuesday night downtown.'], 'add'],
    'contact'    => [['The council member declined to comment on the parking plan when asked on Tuesday.'], 'add'],
] as $code => [$inputs, $kind]) {
    foreach ($inputs as $in) {
        [$o, $y] = why_of($in, $kind);
        check($o === '' && $y === $code, "why: $code", json_encode([$in, $y]));
    }
}
[$o, $y] = why_of('The plan began in 2011 and grew over time, officials said.', '', $NUMS);
check($o === '' && $y === 'number', 'why: number (2.1 rules)', $y);
[$o, $y] = why_of('The plan began in [TK: year] and grew.', 'note');
check($o === '' && $y === 'placeholder', 'why (2.4.0): a 2.2 note\'s wording with a blank → placeholder', $y);
[$o, $y] = why_of('The plan began in [TK: year] and grew over time, officials said.', '');
check($o === 'The plan began in [TK: year] and grew over time, officials said.' && $y === '', 'why: a notes job 2.1 started still keeps its blanks (2.1 rules)', $y);
[$o, $y] = why_of('The next hearing is [TK: the next scheduled hearing or trial date, if any, from the court docket entry], the clerk said.', '');
check($o === '' && $y === 'bracket', 'why: under 2.1 rules a blank label over 60 characters is still a stray bracket', $y);
[$o, $y] = why_of(str_repeat('Fees rise. ', 40), 'note');
check($o === '' && $y === 'long', 'why: a note\'s wording over 400 characters → long', $y);
check(array_values(array_unique(OGM_Editorial_QA::NO_DRAFT_REASONS)) === OGM_Editorial_QA::NO_DRAFT_REASONS && count(OGM_Editorial_QA::NO_DRAFT_REASONS) === 11 && in_array('placeholder', OGM_Editorial_QA::NO_DRAFT_REASONS, true), 'why: eleven known codes (2.4.0 adds placeholder)');

$b = cd_call('build_adds', [
    ['paragraph' => 1, 'add' => 'A first.', 'check' => '', 'wording' => 'The mayor called the plan “long overdue” at the meeting on Tuesday night downtown.'],
    ['paragraph' => 2, 'add' => 'A second.', 'check' => '', 'wording' => ONE],
], $PARAS, true, $TITLE);
check($b[0]['wording'] === '' && $b[0]['nodraft'] === 'quote' && !array_key_exists('nodraft', $b[1]), 'record: a dropped draft keeps why; a kept one has no nodraft', json_encode($b));
$b = cd_call('build_adds', [['paragraph' => 1, 'add' => 'A first.', 'check' => '', 'wording' => '']], $PARAS, true, $TITLE);
check($b[0]['nodraft'] === 'empty', 'record: an empty draft → empty');
$b = cd_call('build_adds', [['paragraph' => 1, 'add' => 'A first.', 'check' => '', 'wording' => ONE]], $PARAS, false, $TITLE);
check(!array_key_exists('nodraft', $b[0]), 'record: drafts off → no nodraft');
$n = cd_call('build_notes', [
    ['type' => 'question', 'paragraph' => 1, 'note' => 'Ask about the vote.', 'why' => 'W.', 'wording' => 'They said “yes” to the plan at the meeting.'],
    ['type' => 'source', 'paragraph' => 1, 'note' => 'Link the agenda.', 'why' => 'W.', 'wording' => ''],
    ['type' => 'context', 'paragraph' => 2, 'note' => 'Explain the fee.', 'why' => 'W.', 'wording' => ''],
    ['type' => 'context', 'paragraph' => 3, 'note' => 'Explain the plan.', 'why' => 'W.', 'wording' => 'The plan began in 2011 and grew over time, officials said.'],
], $PARAS, true, $TITLE, true);
check($n[0]['nodraft'] === 'quote' && !array_key_exists('nodraft', $n[1]) && $n[2]['nodraft'] === 'empty' && !array_key_exists('nodraft', $n[3]), 'notes: why kept for dropped or empty wording; never on a source note or kept wording', json_encode($n));
$n = cd_call('build_notes', [['type' => 'question', 'paragraph' => 1, 'note' => 'Ask about the vote.', 'why' => 'W.', 'wording' => '']], $PARAS, false, $TITLE, true);
check(!array_key_exists('nodraft', $n[0]), 'notes: wording off → no nodraft');

cd_reset(); settings_on(); story_post();
cd_http_reply(200, openai_ok(['add' => [['paragraph' => 1, 'add' => 'Say when the next hearing is.', 'check' => 'The docket.',
    'wording' => 'The next hearing is [TK: the next scheduled hearing or trial date, if any, from the court docket entry], the clerk said this week.']], 'notes' => []]));
cd_call('generate_editor_notes', get_post(42), OGM_Editorial_QA::settings());
$rec3 = get_post_meta(42, '_ogm_eqa_notes', true);
$html = cd_call('render_notes_html', 42);
check(($rec3['add'][0]['nodraft'] ?? '') === 'placeholder' && strpos($html, '<li class="ogm-eqa-note ogm-eqa-add" data-no-draft="placeholder">') !== false, 'whole path (2.4.0): a blank — here one whose label runs past 60 characters — drops the draft, and the box says why', $html);
check(strpos($html, 'next scheduled hearing') === false && strpos($html, 'ogm-eqa-note-wording') === false, 'whole path: the dropped draft\'s text is never shown');

$nd = $rec3;
$nd['add'] = [
    ['paragraph' => 1, 'excerpt' => '', 'add' => 'A.', 'check' => '', 'wording' => '', 'flags' => [], 'nodraft' => 'blanks'],
    ['paragraph' => 2, 'excerpt' => '', 'add' => 'B.', 'check' => '', 'wording' => '', 'flags' => [], 'nodraft' => '"><script>x</script>'],
    ['paragraph' => 3, 'excerpt' => '', 'add' => 'C.', 'check' => '', 'wording' => ONE, 'flags' => [], 'nodraft' => 'quote'],
];
$nd['notes'] = [['type' => 'question', 'paragraph' => 1, 'excerpt' => '', 'note' => 'N.', 'why' => '', 'wording' => '', 'flags' => [], 'nodraft' => 'empty'],
                ['type' => 'context', 'paragraph' => 2, 'excerpt' => '', 'note' => 'M.', 'why' => '', 'wording' => '', 'flags' => [], 'nodraft' => ['quote']]];
update_post_meta(42, '_ogm_eqa_notes', wp_slash($nd));
$html = cd_call('render_notes_html', 42);
check(substr_count($html, 'data-no-draft=') === 2 && strpos($html, 'data-no-draft="blanks"') !== false && strpos($html, '<li class="ogm-eqa-note ogm-eqa-note-question" data-no-draft="empty">') !== false, 'render: data-no-draft on a paragraph to add and on a note', $html);
check(strpos($html, '<script>') === false && strpos($html, '<li class="ogm-eqa-note ogm-eqa-note-context">') !== false, 'render: an unknown or non-string code, or an item with its draft, gets no attribute');

cd_done('grow_test');
