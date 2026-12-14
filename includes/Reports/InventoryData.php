<?php

namespace Baltmu\Reports;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Handles fetching inventory status from all nodes in the network.
 */
class InventoryData
{
    /**
     * Transient that caches the network inventory.
     */
    const CACHE_KEY = 'baltmu_network_inventory';

    /**
     * How long the network inventory is cached, in seconds.
     */
    const CACHE_TTL = 300;

    /**
     * Fetch inventory from all active secondary nodes. Cached for 5 minutes, so the
     * Global Inventory screen does not contact every store on each page load.
     *
     * @param bool $force Skip the cache and fetch again.
     * @return array Array of [site_url => ['nickname' => string, 'inventory' => [sku => qty|null]]]
     */
    public static function get_network_inventory($force = false)
    {
        if (!$force) {
            $cached = get_transient(self::CACHE_KEY);
            if (is_array($cached) && isset($cached['sites']) && is_array($cached['sites'])) {
                return $cached['sites'];
            }
        }

        global $wpdb;
        $table = $wpdb->prefix . 'baltmu_sites';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; the result of the whole fetch is cached in a transient.
        $sites = $wpdb->get_results($wpdb->prepare("SELECT url, nickname, api_key, api_secret FROM %i WHERE status = 'active' AND site_type = 'secondary'", $table));

        $network_data = array();

        foreach ((array) $sites as $site) {
            $data = self::fetch_site_inventory($site);
            if (false !== $data) {
                $network_data[$site->url] = array(
                    'nickname' => $site->nickname,
                    'inventory' => $data,
                );
            }
        }

        set_transient(
            self::CACHE_KEY,
            array(
                'fetched_at' => time(),
                'sites'      => $network_data,
            ),
            self::CACHE_TTL
        );

        return $network_data;
    }

    /**
     * When the cached network inventory was fetched.
     *
     * @return int UNIX timestamp, or 0 if nothing is cached.
     */
    public static function get_last_fetched()
    {
        $cached = get_transient(self::CACHE_KEY);
        return (is_array($cached) && isset($cached['fetched_at'])) ? (int) $cached['fetched_at'] : 0;
    }

    /**
     * Clears the cached network inventory.
     */
    public static function clear_cache()
    {
        delete_transient(self::CACHE_KEY);
    }

    /**
     * Validates a remote sku => qty map: only scalar keys and values are kept, keys are
     * sanitized and quantities are numbers (or null when the remote does not track stock).
     *
     * @param mixed $inventory Decoded remote data.
     * @return array
     */
    public static function sanitize_inventory($inventory)
    {
        $clean = array();
        if (!is_array($inventory)) {
            return $clean;
        }
        foreach ($inventory as $sku => $qty) {
            if (!is_scalar($sku) || (null !== $qty && !is_scalar($qty))) {
                continue;
            }
            $sku = sanitize_text_field((string) $sku);
            if ('' === $sku) {
                continue;
            }
            $clean[$sku] = (null !== $qty && is_numeric($qty)) ? wc_stock_amount($qty) : null;
        }
        return $clean;
    }

    /**
     * Page size requested from each secondary (the secondary caps it at 500).
     */
    const PER_PAGE = 200;

    /**
     * Safety cap on the number of pages fetched per site (20 x 200 = 4,000 SKUs).
     */
    const MAX_PAGES = 20;

    /**
     * Timeout for each request, in seconds.
     */
    const REQUEST_TIMEOUT = 10;

    /**
     * Fetch inventory from a single site via REST API, following all pages.
     *
     * @param object $site
     * @return array|false Map of sku => qty|null, or false if the first page failed.
     */
    private static function fetch_site_inventory($site)
    {
        $inventory   = array();
        $page        = 1;
        $total_pages = 1;

        do {
            $result = self::fetch_site_inventory_page($site, $page);
            if (false === $result) {
                // Fail the whole site only if nothing could be read.
                return (1 === $page) ? false : $inventory;
            }

            // Not array_merge(): numeric SKUs would be renumbered.
            foreach (self::sanitize_inventory($result['inventory']) as $sku => $qty) {
                $inventory[$sku] = $qty;
            }

            // Older secondaries do not paginate: treat their single response as the only page.
            $total_pages = (isset($result['total_pages']) && is_numeric($result['total_pages'])) ? max(1, (int) $result['total_pages']) : 1;
            $page++;
        } while ($page <= $total_pages && $page <= self::MAX_PAGES);

        return $inventory;
    }

    /**
     * Fetch one page of inventory from a site.
     *
     * @param object $site
     * @param int    $page
     * @return array|false Decoded response with 'inventory' (and 'total_pages'), or false.
     */
    private static function fetch_site_inventory_page($site, $page)
    {
        $response = \Baltmu\Security\Authenticator::send_signed_request(
            $site,
            '/baltmu/v1/sync/inventory/bulk-status',
            null,
            'GET',
            self::REQUEST_TIMEOUT,
            array(
                'page'     => absint($page),
                'per_page' => self::PER_PAGE,
            )
        );

        if (is_wp_error($response) || 200 !== (int) wp_remote_retrieve_response_code($response)) {
            return false;
        }

        $result = json_decode(wp_remote_retrieve_body($response), true);

        if (is_array($result) && isset($result['status']) && $result['status'] === 'success' && isset($result['inventory']) && is_array($result['inventory'])) {
            return $result;
        }

        return false;
    }
}
