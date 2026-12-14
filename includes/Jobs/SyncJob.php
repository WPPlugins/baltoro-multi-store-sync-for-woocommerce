<?php

namespace Baltmu\Jobs;

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

/**
 * Base abstract class for all synchronization jobs.
 * Wraps Action Scheduler to standardize background processing.
 */
abstract class SyncJob
{

    // Phase 9: Scalability Constants
    const MAX_RETRIES = 3;
    const DLQ_TABLE = 'baltmu_dead_letter';

    /**
     * Get the hook name for this job.
     *
     * @return string
     */
    abstract protected function get_hook_name();

    /**
     * Register the hook that Action Scheduler will fire.
     */
    public function init()
    {
        add_action($this->get_hook_name(), array($this, 'execute_job_with_dlq'), 10, 1);
    }

    /**
     * Dispatch this job to the queue asynchronously.
     *
     * @param array  $args     Arguments to pass to the job.
     * @param string $group    Group name for the Action Scheduler queue.
     * @param int    $priority Priority level (lower = faster). Default 10.
     * @return int The action ID.
     */
    public function dispatch($args = array(), $group = 'baltmu_sync', $priority = 10)
    {
        if (function_exists('as_enqueue_async_action')) {
            // Action Scheduler 3.0+ supports priority as the 5th argument
            return as_enqueue_async_action($this->get_hook_name(), array($args), $group, false, $priority);
        }

        // Fallback if Action Scheduler isn't active
        return 0;
    }

    /**
     * Wrapper for process_job that handles exponential backoff and DLQ routing.
     *
     * @param array $args
     */
    public function execute_job_with_dlq($args)
    {
        // Track retries within the payload args
        $retry_count = isset($args['_retry_count']) ? intval($args['_retry_count']) : 0;

        try {
            $this->process_job($args);
        } catch (\Exception $e) {
            if ($retry_count < self::MAX_RETRIES) {
                $retry_count++;
                $args['_retry_count'] = $retry_count;

                // Exponential backoff: 60s, 120s, 240s...
                $delay = 60 * pow(2, $retry_count);
                $this->schedule_retry($args, $delay);

                if (defined('WP_DEBUG') && WP_DEBUG) {
                    wc_get_logger()->debug("Baltoro Async: Job failed. Scheduling Retry {$retry_count} in {$delay} seconds.");
                }
            } else {
                // Max retries reached, sequester to DLQ
                $this->handle_dead_letter($args, $e->getMessage());
            }
        }
    }

    /**
     * Schedule a future retry for a failed job.
     *
     * @param array $args
     * @param int   $delay_seconds
     * @param string $group
     */
    protected function schedule_retry($args, $delay_seconds, $group = 'baltmu_sync')
    {
        if (function_exists('as_schedule_single_action')) {
            as_schedule_single_action(time() + $delay_seconds, $this->get_hook_name(), array($args), $group);
        }
    }

    /**
     * Send permanently failed job to Dead Letter Queue.
     */
    protected function handle_dead_letter($args, $failure_reason)
    {
        global $wpdb;

        $table = $wpdb->prefix . self::DLQ_TABLE;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->insert(
            $table,
            array(
                'original_job_id' => 0, // In AS 3.0+ we rarely have easy access to the running action ID inside the callback
                'queue_name' => $this->get_hook_name(),
                'payload' => wp_json_encode($args),
                'failure_reason' => current_time('mysql') . ': ' . $failure_reason,
            ),
            array('%d', '%s', '%s', '%s')
        );

        if (defined('WP_DEBUG') && WP_DEBUG) {
            wc_get_logger()->debug("Baltoro Async: Job " . $this->get_hook_name() . " reached max retries. Moved to Dead Letter Queue.");
        }
    }

    /**
     * Process the scheduled job. Must be implemented by child classes.
     *
     * @param array $args The arguments passed during dispatch.
     * @throws \Exception If the job fails and should be retried.
     */
    abstract public function process_job($args);

    /**
     * Get all active secondary sites to broadcast to.
     *
     * @return array Array of site objects.
     */
    protected function get_active_secondaries()
    {
        global $wpdb;
        $table = $wpdb->prefix . 'baltmu_sites';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE status = 'active' AND site_type = 'secondary'", $table ) );
    }

