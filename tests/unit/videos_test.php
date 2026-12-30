<?php
/**
 * 2.13.0: video suggestions — the box's Find videos button.
 *
 * - Addresses: which ones name one video or post, and finding them in text.
 * - What a reply says about its web search, for OpenAI and Claude.
 * - Asking YouTube and X about a video: what they say it is, gone, unreached.
 * - A whole search: direct, in the background, with Claude pausing; the
 *   second look, and what happens when it fails.
 * - Its own limit, its cost (tokens and search fees), its settings, the box.
 *
 * Run: php tests/unit/videos_test.php   (or bash tests/run.sh)
 */
require dirname(__DIR__) . '/bootstrap.php';
function selected($a, $b, $echo = true) { return ''; }

// Status checks and cancels go to OpenAI; YouTube and X answer for a video by its id.
$GLOBALS['cd_jobs'] = []; $GLOBALS['cd_sites'] = []; $GLOBALS['cd_asked'] = [];
function wp_remote_get($url, $args = []) {
    if (strpos($url, 'https://api.openai.com/') === 0) {
        $GLOBALS['cd_polled'][] = $url;
        $r = array_shift($GLOBALS['cd_jobs']);
        if (is_int($r)) return ['code' => $r, 'body' => json_encode(['error' => ['message' => 'Unknown include.']])];
        return $r === null ? new WP_Error('http_request_failed', 'none') : ['code' => 200, 'body' => json_encode($r)];
    }
    $GLOBALS['cd_asked'][] = $url;
    parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
    preg_match('#(?:v=|status/)([\w-]+)$#', (string)($q['url'] ?? ''), $m);
    $r = $GLOBALS['cd_sites'][$m[1] ?? ''] ?? 404;
    if ($r === 'down') return new WP_Error('http_request_failed', 'timed out');
    return is_int($r) ? ['code' => $r, 'body' => 'no'] : ['code' => 200, 'body' => json_encode($r)];
}

