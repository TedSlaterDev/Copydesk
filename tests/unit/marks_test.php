<?php
/**
 * 2.7.0: the typos marked in the post, and the Posts list's column.
 *
 * - Each laid-out fix line carries where it is (data-where="title"/"body")
 *   so the editor can mark its words; a line shown as written carries none.
 * - The "Mark the typos in the post" setting: on by default, saved as 0/1.
 * - The marks script loads only in the post editor, and only when the
 *   setting is on; the Posts list of a post type with the box gets the
 *   styles (for its pills) and no script; other lists get nothing.
 * - The column: just before Date (or last); a dash for a post never
 *   checked, Error, "n to fix", Clean; "Edited since the check" when the
 *   post has changed since (not for an error); other columns untouched.
 * - Review fixes: the quoted words encoded in full (an entity written out
 *   in the post shows as written, and the editor finds it); an empty cell
 *   for a post the viewer can't edit.
 * Run: php tests/unit/marks_test.php   (or bash tests/run.sh)
 */
require dirname(__DIR__) . '/bootstrap.php';

// Asset and screen stubs this suite needs (the bootstrap has none).
$GLOBALS['cd_assets'] = [];
$GLOBALS['cd_screen'] = null;
function plugin_dir_url($f) { return 'https://example.test/wp-content/plugins/copydesk/'; }
function wp_enqueue_script($h, $src = '', $deps = [], $ver = false, $foot = false) { $GLOBALS['cd_assets'][] = ['script', $h, $deps]; }
function wp_enqueue_style($h, $src = '', $deps = [], $ver = false) { $GLOBALS['cd_assets'][] = ['style', $h, $deps]; }
function wp_localize_script($h, $name, $data) { $GLOBALS['cd_assets'][] = ['data', $h, $name]; }
function get_current_screen() { return $GLOBALS['cd_screen']; }

function setup(array $s = []) {
    cd_reset();
    update_option('ogm_eqa_db_version', '2');
    update_option('ogm_eqa_settings', $s + ['provider' => 'openai', 'openai_api_key' => 'k', 'openai_model' => 'gpt-6-luna', 'post_types' => ['post']]);
    cd_add_post(['ID' => 42, 'post_title' => 'Concil approves parking fee', 'post_content' => "<p>He admitted to the investigators to using a bat, and teh rest followed.</p>", 'post_type' => 'post', 'post_status' => 'draft']);
    $GLOBALS['cd_assets'] = [];
}
function assets($hook) { $GLOBALS['cd_assets'] = []; OGM_Editorial_QA::enqueue_admin_assets($hook); return $GLOBALS['cd_assets']; }
function has_asset($list, $type, $h) { foreach ($list as $a) if ($a[0] === $type && $a[1] === $h) return $a; return null; }
function cell($id) { ob_start(); OGM_Editorial_QA::render_posts_column('ogm_eqa_typos', $id); return ob_get_clean(); }
// 2.10.0: every cell is wrapped, for the list's Check to replace.
function wrapped($inner, $id = 42) { return '<span class="ogm-eqa-col" data-post-id="' . $id . '">' . $inner . '</span>'; }
function checked_now($id) {
    $hash = cd_call('typos_material', get_post($id), OGM_Editorial_QA::settings())['hash'];
    update_post_meta($id, '_ogm_eqa_scanned_hash', $hash);
}

