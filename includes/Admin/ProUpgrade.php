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
     * What Pro adds, in three groups: [icon, group title, [[feature, description], ...]].
     *
     * @return array
     */
    public static function feature_groups()
    {
        return array(
            array(
                'dashicons-store',
                __('A storefront per store', 'baltoro-multi-store-sync-for-woocommerce'),
                array(
                    array(
                        __('Own title and price on each store', 'baltoro-multi-store-sync-for-woocommerce'),
                        __('Sell the same product under a different name and price per region, brand or wholesale store.', 'baltoro-multi-store-sync-for-woocommerce'),
                    ),
                    array(
                        __('Own content, images and SEO', 'baltoro-multi-store-sync-for-woocommerce'),
                        __('Description, short description, URL slug, categories, tags, images, SEO title and description per store.', 'baltoro-multi-store-sync-for-woocommerce'),
                    ),
                    array(
                        __('Variation prices per store', 'baltoro-multi-store-sync-for-woocommerce'),
                        __('Regular and sale prices for each variation, set per store.', 'baltoro-multi-store-sync-for-woocommerce'),
                    ),
                    array(
                        __('Choose which stores get each product', 'baltoro-multi-store-sync-for-woocommerce'),
                        __('Keep wholesale-only or region-only items off the other stores.', 'baltoro-multi-store-sync-for-woocommerce'),
                    ),
                ),
            ),
            array(
                'dashicons-visibility',
                __('See every store at once', 'baltoro-multi-store-sync-for-woocommerce'),
                array(
                    array(
                        __('Global Inventory', 'baltoro-multi-store-sync-for-woocommerce'),
                        __('Stock of every SKU on every store in one table, with a mismatches filter and Force Sync.', 'baltoro-multi-store-sync-for-woocommerce'),
                    ),
                    array(
                        __('SKU audit', 'baltoro-multi-store-sync-for-woocommerce'),
                        __('Find products without SKUs or with duplicates, and fill them in with one click.', 'baltoro-multi-store-sync-for-woocommerce'),
                    ),
                    array(
                        __('Missing products report', 'baltoro-multi-store-sync-for-woocommerce'),
                        __('See which products have not reached which store.', 'baltoro-multi-store-sync-for-woocommerce'),
                    ),
                ),
            ),
            array(
                'dashicons-shield',
                __('Stock you can trust', 'baltoro-multi-store-sync-for-woocommerce'),
                array(
                    array(
                        __('Two-way stock sync', 'baltoro-multi-store-sync-for-woocommerce'),
                        __('Stock edits made on a Secondary reach the Primary and every other store.', 'baltoro-multi-store-sync-for-woocommerce'),
                    ),
                    array(
                        __('Scheduled stock check', 'baltoro-multi-store-sync-for-woocommerce'),
                        __('A regular check finds stock that drifted apart and corrects it.', 'baltoro-multi-store-sync-for-woocommerce'),
                    ),
                    array(
                        __('Priority sync queue', 'baltoro-multi-store-sync-for-woocommerce'),
                        __('Orders, low stock and cancellations go first when many jobs are waiting.', 'baltoro-multi-store-sync-for-woocommerce'),
                    ),
                    array(
                        __('Bulk retry and a year of logs', 'baltoro-multi-store-sync-for-woocommerce'),
                        __('Retry many failed jobs at once, keep sync history for up to a year and see the data of every sync.', 'baltoro-multi-store-sync-for-woocommerce'),
                    ),
                ),
            ),
        );
    }

    /**
     * Pro plans shown on the page: [stores, yearly price, checkout URL].
     *
     * @return array
     */
    public static function plans()
    {
        $plans = array(
            array(3, '$99.99'),
            array(10, '$239.99'),
            array(25, '$499.98'),
        );

        /**
         * Filters the Pro plans shown on the Upgrade to Pro page.
         *
         * @param array $plans List of [number of stores, yearly price as text].
         */
        $plans = (array) apply_filters('baltmu_pro_plans', $plans);

        $out = array();
        foreach ($plans as $plan) {
            if (!is_array($plan) || count($plan) < 2) {
                continue;
            }
            $stores = absint($plan[0]);
            $out[]  = array($stores, (string) $plan[1], add_query_arg('licenses', $stores, self::url()));
        }
        return $out;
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
            echo '<span class="baltmu-yes" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html__('Included', 'baltoro-multi-store-sync-for-woocommerce') . '</span>';
        } elseif (false === $value) {
            echo '<span class="baltmu-no" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html__('Not included', 'baltoro-multi-store-sync-for-woocommerce') . '</span>';
        } else {
            echo esc_html($value);
        }
    }

    /**
     * Small Pro card for the dashboard sidebar (nothing when Pro is active).
     */
    public static function sidebar_card()
    {
        if (self::is_pro_active()) {
            return;
        }
        ?>
        <div class="baltmu-promo">
            <h3><?php esc_html_e('Run each store as its own storefront', 'baltoro-multi-store-sync-for-woocommerce'); ?></h3>
            <p><?php esc_html_e('Pro adds per-store titles, prices and content, Global Inventory and two-way stock sync.', 'baltoro-multi-store-sync-for-woocommerce'); ?></p>
            <a class="baltmu-btn baltmu-btn--cta" href="<?php echo esc_url(admin_url('admin.php?page=' . self::PAGE_SLUG)); ?>"><?php esc_html_e('See what Pro adds', 'baltoro-multi-store-sync-for-woocommerce'); ?></a>
        </div>
        <?php
    }

    /**
     * Prints the "one product, three stores" example used in the hero.
     */
    public static function render_demo()
    {
        $rows = array(
            array(__('UK store', 'baltoro-multi-store-sync-for-woocommerce'), __('Merino Crew Jumper', 'baltoro-multi-store-sync-for-woocommerce'), '£79.00'),
            array(__('US store', 'baltoro-multi-store-sync-for-woocommerce'), __('Merino Crew Sweater', 'baltoro-multi-store-sync-for-woocommerce'), '$98.00'),
            array(__('Wholesale', 'baltoro-multi-store-sync-for-woocommerce'), __('Merino Crew, case of 6', 'baltoro-multi-store-sync-for-woocommerce'), '$312.00'),
        );
        ?>
        <div class="baltmu-demo" role="img" aria-label="<?php esc_attr_e('Example: one product with a different title and price on three stores', 'baltoro-multi-store-sync-for-woocommerce'); ?>">
            <div class="baltmu-demo__product">
                <span class="baltmu-demo__thumb" aria-hidden="true"></span>
                <span>
                    <?php esc_html_e('Merino Crew Sweater', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                    <span class="baltmu-demo__sub"><?php esc_html_e('Edited once, on the Primary store', 'baltoro-multi-store-sync-for-woocommerce'); ?></span>
                </span>
            </div>
            <?php foreach ($rows as $row) : ?>
                <div class="baltmu-demo__row">
                    <span class="baltmu-demo__store"><span class="baltmu-dot" aria-hidden="true"></span><?php echo esc_html($row[0]); ?></span>
                    <span class="baltmu-demo__title"><?php echo esc_html($row[1]); ?></span>
                    <span class="baltmu-demo__price"><?php echo esc_html($row[2]); ?></span>
                </div>
            <?php endforeach; ?>
            <p class="baltmu-demo__caption"><?php esc_html_e('Example. Stock stays shared across all three.', 'baltoro-multi-store-sync-for-woocommerce'); ?></p>
        </div>
        <?php
    }

    /**
     * Renders the Upgrade to Pro page.
     */
    public function render_page()
    {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }
        $plans = self::plans();
        $from  = $plans ? $plans[0] : null;
        ?>
        <div class="wrap baltmu-wrap baltmu-pro-page">
            <?php
            UI::header(
                __('Baltoro MultiSync Pro', 'baltoro-multi-store-sync-for-woocommerce'),
                __('Everything in the free plugin stays free. Pro is for stores that need to differ.', 'baltoro-multi-store-sync-for-woocommerce')
            );
            ?>

            <section class="baltmu-hero">
                <div>
                    <h2><?php esc_html_e('One catalogue. A different storefront on every store.', 'baltoro-multi-store-sync-for-woocommerce'); ?></h2>
                    <p class="baltmu-hero__lead"><?php esc_html_e('Give each store its own titles, prices, content and product range, all managed from the Primary. See stock for every SKU on every store in one place, and keep it right in both directions.', 'baltoro-multi-store-sync-for-woocommerce'); ?></p>
                    <div class="baltmu-hero__ctas">
                        <a class="baltmu-btn baltmu-btn--cta" href="#baltmu-plans"><?php esc_html_e('See plans and pricing', 'baltoro-multi-store-sync-for-woocommerce'); ?></a>
                        <a class="baltmu-btn baltmu-btn--ghost" href="#baltmu-compare"><?php esc_html_e('Compare Free and Pro', 'baltoro-multi-store-sync-for-woocommerce'); ?></a>
                    </div>
                    <?php if ($from) : ?>
                        <p class="baltmu-hero__note">
                            <?php
                            /* translators: 1: yearly price, 2: number of stores. */
                            echo esc_html(sprintf(__('From %1$s a year for %2$d stores. Your free setup keeps working as it is.', 'baltoro-multi-store-sync-for-woocommerce'), $from[1], $from[0]));
                            ?>
                        </p>
                    <?php endif; ?>
                </div>
                <?php self::render_demo(); ?>
            </section>

            <h2 class="baltmu-h2"><?php esc_html_e('What Pro adds', 'baltoro-multi-store-sync-for-woocommerce'); ?></h2>
            <p class="baltmu-lead"><?php esc_html_e('Pro is a separate plugin that runs next to this one. Your connections, settings and sync keep working exactly as they do now.', 'baltoro-multi-store-sync-for-woocommerce'); ?></p>
            <div class="baltmu-card baltmu-features">
                <?php foreach (self::feature_groups() as $group) : ?>
                    <div class="baltmu-feature-group">
                        <h3><span class="dashicons <?php echo esc_attr($group[0]); ?>" aria-hidden="true"></span><?php echo esc_html($group[1]); ?></h3>
                        <ul class="baltmu-feature-list">
                            <?php foreach ($group[2] as $item) : ?>
                                <li><strong><?php echo esc_html($item[0]); ?></strong><span><?php echo esc_html($item[1]); ?></span></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endforeach; ?>
            </div>

            <?php if ($plans) : ?>
                <h2 class="baltmu-h2" id="baltmu-plans"><?php esc_html_e('Plans', 'baltoro-multi-store-sync-for-woocommerce'); ?></h2>
                <p class="baltmu-lead"><?php esc_html_e('Priced by the number of stores that run Pro. Every plan includes every Pro feature, updates and support for a year.', 'baltoro-multi-store-sync-for-woocommerce'); ?></p>
                <div class="baltmu-plans">
                    <?php foreach ($plans as $i => $plan) : ?>
                        <div class="baltmu-plan">
                            <div class="baltmu-plan__stores">
                                <?php
                                /* translators: %d: number of stores. */
                                echo esc_html(sprintf(_n('%d store', 'Up to %d stores', $plan[0], 'baltoro-multi-store-sync-for-woocommerce'), $plan[0]));
                                ?>
                            </div>
                            <div class="baltmu-plan__price"><?php echo esc_html($plan[1]); ?></div>
                            <div class="baltmu-plan__per"><?php esc_html_e('per year', 'baltoro-multi-store-sync-for-woocommerce'); ?></div>
                            <p class="baltmu-plan__fit">
                                <?php
                                if (0 === $i) {
                                    esc_html_e('A Primary and two Secondary stores.', 'baltoro-multi-store-sync-for-woocommerce');
                                } elseif (count($plans) - 1 === $i) {
                                    esc_html_e('Large networks of regional and brand stores.', 'baltoro-multi-store-sync-for-woocommerce');
                                } else {
                                    esc_html_e('Growing networks and agencies.', 'baltoro-multi-store-sync-for-woocommerce');
                                }
                                ?>
                            </p>
                            <a class="baltmu-btn <?php echo 0 === $i ? 'baltmu-btn--dark' : 'baltmu-btn--line'; ?>" href="<?php echo esc_url($plan[2]); ?>" target="_blank" rel="noopener noreferrer">
                                <?php esc_html_e('Buy Pro', 'baltoro-multi-store-sync-for-woocommerce'); ?>
                                <span class="screen-reader-text">
                                    <?php
                                    /* translators: %d: number of stores. */
                                    echo esc_html(sprintf(__('for %d stores (opens in a new tab)', 'baltoro-multi-store-sync-for-woocommerce'), $plan[0]));
                                    ?>
                                </span>
                            </a>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <h2 class="baltmu-h2" id="baltmu-compare"><?php esc_html_e('Free and Pro compared', 'baltoro-multi-store-sync-for-woocommerce'); ?></h2>
            <p class="baltmu-lead"><?php esc_html_e('No store limit and nothing locked in the free plugin.', 'baltoro-multi-store-sync-for-woocommerce'); ?></p>
            <table class="widefat baltmu-compare">
                <thead>
                    <tr>
                        <th scope="col"><?php esc_html_e('Feature', 'baltoro-multi-store-sync-for-woocommerce'); ?></th>
                        <th scope="col"><?php esc_html_e('Free', 'baltoro-multi-store-sync-for-woocommerce'); ?></th>
                        <th scope="col"><?php esc_html_e('Pro', 'baltoro-multi-store-sync-for-woocommerce'); ?></th>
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

            <h2 class="baltmu-h2"><?php esc_html_e('How Pro works', 'baltoro-multi-store-sync-for-woocommerce'); ?></h2>
            <div class="baltmu-card baltmu-faq">
                <div>
                    <h3><?php esc_html_e('Installs next to this plugin', 'baltoro-multi-store-sync-for-woocommerce'); ?></h3>
                    <p><?php esc_html_e('Pro does not replace the free plugin. Your connections and settings stay as they are.', 'baltoro-multi-store-sync-for-woocommerce'); ?></p>
                </div>
                <div>
                    <h3><?php esc_html_e('Licensed per store', 'baltoro-multi-store-sync-for-woocommerce'); ?></h3>
                    <p><?php esc_html_e('Per-store details and store targeting only need Pro on the Primary. Global Inventory, Reports, SEO fields and two-way stock sync also need it on the Secondary stores.', 'baltoro-multi-store-sync-for-woocommerce'); ?></p>
                </div>
                <div>
                    <h3><?php esc_html_e('Earlier settings come back', 'baltoro-multi-store-sync-for-woocommerce'); ?></h3>
                    <p><?php esc_html_e('Per-store titles and prices saved with earlier versions of this plugin are kept and used again once Pro is active.', 'baltoro-multi-store-sync-for-woocommerce'); ?></p>
                </div>
            </div>

            <div class="baltmu-band">
                <div>
                    <h2><?php esc_html_e('Ready to run every store your way?', 'baltoro-multi-store-sync-for-woocommerce'); ?></h2>
                    <p><?php esc_html_e('Install Pro next to this plugin and activate it with your licence key.', 'baltoro-multi-store-sync-for-woocommerce'); ?></p>
                </div>
                <a class="baltmu-btn baltmu-btn--cta" href="<?php echo esc_url(self::url()); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Get Baltoro MultiSync Pro', 'baltoro-multi-store-sync-for-woocommerce'); ?><span class="screen-reader-text"><?php esc_html_e('(opens in a new tab)', 'baltoro-multi-store-sync-for-woocommerce'); ?></span></a>
            </div>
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
