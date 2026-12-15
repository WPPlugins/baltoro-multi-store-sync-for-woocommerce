<?php
/**
 * Connections page (Primary only): connected Secondary stores and pairing invites.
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
 * Handles the management of connected Secondary Sites.
 * Only accessible/visible on the Primary node.
 */
class Sites {

	/**
	 * Hook suffix of the Connections page.
	 *
	 * @var string
	 */
	private $page_hook = '';

	/**
	 * Register hooks.
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'add_sites_page' ) );
		add_action( 'admin_init', array( $this, 'process_form_submissions' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_baltmu_create_invite', array( $this, 'handle_create_invite_ajax' ) );
	}

	/**
	 * Whether this site is the Primary.
	 *
	 * @return bool
	 */
	private function is_primary() {
		return 'primary' === \Baltmu\Utils\Cache::get_option( 'baltmu_node_type', 'secondary' );
	}

	/**
	 * Add the Connections page.
	 */
	public function add_sites_page() {
		if ( ! $this->is_primary() ) {
			return;
		}

		$this->page_hook = (string) add_submenu_page(
			'baltmu-dashboard',
			__( 'Multi-Site Network', 'baltoro-multi-store-sync-for-woocommerce' ),
			__( 'Connections', 'baltoro-multi-store-sync-for-woocommerce' ),
			'manage_woocommerce',
			'baltmu-sites',
			array( $this, 'render_sites_page' )
		);
	}

