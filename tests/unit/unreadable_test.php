<?php
/**
 * 2.7.3: when the post's text can't be prepared (PCRE gives up), the check
 * is refused or the part stops with an error. Before, every later step
 * turned the failed step's null into '', so the post was sent with an empty
 * body and came back Clean. The failure is forced with PCRE's backtrack
 * limit, which the JIT ignores, so this suite turns the JIT off before any
 * pattern is compiled (compiled patterns are cached for the process). A
 * long HTML comment needs more steps than the lowered limit allows, while
 * the short strings everything else checks stay well inside it.
 * Run: php tests/unit/unreadable_test.php   (or bash tests/run.sh)
 */
ini_set('pcre.jit', '0');
require dirname(__DIR__) . '/bootstrap.php';

function wp_remote_get($url, $args = []) { return new WP_Error('http_request_failed', 'none'); }
function selected($a, $b, $echo = true) { return ''; }

cd_reset();
$GLOBALS['cd_filters']['ogm_eqa_background'] = function ($on) { return true; };
$GLOBALS['cd_filters']['ogm_eqa_inline_wait'] = function ($w) { return 0; };
update_option('ogm_eqa_db_version', '2');
update_option('ogm_eqa_settings', ['provider' => 'openai', 'openai_api_key' => 'k', 'openai_model' => 'gpt-6-luna',
    'anthropic_api_key' => 'ak', 'anthropic_model' => 'claude-haiku-5-5', 'notes_enabled' => 1, 'post_types' => ['post'], 'check_limit' => 0]);
cd_add_post(['ID' => 7, 'post_title' => 'A headline', 'post_content' => '<p>Some text with a typo teh in it.</p><!-- ' . str_repeat('an editor note ', 400) . '--><p>' . str_repeat('More words here. ', 50) . '</p>', 'post_type' => 'post', 'post_status' => 'draft']);

$start = cd_ajax('ajax_check', ['nonce' => 'n', 'post_id' => 7]);
$id    = (string)($start['payload']['data']['check_id'] ?? '');
check(strlen($id) === 32, 'a check starts normally', json_encode($start['payload']));
$s = cd_call('settings');

$bt = ini_get('pcre.backtrack_limit');
ini_set('pcre.backtrack_limit', '1000');
$pf = cd_call('check_preflight', get_post(7), $s);
$r  = cd_ajax('ajax_check_typos', ['nonce' => 'n', 'post_id' => 7, 'check_id' => $id]);
ini_set('pcre.backtrack_limit', $bt);

check(is_wp_error($pf) && $pf->get_error_code() === 'ogm_eqa_unreadable', 'the check is refused before anything is sent', is_wp_error($pf) ? $pf->get_error_code() : var_export($pf, true));
$err = (string)($GLOBALS['cd_meta'][7]['_ogm_eqa_error'] ?? '');
check(!$GLOBALS['cd_http_log'] && strpos($err, 'couldn’t prepare') !== false && !isset($GLOBALS['cd_meta'][7]['_ogm_eqa_report']), 'a part already started sends nothing and stores an error, not Clean', $err);

cd_done('unreadable_test');