const YT1 = 'AAAAAAAAAA1', YT2 = 'BBBBBBBBB-2', YT3 = 'CCCCCCCCC_3', XID = '2130696426107662705';
const P = [
    'The county council voted 4-3 on Monday to end the free Thursday lunch for veterans, saving $41,000 a year.',
    'The lunch has been served at the armory since 2008, and about 60 people come each week.',
    'Council member Lee Ortiz said the money is needed for road repairs, and that other programs remain open.',
    'Ray Dobbs, 71, has not missed a Thursday in 17 years. He said he may drive over next week anyway.',
];
function yt($title, $by = 'County TV') { return ['title' => $title, 'author_name' => $by, 'author_url' => 'https://www.youtube.com/@x', 'html' => '<iframe></iframe>']; }
function xpost($text, $id = XID, $media = true, $user = 'CountyNews', $name = 'County News') {
    return ['url' => "https://x.com/$user/status/$id", 'author_name' => $name, 'html' => '<blockquote class="twitter-tweet" data-dnt="true"><p lang="en" dir="ltr">' . $text
        . ($media ? ' <a href="https://t.co/abc">pic.twitter.com/abc</a>' : ' <a href="https://t.co/zzz">https://t.co/zzz</a>') . "</p>&mdash; $name (@$user) <a href=\"https://x.com/$user/status/$id?ref_src=twsrc%5Etfw\">December 9, 2026</a></blockquote>\n"];
}
function story(array $over = []) {
    return cd_add_post($over + ['ID' => 42, 'post_title' => 'Council ends veterans lunch', 'post_content' => '<p>' . implode("</p>\n<p>", P) . '</p>', 'post_type' => 'post', 'post_status' => 'draft', 'post_author' => 1]);
}
function setup(array $s = [], $bg = false) {
    cd_reset();
    $GLOBALS['cd_jobs'] = []; $GLOBALS['cd_asked'] = []; $GLOBALS['cd_polled'] = [];
    $GLOBALS['cd_sites'] = [YT1 => yt('Council votes to end veterans lunch'), YT2 => yt('Veterans react & speak <3'), YT3 => yt('Road budget hearing'), XID => xpost('The vote,<br>as it happened &amp; more')];
    $GLOBALS['cd_filters']['ogm_eqa_background'] = function () use ($bg) { return $bg; };
    cd_sql(3);
    update_option('ogm_eqa_settings', $s + ['provider' => 'openai', 'openai_api_key' => 'k', 'openai_model' => 'gpt-6-luna',
        'anthropic_api_key' => 'ak', 'anthropic_model' => 'claude-haiku-5-5', 'notes_enabled' => 1, 'post_types' => ['post']]);
    story();
}
function s() { return OGM_Editorial_QA::settings(); }
function meta($k) { return $GLOBALS['cd_meta'][42][$k] ?? null; }
function found($url, array $o = []) { return $o + ['url' => $url, 'title' => 'What the search called it', 'shows' => 'The council votes.', 'published' => 'December 21, 2026', 'paragraph' => 1]; }
function watch_url($id) { return 'https://www.youtube.com/watch?v=' . $id; }
const XURL = 'https://x.com/SomeoneElse/status/' . XID;
function four() { return [found(watch_url(YT1)), found(watch_url(YT2) . '&t=30s', ['paragraph' => 4]), found('https://youtu.be/' . YT3, ['paragraph' => 3]), found(XURL)]; }
function calls_for(array $urls, $n = 2) {
    $out = [];
    for ($i = 0; $i < $n; $i++) $out[] = ['type' => 'web_search_call', 'id' => "ws_$i", 'status' => 'completed', 'action' => ['type' => 'search', 'queries' => ['q'], 'sources' => array_map(function ($u) { return ['type' => 'url', 'url' => $u]; }, $urls)]];
    $out[] = ['type' => 'web_search_call', 'id' => 'ws_open', 'status' => 'completed', 'action' => ['type' => 'open_page', 'url' => 'https://www.youtube.com/@x']];
    return $out;
}
/** OpenAI's reply to the search. $seen null: the reply doesn't say what it found. */
function search_reply(array $videos, $seen = null, $n = 2) {
    $urls = $seen ?? array_column($videos, 'url');
    return ['id' => 'resp_v', 'status' => 'completed', 'output' => array_merge(calls_for($urls, $n), [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode(['videos' => $videos]), 'annotations' => []]]]]), 'usage' => ['input_tokens' => 10000, 'output_tokens' => 1000]];
}
function pick_reply(array $picks) { return ['id' => 'resp_p', 'status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode(['picks' => $picks])]]]], 'usage' => ['input_tokens' => 2000, 'output_tokens' => 100]]; }
function pick($n, $p = 1, $why = 'Shows the vote the story opens with.') { return ['n' => $n, 'paragraph' => $p, 'why' => $why]; }
function sent($i) { return json_decode((string)($GLOBALS['cd_http_log'][$i]['args']['body'] ?? ''), true); }
function start(array $post = []) { return cd_ajax('ajax_find_videos', $post + ['nonce' => 'n', 'post_id' => 42]); }
function run($id) { return cd_ajax('ajax_check_videos', ['nonce' => 'n', 'post_id' => 42, 'check_id' => $id]); }
function status() { return cd_ajax('ajax_check_status', ['nonce' => 'n', 'post_id' => 42, 'part' => 'videos']); }
/** Click Find videos: the start, then the search. Returns the section's state. */
function click() { $r = start(); $id = $r['payload']['data']['check_id'] ?? ''; return $id === '' ? $r['payload'] : run($id)['payload']['data']; }
function section() { ob_start(); cd_call('render_meta_box', get_post(42)); $h = ob_get_clean(); return preg_match('/<div class="ogm-eqa-section ogm-eqa-section-videos".*?(?=<div class="ogm-eqa-section ogm-eqa-section-notes")/s', $h, $m) ? $m[0] : ''; }

/* ======================================================== addresses === */
$ref = function ($u) { $r = cd_call('video_ref', $u); return $r ? $r['site'] . ':' . $r['id'] : null; };
foreach ([
    watch_url(YT1) => 'youtube:' . YT1, 'https://youtube.com/watch?feature=x&v=' . YT2 . '&t=5' => 'youtube:' . YT2, 'https://m.youtube.com/watch?v=' . YT1 => 'youtube:' . YT1,
    'https://www.youtube.com/watch?a=1&amp;v=' . YT1 => 'youtube:' . YT1, 'https://youtu.be/' . YT3 . '?si=abc' => 'youtube:' . YT3, 'https://www.youtube.com/shorts/' . YT1 => 'youtube:' . YT1,
    'https://www.youtube.com/live/' . YT1 . '?si=1' => 'youtube:' . YT1, 'youtube.com/embed/' . YT1 => 'youtube:' . YT1,
    XURL => 'x:' . XID, 'https://twitter.com/a_b/status/' . XID . '?s=20' => 'x:' . XID, 'https://x.com/i/web/status/' . XID => 'x:' . XID, 'https://x.com/i/status/' . XID . '/video/1' => 'x:' . XID,
    'https://www.youtube.com/@CountyTV' => null, 'https://www.youtube.com/playlist?list=PL123' => null, 'https://www.youtube.com/results?search_query=x' => null, 'https://www.youtube.com/watch?v=short' => null,
    'https://www.youtube.com/watch?v=' . YT1 . 'extra' => null, 'https://x.com/CountyNews' => null, 'https://x.com/search?q=status/' . XID => null, 'https://notx.com/a/status/' . XID => null,
    'https://youtube.com.evil.test/watch?v=' . YT1 => null, 'https://evil.test/?u=https://youtu.be/' . YT1 => null, 'javascript:alert(1)' => null, '' => null,
] as $u => $want) check($ref($u) === $want, 'address: ' . $u, json_encode($ref($u)));
check($ref(null) === null, 'address: null');

$keys = array_keys(cd_call('video_keys', '<!-- wp:embed {"url":"https:\/\/www.youtube.com\/watch?v=' . YT1 . '"} -->' . "\nhttps://twitter.com/a/status/" . XID . "\n" . '<iframe src="https://www.youtube-nocookie.com/embed/' . YT2 . '?rel=0"></iframe> <a href="https://www.youtube.com/watch?x=1&amp;v=' . YT3 . '">x</a> https://netflix.com/a/status/99999999'));
sort($keys);
check($keys === ['x:' . XID, 'youtube:' . YT1, 'youtube:' . YT2, 'youtube:' . YT3], 'text: the videos already in a post', json_encode($keys));

/* ================================================ what a search says === */
$r = cd_call('search_report', search_reply(four(), null, 3));
check($r['searches'] === 3 && $r['failed'] === 0, 'OpenAI: searches counted, an opened page is not one', json_encode($r));
check(isset($r['seen']['youtube:' . YT1], $r['seen']['x:' . XID]) && count($r['seen']) === 4, 'OpenAI: what it found');
$r = cd_call('search_report', ['output' => [['type' => 'web_search_call', 'status' => 'failed', 'action' => ['type' => 'search']], ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => watch_url(YT2), 'annotations' => [['type' => 'url_citation', 'url' => watch_url(YT1)]]]]]]]);
check($r['searches'] === 0 && $r['failed'] === 1 && array_keys($r['seen']) === ['youtube:' . YT1], 'OpenAI: a failed search isn’t billed; citations count as found, the answer’s own text doesn’t', json_encode($r));
$r = cd_call('search_report', ['content' => [['type' => 'server_tool_use', 'name' => 'web_search', 'input' => ['query' => 'q']], ['type' => 'web_search_tool_result', 'content' => [['type' => 'web_search_result', 'url' => XURL, 'title' => 't', 'encrypted_content' => 'zz']]],
    ['type' => 'web_search_tool_result', 'content' => ['type' => 'web_search_tool_result_error', 'error_code' => 'too_many_requests']], ['type' => 'text', 'text' => '{}']], 'usage' => ['server_tool_use' => ['web_search_requests' => 2]]]);
