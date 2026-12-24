<?php
/**
 * Release helper: work out the next version and write it into the plugin.
 *
 * Reads the commit message from the RELEASE_COMMIT_MESSAGE environment
 * variable (never from the command line, so nothing in a commit message is
 * ever parsed by a shell), bumps the version in blt-optimized.php and
 * readme.txt, and adds a changelog entry for the new version when the merged
 * change did not write one.
 *
 * Bump size: "#major" or "#minor" anywhere in the message, otherwise a patch.
 *
 * Prints "current=<x.y.z>" and "new=<x.y.z>" for $GITHUB_OUTPUT.
 *
 * Usage: php .github/scripts/bump-version.php [--dry-run] [plugin-dir]
 */

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

$args    = array_slice( $argv, 1 );
$dry_run = in_array( '--dry-run', $args, true );
$args    = array_values( array_diff( $args, array( '--dry-run' ) ) );
$root    = rtrim( isset( $args[0] ) ? $args[0] : dirname( __DIR__, 2 ), '/' );

$plugin_file = $root . '/blt-optimized.php';
$readme_file = $root . '/readme.txt';

/**
 * Stop with a message on stderr.
 *
 * @param string $message What went wrong.
 * @return never
 */
function blt_release_fail( $message ) {
	fwrite( STDERR, "bump-version: {$message}\n" );
	exit( 1 );
}

$plugin = @file_get_contents( $plugin_file );
$readme = @file_get_contents( $readme_file );
if ( false === $plugin || false === $readme ) {
	blt_release_fail( 'blt-optimized.php or readme.txt is missing.' );
}

if ( ! preg_match( '/^ \* Version:\s*(\d+)\.(\d+)\.(\d+)\s*$/m', $plugin, $m ) ) {
	blt_release_fail( 'no "Version: x.y.z" header in blt-optimized.php.' );
}
$current = "{$m[1]}.{$m[2]}.{$m[3]}";
list( , $major, $minor, $patch ) = array_map( 'intval', $m );

$message = (string) getenv( 'RELEASE_COMMIT_MESSAGE' );

if ( false !== strpos( $message, '#major' ) ) {
	++$major;
	$minor = 0;
	$patch = 0;
} elseif ( false !== strpos( $message, '#minor' ) ) {
	++$minor;
	$patch = 0;
} else {
	++$patch;
}
$new = "{$major}.{$minor}.{$patch}";

// The three places the version lives. Each must match exactly once: a
// release that bumped only some of them would ship a zip whose header and
// constant disagree, and the update checker compares the header.
$replacements = array(
	array( &$plugin, '/^ \* Version:\s*.*$/m', ' * Version:           ' . $new, 'the Version header' ),
	array( &$plugin, "/^define\( 'BLT_OPTIMIZED_VERSION', '[^']*' \);$/m", "define( 'BLT_OPTIMIZED_VERSION', '{$new}' );", 'BLT_OPTIMIZED_VERSION' ),
	array( &$readme, '/^Stable tag:\s*.*$/m', 'Stable tag: ' . $new, 'the Stable tag' ),
);
foreach ( $replacements as $replacement ) {
	$count          = 0;
	$replacement[0] = preg_replace( $replacement[1], $replacement[2], $replacement[0], -1, $count );
	if ( 1 !== $count ) {
		blt_release_fail( "expected exactly one match for {$replacement[3]}, found {$count}." );
	}
}
unset( $replacement );

// Changelog: keep an entry the merged change wrote itself; otherwise add one
// from the commit subject so "View details" never shows a version with no
// notes.
if ( ! preg_match( '/^= ' . preg_quote( $new, '/' ) . ' =\s*$/m', $readme ) ) {
	$lines   = preg_split( '/\r\n|\r|\n/', trim( $message ) );
	$subject = isset( $lines[0] ) ? trim( $lines[0] ) : '';

	// A merge commit's subject is "Merge pull request #N from owner/branch";
	// the pull request's title is the first non-empty line after it.
	if ( preg_match( '/^Merge pull request #\d+ from /', $subject ) ) {
		foreach ( array_slice( $lines, 1 ) as $line ) {
			if ( '' !== trim( $line ) ) {
				$subject = trim( $line );
				break;
			}
		}
	}

	$subject = preg_replace( '/\s*(#major|#minor|\[skip release\])\s*/', ' ', $subject );
	$subject = preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $subject );
	$subject = trim( preg_replace( '/\s+/', ' ', $subject ) );
	$subject = function_exists( 'mb_substr' ) ? mb_substr( $subject, 0, 200 ) : substr( $subject, 0, 200 );
	if ( '' === $subject ) {
		$subject = 'Maintenance release.';
	}

	$entry = "= {$new} =\n* {$subject}\n\n";
	$count = 0;
	// preg_replace_callback, not preg_replace: the subject is arbitrary text
	// and must never be read as a replacement pattern ("$1", "\0").
	$readme = preg_replace_callback(
		'/^== Changelog ==\s*\n/m',
		static function ( $match ) use ( $entry ) {
			return "== Changelog ==\n\n" . $entry;
		},
		$readme,
		1,
		$count
	);
	if ( 1 !== $count ) {
		blt_release_fail( 'no "== Changelog ==" section in readme.txt.' );
	}
}

if ( ! $dry_run ) {
	file_put_contents( $plugin_file, $plugin );
	file_put_contents( $readme_file, $readme );
}

echo "current={$current}\n";
echo "new={$new}\n";