/* -------------------------------------------------- where each fix is */
setup();
$f = function ($line) { return cd_call('fix_html', $line); };
check($f("BODY: change 'teh' to 'the'")[2] === 'body', 'fix: a body fix says body');
check($f("TITLE: change 'Concil' to 'Council'")[2] === 'title', 'fix: a headline fix says title');
check($f("BODY: 'voted 5-2' doesn't match 'voted 5-3' — check which is right")[2] === 'body', 'fix: a mismatch says where too');
check($f("Consider rephrasing.")[2] === '' && $f("BODY: change 'a' to ' to 'b'")[2] === '', 'fix: a line shown as written says nowhere (nothing to mark)');
update_post_meta(42, '_ogm_eqa_report', "1. BODY: change 'teh' to 'the'\n2. TITLE: change 'Concil' to 'Council'\n3. BODY: 'voted 5-2' doesn't match 'voted 5-3' — check which is right\n4. Consider rephrasing.");
update_post_meta(42, '_ogm_eqa_issue_count', 4);
$html = cd_call('render_report_html', 42);
check(strpos($html, '<li class="ogm-eqa-fix" data-where="body"><span class="screen-reader-text">Change </span><span class="ogm-eqa-fix-bad">teh</span>') !== false, 'box: a body fix\'s line carries data-where="body"', $html);
check(strpos($html, '<li class="ogm-eqa-fix" data-where="title"><span class="ogm-eqa-fix-where">Headline') !== false, 'box: a headline fix\'s line carries data-where="title"');
check(strpos($html, '<li class="ogm-eqa-fix ogm-eqa-fix-conflict" data-where="body">') !== false, 'box: a mismatch\'s line too');
check(strpos($html, '<li class="ogm-eqa-fix">Consider rephrasing.</li>') !== false, 'box: a line shown as written carries none');
check(strpos($html, 'ogm-eqa-show') === false, 'box: no Show button from the server — the editor adds one only where the words are found');
// The report quotes words as a reader sees them: encoded in full, so an
// entity written out in the post shows as written (and the editor, which
// reads the box's text, finds it).
check($f("BODY: change '&lt;p&gt; tagg' to '&lt;p&gt; tag'")[1] === '<span class="screen-reader-text">Change </span><span class="ogm-eqa-fix-bad">&amp;lt;p&amp;gt; tagg</span><span class="screen-reader-text"> to </span><span class="ogm-eqa-fix-arrow" aria-hidden="true">→</span><span class="ogm-eqa-fix-good">&amp;lt;p&amp;gt; tag</span>', 'fix: an entity written out in the post is shown as written', $f("BODY: change '&lt;p&gt; tagg' to '&lt;p&gt; tag'")[1]);
check(strpos($f("BODY: change 'AT&T's <b> \"deal\"' to 'AT&T's deal'")[1], '<span class="ogm-eqa-fix-bad">AT&amp;T&#039;s &lt;b&gt; &quot;deal&quot;</span>') !== false, 'fix: plain &, <, quotes encoded as usual');
check(strpos($f("BODY: 'Q&amp;A' doesn't match 'Q&A' — check which is right")[1], '<span class="ogm-eqa-fix-both">Q&amp;amp;A</span> or <span class="ogm-eqa-fix-both">Q&amp;A</span>') !== false, 'fix: a mismatch\'s words encoded in full too');
check($f("Look at &amp; fix <this>")[1] === 'Look at &amp;amp; fix &lt;this&gt;', 'fix: a line shown as written, in full too');

/* ------------------------------------------------------------- setting */
setup();
check((int)OGM_Editorial_QA::settings()['highlight'] === 1, 'setting: marks on by default (a site upgraded without the setting too)');
check(OGM_Editorial_QA::sanitize_settings(['highlight' => '1'])['highlight'] === 1, 'setting: saved on as 1');
check(OGM_Editorial_QA::sanitize_settings([])['highlight'] === 0, 'setting: an unticked box saves 0');

/* -------------------------------------------------------------- assets */
setup();
$a = assets('post.php');
$admin = has_asset($a, 'script', 'ogm-eqa-admin');
check(has_asset($a, 'script', 'ogm-eqa-marks') && $admin && in_array('ogm-eqa-marks', $admin[2], true) && in_array('jquery', $admin[2], true), 'editor: the marks script loads first (the box script depends on it)', $a);
check((bool)has_asset(assets('post-new.php'), 'script', 'ogm-eqa-marks'), 'a new post\'s editor: the marks script too');
setup(['highlight' => 0]);
$a = assets('post.php');
check(!has_asset($a, 'script', 'ogm-eqa-marks') && has_asset($a, 'script', 'ogm-eqa-admin')[2] === ['jquery'], 'setting off: no marks script; the box script as before', $a);
setup();
$a = assets('toplevel_page_ogm-editorial-qa-settings');
check(!has_asset($a, 'script', 'ogm-eqa-marks') && has_asset($a, 'script', 'ogm-eqa-admin'), 'Settings: the admin script, no marks script');
$GLOBALS['cd_screen'] = (object)['post_type' => 'post'];
$a = assets('edit.php');
check($a === [['style', 'ogm-eqa-admin-css', ['dashicons']], ['script', 'ogm-eqa-admin', ['jquery', 'wp-a11y']], ['data', 'ogm-eqa-admin', 'OGM_EQA']], 'Posts list: our styles (for the pills) and (2.10.0) the box script, for Check; no marks script', $a);
setup(['openai_api_key' => '']);
$GLOBALS['cd_screen'] = (object)['post_type' => 'post'];
$a = assets('edit.php');
check($a === [['style', 'ogm-eqa-admin-css', ['dashicons']]], 'Posts list with no API key (no Check buttons): our styles only', $a);
setup();
$GLOBALS['cd_screen'] = (object)['post_type' => 'post'];
$GLOBALS['cd_screen'] = (object)['post_type' => 'page'];
check(assets('edit.php') === [], 'Pages list (no box on pages): nothing loaded');
$GLOBALS['cd_screen'] = null;
check(assets('index.php') === [], 'Dashboard: nothing loaded');

