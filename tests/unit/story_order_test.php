<?php
/**
 * 2.5.1: paragraphs to add that move the story along, shown in story order.
 *
 * - The default notes prompt no longer invites a paragraph to "simply retell"
 *   the story: each must say something the paragraphs around it don't, never
 *   restate the one it follows, and two or more should be different kinds.
 * - The fixed drafts block adds the same rule for the draft itself, and asks
 *   for no empty sentences (none to end on).
 * - A site holding 2.5.0's default prompt (saved from Settings) gets the new one.
 * - The paragraphs to add are chosen in the model's order (its best first,
 *   up to the count asked for), then shown in story order, "at the end" last.
 * Run: php tests/unit/story_order_test.php   (or bash tests/run.sh)
 */
require dirname(__DIR__) . '/bootstrap.php';

function settings_on(array $over = []) {
    update_option('ogm_eqa_db_version', '2');
    update_option('ogm_eqa_settings', $over + ['provider' => 'openai', 'openai_api_key' => 'k', 'openai_model' => 'gpt-6-luna',
        'anthropic_api_key' => 'ak', 'anthropic_model' => 'claude-haiku-5-5', 'notes_enabled' => 1, 'post_types' => ['post']]);
}

/* --------------------------------------------------------------- prompt */
$def = OGM_Editorial_QA::default_notes_instructions();
check(strpos($def, 'It can simply retell') === false, 'prompt (2.5.1): no longer invites a paragraph that only retells');
check(strpos($def, 'Each must tell the reader something the paragraphs around it don\'t already say: never restate the paragraph it follows.') !== false, 'prompt (2.5.1): never restate the paragraph it follows');
check(strpos($def, 'says what happens next or why it matters') !== false, 'prompt (2.5.1): what happens next, why it matters');
check(strpos($def, 'With two or more, make them different kinds, not all explanations of a term.') !== false, 'prompt (2.5.1): different kinds, not all definitions');
check(strpos($def, 'Add new facts only when you are sure of them.') !== false && strpos($def, 'moves the story along for the reader: it sums up where things stand') !== false, 'prompt (2.5.1): still sums up and moves along; new facts only when sure');

$wi = OGM_Editorial_QA::wording_instructions();
check(strpos($wi, 'But never repeat the paragraph it follows or the one after it: every sentence tells the reader something those paragraphs don\'t.') !== false, 'drafts block (2.5.1): never repeats the paragraphs around it');
check(strpos($wi, '- Make every sentence count. Don\'t pad with a sentence that only restates another or says nothing specific, and don\'t end on one') !== false
    && strpos($wi, 'End on a fact, what it means, or what comes next.') !== false, 'drafts block (2.5.1): no empty sentences, none to end on');
check(strpos($wi, 'Never leave a blank, placeholder, or bracket to fill in.') !== false && strpos($wi, 'at about a 5th-grade reading level') !== false, 'drafts block: the 2.5.0 rules still there');
$sent = cd_call('notes_instructions', true, 2);
check(strpos($sent, 'never restate the paragraph it follows') !== false && strpos($sent, 'Make every sentence count.') !== false, 'sent: both rules reach the model');
settings_on(['notes_instructions' => 'Suggest additions.']);
check(strpos(cd_call('notes_instructions', true, 2), 'Make every sentence count.') !== false, 'custom prompt: the drafts block\'s rule still applies (it isn\'t editable)');

/* ------------------------------------------- 2.5.0's prompt = the default */
$fx = dirname(__DIR__) . '/fixtures/notes-prompt-2.5.0.txt';
$stored = file_get_contents($fx);
check(strpos($stored, "\r\n") !== false && strpos($stored, 'It can simply retell the story\'s own facts more plainly') !== false && strpos($stored, 'never restate') === false, 'fixture: notes-prompt-2.5.0.txt is 2.5.0\'s text, CRLF as a browser saves it');
check(cd_call('custom_prompt', $stored, $def) === '', 'past default (2.5.1): 2.5.0\'s notes prompt reads as the default');
settings_on(['notes_instructions' => $stored]);
check(cd_call('notes_instructions', false, 2) === $def . "\n\n" . OGM_Editorial_QA::adds_instruction(2), 'past default (2.5.1): a site holding 2.5.0\'s prompt gets the current one');
settings_on(['notes_instructions' => str_replace('the best first', 'the most useful first', $stored)]);
check(strpos(cd_call('notes_instructions', false, 2), 'the most useful first') !== false, 'an edited 2.5.0 prompt stays the site\'s own');

