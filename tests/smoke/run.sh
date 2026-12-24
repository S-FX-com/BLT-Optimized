#!/usr/bin/env bash
#
# End-to-end smoke test against a real WordPress site.
#
# Proves the things a lint cannot: the plugin activates, every admin screen
# renders, the front end still renders with every speed tweak switched on,
# the server-side checks run, nothing writes a PHP error to debug.log, and
# uninstalling leaves nothing behind.
#
# Needs a running WordPress site with WP_DEBUG and WP_DEBUG_LOG on, WP-CLI,
# and the plugin installed (active or not). It CHANGES the site: it switches
# settings on and finally UNINSTALLS the plugin. Never point it at a site you
# care about.
#
# Environment:
#   WP          WP-CLI command, e.g. "wp --path=/var/www/html --allow-root"   (default: wp)
#   WP_URL      Site URL as the HTTP server serves it                          (default: http://127.0.0.1:8080)
#   WP_USER     Administrator login                                            (default: admin)
#   WP_PASS     Administrator password                                         (default: admin)
#   KEEP        Set to 1 to skip the final uninstall (for local iteration).

set -uo pipefail

WP="${WP:-wp}"
WP_URL="${WP_URL:-http://127.0.0.1:8080}"
WP_USER="${WP_USER:-admin}"
WP_PASS="${WP_PASS:-admin}"
KEEP="${KEEP:-0}"

here="$(cd "$(dirname "$0")" && pwd)"
jar="$(mktemp)"
body="$(mktemp)"
trap 'rm -f "$jar" "$body"' EXIT

failures=0
pass() { printf '  ok    %s\n' "$1"; }
fail() { printf '  FAIL  %s\n' "$1"; failures=$((failures + 1)); }
section() { printf '\n%s\n' "$1"; }

# `command` matters: when WP is "wp --path=...", a bare $WP would resolve to
# this very function and recurse until the machine runs out of memory.
wp() { command $WP "$@"; }

# Fetch a URL into $body, echo the HTTP status.
fetch() {
	curl -sS -o "$body" -w '%{http_code}' -b "$jar" -c "$jar" --max-time 120 "$@" 2>/dev/null || echo 000
}

# A rendered page must not carry a PHP error or WordPress's fatal-error screen.
check_body() {
	local label="$1"
	if grep -qE 'There has been a critical error|<b>(Fatal error|Warning|Notice|Deprecated|Parse error)</b>|Uncaught (Error|Exception|TypeError)' "$body"; then
		fail "$label: PHP error in the page"
		grep -oE '<b>(Fatal error|Warning|Notice|Deprecated|Parse error)</b>[^<]{0,300}' "$body" | head -3
		return 1
	fi
	return 0
}

debug_log="$(wp eval 'echo WP_CONTENT_DIR . "/debug.log";')"

# Lines in debug.log that this plugin is responsible for.
plugin_errors() {
	[ -f "$debug_log" ] || return 0
	grep -E 'PHP (Fatal|Parse|Warning|Notice|Deprecated)' "$debug_log" | grep -E 'blt-optimized|BLT_Optimized|BltImageOptimizer|blt_optimized' || true
}

: > "$debug_log" 2>/dev/null || true

section "Activation"
wp plugin activate blt-optimized >/dev/null 2>&1
if wp plugin is-active blt-optimized; then pass "plugin is active"; else fail "plugin did not activate"; fi

# Table checks go through $wpdb (wp eval), not the mysql command-line client,
# so they work whatever client the machine has installed.
missing="$(wp eval 'global $wpdb; foreach ( BLT_Optimized::tables() as $t ) { if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $wpdb->esc_like( $t ) ) ) !== $t ) { echo $t, " "; } }')"
[ -z "$missing" ] && pass "every table exists: $(wp eval 'echo implode( ", ", BLT_Optimized::tables() );')" || fail "tables missing after activation: $missing"

section "Front end, default settings"
status="$(curl -sS -o "$body" -w '%{http_code}' --max-time 120 "$WP_URL/")"
[ "$status" = 200 ] && check_body "front page" && pass "front page renders (HTTP 200)" || fail "front page returned HTTP $status"

section "Admin screens"
status="$(fetch -d "log=${WP_USER}" -d "pwd=${WP_PASS}" -d 'wp-submit=Log+In' -d 'testcookie=1' -b 'wordpress_test_cookie=WP+Cookie+check' "$WP_URL/wp-login.php")"
if grep -q 'wordpress_logged_in' "$jar"; then pass "logged in as ${WP_USER}"; else fail "could not log in (HTTP $status)"; fi

