<?php
/**
 * 2.12.0: Reader connection — how much feeling a post should have.
 *
 * - Settings: on by default at level 4 (Heartfelt); saving, junk, and a form
 *   sent from a Settings page opened before the update.
 * - A post's own level (_ogm_eqa_connection), saved by its own AJAX action.
 * - It rides on the notes request: one fixed block and one schema property,
 *   both gone when it's off (the request is then the one without it).
 * - The reply is checked before it's stored: the reading, up to three ideas,
 *   and sample lines that only restate the story.
 * - The box: before a check, notes from before the update, a reading, a
 *   reading for another level, a post changed since, a post cut short.
 * Run: php tests/unit/connection_test.php   (or bash tests/run.sh)
 */
require dirname(__DIR__) . '/bootstrap.php';
function selected($a, $b, $echo = true) { return ''; }
if (!function_exists('get_post_types')) { function get_post_types($a = [], $o = 'names') { return ['post' => (object)['name' => 'post', 'label' => 'Posts', 'labels' => (object)['name' => 'Posts', 'singular_name' => 'Post']]]; } }
if (!function_exists('settings_fields')) { function settings_fields($g) {} }
if (!function_exists('submit_button')) { function submit_button(...$a) {} }
if (!function_exists('add_query_arg')) { function add_query_arg(...$a) { return is_string($a[0] ?? null) ? $a[0] : ''; } }

