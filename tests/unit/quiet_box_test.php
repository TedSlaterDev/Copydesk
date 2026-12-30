<?php
/**
 * 2.6.0: a quieter Copydesk box.
 *
 * - The "Checks the last saved version" hint sits beside the button.
 * - Each section's status pill (Clean, "n to fix", Error) is in its title,
 *   in a slot the script refills from the part's 'badge'; a clean report
 *   no longer repeats it in a line of its own.
 * - Fixes read as wrong → right: "LOC: change 'X' to 'Y'" as X → Y, a
 *   mismatch as "X or Y — the story says both", a title fix tagged
 *   Headline; screen readers hear "Change X to Y". Other lines show as
 *   written. No numbers; the reminder is one plain line after the list.
 * - A paragraph to add is one flat card: Copy in its top line, what it
 *   does as a caption, the draft's label for screen readers only.
 * - A paragraph that opens with a quote no longer shows two quote marks.
 * - Each check's estimated cost shows only to those who can open Costs.
 * Run: php tests/unit/quiet_box_test.php   (or bash tests/run.sh)
 */
require dirname(__DIR__) . '/bootstrap.php';

function setup() {
    cd_reset();
    update_option('ogm_eqa_db_version', '2');
    update_option('ogm_eqa_settings', ['provider' => 'openai', 'openai_api_key' => 'k', 'openai_model' => 'gpt-6-luna',
        'anthropic_api_key' => 'ak', 'anthropic_model' => 'claude-haiku-5-5', 'notes_enabled' => 1, 'post_types' => ['post']]);
    cd_add_post(['ID' => 42, 'post_title' => 'Council approves parking fee', 'post_content' => "<p>The council voted on Tuesday.</p>", 'post_type' => 'post', 'post_status' => 'draft']);
}
function box() { ob_start(); OGM_Editorial_QA::render_meta_box(get_post(42)); return ob_get_clean(); }
function typos() { return cd_call('part_state', 42, 'typos'); }

/* ------------------------------------------------------- the button row */
setup();
$box = box();
check(preg_match('#<p class="ogm-eqa-actions"><button[^>]*>Check this post</button><span class="description ogm-eqa-hint">Checks the last <strong>saved</strong> version\.</span></p>#', $box) === 1, 'hint: beside the button, in the same row', $box);
// 2.7.1: a progress bar under the row, in place of the spinner.
check(strpos(preg_replace('#<p class="ogm-eqa-videos-row">.*?</p>#s', '', $box), 'spinner') === false && preg_match('#</p><div class="ogm-eqa-progress" hidden><div class="ogm-eqa-progress-track" role="progressbar" aria-label="Check progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><div class="ogm-eqa-progress-fill"></div></div><p class="ogm-eqa-progress-note"></p></div><p class="ogm-eqa-status"#', $box) === 1, 'progress (2.7.1): a hidden, labelled bar right under the button row; no spinner', $box);
check(substr_count($box, 'ogm-eqa-hint') === 1 && strpos($box, 'version of the post') === false, 'hint: once, the shorter wording');

/* ------------------------------------------------------- the status pill */
check(typos()['badge'] === '' && strpos($box, '<h3 class="ogm-eqa-section-title">Typos &amp; grammar <span class="ogm-eqa-section-badge"></span></h3>') !== false, 'pill: none before the first check (an empty slot)');
update_post_meta(42, '_ogm_eqa_report', 'No typos or grammar errors found.');
update_post_meta(42, '_ogm_eqa_issue_count', 0);
update_post_meta(42, '_ogm_eqa_last_scanned_gmt', '2026-11-12 21:01:00');
$t = typos();
check($t['badge'] === '<span class="ogm-eqa-badge ogm-eqa-badge-good">Clean</span>', 'pill: Clean', $t['badge']);
check(strpos($t['html'], 'No typos or grammar errors found.') === false && strpos($t['html'], 'ogm-eqa-badge') === false && strpos($t['html'], 'Checked Nov 12') !== false, 'clean: no second "no errors" line, no pill in the body; just when it was checked', $t['html']);
check(strpos(box(), 'Typos &amp; grammar <span class="ogm-eqa-section-badge"><span class="ogm-eqa-badge ogm-eqa-badge-good">Clean</span></span></h3>') !== false, 'pill: printed in the title by the box');
update_post_meta(42, '_ogm_eqa_report', "1. BODY: change 'goverment' to 'government'\n2. TITLE: change 'Concil' to 'Council'\n3. BODY: 'Ventura, 54' doesn't match 'Ventura, 52' — check which is right");
update_post_meta(42, '_ogm_eqa_issue_count', 3);
$t = typos();
check($t['badge'] === '<span class="ogm-eqa-badge ogm-eqa-badge-bad">3 to fix</span>' && $t['status'] === 'issues', 'pill: "3 to fix"', $t['badge']);
update_post_meta(42, '_ogm_eqa_error', 'The provider timed out.');
$t = typos();
check($t['badge'] === '<span class="ogm-eqa-badge ogm-eqa-badge-bad">Error</span>' && strpos($t['html'], 'The provider timed out.') !== false && strpos($t['html'], 'ogm-eqa-fix') === false, 'pill: Error, with the reason in the body and no older fixes', $t);
delete_post_meta(42, '_ogm_eqa_error');
check(cd_call('part_state', 42, 'notes')['badge'] === '', 'pill: the notes section has none');