check($r['searches'] === 2 && $r['failed'] === 1 && array_keys($r['seen']) === ['x:' . XID], 'Claude: searches, a failed one, what it found', json_encode($r));
check(cd_call('search_report', null) === ['searches' => 0, 'failed' => 0, 'seen' => [], 'listed' => false], 'no reply at all');

/* ================================================ asking YouTube and X === */
setup();
$c = cd_call('check_video', 'youtube', YT2, 4);
check($c['title'] === 'Veterans react & speak <3' && $c['by'] === 'County TV' && $c['date'] === 0 && $c['copy'] === watch_url(YT2), 'YouTube: its own title and channel, no date', json_encode($c));
check($GLOBALS['cd_asked'][0] === 'https://www.youtube.com/oembed?format=json&url=' . rawurlencode(watch_url(YT2)), 'YouTube: the address asked');
$c = cd_call('check_video', 'x', XID, 4);
check($c['title'] === 'The vote, as it happened & more' && $c['by'] === 'County News (@CountyNews)', 'X: the post’s own words and author', json_encode($c));
check($c['url'] === 'https://x.com/CountyNews/status/' . XID && $c['copy'] === 'https://twitter.com/CountyNews/status/' . XID, 'X: the real author’s address, and the form WordPress embeds');
check(gmdate('Y-m-d', $c['date']) === '2026-12-09', 'X: the date its number carries', gmdate('Y-m-d', $c['date']));
check(cd_call('x_post_time', '20000000000') === 0 && cd_call('x_post_time', '99999999999999999999') === 0, 'X: no date from a number that has none');
foreach ([400, 401, 403, 404] as $code) { $GLOBALS['cd_sites'][YT1] = $code; check(cd_call('check_video', 'youtube', YT1, 4) === 'gone', "YouTube $code: gone"); }
foreach ([429, 500, 'down'] as $code) { $GLOBALS['cd_sites'][YT1] = $code; check(cd_call('check_video', 'youtube', YT1, 4) === 'unreached', "YouTube $code: unreached"); }
foreach ([404 => 'gone', 400 => 'gone', 402 => 'unreached', 403 => 'unreached', 429 => 'unreached', 503 => 'unreached'] as $code => $want) { $GLOBALS['cd_sites'][XID] = $code; check(cd_call('check_video', 'x', XID, 4) === $want, "X $code: $want"); }
$GLOBALS['cd_sites'][XID] = xpost('Only words', XID, false);
check(cd_call('check_video', 'x', XID, 4) === 'gone', 'X: a post with nothing attached isn’t a video');
$GLOBALS['cd_sites'][XID] = xpost('Another post', '2130696426107662999');
check(cd_call('check_video', 'x', XID, 4) === 'gone', 'X: an answer about another post isn’t trusted');
$GLOBALS['cd_sites'][XID] = xpost('');
check(cd_call('check_video', 'x', XID, 4)['title'] === 'A post with no text', 'X: a post that is only a video');

