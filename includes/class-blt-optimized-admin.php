<?php
/**
 * Admin pages, AJAX handlers, and exports.
 *
 * @package BLT_Optimized
 */

defined( 'ABSPATH' ) || exit;

/**
 * All admin surface area. Every AJAX/export handler checks manage_options
 * plus a nonce; nothing destructive is reachable via GET.
 */
class BLT_Optimized_Admin {

	const NONCE_ACTION = 'blt_optimized_admin';
	const CAPABILITY   = 'manage_options';

	/**
	 * Plugin core.
	 *
	 * @var BLT_Optimized
	 */
	private $plugin;

	/**
	 * Performance scan screens (Performance Scan, Page Profiler, Speed Tweaks).
	 *
	 * @var BLT_Optimized_Perf_Admin
	 */
	public $perf;

	/**
	 * Monitoring screen (sampled slow queries and requests, alerts).
	 *
	 * @var BLT_Optimized_Monitor_Admin
	 */
	public $monitor;

	/**
	 * Plugins screen (what each plugin costs).
	 *
	 * @var BLT_Optimized_Plugins_Admin
	 */
	public $plugins;

	/**
	 * Cloudflare screen (zone connection, cache, edge settings).
	 *
	 * @var BLT_Optimized_Cloudflare_Admin
	 */
	public $cloudflare;

	/**
	 * Constructor.
	 *
	 * @param BLT_Optimized $plugin Plugin core.
	 */
	public function __construct( BLT_Optimized $plugin ) {
		$this->plugin = $plugin;
		$this->perf   = new BLT_Optimized_Perf_Admin( $plugin, $this );

		$this->monitor    = new BLT_Optimized_Monitor_Admin( $plugin, $this );
		$this->plugins    = new BLT_Optimized_Plugins_Admin( $plugin, $this );
		$this->cloudflare = new BLT_Optimized_Cloudflare_Admin( $plugin, $this );

		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_init', array( $this, 'maybe_dismiss_images_hint' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_notices', array( $this, 'render_images_hint' ) );
		add_action( 'admin_notices', array( $this, 'render_updater_missing_notice' ) );

		$ajax = array(
			'scan_start'      => 'ajax_scan_start',
			'scan_tick'       => 'ajax_scan_tick',
			'scan_status'     => 'ajax_scan_status',
			'scan_cancel'     => 'ajax_scan_cancel',
			'scan_results'    => 'ajax_scan_results',
			'cleanup_preview' => 'ajax_cleanup_preview',
			'cleanup_execute' => 'ajax_cleanup_execute',
			'db_overview'     => 'ajax_db_overview',
			'optimize_tables' => 'ajax_optimize_tables',
		);
		foreach ( $ajax as $action => $method ) {
			add_action( 'wp_ajax_blt_optimized_' . $action, array( $this, $method ) );
		}

