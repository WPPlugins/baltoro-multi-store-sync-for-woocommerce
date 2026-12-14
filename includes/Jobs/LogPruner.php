<?php

namespace Baltmu\Jobs;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * Daily clean-up of old sync log and dead-letter rows, so the tables cannot grow forever.
 *
 * Runs as a recurring Action Scheduler action (hook baltmu_prune_logs, group baltmu_sync).
 */
class LogPruner
{
    const HOOK = 'baltmu_prune_logs';
    const GROUP = 'baltmu_sync';
    const BATCH_SIZE = 1000;

    /**
     * Days sync log rows are kept by default (changeable with the baltmu_log_retention_days filter).
     */
    const DEFAULT_LOG_DAYS = 7;

    /**
     * Upper bound on batches per table per run, so one run stays short.
     */
    const MAX_BATCHES = 50;

    /**
     * Transient that remembers the schedule was checked recently (avoids a query on every request).
     */
    const CHECKED_TRANSIENT = 'baltmu_prune_scheduled';

    /**
     * Register hooks.
     */
    public function init()
    {
        add_action('init', array($this, 'maybe_schedule'), 20);
        add_action(self::HOOK, array($this, 'prune'));
    }

    /**
     * Schedules the daily prune action if it is not scheduled yet.
     */
    public function maybe_schedule()
    {
        if (!function_exists('as_schedule_recurring_action') || !function_exists('as_next_scheduled_action')) {
            return;
        }
        if (false !== get_transient(self::CHECKED_TRANSIENT)) {
            return;
        }

        if (false === as_next_scheduled_action(self::HOOK, array(), self::GROUP)) {
            as_schedule_recurring_action(time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::HOOK, array(), self::GROUP);
        }
        set_transient(self::CHECKED_TRANSIENT, 1, DAY_IN_SECONDS);
    }

    /**
     * Removes the recurring action (used on deactivation and uninstall).
     */
    public static function unschedule()
    {
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions(self::HOOK, array(), self::GROUP);
        }
        delete_transient(self::CHECKED_TRANSIENT);
    }

    /**
     * Deletes old rows in batches.
     */
    public function prune()
    {
        global $wpdb;

        /**
         * Number of days sync log rows are kept.
         *
         * @param int $days Default 7.
         */
        $log_days = max(1, (int) apply_filters('baltmu_log_retention_days', self::DEFAULT_LOG_DAYS));

        /**
         * Number of days dead-letter (failed job) rows are kept.
         *
         * @param int $days Default 90.
         */
        $dlq_days = max(1, (int) apply_filters('baltmu_dlq_retention_days', 90));

        $log_cutoff = gmdate('Y-m-d H:i:s', time() - ($log_days * DAY_IN_SECONDS));
        $dlq_cutoff = gmdate('Y-m-d H:i:s', time() - ($dlq_days * DAY_IN_SECONDS));

        $logs_table = $wpdb->prefix . 'baltmu_sync_logs';
        $dlq_table  = $wpdb->prefix . 'baltmu_dead_letter';

        for ($i = 0; $i < self::MAX_BATCHES; $i++) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table clean-up.
            $deleted = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE created_at < %s ORDER BY id ASC LIMIT %d', $logs_table, $log_cutoff, self::BATCH_SIZE));
            if (!$deleted || $deleted < self::BATCH_SIZE) {
                break;
            }
        }

        // Expired replay-cache entries, locks and rate-limit hits.
        \Baltmu\Security\RequestGuard::prune();

        for ($i = 0; $i < self::MAX_BATCHES; $i++) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table clean-up.
            $deleted = $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE failed_at < %s ORDER BY id ASC LIMIT %d', $dlq_table, $dlq_cutoff, self::BATCH_SIZE));
            if (!$deleted || $deleted < self::BATCH_SIZE) {
                break;
            }
        }
    }
}
