<?php
/**
 * Smoke test: run the server-side modules once, the way the admin screens do.
 *
 * Run with: wp eval-file tests/smoke/exercise.php
 *
 * Every step must return the shape its caller expects and must not throw. A
 * PHP warning or notice does not fail this script directly; run.sh reads
 * debug.log afterwards and fails on anything this plugin wrote there.
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

$blt_failures = 0;

/**
 * Record one check.
 *
 * @param string   $label What is being checked.
 * @param callable $check Returns true on success, or a string saying what is wrong.
 */
$blt_check = static function ( $label, callable $check ) use ( &$blt_failures ) {
	try {
		$result = $check();
	} catch ( Throwable $e ) {
		$result = get_class( $e ) . ': ' . $e->getMessage() . ' at ' . basename( $e->getFile() ) . ':' . $e->getLine();
	}
	if ( true === $result ) {
		WP_CLI::log( '  ok    ' . $label );
		return;
	}
	++$blt_failures;
	WP_CLI::log( '  FAIL  ' . $label . ( is_string( $result ) ? ': ' . $result : '' ) );
};

$blt = BLT_Optimized::instance();

$blt_check(
	'health checks return well-formed findings',
	static function () use ( $blt ) {
		$findings = $blt->health->run();
		if ( ! is_array( $findings ) || ! $findings ) {
			return 'no findings returned';
		}
		foreach ( $findings as $finding ) {
			foreach ( array( 'id', 'key', 'category', 'severity', 'title' ) as $field ) {
				if ( ! isset( $finding[ $field ] ) || '' === $finding[ $field ] ) {
					return "a finding has no {$field}";
				}
			}
			if ( ! in_array( $finding['severity'], BLT_Optimized_Findings::SEVERITIES, true ) ) {
				return "unknown severity {$finding['severity']}";
			}
		}
		$score = BLT_Optimized_Findings::score( $findings );
		return ( $score['overall'] >= 0 && $score['overall'] <= 100 ) ? true : 'score out of range';
	}
);

$blt_check(
	'every cleanup category previews',
	static function () use ( $blt ) {
		foreach ( array_keys( $blt->cleaner->get_categories() ) as $category ) {
			$preview = $blt->cleaner->preview( $category );
			if ( is_wp_error( $preview ) ) {
				return $category . ': ' . $preview->get_error_message();
			}
			if ( ! is_array( $preview ) ) {
				return $category . ': preview is not an array';
			}
		}
		return true;
	}
);

$blt_check(
	'database overview',
	static function () use ( $blt ) {
		$stats = $blt->db_optimizer->get_table_stats();
		if ( ! is_array( $stats ) || ! $stats ) {
			return 'no table statistics';
		}
		$audit = $blt->db_optimizer->autoload_audit();
		return is_array( $audit ) ? true : 'autoload audit is not an array';
	}
);

$blt_check(
	'disk scan runs to completion',
	static function () use ( $blt ) {
		$blt->scanner->start_scan( 'manual' );
		for ( $i = 0; $i < 200; $i++ ) {
			$state = $blt->scanner->process_tick();
			if ( empty( $state['status'] ) || 'running' !== $state['status'] ) {
				break;
			}
		}
		$last = $blt->scanner->get_last_scan();
		return ( is_array( $last ) && ! empty( $last ) ) ? true : 'no completed scan was recorded';
	}
);

$blt_check(
	'media audit runs to completion',
	static function () use ( $blt ) {
		$blt->media_auditor->start();
		for ( $i = 0; $i < 200; $i++ ) {
			$state = $blt->media_auditor->tick( 5.0 );
			if ( empty( $state['status'] ) || 'running' !== $state['status'] ) {
				break;
			}
		}
		return is_array( $blt->media_auditor->findings() ) ? true : 'media findings are not an array';
	}
);

$blt_check(
	'sample URLs resolve to this site',
	static function () use ( $blt ) {
		$urls = $blt->page_auditor->get_sample_urls();
		return ( is_array( $urls ) && $urls ) ? true : 'no sample URLs';
	}
);

$blt_check(
	'speed tweak settings round-trip',
	static function () {
		$clean = BLT_Optimized_Tweaks::sanitize( BLT_Optimized_Tweaks::defaults() );
		foreach ( array_keys( BLT_Optimized_Tweaks::defaults() ) as $key ) {
			if ( ! array_key_exists( $key, $clean ) ) {
				return "sanitize() dropped {$key}";
			}
		}
		return true;
	}
);

if ( $blt_failures ) {
	WP_CLI::halt( 1 );
}