		add_action( 'admin_post_blt_optimized_export_scan_csv', array( $this, 'export_scan_csv' ) );
		add_action( 'admin_post_blt_optimized_export_audit_csv', array( $this, 'export_audit_csv' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Menu + assets                                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * The plugin's pages, in tab order: slug => [ label, renderer callable ].
	 *
	 * Keep the order in step with nav_tabs().
	 *
	 * @return array
	 */
	private function pages() {
		return array(
			'blt-optimized'                      => array( __( 'Performance Scan', 'blt-optimized' ), array( $this, 'render_perf_page' ) ),
			'blt-optimized-profiler'             => array( __( 'Page Profiler', 'blt-optimized' ), array( $this, 'render_profiler_page' ) ),
			BLT_Optimized_Monitor_Admin::SLUG    => array( BLT_Optimized_Monitor_Admin::label(), array( $this->monitor, 'render_page' ) ),
			'blt-optimized-tweaks'               => array( __( 'Speed Tweaks', 'blt-optimized' ), array( $this, 'render_tweaks_page' ) ),
			BLT_Optimized_Plugins_Admin::SLUG    => array( BLT_Optimized_Plugins_Admin::label(), array( $this->plugins, 'render_page' ) ),
			BLT_Optimized_Cloudflare_Admin::SLUG => array( BLT_Optimized_Cloudflare_Admin::label(), array( $this->cloudflare, 'render_page' ) ),
			'blt-optimized-disk'                 => array( __( 'Disk Usage', 'blt-optimized' ), array( $this, 'render_scan_page' ) ),
			'blt-optimized-cleanup'              => array( __( 'Database Cleanup', 'blt-optimized' ), array( $this, 'render_cleanup_page' ) ),
			'blt-optimized-db'                   => array( __( 'DB Optimization', 'blt-optimized' ), array( $this, 'render_db_page' ) ),
			'blt-optimized-audit'                => array( __( 'Audit Log', 'blt-optimized' ), array( $this, 'render_audit_page' ) ),
			'blt-optimized-settings'             => array( __( 'Settings', 'blt-optimized' ), array( $this, 'render_settings_page' ) ),
		);
	}

	/**
	 * Register the admin menu. The plugin can live as its own top-level menu,
	 * under the Tools menu, or both — controlled from Settings. When only the
	 * Tools entry is shown, the sub-pages are registered as hidden-but-loadable
	 * pages and reached through the in-page tab navigation.
	 */
	public function register_menu() {
		$settings   = BLT_Optimized::get_settings();
		$show_top   = ! empty( $settings['show_top_menu'] );
		$show_tools = ! empty( $settings['show_tools_menu'] );

		// Never leave the user with no way to reach the plugin.
		if ( ! $show_top && ! $show_tools ) {
			$show_top = true;
		}

		$pages = $this->pages();

		if ( $show_top ) {
			add_menu_page(
				__( 'BLT Optimized', 'blt-optimized' ),
				__( 'BLT Optimized', 'blt-optimized' ),
				self::CAPABILITY,
				'blt-optimized',
				array( $this, 'render_perf_page' ),
				BLT_Family_Brand::menu_icon( BLT_OPTIMIZED_DIR ),
				81
			);

			// WordPress paints an SVG icon_url as a background image and never
			// recolours it, so — unlike a dashicon — it cannot brighten on hover
			// or while the section is open. This restores that.
			add_action( 'admin_head', array( $this, 'print_menu_icon_style' ) );

			foreach ( $pages as $slug => $page ) {
				add_submenu_page( 'blt-optimized', $page[0], $page[0], self::CAPABILITY, $slug, $page[1] );
			}
		}

		if ( $show_tools ) {
			// One entry under Tools opens the tabbed interface.
			add_management_page(
				__( 'BLT Optimized', 'blt-optimized' ),
				__( 'BLT Optimized', 'blt-optimized' ),
				self::CAPABILITY,
				'blt-optimized',
				array( $this, 'render_perf_page' )
			);

			// If the top-level menu isn't shown, the remaining pages still need
			// to be registered so they load; keep them out of every menu.
			if ( ! $show_top ) {
				foreach ( $pages as $slug => $page ) {
					if ( 'blt-optimized' === $slug ) {
						continue;
					}
					add_submenu_page( '', $page[0], $page[0], self::CAPABILITY, $slug, $page[1] );
				}
			}
		}
	}

	/**
	 * Brighten the BLT mark in the admin menu on hover / while open.
	 *
	 * Hooked from register_menu() only when the top-level menu is registered.
	 *
	 * @return void
	 */
	public function print_menu_icon_style() {
		BLT_Family_Brand::print_menu_icon_style( 'blt-optimized' );
	}

	/**
	 * The tab strip, as slug => label.
	 *
	 * Exposed through the `blt_optimized_nav_tabs` filter so optional modules
	 * (e.g. the image optimizer) can append their own pages without the core
	 * plugin needing any knowledge of them — the disk/DB core stays standalone.
	 *
	 * @return array<string,string>
	 */
	public static function nav_tabs() {
		$tabs = array(
			'blt-optimized'                      => __( 'Performance Scan', 'blt-optimized' ),
			'blt-optimized-profiler'             => __( 'Page Profiler', 'blt-optimized' ),
			BLT_Optimized_Monitor_Admin::SLUG    => BLT_Optimized_Monitor_Admin::label(),
			'blt-optimized-tweaks'               => __( 'Speed Tweaks', 'blt-optimized' ),
			BLT_Optimized_Plugins_Admin::SLUG    => BLT_Optimized_Plugins_Admin::label(),
			BLT_Optimized_Cloudflare_Admin::SLUG => BLT_Optimized_Cloudflare_Admin::label(),
			'blt-optimized-disk'                 => __( 'Disk Usage', 'blt-optimized' ),
			'blt-optimized-cleanup'              => __( 'Database Cleanup', 'blt-optimized' ),
			'blt-optimized-db'                   => __( 'DB Optimization', 'blt-optimized' ),
			'blt-optimized-audit'                => __( 'Audit Log', 'blt-optimized' ),
			'blt-optimized-settings'             => __( 'Settings', 'blt-optimized' ),
		);

		/**
		 * Filter the BLT Optimized admin tab strip.
		 *
		 * @param array<string,string> $tabs Page slug => tab label, in tab order.
		 */
		return apply_filters( 'blt_optimized_nav_tabs', $tabs );
	}

	/**
	 * Render the shared tab navigation. Public + static so the optional image
	 * module's pages (a separate class) can render the same strip.
	 *
	 * @param string $current Slug of the active page.
	 * @return void
	 */
	public static function render_tabs( $current ) {
		echo '<nav class="blt-settings-tabs blt-nav-tabs">';
		foreach ( self::nav_tabs() as $slug => $label ) {
			$url    = menu_page_url( $slug, false );
			$active = ( $slug === $current ) ? ' is-active' : '';
			printf(
				'<a href="%1$s" class="blt-settings-tab%2$s">%3$s</a>',
				esc_url( $url ),
				esc_attr( $active ),
				esc_html( $label )
			);
		}
		echo '</nav>';
	}

	/**
	 * Render the shared tab navigation used across every plugin page.
	 *
	 * @param string $current Slug of the active page.
	 */
	private function render_nav_tabs( $current ) {
		self::render_tabs( $current );
	}

	/* ------------------------------------------------------------------ */
	/* Image module discoverability                                        */
	/* ------------------------------------------------------------------ */

	/**
	 * Warn when the bundled update checker is missing.
	 *
	 * Without it the plugin still works but never learns about a new release,
	 * so a site can sit on an old version indefinitely with no sign anything
	 * is wrong. It goes missing when the plugin was installed from GitHub's
	 * "Source code" archive of a release older than 1.4, or from an
	 * incomplete upload. Shown to administrators on the Plugins screen and on
	 * this plugin's own screens.
	 *
	 * @return void
	 */
	public function render_updater_missing_notice() {
		if ( file_exists( BLT_OPTIMIZED_DIR . 'plugin-update-checker/plugin-update-checker.php' ) || ! current_user_can( 'update_plugins' ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen ? (string) $screen->id : '';
		if ( 'plugins' !== $id && false === strpos( $id, 'blt-optimized' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p><strong>%1$s</strong> %2$s <a href="%3$s" target="_blank" rel="noopener noreferrer">%4$s</a></p></div>',
			esc_html__( 'BLT Optimized cannot update itself.', 'blt-optimized' ),
			esc_html__( 'This copy is missing its update checker, so it will never be told about a new version. Install the plugin zip attached to the latest release over this copy to fix it; your settings and data are kept.', 'blt-optimized' ),
			esc_url( 'https://github.com/S-FX-com/BLT-Optimized/releases/latest' ),
			esc_html__( 'Open the latest release', 'blt-optimized' )
		);
	}

	/**
	 * User-meta key recording that the current user dismissed the hint.
	 */
	const IMAGES_HINT_META = 'blt_optimized_images_hint_dismissed';

	/**
	 * Point admins at the optional image-optimization module.
	 *
	 * The module ships with the plugin but stays off by default (so the disk/DB
	 * core keeps its zero-dependency guarantee). Without a nudge it's easy to
	 * miss, so surface a one-time notice on the plugin's own screens linking
	 * straight to the toggle. Shown only when the module is off and the notice
	 * has not been dismissed.
	 *
	 * @return void
	 */
	public function render_images_hint() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$settings = BLT_Optimized::get_settings();
		if ( ! empty( $settings['enable_images'] ) ) {
			return; // Module already on.
		}

		$screen = get_current_screen();
		if ( ! $screen || false === strpos( (string) $screen->id, 'blt-optimized' ) ) {
			return; // Only on our own pages.
		}

		if ( get_user_meta( get_current_user_id(), self::IMAGES_HINT_META, true ) ) {
			return; // Previously dismissed.
		}

		$settings_url = admin_url( 'admin.php?page=blt-optimized-settings' );
		$dismiss_url  = wp_nonce_url(
			add_query_arg( 'blt_optimized_dismiss_images_hint', '1' ),
			'blt_optimized_dismiss_images_hint'
		);
		?>
		<div class="notice notice-info">
			<p>
				<strong><?php esc_html_e( 'BLT Optimized', 'blt-optimized' ); ?></strong> —
				<?php esc_html_e( 'This plugin includes an optional image-optimization module (compress + WebP via a self-hosted Cloudflare Worker). It is off by default.', 'blt-optimized' ); ?>
			</p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( $settings_url ); ?>">
					<?php esc_html_e( 'Enable image optimization', 'blt-optimized' ); ?>
				</a>
				<a class="button-link" href="<?php echo esc_url( $dismiss_url ); ?>" style="margin-left:8px;">
					<?php esc_html_e( 'Dismiss', 'blt-optimized' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * Persist dismissal of the image-module hint for the current user.
	 *
	 * @return void
	 */
	public function maybe_dismiss_images_hint() {
		if ( empty( $_GET['blt_optimized_dismiss_images_hint'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified below.
			return;
		}

		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		check_admin_referer( 'blt_optimized_dismiss_images_hint' );

		update_user_meta( get_current_user_id(), self::IMAGES_HINT_META, 1 );

		wp_safe_redirect( remove_query_arg( array( 'blt_optimized_dismiss_images_hint', '_wpnonce' ) ) );
		exit;
	}

	/**
	 * Enqueue admin assets on our pages only.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( false === strpos( $hook_suffix, 'blt-optimized' ) ) {
			return;
		}

		// Shared BLT design system. Loaded on this plugin's own screens only,
		// and declared as a dependency of the page stylesheet so the
		// page-specific rules always cascade last.
		wp_enqueue_style( 'blt-optimized-design-system', BLT_OPTIMIZED_URL . 'assets/css/blt-design-system.css', array(), BLT_OPTIMIZED_VERSION );

		wp_enqueue_style( 'blt-optimized-admin', BLT_OPTIMIZED_URL . 'assets/admin.css', array( 'blt-optimized-design-system' ), BLT_OPTIMIZED_VERSION );
		wp_enqueue_script( 'blt-optimized-admin', BLT_OPTIMIZED_URL . 'assets/admin.js', array( 'jquery' ), BLT_OPTIMIZED_VERSION, true );

		wp_localize_script(
			'blt-optimized-admin',
			'bltOptimized',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( self::NONCE_ACTION ),
				'i18n'    => array(
					'scanning'      => __( 'Scanning…', 'blt-optimized' ),
					'scanComplete'  => __( 'Scan complete.', 'blt-optimized' ),
					'scanCancelled' => __( 'Scan cancelled.', 'blt-optimized' ),
					'confirmRun'    => __( 'Run this cleanup? Rows shown in the preview will be permanently deleted.', 'blt-optimized' ),
					'backupAck'     => __( 'I understand this permanently deletes data and I have a recent backup of this site.', 'blt-optimized' ),
					'backupTitle'   => __( 'Before your first deletion', 'blt-optimized' ),
					'error'         => __( 'Request failed. Please try again.', 'blt-optimized' ),
					'noItems'       => __( 'Nothing found — already clean.', 'blt-optimized' ),
					'innodbWarn'    => __( 'Large InnoDB table: OPTIMIZE will rebuild it and briefly lock writes. Continue?', 'blt-optimized' ),
				),
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Settings                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Register settings.
	 */
	public function register_settings() {
		register_setting(
			'blt_optimized_settings_group',
			BLT_Optimized::OPTION_SETTINGS,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
			)
		);
	}

	/**
	 * Sanitize settings input.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public function sanitize_settings( $input ) {
		$input = is_array( $input ) ? $input : array();
		$clean = BLT_Optimized::get_settings();

		if ( isset( $input['scan_schedule'] ) && in_array( $input['scan_schedule'], array( 'disabled', 'weekly', 'monthly' ), true ) ) {
			$clean['scan_schedule'] = $input['scan_schedule'];
		}
		if ( isset( $input['revision_retention'] ) ) {
			$clean['revision_retention'] = max( 0, min( 100, (int) $input['revision_retention'] ) );
		}
		if ( isset( $input['trash_age_days'] ) ) {
			$clean['trash_age_days'] = max( 0, min( 365, (int) $input['trash_age_days'] ) );
		}
		if ( isset( $input['exclusions'] ) ) {
			$clean['exclusions'] = sanitize_textarea_field( $input['exclusions'] );
		}

		// Menu location toggles are checkboxes: present means on.
		$clean['show_top_menu']   = empty( $input['show_top_menu'] ) ? 0 : 1;
		$clean['show_tools_menu'] = empty( $input['show_tools_menu'] ) ? 0 : 1;

		// Optional image-optimization module.
		$clean['enable_images'] = empty( $input['enable_images'] ) ? 0 : 1;

		// Performance scan: built-in lab test, opt-in PageSpeed Insights, extra URLs.
		$clean['enable_lab'] = empty( $input['enable_lab'] ) ? 0 : 1;
		$clean['enable_psi'] = empty( $input['enable_psi'] ) ? 0 : 1;
		if ( isset( $input['psi_api_key'] ) ) {
			$clean['psi_api_key'] = preg_replace( '/[^A-Za-z0-9_\-]/', '', (string) $input['psi_api_key'] );
		}
		if ( isset( $input['audit_urls'] ) ) {
			$clean['audit_urls'] = $this->sanitize_audit_urls( $input['audit_urls'] );
		}

		// Guarantee the plugin stays reachable from at least one menu.
		if ( ! $clean['show_top_menu'] && ! $clean['show_tools_menu'] ) {
			$clean['show_top_menu'] = 1;
		}

		return $clean;
	}

	/**
	 * Keep only absolute http(s) URLs on this site, one per line, max 5
	 * (the scan profiles at most 8 pages, automatic samples included).
	 *
	 * @param string $raw Textarea input.
	 * @return string
	 */
	private function sanitize_audit_urls( $raw ) {
		$urls = array();
		foreach ( preg_split( '/[\r\n]+/', (string) $raw ) as $line ) {
			$url = esc_url_raw( trim( $line ), array( 'http', 'https' ) );
			if ( '' !== $url && BLT_Optimized_Components::is_local_host( BLT_Optimized_Components::url_host( $url ) ) && '' !== BLT_Optimized_Components::url_host( $url ) ) {
				$urls[] = $url;
			}
		}
		return implode( "\n", array_slice( array_unique( $urls ), 0, 5 ) );
	}

	/* ------------------------------------------------------------------ */
	/* AJAX: scanning                                                      */
	/* ------------------------------------------------------------------ */

	/**
	 * Verify capability + nonce for AJAX requests. Public so the performance
	 * screens share the same gate.
	 */
	public function verify_ajax() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'blt-optimized' ) ), 403 );
		}
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );
	}

	/**
	 * Start a manual scan.
	 */
	public function ajax_scan_start() {
		$this->verify_ajax();
		$result = $this->plugin->scanner->start_scan( 'manual' );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		wp_send_json_success( $this->scan_progress( $result ) );
	}

	/**
	 * Process one tick interactively (the open admin page drives the scan;
	 * background cron/Action Scheduler picks it up if the page closes).
	 */
	public function ajax_scan_tick() {
		$this->verify_ajax();
		$state = $this->plugin->scanner->process_tick();
		wp_send_json_success( $this->scan_progress( $state ) );
	}

	/**
	 * Current scan status.
	 */
	public function ajax_scan_status() {
		$this->verify_ajax();
		wp_send_json_success( $this->scan_progress( $this->plugin->scanner->get_state() ) );
	}

	/**
	 * Cancel the running scan.
	 */
	public function ajax_scan_cancel() {
		$this->verify_ajax();
		$this->plugin->scanner->cancel_scan();
		wp_send_json_success( $this->scan_progress( $this->plugin->scanner->get_state() ) );
	}

	/**
	 * Results payload for the tree UI.
	 */
	public function ajax_scan_results() {
		$this->verify_ajax();
		$scanner = $this->plugin->scanner;
		wp_send_json_success(
			array(
				'summary'  => $scanner->get_last_scan(),
				'rows'     => array_map( array( $this, 'format_row' ), $scanner->get_results() ),
				'topHogs'  => array_map( array( $this, 'format_row' ), $scanner->get_top_hogs( 20 ) ),
				'topFiles' => array_map(
					static function ( $file ) {
						return array(
							'path'       => $file['path'],
							'bytes'      => (int) $file['bytes'],
							'bytesHuman' => size_format( (int) $file['bytes'] ),
						);
					},
					$scanner->get_top_files( 20 )
				),
				'labels'   => $this->flag_labels(),
			)
		);
	}

	/**
	 * Compact progress payload.
	 *
	 * @param array $state Scanner state.
	 * @return array
	 */
	private function scan_progress( $state ) {
		return array(
			'status'      => $state['status'],
			'dirsScanned' => (int) $state['dirs_scanned'],
			'queueLength' => count( (array) $state['queue'] ),
			'bytesSeen'   => (int) $state['bytes_seen'],
			'bytesHuman'  => size_format( (int) $state['bytes_seen'] ),
			'method'      => $state['method'],
		);
	}

	/**
	 * Format a scan row for the client.
	 *
	 * @param array $row DB row.
	 * @return array
	 */
	private function format_row( $row ) {
		return array(
			'path'      => $row['path'],
			'parent'    => isset( $row['parent_path'] ) ? $row['parent_path'] : '',
			'type'      => $row['item_type'],
			'depth'     => (int) $row['depth'],
			'bytes'     => (int) $row['size_bytes'],
			'bytesHuman' => size_format( (int) $row['size_bytes'] ),
			'files'     => (int) $row['file_count'],
			'flags'     => array_filter( explode( ',', (string) $row['flags'] ) ),
		);
	}

	/**
	 * Human labels for flag slugs (signatures + built-in detections).
	 *
	 * @return array
	 */
	private function flag_labels() {
		$labels = array(
			'orphaned-plugin-folder' => __( 'Orphaned plugin folder (no installed plugin matches — likely FTP-deleted)', 'blt-optimized' ),
			'inactive-theme'         => __( 'Inactive theme', 'blt-optimized' ),
			'log-file'               => __( 'Growing log file', 'blt-optimized' ),
			'archive-file'           => __( 'Backup/archive file', 'blt-optimized' ),
			'large-file'             => __( 'Unusually large file', 'blt-optimized' ),
		);
		foreach ( $this->plugin->scanner->get_signatures() as $signature ) {
			$labels[ $signature['slug'] ] = $signature['label'];
		}
		return $labels;
	}

	/* ------------------------------------------------------------------ */
	/* AJAX: cleanup                                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * Preview all cleanup categories (dry run — the default state).
	 */
	public function ajax_cleanup_preview() {
		$this->verify_ajax();

		$cleaner    = $this->plugin->cleaner;
		$categories = $cleaner->get_categories();
		$requested  = isset( $_POST['category'] ) ? sanitize_key( wp_unslash( $_POST['category'] ) ) : '';

		$payload = array();
		foreach ( $categories as $id => $category ) {
			if ( $requested && $requested !== $id ) {
				continue;
			}
			$preview = $cleaner->preview( $id );
			if ( is_wp_error( $preview ) ) {
				continue;
			}
			$payload[ $id ] = array(
				'label'       => $category['label'],
				'description' => $category['description'],
				'flagOnly'    => ! empty( $category['flag_only'] ),
				'count'       => $preview['count'],
				'bytes'       => $preview['bytes'],
				'bytesHuman'  => size_format( $preview['bytes'] ),
				'items'       => isset( $preview['items'] ) ? $preview['items'] : null,
				'notes'       => isset( $preview['notes'] ) ? $preview['notes'] : '',
			);
		}

		wp_send_json_success( array( 'categories' => $payload, 'backupAcked' => $this->backup_acked() ) );
	}

	/**
	 * Execute a cleanup category. Requires the backup acknowledgment once
	 * per user session before the first deletion.
	 */
	public function ajax_cleanup_execute() {
		$this->verify_ajax();

		$category = isset( $_POST['category'] ) ? sanitize_key( wp_unslash( $_POST['category'] ) ) : '';

		$this->ensure_backup_ack();

		$result = $this->plugin->cleaner->execute( $category );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				'rows'       => $result['rows'],
				'bytes'      => $result['bytes'],
				'bytesHuman' => size_format( $result['bytes'] ),
			)
		);
	}

	/**
	 * Require the once-per-session backup acknowledgement before a deletion.
	 * Records it when this request carries `backup_ack`; otherwise ends the
	 * request with a `backup_ack_required` JSON error. Call after verify_ajax().
	 *
	 * @return void
	 */
	public function ensure_backup_ack() {
		if ( $this->backup_acked() ) {
			return;
		}
		if ( empty( $_POST['backup_ack'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Callers run verify_ajax() first.
			wp_send_json_error(
				array(
					'code'    => 'backup_ack_required',
					'message' => __( 'Please acknowledge that you have a recent backup before running deletions.', 'blt-optimized' ),
				)
			);
		}
		set_transient( $this->backup_ack_key(), 1, 12 * HOUR_IN_SECONDS );
		$this->plugin->audit_log->log( 'backup_acknowledged', __( 'User acknowledged having a recent backup before bulk deletion.', 'blt-optimized' ) );
	}

	/**
	 * Whether the current user has acknowledged the backup prompt recently.
	 *
	 * @return bool
	 */
	public function backup_acked() {
		return (bool) get_transient( $this->backup_ack_key() );
	}

	/**
	 * Transient key for the backup acknowledgment.
	 *
	 * @return string
	 */
	private function backup_ack_key() {
		return 'blt_optimized_backup_ack_' . get_current_user_id();
	}

	/* ------------------------------------------------------------------ */
	/* AJAX: DB optimization                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Table stats + autoload audit + MyISAM flags.
	 */
	public function ajax_db_overview() {
		$this->verify_ajax();
		$optimizer = $this->plugin->db_optimizer;
		$stats     = $optimizer->get_table_stats();

		wp_send_json_success(
			array(
				'dbBytes'      => $optimizer->get_db_size(),
				'dbBytesHuman' => size_format( $optimizer->get_db_size() ),
				'tables'       => array_map(
					static function ( $table ) {
						$table['bytesHuman']    = size_format( $table['bytes'] );
						$table['dataFreeHuman'] = size_format( $table['data_free'] );
						return $table;
					},
					$stats
				),
				'autoload'     => $optimizer->autoload_audit( 20 ),
				'myisamCount'  => count( $optimizer->myisam_tables() ),
			)
		);
	}

	/**
	 * Run OPTIMIZE TABLE on selected tables, returning a before/after summary.
	 */
	public function ajax_optimize_tables() {
		$this->verify_ajax();

		$tables = isset( $_POST['tables'] ) ? (array) wp_unslash( $_POST['tables'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$tables = array_map( 'sanitize_text_field', $tables );
		if ( empty( $tables ) ) {
			wp_send_json_error( array( 'message' => __( 'No tables selected.', 'blt-optimized' ) ) );
		}

		$before = $this->plugin->db_optimizer->summary_snapshot();
		$result = $this->plugin->db_optimizer->optimize_tables( $tables );
		$after  = $this->plugin->db_optimizer->summary_snapshot();

		wp_send_json_success(
			array(
				'optimized'   => $result['optimized'],
				'skipped'     => $result['skipped'],
				'beforeBytes' => $result['before_bytes'],
				'afterBytes'  => $result['after_bytes'],
				'beforeHuman' => size_format( $result['before_bytes'] ),
				'afterHuman'  => size_format( $result['after_bytes'] ),
				'before'      => $before,
				'after'       => $after,
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Exports (admin-post, nonce-verified)                                */
	/* ------------------------------------------------------------------ */

	/**
	 * Export the last scan as CSV.
	 */
	public function export_scan_csv() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'blt-optimized' ) );
		}
		check_admin_referer( self::NONCE_ACTION );

		$rows = $this->plugin->scanner->get_results();

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="blt-optimized-disk-scan-' . gmdate( 'Ymd-His' ) . '.csv"' );

		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fputcsv( $out, array( 'path', 'type', 'depth', 'size_bytes', 'size_human', 'file_count', 'flags', 'scanned_at_utc' ), ',', '"', '\\' );
		foreach ( $rows as $row ) {
			fputcsv(
				$out,
				array(
					$row['path'],
					$row['item_type'],
					$row['depth'],
					$row['size_bytes'],
					size_format( (int) $row['size_bytes'] ),
					$row['file_count'],
					$row['flags'],
					$row['scanned_at'],
				),
				',',
				'"',
				'\\'
			);
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/**
	 * Export the audit log as CSV.
	 */
	public function export_audit_csv() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'blt-optimized' ) );
		}
		check_admin_referer( self::NONCE_ACTION );
		$this->plugin->audit_log->export_csv();
	}

	/* ------------------------------------------------------------------ */
	/* Page renderers                                                      */
	/* ------------------------------------------------------------------ */

	/**
	 * Print the BLT mark for a page header.
	 *
	 * @return void
	 */
	private function brand_mark() {
		// Pre-built, KSES-sanitized SVG from the shared brand helper.
		echo BLT_Family_Brand::inline_mark( BLT_OPTIMIZED_DIR ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Performance Scan page (the plugin's landing screen).
	 */
	public function render_perf_page() {
		$this->perf->render_perf_page();
	}

	/**
	 * Page Profiler page.
	 */
	public function render_profiler_page() {
		$this->perf->render_profiler_page();
	}

	/**
	 * Speed Tweaks page.
	 */
	public function render_tweaks_page() {
		$this->perf->render_tweaks_page();
	}

	/**
	 * Disk usage page.
	 */
	public function render_scan_page() {
		$summary = $this->plugin->scanner->get_last_scan();
		$du      = $this->plugin->scanner->du_available();
		$export  = wp_nonce_url( admin_url( 'admin-post.php?action=blt_optimized_export_scan_csv' ), self::NONCE_ACTION );
		?>
		<div class="wrap blt-ui blt-ui-wide blt-optimized-wrap">
			<div class="blt-admin-page-header">
				<h1>
					<?php $this->brand_mark(); ?>
					<?php esc_html_e( 'BLT Optimized — Disk Usage', 'blt-optimized' ); ?>
				</h1>
				<div class="blt-admin-page-actions">
					<button type="button" class="button button-primary" id="blt-scan-start"><?php esc_html_e( 'Scan Now', 'blt-optimized' ); ?></button>
					<button type="button" class="button" id="blt-scan-cancel" style="display:none;"><?php esc_html_e( 'Cancel', 'blt-optimized' ); ?></button>
					<?php if ( $summary ) : ?>
						<a class="button" href="<?php echo esc_url( $export ); ?>"><?php esc_html_e( 'Export CSV', 'blt-optimized' ); ?></a>
					<?php endif; ?>
					<span id="blt-scan-progress" class="blt-scan-status"></span>
				</div>
			</div>
			<?php $this->render_nav_tabs( 'blt-optimized-disk' ); ?>
			<p class="description">
				<?php esc_html_e( 'Folder-by-folder breakdown of wp-content, with known space hogs flagged. wp-admin and wp-includes are reported as single reference figures.', 'blt-optimized' ); ?>
				<?php if ( $du ) : ?>
					<em><?php esc_html_e( 'Scan method: du (fast).', 'blt-optimized' ); ?></em>
				<?php else : ?>
					<em><?php esc_html_e( 'Scan method: PHP fallback (exec() unavailable on this host).', 'blt-optimized' ); ?></em>
				<?php endif; ?>
			</p>

			<div id="blt-scan-summary" class="blt-stats"></div>

			<div class="blt-columns">
				<div class="blt-col-main">
					<div class="blt-card">
						<div class="blt-card-header">
							<h2><?php esc_html_e( 'Folder tree', 'blt-optimized' ); ?></h2>
						</div>
						<div id="blt-tree" class="blt-card-body blt-tree"><p class="description"><?php echo $summary ? esc_html__( 'Loading…', 'blt-optimized' ) : esc_html__( 'No scan yet. Click "Scan Now" to run the first scan.', 'blt-optimized' ); ?></p></div>
					</div>
				</div>
				<div class="blt-col-side">
					<div class="blt-card">
						<div class="blt-card-header">
							<h2><?php esc_html_e( 'Top 20 space hogs', 'blt-optimized' ); ?></h2>
						</div>
						<div id="blt-top-hogs" class="blt-card-body"></div>
					</div>

					<div class="blt-card">
						<div class="blt-card-header">
							<h2><?php esc_html_e( 'Top 20 largest files', 'blt-optimized' ); ?></h2>
							<p><?php esc_html_e( 'The single biggest individual files found during the scan — regardless of folder.', 'blt-optimized' ); ?></p>
						</div>
						<div id="blt-top-files" class="blt-card-body"></div>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Database cleanup page.
	 */
	public function render_cleanup_page() {
		?>
		<div class="wrap blt-ui blt-ui-wide blt-optimized-wrap">
			<div class="blt-admin-page-header">
				<h1>
					<?php $this->brand_mark(); ?>
					<?php esc_html_e( 'BLT Optimized — Database Cleanup', 'blt-optimized' ); ?>
				</h1>
			</div>
			<?php $this->render_nav_tabs( 'blt-optimized-cleanup' ); ?>
			<p class="description"><?php esc_html_e( 'Everything below is a dry-run preview by default. Nothing is deleted until you explicitly run a category, and every run is written to the audit log.', 'blt-optimized' ); ?></p>
			<div class="blt-card">
				<div class="blt-toolbar blt-cleanup-toolbar">
					<select id="blt-cleanup-bulk-action" class="blt-bulk-action">
						<option value=""><?php esc_html_e( 'Bulk actions', 'blt-optimized' ); ?></option>
						<option value="clean"><?php esc_html_e( 'Clean up', 'blt-optimized' ); ?></option>
					</select>
					<button type="button" class="button" id="blt-cleanup-bulk-apply"><?php esc_html_e( 'Apply', 'blt-optimized' ); ?></button>
					<span class="blt-toolbar-spacer"></span>
					<button type="button" class="button button-primary" id="blt-cleanup-refresh"><?php esc_html_e( 'Refresh previews', 'blt-optimized' ); ?></button>
				</div>
				<div id="blt-cleanup-list" class="blt-card-body"><p class="description"><?php esc_html_e( 'Loading previews…', 'blt-optimized' ); ?></p></div>
			</div>
		</div>
		<?php
	}

	/**
	 * DB optimization page.
	 */
	public function render_db_page() {
		?>
		<div class="wrap blt-ui blt-ui-wide blt-optimized-wrap">
			<div class="blt-admin-page-header">
				<h1>
					<?php $this->brand_mark(); ?>
					<?php esc_html_e( 'BLT Optimized — Database Optimization', 'blt-optimized' ); ?>
				</h1>
			</div>
			<?php $this->render_nav_tabs( 'blt-optimized-db' ); ?>
			<div id="blt-db-summary" class="blt-stats"></div>

			<div class="blt-card blt-stack-top">
				<div class="blt-card-header">
					<h2><?php esc_html_e( 'Autoloaded options', 'blt-optimized' ); ?></h2>
					<p><?php esc_html_e( 'Autoloaded options are read on every single request. A bloated autoload set is the most common cause of slow wp-admin. Options over 100 KB are flagged.', 'blt-optimized' ); ?></p>
				</div>
				<div id="blt-autoload" class="blt-card-body"></div>
			</div>

			<div class="blt-card">
				<div class="blt-card-header">
					<h2><?php esc_html_e( 'Tables', 'blt-optimized' ); ?></h2>
					<p><?php esc_html_e( 'MyISAM tables benefit most from OPTIMIZE. OPTIMIZE on InnoDB rebuilds the table and briefly locks it — large InnoDB tables warn before running. Remaining MyISAM tables are flagged for InnoDB conversion.', 'blt-optimized' ); ?></p>
				</div>
				<div class="blt-toolbar">
					<button type="button" class="button button-primary" id="blt-optimize-selected"><?php esc_html_e( 'Optimize selected', 'blt-optimized' ); ?></button>
				</div>
				<div id="blt-tables" class="blt-card-body"><p class="description"><?php esc_html_e( 'Loading…', 'blt-optimized' ); ?></p></div>
			</div>
		</div>
		<?php
	}

	/**
	 * Audit log page.
	 */
	public function render_audit_page() {
		$entries = $this->plugin->audit_log->get_entries( 200 );
		$export  = wp_nonce_url( admin_url( 'admin-post.php?action=blt_optimized_export_audit_csv' ), self::NONCE_ACTION );
		?>
		<div class="wrap blt-ui blt-ui-wide blt-optimized-wrap">
			<div class="blt-admin-page-header">
				<h1>
					<?php $this->brand_mark(); ?>
					<?php esc_html_e( 'BLT Optimized — Audit Log', 'blt-optimized' ); ?>
				</h1>
				<div class="blt-admin-page-actions">
					<a class="button" href="<?php echo esc_url( $export ); ?>"><?php esc_html_e( 'Export CSV', 'blt-optimized' ); ?></a>
				</div>
			</div>
			<?php $this->render_nav_tabs( 'blt-optimized-audit' ); ?>
			<div class="blt-card">
				<?php if ( empty( $entries ) ) : ?>
					<div class="blt-card-body">
						<div class="blt-empty">
							<span class="blt-empty-title"><?php esc_html_e( 'No entries yet', 'blt-optimized' ); ?></span>
							<span><?php esc_html_e( 'Cleanup and optimization runs are recorded here.', 'blt-optimized' ); ?></span>
						</div>
					</div>
				<?php else : ?>
					<table class="widefat striped">
						<thead>
							<tr>
								<th><?php esc_html_e( 'When (UTC)', 'blt-optimized' ); ?></th>
								<th><?php esc_html_e( 'Action', 'blt-optimized' ); ?></th>
								<th><?php esc_html_e( 'Details', 'blt-optimized' ); ?></th>
								<th><?php esc_html_e( 'Reclaimed', 'blt-optimized' ); ?></th>
								<th><?php esc_html_e( 'Rows', 'blt-optimized' ); ?></th>
								<th><?php esc_html_e( 'User', 'blt-optimized' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $entries as $entry ) : ?>
								<?php $user = get_userdata( (int) $entry['user_id'] ); ?>
								<tr>
									<td><?php echo esc_html( $entry['created_at'] ); ?></td>
									<td><code><?php echo esc_html( $entry['action'] ); ?></code></td>
									<td><?php echo esc_html( $entry['details'] ); ?></td>
									<td><?php echo esc_html( $entry['bytes_reclaimed'] > 0 ? size_format( (int) $entry['bytes_reclaimed'] ) : '—' ); ?></td>
									<td><?php echo esc_html( number_format_i18n( (int) $entry['rows_affected'] ) ); ?></td>
									<td><?php echo esc_html( $user ? $user->user_login : ( $entry['user_id'] ? '#' . $entry['user_id'] : __( 'system', 'blt-optimized' ) ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Settings page.
	 */
	public function render_settings_page() {
		$settings = BLT_Optimized::get_settings();

		// The update checker is built at global scope in the main plugin file,
		// and is absent on a checkout where plugin-update-checker has not been
		// vendored yet — hence the guards.
		global $blt_optimized_update_checker;
		$last_check = ( isset( $blt_optimized_update_checker ) && is_object( $blt_optimized_update_checker ) )
			? BLT_Family_Updates::last_check_time( $blt_optimized_update_checker )
			: 0;
		?>
		<div class="wrap blt-ui blt-optimized-wrap">
			<div class="blt-admin-page-header">
				<h1>
					<?php $this->brand_mark(); ?>
					<?php esc_html_e( 'BLT Optimized — Settings', 'blt-optimized' ); ?>
				</h1>
			</div>
			<?php $this->render_nav_tabs( 'blt-optimized-settings' ); ?>
			<form method="post" action="options.php">
				<?php settings_fields( 'blt_optimized_settings_group' ); ?>

				<div class="blt-card">
					<div class="blt-card-header">
						<h2><?php esc_html_e( 'Menu location', 'blt-optimized' ); ?></h2>
						<p><?php esc_html_e( 'Choose where BLT Optimized appears in wp-admin. If neither is checked, the top-level menu is kept so the plugin stays reachable.', 'blt-optimized' ); ?></p>
					</div>
					<div class="blt-card-body">
						<div class="blt-toggle-stack">
							<label class="blt-toggle">
								<input type="checkbox" name="<?php echo esc_attr( BLT_Optimized::OPTION_SETTINGS ); ?>[show_top_menu]" value="1" <?php checked( ! empty( $settings['show_top_menu'] ) ); ?> />
								<span class="blt-toggle-track" aria-hidden="true"><span class="blt-toggle-thumb"></span></span>
								<span class="blt-toggle-text">
									<span class="blt-toggle-label"><?php esc_html_e( 'Show top-level admin menu', 'blt-optimized' ); ?></span>
								</span>
							</label>
							<label class="blt-toggle">
								<input type="checkbox" name="<?php echo esc_attr( BLT_Optimized::OPTION_SETTINGS ); ?>[show_tools_menu]" value="1" <?php checked( ! empty( $settings['show_tools_menu'] ) ); ?> />
								<span class="blt-toggle-track" aria-hidden="true"><span class="blt-toggle-thumb"></span></span>
								<span class="blt-toggle-text">
									<span class="blt-toggle-label"><?php esc_html_e( 'Show under the Tools menu', 'blt-optimized' ); ?></span>
								</span>
							</label>
						</div>
					</div>
				</div>

				<div class="blt-card">
					<div class="blt-card-header">
						<h2><?php esc_html_e( 'Image optimization', 'blt-optimized' ); ?></h2>
						<div class="blt-card-header-badges">
							<?php if ( ! empty( $settings['enable_images'] ) ) : ?>
								<span class="blt-badge blt-badge-on"><?php esc_html_e( 'Enabled', 'blt-optimized' ); ?></span>
							<?php else : ?>
								<span class="blt-badge blt-badge-off"><?php esc_html_e( 'Disabled', 'blt-optimized' ); ?></span>
							<?php endif; ?>
						</div>
					</div>
					<div class="blt-card-body">
						<label class="blt-toggle">
							<input type="checkbox" name="<?php echo esc_attr( BLT_Optimized::OPTION_SETTINGS ); ?>[enable_images]" value="1" <?php checked( ! empty( $settings['enable_images'] ) ); ?> />
							<span class="blt-toggle-track" aria-hidden="true"><span class="blt-toggle-thumb"></span></span>
							<span class="blt-toggle-text">
								<span class="blt-toggle-label"><?php esc_html_e( 'Enable the image-optimization module (compress + WebP)', 'blt-optimized' ); ?></span>
								<span class="blt-toggle-desc"><?php esc_html_e( 'Adds Image Optimizer, Image Settings, and Image Log pages to this menu. Requires a self-hosted Cloudflare Worker (configure it under Image Settings). Leaving this off keeps BLT Optimized fully standalone with no external dependency.', 'blt-optimized' ); ?></span>
							</span>
						</label>
					</div>
				</div>

				<div class="blt-card">
					<div class="blt-card-header">
						<h2><?php esc_html_e( 'Performance scan', 'blt-optimized' ); ?></h2>
						<p><?php esc_html_e( 'The performance scan profiles a sample of your pages automatically (front page, a post, a page, an archive, shop pages). Add important pages here so they are always included.', 'blt-optimized' ); ?></p>
					</div>
					<div class="blt-card-body">
						<div class="blt-field">
							<div class="blt-field-label"><label for="blt-audit-urls"><?php esc_html_e( 'Extra pages to scan', 'blt-optimized' ); ?></label></div>
							<div>
								<textarea id="blt-audit-urls" name="<?php echo esc_attr( BLT_Optimized::OPTION_SETTINGS ); ?>[audit_urls]" rows="4" class="large-text code" placeholder="<?php echo esc_attr( home_url( '/contact/' ) ); ?>"><?php echo esc_textarea( $settings['audit_urls'] ); ?></textarea>
								<p class="blt-field-desc"><?php esc_html_e( 'Full URLs on this site, one per line (up to 5). These are always included; automatic samples fill the remaining slots.', 'blt-optimized' ); ?></p>
							</div>
						</div>
						<div class="blt-field">
							<div class="blt-field-label"><?php esc_html_e( 'Lab test', 'blt-optimized' ); ?></div>
							<div>
								<label class="blt-toggle">
									<input type="checkbox" name="<?php echo esc_attr( BLT_Optimized::OPTION_SETTINGS ); ?>[enable_lab]" value="1" <?php checked( ! empty( $settings['enable_lab'] ) ); ?> />
									<span class="blt-toggle-track" aria-hidden="true"><span class="blt-toggle-thumb"></span></span>
									<span class="blt-toggle-text">
										<span class="blt-toggle-label"><?php esc_html_e( 'Measure Core Web Vitals in your browser during scans', 'blt-optimized' ); ?></span>
										<span class="blt-toggle-desc"><?php esc_html_e( 'Loads each scanned page in a frame on the scan screen and reads the browser\'s own performance data: LCP and its element, layout shifts, blocking time per script, render-blocking files, unused CSS and oversized images. No API key or outside service, and it works on local and staging sites. Timings are unthrottled, so they come out faster than PageSpeed\'s simulated phone.', 'blt-optimized' ); ?></span>
									</span>
								</label>
							</div>
						</div>
						<div class="blt-field">
							<div class="blt-field-label"><?php esc_html_e( 'PageSpeed Insights', 'blt-optimized' ); ?></div>
							<div>
								<label class="blt-toggle">
									<input type="checkbox" name="<?php echo esc_attr( BLT_Optimized::OPTION_SETTINGS ); ?>[enable_psi]" value="1" <?php checked( ! empty( $settings['enable_psi'] ) ); ?> />
									<span class="blt-toggle-track" aria-hidden="true"><span class="blt-toggle-thumb"></span></span>
									<span class="blt-toggle-text">
										<span class="blt-toggle-label"><?php esc_html_e( 'Include Google PageSpeed Insights lab data', 'blt-optimized' ); ?></span>
										<span class="blt-toggle-desc"><?php esc_html_e( 'Adds real Lighthouse metrics (LCP, CLS, TBT) and unused-JavaScript/CSS measurements per plugin. Sends your page URLs to Google; the site must be publicly reachable. Off by default.', 'blt-optimized' ); ?></span>
									</span>
								</label>
							</div>
						</div>
						<div class="blt-field">
							<div class="blt-field-label"><label for="blt-psi-key"><?php esc_html_e( 'PageSpeed API key', 'blt-optimized' ); ?></label></div>
							<div>
								<input type="password" autocomplete="off" id="blt-psi-key" name="<?php echo esc_attr( BLT_Optimized::OPTION_SETTINGS ); ?>[psi_api_key]" value="<?php echo esc_attr( $settings['psi_api_key'] ); ?>" class="regular-text" />
								<p class="blt-field-desc">
									<?php esc_html_e( 'Effectively required: Google\'s shared keyless quota is usually exhausted, so requests without a key fail. The key is free and only needs the PageSpeed Insights API enabled.', 'blt-optimized' ); ?>
									<a href="https://developers.google.com/speed/docs/insights/v5/get-started" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Get a free key', 'blt-optimized' ); ?></a>
								</p>
							</div>
						</div>
					</div>
				</div>

				<div class="blt-card">
					<div class="blt-card-header">
						<h2><?php esc_html_e( 'Scanning and cleanup', 'blt-optimized' ); ?></h2>
					</div>
					<div class="blt-card-body">
						<div class="blt-field">
							<div class="blt-field-label"><label for="blt-scan-schedule"><?php esc_html_e( 'Scheduled auto-scan', 'blt-optimized' ); ?></label></div>
							<div>
								<select id="blt-scan-schedule" name="<?php echo esc_attr( BLT_Optimized::OPTION_SETTINGS ); ?>[scan_schedule]">
									<option value="disabled" <?php selected( $settings['scan_schedule'], 'disabled' ); ?>><?php esc_html_e( 'Disabled', 'blt-optimized' ); ?></option>
									<option value="weekly" <?php selected( $settings['scan_schedule'], 'weekly' ); ?>><?php esc_html_e( 'Weekly', 'blt-optimized' ); ?></option>
									<option value="monthly" <?php selected( $settings['scan_schedule'], 'monthly' ); ?>><?php esc_html_e( 'Monthly', 'blt-optimized' ); ?></option>
								</select>
								<p class="blt-field-desc"><?php esc_html_e( 'Runs the disk scan in the background on a schedule.', 'blt-optimized' ); ?></p>
							</div>
						</div>
						<div class="blt-field">
							<div class="blt-field-label"><label for="blt-revision-retention"><?php esc_html_e( 'Revisions to keep per post', 'blt-optimized' ); ?></label></div>
							<div>
								<input type="number" min="0" max="100" id="blt-revision-retention" name="<?php echo esc_attr( BLT_Optimized::OPTION_SETTINGS ); ?>[revision_retention]" value="<?php echo esc_attr( $settings['revision_retention'] ); ?>" class="small-text" />
							</div>
						</div>
						<div class="blt-field">
							<div class="blt-field-label"><label for="blt-trash-age"><?php esc_html_e( 'Trash / spam age threshold (days)', 'blt-optimized' ); ?></label></div>
							<div>
								<input type="number" min="0" max="365" id="blt-trash-age" name="<?php echo esc_attr( BLT_Optimized::OPTION_SETTINGS ); ?>[trash_age_days]" value="<?php echo esc_attr( $settings['trash_age_days'] ); ?>" class="small-text" />
								<p class="blt-field-desc"><?php esc_html_e( 'Trashed posts and spam/trashed comments older than this are eligible for cleanup.', 'blt-optimized' ); ?></p>
							</div>
						</div>
						<div class="blt-field">
							<div class="blt-field-label"><label for="blt-exclusions"><?php esc_html_e( 'Excluded paths', 'blt-optimized' ); ?></label></div>
							<div>
								<textarea id="blt-exclusions" name="<?php echo esc_attr( BLT_Optimized::OPTION_SETTINGS ); ?>[exclusions]" rows="6" class="large-text code" placeholder="wp-content/uploads/client-archive&#10;wp-content/*/keep-me"><?php echo esc_textarea( $settings['exclusions'] ); ?></textarea>
								<p class="blt-field-desc"><?php esc_html_e( 'One per line, relative to the WordPress root. Wildcards (*) supported. These paths are always skipped by the scanner.', 'blt-optimized' ); ?></p>
							</div>
						</div>
					</div>
				</div>

				<div class="blt-settings-footer">
					<?php submit_button( null, 'primary blt-save-button', 'submit', false ); ?>
				</div>
			</form>

			<?php
			/*
			 * Updates. The automatic check runs once a day, anchored to 00:00
			 * site time by BLT_Family_Updates; the link below is the manual
			 * path, which bypasses that floor and checks immediately.
			 */
			?>
			<div class="blt-card">
				<div class="blt-card-header">
					<h2><?php esc_html_e( 'Updates', 'blt-optimized' ); ?></h2>
					<p><?php esc_html_e( 'BLT Optimized updates from its own GitHub releases. The automatic check runs once a day, at midnight site time; this link checks immediately.', 'blt-optimized' ); ?></p>
				</div>
				<div class="blt-card-body">
					<div class="blt-field">
						<div class="blt-field-label"><?php esc_html_e( 'Version', 'blt-optimized' ); ?></div>
						<div>
							<?php echo esc_html( BLT_OPTIMIZED_VERSION ); ?>
							<p class="blt-field-desc">
								<?php
								if ( $last_check > 0 ) {
									printf(
										/* translators: %s: human-readable time difference, e.g. "2 hours". */
										esc_html__( 'Last checked %s ago.', 'blt-optimized' ),
										esc_html( human_time_diff( $last_check ) )
									);
								} else {
									esc_html_e( 'No update check has run yet.', 'blt-optimized' );
								}
								?>
							</p>
						</div>
					</div>
					<div class="blt-field">
						<div class="blt-field-label"><?php esc_html_e( 'Check now', 'blt-optimized' ); ?></div>
						<div>
							<a class="button" href="<?php echo esc_url( BLT_Family_Updates::check_now_url( 'blt-optimized' ) ); ?>"><?php esc_html_e( 'Check for Updates', 'blt-optimized' ); ?></a>
						</div>
					</div>
				</div>
			</div>
		</div>
		<?php
	}
}
