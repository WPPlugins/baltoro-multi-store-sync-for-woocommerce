<?php
/**
 * Information about the separate Pro add-on.
 *
 * @package BaltoroMultiSync
 */

namespace Baltmu\Admin;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Tells store owners that a paid add-on exists, without locking or limiting anything here.
 *
 * - An "Upgrade to Pro" link next to Deactivate on the Plugins screen.
 * - An "Upgrade to Pro" page in the Baltoro MultiSync menu listing what the add-on adds.
 * - Short one-line hints on a few screens.
 * - One notice, a week after the plugin was first activated, shown only on this plugin's
 *   screens and gone for good once dismissed.
 *
 * Everything disappears once the Pro add-on is active. Nothing is sent anywhere.
 */
class ProUpgrade
{
    const PAGE_SLUG        = 'baltmu-upgrade';
    const DISMISS_ACTION   = 'baltmu_dismiss_pro_notice';
    const DISMISS_META     = 'baltmu_pro_notice_dismissed';
    const FIRST_SEEN_OPTION = 'baltmu_first_activated';
    const NOTICE_DELAY     = WEEK_IN_SECONDS;

    /**
     * Register hooks.
     */
    public function init()
    {
        if (!get_option(self::FIRST_SEEN_OPTION)) {
            add_option(self::FIRST_SEEN_OPTION, time(), '', false);
        }

        if (self::is_pro_active()) {
            return;
        }

        add_filter('plugin_action_links_' . plugin_basename(BALTMU_PLUGIN_FILE), array($this, 'action_links'));
        add_action('admin_menu', array($this, 'add_page'), 99);
        add_action('admin_notices', array($this, 'maybe_show_notice'));
        add_action('admin_post_' . self::DISMISS_ACTION, array($this, 'dismiss_notice'));
    }

    /**
     * Whether the Pro add-on is installed and active.
     *
     * @return bool
     */
    public static function is_pro_active()
    {
        return defined('BALTMU_PRO_VERSION');
    }

    /**
     * Where "Upgrade to Pro" links go.
     *
     * @return string
     */
    public static function url()
    {
        /**
         * Filters the address of the Pro add-on's page.
         *
         * @param string $url Default address.
         */
        return (string) apply_filters('baltmu_pro_upgrade_url', 'https://checkout.freemius.com/plugin/25958/plan/42879/');
    }

    /**
     * Prints a one-line hint about a Pro feature (nothing when Pro is active).
     *
     * @param string $text Hint text.
     */
    public static function hint($text)
    {
        if (self::is_pro_active()) {
            return;
        }
        echo '<p class="description baltmu-pro-hint">' . esc_html($text) . ' <a href="' . esc_url(admin_url('admin.php?page=' . self::PAGE_SLUG)) . '">' . esc_html__('See what Pro adds', 'baltoro-multi-store-sync-for-woocommerce') . '</a></p>';
    }

    /**
     * Adds "Upgrade to Pro" next to Deactivate on the Plugins screen.
     *
     * @param array $links Action links.
     * @return array
     */
    public function action_links($links)
    {
        $links['baltmu_upgrade'] = '<a href="' . esc_url(admin_url('admin.php?page=' . self::PAGE_SLUG)) . '"><strong>' . esc_html__('Upgrade to Pro', 'baltoro-multi-store-sync-for-woocommerce') . '</strong></a>';
        return $links;
    }

    /**
     * Adds the Upgrade to Pro page at the end of the plugin's menu.
     */
    public function add_page()
    {
        $parent = ('primary' === \Baltmu\Utils\Cache::get_option('baltmu_node_type', 'secondary')) ? 'baltmu-dashboard' : 'baltmu-settings';

        add_submenu_page(
            $parent,
            __('Baltoro MultiSync Pro', 'baltoro-multi-store-sync-for-woocommerce'),
            __('Upgrade to Pro', 'baltoro-multi-store-sync-for-woocommerce'),
            'manage_woocommerce',
            self::PAGE_SLUG,
            array($this, 'render_page')
        );
    }