const P = [
    'The county council voted 4-3 on Monday to end the free Thursday lunch for veterans, saving $41,000 a year.',
    'The lunch has been served at the armory since 2008, and about 60 people come each week.',
    'Council member Lee Ortiz said the money is needed for road repairs, and that other programs remain open.',
    'Ray Dobbs, 71, has not missed a Thursday in 17 years. He said he may drive over next week anyway.',
];
function story(array $over = []) {
    return cd_add_post($over + ['ID' => 42, 'post_title' => 'Council ends veterans lunch', 'post_content' => '<p>' . implode("</p>\n<p>", P) . '</p>', 'post_type' => 'post', 'post_status' => 'draft', 'post_author' => 1]);
}
function setup(array $s = []) {
    cd_reset();
    update_option('ogm_eqa_db_version', '2');
    update_option('ogm_eqa_settings', $s + ['provider' => 'openai', 'openai_api_key' => 'k', 'openai_model' => 'gpt-6-luna',
        'anthropic_api_key' => 'ak', 'anthropic_model' => 'claude-haiku-5-5', 'notes_enabled' => 1, 'post_types' => ['post']]);
}
function s() { return OGM_Editorial_QA::settings(); }
function idea(array $o = []) { return $o + ['paragraph' => 2, 'heading' => 'Say what Thursday means to him', 'why' => 'The vote gets a face.', 'line' => 'For Ray Dobbs, Thursday has meant lunch at the armory.']; }
function reading(array $o = []) { return $o + ['fit' => 'cooler', 'summary' => 'The vote is clear, but Ray Dobbs appears only at the end.', 'ideas' => [idea()]]; }
function payload($c) { return ['add' => [], 'notes' => [['type' => 'source', 'paragraph' => 1, 'note' => 'Link the minutes.', 'why' => 'Readers can check.']]] + ($c === null ? [] : ['connection' => $c]); }
function reply($p) { return ['id' => 'resp_x', 'status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode($p)]]]], 'usage' => ['input_tokens' => 100, 'output_tokens' => 10]]; }
function typos_ok() { return reply(['issues' => []]); }
function sent($i = 0) { return json_decode((string)($GLOBALS['cd_http_log'][$i]['args']['body'] ?? ''), true); }
function build($raw, $level = 4) { return cd_call('build_connection', $raw, P, 'Council ends veterans lunch', $level); }
function line_kept($line) { return build(reading(['ideas' => [idea(['line' => $line])]]))['ideas'][0]['line'] ?? null; }
function set_level($v, array $extra = []) { return cd_ajax('ajax_connection', $extra + ['nonce' => 'n', 'post_id' => 42, 'level' => $v]); }
function box_html() { ob_start(); cd_call('render_meta_box', get_post(42)); return ob_get_clean(); }
function section() { return preg_match('/<div class="ogm-eqa-section ogm-eqa-section-connection".*?(?=<div class="ogm-eqa-section ogm-eqa-section-notes")/s', box_html(), $m) ? $m[0] : ''; }
function state() { return cd_call('connection_state', 42, s()); }
/** Write the story's notes (one direct request) with this reading in the reply. */
function read_it($c) { cd_http_reply(200, reply(payload($c))); return cd_call('generate_editor_notes', get_post(42), s()); }

/* ========================================================= settings === */
setup();
check(s()['connection_enabled'] === 1 && s()['connection_level'] === 4, 'default: on, at Heartfelt — a site that never saved it (an upgrade) gets this');
$save = function (array $in) { return OGM_Editorial_QA::sanitize_settings($in + ['provider' => 'openai', 'notes_enabled' => '1']); };
$r = $save(['connection_enabled' => '1', 'connection_level' => '2']);
check($r['connection_enabled'] === 1 && $r['connection_level'] === 2, 'save: on, level 2');
check($save(['connection_enabled' => '0', 'connection_level' => '2'])['connection_enabled'] === 0, 'save: unticked (the hidden 0) → off');
check($save(['connection_level' => '9'])['connection_level'] === 5 && $save(['connection_level' => '-3'])['connection_level'] === 1 && $save(['connection_level' => 'warm'])['connection_level'] === 4, 'save: out of range → the nearest end; junk → the default');
setup(['connection_enabled' => 0, 'connection_level' => 1]);
$r = $save([]);
check($r['connection_enabled'] === 0 && $r['connection_level'] === 1, 'save: a form without the fields (a page opened before the update) keeps what\'s stored');
setup();
$r = $save([]);
check($r['connection_enabled'] === 1 && $r['connection_level'] === 4, 'save: …or the defaults when nothing is');

setup(['connection_level' => 2]);
ob_start(); OGM_Editorial_QA::render_settings_page(); $page = ob_get_clean();
check(preg_match('/<input id="ogm-eqa-connection"[^>]*>/', $page, $m) === 1 && strpos($m[0], 'type="range" min="1" max="5" step="1" value="2"') !== false && strpos($m[0], 'aria-valuetext="Restrained"') !== false && strpos($m[0], 'aria-describedby="ogm-eqa-connection-about"') !== false, 'Settings: the slider at the saved level, named for screen readers', $m[0] ?? '');
check(preg_match('/data-levels="([^"]*)"/', $page, $m) === 1 && array_column(json_decode(html_entity_decode($m[1], ENT_QUOTES), true), 'name') === ['Just the facts', 'Restrained', 'Balanced', 'Heartfelt', 'Full voice'], 'Settings: the five levels, for the script', $m[1] ?? '');
check(strpos($page, '<p class="ogm-eqa-connection-name">Restrained</p>') !== false && strpos($page, 'No appeals to the reader.</p>') !== false && strpos($page, '<label for="ogm-eqa-connection">Reader connection</label>') !== false, 'Settings: the saved level\'s name and description, a label for the slider');
check(strpos($page, '[connection_enabled]" value="0"') !== false && strpos($page, '[connection_enabled]" value="0"') < strpos($page, '[connection_enabled]" value="1"'), 'Settings: the hidden 0 comes before the box, so a tick wins');
check(preg_match('/Reader connection<\/span><span class="value">Restrained</', $page) === 1, 'Settings: At a glance names the level');
setup(['notes_enabled' => 0]);
ob_start(); OGM_Editorial_QA::render_settings_page(); $page = ob_get_clean();
check(preg_match('/Reader connection<\/span><span class="value">Off</', $page) === 1, 'Settings: At a glance says Off while Editor\'s Notes are off');

/* ================================================= which level applies === */
setup(); story();
$lv = function () { return cd_call('connection_level', 42, s()); };
check($lv() === 4, 'level: the site\'s');
update_post_meta(42, '_ogm_eqa_connection', '2'); // the database hands meta back as text
check($lv() === 2, 'level: the post\'s own wins');
foreach (['9', '0', 'x', ''] as $junk) { update_post_meta(42, '_ogm_eqa_connection', $junk); check($lv() === 4, 'level: junk meta "' . $junk . '" → the site\'s'); }
update_post_meta(42, '_ogm_eqa_connection', 2);
setup(['connection_enabled' => 0]); story(); update_post_meta(42, '_ogm_eqa_connection', 2);
check($lv() === 0, 'level: off in Settings → off, whatever the post says');
setup(['notes_enabled' => 0]); story();
check($lv() === 0, 'level: Editor\'s Notes off → off');

/* ======================================================= the request === */
$block = function ($l) { return OGM_Editorial_QA::connection_instructions($l); };
foreach ([1 => 'Just the facts', 2 => 'Restrained', 3 => 'Balanced', 4 => 'Heartfelt', 5 => 'Full voice'] as $l => $name) {
    check(strpos($block($l), "This post should read at level $l, $name.") !== false && substr_count($block($l), 'should read at level') === 1, "prompt: names level $l");
}
check(strpos($block(1), 'never suggest adding feeling') !== false && strpos($block(4), 'never suggest adding feeling') === false, 'prompt: level 1 alone never adds feeling');
check(strpos($block(5), 'Leave its line "", and never say what the opinion should be') !== false && strpos($block(4), 'what the opinion should be') === false, 'prompt: level 5 alone asks the writer for their view, and never writes it');
check(strpos($block(4), 'Never invent a detail, a scene, a motive, or a quote') !== false && strpos($block(3), 'choose dignity over drama') !== false && strpos($block(4), 'treat them with dignity') !== false && strpos($block(4), 'set aside the rules against commenting on tone') !== false, 'prompt: the limits, and the rules it sets aside');

setup(); story(); read_it(reading());
$b = sent();
$c = $b['text']['format']['schema']['properties']['connection'] ?? [];
check(substr($b['instructions'], -strlen($block(4))) === $block(4), 'request: the Heartfelt block comes last');
check($b['text']['format']['schema']['required'] === ['add', 'notes', 'connection'] && $c['required'] === ['fit', 'summary', 'ideas'] && $c['additionalProperties'] === false && $c['properties']['ideas']['items']['required'] === ['paragraph', 'heading', 'why', 'line'] && $c['properties']['fit']['enum'] === ['cooler', 'right'], 'request: strict schema — every property required', json_encode($c));
check(!preg_match('/"(maxLength|minLength|maxItems|minItems|minimum|maximum)"/', json_encode($b['text']['format']['schema'])), 'request: no keyword Anthropic refuses');
check(count($GLOBALS['cd_http_log']) === 1, 'request: one request for both');
setup(['provider' => 'anthropic', 'notes_instructions' => 'MY PROMPT']); story(['post_title' => 'Council ends veterans lunch']); update_post_meta(42, '_ogm_eqa_connection', '5');
cd_http_reply(200, ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => json_encode(payload(reading()))]], 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]]);
$rec = cd_call('generate_editor_notes', get_post(42), s());
$b = sent();
check(strpos($b['system'], 'MY PROMPT') === 0 && substr($b['system'], -strlen($block(5))) === $block(5) && isset($b['output_config']['format']['schema']['properties']['connection']) && $rec['connection']['level'] === 5, 'request: Claude, a custom prompt, and the post\'s own level (Full voice)');