/* =========================================================== a search === */
setup();
cd_http_reply(200, search_reply(four()));
cd_http_reply(200, pick_reply([pick(4), pick(2, 4, 'Lets readers hear the men who lose their lunch.')]));
$d = click();
$b = sent(0);
check($b['tools'] === [['type' => 'web_search', 'filters' => ['allowed_domains' => ['youtube.com', 'x.com']]]] && $b['tool_choice'] === 'required' && $b['max_tool_calls'] === 5 && $b['include'] === ['web_search_call.action.sources'], 'search: only YouTube and X, at most five', json_encode($b['tools']));
check($b['text']['format']['name'] === 'video_search' && $b['text']['format']['strict'] === true && $b['reasoning']['effort'] === 'medium', 'search: a structured reply, medium effort');
check(strpos($b['input'], '[4] Ray Dobbs') !== false && strpos($b['input'], "Today's date: ") !== false && strpos($b['input'], 'This story was published') === false, 'search: the numbered story and today’s date');
check(strpos($b['instructions'], 'Search YouTube and X for it') !== false && strpos($b['instructions'], 'Never write one from memory') !== false, 'search: instructions');
check(preg_match('/Do at least 3 separate searches.*\n  1\. the event itself, on YouTube\n  2\. the event itself, on X\n  3\. the main people .*\n- If little has turned up by then, use up to 2 more/', $b['instructions']) === 1, 'search: three searches, each spelled out', $b['instructions']);
check(strpos($b['instructions'], "It is in the story's language, spoken or in subtitles.") !== false && strpos($b['instructions'], 'makes sense without understanding a word') !== false, 'search: in the story’s language');
$p = sent(1);
check(!isset($p['tools']) && $p['text']['format']['name'] === 'video_picks' && $p['reasoning']['effort'] === 'low', 'second look: no web search, low effort');
check(strpos($p['input'], 'YouTube video: Council votes to end veterans lunch') !== false && strpos($p['input'], 'X post: The vote, as it happened & more') !== false && strpos($p['input'], 'What the search called it') === false, 'second look: reads the sites’ own titles, never the search’s');
check(strpos($p['input'], 'Posted: December 9, 2026 (confirmed)') !== false && strpos($p['input'], 'Posted: not confirmed; the search said December 21, 2026') !== false, 'second look: which dates are confirmed', $p['input']);
check(count($GLOBALS['cd_http_log']) === 2, 'two AI requests a click');
$rec = meta('_ogm_eqa_videos');
check(count($rec['videos']) === 2 && $rec['videos'][0]['site'] === 'x' && $rec['videos'][1]['id'] === YT2 && $rec['found'] === 4 && $rec['checked'] === 4, 'stored: the two chosen, best first', json_encode($rec));
check($rec['videos'][1]['paragraph'] === 4 && strpos($rec['videos'][1]['excerpt'], 'Ray Dobbs, 71') === 0 && $rec['videos'][1]['why'] === 'Lets readers hear the men who lose their lunch.', 'stored: where and why');
$rows = cd_rows();
$tok = function ($in, $out) { return cd_call('cost_micros', 'gpt-6-luna', $in, $out); };
check(count($rows) === 2 && (int)$rows[0]['cost_micros'] === $tok(10000, 1000) + 20000 && (int)$rows[1]['cost_micros'] === $tok(2000, 100), 'cost: tokens, plus a cent for each of the two searches', json_encode(array_column($rows, 'cost_micros')));
check($rows[0]['kind'] === 'videos' && $rows[1]['kind'] === 'videos' && $rows[0]['wait_secs'] === null && $rec['cost'] === (int)$rows[0]['cost_micros'] + (int)$rows[1]['cost_micros'], 'cost: the box shows the two together');
check($d['status'] === 'done' && $d['count'] === 2 && $d['pending'] === false && $d['text'] === 'Videos: 2 suggestions.', 'state', json_encode($d['text']));
$h = section();
check(strpos($h, 'YouTube, County TV</div>') !== false && strpos($h, 'X, County News (@CountyNews), Dec 9, 2026</div>') !== false, 'box: source, and a date only when confirmed');
check(strpos($h, 'Veterans react &amp; speak &lt;3') !== false && strpos($h, 'After ¶4') !== false, 'box: escaped title, place');
check(strpos($h, 'data-link="https://twitter.com/CountyNews/status/' . XID . '"') !== false && strpos($h, 'href="https://x.com/CountyNews/status/' . XID . '" target="_blank" rel="noopener noreferrer"') !== false, 'box: Watch on X, copy the form WordPress embeds');
check(strpos($h, 'hasn’t watched these') !== false && strpos($h, '4 found, 4 passed the link check, 2 chosen') !== false && strpos($h, 'est. cost $0.02') !== false, 'box: the warning, and for admins what happened', $h);
check(strpos($h, ' · 2 searches (3 on YouTube, 1 on X) · 4 found') !== false, 'box: and how many searches, with what each site turned up', $h);
check(strpos(sent(1)['instructions'], 'A title in another language rules it out, unless it is raw footage') !== false, 'second look: another language rules a video out');
$GLOBALS['cd_caps']['manage_options'] = false;
check(strpos(section(), 'est. cost') === false && strpos(section(), 'passed the link check') === false && strpos(section(), 'searches (') === false, 'box: writers see no cost');
$GLOBALS['cd_caps']['manage_options'] = true;
get_post(42)->post_content .= '<p>One more line.</p>';
check(strpos(section(), 'The post has changed since these were found.') !== false, 'box: out of date after an edit');

/* What the search may not get past. */
setup();
story(['post_content' => '<p>' . implode("</p>\n<p>", P) . "</p>\nhttps://youtu.be/" . YT1, 'post_status' => 'publish', 'post_date_gmt' => '2026-12-22 15:00:00']);
$GLOBALS['cd_sites'][YT3] = 404;
cd_http_reply(200, search_reply(array_merge(four(), [found(watch_url('DDDDDDDDDD4')), found(watch_url(YT2)), found('https://rumble.com/v1-x.html'), 'junk']), [watch_url(YT1), watch_url(YT2), watch_url(YT3), XURL]));
cd_http_reply(200, pick_reply([pick(9), pick(1, 77, "A <b>bold</b> claim \u{E200}cite\u{E202}turn0\u{E201}([youtube.com](https://www.youtube.com/watch?v=x))."), pick(1), pick(2)]));
click();
$rec = meta('_ogm_eqa_videos');
check(array_column($rec['videos'], 'id') === [YT2, XID], 'dropped: one already in the post, one gone, one the search never found, a repeat, another site', json_encode($rec['videos']));
check(count($GLOBALS['cd_asked']) === 3, 'only the ones that could count are asked about');
check($rec['videos'][0]['paragraph'] === 4 && $rec['videos'][0]['why'] === 'A bold claim.', 'an impossible paragraph falls back to the search’s; citation marks and tags are gone', json_encode($rec['videos'][0]));
check(strpos(sent(0)['input'], 'This story was published: December 22, 2026') === 0, 'a published story says when');