/* ----------------------------------------------------------- story order */
$PARAS = ['The council voted 5 to 2 on Tuesday to approve a downtown parking fee.', 'The mayor said the roads need repair and the budget has no room left.',
          'Shop owners on Main Street said they worry the fee will keep shoppers away.', 'The fee starts next year and will cost two dollars an hour on weekdays.',
          'Sundays stay free under the plan the council passed.', 'A public meeting on the rollout is set for next month at city hall.'];
$item = function ($para, $tag) {
    return ['paragraph' => $para, 'add' => "Explains part $tag of the story.", 'check' => '',
        'wording' => "So the fee changes how people park downtown, part $tag. Drivers will pay at meters or with an app. The city says the money goes to roads."];
};
$paras = function ($out) { return array_column($out, 'paragraph'); };
$out = cd_call('build_adds', [$item(5, 'a'), $item(0, 'b'), $item(2, 'c')], $PARAS, true, 'Fee', 3);
check($paras($out) === [2, 5, 0], 'order: story order, "at the end" last', json_encode($paras($out)));
check($out[0]['add'] === 'Explains part c of the story.' && $out[0]['excerpt'] !== '' && $out[2]['excerpt'] === '', 'order: each item moves whole (text, excerpt)');
$out = cd_call('build_adds', [$item(5, 'a'), $item(0, 'b'), $item(2, 'c')], $PARAS, true, 'Fee', 2);
check($paras($out) === [5, 0], 'cap: the model\'s best two are kept (not the two earliest), then put in story order', json_encode($paras($out)));
$out = cd_call('build_adds', [$item(4, 'a'), $item(1, 'b')], $PARAS, true, 'Fee', 1);
check($paras($out) === [4], 'cap 1: the model\'s first, wherever it goes');
$out = cd_call('build_adds', [$item(99, 'a'), $item(3, 'b'), $item(-2, 'c')], $PARAS, true, 'Fee', 3);
check($paras($out) === [3, 0, 0] && $out[1]['add'] === 'Explains part a of the story.' && $out[2]['add'] === 'Explains part c of the story.', 'out of range = at the end: last, in the model\'s order', json_encode($out));
$out = cd_call('build_adds', [$item(4, 'a'), $item(4, 'b'), $item(1, 'c')], $PARAS, true, 'Fee', 3);
check($paras($out) === [1, 4, 4] && $out[1]['add'] === 'Explains part a of the story.', 'same paragraph twice: kept in the model\'s order (stable)');
$out = cd_call('build_adds', [$item(6, 'a'), $item(1, 'b')], $PARAS, false, 'Fee', 2);
check($paras($out) === [1, 6] && $out[0]['wording'] === '', 'drafts off: story order too');

// End to end: a finished job stores and shows them in story order.
cd_reset();
update_option('ogm_eqa_db_version', '2');
update_option('ogm_eqa_settings', ['provider' => 'openai', 'openai_api_key' => 'k', 'openai_model' => 'gpt-6-luna', 'notes_enabled' => 1, 'notes_wording' => 1, 'notes_adds' => 3, 'post_types' => ['post'], 'check_limit' => 0]);
$GLOBALS['cd_filters']['ogm_eqa_background'] = function ($on) { return false; };
$p = cd_add_post(['ID' => 40, 'post_title' => 'Council approves parking fee', 'post_content' => '<p>' . implode('</p><p>', $PARAS) . '</p>', 'post_type' => 'post', 'post_status' => 'draft']);
cd_http_reply(200, ['id' => 'r', 'status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode(['add' => [$item(6, 'a'), $item(0, 'b'), $item(2, 'c')], 'notes' => []])]]]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
$rec = cd_call('generate_editor_notes', $p, cd_call('settings'));
check(is_array($rec) && $paras($rec['add']) === [2, 6, 0], 'generate: the record holds them in story order', is_array($rec) ? json_encode($paras($rec['add'])) : print_r($rec, true));
update_post_meta(40, '_ogm_eqa_notes', wp_slash($rec));
$html = cd_call('render_notes_html', 40);
$a2 = strpos($html, 'Add after ¶2'); $a6 = strpos($html, 'Add after ¶6'); $end = strpos($html, 'Add at the end');
check($a2 !== false && $a6 !== false && $end !== false && $a2 < $a6 && $a6 < $end, 'render: ¶2, then ¶6, then at the end', substr(strip_tags($html), 0, 400));

// A record stored before 2.5.1 shows as it was stored.
$old = $rec; $old['add'] = array_reverse($rec['add']);
update_post_meta(40, '_ogm_eqa_notes', wp_slash($old));
$html = cd_call('render_notes_html', 40);
check(strpos($html, 'Add at the end') < strpos($html, 'Add after ¶2'), 'a stored record keeps its order (only new checks are sorted)');

cd_done('story_order_test');