/* ------------------------------------------------------------- the fixes */
$html = typos()['html'];
check(strpos($html, '<ol') === false && strpos($html, '<ul class="ogm-eqa-list ogm-eqa-fixes">') !== false && substr_count($html, '<li class="ogm-eqa-fix') === 3, 'fixes: a plain list of 3, no numbers', $html);
check(strpos($html, '1.') === false && strpos($html, 'BODY') === false && strpos($html, 'TITLE') === false, 'fixes: no "1.", BODY or TITLE shown');
check(strpos($html, '<li class="ogm-eqa-fix" data-where="body"><span class="screen-reader-text">Change </span><span class="ogm-eqa-fix-bad">goverment</span><span class="screen-reader-text"> to </span><span class="ogm-eqa-fix-arrow" aria-hidden="true">→</span><span class="ogm-eqa-fix-good">government</span></li>') !== false,
    'fixes: wrong → right; screen readers hear "Change goverment to government"', $html);
check(strpos($html, '<li class="ogm-eqa-fix" data-where="title"><span class="ogm-eqa-fix-where">Headline<span class="screen-reader-text">:</span></span> <span class="screen-reader-text">Change </span><span class="ogm-eqa-fix-bad">Concil</span>') !== false, 'fixes: a title fix tagged Headline');
check(strpos($html, '<li class="ogm-eqa-fix ogm-eqa-fix-conflict" data-where="body"><span class="ogm-eqa-fix-both">Ventura, 54</span> or <span class="ogm-eqa-fix-both">Ventura, 52</span> <span class="ogm-eqa-fix-hint">— the story says both; check which is right</span></li>') !== false, 'fixes: a mismatch as "X or Y — the story says both"');
check(preg_match('#</ul><p class="ogm-eqa-disclaimer">AI can be wrong — skip any that aren’t really mistakes\.</p><p class="description ogm-eqa-foot">#', $html) === 1, 'fixes: the reminder is one plain line after the list, then the footer', $html);
check(strpos($html, 'may not actually be mistakes') === false && strpos($html, 'Heads up') === false, 'fixes: the old boxed "Heads up" line is gone');

$f = function ($line) { return cd_call('fix_html', $line); };
check($f("BODY: change 'on it's website' to 'on its website'")[1] === '<span class="screen-reader-text">Change </span><span class="ogm-eqa-fix-bad">on it&#039;s website</span><span class="screen-reader-text"> to </span><span class="ogm-eqa-fix-arrow" aria-hidden="true">→</span><span class="ogm-eqa-fix-good">on its website</span>', 'fix: an apostrophe inside the words still parses', $f("BODY: change 'on it's website' to 'on its website'"));
check(strpos($f("BODY: change '<b>teh</b>' to 'the'")[1], '<b>') === false && strpos($f("BODY: change '<b>teh</b>' to 'the'")[1], '&lt;b&gt;teh&lt;/b&gt;') !== false, 'fix: the words are escaped');
check($f('Consider rephrasing the second paragraph.') === ['', 'Consider rephrasing the second paragraph.', ''], 'fix: a line in another format shows as written');
check($f('<img src=x onerror=alert(1)>')[1] === '&lt;img src=x onerror=alert(1)&gt;', 'fix: and is escaped too');
check($f("BODY: change 'a' to 'b' and more")[0] === '' && strpos($f("BODY: change 'a' to 'b' and more")[1], 'ogm-eqa-fix-bad') === false, 'fix: a near miss isn\'t forced into the wrong → right form');