setup();
cd_http_reply(200, search_reply(four(), []));
cd_http_reply(200, pick_reply([pick(1)]));
click();
check(count(meta('_ogm_eqa_videos')['videos']) === 1, 'a reply that doesn’t say what it found: the link check alone decides');
check(!isset(meta('_ogm_eqa_videos')['listed']) && strpos(section(), ' on YouTube,') === false, 'and no count by site');

setup();
cd_http_reply(200, search_reply(four()));
cd_http_reply(200, pick_reply([]));
$d = click();
check($d['status'] === 'done' && $d['count'] === 0 && strpos($d['html'], 'Nothing worth adding turned up on YouTube or X.') !== false && $d['text'] === 'Videos: nothing worth adding.', 'the second look may choose none');

setup();
cd_http_reply(200, search_reply([]));
$d = click();
check($d['count'] === 0 && count($GLOBALS['cd_http_log']) === 1 && !$GLOBALS['cd_asked'], 'nothing found: no second request');

setup();
cd_http_reply(200, search_reply(four()));
cd_http_reply(500, ['error' => ['message' => 'busy']]);
$d = click();
$rec = meta('_ogm_eqa_videos');
check(array_column($rec['videos'], 'id') === [YT1, YT2, YT3] && $rec['videos'][0]['why'] === 'The council votes.' && $rec['videos'][1]['paragraph'] === 4, 'second look failed: the search’s first three, in its order and words', json_encode($rec['videos']));
check(count($GLOBALS['cd_http_log']) === 2, 'the second look is tried once');

setup();
$GLOBALS['cd_sites'] = [YT1 => 'down', YT2 => 'down', YT3 => 500, XID => 402];
cd_http_reply(200, search_reply(four()));
$d = click();
check($d['status'] === 'error' && strpos($d['html'], 'couldn’t reach YouTube or X to check them') !== false && meta('_ogm_eqa_videos') === null, 'unreachable sites: nothing unchecked is shown');
check(count(cd_rows()) === 1, 'and the search is still on the books');
$GLOBALS['cd_sites'] = [YT1 => 'down', YT2 => yt('Fine'), YT3 => 404, XID => 404];
cd_http_reply(200, search_reply(four()));
cd_http_reply(200, pick_reply([pick(1)]));
check(click()['count'] === 1 && meta('_ogm_eqa_videos_error') === null, 'one site down: the rest are shown, the old error is gone');

/* An emoji in a post, on an old utf8mb3 table. */
setup();
$GLOBALS['cd_meta_utf8mb3'] = true;
$GLOBALS['cd_sites'][XID] = xpost("Watch this \u{1F440}", XID, true, 'CountyNews', "News \u{1F1FF}\u{1F1E6}");
cd_http_reply(200, search_reply([found(XURL)]));
cd_http_reply(200, pick_reply([pick(1)]));
check(strpos(click()['html'], "Watch this \u{1F440}") !== false, 'an emoji survives an old table');

/* ============================================================= errors === */
setup();
cd_http_reply(400, ['error' => ['message' => "Hosted tool 'web_search' is not supported with gpt-x."]]);
$d = click();
check($d['status'] === 'error' && strpos($d['html'], 'needs an AI model that can search the web') !== false && strpos($d['html'], 'is not supported with gpt-x') !== false, 'a model that can’t search: said plainly, with the provider’s words', $d['html']);
cd_http_reply(200, search_reply([['x' => 1]]));
cd_http_reply(200, ['id' => 'r', 'status' => 'completed', 'output' => [['type' => 'web_search_call', 'status' => 'failed', 'action' => ['type' => 'search']], ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => '{"videos":[]}']]]], 'usage' => ['input_tokens' => 5, 'output_tokens' => 5]]);
click();
check(strpos(click()['html'], 'couldn’t search just now') !== false, 'every search failed: an error, not “nothing found”');

setup(['video_sites' => []]);
check(start()['status'] === 400 && section() === '' && cd_call('box_state', 42, s())['videos'] === null, 'off: no section, no search');
setup(['video_sites' => ['x']]);
cd_http_reply(200, search_reply(four()));
cd_http_reply(200, pick_reply([pick(1)]));
$d = click();
check(sent(0)['tools'][0]['filters']['allowed_domains'] === ['x.com'] && strpos(sent(0)['instructions'], 'YouTube') === false && strpos(sent(0)['instructions'], '  2. the event again, in other words') !== false, 'X only: no word of YouTube, three searches still');
check(meta('_ogm_eqa_videos')['checked'] === 1 && strpos(section(), 'Searches X.') !== false && strpos(section(), '2 searches (1 on X)') !== false, 'X only: a YouTube answer is dropped, and only X is counted', section());

