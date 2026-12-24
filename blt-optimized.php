<?php
/**
 * Plugin Name:       BLT Optimized
 * Plugin URI:        https://github.com/S-FX-com/BLT-Optimized
 * Description:       Disk-usage forensics and database optimization for WordPress — folder-by-folder wp-content size breakdown, orphaned data cleanup, and table optimization. Includes an optional image-optimization module (compress + WebP via a self-hosted Cloudflare Worker). Disk/DB core is standalone with zero external dependency.
 * Version:           1.3.0
 * Requires at least: 6.0
 * Requires PHP:      8.0
 * Author:            S-FX.com
 * Author URI:        https://www.s-fx.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       blt-optimized
 * Domain Path:       /languages
 * Update URI:        https://github.com/S-FX-com/BLT-Optimized
 *
 * @package BLT_Optimized
 */

defined( 'ABSPATH' ) || exit;

define( 'BLT_OPTIMIZED_VERSION', '1.3.0' );
define( 'BLT_OPTIMIZED_FILE', __FILE__ );
define( 'BLT_OPTIMIZED_DIR', plugin_dir_path( __FILE__ ) );
define( 'BLT_OPTIMIZED_URL', plugin_dir_url( __FILE__ ) );
define( 'BLT_OPTIMIZED_BASENAME', plugin_basename( __FILE__ ) );

/**
 * Autoloader for the performance-scan classes.
 *
 * Maps BLT_Optimized_Foo_Bar to includes/class-blt-optimized-foo-bar.php. The
 * performance scan's modules are large and almost entirely admin-side, so they
 * are loaded on first use instead of up front: a visitor's page view never
 * parses the auditors, the findings rules or the PageSpeed client. The
 * original disk/DB classes keep their explicit require_once calls below.
 */