pages="$(wp eval 'echo implode( " ", array_keys( BLT_Optimized_Admin::nav_tabs() ) );')"
for page in $pages; do
	status="$(fetch "$WP_URL/wp-admin/admin.php?page=${page}")"
	if [ "$status" != 200 ]; then
		fail "admin screen ${page} returned HTTP $status"
	elif ! grep -q 'blt-ui' "$body"; then
		fail "admin screen ${page} did not render the plugin UI"
	elif check_body "admin screen ${page}"; then
		pass "admin screen ${page}"
	fi
done

for screen in index.php plugins.php options-general.php upload.php; do
	status="$(fetch "$WP_URL/wp-admin/${screen}")"
	[ "$status" = 200 ] && check_body "wp-admin/${screen}" && pass "wp-admin/${screen} still renders" || fail "wp-admin/${screen} returned HTTP $status"
done

section "Server-side checks"
# exercise.php covers the core; a module adds its own exercise-<name>.php.
for script in "$here"/exercise*.php; do
	if wp eval-file "$script"; then pass "$(basename "$script")"; else fail "$(basename "$script") reported a failure"; fi
done

section "Front end, every optional feature switched on"
# enable-everything.php covers the speed tweaks; a module adds enable-<name>.php.
for script in "$here"/enable-*.php; do
	if wp eval-file "$script"; then pass "$(basename "$script")"; else fail "$(basename "$script") could not switch its features on"; fi
done
for path in "/" "/?p=1" "/?s=hello" "/wp-json/" "/feed/" "/wp-login.php"; do
	status="$(curl -sS -o "$body" -w '%{http_code}' --max-time 120 "$WP_URL$path")"
	case "$status" in
		200|301|302) check_body "GET $path" && pass "GET $path (HTTP $status)" ;;
		*) fail "GET $path returned HTTP $status" ;;
	esac
done
for page in $pages; do
	status="$(fetch "$WP_URL/wp-admin/admin.php?page=${page}")"
	[ "$status" = 200 ] && check_body "admin screen ${page} (features on)" && pass "admin screen ${page} (features on)" || fail "admin screen ${page} returned HTTP $status with features on"
done

section "PHP error log"
errors="$(plugin_errors)"
if [ -z "$errors" ]; then
	pass "no PHP errors from the plugin in debug.log"
else
	fail "the plugin wrote PHP errors to debug.log:"
	printf '%s\n' "$errors" | sort | uniq -c | sort -rn | head -20
fi

if [ "$KEEP" = 1 ]; then
	section "Skipping uninstall (KEEP=1)"
else
	section "Deactivate and uninstall"
	wp plugin deactivate blt-optimized >/dev/null 2>&1 && pass "deactivated" || fail "deactivation failed"

	left="$(wp cron event list --fields=hook --format=csv 2>/dev/null | grep -E '^blt_optimiz' | sort -u | tr '\n' ' ')"
	[ -z "$left" ] && pass "no scheduled events left after deactivation" || fail "scheduled events left after deactivation: $left"

	# --skip-delete: run uninstall.php but leave the files (they may be a
	# checkout or a symlink).
	wp plugin uninstall blt-optimized --skip-delete >/dev/null 2>&1 && pass "uninstalled" || fail "uninstall failed"

	left="$(wp eval 'global $wpdb; echo implode( " ", (array) $wpdb->get_col( $wpdb->prepare( "SHOW TABLES LIKE %s", $wpdb->esc_like( $wpdb->prefix . "blt_optimiz" ) . "%" ) ) );')"
	[ -z "$left" ] && pass "no tables left behind" || fail "tables left behind: $left"

	# Documented survivors: the shared BLT family options belong to every BLT
	# plugin on the site, not to this one.
	left="$(wp eval 'global $wpdb; echo implode( " ", (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", "%" . $wpdb->esc_like( "blt_optimiz" ) . "%" ) ) );')"
	[ -z "$left" ] && pass "no options or transients left behind" || fail "options left behind: $left"

	errors="$(plugin_errors)"
	[ -z "$errors" ] && pass "no PHP errors during uninstall" || { fail "PHP errors during uninstall:"; printf '%s\n' "$errors" | tail -5; }
fi

printf '\n'
if [ "$failures" -gt 0 ]; then
	printf '%d check(s) failed.\n' "$failures"
	exit 1
fi
printf 'All checks passed.\n'