setup();
story(['post_content' => '<p>Too short.</p>']);
check(strpos(start()['payload']['data']['message'], 'isn’t enough here to search from') !== false && meta('_ogm_eqa_video_searches') === null, 'too short: refused, not counted');
setup();
story(['post_password' => 'x']);
check(start()['payload']['success'] === false && !$GLOBALS['cd_http_log'], 'password: never sent');
setup();
$GLOBALS['cd_caps']['edit_post'] = false;
check(start()['status'] === 403 && run(str_repeat('a', 32))['status'] === 403, 'no edit rights: refused');
setup();
$GLOBALS['cd_nonce_ok'] = false;
check(start()['status'] === 403, 'no nonce: refused');
setup(['monthly_budget_usd' => 1]);
$GLOBALS['wpdb']->month_spend = 2000000;
check(strpos(start()['payload']['data']['message'], 'monthly AI budget') !== false, 'budget spent: refused');
setup();
check(run(str_repeat('a', 32))['status'] === 409 && !$GLOBALS['cd_http_log'], 'a search nobody counted can’t be run');

/* ========================================================== the limit === */
setup(['check_limit' => 2]);
$ids = [];
for ($i = 0; $i < 2; $i++) { cd_http_reply(200, search_reply([])); $r = start(); $ids[] = $r['payload']['data']['check_id']; $last = run($ids[$i]); }
check($last['payload']['data']['limit']['limited'] === true, 'limit: the reply says it was reached');
$r = start();
check($r['status'] === 429 && strpos($r['payload']['data']['message'], 'Copydesk looked for videos for this post 2 times in the last 20 minutes. You can search again at ') === 0, 'limit: refused, in its own words', json_encode($r));
check(run($ids[1])['status'] === 409, 'limit: a used id doesn’t run twice');
check(cd_call('limit_state', 42, s(), 1)['used'] === 0 && meta('_ogm_eqa_checks') === null, 'limit: searches don’t use up checks');
cd_call('record_check', 42, ['typos'], s());
check(cd_call('limit_state', 42, s(), 1, true, true)['used'] === 2 && cd_call('limit_state', 42, s(), 1)['used'] === 1, 'limit: nor checks searches');
check(strpos(section(), 'ogm-eqa-find-videos" disabled data-retry-in=') !== false && strpos(section(), 'You can search again at') !== false, 'limit: the box opens with the button off, saying why');
setup(['check_limit' => 1]);
cd_http_reply(401, ['error' => ['message' => 'Bad key.']]);
check(click()['limit']['limited'] === false, 'limit: a search that failed doesn’t count');

/* ================================================= in the background === */
setup([], true);
cd_http_reply(200, ['id' => 'resp_v', 'status' => 'queued', 'background' => true]);
$d = click();
$job = meta('_ogm_eqa_videos_job');
check($d['pending'] === true && $job['id'] === 'resp_v' && sent(0)['background'] === true && sent(0)['max_tool_calls'] === 5, 'background: started, nothing waited on');
check(count($GLOBALS['cd_sched']) === 1, 'background: the backstop is set');
check(start()['payload']['data']['check_id'] === '' && start()['payload']['data']['videos']['pending'] === true, 'background: a second click joins it');
check(strpos(section(), 'data-pending="1"') !== false && cd_call('box_state', 42, s())['pending'] === false, 'background: the check isn’t held up by it');
$GLOBALS['cd_jobs'][] = ['id' => 'resp_v', 'status' => 'in_progress'];
check(status()['payload']['data']['videos']['pending'] === true, 'background: still running');
$before = count($GLOBALS['cd_asked']);
cd_ajax('ajax_check_status', ['nonce' => 'n', 'post_id' => 42]);
check(meta('_ogm_eqa_videos_job') !== null && count($GLOBALS['cd_asked']) === $before, 'background: a check’s own status leaves the search alone');
$GLOBALS['cd_jobs'][] = search_reply(four());
cd_http_reply(200, pick_reply([pick(1)]));
$d = status()['payload']['data']['videos'];
check($d['pending'] === false && $d['count'] === 1 && meta('_ogm_eqa_videos_job') === null, 'background: finished', json_encode($d));
$rows = cd_rows();
check(count($rows) === 2 && (int)$rows[0]['cost_micros'] === $tok(10000, 1000) + 20000 && $rows[0]['outcome'] === 'completed' && $rows[1]['outcome'] === 'direct' && $rows[0]['wait_secs'] === null, 'background: both requests recorded, fees too', json_encode($rows));

setup([], true); // the page has left: cron finishes it
cd_http_reply(200, ['id' => 'resp_v', 'status' => 'queued', 'background' => true]);
click();
$GLOBALS['cd_jobs'][] = search_reply(four());
cd_http_reply(200, pick_reply([pick(2)]));
OGM_Editorial_QA::job_poll(42);
check(count(meta('_ogm_eqa_videos')['videos']) === 1, 'background: cron finishes one whose page left');