foreach ([['connection_enabled' => 0], ['connection_enabled' => 0, 'notes_wording' => 0]] as $off) {
    setup($off); story();
    $rec = read_it(reading());
    $b = sent();
    check(strpos($b['instructions'], 'Reader connection') === false && $b['text']['format']['schema']['required'] === ['add', 'notes'] && !isset($b['text']['format']['schema']['properties']['connection']) && !isset($rec['connection']), 'off: nothing about it in the request, and nothing stored');
}

/* =========================================================== the reply === */
$r = build(reading());
check($r['level'] === 4 && $r['fit'] === 'cooler' && $r['summary'] === 'The vote is clear, but Ray Dobbs appears only at the end.' && count($r['ideas']) === 1, 'reply: stored with the level it was read for');
check($r['ideas'][0] === ['paragraph' => 2, 'excerpt' => 'The lunch has been served at the armory…', 'heading' => 'Say what Thursday means to him', 'why' => 'The vote gets a face.', 'line' => 'For Ray Dobbs, Thursday has meant lunch at the armory.'], 'reply: an idea, with its paragraph\'s first words', json_encode($r['ideas'][0]));
foreach ([null, 'cooler', [], ['fit' => 'warm'], ['fit' => ['cooler']], ['summary' => 'x', 'ideas' => []]] as $i => $bad) check(build($bad) === null, "reply: no usable reading → none stored ($i)");
check(build(reading(), 0) === null && build(reading(), 6) === null, 'reply: a level that isn\'t one → none');
$many = build(reading(['ideas' => [idea(['heading' => 'One']), idea(['heading' => 'one!']), idea(['heading' => '  ']), 'junk', idea(['heading' => 'Two', 'paragraph' => 99]), idea(['heading' => 'Three', 'paragraph' => -1]), idea(['heading' => 'Four'])]]));
check(array_column($many['ideas'], 'heading') === ['One', 'Two', 'Three'] && array_column($many['ideas'], 'paragraph') === [2, 0, 0], 'reply: three at most, in the AI\'s order; repeats, blanks and junk dropped; a wrong ¶ = the whole post', json_encode($many['ideas']));
$x = build(reading(['summary' => '<b>Flat</b> <script>x</script>' . str_repeat('word ', 80), 'ideas' => [idea(['heading' => '<i>Lead</i> with him', 'why' => ['a']])]]));
check(strpos($x['summary'], '<') === false && mb_strlen($x['summary']) <= 241 && $x['ideas'][0]['heading'] === 'Lead with him' && $x['ideas'][0]['why'] === '', 'reply: tags stripped, length capped, a wrong type is blank');
check(build(reading(), 1)['fit'] === 'right' && build(reading(), 1)['ideas'] === [], 'level 1: nothing is cooler than Just the facts — right, and no suggestions');
$h = build(reading(['fit' => 'hotter']), 1);
check($h['fit'] === 'hotter' && count($h['ideas']) === 1 && $h['ideas'][0]['line'] === '', 'level 1, running hot: how to cool it, with no line to add');
check(build(reading(['ideas' => 'none']))['ideas'] === [] && build(['fit' => 'right'])['ideas'] === [], 'reply: ideas missing or not a list → none');

