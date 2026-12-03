<?php
/**
 * The job_poll backstop under Action Scheduler (sites with WooCommerce and
 * the like run Copydesk's cron work through it), and the 2.0.0 upgrade
 * unscheduling the old automatic scans there. Its own process: once the
 * as_* functions exist, every queue path takes the Action Scheduler branch.
 * Run: php tests/unit/background_as_test.php   (or bash tests/run.sh)
 */
require dirname(__DIR__) . '/bootstrap.php';

$GLOBALS['as'] = [];       // pending + running actions: [hook, args, group, ts]
$GLOBALS['as_cancelled'] = [];
function as_has_scheduled_action($hook, $args = null, $group = '') {
    foreach ($GLOBALS['as'] as $a) if ($a['hook'] === $hook && $a['args'] === $args && $a['group'] === $group) return true;
    return false; // like AS: pending OR running actions count
}
function as_schedule_single_action($ts, $hook, $args = [], $group = '') { $GLOBALS['as'][] = ['ts' => $ts, 'hook' => $hook, 'args' => $args, 'group' => $group]; return count($GLOBALS['as']); }
function as_enqueue_async_action($hook, $args = [], $group = '') { return as_schedule_single_action(time(), $hook, $args, $group); }
function as_unschedule_all_actions($hook, $args = [], $group = '') {
    $GLOBALS['as_cancelled'][] = [$hook, $args, $group];
    $GLOBALS['as'] = array_values(array_filter($GLOBALS['as'], function ($a) use ($hook) { return $a['hook'] !== $hook; }));
}
$GLOBALS['cd_gets'] = [];
function wp_remote_get($url, $args = []) { $r = array_shift($GLOBALS['cd_gets']); return $r ?: new WP_Error('http_request_failed', 'none'); }
function polls() { return array_values(array_filter($GLOBALS['as'], function ($a) { return $a['hook'] === 'ogm_eqa_job_poll'; })); }

cd_reset();
$GLOBALS['cd_filters']['ogm_eqa_background'] = function () { return true; };
$GLOBALS['cd_filters']['ogm_eqa_inline_wait'] = function () { return 0; };
update_option('ogm_eqa_settings', ['provider' => 'openai', 'openai_api_key' => 'k', 'openai_model' => 'gpt-6-luna', 'post_types' => ['post']]);
cd_add_post(['ID' => 7, 'post_title' => 'T', 'post_content' => '<p>Some text with a typo teh.</p>', 'post_type' => 'post']);

cd_http_reply(200, ['id' => 'resp_1', 'status' => 'queued']);
$GLOBALS['cd_gets'][] = ['code' => 200, 'body' => json_encode(['id' => 'resp_1', 'status' => 'in_progress'])];
cd_call('run_typos', 7, 0, '', 0);
$polls = polls();
check(count($polls) === 1 && $polls[0]['args'] === ['post_id' => 7] && $polls[0]['group'] === 'ogm_editorial_qa' && $polls[0]['ts'] > time() && !$GLOBALS['cd_sched'], 'AS: the backstop is an Action Scheduler action (not WP-Cron)', json_encode($GLOBALS['as']));

// Inside the running backstop action, AS still lists that action — the re-check must be scheduled anyway.
$GLOBALS['cd_gets'][] = ['code' => 200, 'body' => json_encode(['id' => 'resp_1', 'status' => 'in_progress'])];
cd_call('job_poll', 7);
check(count(polls()) === 2, 'AS: a still-running job gets its next check even while the current check action counts as scheduled', (string)count(polls()));

// Elsewhere (a status check, an attaching part) a pending check isn't duplicated.
cd_call('schedule_job_poll', 7);
check(count(polls()) === 2, 'AS: no duplicate check outside the backstop itself');

/* --- 2.9.0: 2.0.0's upgrade steps are gone — a 1.x site's old scan actions are left (nothing handles them; uninstall removes them) --- */
cd_reset();
$GLOBALS['as'] = [
    ['ts' => time() + 5, 'hook' => 'ogm_eqa_scan_post', 'args' => ['post_id' => 3, 'user_id' => 0, 'force' => 0], 'group' => 'ogm_editorial_qa'],
];
update_option('ogm_eqa_db_version', '2');
update_option('ogm_eqa_version', '1.15.0');
update_option('ogm_eqa_settings', ['provider' => 'openai', 'notes_enabled' => 1]);
set_transient('ogm_eqa_db_retry', 1, 3600); // the ledger step isn't under test here
cd_call('maybe_upgrade');
check(array_column($GLOBALS['as'], 'hook') === ['ogm_eqa_scan_post'] && !$GLOBALS['as_cancelled'] && !polls(), 'upgrade from 1.x: Action Scheduler untouched (2.0.0 steps removed in 2.9.0)', json_encode($GLOBALS['as_cancelled']));
check(get_option('ogm_eqa_version') === OGM_EQA_VERSION, 'upgrade: version recorded');

cd_done('background_as_test');
