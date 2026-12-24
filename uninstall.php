<?php
/**
 * Uninstall routine — removes custom tables and options cleanly. No orphaned
 * data left behind by the plugin that cleans up orphaned data.
 *
 * Everything the plugin stores is named with one of two prefixes
 * (`blt_optimized_` for the core, `blt_optimizer_` for the image module — one
 * letter apart, intentionally distinct), so removal is by prefix: a module
 * added later cannot be forgotten here.
 *
 * Left in place on purpose:
 *
 * - `_blt_webp_sizes` / `_blt_optimized` post meta and the .webp files on
 *   disk: the record of which images were optimized. The files are ordinary
 *   uploads; removing them is the site owner's call, not an uninstaller's.
 * - Options whose autoload a fix switched off stay off: that optimization
 *   outlives the plugin.
 * - `blt_family_*` options: connection settings shared by every BLT plugin on
 *   the site. They belong to the family, not to this plugin.
 *
 * @package BLT_Optimized
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Remove everything this plugin stored on the current site.
 *
 * @return void
 */
function blt_optimized_uninstall_site() {
	global $wpdb;

	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

	// Tables: {prefix}blt_optimized_* and {prefix}blt_optimizer_*.
	foreach ( array( 'blt_optimized_', 'blt_optimizer_' ) as $family ) {
		$like   = $wpdb->esc_like( $wpdb->prefix . $family ) . '%';
		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) );
		foreach ( (array) $tables as $table ) {
			// On multisite the main site's prefix is also the start of every
			// subsite's ("wp_" / "wp_2_"); only take tables that are exactly
			// this site's prefix plus the plugin's name.
			if ( 0 !== strpos( $table, $wpdb->prefix . $family ) || ! preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
				continue;
			}
			$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
		}
	}

	// Options and transients.
	$wpdb->query(
		"DELETE FROM {$wpdb->options}
		 WHERE option_name LIKE 'blt\\_optimized\\_%'
		    OR option_name LIKE 'blt\\_optimizer\\_%'
		    OR option_name LIKE '\\_transient\\_blt\\_optimized\\_%'
		    OR option_name LIKE '\\_transient\\_timeout\\_blt\\_optimized\\_%'
		    OR option_name LIKE '\\_transient\\_blt\\_optimizer\\_%'
		    OR option_name LIKE '\\_transient\\_timeout\\_blt\\_optimizer\\_%'"
	);

	// phpcs:enable

	// Update-checker state (plugin-update-checker stores a per-slug option).
	delete_option( 'external_updates-blt-optimized' );

	// The rows above were removed behind the options API's back.
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'notoptions', 'options' );

	// Scheduled events. Deactivation clears these too; this covers a plugin
	// folder that was deleted without being deactivated first.
	$crons = _get_cron_array();
	if ( is_array( $crons ) ) {
		$hooks = array();
		foreach ( $crons as $events ) {
			foreach ( array_keys( (array) $events ) as $hook ) {
				if ( 0 === strpos( (string) $hook, 'blt_optimized_' ) || 0 === strpos( (string) $hook, 'blt_optimizer_' ) ) {
					$hooks[ $hook ] = true;
				}
			}
		}
		foreach ( array_keys( $hooks ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}
	wp_clear_scheduled_hook( 'puc_cron_check_updates-blt-optimized' );

	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		foreach ( array( 'blt_optimized_scan_tick_event', 'blt_optimized_scheduled_scan', 'blt_optimizer_process_batch', 'blt_optimizer_process_single' ) as $hook ) {
			// Null args: every pending action for the hook, whatever its
			// arguments. An empty array would only match actions that were
			// scheduled with no arguments.
			as_unschedule_all_actions( $hook, null );
		}
	}
}

if ( is_multisite() ) {
	$blt_optimized_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $blt_optimized_site_ids as $blt_optimized_site_id ) {
		switch_to_blog( (int) $blt_optimized_site_id );
		blt_optimized_uninstall_site();
		restore_current_blog();
	}
	delete_site_option( 'external_updates-blt-optimized' );
} else {
	blt_optimized_uninstall_site();
}

// Per-user preferences (user meta is shared across a network).
delete_metadata( 'user', 0, 'blt_optimized_images_hint_dismissed', '', true );