/* ---- sample lines: only what the story says, never in the writer's voice ---- */
foreach ([
    'Next Thursday, Ray Dobbs may drive to the armory anyway.' => 'a plain sentence',
    'For 17 years, Ray Dobbs has kept his Thursdays free. Next week he may drive over anyway.' => 'two sentences, a number from the story',
    'The council’s vote saves $41,000 a year and ends Ray’s Thursdays.' => 'an apostrophe, a figure from the story',
    'The US flag at the armory has flown over that lunch since 2008.' => '"US" is not "us"',
] as $l => $what) check(line_kept($l) === $l, "line kept: $what", (string)line_kept($l));
foreach ([
    'For 18 years, Ray Dobbs has kept his Thursdays free.' => 'a number the story doesn\'t have',
    'I think Ray Dobbs deserves better than this.' => 'first person (I)',
    'We owe Ray Dobbs a seat at that table.' => 'first person (We)',
    'Ray Dobbs reminds us what Thursday lunch is for.' => 'first person (us)',
    'This is our town, and Ray Dobbs lives in it.' => 'first person (our)',
    'It’s a loss I’ll remember, and Ray will too.' => 'first person (I’ll)',
    '“It was never about the food,” Ray Dobbs said.' => 'a made-up quotation',
    '&ldquo;It was never about the food,&rdquo; Ray said.' => 'a quotation in entities',
    'Ray Dobbs has gone every week since [TK: year].' => 'a blank',
    'Ray Dobbs declined to comment on the vote.' => 'a claim he was contacted',
    'Ray Dobbs may drive over next week and' => 'cut off',
    'Ray may go.' => 'too short',
    "Ray Dobbs may drive over anyway.\n\nThe doors will be locked by then." => 'two paragraphs',
    'He said he may drive over next week anyway.' => 'a sentence the story already has',
    '' => 'empty',
] as $l => $what) check(line_kept($l) === '', "line dropped, idea kept: $what", (string)line_kept($l));
check(line_kept(str_repeat('Ray Dobbs may drive over anyway, as he has before. ', 7)) === '', 'line dropped: over 300 characters');
check(line_kept(['x']) === '' && line_kept(null) === '', 'line dropped: not text');
check(cd_call('clean_wording', "One two three four five six seven eight nine ten.\n\nOne two three four five six seven eight nine ten.") !== '' && cd_call('clean_wording', 'Only nine words are in this one right here.') === '', 'paragraphs to add keep their own limits (two paragraphs, ten words)');

/* ========================================================= stored, shown === */
setup(); story();
$html = section();
check(strpos($html, 'Comes with Editor’s Notes when you click Check this post.') !== false && strpos($html, 'ogm-eqa-new-notes') === false && strpos($html, 'ogm-eqa-badge ') === false, 'box, never checked: what it is and what to click');
check(strpos($html, '<option value="0" selected>Site setting (Heartfelt)</option>') !== false && substr_count($html, '<option') === 6 && strpos($html, '<label for="ogm-eqa-connection-level"><span class="screen-reader-text">Reader connection for </span>This post</label>') !== false && !preg_match('/<select[^>]* name=/', $html), 'box: the menu, on the site setting, labelled, with no name to be saved with the post');
$all = box_html();
check(strpos($all, 'ogm-eqa-section-typos') < strpos($all, 'ogm-eqa-section-connection') && strpos($all, 'ogm-eqa-section-connection') < strpos($all, 'ogm-eqa-section-notes'), 'box: between Typos & grammar and Editor\'s Notes');

$rec = read_it(reading(['ideas' => [idea(), idea(['paragraph' => 4, 'heading' => 'Bring Ray Dobbs up from ¶4', 'why' => 'Readers meet him last.', 'line' => '']), idea(['paragraph' => 0, 'heading' => 'End on him, not the budget', 'line' => ''])]]));
$stored = get_post_meta(42, '_ogm_eqa_notes', true);
check($stored['connection']['level'] === 4 && $stored['connection'] === $rec['connection'] && count($stored['notes']) === 1, 'stored with the notes');
$html = section();
check(strpos($html, '<span class="ogm-eqa-badge ogm-eqa-badge-tone">Cooler than Heartfelt</span>') !== false && strpos($html, 'The vote is clear, but Ray Dobbs appears only at the end.') !== false, 'box, read: the reading in the title, why under it');
check(strpos($html, '<span class="ogm-eqa-note-type">After ¶2</span> <span class="ogm-eqa-note-where">“The lunch has been served at the armory…”</span>') !== false && strpos($html, '<span class="ogm-eqa-note-type">¶4</span>') !== false && strpos($html, '<span class="ogm-eqa-note-type">Whole post</span>') !== false, 'box, read: where each idea goes');
check(substr_count($html, 'ogm-eqa-copy') === 1 && strpos($html, 'data-copy="For Ray Dobbs, Thursday has meant lunch at the armory."') !== false && strpos($html, 'check them before you publish') !== false, 'box, read: Copy on the one line, and a reminder to check it');
check(strpos($html, 'ogm-eqa-stale') === false && strpos($html, 'ogm-eqa-new-notes') === false, 'box, read: nothing to say it\'s out of date');
check(state()['text'] === 'Reader connection: cooler than Heartfelt, 3 suggestions.', 'read aloud when the notes finish', state()['text']);
check(strpos(cd_call('render_notes_section', 42), 'Ray Dobbs up') === false, 'the notes section doesn\'t repeat it');

