<?php
/**
 * 2.5.2: a paragraph to add never splits one speaker's words.
 *
 * - The default notes prompt already kept an exchange (questions and answers,
 *   a back-and-forth) together. It now also keeps one person's words together:
 *   when a paragraph reports or leads into what someone said and the next one
 *   quotes them, the new paragraph goes after the quote, not between.
 * - The rule lives in the editable prompt, like the exchange rule, so a site
 *   with its own prompt keeps that prompt as written.
 * - A site holding 2.5.1's default prompt (saved from Settings) gets the new one.
 * Run: php tests/unit/speaker_test.php   (or bash tests/run.sh)
 */
require dirname(__DIR__) . '/bootstrap.php';

function settings_on(array $over = []) {
    update_option('ogm_eqa_db_version', '2');
    update_option('ogm_eqa_settings', $over + ['provider' => 'openai', 'openai_api_key' => 'k', 'openai_model' => 'gpt-6-luna',
        'anthropic_api_key' => 'ak', 'anthropic_model' => 'claude-haiku-5-5', 'notes_enabled' => 1, 'post_types' => ['post']]);
}

$RULE = 'Don\'t split one speaker\'s words either: when a paragraph reports or leads into what someone said and the next one quotes them, name the last paragraph of that quote.';

/* --------------------------------------------------------------- prompt */
$def = OGM_Editorial_QA::default_notes_instructions();
check(strpos($def, $RULE) !== false, 'prompt (2.5.2): never between a speaker\'s words and their quote');
check(strpos($def, 'Never break up an exchange: when several paragraphs in a row trade questions and answers, or quote one back-and-forth, name the last of them. ' . $RULE) !== false,
    'prompt (2.5.2): on the paragraph line, right after the exchange rule');
check(substr_count($def, $RULE) === 1, 'prompt (2.5.2): said once');
check(strpos($def, 'never restate the paragraph it follows') !== false && strpos($def, 'With two or more, make them different kinds') !== false, 'prompt: the 2.5.1 rules still there');

settings_on();
check(strpos(cd_call('notes_instructions', true, 2), $RULE) !== false, 'sent: the rule reaches the model (drafts on)');
check(strpos(cd_call('notes_instructions', false, 2), $RULE) !== false, 'sent: the rule reaches the model (drafts off)');
settings_on(['notes_instructions' => 'Suggest additions.']);
check(strpos(cd_call('notes_instructions', true, 2), $RULE) === false && strpos(cd_call('notes_instructions', true, 2), 'Suggest additions.') !== false,
    'custom prompt: kept as written (the rule is part of the editable prompt, not the fixed drafts block)');

/* ------------------------------------------- 2.5.1's prompt = the default */
$fx = dirname(__DIR__) . '/fixtures/notes-prompt-2.5.1.txt';
$stored = file_get_contents($fx);
check(strpos($stored, "\r\n") !== false && strpos($stored, 'never restate the paragraph it follows') !== false && strpos($stored, 'speaker\'s words') === false,
    'fixture: notes-prompt-2.5.1.txt is 2.5.1\'s text, CRLF as a browser saves it');
check(cd_call('custom_prompt', $stored, $def) === '', 'past default (2.5.2): 2.5.1\'s notes prompt reads as the default');
settings_on(['notes_instructions' => $stored]);
check(cd_call('notes_instructions', false, 2) === $def . "\n\n" . OGM_Editorial_QA::adds_instruction(2), 'past default (2.5.2): a site holding 2.5.1\'s prompt gets the current one');
check(strpos(cd_call('notes_instructions', false, 2), $RULE) !== false, 'past default (2.5.2): so it gets the speaker rule');
settings_on(['notes_instructions' => str_replace('the best first', 'the most useful first', $stored)]);
$own = cd_call('notes_instructions', false, 2);
check(strpos($own, 'the most useful first') !== false && strpos($own, $RULE) === false, 'an edited 2.5.1 prompt stays the site\'s own');

/* ---------------------------------------------- the current one is final */
settings_on(['notes_instructions' => str_replace("\n", "\r\n", $def) . "\r\n"]);
check(cd_call('notes_instructions', false, 2) === $def . "\n\n" . OGM_Editorial_QA::adds_instruction(2), 'a saved copy of the current default (CRLF) reads as the default');

cd_done('speaker_test');