// 2.6.1 (review): a line that splits two ways shows as written, never as
// the wrong words struck out and the wrong words in bold.
$asWritten = function ($line) use ($f) { return $f($line) === ['', esc_html($line), '']; };
check($asWritten("BODY: change 'goin to 'em' to 'goin' to 'em'"), "fix: \"' to '\" inside the right words → shown as written", $f("BODY: change 'goin to 'em' to 'goin' to 'em'"));
check($asWritten("TITLE: change ''no' to 'Medicare for Al' plan' to ''no' to 'Medicare for All' plan'"), "fix: a headline with quoted phrases on both sides → shown as written");
check($asWritten("BODY: change 'from 'yes' to 'no' votes' to 'from yes to no votes'"), "fix: \"' to '\" inside the wrong words → shown as written too (either split could be meant)");
check($asWritten("BODY: change 'a' to ' to 'b'"), "fix: overlapping \"' to '\" counted → shown as written");
check($asWritten("BODY: 'Doe' doesn't match 'Roe' doesn't match 'Poe' — check which is right"), "fix: a mismatch line that splits two ways → shown as written");
check(strpos($f("BODY: change 'went to the store' to 'went to the stores'")[1], '<span class="ogm-eqa-fix-bad">went to the store</span>') !== false, "fix: ' to ' without quotes around it still parses (one split)", $f("BODY: change 'went to the store' to 'went to the stores'"));
check(strpos($f("BODY: 'Doe, 52' doesn't match 'Doe, 54' — check which is right")[1], 'ogm-eqa-fix-both') !== false, 'fix: a plain mismatch still parses');
$r = cd_call('build_report_from_issues', [['location' => 'BODY', 'type' => 'spelling', 'bad' => "goin to 'em", 'good' => "goin' to 'em"]], "TITLE:\nT\n\nBODY:\nWe're goin to 'em now.\n");
update_post_meta(42, '_ogm_eqa_report', $r);
update_post_meta(42, '_ogm_eqa_issue_count', 1);
$h = typos()['html'];
check(strpos($h, 'ogm-eqa-fix-bad') === false && strpos($h, '<li class="ogm-eqa-fix">BODY: change &#039;goin to &#039;em&#039; to &#039;goin&#039; to &#039;em&#039;</li>') !== false, 'fix: end to end, a stored two-way line shows as written in the box', $h);
update_post_meta(42, '_ogm_eqa_report', "1. BODY: change 'goverment' to 'government'\n2. TITLE: change 'Concil' to 'Council'\n3. BODY: 'Ventura, 54' doesn't match 'Ventura, 52' — check which is right");
update_post_meta(42, '_ogm_eqa_issue_count', 3);

/* -------------------------------------------------------------- the cost */
update_post_meta(42, '_ogm_eqa_cost_micros', 4000);
$GLOBALS['cd_caps']['manage_options'] = true;
check(strpos(typos()['html'], 'Checked Nov 12') !== false && strpos(typos()['html'], 'est. cost $0.0040') !== false, 'cost: an admin sees it beside the time');
$GLOBALS['cd_caps']['manage_options'] = false;
check(strpos(typos()['html'], 'Checked Nov 12') !== false && strpos(typos()['html'], 'est. cost') === false, 'cost: a writer sees only when it was checked', typos()['html']);

$rec = [
    'layout' => 'grow', 'order' => 'rank', 'gmt' => '2026-11-12 21:02:00', 'cost' => 15800, 'hash' => '',
    'add' => [
        ['paragraph' => 1, 'excerpt' => '"ICE law enforcement officers are trained to use…', 'add' => 'Explains what citizenship means here.', 'check' => 'Federal immigration law.',
         'wording' => 'U.S. citizens cannot be deported under immigration law. Federal officers can still arrest citizens for crimes.', 'flags' => []],
        ['paragraph' => 0, 'excerpt' => '', 'add' => 'Add a response from the city.', 'check' => '', 'wording' => '', 'nodraft' => 'empty'],
    ],
    'notes' => [
        ['type' => 'source', 'paragraph' => 1, 'excerpt' => '“The fee starts in March,” the mayor said…', 'note' => 'Link the ordinance.', 'why' => 'Readers can see it.', 'wording' => ''],
    ],
];
update_post_meta(42, '_ogm_eqa_notes', $rec);
$GLOBALS['cd_caps']['manage_options'] = false;
$n = cd_call('render_notes_html', 42);
check(strpos($n, 'Written Nov 12') !== false && strpos($n, 'est. cost') === false, 'cost: not on a writer\'s notes either', $n);
$GLOBALS['cd_caps']['manage_options'] = true;
$n = cd_call('render_notes_html', 42);
check(strpos($n, 'est. cost $0.0158') !== false, 'cost: on an admin\'s notes');