// Another level now: the reading stays, says what it was for, and how to redo it.
set_level('2');
$html = section();
check(strpos($html, 'This was read for Heartfelt. Write new notes to have it read for Restrained.') !== false && strpos($html, 'ogm-eqa-new-notes') !== false && strpos($html, 'Cooler than Heartfelt') !== false && strpos($html, '<option value="2" selected>Restrained</option>') !== false, 'box, level changed: says so, with Write new notes');
set_level('0');
check(strpos(section(), 'ogm-eqa-stale') === false, 'box, level changed back: current again, nothing sent');
$GLOBALS['cd_posts'][42]->post_content .= '<p>One more line was added here later.</p>';
check(strpos(section(), 'The post has changed since it was read. Write new notes to have it read again.') !== false, 'box, post changed: says so');
update_option('ogm_eqa_settings', ['notes_recheck' => 'new'] + get_option('ogm_eqa_settings'));
check(strpos(section(), 'Check this post to have it read again.') !== false && strpos(section(), 'ogm-eqa-new-notes') === false, 'box, new notes on every check: points to Check this post, no second button');

setup(); story(); read_it(reading(['fit' => 'right', 'ideas' => []]));
check(strpos(section(), 'ogm-eqa-badge-good">Right for Heartfelt</span>') !== false && strpos(section(), 'Nothing to suggest.') !== false && state()['text'] === 'Reader connection: right for Heartfelt, nothing to suggest.', 'box, right: a green pill and nothing to suggest');

setup(); story(); read_it(null);
check(!isset(get_post_meta(42, '_ogm_eqa_notes', true)['connection']) && strpos(section(), 'This post hasn’t been read for this yet. Write new notes to have it read for Heartfelt.') !== false && strpos(section(), 'ogm-eqa-new-notes') !== false, 'box, notes from before 2.12 (or a reply without a reading): not read yet, with Write new notes');

setup(); story(); read_it(reading(['summary' => 'He said "<script>alert(1)</script>" & left', 'ideas' => [idea(['heading' => 'Use <b>"his"</b> words & hands', 'line' => 'Ray & the others eat at Tom\'s old armory.'])]]));
$html = section();
check(strpos($html, '<script') === false && strpos($html, '<b>') === false && strpos($html, 'Use &quot;his&quot; words &amp; hands') !== false && strpos($html, 'data-copy="Ray &amp; the others eat at Tom&#039;s old armory."') !== false, 'box: escaped', $html);

setup(['max_input_chars' => 2000]); story(['post_content' => '<p>' . implode("</p>\n<p>", P) . '</p>' . str_repeat('<p>The council heard from residents for an hour before it voted on the plan.</p>', 40)]);
read_it(reading());
check(preg_match('/Only the first [\d,]+ words were read, so not the ending\./', section()) === 1, 'box, long post: says the ending wasn\'t read');

setup(['connection_enabled' => 0]); story();
check(section() === '' && strpos(box_html(), 'Reader connection') === false && state() === null, 'off: no section at all');
setup(['notes_enabled' => 0]); story();
check(strpos(box_html(), 'Reader connection') === false, 'Editor\'s Notes off: no section either');

/* ==================================================== saving a post's level === */
setup(); story();
$r = set_level('5');
check($r['payload']['success'] === true && $r['payload']['data']['level'] === 5 && isset($r['payload']['data']['connection']['html']) && (int)get_post_meta(42, '_ogm_eqa_connection', true) === 5 && !$GLOBALS['cd_http_log'], 'menu: saved at once, no AI request');
check(set_level('5')['payload']['success'] === true, 'menu: the same again is fine');
$r = set_level('0');
check($r['payload']['data']['level'] === 0 && get_post_meta(42, '_ogm_eqa_connection', true) === '', 'menu: Site setting removes the post\'s own');
foreach (['6', '-1', '', '4x', '44'] as $bad) {
    update_post_meta(42, '_ogm_eqa_connection', 3);
    $r = set_level($bad);
    check($r['payload']['success'] === false && (int)get_post_meta(42, '_ogm_eqa_connection', true) === 3, 'menu: refused, nothing changed — "' . $bad . '"');
}
$GLOBALS['cd_caps']['edit_post'] = false;
$r = set_level('1');
check($r['payload']['success'] === false && (int)get_post_meta(42, '_ogm_eqa_connection', true) !== 1, 'menu: someone who can\'t edit the post can\'t change it');
$GLOBALS['cd_caps']['edit_post'] = true;
setup(['post_types' => ['page']]); story();
check(set_level('1')['payload']['success'] === false, 'menu: refused where Copydesk isn\'t enabled');
setup(['connection_enabled' => 0]); story();
check(set_level('1')['payload']['success'] === false && get_post_meta(42, '_ogm_eqa_connection', true) === '', 'menu: refused while it\'s off');
setup(); story(); $GLOBALS['cd_meta_refuse_all'] = true;
$r = set_level('1');
check($r['payload']['success'] === false && strpos($r['payload']['data']['message'], 'couldn’t save') !== false, 'menu: a save the database refuses is reported, not claimed');

