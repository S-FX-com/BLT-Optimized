<?php
/**
 * Smoke test: switch on every optional feature that changes a page view.
 *
 * Run with: wp eval-file tests/smoke/enable-everything.php
 *
 * run.sh then loads the front end and expects it to render without a PHP
 * error. Features that need an outside service (the image Worker, PageSpeed
 * Insights, a Cloudflare zone) are left off: there is nothing to talk to.
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

$blt_tweaks = BLT_Optimized_Tweaks::update(
	array(
		'disable_emojis'         => 1,
		'disable_embeds'         => 1,
		'remove_jquery_migrate'  => 1,
		'dashicons_logged_out'   => 1,
		'defer_scripts'          => 1,
		'defer_exclude'          => "jquery-core\n",
		'heartbeat_frontend'     => 'disable',
		'heartbeat_interval'     => 60,
		'revisions_limit'        => 5,
		'disable_self_pingbacks' => 1,
		'preconnect_origins'     => "https://fonts.gstatic.com\n",
		'wc_cart_fragments'      => 'woo_pages_only',
	)
);

foreach ( array( 'disable_emojis', 'disable_embeds', 'remove_jquery_migrate', 'dashicons_logged_out', 'defer_scripts', 'disable_self_pingbacks' ) as $blt_flag ) {
	if ( empty( $blt_tweaks[ $blt_flag ] ) ) {
		WP_CLI::log( "  FAIL  speed tweak {$blt_flag} did not switch on" );
		WP_CLI::halt( 1 );
	}
}

$blt_rule = BLT_Optimized_Tweaks::add_rule(
	array(
		'type'       => 'style',
		'handle'     => 'smoke-test-handle',
		'mode'       => 'except',
		'conditions' => array(
			array(
				'type'  => 'content_contains',
				'value' => '[smoke]',
			),
		),
		'enabled'    => 1,
	)
);
if ( is_wp_error( $blt_rule ) ) {
	WP_CLI::log( '  FAIL  could not add an asset rule: ' . $blt_rule->get_error_message() );
	WP_CLI::halt( 1 );
}

/**
 * Modules added after 1.3 switch themselves on here.
 */
do_action( 'blt_optimized_smoke_enable_everything' );
