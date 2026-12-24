<?php
/**
 * Alerts — what needs attention, and who gets told.
 *
 * @package BLT_Optimized
 */

defined( 'ABSPATH' ) || exit;

/**
 * Placeholder: the alert store and its notification channels.
 *
 * Implements the module contract documented on BLT_Optimized::MODULES. This
 * file is parsed on every request, so it holds only the gate; the heavy code
 * lives in other classes that are loaded on demand.
 */
class BLT_Optimized_Alerts {

	/**
	 * Called on every request. Registers hooks only for what is switched on.
	 *
	 * @return void
	 */
	public static function boot() {
	}

	/**
	 * Called on activation and after every update. Idempotent.
	 *
	 * @return void
	 */
	public static function install() {
	}

	/**
	 * Called on plugin deactivation.
	 *
	 * @return void
	 */
	public static function deactivate() {
	}

	/**
	 * Open an alert, or refresh one that is already open.
	 *
	 * An alert is identified by its key: raising the same key again updates
	 * the existing alert (last seen, count, and its severity if that got
	 * worse) instead of creating a second one, and does not notify again
	 * unless the severity escalated.
	 *
	 * @param array $alert {
	 *     @type string $key      Stable identity, e.g. 'cloudflare.development_mode'. Required.
	 *     @type string $severity critical|warning|notice. Default warning.
	 *     @type string $title    One line. Required.
	 *     @type string $message  One or two plain sentences: what is wrong and what it costs.
	 *     @type string $source   Which module raised it: monitor|watch|cloudflare|scan.
	 *     @type string $url      Admin URL where the problem can be inspected or fixed.
	 * }
	 * @return void
	 */
	public static function raise( array $alert ) {
	}

	/**
	 * Close an alert because its cause is gone. Unknown keys are ignored.
	 *
	 * @param string $key Alert key.
	 * @return void
	 */
	public static function resolve( $key ) {
	}

	/**
	 * Unprefixed names of the custom tables this module owns.
	 *
	 * @return string[]
	 */
	public static function tables() {
		return array();
	}
}