/* =========================================== a whole check, through the box === */
setup(['check_limit' => 0]); story();
cd_http_reply(200, typos_ok()); cd_http_reply(200, reply(payload(reading())));
$start = cd_ajax('ajax_check', ['nonce' => 'n', 'post_id' => 42]);
$id = $start['payload']['data']['check_id'];
cd_ajax('ajax_check_typos', ['nonce' => 'n', 'post_id' => 42, 'check_id' => $id]);
$n = cd_ajax('ajax_check_notes', ['nonce' => 'n', 'post_id' => 42, 'check_id' => $id])['payload']['data'];
check($n['status'] === 'done' && strpos($n['connection']['badge'], 'Cooler than Heartfelt') !== false && $n['connection']['text'] !== '', 'check: the notes\' reply carries the section');
// The kept reading comes back with a re-check that keeps the notes.
$k = cd_ajax('ajax_check', ['nonce' => 'n', 'post_id' => 42])['payload']['data'];
check($k['parts']['notes'] === 'keep' && strpos($k['state']['notes']['connection']['badge'], 'Cooler than Heartfelt') !== false, 'check again: notes kept, and the reading with them');

/* ================================= an OpenAI background job carries the level === */
setup(); story(); update_post_meta(42, '_ogm_eqa_connection', '3');
$req = cd_call('notes_request', get_post(42), s());
$ctx = cd_call('notes_context', $req);
check($req['connection'] === 3 && $ctx['connection'] === 3, 'job: the level is stored with it');
cd_http_reply(200, reply(payload(reading())));
$out = cd_call('resend_notes', 42, $ctx + ['id' => 'resp_1'], 'k', []);
check($out['state'] === 'done' && $out['record']['connection']['level'] === 3 && strpos(sent()['instructions'], 'level 3, Balanced') !== false, 'job never started: sent again for the same level');
unset($ctx['connection']);
$old = cd_call('finish_notes', 42, $ctx, ['payload' => payload(reading()), 'input_tokens' => 1, 'output_tokens' => 1]);
check(!isset($old['connection']) && count($old['notes']) === 1, 'job started by 2.11, finished by 2.12: its notes, no reading');

/* ======================== 2.12.1: the review of 2.12.0 === */
setup(); story();
$mine = array_merge(P, ['The state shut the mine near I-95 in 2008. A World War I memorial stands by the gate.']);
$kept = function ($line, $paras = null) use ($mine) { return cd_call('clean_line', $line, 'Council ends veterans lunch', $paras ?? $mine) !== ''; };
foreach ([
    'Ray Dobbs still drives past the mine on Thursdays.', 'For Ray Dobbs, the coal mine was a second home.',
    'Drivers on I-95 still pass the armory gate.', 'Ray Dobbs waits by the World War I memorial on Thursdays.',
    'The Title I school next door closes early on Thursdays.', 'Samuel I. Cole waits at the armory each Thursday.',
    'Ray Dobbs lights a candle at Our Lady of Sorrows on Thursdays.',
] as $l) check($kept($l), '2.12.1: not the writer speaking, kept — ' . $l);
foreach ([
    'Ray Dobbs is a friend of mine from the armory.', 'The loss at the armory is mine.', 'Mine was the last plate at the armory.',
    'So did I. The armory was full that day.', 'After World War I I went to the armory.', 'I’m sure the armory will be quiet.', 'Our lunch at the armory is over.',
    'By World War I we had an armory.',
] as $l) check(!$kept($l), '2.12.1: the writer speaking, dropped — ' . $l);
foreach ([
    'He said he may drive over next week anyway. The doors will be locked by then.', 'The doors will be locked by then. He said he may drive over next week anyway.',
    'He said he may drive over next week anyway. Ray Dobbs, 71, has not missed a Thursday in 17 years.',
] as $l) check(!$kept($l), '2.12.1: a sentence the story has, beside another, dropped — ' . $l);
check($kept('He may drive over anyway. The doors will be locked by then.'), '2.12.1: …its own words are fine');
foreach (['Nine veterans wept at the armory on Thursday.', 'Dozens of veterans will eat at home on Thursdays.', 'Half a million plates have left the armory kitchen.',
    'Ray Dobbs calls it ‘the best hour of the week’ every Thursday.', "Ray Dobbs calls it 'the best hour of the week' every Thursday."] as $l) check(!$kept($l), '2.12.1: a count in words or a quotation in single marks, dropped — ' . $l);
