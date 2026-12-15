<?php
/**
 * Shared admin UI: stylesheet and page header for every Baltoro MultiSync screen.
 *
 * @package BaltoroMultiSync
 */

namespace Baltmu\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loads the admin stylesheet on the plugin's own screens and prints the page header.
 */
class UI {

	/**
	 * Register hooks.
	 */
	public function init() {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'admin_body_class', array( $this, 'body_class' ) );
	}

	/**
	 * Whether the current request is one of the plugin's own admin screens.
	 *
	 * @param string $hook Admin page hook suffix.
	 * @return bool
	 */
	public static function is_plugin_screen( $hook = '' ) {
		if ( '' === $hook ) {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			$hook   = $screen ? (string) $screen->id : '';
		}
		return false !== strpos( (string) $hook, 'baltmu-' );
	}

	/**
	 * Enqueue the admin stylesheet.
	 *
	 * @param string $hook Admin page hook suffix.
	 */
	public function enqueue( $hook ) {
		// The WordPress dashboard widget uses the same components.
		if ( ! self::is_plugin_screen( (string) $hook ) && 'index.php' !== $hook ) {
			return;
		}
		wp_enqueue_style( 'baltmu-admin', BALTMU_PLUGIN_URL . 'assets/css/admin.css', array(), BALTMU_VERSION );
	}

	/**
	 * Adds a body class so the stylesheet can be scoped to the plugin's screens.
	 *
	 * @param string $classes Space-separated classes.
	 * @return string
	 */
	public function body_class( $classes ) {
		if ( self::is_plugin_screen() ) {
			$classes .= ' baltmu-screen';
		}
		return $classes;
	}

	/**
	 * Prints the branded page header. Call it first inside <div class="wrap baltmu-wrap">.
	 *
	 * @param string $title       Page title (plain text).
	 * @param string $description Optional one-line description (plain text).
	 * @param string $actions     Optional HTML for buttons on the right; must already be escaped.
	 */
	public static function header( $title, $description = '', $actions = '' ) {
		$node  = (string) \Baltmu\Utils\Cache::get_option( 'baltmu_node_type', '' );
		$roles = array(
			'primary'   => __( 'Primary store', 'baltoro-multi-store-sync-for-woocommerce' ),
			'secondary' => __( 'Secondary store', 'baltoro-multi-store-sync-for-woocommerce' ),
		);
		?>
		<div class="baltmu-header">
			<img class="baltmu-header__mark" src="<?php echo esc_url( BALTMU_PLUGIN_URL . 'assets/img/mark.svg' ); ?>" width="44" height="44" alt="">
			<div class="baltmu-header__text">
				<h1><?php echo esc_html( $title ); ?></h1>
				<?php if ( '' !== $description ) : ?>
					<p class="baltmu-header__desc"><?php echo esc_html( $description ); ?></p>
				<?php endif; ?>
			</div>
			<div class="baltmu-header__meta">
				<?php if ( isset( $roles[ $node ] ) ) : ?>
					<span class="baltmu-chip baltmu-chip--role"><span class="baltmu-dot" aria-hidden="true"></span><?php echo esc_html( $roles[ $node ] ); ?></span>
				<?php endif; ?>
				<span class="baltmu-chip"><?php echo esc_html( 'v' . BALTMU_VERSION ); ?></span>
				<?php
				if ( '' !== $actions ) {
					echo wp_kses_post( $actions );
				}
				?>
			</div>
		</div>
		<hr class="wp-header-end">
		<?php
	}

	/**
	 * Prints a status pill.
	 *
	 * @param string $tone  One of success, warning, danger, neutral.
	 * @param string $label Plain text.
	 */
	public static function pill( $tone, $label ) {
		echo self::pill_html( $tone, $label ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
	}

	/**
	 * Returns a status pill.
	 *
	 * @param string $tone  One of success, warning, danger, neutral.
	 * @param string $label Plain text.
	 * @return string
	 */
	public static function pill_html( $tone, $label ) {
		$tone = in_array( $tone, array( 'success', 'warning', 'danger', 'neutral' ), true ) ? $tone : 'neutral';
		return '<span class="baltmu-pill baltmu-pill--' . esc_attr( $tone ) . '"><span class="baltmu-dot" aria-hidden="true"></span>' . esc_html( $label ) . '</span>';
	}

	/**
	 * Turns a stored event key such as "product_update" into "Product update".
	 *
	 * @param string $event Event key.
	 * @return string
	 */
	public static function event_label( $event ) {
		$event = trim( str_replace( array( '_', '-' ), ' ', (string) $event ) );
		return '' === $event ? '' : ucfirst( $event );
	}
}