/* ----------------------------------------------------- the paragraph cards */
check(preg_match('#<div class="ogm-eqa-note-head"><span class="ogm-eqa-note-type">Add after ¶1</span> <span class="ogm-eqa-note-where">[^<]*</span><button type="button" class="button button-small ogm-eqa-copy" data-copy="[^"]*" aria-label="Copy suggested paragraph">Copy</button></div>#u', $n) === 1, 'card: Copy in the top line', $n);
check(strpos($n, '<div class="ogm-eqa-note-text ogm-eqa-add-caption">Explains what citizenship means here.</div><div class="ogm-eqa-note-wording ogm-eqa-add-draft"><span class="ogm-eqa-note-wording-label screen-reader-text">Suggested paragraph</span><div class="ogm-eqa-note-wording-text"><p>U.S. citizens') !== false, 'card: what it does as a caption, then the draft; its label for screen readers only');
check(substr_count($n, 'ogm-eqa-copy') === 1, 'card: one Copy, on the drafted card only');
check(strpos($n, '<div class="ogm-eqa-note-text">Add a response from the city.</div>') !== false, 'card without a draft: what to add is the card\'s text, not a caption');
check(strpos($n, '“ICE law enforcement officers are trained to use…”') !== false && strpos($n, '““') === false && strpos($n, '“"') === false, 'excerpt: a paragraph opening with a quote shows one pair of quote marks', $n);
check(strpos($n, '¶1 · “The fee starts in March,” the mayor said…”') !== false, 'excerpt: a note\'s too; a quote mark mid-excerpt stays');

$q = function ($e) { return cd_call('quoted_excerpt', $e); };
check($q('The council voted 5-2 on Tuesday to…') === '“The council voted 5-2 on Tuesday to…”', 'excerpt: plain words get quote marks');
check($q('“We will appeal,” she said.') === '“We will appeal,” she said.”', 'excerpt: an opening quote gives way; the rest is left alone');
check($q('She said, “We will appeal.”') === '“She said, “We will appeal.””', 'excerpt: a quote that only ends the paragraph keeps its closing mark');
check($q('"Every word."') === '“Every word.”' && $q('“Every word.”') === '“Every word.”' && $q('“Every word…') === '“Every word…”', 'excerpt: a fully quoted paragraph, straight or curly, cut or not');
check($q('') === '“”' && $q('  The vote  ') === '“The vote”', 'excerpt: trimmed');

/* ------------------------------------------------------------ the styles */
$css = file_get_contents(dirname(__DIR__, 2) . '/ogm-eqa-admin.css');
check(strpos($css, '.ogm-eqa-box .ogm-eqa-disclaimer::before') === false && strpos($css, 'ol.ogm-eqa-list span') === false, 'css: no info icon on the reminder; the old list rule that greyed every span is gone');
check(strpos($css, '.ogm-eqa-fix-bad { color: #a12a2b; text-decoration: line-through;') !== false && strpos($css, '.ogm-eqa-fix-good { color: #0f6b2a; font-weight: 600; }') !== false, 'css: struck out and bold, not colour alone');
check(strpos($css, '.ogm-eqa-box .ogm-eqa-section-badge:empty { display: none; }') !== false && strpos($css, '.ogm-eqa-note-head .ogm-eqa-copy { margin-left: auto; }') !== false, 'css: an empty pill slot takes no room; Copy sits at the right of the top line');
preg_match('#/\* ---------- The Copydesk box \(post editor\).*?/\* Settings: "Refresh models"#s', $css, $m);
check(!empty($m[0]) && !preg_match('/color:\s*#(787c82|8c8f94|a7aaad)/i', $m[0]), 'css: no grey text lighter than #646970 in the box (AA)');
// 2.6.1 (review): a long address in a caption, note or "Check:" line wraps
// in the block-editor sidebar instead of pushing the sidebar sideways.
check(preg_match('/\.ogm-eqa-note-text \{[^}]*overflow-wrap: anywhere;/', $css) === 1 && preg_match('/\.ogm-eqa-note-why \{[^}]*overflow-wrap: anywhere;/', $css) === 1, 'css: note text, captions and Check lines wrap long words');

cd_done('quiet_box_test');