check($kept('Three council members voted to keep the lunch.') && $kept('Two of them ate at the armory.', array_merge(P, ['Two members were absent.'])), '2.12.1: a number the story has, as a figure or the word, is fine');
check($kept('No one at the armory wanted the veterans’ lunch to end.') && $kept('The veterans’ table at Ray Dobbs’ end of the armory will be empty.'), '2.12.1: "no one" and apostrophes aren\'t a count or a quotation');
$r = cd_call('build_connection', reading(['summary' => 'The ⟦loaded words⟧ do the work.', 'ideas' => [idea(['heading' => 'Cut ⟦an utter disgrace⟧', 'why' => 'The ⟦facts⟧ do it.', 'line' => 'For ⟦Ray Dobbs⟧, Thursday has meant &#x27E6;lunch&#x27E7; at the armory.'])]]), P, 'T', 4);
check(strpos(json_encode($r, JSON_UNESCAPED_UNICODE), '⟦') === false && $r['ideas'][0]['heading'] === 'Cut an utter disgrace' && $r['ideas'][0]['line'] === 'For Ray Dobbs, Thursday has meant lunch at the armory.', '2.12.1: link markers never reach the box or a copied line');
$w = null; check(cd_call('clip_text', 'Link ⟦the minutes⟧.', 300) === 'Link the minutes.' && cd_call('plain_wording', 'See ⟦the plan⟧.') === 'See the plan.', '2.12.1: …nor a note or a draft');
// The state: the post's own level and what to do next.
check(state()['own'] === 0 && state()['next'] === '', '2.12.1: state — site setting, nothing to do before a check');
read_it(reading());
check(state()['own'] === 0 && state()['next'] === '', '2.12.1: state — a current reading');
$d = set_level('2')['payload']['data']['connection'];
check($d['own'] === 2 && $d['next'] === 'Write new notes to have it read for Restrained.' && strpos($d['html'], 'This was read for Heartfelt. Write new notes to have it read for Restrained.') !== false, '2.12.1: state — another level: its own level, and what to do', $d);
$d = cd_ajax('ajax_check_status', ['nonce' => 'n', 'post_id' => 42])['payload']['data'];
check($d['notes']['connection']['own'] === 2, '2.12.1: a status check carries the stored level');
set_level('0'); story(['post_content' => '<p>' . implode("</p>\n<p>", array_slice(P, 1)) . '</p>']);
check(state()['next'] === 'Write new notes to have it read again.', '2.12.1: state — the post changed');
delete_post_meta(42, '_ogm_eqa_notes'); update_post_meta(42, '_ogm_eqa_notes', ['notes' => [], 'add' => [], 'gmt' => '2026-12-01 10:00:00', 'hash' => '']);
check(state()['next'] === 'Write new notes to have it read for Heartfelt.', '2.12.1: state — notes from before 2.12.0');
check(preg_match('/ogm-eqa-section-status" role="status" aria-live="polite"><\/p><p class="screen-reader-text ogm-eqa-section-done" role="status" aria-live="polite">/', section()) === 1, '2.12.1: the section has a line for screen readers');

/* ============== 2.12.2: from Heartfelt up, the writer's voice is never cooled === */
$fits = function ($l) { return cd_call('notes_schema', false, $l)['properties']['connection']['properties']['fit']['enum'] ?? null; };
check($fits(1) === ['cooler', 'right', 'hotter'] && $fits(3) === ['cooler', 'right', 'hotter'] && $fits(4) === ['cooler', 'right'] && $fits(5) === ['cooler', 'right'] && $fits(0) === null, '2.12.2: from Heartfelt up the AI has no way to answer "hotter"');
foreach ([1, 2, 3] as $l) check(strpos($block($l), 'each idea says what to cut or cool') !== false && strpos($block($l), 'Never suggest exaggerating, name-calling') !== false && strpos($block($l), "writer's voice") === false, "2.12.2: level $l still says what to cool");
foreach ([4, 5] as $l) check(strpos($block($l), 'jabs, sarcasm, loaded words, and outrage are the writer\'s voice') !== false && strpos($block($l), 'Never suggest cooling, softening') !== false && strpos($block($l), 'hotter') === false && strpos($block($l), 'cut or cool') === false && strpos($block($l), 'whichever side they come from') !== false, "2.12.2: level $l keeps the writer's voice");
foreach ([4, 5] as $l) check(strpos($block($l), 'never suggest claiming more than the story shows') !== false && strpos($block($l), 'keep "alleged" or "accused"') !== false, "2.12.2: level $l stays inside the facts");
check(strpos($block(5), 'a jab that lands') !== false && strpos($block(5), 'Never mock a victim') !== false && strpos($block(5), "no opinion stronger than the post's own") !== false && strpos($block(4), 'a jab that lands') === false && strpos($block(4), 'No quotation marks, no opinion, and no I') !== false, '2.12.2: Full voice alone sharpens, with its limits');
foreach ([1, 2, 3, 4, 5] as $l) check(!preg_match('/%[A-Z]+%/', $block($l)), "2.12.2: level $l has no placeholder left");
foreach ([4, 5] as $l) { $h = build(reading(['fit' => 'hotter']), $l); check($h === ['level' => $l, 'fit' => 'right', 'summary' => '', 'ideas' => []], "2.12.2: level $l, a \"hotter\" reply all the same (an older version's job): right, nothing to cool", $h); }
check(build(reading(['fit' => 'hotter']), 3)['fit'] === 'hotter', '2.12.2: level 3 can still run hot');
$cool = ["Cool the headline's political framing", 'Cut the opening political jab', 'Cool the outrage transition', 'Tone the headline down', 'Dial back the rhetoric', 'Replace the loaded words with plain ones', 'Soften the lead', 'Remove the partisan label', 'Balance the framing'];
$keep = ['Cut the setup before the jab', 'Replace the flat opening with a jab', 'Cut the second explanation of the vote', 'Sharpen the political jab in the lead', 'Move the outrage up to the lead', 'Bring Ray Dobbs up from the end', 'Drop the budget line so the outrage lands', 'Name who allowed it', 'Trim the political history to one line'];
foreach ([4, 5] as $l) {
    foreach ($cool as $x) check(build(reading(['ideas' => [idea(['heading' => $x])]]), $l)['ideas'] === [], "2.12.2: level $l drops — $x");
    foreach ($keep as $x) check(count(build(reading(['ideas' => [idea(['heading' => $x])]]), $l)['ideas']) === 1, "2.12.2: level $l keeps — $x");
}
check(count(build(reading(['fit' => 'hotter', 'ideas' => [idea(['heading' => $cool[0]]), idea(['heading' => $cool[1]])]]), 2)['ideas']) === 2, '2.12.2: level 2 keeps them');
// A reading 2.12.0 or 2.12.1 stored.
setup(); story(); read_it(reading());
$old = get_post_meta(42, '_ogm_eqa_notes', true);
$put = function (array $c) use ($old) { update_post_meta(42, '_ogm_eqa_notes', ['connection' => $c + $old['connection']] + $old); };
$put(['fit' => 'hotter', 'summary' => 'It uses charged language.', 'ideas' => [idea(['heading' => $cool[0], 'excerpt' => ''])]]);
check(strpos(section(), 'suggested toning it down. It no longer does that at this level. Write new notes to have it read for Heartfelt.') !== false && strpos(section(), 'Cool the') === false && strpos(section(), 'charged language') === false && strpos(section(), 'ogm-eqa-new-notes') !== false && state()['badge'] === '', '2.12.2: an old reading that cools the post isn\'t shown; says why, with Write new notes', section());
$put(['level' => 5, 'fit' => 'right', 'ideas' => [idea(['heading' => $cool[1], 'excerpt' => '']), idea(['excerpt' => ''])]]); set_level('5');
check(strpos(section(), 'Cut the opening') === false && strpos(section(), 'Say what Thursday means to him') !== false && strpos(state()['text'], '1 suggestion.') !== false, '2.12.2: an old Full voice reading loses only the idea that cools it');
$put(['level' => 2, 'fit' => 'hotter', 'ideas' => [idea(['heading' => $cool[1], 'excerpt' => ''])]]); set_level('2');
check(strpos(section(), 'Hotter than Restrained') !== false && strpos(section(), 'Cut the opening') !== false, '2.12.2: a reading for Restrained is shown as before');