    /**
     * Get a single active secondary site by its row ID.
     *
     * @param int $id Site row ID in the baltmu_sites table.
     * @return object|null Site object, or null if not found / not an active secondary.
     */
    public function get_site_by_id( $id )
    {
        $id = absint( $id );
        if ( ! $id ) {
            return null;
        }

        global $wpdb;
        $table = $wpdb->prefix . 'baltmu_sites';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d AND status = 'active' AND site_type = 'secondary' LIMIT 1", $table, $id ) );
    }

    /**
     * Whether a queued job may still be sent to its store (checked again when the job runs,
     * because the baltmu_dispatch_sites filter may have changed since it was queued).
     *
     * @param object $site Target site row.
     * @param array  $args Job arguments.
     * @return bool
     */
    protected function is_site_targeted( $site, $args )
    {
        /** This filter is documented in dispatch_to_secondaries(). */
        $sites = (array) apply_filters( 'baltmu_dispatch_sites', array( $site ), $this->get_hook_name(), $args );
        foreach ( $sites as $s ) {
            if ( is_object( $s ) && isset( $s->id ) && (int) $s->id === (int) $site->id ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Dispatch one job per active secondary site, so each target site is
     * sent, retried and dead-lettered independently.
     *
     * @param array  $args     Job arguments (a `site_id` key is added per site).
     * @param string $group    Action Scheduler group.
     * @param int    $priority Priority level (lower = faster).
     * @return int Number of jobs dispatched.
     */
    public function dispatch_to_secondaries( $args = array(), $group = 'baltmu_sync', $priority = 10 )
    {
        $count = 0;
        $sites = (array) $this->get_active_secondaries();

        /**
         * Filters the Secondary stores a sync job is sent to.
         *
         * Add-ons use this to keep a product (and its stock updates) off some stores.
         *
         * @param object[] $sites Active Secondary site rows.
         * @param string   $hook  Job hook, e.g. baltmu_product_broadcast or baltmu_inventory_broadcast.
         * @param array    $args  Job arguments (product_id, sku, ...).
         */
        $sites = (array) apply_filters( 'baltmu_dispatch_sites', $sites, $this->get_hook_name(), $args );

        foreach ( $sites as $site ) {
            if ( ! is_object( $site ) || empty( $site->id ) ) {
                continue;
            }
            $site_args            = $args;
            $site_args['site_id'] = absint( $site->id );
            unset( $site_args['_retry_count'] );
            if ( $this->dispatch( $site_args, $group, $priority ) ) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Helper to send a secure signed API request to a node.
     *
     * @param object $site The target site object from the DB.
     * @param string $endpoint The API endpoint (e.g. '/baltmu/v1/sync/inventory').
     * @param array  $payload The data payload.
     * @return \WP_Error|array The HTTP response.
     */
    protected function send_secure_request($site, $endpoint, $payload)
    {
        return \Baltmu\Security\Authenticator::send_signed_request($site, $endpoint, $payload);
    }

    /**
     * Logs a synchronization event to the database.
     *
     * @param int    $target_site_id
     * @param string $event_type
     * @param string $status 'success' or 'failed'
     * @param string $error_message
     * @param int    $job_id
     * @param mixed  $payload
     */
    public static function log_sync_event($target_site_id, $event_type, $status, $error_message = '', $job_id = 0, $payload = null)
    {
        global $wpdb;
        $table = $wpdb->prefix . 'baltmu_sync_logs';

        $data = array(
            'job_id' => $job_id,
            'target_site_id' => $target_site_id,
            'event_type' => $event_type,
            'status' => $status,
            'error_message' => $error_message
        );
        $format = array('%d', '%d', '%s', '%s', '%s');

        // The free plugin does not store raw payloads. The `payload` column is kept
        // in the schema so an add-on can populate it via the action below.

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $inserted = $wpdb->insert($table, $data, $format);
        $log_id = $inserted ? (int) $wpdb->insert_id : 0;

        /**
         * Fires after a sync event has been written to the sync log.
         *
         * @param int   $log_id  ID of the inserted log row (0 if the insert failed).
         * @param array $data    The logged columns (job_id, target_site_id, event_type, status, error_message).
         * @param mixed $payload The payload passed by the caller, or null.
         */
        do_action('baltmu_sync_event_logged', $log_id, $data, $payload);
    }
}