setup([], true); // queued for good: waits, never sent again directly, then stopped
cd_http_reply(200, ['id' => 'resp_v', 'status' => 'queued', 'background' => true]);
click();
$GLOBALS['cd_meta'][42]['_ogm_eqa_videos_job']['started'] = time() - 120;
$GLOBALS['cd_jobs'][] = ['id' => 'resp_v', 'status' => 'queued'];
check(status()['payload']['data']['videos']['pending'] === true && count($GLOBALS['cd_http_log']) === 1, 'background: a slow queue is waited for');
$GLOBALS['cd_meta'][42]['_ogm_eqa_videos_job']['started'] = time() - 301;
$GLOBALS['cd_jobs'][] = ['id' => 'resp_v', 'status' => 'in_progress'];
cd_http_reply(200, ['id' => 'resp_v', 'status' => 'cancelled', 'output' => calls_for([], 1), 'usage' => ['input_tokens' => 100, 'output_tokens' => 10]]);
$d = status()['payload']['data']['videos'];
check($d['status'] === 'error' && strpos($d['html'], 'still working after 5 minutes') !== false, 'background: stopped after five minutes', $d['html']);
check((int)cd_rows()[0]['cost_micros'] === $tok(100, 10) + 10000, 'background: what a stopped search used is still counted', json_encode(cd_rows()));

setup([], true); // the model can't run in the background
cd_http_reply(400, ['error' => ['message' => 'Background mode is not supported.', 'param' => 'background']]);
cd_http_reply(200, search_reply(four()));
cd_http_reply(200, pick_reply([pick(1)]));
check(click()['count'] === 1, 'background refused: sent directly');

setup(); // cut off by the host
$id = start()['payload']['data']['check_id'];
$GLOBALS['cd_meta'][42]['_ogm_eqa_videos_run'] = ['id' => $id, 'done' => false, 't' => microtime(true) - 50];
$d = cd_call('part_state', 42, 'videos');
check($d['status'] === 'error' && strpos($d['html'], 'Click Find videos to try again.') !== false && $d['limit']['used'] === 0, 'cut off: says so, and doesn’t count');

/* ================================================ 2.13.1: the review === */
$begin = function () { // a search OpenAI is still working on
    setup([], true);
    cd_http_reply(200, ['id' => 'resp_v', 'status' => 'queued', 'background' => true]);
    click();
};
$posts = function () { return count($GLOBALS['cd_http_log']); };
$begin();
$GLOBALS['cd_jobs'][] = search_reply(four());
cd_http_reply(200, pick_reply([pick(1)]));
status();
check($GLOBALS['cd_polled'] === ['https://api.openai.com/v1/responses/resp_v?include%5B%5D=web_search_call.action.sources'], 'collecting a search asks for its sources again', json_encode($GLOBALS['cd_polled']));
$begin();
array_push($GLOBALS['cd_jobs'], 400, search_reply(four()));
cd_http_reply(200, pick_reply([pick(1)]));
check(status()['payload']['data']['videos']['count'] === 1 && ($GLOBALS['cd_polled'][1] ?? '') === 'https://api.openai.com/v1/responses/resp_v', 'sources refused: the paid result is collected without them', json_encode($GLOBALS['cd_polled']));

foreach (['its page' => 'status', 'cron' => function () { OGM_Editorial_QA::job_poll(42); }] as $who => $collect) {
    foreach (['post_password' => ['x', 'never sent'], 'post_status' => ['trash', 'went to the trash']] as $field => $w) {
        $begin();
        get_post(42)->$field = $w[0];
        $GLOBALS['cd_jobs'][] = search_reply(four());
        cd_http_reply(200, pick_reply([pick(1)]));
        $collect();
        check($posts() === 1 && !$GLOBALS['cd_asked'] && meta('_ogm_eqa_videos') === null, "$field set mid-search, collected by $who: the story isn’t sent again, nothing is stored", json_encode([$posts(), meta('_ogm_eqa_videos')]));
        check(strpos((string)(meta('_ogm_eqa_videos_error')['message'] ?? ''), $w[1]) !== false && (int)cd_rows()[0]['cost_micros'] === $tok(10000, 1000) + 20000, "$field set mid-search, collected by $who: says why, and its cost is counted");
    }
}
$begin();
unset($GLOBALS['cd_posts'][42]);
$GLOBALS['cd_jobs'][] = search_reply(four());
OGM_Editorial_QA::job_poll(42);
check($posts() === 1 && meta('_ogm_eqa_videos') === null && meta('_ogm_eqa_videos_error') === null, 'post deleted mid-search: nothing sent, nothing stored under its id');

$begin();
$GLOBALS['cd_options']['ogm_eqa_settings']['monthly_budget_usd'] = 1;
$GLOBALS['wpdb']->month_spend = 2000000;
$GLOBALS['cd_jobs'][] = search_reply(four());
cd_http_reply(200, pick_reply([pick(3)]));
$d = status()['payload']['data']['videos'];
check($posts() === 1 && $d['count'] === 3 && array_column(meta('_ogm_eqa_videos')['videos'], 'id') === [YT1, YT2, YT3] && count(cd_rows()) === 1, 'budget reached mid-search: no second look, the search’s first three', json_encode([$posts(), $d['count']]));