    /**
     * Features the add-on adds, for the page and the readme.
     *
     * @return array List of [title, description].
     */
    public static function features()
    {
        return array(
            array(
                __('Different titles and prices per store', 'baltoro-multi-store-sync-for-woocommerce'),
                __('Sell the same product under a different name and price on each store, for example per region, brand or wholesale store. Set it once on the Primary.', 'baltoro-multi-store-sync-for-woocommerce'),
            ),
            array(
                __('Different product details per store', 'baltoro-multi-store-sync-for-woocommerce'),
                __('From the Primary, give each store its own product title, regular and sale price, description, short description, URL slug, categories, tags, images, SEO title and description, and variation prices.', 'baltoro-multi-store-sync-for-woocommerce'),
            ),
            array(
                __('Choose which stores get each product', 'baltoro-multi-store-sync-for-woocommerce'),
                __('Keep a product off some stores, for example wholesale-only or region-only items.', 'baltoro-multi-store-sync-for-woocommerce'),
            ),
            array(
                __('Global Inventory', 'baltoro-multi-store-sync-for-woocommerce'),
                __('One table with the stock of every SKU on every store, a mismatches filter and a Force Sync button.', 'baltoro-multi-store-sync-for-woocommerce'),
            ),
            array(
                __('Reports', 'baltoro-multi-store-sync-for-woocommerce'),
                __('SKU audit with a one-click SKU generator, and a report of products missing on each store.', 'baltoro-multi-store-sync-for-woocommerce'),
            ),
            array(
                __('Two-way stock sync', 'baltoro-multi-store-sync-for-woocommerce'),
                __('Stock edits made on a Secondary reach the Primary and every other store, plus a scheduled check that corrects drift.', 'baltoro-multi-store-sync-for-woocommerce'),
            ),
            array(
                __('Bulk retry of failed jobs', 'baltoro-multi-store-sync-for-woocommerce'),
                __('Send many failed jobs again in one click after a store was offline.', 'baltoro-multi-store-sync-for-woocommerce'),
            ),
            array(
                __('Longer history and payload logs', 'baltoro-multi-store-sync-for-woocommerce'),
                __('Keep sync logs for up to a year (7 days here) and see the exact data sent with every sync.', 'baltoro-multi-store-sync-for-woocommerce'),
            ),
            array(
                __('Priority sync queue', 'baltoro-multi-store-sync-for-woocommerce'),
                __('Orders, low stock and cancellations go first when many jobs are waiting.', 'baltoro-multi-store-sync-for-woocommerce'),
            ),
        );
    }

    /**
     * Free vs Pro rows: [feature, free, pro]. true = included, false = not included, string = note.
     *
     * @return array
     */
    public static function comparison()
    {
        $yes = true;
        $no  = false;
        return array(
            array(__('Connect any number of stores', 'baltoro-multi-store-sync-for-woocommerce'), $yes, $yes),
            array(__('Product sync, including new products, variations, categories, tags and images', 'baltoro-multi-store-sync-for-woocommerce'), $yes, $yes),
            array(__('Stock sync from the Primary to every store', 'baltoro-multi-store-sync-for-woocommerce'), $yes, $yes),
            array(__('Order sync and order status sync', 'baltoro-multi-store-sync-for-woocommerce'), $yes, $yes),
            array(__('Dashboard widget, sync logs and failed-jobs queue with Retry', 'baltoro-multi-store-sync-for-woocommerce'), $yes, $yes),
            array(__('Different title and price on each store', 'baltoro-multi-store-sync-for-woocommerce'), $no, $yes),
            array(__('Different description, images, categories, tags, URL slug and SEO on each store', 'baltoro-multi-store-sync-for-woocommerce'), $no, $yes),
            array(__('Different variation prices on each store', 'baltoro-multi-store-sync-for-woocommerce'), $no, $yes),
            array(__('Choose which stores get each product', 'baltoro-multi-store-sync-for-woocommerce'), $no, $yes),
            array(__('Global Inventory: every SKU on every store in one table', 'baltoro-multi-store-sync-for-woocommerce'), $no, $yes),
            array(__('Reports: SKU audit with SKU generator, missing-product report', 'baltoro-multi-store-sync-for-woocommerce'), $no, $yes),
            array(__('Two-way stock sync and scheduled stock check', 'baltoro-multi-store-sync-for-woocommerce'), $no, $yes),
            array(__('Bulk retry of failed jobs', 'baltoro-multi-store-sync-for-woocommerce'), $no, $yes),
            array(__('Sync log history', 'baltoro-multi-store-sync-for-woocommerce'), __('7 days', 'baltoro-multi-store-sync-for-woocommerce'), __('Up to 1 year, with the data of each sync', 'baltoro-multi-store-sync-for-woocommerce')),
            array(__('Priority sync queue (orders and low stock first)', 'baltoro-multi-store-sync-for-woocommerce'), $no, $yes),
        );
    }

    /**
     * Prints one comparison cell.
     *
     * @param bool|string $value Cell value.
     */
    private static function cell($value)
    {
        if (true === $value) {
            echo '<span class="dashicons dashicons-yes" style="color:#008a20" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html__('Included', 'baltoro-multi-store-sync-for-woocommerce') . '</span>';
        } elseif (false === $value) {
            echo '<span aria-hidden="true">&mdash;</span><span class="screen-reader-text">' . esc_html__('Not included', 'baltoro-multi-store-sync-for-woocommerce') . '</span>';
        } else {
            echo esc_html($value);
        }
    }

