<?php
/**
 * Copydesk — uninstall cleanup.
 *
 * Runs only when the plugin is deleted from the WordPress admin. Removes the
 * plugin's options (API keys included), all post meta it created, its
 * transients, scheduled events and cost table — on every site of a
 * multisite network, since each site keeps its own (2.1.1).
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

/** Remove everything Copydesk stored on the current site. */
function ogm_eqa_uninstall_site() {
    global $wpdb;

    // Settings + cached model lists + DB version marker.
    delete_option('ogm_eqa_settings');
    delete_option('ogm_eqa_models');
    delete_option('ogm_eqa_db_version');
    delete_option('ogm_eqa_version');         // last version whose upgrade steps ran (2.0.0)
    // Options 2.9.0 folds into the settings or moves into the cost table
    // (left behind only by a site that never reached that step).
    delete_option('ogm_eqa_legacy_defaults'); // pre-1.16 site that never saved Settings (1.16.0)
    delete_option('ogm_eqa_notes_off_default'); // upgraded site that never chose about notes (2.0.0)
    delete_option('ogm_eqa_request_log');       // recent background requests, for the Costs page (2.6.2)
    delete_option('ogm_eqa_timings');           // how long recent checks took, for the progress bar (2.7.1)

    // All post meta Copydesk writes (and wrote in earlier versions).
    $ogm_eqa_meta_keys = [
        '_ogm_eqa_report',
        '_ogm_eqa_issue_count',
        '_ogm_eqa_last_scanned_gmt',
        '_ogm_eqa_scanned_hash',
        '_ogm_eqa_model',
        '_ogm_eqa_error',
        '_ogm_eqa_error_gmt',
        '_ogm_eqa_cost_micros',
        '_ogm_eqa_last_trigger_user_id',
        '_ogm_eqa_notes', // Editor's Notes (1.16.0)
        '_ogm_eqa_truncated_sig', // a scan the token budget cut off (1.16.0)
        '_ogm_eqa_notes_job',     // an OpenAI background job still running (1.16.0)
        '_ogm_eqa_scan_job',
        '_ogm_eqa_typos_sig',     // reuse signature of the stored typo result (2.0.0)
        '_ogm_eqa_checks',        // recent counted checks, for the limit (2.0.0)
        '_ogm_eqa_typos_run',     // the check each part last ran for (2.0.0)
        '_ogm_eqa_notes_run',
        '_ogm_eqa_notes_error',   // the last notes request failed (2.0.0)
        '_ogm_eqa_cut',           // the words checked of a post that was cut (2.8.0)
        '_ogm_eqa_typos_failed',  // recent checks whose part failed, per part (2.8.0)
        '_ogm_eqa_notes_failed',
        '_ogm_eqa_connection',    // a post's own Reader connection level (2.12.0)
        '_ogm_eqa_videos',        // video suggestions (2.13.0): the last search's result,
        '_ogm_eqa_videos_job',    // one still running, and what keeps its limit
        '_ogm_eqa_videos_run',
        '_ogm_eqa_videos_failed',
        '_ogm_eqa_videos_error',
        '_ogm_eqa_video_searches',
    ];
    foreach ($ogm_eqa_meta_keys as $ogm_eqa_key) {
        delete_post_meta_by_key($ogm_eqa_key);
    }

    // Short-lived transients: the ledger-upgrade retry marker and (2.9.0) its
    // moving-the-old-records lock, the per-post part
    // locks (typos_lock_ / notes_lock_ / videos_lock_; rescan_lock_ before 2.0), the
    // background-job finish locks and "being finished" marks (2.7.3), the
    // "this model can't run in the background" markers and the "job seen
    // running" times (2.6.2) (all gone within a day; swept for tidiness).
    delete_transient('ogm_eqa_db_retry');
    delete_transient('ogm_eqa_db_migrating');
    foreach (['typos_lock_', 'notes_lock_', 'videos_lock_', 'rescan_lock_', 'fin_', 'typos_finishing_', 'notes_finishing_', 'videos_finishing_', 'no_bg_', 'run_'] as $ogm_eqa_prefix) {
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
            $wpdb->esc_like('_transient_ogm_eqa_' . $ogm_eqa_prefix) . '%',
            $wpdb->esc_like('_transient_timeout_ogm_eqa_' . $ogm_eqa_prefix) . '%'
        ));
    }

    // The background-job backstop, and the automatic scans of versions before 2.0.
    foreach (['ogm_eqa_job_poll', 'ogm_eqa_scan_post', 'ogm_eqa_scan_poll'] as $ogm_eqa_hook) {
        if (function_exists('wp_unschedule_hook')) {
            wp_unschedule_hook($ogm_eqa_hook);
        }
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions($ogm_eqa_hook);
        }
    }

    // Cost-ledger table (2.9.0: every AI request's record).
    $ogm_eqa_costs = $wpdb->prefix . 'ogm_eqa_costs';
    $wpdb->query("DROP TABLE IF EXISTS `{$ogm_eqa_costs}`");
}

if (function_exists('is_multisite') && is_multisite()) {
    // 'number' => 0: every site (get_sites() stops at 100 by default).
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $ogm_eqa_site) {
        switch_to_blog((int)$ogm_eqa_site);
        ogm_eqa_uninstall_site();
        restore_current_blog();
    }
} else {
    ogm_eqa_uninstall_site();
}
