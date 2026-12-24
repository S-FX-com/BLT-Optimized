<?php
/**
 * Monitor — always-on, sampled measurement of real requests.
 *
 * @package BLT_Optimized
 */

defined( 'ABSPATH' ) || exit;

/**
 * Placeholder: the sampling gate for slow-query and slow-request monitoring.
 *
 * Implements the module contract documented on BLT_Optimized::MODULES. This
 * file is parsed on every request, so it holds only the gate; the heavy code
 * lives in other classes that are loaded on demand.
 */
class BLT_Optimized_Monitor {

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
	 * Unprefixed names of the custom tables this module owns.
	 *
	 * @return string[]
	 */
	public static function tables() {
		return array();
	}
}