// "Found by the search" goes by what it lists.
$sees = function (array $calls, array $videos) {
    setup();
    $r = search_reply($videos);
    $r['output'] = array_merge($calls, [end($r['output'])]);
    cd_http_reply(200, $r);
    cd_http_reply(200, pick_reply([pick(1), pick(2), pick(3)]));
    click();
    return array_column(meta('_ogm_eqa_videos')['videos'] ?? [], 'id');
};
$channels = calls_for(['https://www.youtube.com/@CountyTV', 'https://x.com/CountyNews'], 1);
check($sees($channels, [found(watch_url(YT1))]) === [], 'it listed only channels: an address of the AI’s own is dropped');
$typed = $channels; $typed[0]['action']['queries'] = [watch_url(YT1)];
check($sees($typed, [found(watch_url(YT1))]) === [], 'an address only in the AI’s own query isn’t found');
$failed = $channels; $failed[1] = ['type' => 'web_search_call', 'status' => 'failed', 'action' => ['type' => 'open_page', 'url' => watch_url(YT1)]];
check($sees($failed, [found(watch_url(YT1))]) === [], 'nor one it failed to open');
$opened = [['type' => 'web_search_call', 'status' => 'completed', 'action' => ['type' => 'search', 'queries' => ['q']]], ['type' => 'web_search_call', 'status' => 'completed', 'action' => ['type' => 'open_page', 'url' => watch_url(YT1)]]];
check($sees($opened, [found(watch_url(YT1)), found(watch_url(YT2))]) === [YT1, YT2], 'no list, one page opened: the page isn’t taken for the whole list');
check($sees(array_merge($channels, [$opened[1]]), [found(watch_url(YT1)), found(watch_url(YT2))]) === [YT1], 'a page it opened counts beside a list');

// Claude reports most of a search's input as cached.
setup(['provider' => 'anthropic']);
cd_http_reply(200, ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => '{"videos":[]}']], 'usage' => ['input_tokens' => 105, 'cache_read_input_tokens' => 7000, 'cache_creation_input_tokens' => 7300, 'output_tokens' => 600, 'server_tool_use' => ['web_search_requests' => 1]]]);
click();
check((int)cd_rows()[0]['input_tokens'] === 14405 && (int)cd_rows()[0]['cost_micros'] === cd_call('cost_micros', 'claude-haiku-5-5', 14405, 600) + 10000, 'Claude: cached input counts too', json_encode(cd_rows()[0]));

/* ============================================================= Claude === */
setup(['provider' => 'anthropic']);
$results = [['type' => 'server_tool_use', 'id' => 's1', 'name' => 'web_search', 'input' => new stdClass()], ['type' => 'web_search_tool_result', 'tool_use_id' => 's1', 'content' => [['type' => 'web_search_result', 'url' => watch_url(YT1), 'title' => 't', 'encrypted_content' => 'e']]]];
cd_http_reply(200, ['stop_reason' => 'pause_turn', 'content' => $results, 'usage' => ['input_tokens' => 1000, 'output_tokens' => 100, 'server_tool_use' => ['web_search_requests' => 2]]]);
cd_http_reply(200, ['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'Here is what I found.'], ['type' => 'web_search_tool_result', 'tool_use_id' => 's2', 'content' => [['type' => 'web_search_result', 'url' => XURL, 'title' => 't']]], ['type' => 'text', 'text' => json_encode(['videos' => four()])]], 'usage' => ['input_tokens' => 2000, 'output_tokens' => 200, 'server_tool_use' => ['web_search_requests' => 1]]]);
cd_http_reply(200, ['stop_reason' => 'end_turn', 'content' => [['type' => 'thinking', 'thinking' => ''], ['type' => 'text', 'text' => json_encode(['picks' => [pick(2), pick(1)]])]], 'usage' => ['input_tokens' => 500, 'output_tokens' => 50]]);
$d = click();
check(sent(0)['tools'] === [['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 5, 'allowed_domains' => ['youtube.com', 'x.com']]] && !isset(sent(0)['tool_choice']), 'Claude: its own search tool, the same two sites');
check(strpos($GLOBALS['cd_http_log'][1]['args']['body'], '"input":{}') !== false && count(sent(1)['messages']) === 2 && sent(1)['messages'][1]['role'] === 'assistant', 'Claude: a paused search is handed back as it was');
check(array_column(meta('_ogm_eqa_videos')['videos'], 'id') === [XID, YT1], 'Claude: only what either half of the search found', json_encode(meta('_ogm_eqa_videos')));
check((int)cd_rows()[0]['cost_micros'] === cd_call('cost_micros', 'claude-haiku-5-5', 3000, 300) + 30000, 'Claude: both halves and three searches counted', json_encode(cd_rows()[0]));

/* =========================================================== settings === */
setup();
unset($GLOBALS['cd_options']['ogm_eqa_settings']['video_sites']);
check(s()['video_sites'] === ['youtube', 'x'], 'an upgraded site: on');
$save = function (array $i) { return OGM_Editorial_QA::sanitize_settings($i + ['provider' => 'openai', 'post_types' => ['post']]); };
check($save(['video_sites' => ['', 'x', 'rumble']])['video_sites'] === ['x'] && $save(['video_sites' => ['']])['video_sites'] === [], 'save: known sites only; none = off');
check($save([])['video_sites'] === ['youtube', 'x'], 'save: a page opened before the update keeps the default');
$GLOBALS['cd_options']['ogm_eqa_settings']['video_sites'] = [];
check($save([])['video_sites'] === [], 'save: or what was stored');
$un = file_get_contents(dirname(__DIR__, 2) . '/uninstall.php');
foreach ((new ReflectionClass('OGM_Editorial_QA'))->getConstants() as $k => $v) {
    if (strpos($k, 'META_') === 0 && is_string($v)) check(strpos($un, "'" . $v . "'") !== false, 'uninstall removes ' . $v);
}

cd_done('videos_test');