	/**
	 * Enqueue the Connections page script.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_assets( $hook ) {
		if ( '' === $this->page_hook || $hook !== $this->page_hook ) {
			return;
		}

		wp_enqueue_script( 'baltmu-sites', BALTMU_PLUGIN_URL . 'assets/js/sites.js', array( 'jquery' ), BALTMU_VERSION, true );
		wp_localize_script(
			'baltmu-sites',
			'baltmuSites',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( Settings::AJAX_NONCE ),
				'i18n'    => array(
					'testing'       => __( 'Testing...', 'baltoro-multi-store-sync-for-woocommerce' ),
					'test'          => __( 'Test', 'baltoro-multi-store-sync-for-woocommerce' ),
					'creating'      => __( 'Creating...', 'baltoro-multi-store-sync-for-woocommerce' ),
					'createInvite'  => __( 'Create connection key', 'baltoro-multi-store-sync-for-woocommerce' ),
					'copy'          => __( 'Copy', 'baltoro-multi-store-sync-for-woocommerce' ),
					'copied'        => __( 'Copied!', 'baltoro-multi-store-sync-for-woocommerce' ),
					'serverError'   => __( 'Server error.', 'baltoro-multi-store-sync-for-woocommerce' ),
					'confirmDelete' => __( 'Remove this connection? The Secondary store will stop syncing until it is paired again.', 'baltoro-multi-store-sync-for-woocommerce' ),
					'fast'          => __( 'Fast', 'baltoro-multi-store-sync-for-woocommerce' ),
					'medium'        => __( 'Medium', 'baltoro-multi-store-sync-for-woocommerce' ),
					'slow'          => __( 'Slow', 'baltoro-multi-store-sync-for-woocommerce' ),
				),
			)
		);
	}

	/**
	 * AJAX: create a one-time connection key.
	 */
	public function handle_create_invite_ajax() {
		check_ajax_referer( Settings::AJAX_NONCE, 'security' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'baltoro-multi-store-sync-for-woocommerce' ), 403 );
		}

		if ( ! $this->is_primary() ) {
			wp_send_json_error( __( 'Connection keys can only be created on the Primary store.', 'baltoro-multi-store-sync-for-woocommerce' ) );
		}

		wp_send_json_success(
			array(
				'key'     => Pairing::create_invite(),
				'expires' => Pairing::INVITE_TTL,
			)
		);
	}

	/**
	 * Handle the edit, delete and revoke forms.
	 */
	public function process_form_submissions() {
		if ( ! isset( $_POST['baltmu_action'] ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'baltoro-multi-store-sync-for-woocommerce' ), 403 );
		}

		check_admin_referer( 'baltmu_manage_site' );

		global $wpdb;
		$table  = $wpdb->prefix . 'baltmu_sites';
		$action = sanitize_key( wp_unslash( $_POST['baltmu_action'] ) );

		if ( 'revoke_invites' === $action ) {
			Pairing::revoke_all_invites();
			add_settings_error( 'baltmu_sites', 'invites_revoked', __( 'All unused connection keys have been revoked.', 'baltoro-multi-store-sync-for-woocommerce' ), 'success' );
			return;
		}

		$site_id = isset( $_POST['site_id'] ) ? absint( wp_unslash( $_POST['site_id'] ) ) : 0;
		if ( ! $site_id ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; write path.
		$site = $wpdb->get_row( $wpdb->prepare( 'SELECT id, api_key FROM %i WHERE id = %d', $table, $site_id ) );
		if ( ! $site ) {
			return;
		}

		if ( 'delete_site' === $action ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table.
			$wpdb->delete( $table, array( 'id' => $site_id ), array( '%d' ) );
			$this->flush_site_caches( $site );
			add_settings_error( 'baltmu_sites', 'site_deleted', __( 'Site removed.', 'baltoro-multi-store-sync-for-woocommerce' ), 'success' );
			return;
		}

		if ( 'edit_site' === $action ) {
			$url      = isset( $_POST['site_url'] ) ? esc_url_raw( wp_unslash( $_POST['site_url'] ), array( 'http', 'https' ) ) : '';
			$nickname = isset( $_POST['site_nickname'] ) ? sanitize_text_field( wp_unslash( $_POST['site_nickname'] ) ) : '';

			if ( ! Pairing::is_valid_site_url( $url ) ) {
				add_settings_error( 'baltmu_sites', 'site_invalid_url', __( 'Please enter a valid store URL.', 'baltoro-multi-store-sync-for-woocommerce' ), 'error' );
				return;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table; caches flushed below.
			$wpdb->update(
				$table,
				array(
					'url'      => untrailingslashit( $url ),
					'nickname' => mb_substr( $nickname, 0, 100 ),
				),
				array( 'id' => $site_id ),
				array( '%s', '%s' ),
				array( '%d' )
			);
			$this->flush_site_caches( $site );
			add_settings_error( 'baltmu_sites', 'site_updated', __( 'Secondary site updated successfully.', 'baltoro-multi-store-sync-for-woocommerce' ), 'success' );
		}
	}

	/**
	 * Clears all caches that may hold a site's data or secret.
	 *
	 * @param object $site Row with id and api_key.
	 */
	private function flush_site_caches( $site ) {
		Authenticator::flush_secret_cache( $site->api_key );
		wp_cache_delete( 'baltmu_site_' . (int) $site->id, Authenticator::CACHE_GROUP );
		Pairing::flush_site_list_caches();
	}

	/**
	 * Render the Connections page.
	 */
	public function render_sites_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'baltmu_sites';

		$action        = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		$site_id_input = isset( $_GET['site'] ) ? absint( wp_unslash( $_GET['site'] ) ) : 0;

		if ( 'edit' === $action && $site_id_input && isset( $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'baltmu_edit_site_' . $site_id_input ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; single admin read.
			$site = $wpdb->get_row( $wpdb->prepare( 'SELECT id, url, nickname, api_key FROM %i WHERE id = %d', $table, $site_id_input ) );
			if ( $site ) {
				$this->render_edit_site_page( $site );
				return;
			}
		}

		$sites = wp_cache_get( 'baltmu_sites_list', Authenticator::CACHE_GROUP );
		if ( false === $sites ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom table; cached below.
			$sites = $wpdb->get_results( $wpdb->prepare( 'SELECT id, url, nickname, api_key, status FROM %i ORDER BY created_at DESC', $table ) );
			wp_cache_set( 'baltmu_sites_list', $sites, Authenticator::CACHE_GROUP, 300 );
		}

		$active_invites = Pairing::count_active_invites();

		settings_errors( 'baltmu_sites' );
		?>
		<div class="wrap baltmu-wrap">
			<?php
			UI::header(
				__( 'Connections', 'baltoro-multi-store-sync-for-woocommerce' ),
				__( 'Secondary stores that receive products and stock from this store.', 'baltoro-multi-store-sync-for-woocommerce' )
			);
			?>

			<div class="baltmu-card baltmu-card--flush">
				<div class="baltmu-card__head">
					<div>
						<h2 class="baltmu-card__title"><?php esc_html_e( 'Connected stores', 'baltoro-multi-store-sync-for-woocommerce' ); ?></h2>
						<p class="baltmu-card__desc"><?php esc_html_e( 'Use Test to check that a store can be reached and its signature is accepted.', 'baltoro-multi-store-sync-for-woocommerce' ); ?></p>
					</div>
				</div>
				<table class="wp-list-table widefat fixed">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Store', 'baltoro-multi-store-sync-for-woocommerce' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Site ID', 'baltoro-multi-store-sync-for-woocommerce' ); ?></th>
							<th scope="col" class="baltmu-col-status"><?php esc_html_e( 'Status', 'baltoro-multi-store-sync-for-woocommerce' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Actions', 'baltoro-multi-store-sync-for-woocommerce' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php if ( empty( $sites ) ) : ?>
							<tr>
								<td colspan="4" class="baltmu-empty">
									<strong><?php esc_html_e( 'No Secondary stores connected yet', 'baltoro-multi-store-sync-for-woocommerce' ); ?></strong>
									<?php esc_html_e( 'Create a connection key below to connect your first store.', 'baltoro-multi-store-sync-for-woocommerce' ); ?>
								</td>
							</tr>
						<?php else : ?>
							<?php foreach ( $sites as $site ) : ?>
								<?php $is_active = ( 'active' === $site->status ); ?>
								<tr>
									<td>
										<strong><?php echo esc_html( ! empty( $site->nickname ) ? $site->nickname : (string) wp_parse_url( $site->url, PHP_URL_HOST ) ); ?></strong><br>
										<span class="baltmu-muted"><?php echo esc_html( $site->url ); ?></span>
										<?php if ( 0 !== strpos( strtolower( (string) $site->url ), 'https://' ) ) : ?>
											<div class="notice notice-warning inline"><p><?php esc_html_e( 'Insecure http:// address: order and customer data to and from this store is not encrypted. Switch it to HTTPS.', 'baltoro-multi-store-sync-for-woocommerce' ); ?></p></div>
										<?php endif; ?>
									</td>
									<td><code><?php echo esc_html( $site->api_key ); ?></code></td>
									<td><?php UI::pill( $is_active ? 'success' : 'warning', ucfirst( (string) $site->status ) ); ?></td>
									<td>
										<div class="baltmu-actions">
											<?php if ( $is_active ) : ?>
												<button type="button" class="button baltmu-test-site-conn" data-site-id="<?php echo esc_attr( $site->id ); ?>"><?php esc_html_e( 'Test', 'baltoro-multi-store-sync-for-woocommerce' ); ?></button>
											<?php endif; ?>
											<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?page=baltmu-sites&action=edit&site=' . absint( $site->id ) ), 'baltmu_edit_site_' . absint( $site->id ) ) ); ?>" class="button"><?php esc_html_e( 'Edit', 'baltoro-multi-store-sync-for-woocommerce' ); ?></a>
											<form method="post" class="baltmu-delete-site-form">
												<?php wp_nonce_field( 'baltmu_manage_site' ); ?>
												<input type="hidden" name="baltmu_action" value="delete_site">
												<input type="hidden" name="site_id" value="<?php echo esc_attr( $site->id ); ?>">
												<button type="submit" class="button button-link-delete"><?php esc_html_e( 'Delete', 'baltoro-multi-store-sync-for-woocommerce' ); ?></button>
											</form>
										</div>
										<div class="baltmu-test-result baltmu-result" id="baltmu-test-result-<?php echo esc_attr( $site->id ); ?>" role="status"></div>
									</td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
					</tbody>
				</table>
			</div>

			<div class="baltmu-card">
				<div class="baltmu-card__head">
					<div>
						<h2 class="baltmu-card__title"><?php esc_html_e( 'Connect a Secondary store', 'baltoro-multi-store-sync-for-woocommerce' ); ?></h2>
						<p class="baltmu-card__desc"><?php esc_html_e( 'Pairing uses a one-time key, so no passwords or API keys are copied between stores.', 'baltoro-multi-store-sync-for-woocommerce' ); ?></p>
					</div>
				</div>
				<ol class="baltmu-steps">
					<li><?php esc_html_e( 'Click "Create connection key" and copy the key. It is shown only once, works once and expires after 15 minutes.', 'baltoro-multi-store-sync-for-woocommerce' ); ?></li>
					<li><?php esc_html_e( 'On the Secondary store, open Baltoro MultiSync > Settings, choose "Secondary Store", paste the key and click Connect.', 'baltoro-multi-store-sync-for-woocommerce' ); ?></li>
				</ol>
				<p>
					<button type="button" class="button button-primary" id="baltmu-create-invite"><?php esc_html_e( 'Create connection key', 'baltoro-multi-store-sync-for-woocommerce' ); ?></button>
				</p>
				<div id="baltmu-invite-box" class="baltmu-keybox" style="display:none;">
					<p>
						<label for="baltmu-invite-key"><strong><?php esc_html_e( 'Connection key', 'baltoro-multi-store-sync-for-woocommerce' ); ?></strong></label><br>
						<textarea id="baltmu-invite-key" class="large-text code" rows="3" readonly></textarea>
					</p>
					<div class="baltmu-inline-actions">
						<button type="button" class="button" id="baltmu-copy-invite"><?php esc_html_e( 'Copy', 'baltoro-multi-store-sync-for-woocommerce' ); ?></button>
						<span class="description"><?php esc_html_e( 'Treat this key like a password until it has been used.', 'baltoro-multi-store-sync-for-woocommerce' ); ?></span>
					</div>
				</div>
				<div id="baltmu-invite-error" class="baltmu-result baltmu-error" role="status"></div>

				<?php if ( $active_invites > 0 ) : ?>
					<form method="post">
						<?php wp_nonce_field( 'baltmu_manage_site' ); ?>
						<input type="hidden" name="baltmu_action" value="revoke_invites">
						<p class="baltmu-inline-actions">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %d: number of unused connection keys. */
									_n( '%d unused connection key is still valid.', '%d unused connection keys are still valid.', $active_invites, 'baltoro-multi-store-sync-for-woocommerce' ),
									$active_invites
								)
							);
							?>
							<button type="submit" class="button button-link-delete"><?php esc_html_e( 'Revoke all', 'baltoro-multi-store-sync-for-woocommerce' ); ?></button>
						</p>
					</form>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the edit connection page.
	 *
	 * @param object $site Site row.
	 */
	private function render_edit_site_page( $site ) {
		settings_errors( 'baltmu_sites' );
		?>
		<div class="wrap baltmu-wrap">
			<?php
			UI::header(
				__( 'Edit connection', 'baltoro-multi-store-sync-for-woocommerce' ),
				'',
				'<a class="button" href="' . esc_url( admin_url( 'admin.php?page=baltmu-sites' ) ) . '">' . esc_html__( 'Back to Connections', 'baltoro-multi-store-sync-for-woocommerce' ) . '</a>'
			);
			?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=baltmu-sites' ) ); ?>">
				<?php wp_nonce_field( 'baltmu_manage_site' ); ?>
				<input type="hidden" name="baltmu_action" value="edit_site">
				<input type="hidden" name="site_id" value="<?php echo esc_attr( $site->id ); ?>">

				<div class="baltmu-card">
				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row"><label for="site_nickname"><?php esc_html_e( 'Site Nickname', 'baltoro-multi-store-sync-for-woocommerce' ); ?></label></th>
							<td>
								<input name="site_nickname" type="text" id="site_nickname" class="regular-text" maxlength="100" value="<?php echo esc_attr( $site->nickname ); ?>" placeholder="<?php esc_attr_e( 'e.g., Downtown Store', 'baltoro-multi-store-sync-for-woocommerce' ); ?>">
								<p class="description"><?php esc_html_e( 'A friendly name for your internal reference.', 'baltoro-multi-store-sync-for-woocommerce' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="site_url"><?php esc_html_e( 'Secondary Store URL', 'baltoro-multi-store-sync-for-woocommerce' ); ?></label></th>
							<td>
								<input name="site_url" type="url" id="site_url" class="regular-text" required value="<?php echo esc_attr( $site->url ); ?>">
								<?php if ( 0 !== strpos( strtolower( (string) $site->url ), 'https://' ) ) : ?>
									<div class="notice notice-warning inline"><p><?php esc_html_e( 'Insecure http:// address: order and customer data to and from this store is not encrypted. Switch it to HTTPS.', 'baltoro-multi-store-sync-for-woocommerce' ); ?></p></div>
								<?php endif; ?>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Site ID', 'baltoro-multi-store-sync-for-woocommerce' ); ?></th>
							<td>
								<code><?php echo esc_html( $site->api_key ); ?></code>
								<p class="description"><?php esc_html_e( 'The shared secret for this connection is set during pairing and is never shown. To replace it, delete the connection and pair the store again.', 'baltoro-multi-store-sync-for-woocommerce' ); ?></p>
							</td>
						</tr>
					</tbody>
				</table>
				<?php submit_button( __( 'Update Connection', 'baltoro-multi-store-sync-for-woocommerce' ) ); ?>
				</div>
			</form>
		</div>
		<?php
	}
}