spl_autoload_register(
	static function ( $class ) {
		if ( 0 !== strpos( $class, 'BLT_Optimized_' ) ) {
			return;
		}
		$file = BLT_OPTIMIZED_DIR . 'includes/class-' . strtolower( str_replace( '_', '-', $class ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);

/**
 * Bricks Builder support (Bricks parent theme only).
 *
 * The slug is read from the `template` option, which is available here; the
 * BRICKS_VERSION constant is not defined until the theme loads. The callbacks
 * are plain class/method names, so BLT_Optimized_Bricks is only loaded when a
 * hook fires (a scan being compiled, or a "content contains" asset rule being
 * evaluated) and never on other requests, nor on sites without Bricks.
 */
if ( 'bricks' === get_template() ) {
	add_filter( 'blt_optimized_perf_findings', array( 'BLT_Optimized_Bricks', 'filter_findings' ), 10, 2 );
	add_filter( 'blt_optimized_asset_markers', array( 'BLT_Optimized_Bricks', 'filter_asset_markers' ) );
	add_filter( 'blt_optimized_rule_meta_keys', array( 'BLT_Optimized_Bricks', 'filter_rule_meta_keys' ) );
	add_filter( 'blt_optimized_rule_haystack', array( 'BLT_Optimized_Bricks', 'filter_rule_haystack' ), 10, 2 );
}

/**
 * Front-end profiler gate.
 *
 * Started before anything else so a profiled request's timing and plugin-load
 * measurements begin as early as a regular plugin can. On every request that
 * does not carry a one-time profile token this is a single isset() check; the
 * instrumentation itself is only loaded when a token is present.
 */
require_once BLT_OPTIMIZED_DIR . 'includes/class-blt-optimized-profiler.php';
BLT_Optimized_Profiler::maybe_start();

/**
 * BLT family shared settings layer.
 *
 * A drop-in library vendored byte-identical into every BLT plugin; the newest
 * copy present on the site wins and boots exactly once. Registration happens
 * here, during load and before `plugins_loaded`, so the registry is complete
 * when the library elects a copy. Requiring it also makes BLT_Family_Brand and
 * BLT_Family_Updates available to the update checker built further down — both
 * load eagerly from the bootstrap for exactly that reason.
 *
 * Nothing here boots the optional image module; that still happens only when
 * the `enable_images` setting is on.
 */
require_once BLT_OPTIMIZED_DIR . 'includes/blt-family/bootstrap.php';

blt_family_register(
	BLT_OPTIMIZED_FILE,
	array(
		'name'    => 'BLT Optimized',
		'slug'    => 'blt-optimized',
		'version' => BLT_OPTIMIZED_VERSION,
		'menu'    => 'blt-optimized',
		'groups'  => array( 'github', 'image_worker' ),
	)
);

require_once BLT_OPTIMIZED_DIR . 'includes/class-blt-optimized-audit-log.php';
require_once BLT_OPTIMIZED_DIR . 'includes/class-blt-optimized-scanner.php';
require_once BLT_OPTIMIZED_DIR . 'includes/class-blt-optimized-cleaner.php';
require_once BLT_OPTIMIZED_DIR . 'includes/class-blt-optimized-db-optimizer.php';
// BLT_Optimized_Admin is autoloaded: it is only constructed in wp-admin.

/**
 * Image-optimization module (optional).
 *
 * The module was originally the standalone "BLT Image Optimizer" plugin. It is
 * self-contained under the BltImageOptimizer namespace and is only booted when
 * the `enable_images` setting is on (see BLT_Optimized::boot_images()), so the
 * disk/DB core keeps its zero-external-dependency guarantee when the module is
 * off. Its classes reuse the BLT_OPTIMIZER_* constants below (aliases of the
 * base plugin's constants) so the ported code needs no path rewrites.
 */
define( 'BLT_OPTIMIZER_VERSION', BLT_OPTIMIZED_VERSION );
define( 'BLT_OPTIMIZER_DIR', BLT_OPTIMIZED_DIR );
define( 'BLT_OPTIMIZER_URL', BLT_OPTIMIZED_URL );
define( 'BLT_OPTIMIZER_FILE', BLT_OPTIMIZED_FILE );
define( 'BLT_OPTIMIZER_BASENAME', BLT_OPTIMIZED_BASENAME );

/**
 * Autoloader for the BltImageOptimizer namespace.
 *
 * Maps BltImageOptimizer\Foo_Bar to includes/images/class-blt-foo-bar.php,
 * falling back to admin/images/. Only the image module uses this namespace;
 * the core is un-namespaced (see the BLT_Optimized_ autoloader above).
 */
spl_autoload_register(
	function ( $class ) {
		$prefix = 'BltImageOptimizer\\';
		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}

		$relative = substr( $class, strlen( $prefix ) );
		$relative = strtolower( str_replace( '_', '-', $relative ) );
		$file     = 'class-blt-' . $relative . '.php';

		$candidates = array(
			BLT_OPTIMIZED_DIR . 'includes/images/' . $file,
			BLT_OPTIMIZED_DIR . 'admin/images/' . $file,
		);

		foreach ( $candidates as $path ) {
			if ( is_readable( $path ) ) {
				require_once $path;
				return;
			}
		}
	}
);

/**
 * Whether this request could need the update checker.
 *
 * Everything except an anonymous visitor's page view: wp-admin, WP-Cron (where
 * scheduled checks and automatic updates run), WP-CLI, any logged-in request,
 * and any non-GET request — remote management tools (MainWP, ManageWP and the
 * like) read the list of available updates over a POST to the front end.
 *
 * A visitor's page view never installs or lists updates, so it skips the
 * library (some twenty files) and the settings read that goes with it.
 *
 * @return bool
 */
function blt_optimized_needs_updater() {
	if ( is_admin() || ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
		return true;
	}

	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
	if ( 'GET' !== $method && 'HEAD' !== $method ) {
		return true;
	}

	foreach ( array_keys( $_COOKIE ) as $blt_optimized_cookie ) {
		if ( 0 === strpos( (string) $blt_optimized_cookie, 'wordpress_logged_in_' ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Plugin update checker (YahnisElsts/plugin-update-checker, v5.x).
 *
 * The library is committed under plugin-update-checker/ (see VENDORED.md
 * there). The require stays guarded so a damaged install degrades to "no
 * update checks" instead of a fatal error; BLT_Optimized_Admin shows a notice
 * when that happens.
 */
if ( blt_optimized_needs_updater() && file_exists( BLT_OPTIMIZED_DIR . 'plugin-update-checker/plugin-update-checker.php' ) ) {
	require_once BLT_OPTIMIZED_DIR . 'plugin-update-checker/plugin-update-checker.php';

	// The 4th argument is the check period in hours. It must be 24 (the family
	// policy): a checker built with 0 registers no scheduler hooks at all and
	// cannot be revived after the fact.
	$blt_optimized_update_checker = \YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
		'https://github.com/S-FX-com/BLT-Optimized/',
		__FILE__,
		'blt-optimized',
		24
	);
	$blt_optimized_update_checker->setBranch( 'main' );

	// Only the zip built by the release workflow is installable. GitHub's own
	// source archives (for a release, a tag or the branch) never contain this
	// vendored plugin-update-checker/ directory (it is .gitignore'd), so a site
	// that installed one would silently stop receiving updates. Two guards:
	//
	// 1. Release assets are REQUIRED, not preferred: a release without the
	//    built zip is ignored instead of falling back to its source archive.
	// 2. The "latest tag" and "branch head" fallbacks are removed, so a release
	//    lookup that fails (rate limit, outage, a release still being built)
	//    means "no update this time", never "install a source archive".
	//
	// The constant is read from the API object itself, so this keeps working
	// whichever v5.x minor of the library is vendored (its namespace carries
	// the minor version).
	$blt_optimized_vcs_api = $blt_optimized_update_checker->getVcsApi();
	$blt_optimized_vcs_api->enableReleaseAssets(
		'/^blt-optimized-\d+\.\d+\.\d+\.zip$/',
		$blt_optimized_vcs_api::REQUIRE_RELEASE_ASSETS
	);
	add_filter(
		'puc_vcs_update_detection_strategies-blt-optimized',
		static function ( $strategies ) {
			if ( ! is_array( $strategies ) ) {
				return $strategies;
			}
			unset( $strategies['latest_tag'], $strategies['branch'] );
			return $strategies;
		}
	);

	// If the repository stays private, supply a token via wp-config.php:
	// define( 'BLT_OPTIMIZED_GITHUB_TOKEN', '...' );
	if ( defined( 'BLT_OPTIMIZED_GITHUB_TOKEN' ) && BLT_OPTIMIZED_GITHUB_TOKEN ) {
		$blt_optimized_update_checker->setAuthentication( BLT_OPTIMIZED_GITHUB_TOKEN );
	} else {
		/*
		 * No wp-config constant, so fall back to the family's shared `github`
		 * token. The read is deferred to plugins_loaded because BLT_Family only
		 * exists once the library has elected a copy (plugins_loaded priority
		 * 0) — later than this file runs — and every plugin-update-checker code
		 * path that needs the credential runs later still. Precedence is
		 * unchanged: wp-config constant first, shared store only when it is
		 * absent or empty. BLT_Family::get() is gated on a per-plugin opt-in
		 * that defaults off, so this cannot change behaviour on its own.
		 */
		add_action(
			'plugins_loaded',
			static function () use ( $blt_optimized_update_checker ) {
				if ( ! class_exists( 'BLT_Family' ) ) {
					return;
				}

				$token = BLT_Family::get( 'blt-optimized', 'github', 'token' );

				if ( '' !== $token ) {
					$blt_optimized_update_checker->setAuthentication( $token );
				}
			},
			1
		);
	}

	// The shared family update policy: at most one automatic check a day,
	// anchored to 00:00 site time, manual checks always immediate, and the BLT
	// mark on the plugin's card in the update screens.
	BLT_Family_Updates::apply(
		$blt_optimized_update_checker,
		array(
			'basename'  => BLT_OPTIMIZED_BASENAME,
			'icons_url' => BLT_OPTIMIZED_URL . 'assets/img/',
		)
	);
}

/**
 * Main plugin bootstrap.
 *
 * The performance-scan modules are created on first access, so requests that
 * never touch them (every front-end page view) never load their classes:
 *
 * @property-read BLT_Optimized_Health_Checks $health
 * @property-read BLT_Optimized_Page_Auditor  $page_auditor
 * @property-read BLT_Optimized_Media_Auditor $media_auditor
 * @property-read BLT_Optimized_PSI           $psi
 * @property-read BLT_Optimized_Fixes         $fixes
 * @property-read BLT_Optimized_Site_Audit    $site_audit
 */
final class BLT_Optimized {

	const SCANS_TABLE     = 'blt_optimized_scans';
	const AUDIT_TABLE     = 'blt_optimized_audit_log';
	const OPTION_SETTINGS = 'blt_optimized_settings';

	/**
	 * Option recording which plugin version last installed this site's
	 * tables, options and schedules. Autoloaded: it is compared on every
	 * request (see maybe_upgrade()).
	 */
	const OPTION_DB_VERSION = 'blt_optimized_db_version';

	/**
	 * Feature modules that run outside the performance scan.
	 *
	 * Each is a class of static methods implementing the module contract:
	 *
	 *   boot()       Called on every request, front end included, from the
	 *                constructor. Must be cheap: read at most one autoloaded
	 *                option and register hooks only for what is switched on.
	 *                With the feature off it must register nothing that can
	 *                change a page.
	 *   install()    Called on activation and after every update, once per
	 *                site (see install()). Creates tables with dbDelta, seeds
	 *                options, schedules cron events. Must be idempotent.
	 *   deactivate() Called on plugin deactivation. Clears scheduled events
	 *                and undoes anything that must not outlive the plugin
	 *                being switched off. Keeps data.
	 *   tables()     Unprefixed names of the custom tables the module owns,
	 *                so uninstall.php and the smoke test can find them.
	 *
	 * The class file itself is parsed on every request, so it stays small: a
	 * module keeps its heavy code in other classes and loads them on demand.
	 */
	const MODULES = array(
		'BLT_Optimized_Alerts',
		'BLT_Optimized_Monitor',
		'BLT_Optimized_Cloudflare',
	);

	/**
	 * Singleton instance.
	 *
	 * @var BLT_Optimized|null
	 */
	private static $instance = null;

	/**
	 * Module instances.
	 *
	 * @var BLT_Optimized_Scanner
	 */
	public $scanner;

	/**
	 * @var BLT_Optimized_Cleaner
	 */
	public $cleaner;

	/**
	 * @var BLT_Optimized_DB_Optimizer
	 */
	public $db_optimizer;

	/**
	 * @var BLT_Optimized_Audit_Log
	 */
	public $audit_log;

	/**
	 * Speed tweaks + asset rules (front-end runtime; always constructed).
	 *
	 * @var BLT_Optimized_Tweaks
	 */
	public $tweaks;

	/**
	 * Admin screens. Null outside wp-admin (including admin-ajax/admin-post,
	 * which are wp-admin requests).
	 *
	 * @var BLT_Optimized_Admin|null
	 */
	public $admin;

	/**
	 * Lazily created performance-scan modules, by property name.
	 *
	 * @var array<string,object>
	 */
	private $modules = array();

	/**
	 * Get the singleton.
	 *
	 * @return BLT_Optimized
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Wire up modules and hooks.
	 */
	private function __construct() {
		$this->audit_log    = new BLT_Optimized_Audit_Log();
		$this->scanner      = new BLT_Optimized_Scanner( $this->audit_log );
		$this->cleaner      = new BLT_Optimized_Cleaner( $this->audit_log );
		$this->db_optimizer = new BLT_Optimized_DB_Optimizer( $this->audit_log );

		// Speed tweaks + asset rules act on front-end requests; with nothing
		// switched on, the constructor registers no hooks. The rest of the
		// performance scan is created on first use (see __get()).
		$this->tweaks = new BLT_Optimized_Tweaks();

		if ( is_admin() ) {
			$this->admin = new BLT_Optimized_Admin( $this );
		}

		add_action( 'init', array( $this, 'load_textdomain' ) );
		add_action( 'blt_optimized_scheduled_scan', array( $this->scanner, 'run_scheduled_scan' ) );
		add_action( 'blt_optimized_scan_tick_event', array( $this->scanner, 'background_tick' ) );
		add_action( 'update_option_' . self::OPTION_SETTINGS, array( $this, 'reschedule_scan' ), 10, 2 );
		add_action( 'update_option_' . self::OPTION_SETTINGS, array( $this, 'maybe_setup_images' ), 10, 2 );
		// The first save on a site that has no settings row yet (a multisite
		// subsite the plugin was never activated on directly) is an add, not
		// an update, and must reschedule and set up the image module too.
		add_action( 'add_option_' . self::OPTION_SETTINGS, array( $this, 'settings_added' ), 10, 2 );

		$this->boot_images();

		foreach ( self::MODULES as $module ) {
			call_user_func( array( $module, 'boot' ) );
		}
	}

	/**
	 * Settings were saved for the first time on this site.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  New settings.
	 * @return void
	 */
	public function settings_added( $option, $value ) {
		$this->reschedule_scan( array(), $value );
		$this->maybe_setup_images( array(), $value );
	}

	/**
	 * Create performance-scan modules on first access.
	 *
	 * @param string $name Property name.
	 * @return object|null
	 */
	public function __get( $name ) {
		if ( isset( $this->modules[ $name ] ) ) {
			return $this->modules[ $name ];
		}

		switch ( $name ) {
			case 'health':
				$module = new BLT_Optimized_Health_Checks( $this->db_optimizer, $this->scanner );
				break;
			case 'page_auditor':
				$module = new BLT_Optimized_Page_Auditor();
				break;
			case 'media_auditor':
				$module = new BLT_Optimized_Media_Auditor( $this->audit_log );
				break;
			case 'psi':
				$module = new BLT_Optimized_PSI();
				break;
			case 'fixes':
				$module = new BLT_Optimized_Fixes( $this );
				break;
			case 'site_audit':
				$module = new BLT_Optimized_Site_Audit( $this );
				break;
			default:
				_doing_it_wrong( __METHOD__, esc_html( sprintf( 'Unknown BLT_Optimized property "%s".', $name ) ), '1.3.0' );
				return null;
		}

		$this->modules[ $name ] = $module;
		return $module;
	}

	/**
	 * Lazy modules always "exist".
	 *
	 * @param string $name Property name.
	 * @return bool
	 */
	public function __isset( $name ) {
		return in_array( $name, array( 'health', 'page_auditor', 'media_auditor', 'psi', 'fixes', 'site_audit' ), true );
	}

	/**
	 * Boot the optional image-optimization module when enabled.
	 *
	 * The module (BltImageOptimizer\Core / \Admin) wires its own upload,
	 * bulk-queue, URL-rewrite, and admin hooks. Kept behind the `enable_images`
	 * setting so the disk/DB core stays standalone when the module is off.
	 *
	 * @return void
	 */
	private function boot_images() {
		$settings = self::get_settings();
		if ( empty( $settings['enable_images'] ) ) {
			return;
		}

		if ( ! class_exists( '\\BltImageOptimizer\\Core' ) ) {
			return;
		}

		\BltImageOptimizer\Core::instance()->init();

		if ( is_admin() && class_exists( '\\BltImageOptimizer\\Admin' ) ) {
			\BltImageOptimizer\Admin::instance()->init();
		}
	}

	/**
	 * Create the image module's table + default settings the first time the
	 * module is switched on (activation may have run while it was off).
	 *
	 * @param mixed $old_value Previous settings.
	 * @param mixed $value     New settings.
	 * @return void
	 */
	public function maybe_setup_images( $old_value, $value ) {
		$was_on = is_array( $old_value ) && ! empty( $old_value['enable_images'] );
		$now_on = is_array( $value ) && ! empty( $value['enable_images'] );

		if ( $now_on && ! $was_on ) {
			self::install_images();
		}
	}

	/**
	 * Install the image module's storage (log table + seeded settings).
	 * Idempotent — safe to call whenever the module becomes active.
	 *
	 * @return void
	 */
	public static function install_images() {
		if ( class_exists( '\\BltImageOptimizer\\Logger' ) ) {
			\BltImageOptimizer\Logger::install();
		}
		if ( class_exists( '\\BltImageOptimizer\\Settings' ) ) {
			\BltImageOptimizer\Settings::seed_defaults();
		}
	}

	/**
	 * Load translations.
	 */
	public function load_textdomain() {
		load_plugin_textdomain( 'blt-optimized', false, dirname( plugin_basename( BLT_OPTIMIZED_FILE ) ) . '/languages' );
	}

	/**
	 * Full name of the scans table.
	 *
	 * @return string
	 */
	public static function scans_table() {
		global $wpdb;
		return $wpdb->prefix . self::SCANS_TABLE;
	}

	/**
	 * Full name of the audit log table.
	 *
	 * @return string
	 */
	public static function audit_table() {
		global $wpdb;
		return $wpdb->prefix . self::AUDIT_TABLE;
	}

	/**
	 * Every custom table the plugin can create on this site, with the site's
	 * prefix. The image module's log table is listed whether or not the
	 * module was ever enabled; callers must cope with a table that does not
	 * exist.
	 *
	 * @param bool $optional Include tables that only exist once an optional
	 *                       module has been switched on.
	 * @return string[]
	 */
	public static function tables( $optional = false ) {
		global $wpdb;

		$tables = array( self::SCANS_TABLE, self::AUDIT_TABLE );
		foreach ( self::MODULES as $module ) {
			$tables = array_merge( $tables, (array) call_user_func( array( $module, 'tables' ) ) );
		}
		if ( $optional ) {
			$tables[] = 'blt_optimizer_log';
		}

		return array_map(
			static function ( $table ) use ( $wpdb ) {
				return $wpdb->prefix . $table;
			},
			array_values( array_unique( $tables ) )
		);
	}

	/**
	 * Plugin settings merged with defaults.
	 *
	 * @return array
	 */
	public static function get_settings() {
		$defaults = array(
			'scan_schedule'      => 'disabled', // disabled|weekly|monthly.
			'revision_retention' => 5,
			'trash_age_days'     => 30,
			'exclusions'         => '',
			'show_top_menu'      => 1, // Top-level admin menu.
			'show_tools_menu'    => 0, // Entry under the Tools menu.
			'enable_images'      => 0, // Optional image-optimization module (off by default).
			'enable_lab'         => 1, // Built-in lab test: measure pages in the admin's browser during scans (no external service).
			'enable_psi'         => 0, // Google PageSpeed Insights lab data in the performance scan (off by default: sends URLs to Google).
			'psi_api_key'        => '',
			'audit_urls'         => '', // Extra URLs for the performance scan, one per line.
		);
		$settings = get_option( self::OPTION_SETTINGS, array() );
		return wp_parse_args( is_array( $settings ) ? $settings : array(), $defaults );
	}

	/**
	 * Activation: install on this site, or on every site of the network when
	 * the plugin is network-activated.
	 *
	 * @param bool $network_wide Whether the plugin is being network-activated.
	 * @return void
	 */
	public static function activate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			// Sites beyond this batch (and sites created later) install
			// themselves on their first request, through maybe_upgrade().
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 200,
				)
			);
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::install();
				restore_current_blog();
			}
			return;
		}

		self::install();
	}

	/**
	 * Create or update everything the plugin stores on the current site:
	 * tables, default options and schedules. Idempotent.
	 *
	 * Runs on activation and, because WordPress does not fire the activation
	 * hook when a plugin is updated, again from maybe_upgrade() the first time
	 * a new version handles a request on this site.
	 *
	 * @return void
	 */
	public static function install() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();
		$scans           = self::scans_table();
		$audit           = self::audit_table();

		dbDelta(
			"CREATE TABLE {$scans} (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				run_id VARCHAR(32) NOT NULL DEFAULT '',
				path VARCHAR(1024) NOT NULL DEFAULT '',
				parent_path VARCHAR(1024) NOT NULL DEFAULT '',
				item_type VARCHAR(10) NOT NULL DEFAULT 'dir',
				depth SMALLINT NOT NULL DEFAULT 0,
				size_bytes BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				file_count BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				flags VARCHAR(500) NOT NULL DEFAULT '',
				scanned_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
				PRIMARY KEY  (id),
				KEY run_depth (run_id, depth),
				KEY path_idx (path(191))
			) {$charset_collate};"
		);

		dbDelta(
			"CREATE TABLE {$audit} (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				action VARCHAR(100) NOT NULL DEFAULT '',
				details TEXT NULL,
				bytes_reclaimed BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				rows_affected BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
				PRIMARY KEY  (id),
				KEY action_idx (action),
				KEY created_idx (created_at)
			) {$charset_collate};"
		);

		add_option( self::OPTION_SETTINGS, self::get_settings() );

		// If the image module is already enabled (e.g. re-activation after a
		// previous toggle), ensure its storage exists. When off, nothing image
		// related is created — the disk/DB core stays standalone.
		if ( ! empty( self::get_settings()['enable_images'] ) ) {
			self::install_images();
		}

		self::schedule_scan_event( self::get_settings() );

		foreach ( self::MODULES as $module ) {
			call_user_func( array( $module, 'install' ) );
		}

		update_option( self::OPTION_DB_VERSION, BLT_OPTIMIZED_VERSION, true );
	}

	/**
	 * Install on this site when it has never been installed here, or was last
	 * installed by a different version of the plugin.
	 *
	 * Covers the two cases the activation hook misses: an update (WordPress
	 * swaps the files without firing it) and a multisite subsite the plugin
	 * was network-activated before it existed. On every other request this is
	 * one comparison against an autoloaded option.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		if ( BLT_OPTIMIZED_VERSION === get_option( self::OPTION_DB_VERSION ) ) {
			return;
		}

		// Several requests can arrive at once right after an update. Only one
		// needs to do the work; install() is idempotent, so the lock is an
		// economy, not a correctness requirement, and it expires by itself.
		if ( get_transient( 'blt_optimized_installing' ) ) {
			return;
		}
		set_transient( 'blt_optimized_installing', 1, MINUTE_IN_SECONDS );

		self::install();

		delete_transient( 'blt_optimized_installing' );
	}

	/**
	 * Deactivation: clear scheduled events. Data is kept; uninstall.php removes it.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( 'blt_optimized_scheduled_scan' );
		wp_clear_scheduled_hook( 'blt_optimized_scan_tick_event' );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'blt_optimized_scan_tick_event' );
			as_unschedule_all_actions( 'blt_optimized_scheduled_scan' );
			// Image module bulk queue.
			as_unschedule_all_actions( 'blt_optimizer_process_batch' );
			as_unschedule_all_actions( 'blt_optimizer_process_single' );
		}

		foreach ( self::MODULES as $module ) {
			call_user_func( array( $module, 'deactivate' ) );
		}
	}

	/**
	 * Re-schedule the auto-scan when settings change.
	 *
	 * @param mixed $old_value Previous settings.
	 * @param mixed $value     New settings.
	 */
	public function reschedule_scan( $old_value, $value ) {
		wp_clear_scheduled_hook( 'blt_optimized_scheduled_scan' );
		self::schedule_scan_event( wp_parse_args( is_array( $value ) ? $value : array(), self::get_settings() ) );
	}

	/**
	 * Schedule the recurring scan according to settings.
	 *
	 * @param array $settings Plugin settings.
	 */
	private static function schedule_scan_event( $settings ) {
		$schedule = isset( $settings['scan_schedule'] ) ? $settings['scan_schedule'] : 'disabled';
		if ( 'disabled' === $schedule || wp_next_scheduled( 'blt_optimized_scheduled_scan' ) ) {
			return;
		}
		$recurrence = ( 'monthly' === $schedule ) ? 'blt_optimized_monthly' : 'weekly';
		wp_schedule_event( time() + HOUR_IN_SECONDS, $recurrence, 'blt_optimized_scheduled_scan' );
	}
}

register_activation_hook( __FILE__, array( 'BLT_Optimized', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'BLT_Optimized', 'deactivate' ) );

/**
 * Register the monthly cron recurrence used by the scheduled scan.
 *
 * @param array $schedules Cron schedules.
 * @return array
 */
function blt_optimized_cron_schedules( $schedules ) {
	if ( ! isset( $schedules['blt_optimized_monthly'] ) ) {
		$schedules['blt_optimized_monthly'] = array(
			'interval' => 30 * DAY_IN_SECONDS,
			// WordPress asks for the schedules whenever an event is scheduled, which
			// can be before translations may load (an upgrade at plugins_loaded).
			'display'  => did_action( 'init' ) ? __( 'Once Monthly (BLT Optimized)', 'blt-optimized' ) : 'Once Monthly (BLT Optimized)',
		);
	}
	return $schedules;
}
add_filter( 'cron_schedules', 'blt_optimized_cron_schedules' );

add_action( 'plugins_loaded', array( 'BLT_Optimized', 'instance' ) );

// After the modules exist (they are booted from the constructor at
// plugins_loaded priority 10) and before anything can use what they install.
add_action( 'plugins_loaded', array( 'BLT_Optimized', 'maybe_upgrade' ), 11 );
