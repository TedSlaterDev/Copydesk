<?php
/**
 * Plugin Name: Copydesk E2E fake AI provider
 * Description: E2E only. Answers Copydesk's OpenAI/Anthropic requests locally
 * (pre_http_request runs before WP_HTTP_BLOCK_EXTERNAL). Every call is logged
 * as a JSON line to wp-content/cd-e2e-calls.jsonl (appended under a lock: the
 * two parts of a check arrive at once, so a read-modify-write option would
 * lose entries; jobs likewise get one option each). Mode (option cd_e2e_mode): ok | none | truncate | error | slow | nobg | kill
 * (kill: a direct request dies like a host-killed one — 502 page, PHP stops).
 * Per part (2.0.0 sends typos and notes side by side): cd_e2e_mode_scan /
 * cd_e2e_mode_notes override cd_e2e_mode; cd_e2e_delay_scan / _notes add
 * seconds to a direct reply; cd_e2e_issues (array) is the typo answer.
 *
 * OpenAI background mode (1.16.0): a request with `background: true` is
 * answered "queued"; GET /v1/responses/{id} says "in_progress" until
 * cd_e2e_bg_delay seconds (default 15) have passed, then returns the result.
 * POST …/{id}/cancel cancels it. Mode nobg refuses background requests.
 * Option cd_e2e_bg_queued (2.6.3): every job stays "queued" — OpenAI never
 * starts it — so Copydesk cancels it and sends it again directly; option
 * cd_e2e_queue_wait shortens how long it waits first (ogm_eqa_queue_max_wait).
 * Option cd_e2e_classic (2.7.0): posts open in the classic editor.
 *
 * Suggested wording (2.1.0): when a notes request's schema has `wording`,
 * each note gets some — including one on a verify note and one with a
 * number the story doesn't have, which Copydesk must both drop. The log
 * records whether the schema asked for wording and whether the prompts carry
 * the wording block / the typo prompt's [TK: …] line.
 *
 * Paragraphs to add (2.2.0): when the schema has `add`, the reply has three
 * (Copydesk keeps two), with drafts when it asks for wording — one of two
 * paragraphs with a year the story doesn't have (kept and highlighted) and
 * two blanks. The log records whether the schema had `add` and whether the
 * typo prompt carries the conflict rule.
 *
 * Paragraphs to paste (2.5.0): only the paragraphs to add are drafted, so
 * the notes get wording only when their schema asks (a version before 2.5).
 * The log records which lists' schemas ask for wording and the count line
 * ("Return exactly N items in add"); the reply always has three paragraphs,
 * so a count of 3 shows all three.
 *
 * Reader connection (2.12.0): when the schema has `connection`, the reply has
 * a reading — option cd_e2e_connection replaces it — with one good sample
 * line and one with a number the story doesn't have (Copydesk drops that
 * line). The log records the level the prompt names. Option
 * cd_e2e_level_delay: seconds a save of the box's level menu takes;
 * cd_e2e_level_fail: the save fails.
 *
 * Videos (2.13.0): the search's reply lists four (one not among what it
 * found), then the second look chooses — option cd_e2e_picks replaces its
 * choice. YouTube's and X's oEmbed addresses are answered here too; every
 * one is logged as kind 'oembed'. Option cd_e2e_nosearch: the model can't
 * search the web.
 */