    /**
     * Renders the Upgrade to Pro page.
     */
    public function render_page()
    {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Baltoro MultiSync Pro', 'baltoro-multi-store-sync-for-woocommerce'); ?></h1>
            <p style="font-size:14px;max-width:860px"><?php esc_html_e('This free plugin keeps products, stock and orders in sync across any number of stores, and it stays that way. Pro is for merchants who run their stores as different storefronts: different names, prices and content per store, all managed from the Primary.', 'baltoro-multi-store-sync-for-woocommerce'); ?></p>
            <p><a class="button button-primary button-hero" href="<?php echo esc_url(self::url()); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('See Pro plans and pricing', 'baltoro-multi-store-sync-for-woocommerce'); ?></a></p>

            <h2><?php esc_html_e('What Pro adds', 'baltoro-multi-store-sync-for-woocommerce'); ?></h2>
            <table class="widefat striped" style="max-width:860px">
                <tbody>
                <?php foreach (self::features() as $feature) : ?>
                    <tr>
                        <td style="width:34%"><strong><?php echo esc_html($feature[0]); ?></strong></td>
                        <td><?php echo esc_html($feature[1]); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <h2><?php esc_html_e('Free and Pro compared', 'baltoro-multi-store-sync-for-woocommerce'); ?></h2>
            <table class="widefat striped" style="max-width:860px">
                <thead>
                    <tr>
                        <th style="width:60%"><?php esc_html_e('Feature', 'baltoro-multi-store-sync-for-woocommerce'); ?></th>
                        <th><?php esc_html_e('Free', 'baltoro-multi-store-sync-for-woocommerce'); ?></th>
                        <th><?php esc_html_e('Pro', 'baltoro-multi-store-sync-for-woocommerce'); ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach (self::comparison() as $row) : ?>
                    <tr>
                        <td><?php echo esc_html($row[0]); ?></td>
                        <td><?php self::cell($row[1]); ?></td>
                        <td><?php self::cell($row[2]); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <h2><?php esc_html_e('How Pro works', 'baltoro-multi-store-sync-for-woocommerce'); ?></h2>
            <ul style="list-style:disc;padding-left:20px;max-width:860px">
                <li><?php esc_html_e('Pro is a separate plugin installed next to this one. It does not replace it, and your connections and settings stay as they are.', 'baltoro-multi-store-sync-for-woocommerce'); ?></li>
                <li><?php esc_html_e('Licences are per store. Per-store details and store targeting only need Pro on the Primary. Global Inventory, Reports, SEO fields and two-way stock sync also need it on the Secondary stores.', 'baltoro-multi-store-sync-for-woocommerce'); ?></li>
                <li><?php esc_html_e('Per-store titles and prices saved with earlier versions of this plugin are kept and used again once Pro is active.', 'baltoro-multi-store-sync-for-woocommerce'); ?></li>
            </ul>
            <p><a class="button button-primary" href="<?php echo esc_url(self::url()); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('See Pro plans and pricing', 'baltoro-multi-store-sync-for-woocommerce'); ?></a></p>
        </div>
        <?php
    }

    /**
     * One notice, a week after first activation, on this plugin's own screens only.
     */
    public function maybe_show_notice()
    {
        if (!current_user_can('manage_woocommerce') || get_user_meta(get_current_user_id(), self::DISMISS_META, true)) {
            return;
        }

        $first = (int) get_option(self::FIRST_SEEN_OPTION, 0);
        if (!$first || (time() - $first) < self::NOTICE_DELAY) {
            return;
        }

        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || false === strpos((string) $screen->id, 'baltmu-') || false !== strpos((string) $screen->id, self::PAGE_SLUG)) {
            return;
        }

        $dismiss = wp_nonce_url(admin_url('admin-post.php?action=' . self::DISMISS_ACTION), self::DISMISS_ACTION);
        echo '<div class="notice notice-info"><p>'
            . esc_html__('Thanks for using Baltoro MultiSync for a week. If you need different product titles, prices or details on each store, a Global Inventory view or two-way stock sync, Baltoro MultiSync Pro adds them.', 'baltoro-multi-store-sync-for-woocommerce')
            . ' <a href="' . esc_url(admin_url('admin.php?page=' . self::PAGE_SLUG)) . '">' . esc_html__('See what Pro adds', 'baltoro-multi-store-sync-for-woocommerce') . '</a>'
            . ' | <a href="' . esc_url($dismiss) . '">' . esc_html__('Dismiss', 'baltoro-multi-store-sync-for-woocommerce') . '</a>'
            . '</p></div>';
    }

    /**
     * Hides the one-week notice for the current user, for good.
     */
    public function dismiss_notice()
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You do not have permission to do this.', 'baltoro-multi-store-sync-for-woocommerce'), '', array('response' => 403));
        }
        check_admin_referer(self::DISMISS_ACTION);

        update_user_meta(get_current_user_id(), self::DISMISS_META, 1);

        $back = wp_get_referer();
        wp_safe_redirect($back ? $back : admin_url('admin.php?page=baltmu-dashboard'));
        exit;
    }
}
