<?php
/**
 * Admin screen: Cloudflare.
 *
 * @package BLT_Optimized
 */

defined( 'ABSPATH' ) || exit;

/**
 * Placeholder screen. Constructed in wp-admin only, by BLT_Optimized_Admin.
 */
class BLT_Optimized_Cloudflare_Admin {

	/**
	 * Page slug (also the tab id).
	 */
	const SLUG = 'blt-optimized-cloudflare';

	/**
	 * Plugin core.
	 *
	 * @var BLT_Optimized
	 */
	private $plugin;

	/**
	 * Main admin (capability, nonce and backup-acknowledgement helpers).
	 *
	 * @var BLT_Optimized_Admin
	 */
	private $admin;

	/**
	 * Constructor.
	 *
	 * @param BLT_Optimized       $plugin Plugin core.
	 * @param BLT_Optimized_Admin $admin  Main admin.
	 */
	public function __construct( BLT_Optimized $plugin, BLT_Optimized_Admin $admin ) {
		$this->plugin = $plugin;
		$this->admin  = $admin;
	}

	/**
	 * Tab label.
	 *
	 * @return string
	 */
	public static function label() {
		return __( 'Cloudflare', 'blt-optimized' );
	}

	/**
	 * Render the screen.
	 *
	 * @return void
	 */
	public function render_page() {
		if ( ! current_user_can( BLT_Optimized_Admin::CAPABILITY ) ) {
			return;
		}
		echo '<div class="wrap blt-ui blt-optimized-wrap">';
		echo '<h1>' . esc_html( self::label() ) . '</h1>';
		BLT_Optimized_Admin::render_tabs( self::SLUG );
		echo '</div>';
	}
}