/* ============== 2.12.3: from Heartfelt up, three different ideas with lines === */
foreach ([1, 2, 3] as $l) check(strpos($block($l), 'Return none when nothing would clearly help') !== false && strpos($block($l), 'At least two of the ideas need one') === false && strpos($block($l), 'when the idea is to move, cut, or find out something.') !== false, "2.12.3: level $l asks for what it asked before");
foreach ([4, 5] as $l) check(strpos($block($l), '- ideas: 3 changes') !== false && strpos($block($l), 'Make them different kinds') !== false && strpos($block($l), 'At least two of the ideas need one') !== false && strpos($block($l), 'naming the person or fact it uses') !== false && strpos($block($l), 'eturn none') === false && strpos($block($l), 'return no ideas') === false, "2.12.3: level $l asks for three different ideas, most with a line, and offers no easy way out");
check(strpos($block(4), 'a jab where the story turns') === false && strpos($block(4), 'a last line that stays with them') !== false && strpos($block(5), 'a jab where the story turns') !== false && strpos($block(5), 'At least one line has a verdict like that') !== false && strpos($block(4), 'verdict') === false, '2.12.3: Heartfelt\'s kinds are about feeling, Full voice\'s have bite');
check(strpos($block(5), 'only when you can\'t find 3 stronger ideas') !== false && strpos($block(4), 'writer\'s own view') === false, '2.12.3: Full voice asks for the writer\'s view only as a last choice');
// A number the story writes in words may be a figure in the line, and no other.
$words = array_merge(P, ['Fifty-five percent of the regulars walk. Twelve drive, and thirty come by bus. Twenty one-way tickets were sold.']);
$ok = function ($line) use ($words) { return cd_call('clean_line', $line, 'Council ends veterans lunch', $words) !== ''; };
check($ok('At the armory, 55 percent of the regulars come on foot.') && $ok('Only 12 of the regulars have a car.') && $ok('The bus brings 30 of them each Thursday.'), '2.12.3: "Fifty-five" in the story, "55" in the line: kept');
check(!$ok('At the armory, 56 percent of the regulars come on foot.') && !$ok('Only 13 of the regulars have a car.') && !$ok('The bus brings 35 of them each Thursday.'), '2.12.3: …a number the story has in neither form: dropped');
$pair = array_merge(P, ['Some 98 percent came by bus, 90 of them early, and eight stood.']);
$ok2 = function ($line) use ($pair) { return cd_call('clean_line', $line, 'Council ends veterans lunch', $pair) !== ''; };
check($ok2('Ninety-eight percent of them rode the bus to lunch.') && !$ok2('Ninety-seven percent of them rode the bus to lunch.') && !$ok2('Some ninety-one of them rode the bus to lunch.'), '2.12.3: "Ninety-eight" is 98, not a 90 and an 8');

cd_done('connection_test');