add_filter('pre_http_request', function ($pre, $args, $url) {
    // "Refresh models": a realistic list for each provider (Anthropic's with
    // live effort capabilities on one model, to exercise that path).
    if (strpos($url, 'https://api.openai.com/v1/models') === 0 || strpos($url, 'https://api.anthropic.com/v1/models') === 0) {
        $is_oai = strpos($url, 'openai') !== false;
        $ids = $is_oai
            ? ['gpt-6-astra', 'gpt-6.1-sol', 'gpt-6.1-terra', 'gpt-6-sol', 'gpt-6-luna', 'gpt-6-luna-2026-10-01', 'gpt-5.6-sol', 'gpt-5.6-terra', 'gpt-5.6-luna', 'gpt-5.5', 'gpt-5.5-pro',
               'gpt-5.4', 'gpt-5.4-mini', 'gpt-5.4-nano', 'gpt-5.2', 'gpt-5.1', 'gpt-5.1-codex', 'gpt-5', 'gpt-5-mini', 'gpt-5-nano', 'gpt-5-chat-latest', 'o3',
               'gpt-4.1', 'gpt-4.1-mini', 'gpt-4o', 'gpt-4o-mini', 'gpt-image-2', 'text-embedding-3-small']
            : ['claude-fable-5-2', 'claude-fable-5-1', 'claude-opus-5-5', 'claude-opus-5', 'claude-opus-4-8', 'claude-opus-4-7', 'claude-opus-4-6',
               'claude-opus-4-5-20251101', 'claude-sonnet-5-5', 'claude-sonnet-5', 'claude-sonnet-4-6', 'claude-sonnet-4-5-20250929', 'claude-haiku-5-5', 'claude-haiku-4-5-20251001'];
        $data = array_map(function ($id) {
            $m = ['id' => $id];
            if ($id === 'claude-sonnet-5') { // pretend the API says: no xhigh here
                $m['capabilities'] = ['effort' => ['supported' => true, 'low' => ['supported' => true], 'medium' => ['supported' => true], 'high' => ['supported' => true], 'xhigh' => ['supported' => false], 'max' => ['supported' => true]]];
            }
            return $m;
        }, $ids);
        return ['headers' => [], 'body' => wp_json_encode(['data' => $data]), 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null];
    }

    if (strpos($url, 'https://www.youtube.com/oembed') === 0 || strpos($url, 'https://publish.x.com/oembed') === 0) {
        parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $q);
        file_put_contents(WP_CONTENT_DIR . '/cd-e2e-calls.jsonl', wp_json_encode(['kind' => 'oembed', 'url' => (string) ($q['url'] ?? '')]) . "\n", FILE_APPEND | LOCK_EX);
        $known = [
            'https://www.youtube.com/watch?v=e2eVideo001' => ['title' => 'Full council meeting: downtown parking fee vote', 'author_name' => 'City Channel 5'],
            'https://www.youtube.com/watch?v=e2eVideo002' => ['title' => 'Shop owners <b>speak out</b> on parking & the downtown they say it will empty, one storefront at a time', 'author_name' => 'Main Street Business Association'],
            'https://x.com/i/status/2130696426107662705' => ['url' => 'https://x.com/CityNewsDesk/status/2130696426107662705', 'author_name' => 'City News Desk', 'html' => '<blockquote class="twitter-tweet"><p lang="en" dir="ltr">Mayor Jane Doe after the vote: &quot;This is long overdue.&quot; <a href="https://t.co/a">pic.twitter.com/a</a></p>&mdash; City News Desk (@CityNewsDesk)</blockquote>'],
        ][(string) ($q['url'] ?? '')] ?? null;
        return ['headers' => [], 'body' => $known ? wp_json_encode($known) : 'Not Found', 'response' => ['code' => $known ? 200 : 404, 'message' => ''], 'cookies' => [], 'filename' => null];
    }

    $openai    = strpos($url, 'https://api.openai.com/v1/responses') === 0;
    $anthropic = strpos($url, 'https://api.anthropic.com/v1/messages') === 0;
    if (!$openai && !$anthropic) return $pre;

    $reply = function ($code, $json) {
        return ['headers' => [], 'body' => wp_json_encode($json), 'response' => ['code' => $code, 'message' => $code === 200 ? 'OK' : 'Error'], 'cookies' => [], 'filename' => null];
    };
    $log = function (array $entry) {
        file_put_contents(WP_CONTENT_DIR . '/cd-e2e-calls.jsonl', wp_json_encode($entry + ['t' => round(microtime(true), 2)]) . "\n", FILE_APPEND | LOCK_EX);
    };

    // Background jobs: status checks and cancels.
    if ($openai && preg_match('#^https://api\.openai\.com/v1/responses/([^/?]+)(/cancel)?#', $url, $m)) {
        $job  = get_option('cd_e2e_job_' . md5($m[1]), null);
        $log(['kind' => !empty($m[2]) ? 'cancel' : 'poll', 'url' => $url, 'method' => $args['method'] ?? '']);
        if (!$job) return $reply(404, ['error' => ['message' => 'Response not found.', 'type' => 'invalid_request_error']]);
        if (!empty($m[2])) {
            update_option('cd_e2e_job_' . md5($m[1]), ['cancelled' => true] + $job, false);
            return $reply(200, ['id' => $m[1], 'status' => 'cancelled', 'usage' => null]);
        }
        if (!empty($job['cancelled'])) return $reply(200, ['id' => $m[1], 'status' => 'cancelled', 'usage' => null]);
        if (get_option('cd_e2e_bg_queued')) return $reply(200, ['id' => $m[1], 'object' => 'response', 'status' => 'queued', 'background' => true]);
        if (microtime(true) - $job['t'] < (float) get_option('cd_e2e_bg_delay', 15)) {
            return $reply(200, ['id' => $m[1], 'object' => 'response', 'status' => 'in_progress', 'background' => true]);
        }
        return $reply(200, $job['reply']);
    }

    $req = json_decode((string) ($args['body'] ?? ''), true) ?: [];
    $is_notes = $openai
        ? (($req['text']['format']['name'] ?? '') === 'editor_notes')
        : isset($req['output_config']['format']['schema']['properties']['notes']);
    $name     = (string) ($req['text']['format']['name'] ?? '');
    $vkind    = ['video_search' => 'videos', 'video_picks' => 'picks'][$name] ?? '';
    $schema   = $openai ? ($req['text']['format']['schema'] ?? []) : ($req['output_config']['format']['schema'] ?? []);
    $wording  = $is_notes && isset($schema['properties']['notes']['items']['properties']['wording']);
    $grow     = $is_notes && isset($schema['properties']['add']);
    $add_wording = $grow && isset($schema['properties']['add']['items']['properties']['wording']);
    $system   = (string) ($openai ? ($req['instructions'] ?? '') : ($req['system'] ?? ''));
    $log([
        'kind'    => $vkind ?: ($is_notes ? 'notes' : 'scan'),
        'tools'   => $req['tools'] ?? null,
        'background' => !empty($req['background']),
        'url'     => $url,
        'model'   => $req['model'] ?? '',
        'timeout' => $args['timeout'] ?? null,
        'temperature' => $req['temperature'] ?? null,
        'effort'  => $openai ? ($req['reasoning']['effort'] ?? null) : ($req['output_config']['effort'] ?? null),
        'max_tokens' => $openai ? ($req['max_output_tokens'] ?? null) : ($req['max_tokens'] ?? null),
        'thinking' => $req['thinking'] ?? null,
        'input'   => $openai ? ($req['input'] ?? '') : ($req['messages'][0]['content'] ?? ''),
        'instructions_head' => substr($system, 0, 60),
        'wording_schema' => $wording || $add_wording,
        'note_wording_schema' => $wording,
        'count_line'     => preg_match('/Return exactly (\d+) items? in add/', $system, $cm) ? (int) $cm[1] : null,
        'never_restate'  => strpos($system, 'never restate the paragraph it follows') !== false, // 2.5.1
        'every_sentence' => strpos($system, 'Make every sentence count.') !== false,             // 2.5.1
        'speaker_rule'   => strpos($system, 'name the last paragraph of that quote.') !== false,  // 2.5.2
        'wording_block'  => strpos($system, 'Drafts. Each item in add also has:') !== false || strpos($system, 'Suggested wording. Each note also has:') !== false,
        'grow_schema'    => $grow,
        'connection_schema' => $is_notes && isset($schema['properties']['connection']),              // 2.12.0
        'connection_level'  => preg_match('/This post should read at level (\d), ([^.]+)\./', $system, $lm) ? $lm[1] . ' ' . $lm[2] : null,
        'conflict_rule'  => strpos($system, 'The text contradicting itself (type "conflict")') !== false,
        'tk_rule'        => strpos($system, 'Text in the form [TK: …] is a placeholder') !== false,
    ]);

    $kind = $vkind ?: ($is_notes ? 'notes' : 'scan');
    $mode = (string) get_option('cd_e2e_mode_' . $kind, '') ?: get_option('cd_e2e_mode', 'ok');
    $delay = (float) get_option('cd_e2e_delay_' . $kind, 0);
    if ($delay > 0 && empty($req['background'])) usleep((int) ($delay * 1000000));
    if ($mode === 'kill' && empty($req['background'])) {
        // What a host's request time limit does: PHP stops mid-request (no
        // lock released, nothing stored) and the browser gets a 502 page.
        while (ob_get_level()) ob_end_clean();
        http_response_code(502);
        header('Content-Type: text/html');
        echo '<!DOCTYPE html><html><body>This site is currently offline.</body></html>';
        exit;
    }
    if ($mode === 'nobg' && !empty($req['background'])) {
        return $reply(400, ['error' => ['message' => "Background mode isn't supported for this model.", 'type' => 'invalid_request_error', 'param' => 'background']]);
    }
    if ($mode === 'slow') sleep(4);
    if ($mode === 'error') return $reply(401, ['error' => ['message' => 'Incorrect API key provided: test-key.', 'type' => 'invalid_request_error']]);

    $payload = !$is_notes ? ['issues' => array_values((array) get_option('cd_e2e_issues', []))] : ($mode === 'none' ? ['notes' => []] : ['notes' => [
        ['type' => 'question', 'paragraph' => 1, 'note' => 'Say how much the new downtown parking fee will be per hour.', 'why' => 'Readers will want to know what it costs them.'],
        ['type' => 'perspective', 'paragraph' => 4, 'note' => 'Include a response from a downtown business owner or business group.', 'why' => 'The opponents\' view is only summarized secondhand.'],
        ['type' => 'verify', 'paragraph' => 1, 'note' => 'Confirm the 5-2 vote and which members voted <b>no</b> against the official minutes.', 'why' => 'Vote tallies are easy to transpose.'],
        ['type' => 'source', 'paragraph' => 5, 'note' => 'Link the ordinance or council agenda item if it is public.', 'why' => 'Lets readers check the details themselves.'],
        ['type' => 'context', 'paragraph' => 0, 'note' => 'Explain where the fee revenue goes and who decides how it is spent.', 'why' => 'Supporters\' main argument depends on it.'],
        ['type' => 'nonsense-type', 'paragraph' => 42, 'note' => 'Mention when the fee was first proposed.', 'why' => 'Gives the vote some history.'],
    ]]);
    if ($wording && !empty($payload['notes'])) {
        $say = [
            'The fee will cost [TK: hourly rate] an hour at downtown meters, starting [TK: start date].', // a blank: dropped (2.4.0)
            'Several downtown business owners spoke against the fee at the council meeting.',             // kept
            'The council voted 5-2 to approve the fee.',                                                   // verify: dropped
            '',                                                                                            // source: none
            'The fee is expected to raise $250,000 a year for road repairs.',                              // not in the story: dropped
            '',
        ];
        foreach ($payload['notes'] as $i => &$n) $n['wording'] = $say[$i] ?? '';
        unset($n);
    }
    if ($grow) {
        $payload['add'] = $mode === 'none' ? [] : [
            ['paragraph' => 2, 'add' => 'Explain how downtown parking worked before the fee.', 'check' => 'City council records.'],
            ['paragraph' => 0, 'add' => 'Close with what happens next.', 'check' => 'The city manager\'s office.'],
            ['paragraph' => 3, 'add' => 'A third paragraph, one too many.', 'check' => 'Anywhere.'],
        ];
        $drafts = [
            "Downtown meters were removed in 2009, when the council made parking free to draw shoppers back to Main Street. The fee approved Tuesday brings paid parking back for the first time since then.\n\nThe money will go to repaving the busiest downtown blocks, and the council plans to review the rates after a year.",
            "The fee takes effect on [TK: start date], and the city manager's office will publish the rates before then. Drivers will be able to pay at the meters or with the city's parking app, officials said.", // a blank: dropped (2.4.0)
            '',
        ];
        foreach ($payload['add'] as $i => &$a) { if ($add_wording) $a['wording'] = $drafts[$i] ?? ''; }
        unset($a);
    }
    if ($is_notes && isset($schema['properties']['connection'])) {
        $payload['connection'] = get_option('cd_e2e_connection') ?: ['fit' => 'cooler', 'summary' => 'The vote is clear, but no one who parks downtown appears in the post.', 'ideas' => [
            ['paragraph' => 4, 'heading' => 'Bring a shop owner up from the end', 'why' => 'Readers meet the people the fee affects only in the fourth paragraph.', 'line' => ''],
            ['paragraph' => 2, 'heading' => 'Say what the fee means for a regular day', 'why' => 'The vote turns into something a reader can picture.', 'line' => 'For the shops downtown, the fee lands on every customer who drives in.'],
            ['paragraph' => 5, 'heading' => 'End on the people, not the date', 'why' => 'The last line is what stays with a reader.', 'line' => 'About 4,000 drivers will feel it first.'],
        ]];
    }
    $usage = ['input_tokens' => 1800, 'output_tokens' => $is_notes ? 420 : 30];
    $searches = [];
    if ($vkind === 'videos') {
        if (get_option('cd_e2e_nosearch')) return $reply(400, ['error' => ['message' => "Hosted tool 'web_search' is not supported with this model.", 'type' => 'invalid_request_error']]);
        $v = function ($u, $p) { return ['url' => $u, 'title' => 'As the search saw it', 'shows' => 'The council votes on the fee.', 'published' => 'December 16, 2026', 'paragraph' => $p]; };
        $payload = ['videos' => $mode === 'none' ? [] : [$v('https://www.youtube.com/watch?v=e2eVideo001', 1), $v('https://x.com/i/status/2130696426107662705', 3), $v('https://youtu.be/e2eVideo002', 4), $v('https://www.youtube.com/watch?v=e2eInvented', 2)]];
        $src = array_map(function ($u) { return ['type' => 'url', 'url' => $u]; }, ['https://www.youtube.com/watch?v=e2eVideo001', 'https://x.com/CityNewsDesk/status/2130696426107662705', 'https://www.youtube.com/watch?v=e2eVideo002']);
        foreach ([0, 1, 2] as $i) $searches[] = ['type' => 'web_search_call', 'id' => 'ws_' . $i, 'status' => 'completed', 'action' => ['type' => 'search', 'queries' => ['q'], 'sources' => $src]];
        $usage = ['input_tokens' => 14000, 'output_tokens' => 1200];
    } elseif ($vkind === 'picks') {
        $payload = ['picks' => get_option('cd_e2e_picks') ?: [
            ['n' => 1, 'paragraph' => 1, 'why' => 'Shows the 5-2 vote the story opens with.'],
            ['n' => 2, 'paragraph' => 3, 'why' => 'Has the mayor saying the quoted line herself.'],
            ['n' => 3, 'paragraph' => 4, 'why' => 'Puts faces to the business owners who fought the fee.'],
        ]];
    }

    if ($openai) {
        $final = $mode === 'truncate'
            ? ['status' => 'incomplete', 'incomplete_details' => ['reason' => 'max_output_tokens'], 'output' => [], 'usage' => ['input_tokens' => 1800, 'output_tokens' => 4000]]
            : ['status' => 'completed', 'output' => array_merge($searches, [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => wp_json_encode($payload)]]]]), 'usage' => $usage];
        if (!empty($req['background'])) {
            $id   = 'resp_bg_' . substr(md5(uniqid('', true)), 0, 10);
            update_option('cd_e2e_job_' . md5($id), ['t' => microtime(true), 'reply' => ['id' => $id] + $final], false);
            return $reply(200, ['id' => $id, 'object' => 'response', 'status' => 'queued', 'background' => true]);
        }
        return $reply(200, ['id' => 'resp_e2e'] + $final);
    }
    if ($mode === 'truncate') return $reply(200, ['stop_reason' => 'max_tokens', 'content' => [], 'usage' => ['input_tokens' => 1800, 'output_tokens' => 4000]]);
    return $reply(200, ['id' => 'msg_e2e', 'type' => 'message', 'stop_reason' => 'end_turn', 'content' => [['type' => 'thinking', 'thinking' => ''], ['type' => 'text', 'text' => wp_json_encode($payload)]], 'usage' => $usage]);
}, 10, 3);

add_filter('ogm_eqa_queue_max_wait', function ($secs) {
    $w = get_option('cd_e2e_queue_wait', '');
    return $w === '' ? $secs : (int) $w;
});

// 2.12.0: a slow or failing save of the box's Reader connection menu.
add_action('wp_ajax_ogm_eqa_connection', function () {
    usleep((int) (1000000 * (float) get_option('cd_e2e_level_delay', 0)));
    if (get_option('cd_e2e_level_fail')) wp_send_json_error(['message' => 'Copydesk couldn’t save this. Please try again.'], 500);
}, 1);

// 2.7.0: option cd_e2e_classic opens posts in the classic editor (marks.mjs
// tests the Visual and Text tabs as well as the block editor).
add_filter('use_block_editor_for_post', function ($use) {
    return get_option('cd_e2e_classic') ? false : $use;
}, 100);