/* --------------------------------------------------------------- column */
setup();
$cols = OGM_Editorial_QA::add_posts_column(['cb' => '<input type="checkbox" />', 'title' => 'Title', 'author' => 'Author', 'comments' => 'Comments', 'date' => 'Date']);
check(array_keys($cols) === ['cb', 'title', 'author', 'comments', 'ogm_eqa_typos', 'date'] && $cols['ogm_eqa_typos'] === 'Typos &amp; grammar', 'column: "Typos & grammar", just before Date', $cols);
$cols = OGM_Editorial_QA::add_posts_column(['cb' => '', 'title' => 'Title']);
check(array_keys($cols) === ['cb', 'title', 'ogm_eqa_typos'], 'column: last when the list has no Date', $cols);

check(cell(42) === '<span class="ogm-eqa-col" data-post-id="42" data-title="Concil approves parking fee"><span class="screen-reader-text">Not checked. </span><button type="button" class="button button-small ogm-eqa-col-check">Check<span class="screen-reader-text"> typos and grammar: Concil approves parking fee</span></button><span class="ogm-eqa-col-status"></span></span>', 'cell (2.10.0): Check for a post never checked ("Not checked" for screen readers)', cell(42));
setup(['openai_api_key' => '']);
check(cell(42) === wrapped('<span aria-hidden="true">—</span><span class="screen-reader-text">Not checked</span>'), 'cell: a dash for a post never checked when there\'s no API key', cell(42));
setup();
ob_start(); OGM_Editorial_QA::render_posts_column('title', 42); $other = ob_get_clean();
check($other === '', 'cell: another column prints nothing of ours');

update_post_meta(42, '_ogm_eqa_report', "1. BODY: change 'teh' to 'the'\n2. TITLE: change 'Concil' to 'Council'");
update_post_meta(42, '_ogm_eqa_issue_count', 2);
checked_now(42);
check(cell(42) === wrapped('<span class="ogm-eqa-badge ogm-eqa-badge-bad">2 to fix</span>'), 'cell: "2 to fix" — the box\'s pill', cell(42));
cd_add_post(['ID' => 42, 'post_title' => 'Council approves parking fee', 'post_content' => "<p>He admitted to the investigators to using a bat, and teh rest followed.</p>", 'post_type' => 'post', 'post_status' => 'draft']);
check(cell(42) === wrapped('<span class="ogm-eqa-badge ogm-eqa-badge-bad">2 to fix</span><span class="ogm-eqa-col-stale">Edited since the check</span>'), 'cell: edited since the check — the count may be out of date', cell(42));
update_post_meta(42, '_ogm_eqa_error', 'The provider timed out.');
check(cell(42) === wrapped('<span class="ogm-eqa-badge ogm-eqa-badge-bad">Error</span>'), 'cell: Error when the last check failed (and no "edited since")', cell(42));
delete_post_meta(42, '_ogm_eqa_error');
delete_post_meta(42, '_ogm_eqa_report');
update_post_meta(42, '_ogm_eqa_error', 'Failed.');
check(cell(42) === wrapped('<span class="ogm-eqa-badge ogm-eqa-badge-bad">Error</span>'), 'cell: Error for a post whose only check failed');
delete_post_meta(42, '_ogm_eqa_error');
update_post_meta(42, '_ogm_eqa_report', OGM_Editorial_QA::NO_TYPOS);
update_post_meta(42, '_ogm_eqa_issue_count', 0);
checked_now(42);
check(cell(42) === wrapped('<span class="ogm-eqa-badge ogm-eqa-badge-good">Clean</span>'), 'cell: Clean', cell(42));
update_post_meta(42, '_ogm_eqa_report', "1. BODY: change 'teh' to 'the'");
update_post_meta(42, '_ogm_eqa_issue_count', 1);
delete_post_meta(42, '_ogm_eqa_scanned_hash');
check(cell(42) === wrapped('<span class="ogm-eqa-badge ogm-eqa-badge-bad">1 to fix</span>'), 'cell: a result with no stored hash (from an old version) isn\'t called edited', cell(42));
$before = $GLOBALS['cd_http_log'];
cell(42);
check($GLOBALS['cd_http_log'] === $before, 'cell: reads stored meta only — sends nothing');
// Like the box: only for someone who can edit the post (the list shows
// other authors' drafts to anyone who can edit posts).
$GLOBALS['cd_caps']['edit_post'] = false;
check(cell(42) === '', 'cell: empty for a post the viewer can\'t edit — no result, no "Not checked"', cell(42));
$GLOBALS['cd_caps']['edit_post'] = true;

cd_done('marks_test');
