<?php
/**
 * Settings page: node role and, on a Secondary, the connection to the Primary.
 *
 * @package BaltoroMultiSync
 */

namespace Baltmu\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

use Baltmu\Security\Authenticator;
use Baltmu\Security\Pairing;

/**
 * Handles the core plugin settings.
 */
class Settings {

	/**
	 * Nonce action shared by the connection AJAX handlers (Settings and Connections pages).
	 */
	const AJAX_NONCE = 'baltmu_connections';

	/**
	 * Hook suffix of the settings page.
	 *
	 * @var string
	 */
	private $page_hook = '';

	/**
	 * Register hooks.
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'add_settings_page' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_filter( 'option_page_capability_baltmu_settings_group', array( $this, 'settings_capability' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_baltmu_test_connection', array( $this, 'handle_test_connection_ajax' ) );
		add_action( 'wp_ajax_baltmu_connect_with_key', array( $this, 'handle_connect_with_key_ajax' ) );
		add_action( 'wp_ajax_baltmu_disconnect_primary', array( $this, 'handle_disconnect_primary_ajax' ) );

		// Make sure this site has a site ID.
		Authenticator::get_local_site_id();
	}

	/**
	 * AJAX: pair this Secondary with a Primary using a connection key.
	 */
	public function handle_connect_with_key_ajax() {
		check_ajax_referer( self::AJAX_NONCE, 'security' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'baltoro-multi-store-sync-for-woocommerce' ), 403 );
		}

		$key = isset( $_POST['connection_key'] ) ? sanitize_text_field( wp_unslash( $_POST['connection_key'] ) ) : '';
		if ( '' === $key ) {
			wp_send_json_error( __( 'Paste the connection key from the Primary store.', 'baltoro-multi-store-sync-for-woocommerce' ) );
		}

		$result = Pairing::connect_with_key( $key );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}

		wp_send_json_success( __( 'Connected to the Primary store.', 'baltoro-multi-store-sync-for-woocommerce' ) );
	}

	/**
	 * AJAX: disconnect from the Primary (runs on a Secondary).
	 */
	public function handle_disconnect_primary_ajax() {
		check_ajax_referer( self::AJAX_NONCE, 'security' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'baltoro-multi-store-sync-for-woocommerce' ), 403 );
		}

		$primary = Pairing::get_primary_site();
		if ( ! $primary ) {
			Pairing::forget_primary();
			wp_send_json_error( __( 'No Primary store is connected.', 'baltoro-multi-store-sync-for-woocommerce' ) );
		}

		// Best effort: ask the Primary to remove this site.
		$response = Authenticator::send_signed_request( $primary, '/baltmu/v1/sync/connect/disconnect', array( 'action' => 'disconnect' ), 'POST', 10 );

		Pairing::forget_primary();

		if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
			wp_send_json_success( __( 'Disconnected. The Primary store has removed this site.', 'baltoro-multi-store-sync-for-woocommerce' ) );
		}

		wp_send_json_success( __( 'Disconnected on this site. The Primary store could not be notified; remove this site on its Connections page.', 'baltoro-multi-store-sync-for-woocommerce' ) );
	}

	/**
	 * AJAX: test the connection to the Primary (from a Secondary) or to a Secondary (from the Primary).
	 */
	public function handle_test_connection_ajax() {
		check_ajax_referer( self::AJAX_NONCE, 'security' );
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'baltoro-multi-store-sync-for-woocommerce' ), 403 );
		}

		$type = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : 'secondary';
		$site = null;

		if ( 'primary' === $type ) {
			$site = Pairing::get_primary_site();
		} else {
			$site_id = isset( $_POST['site_id'] ) ? absint( wp_unslash( $_POST['site_id'] ) ) : 0;
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; one-off admin action.
			$site = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d AND status = 'active'", $wpdb->prefix . 'baltmu_sites', $site_id ) );
		}

		if ( ! $site ) {
			wp_send_json_error( __( 'Connection details missing.', 'baltoro-multi-store-sync-for-woocommerce' ) );
		}

		$start    = microtime( true );
		$response = Authenticator::send_signed_request( $site, '/baltmu/v1/sync/health', array( 'echo' => 'ping' ), 'POST', 10 );
		$duration = (int) round( ( microtime( true ) - $start ) * 1000 );

		if ( is_wp_error( $response ) ) {
			wp_send_json_error( __( 'Connection failed: the store could not be reached.', 'baltoro-multi-store-sync-for-woocommerce' ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			if ( 401 === $code || 403 === $code ) {
				/* translators: %d: HTTP status code. */
				wp_send_json_error( sprintf( __( 'Authentication failed (HTTP %d). Pair the stores again.', 'baltoro-multi-store-sync-for-woocommerce' ), $code ) );
			}
			/* translators: %d: HTTP status code. */
			wp_send_json_error( sprintf( __( 'The store returned HTTP %d.', 'baltoro-multi-store-sync-for-woocommerce' ), $code ) );
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 'primary' === $type && is_array( $data ) && isset( $data['name'] ) && is_string( $data['name'] ) ) {
			\Baltmu\Utils\Cache::update_option( 'baltmu_primary_nickname', mb_substr( sanitize_text_field( $data['name'] ), 0, 100 ) );
		}

		wp_send_json_success( array( 'duration' => $duration ) );
	}

	/**
	 * Add the settings page.
	 */
	public function add_settings_page() {
		$node_type = \Baltmu\Utils\Cache::get_option( 'baltmu_node_type', '' );

		if ( 'primary' === $node_type ) {
			$this->page_hook = (string) add_submenu_page(
				'baltmu-dashboard',
				__( 'Multi-Site Sync Settings', 'baltoro-multi-store-sync-for-woocommerce' ),
				__( 'Settings', 'baltoro-multi-store-sync-for-woocommerce' ),
				'manage_woocommerce',
				'baltmu-settings',
				array( $this, 'render_settings_page' )
			);
		} else {
			// On Secondary nodes this is the only page, so it becomes the top-level menu.
			$this->page_hook = (string) add_menu_page(
				__( 'Multi-Site Sync Settings', 'baltoro-multi-store-sync-for-woocommerce' ),
				__( 'Baltoro MultiSync', 'baltoro-multi-store-sync-for-woocommerce' ),
				'manage_woocommerce',
				'baltmu-settings',
				array( $this, 'render_settings_page' ),
				'dashicons-update',
				56
			);
		}
	}

	/**
	 * Enqueue the settings page script.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_assets( $hook ) {
		if ( '' === $this->page_hook || $hook !== $this->page_hook ) {
			return;
		}

		wp_enqueue_script( 'baltmu-settings', BALTMU_PLUGIN_URL . 'assets/js/settings.js', array( 'jquery' ), BALTMU_VERSION, true );
		wp_localize_script(
			'baltmu-settings',
			'baltmuSettings',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::AJAX_NONCE ),
				'i18n'    => array(
					'connecting'        => __( 'Connecting...', 'baltoro-multi-store-sync-for-woocommerce' ),
					'connect'           => __( 'Connect', 'baltoro-multi-store-sync-for-woocommerce' ),
					'testing'           => __( 'Testing...', 'baltoro-multi-store-sync-for-woocommerce' ),
					'testConnection'    => __( 'Test Connection to Hub', 'baltoro-multi-store-sync-for-woocommerce' ),
					'disconnecting'     => __( 'Disconnecting...', 'baltoro-multi-store-sync-for-woocommerce' ),
					'disconnect'        => __( 'Disconnect from Hub', 'baltoro-multi-store-sync-for-woocommerce' ),
					'confirmDisconnect' => __( 'Are you sure you want to disconnect from the Primary Hub? This will stop all syncing.', 'baltoro-multi-store-sync-for-woocommerce' ),
					'enterKey'          => __( 'Paste the connection key from the Primary store.', 'baltoro-multi-store-sync-for-woocommerce' ),
					'serverError'       => __( 'Server error.', 'baltoro-multi-store-sync-for-woocommerce' ),
					'fast'              => __( 'Fast', 'baltoro-multi-store-sync-for-woocommerce' ),
					'medium'            => __( 'Medium', 'baltoro-multi-store-sync-for-woocommerce' ),
					'slow'              => __( 'Slow', 'baltoro-multi-store-sync-for-woocommerce' ),
				),
			)
		);
	}

	/**
	 * Register settings fields. Only the node role is saved through options.php; the Primary's
	 * connection details are written by the pairing flow only.
	 */
	public function register_settings() {
		register_setting(
			'baltmu_settings_group',
			'baltmu_node_type',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( $this, 'sanitize_node_type' ),
			)
		);
	}

	/**
	 * Lets shop managers save the settings form (options.php checks manage_options by default).
	 *
	 * @return string
	 */
	public function settings_capability() {
		return 'manage_woocommerce';
	}

	/**
	 * Sanitize the node role.
	 *
	 * @param mixed $value Submitted value.
	 * @return string
	 */
	public function sanitize_node_type( $value ) {
		$value = sanitize_key( (string) $value );
		return in_array( $value, array( 'primary', 'secondary' ), true ) ? $value : '';
	}

	/**
	 * Render the settings page.
	 */
	public function render_settings_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$node_type = \Baltmu\Utils\Cache::get_option( 'baltmu_node_type', '' );
		$site_id   = Authenticator::get_local_site_id();
		$roles     = array(
			'primary'   => array(
				__( 'Primary store (hub)', 'baltoro-multi-store-sync-for-woocommerce' ),
				__( 'The source of truth. Products and stock are sent from here to every connected store, and orders come back here.', 'baltoro-multi-store-sync-for-woocommerce' ),
			),
			'secondary' => array(
				__( 'Secondary store', 'baltoro-multi-store-sync-for-woocommerce' ),
				__( 'Receives products and stock from the Primary and sends its orders back to it.', 'baltoro-multi-store-sync-for-woocommerce' ),
			),
		);
		?>
		<div class="wrap baltmu-wrap">
			<?php
			UI::header(
				__( 'Settings', 'baltoro-multi-store-sync-for-woocommerce' ),
				__( 'Choose this store\'s role and manage its connection.', 'baltoro-multi-store-sync-for-woocommerce' )
			);
			?>
			<form method="post" action="options.php">
				<?php settings_fields( 'baltmu_settings_group' ); ?>

				<div class="baltmu-card baltmu-card--flush">
					<div class="baltmu-section">
						<div>
							<h2 class="baltmu-section__label"><?php esc_html_e( 'Store role', 'baltoro-multi-store-sync-for-woocommerce' ); ?></h2>
							<p class="baltmu-section__hint"><?php esc_html_e( 'One store is the Primary. Every other store is a Secondary.', 'baltoro-multi-store-sync-for-woocommerce' ); ?></p>
						</div>
						<div class="baltmu-section__body">
							<fieldset class="baltmu-choices">
								<legend class="screen-reader-text"><?php esc_html_e( 'Store role', 'baltoro-multi-store-sync-for-woocommerce' ); ?></legend>
								<?php foreach ( $roles as $value => $role ) : ?>
									<label class="baltmu-choice">
										<input type="radio" name="baltmu_node_type" value="<?php echo esc_attr( $value ); ?>" <?php checked( $node_type, $value ); ?> required>
										<span>
											<span class="baltmu-choice__title"><?php echo esc_html( $role[0] ); ?></span>
											<span class="baltmu-choice__desc"><?php echo esc_html( $role[1] ); ?></span>
										</span>
									</label>
								<?php endforeach; ?>
							</fieldset>
						</div>
					</div>

					<div class="baltmu-section">
						<div>
							<h2 class="baltmu-section__label"><?php esc_html_e( 'Site ID', 'baltoro-multi-store-sync-for-woocommerce' ); ?></h2>
							<p class="baltmu-section__hint"><?php esc_html_e( 'Identifies this store to the stores it is paired with. It is not a secret.', 'baltoro-multi-store-sync-for-woocommerce' ); ?></p>
						</div>
						<div class="baltmu-section__body">
							<span class="baltmu-code"><?php echo esc_html( $site_id ); ?></span>
						</div>
					</div>

					<?php if ( 'secondary' === $node_type || '' === $node_type ) : ?>
						<div class="baltmu-section">
							<div>
								<h2 class="baltmu-section__label"><?php esc_html_e( 'Primary store', 'baltoro-multi-store-sync-for-woocommerce' ); ?></h2>
								<p class="baltmu-section__hint"><?php esc_html_e( 'The hub this store receives products and stock from.', 'baltoro-multi-store-sync-for-woocommerce' ); ?></p>
							</div>
							<div class="baltmu-section__body"><?php $this->render_primary_connection(); ?></div>
						</div>
					<?php elseif ( 'primary' === $node_type ) : ?>
						<div class="baltmu-section">
							<div>
								<h2 class="baltmu-section__label"><?php esc_html_e( 'Secondary stores', 'baltoro-multi-store-sync-for-woocommerce' ); ?></h2>
								<p class="baltmu-section__hint"><?php esc_html_e( 'Stores that receive products and stock from this one.', 'baltoro-multi-store-sync-for-woocommerce' ); ?></p>
							</div>
							<div class="baltmu-section__body">
								<p>
									<?php
									printf(
										/* translators: %s: link to the Connections page. */
										esc_html__( 'To connect a Secondary store, create a connection key on the %s page.', 'baltoro-multi-store-sync-for-woocommerce' ),
										'<a href="' . esc_url( admin_url( 'admin.php?page=baltmu-sites' ) ) . '">' . esc_html__( 'Connections', 'baltoro-multi-store-sync-for-woocommerce' ) . '</a>'
									);
									?>
								</p>
							</div>
						</div>
					<?php endif; ?>

					<div class="baltmu-section">
						<div>
							<h2 class="baltmu-section__label"><?php esc_html_e( 'Baltoro MultiSync Pro', 'baltoro-multi-store-sync-for-woocommerce' ); ?></h2>
							<p class="baltmu-section__hint"><?php esc_html_e( 'Optional paid add-on.', 'baltoro-multi-store-sync-for-woocommerce' ); ?></p>
						</div>
						<div class="baltmu-section__body">
							<?php if ( ProUpgrade::is_pro_active() ) : ?>
								<p><?php UI::pill( 'success', __( 'Pro is installed', 'baltoro-multi-store-sync-for-woocommerce' ) ); ?></p>
								<p>
									<a href="<?php echo esc_url( admin_url( 'admin.php?page=baltmu-pro' ) ); ?>"><?php esc_html_e( 'Open Pro settings', 'baltoro-multi-store-sync-for-woocommerce' ); ?></a>
								</p>
							<?php else : ?>
								<p><?php esc_html_e( 'This plugin is free and fully functional, with no limit on the number of connected stores. Pro adds per-store titles, prices, content, images and SEO, store selection per product, Global Inventory, Reports, two-way stock sync, a priority sync queue, bulk retry and up to a year of sync history.', 'baltoro-multi-store-sync-for-woocommerce' ); ?></p>
								<p>
									<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . ProUpgrade::PAGE_SLUG ) ); ?>"><?php esc_html_e( 'See what Pro adds', 'baltoro-multi-store-sync-for-woocommerce' ); ?></a>
								</p>
							<?php endif; ?>
						</div>
					</div>

					<div class="baltmu-submit">
						<?php submit_button( __( 'Save changes', 'baltoro-multi-store-sync-for-woocommerce' ), 'primary', 'submit', false ); ?>
					</div>
				</div>
			</form>
		</div>
		<?php
	}

	/**
	 * Renders the Primary connection block on a Secondary.
	 */
	private function render_primary_connection() {
		$primary_url = \Baltmu\Utils\Cache::get_option( 'baltmu_primary_url', '' );

		if ( $primary_url && Pairing::get_primary_site() ) {
			$nickname = \Baltmu\Utils\Cache::get_option( 'baltmu_primary_nickname', '' );
			?>
			<div class="baltmu-connected">
				<?php UI::pill( 'success', __( 'Connected', 'baltoro-multi-store-sync-for-woocommerce' ) ); ?>
				<strong><?php echo esc_html( $nickname ? $nickname : (string) wp_parse_url( $primary_url, PHP_URL_HOST ) ); ?></strong>
				<code><?php echo esc_html( $primary_url ); ?></code>
			</div>
			<?php if ( 0 !== strpos( strtolower( (string) $primary_url ), 'https://' ) ) : ?>
				<div class="notice notice-warning inline">
					<p><?php esc_html_e( 'Warning: the Primary store uses an insecure http:// address. Order data, including customer names and addresses, is sent without encryption. Switch the Primary to HTTPS and pair the stores again.', 'baltoro-multi-store-sync-for-woocommerce' ); ?></p>
				</div>
			<?php endif; ?>
			<div class="baltmu-inline-actions">
				<button type="button" class="button" id="baltmu-test-primary-conn"><?php esc_html_e( 'Test Connection to Hub', 'baltoro-multi-store-sync-for-woocommerce' ); ?></button>
				<button type="button" class="button button-link-delete" id="baltmu-disconnect-hub"><?php esc_html_e( 'Disconnect from Hub', 'baltoro-multi-store-sync-for-woocommerce' ); ?></button>
				<span id="baltmu-test-primary-result" class="baltmu-result" role="status"></span>
			</div>
			<?php
			return;
		}
		?>
		<ol class="baltmu-steps">
			<li><?php esc_html_e( 'On the Primary store, open Baltoro MultiSync > Connections and click "Create connection key".', 'baltoro-multi-store-sync-for-woocommerce' ); ?></li>
			<li><?php esc_html_e( 'Paste the key below within 15 minutes and click Connect. Each key works once.', 'baltoro-multi-store-sync-for-woocommerce' ); ?></li>
		</ol>
		<label for="baltmu-connection-key" class="screen-reader-text"><?php esc_html_e( 'Connection key', 'baltoro-multi-store-sync-for-woocommerce' ); ?></label>
		<textarea id="baltmu-connection-key" class="large-text code" rows="3" autocomplete="off" spellcheck="false" placeholder="BALTMU1...."></textarea>
		<div class="baltmu-inline-actions">
			<button type="button" class="button button-primary" id="baltmu-connect-with-key"><?php esc_html_e( 'Connect', 'baltoro-multi-store-sync-for-woocommerce' ); ?></button>
			<span id="baltmu-connect-result" class="baltmu-result" role="status"></span>
		</div>
		<?php
	}
}
