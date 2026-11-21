<?php
/**
 * WordPress administration interface.
 *
 * @package SiteAssure
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Schema sanitizers are implemented in SiteAssure_Utils and validate input types
// as well as values. Register them so PHPCS can follow these explicit boundaries.
// phpcs:set WordPress.Security.ValidatedSanitizedInput customSanitizingFunctions[] siteassure_sanitize_request

class SiteAssure_Admin {

	/**
	 * Logger.
	 *
	 * @var SiteAssure_Logger
	 */
	private $logger;

	/**
	 * Scanner.
	 *
	 * @var SiteAssure_Scanner
	 */
	private $scanner;

	/**
	 * Protected capability monitor.
	 *
	 * @var SiteAssure_Capabilities
	 */
	private $capabilities;

	/**
	 * Form auditor.
	 *
	 * @var SiteAssure_Form_Auditor
	 */
	private $form_auditor;

	/**
	 * Cloud connection client.
	 *
	 * @var SiteAssure_Cloud
	 */
	private $cloud;
	private $form_discovery;

	/**
	 * Constructor.
	 *
	 * @param SiteAssure_Logger  $logger Logger.
	 * @param SiteAssure_Scanner     $scanner Scanner.
	 * @param SiteAssure_Form_Auditor $form_auditor Form auditor.
	 * @param SiteAssure_Capabilities $capabilities Protected capability monitor.
	 * @param SiteAssure_Cloud        $cloud Cloud connection client.
	 */
	public function __construct( SiteAssure_Logger $logger, SiteAssure_Scanner $scanner, SiteAssure_Form_Auditor $form_auditor, SiteAssure_Capabilities $capabilities, SiteAssure_Cloud $cloud, ?SiteAssure_Form_Discovery $form_discovery = null ) {
		$this->logger       = $logger;
		$this->scanner      = $scanner;
		$this->form_auditor = $form_auditor;
		$this->capabilities = $capabilities;
		$this->cloud        = $cloud;
		$this->form_discovery = $form_discovery;
	}

	/**
	 * Register admin hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'in_admin_header', array( $this, 'isolate_onboarding_notices' ), PHP_INT_MAX );
		add_filter( 'admin_body_class', array( $this, 'onboarding_body_class' ) );
		add_action( 'wp_ajax_siteassure_run_scan', array( $this, 'ajax_run_scan' ) );
		add_action( 'admin_post_siteassure_run_scan', array( $this, 'ajax_run_scan' ) );
		add_action( 'wp_ajax_siteassure_onboarding_check_access', array( $this, 'ajax_onboarding_check_access' ) );
		add_action( 'wp_ajax_siteassure_onboarding_search_pages', array( $this, 'ajax_onboarding_search_pages' ) );
		add_action( 'wp_ajax_siteassure_initial_scan_status', array( $this, 'ajax_initial_scan_status' ) );
		add_action( 'wp_ajax_siteassure_cloud_status_refresh', array( $this, 'ajax_cloud_status_refresh' ) );
		add_action( 'admin_post_siteassure_save_monitoring', array( $this, 'save_monitoring' ) );
		add_action( 'admin_post_siteassure_stop_monitoring_plugin', array( $this, 'stop_monitoring_plugin' ) );
		add_action( 'admin_post_siteassure_onboarding_save', array( $this, 'save_onboarding' ) );
		add_action( 'admin_post_siteassure_restart_onboarding', array( $this, 'restart_onboarding' ) );
		add_action( 'admin_post_siteassure_exit_onboarding', array( $this, 'exit_onboarding' ) );
		add_action( 'admin_post_siteassure_save_form_tracking', array( $this, 'save_form_tracking' ) );
		add_action( 'admin_post_siteassure_save_woocommerce', array( $this, 'save_woocommerce' ) );
		add_action( 'admin_post_siteassure_manage_woocommerce_test_user', array( $this, 'manage_woocommerce_test_user' ) );
		add_action( 'admin_post_siteassure_accept_page_content_baseline', array( $this, 'accept_page_content_baseline' ) );
		add_action( 'admin_post_siteassure_accept_permalink_baseline', array( $this, 'accept_permalink_baseline' ) );
		add_action( 'admin_post_siteassure_save_settings', array( $this, 'save_settings' ) );
		add_action( 'admin_post_siteassure_retry_email_verification', array( $this, 'retry_email_verification' ) );
		add_action( 'admin_post_siteassure_clear_activity', array( $this, 'clear_activity' ) );
		add_action( 'admin_post_siteassure_export_report', array( $this, 'export_report' ) );
		add_action( 'admin_post_siteassure_export_support_diagnostics', array( $this, 'export_support_diagnostics' ) );
		add_action( 'admin_post_siteassure_cloud_request_pairing', array( $this, 'cloud_request_pairing' ) );
		add_action( 'admin_post_siteassure_cloud_verify_pairing', array( $this, 'cloud_verify_pairing' ) );
		add_action( 'admin_post_siteassure_cloud_resend_pairing', array( $this, 'cloud_resend_pairing' ) );
		add_action( 'admin_post_siteassure_cloud_cancel_pairing', array( $this, 'cloud_cancel_pairing' ) );
		add_action( 'admin_post_siteassure_repair_schedule', array( $this, 'repair_schedule' ) );
		add_action( 'admin_post_siteassure_cloud_sync', array( $this, 'cloud_sync' ) );
		add_action( 'admin_post_siteassure_cloud_save_monitoring', array( $this, 'cloud_save_monitoring' ) );
		add_action( 'admin_post_siteassure_cloud_pause', array( $this, 'cloud_pause' ) );
		add_action( 'admin_post_siteassure_cloud_resume', array( $this, 'cloud_resume' ) );
		add_action( 'admin_post_siteassure_cloud_rotate', array( $this, 'cloud_rotate' ) );
		add_action( 'admin_post_siteassure_cloud_disconnect', array( $this, 'cloud_disconnect' ) );
		add_action( 'admin_init', array( $this, 'activation_redirect' ) );
		add_action( 'admin_init', array( $this, 'maybe_redirect_to_onboarding' ), 20 );
	}

	/** Keep setup messages visible while isolating unrelated WordPress notices. */
	public function onboarding_body_class( $classes ) {
		$screen = get_current_screen();
		return $screen && 'admin_page_site-assurance-onboarding' === $screen->id ? $classes . ' siteassure-onboarding-screen' : $classes;
	}

	public function isolate_onboarding_notices() {
		$screen = get_current_screen();
		if ( ! $screen || 'admin_page_site-assurance-onboarding' !== $screen->id ) return;
		foreach ( array( 'admin_notices', 'all_admin_notices', 'network_admin_notices', 'user_admin_notices' ) as $hook ) remove_all_actions( $hook );
	}

	/**
	 * Register admin menu.
	 *
	 * @return void
	 */
	public function menu() {
		$icon = 'data:image/svg+xml;base64,' . base64_encode( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"><path fill="black" d="M12 2.1 20 5.5v5.7c0 5.2-3.3 9-8 10.7-4.7-1.7-8-5.5-8-10.7V5.5L12 2.1Zm0 3.1L7 7.3v3.9c0 3.6 2 6.3 5 7.7 3-1.4 5-4.1 5-7.7V7.3l-5-2.1Zm3.5 4.1-4.2 5-2.8-2.5 1.4-1.5 1.2 1.1 2.9-3.5 1.5 1.4Z"/></svg>'
		);

		add_menu_page(
			__( 'SiteAssure', 'site-assurance' ),
			__( 'SiteAssure', 'site-assurance' ),
			'manage_options',
			'site-assurance',
			array( $this, 'render_dashboard' ),
			$icon,
			58
		);

		add_submenu_page( 'site-assurance', __( 'Dashboard', 'site-assurance' ), __( 'Dashboard', 'site-assurance' ), 'manage_options', 'site-assurance', array( $this, 'render_dashboard' ) );
		add_submenu_page( '', __( 'SiteAssure setup', 'site-assurance' ), __( 'SiteAssure setup', 'site-assurance' ), 'manage_options', 'site-assurance-onboarding', array( $this, 'render_onboarding' ) );
		add_submenu_page( 'site-assurance', __( 'Diagnostics', 'site-assurance' ), __( 'Diagnostics', 'site-assurance' ), 'manage_options', 'site-assurance-diagnostics', array( $this, 'render_diagnostics' ) );
		add_submenu_page( 'site-assurance', __( 'Forms', 'site-assurance' ), __( 'Forms', 'site-assurance' ), 'manage_options', 'site-assurance-forms', array( $this, 'render_forms' ) );

		if ( SiteAssure_Utils::has_woocommerce_context() ) {
			add_submenu_page( 'site-assurance', __( 'WooCommerce', 'site-assurance' ), __( 'WooCommerce', 'site-assurance' ), 'manage_options', 'site-assurance-woocommerce', array( $this, 'render_woocommerce' ) );
		}

		add_submenu_page( 'site-assurance', __( 'Monitoring', 'site-assurance' ), __( 'Monitoring', 'site-assurance' ), 'manage_options', 'site-assurance-monitoring', array( $this, 'render_monitoring' ) );
		add_submenu_page( 'site-assurance', __( 'Activity', 'site-assurance' ), __( 'Activity', 'site-assurance' ), 'manage_options', 'site-assurance-activity', array( $this, 'render_activity' ) );
		add_submenu_page( 'site-assurance', __( 'Settings', 'site-assurance' ), __( 'Settings', 'site-assurance' ), 'manage_options', 'site-assurance-settings', array( $this, 'render_settings' ) );
		add_submenu_page( 'site-assurance', __( 'Cloud Monitoring', 'site-assurance' ), __( 'Cloud Monitoring', 'site-assurance' ), 'manage_options', 'site-assurance-cloud', array( $this, 'render_cloud' ) );
	}

	/**
	 * Enqueue page assets.
	 *
	 * @param string $hook_suffix Current hook suffix.
	 * @return void
	 */
	public function assets( $hook_suffix ) {
		if ( false === strpos( $hook_suffix, 'site-assurance' ) ) {
			return;
		}

		wp_enqueue_style(
			'siteassure-admin',
			SITEASSURE_URL . 'admin/assets/admin.css',
			array(),
			SITEASSURE_VERSION
		);

		wp_enqueue_script(
			'siteassure-admin',
			SITEASSURE_URL . 'admin/assets/admin.js',
			array(),
			SITEASSURE_VERSION,
			true
		);

		$suggestions = array(
			array( 'label' => __( 'Homepage', 'site-assurance' ), 'url' => home_url( '/' ) ),
		);

		if ( SiteAssure_Utils::is_woocommerce_active() ) {
			foreach ( array( 'shop' => __( 'Shop', 'site-assurance' ), 'cart' => __( 'Cart', 'site-assurance' ), 'myaccount' => __( 'My account', 'site-assurance' ) ) as $page_key => $label ) {
				$page_id = wc_get_page_id( $page_key );
				if ( $page_id > 0 ) {
					$suggestions[] = array( 'label' => $label, 'url' => get_permalink( $page_id ) );
				}
			}
		}

		$scan_steps = array(
			__( 'Checking the WordPress environment and recent errors.', 'site-assurance' ),
			__( 'Testing configured critical pages.', 'site-assurance' ),
			__( 'Running local form processing and frontend presence checks.', 'site-assurance' ),
		);

		if ( SiteAssure_Utils::has_woocommerce_context() ) {
			$scan_steps[] = __( 'Checking WooCommerce, checkout, and expected payment gateways.', 'site-assurance' );
		}

		$scan_steps[] = __( 'Saving the assurance baseline and activity history.', 'site-assurance' );

		wp_localize_script(
			'siteassure-admin',
			'SiteAssureAdmin',
			array(
				'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
				'scanFallbackUrl' => admin_url( 'admin-post.php' ),
				'nonce'         => wp_create_nonce( 'siteassure_admin' ),
				'suggestions'   => $suggestions,
				'scanningLabel' => __( 'Running assurance checks…', 'site-assurance' ),
				'errorLabel'    => __( 'The scan could not be completed. Please try again.', 'site-assurance' ),
				'scanSteps'     => $scan_steps,
				'completeLabel' => /* translators: %d: assurance score. */ __( 'Completed with an assurance score of %d/100.', 'site-assurance' ),
				'reloadUrl'     => esc_url_raw( $this->current_page_url() ),
				'mailTest'      => array(
					'running' => __( 'Sending test…', 'site-assurance' ),
					'button'  => __( 'Send WordPress mail test', 'site-assurance' ),
					'error'   => __( 'The mail test could not be completed.', 'site-assurance' ),
				),
				'formSaving' => array( 'saving' => __( 'Saving…', 'site-assurance' ) ),
				'formDiscovery' => array(
					'notice' => $this->form_discovery ? $this->form_discovery->notice() : array(),
					'starting' => __( 'Preparing frontend form discovery…', 'site-assurance' ),
					'error'    => __( 'Form-location discovery could not continue.', 'site-assurance' ),
					'complete' => __( 'Discovery complete. Forms and their known locations are updated below.', 'site-assurance' ),
					'statusComplete' => __( 'Complete', 'site-assurance' ),
					'statusScanning' => __( 'Scanning', 'site-assurance' ),
					'statusIdle' => __( 'Not run', 'site-assurance' ),
					'smartLabel' => __( 'Smart discovery', 'site-assurance' ),
					'fullLabel' => __( 'Full discovery', 'site-assurance' ),
					/* translators: %s: smart or full discovery label. */
					'summaryComplete' => __( '%s complete', 'site-assurance' ),
					/* translators: %s: smart or full discovery label. */
					'summaryRunning' => __( '%s in progress', 'site-assurance' ),
					'lastCheckedNow' => __( 'Last checked just now.', 'site-assurance' ),
					'idleDetail' => __( 'Discovery has not run yet.', 'site-assurance' ),
					'refreshError' => __( 'Discovery finished, but the form list could not refresh. Save your choices before refreshing the page.', 'site-assurance' ),
					'listChanged' => __( 'Discovery finished. Save your choices before refreshing the form list.', 'site-assurance' ),
					/* translators: %s: previously selected public form page URL. */
					'selectedPage' => __( 'Selected page — %s', 'site-assurance' ),
				),
				'onboarding' => array(
					'accessChecking' => __( 'Checking whether the frontend requires HTTP authentication…', 'site-assurance' ),
					'accessError'    => __( 'The frontend access check could not be completed.', 'site-assurance' ),
					'accessProtected' => __( 'HTTP authentication detected', 'site-assurance' ),
					'accessPublic'    => __( 'Public access confirmed', 'site-assurance' ),
					'accessReview'    => __( 'Frontend access needs review', 'site-assurance' ),
				),
			)
		);
	}

	/**
	 * Redirect after first activation.
	 *
	 * @return void
	 */
	public function activation_redirect() {
		if ( ! get_transient( 'siteassure_activation_redirect' ) || wp_doing_ajax() ) {
			return;
		}

		delete_transient( 'siteassure_activation_redirect' );

		// Bulk and network activation must leave administrators on their chosen screen.
		if ( is_network_admin() || isset( $_GET['activate-multi'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only WordPress activation-context flag.
			return;
		}

		if ( current_user_can( 'manage_options' ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . ( SiteAssure_Utils::is_onboarding_complete() ? 'site-assurance' : 'site-assurance-onboarding' ) ) );
			exit;
		}
	}

	/**
	 * Keep new installations in the setup wizard until a baseline configuration
	 * has been saved. Existing installations are migrated as completed.
	 *
	 * @return void
	 */
	public function maybe_redirect_to_onboarding() {
		if ( wp_doing_ajax() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$page = isset( $_GET['page'] ) && is_scalar( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( SiteAssure_Utils::is_onboarding_complete() ) {
			if ( $page && 'site-assurance-onboarding' !== $page && 0 === strpos( $page, 'site-assurance' ) ) {
				$settings = SiteAssure_Utils::get_settings();
				if ( ! empty( $settings['onboarding_rerun_active'] ) ) {
					$settings['onboarding_rerun_active'] = 0;
					update_option( 'siteassure_settings', $settings, false );
				}
			}
			return;
		}
		if ( ! $page || 0 !== strpos( $page, 'site-assurance' ) || 'site-assurance-onboarding' === $page ) {
			return;
		}

		wp_safe_redirect( admin_url( 'admin.php?page=site-assurance-onboarding' ) );
		exit;
	}

	/**
	 * Determine whether a public post type is a builder/template artifact.
	 *
	 * Builder libraries often expose their reusable headers, footers, kits, and
	 * layouts through public-looking URLs. They are implementation resources,
	 * not visitor-facing business pages, so onboarding should not offer them as
	 * critical-page candidates.
	 *
	 * @param string       $post_type Post type name.
	 * @param WP_Post_Type $object    Optional post type object.
	 * @return bool
	 */
	private function is_onboarding_template_post_type( $post_type, $object = null ) {
		$post_type = sanitize_key( $post_type );
		$known_template_types = array(
			'elementor_library',
			'elementor-hf',
			'elementor_hf',
			'wp_template',
			'wp_template_part',
			'wp_block',
			'wp_pattern',
			'block_pattern',
			'et_pb_layout',
			'et_theme_builder',
			'et_template',
			'et_header_layout',
			'et_body_layout',
			'et_footer_layout',
			'fl-builder-template',
			'fl-theme-layout',
			'kadence_element',
			'bricks_template',
			'ct_template',
			'oxy_template',
			'jet-theme-core',
			'header_footer',
			'vc_grid_item',
			'vc4_templates',
			'tatsu_template',
			'wpex_builder',
			'siteorigin-panels',
		);
		if ( in_array( $post_type, $known_template_types, true ) ) {
			return true;
		}

		$labels = is_object( $object ) && isset( $object->labels ) ? $object->labels : null;
		$haystack = strtolower(
			implode(
				' ',
				array_filter(
					array(
						$post_type,
						is_object( $object ) && isset( $object->label ) ? $object->label : '',
						is_object( $labels ) && isset( $labels->name ) ? $labels->name : '',
						is_object( $labels ) && isset( $labels->singular_name ) ? $labels->singular_name : '',
					),
					static function ( $value ) {
						return '' !== (string) $value;
					}
				)
			)
		);

		return (bool) preg_match( '/(?:^|[\\s_-])(template|templates|layout|layouts|pattern|patterns|kit|kits)(?:$|[\\s_-])/i', $haystack );
	}

	/**
	 * Determine whether a public post type represents dated event inventory.
	 *
	 * Event calendars can contain hundreds of entries and should not crowd the
	 * initial critical-page list. They remain searchable so an administrator can
	 * deliberately select a particular event when it is genuinely critical.
	 *
	 * @param string       $post_type Post type name.
	 * @param WP_Post_Type $object    Optional post type object.
	 * @return bool
	 */
	private function is_onboarding_event_post_type( $post_type, $object = null ) {
		$post_type = sanitize_key( $post_type );
		$known_event_types = array(
			'tribe_events',
			'event',
			'events',
			'event_listing',
			'em_event',
			'ai1ec_event',
			'calendar_event',
			'mec-events',
			'wp_event_manager',
		);
		if ( in_array( $post_type, $known_event_types, true ) ) {
			return true;
		}

		$labels = is_object( $object ) && isset( $object->labels ) ? $object->labels : null;
		$haystack = strtolower(
			implode(
				' ',
				array_filter(
					array(
						$post_type,
						is_object( $object ) && isset( $object->label ) ? $object->label : '',
						is_object( $labels ) && isset( $labels->name ) ? $labels->name : '',
						is_object( $labels ) && isset( $labels->singular_name ) ? $labels->singular_name : '',
					)
				)
			)
		);
		return (bool) preg_match( '/(?:^|[\s_-])events?(?:$|[\s_-])/i', $haystack );
	}

	/**
	 * Determine whether a published record is a builder resource rather than a
	 * visitor-facing page. Some themes expose their resources as ordinary pages,
	 * so post-type filtering alone is not sufficient.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $url     Optional resolved URL.
	 * @return bool
	 */
	private function is_onboarding_template_post( $post_id, $url = '' ) {
		$post_id = absint( $post_id );
		$post    = $post_id ? get_post( $post_id ) : null;
		if ( ! $post ) {
			return false;
		}

		if ( $this->is_onboarding_template_post_type( $post->post_type, get_post_type_object( $post->post_type ) ) ) {
			return true;
		}

		$url = $url ? $url : get_permalink( $post_id );
		$path = $url ? (string) wp_parse_url( $url, PHP_URL_PATH ) : '';
		if ( $path && preg_match( '#/(?:layouts?|templates?|patterns?|kits?)(?:/|$)#i', '/' . ltrim( $path, '/' ) ) ) {
			return true;
		}
		if ( $url && preg_match( '/(?:^|[?&])elementor_library=/i', $url ) ) {
			return true;
		}
		$elementor_template_type = sanitize_key( (string) get_post_meta( $post_id, '_elementor_template_type', true ) );
		if ( $elementor_template_type && ! in_array( $elementor_template_type, array( 'wp-page', 'wp-post' ), true ) ) {
			return true;
		}

		$haystack = strtolower( (string) $post->post_title . ' ' . (string) $post->post_name );
		$haystack = trim( preg_replace( '/[^a-z0-9]+/i', '-', $haystack ), '-' );
		$haystack = '-' . $haystack . '-';

		return (bool) preg_match(
			'/(?:-default-kit-|-header-style-\d+(?:-|$)|-footer-style-\d+(?:-|$)|-(?:header|footer)-(?:template|layout)(?:-|$)|-(?:template|templates|layout|layouts|pattern|patterns)-)/i',
			$haystack
		);
	}

	/**
	 * Return public content types that can represent a business-critical URL.
	 *
	 * Standard blog posts and attachments remain excluded so onboarding does not
	 * become an article inventory. Public custom types such as services, landing
	 * pages, locations, events, and products remain available. Builder libraries
	 * and reusable template/layout types are excluded because their URLs are not
	 * visitor-facing pages.
	 *
	 * @return array
	 */
	private function critical_content_post_types() {
		$types = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $post_type => $object ) {
			if ( in_array( $post_type, array( 'post', 'attachment' ), true ) ) {
				continue;
			}
			if ( $this->is_onboarding_template_post_type( $post_type, $object ) ) {
				continue;
			}
			if ( 'page' !== $post_type && ( empty( $object->show_ui ) || false === $object->publicly_queryable ) ) {
				continue;
			}
			$types[] = sanitize_key( $post_type );
		}
		if ( ! in_array( 'page', $types, true ) ) {
			array_unshift( $types, 'page' );
		}

		/**
		 * Filter public content types offered by critical-page onboarding.
		 *
		 * @param array $types Post type names. The standard post type is excluded by default.
		 */
		$types = apply_filters( 'siteassure_critical_content_post_types', array_values( array_unique( $types ) ) );
		$types = array_values( array_unique( array_map( 'sanitize_key', (array) $types ) ) );
		return array_values(
			array_filter(
				$types,
				function ( $type ) {
					return post_type_exists( $type ) && ! $this->is_onboarding_template_post_type( $type, get_post_type_object( $type ) );
				}
			)
		);
	}

	/**
	 * Search published public content without loading every record into onboarding.
	 *
	 * @return void
	 */
	public function ajax_onboarding_search_pages() {
		check_ajax_referer( 'siteassure_admin', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to search pages.', 'site-assurance' ) ), 403 );
		}

		$query = isset( $_POST['query'] ) && is_scalar( $_POST['query'] ) ? sanitize_text_field( wp_unslash( $_POST['query'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( strlen( $query ) < 2 ) {
			wp_send_json_success( array( 'pages' => array() ) );
		}

		global $wpdb;
		$post_types = $this->critical_content_post_types();
		if ( ! $post_types ) {
			wp_send_json_success( array( 'pages' => array() ) );
		}
		$like         = '%' . $wpdb->esc_like( $query ) . '%';
		$placeholders = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );
		$args         = array_merge( array( $wpdb->posts ), $post_types, array( $like, $like ) );
		$ids  = $wpdb->get_col(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Value placeholder count is generated from $post_types.
				"SELECT ID FROM %i WHERE post_type IN ({$placeholders}) AND post_status = 'publish' AND (post_title LIKE %s OR post_name LIKE %s) ORDER BY post_title ASC LIMIT 30", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Generated placeholder list; all values supplied in $args.
				$args
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		$selected = array();
		$settings = SiteAssure_Utils::get_settings();
		foreach ( (array) $settings['critical_pages'] as $page ) {
			if ( ! empty( $page['url'] ) ) {
				$selected[ strtolower( untrailingslashit( $page['url'] ) ) ] = true;
			}
		}

		$pages = array();
		foreach ( (array) $ids as $page_id ) {
			$url = get_permalink( absint( $page_id ) );
			if ( ! $url ) {
				continue;
			}
			$page_key = strtolower( untrailingslashit( $url ) );
			if ( $this->is_onboarding_template_post( absint( $page_id ), $url ) ) {
				continue;
			}
			$post_type   = get_post_type( absint( $page_id ) );
			$type_object = $post_type ? get_post_type_object( $post_type ) : null;
			$pages[]     = array(
				'label'    => get_the_title( absint( $page_id ) ) ?: sprintf( /* translators: %d: record ID. */ __( 'Page #%d', 'site-assurance' ), absint( $page_id ) ),
				'url'      => esc_url_raw( $url ),
				'post_id'  => absint( $page_id ),
				'type_label' => $type_object && isset( $type_object->labels->singular_name ) ? sanitize_text_field( $type_object->labels->singular_name ) : __( 'Content', 'site-assurance' ),
				'selected' => isset( $selected[ $page_key ] ),
			);
		}

		wp_send_json_success( array( 'pages' => $pages ) );
	}

	public function ajax_onboarding_check_access() {
		check_ajax_referer( 'siteassure_admin', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to check site access.', 'site-assurance' ) ), 403 );
		}

		$url      = add_query_arg( '_siteassure_onboarding_access', wp_generate_password( 8, false, false ), home_url( '/' ) );
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'     => 6,
				'redirection' => 2,
				'user-agent'  => SiteAssure_Utils::monitoring_user_agent(),
				'headers'     => array(
					'Cache-Control' => 'no-cache, no-store, max-age=0',
					'Pragma'        => 'no-cache',
				),
			)
		);

		$access               = $this->cloud->get_site_access_status();
		$current_request_auth = $this->current_request_uses_http_basic_auth();
		if ( is_wp_error( $response ) ) {
			wp_send_json_success(
				array(
					'status'     => $current_request_auth ? 'protected' : 'unreachable',
					'http'       => 0,
					'configured' => ! empty( $access['configured'] ),
					'message'    => $current_request_auth
						? __( 'The current WordPress administrator request is protected by HTTP authentication. Enter the same server-level credentials so the cloud service can reach the website.', 'site-assurance' )
						: sprintf( /* translators: %s: error message. */ __( 'The frontend access check could not connect: %s', 'site-assurance' ), $response->get_error_message() ),
				)
			);
		}

		$code = absint( wp_remote_retrieve_response_code( $response ) );
		$protected            = $current_request_auth || in_array( $code, array( 401, 403, 407 ), true );
		if ( $current_request_auth ) {
			$message = __( 'The current WordPress administrator request is protected by HTTP authentication. Enter the same server-level credentials so the cloud service can reach the website.', 'site-assurance' );
		} elseif ( $protected ) {
			$message = __( 'The website requires HTTP authentication. Enter the server-level credentials used to open the staging site.', 'site-assurance' );
		} elseif ( $code >= 200 && $code < 400 ) {
			$message = __( 'Public access confirmed. SiteAssure can reach the website without authentication.', 'site-assurance' );
		} else {
			$message = sprintf( /* translators: %d: HTTP status code. */ __( 'The homepage returned HTTP %d. Authentication may not be the cause, but you can still save staging credentials below.', 'site-assurance' ), $code );
		}


		wp_send_json_success(
			array(
				'status'     => $protected ? 'protected' : ( $code >= 200 && $code < 400 ? 'public' : 'attention' ),
				'http'       => $code,
				'configured' => ! empty( $access['configured'] ),
				'message'    => $message,
			)
		);
	}

	/** Save one onboarding step. */
	public function save_onboarding() {
		$this->guard();
		check_admin_referer( 'siteassure_onboarding_save' );

		$step     = isset( $_POST['onboarding_step'] ) && is_scalar( $_POST['onboarding_step'] ) ? sanitize_key( wp_unslash( $_POST['onboarding_step'] ) ) : 'welcome'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$settings = SiteAssure_Utils::get_settings();
		if ( empty( $settings['onboarding_started_at'] ) ) {
			$settings['onboarding_started_at'] = time();
		}

		if ( 'access' === $step ) {
			$enabled = isset( $_POST['http_auth_enabled'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$current = $this->cloud->get_site_access_status();
			if ( $enabled ) {
				$username = isset( $_POST['http_auth_username'] ) && is_scalar( $_POST['http_auth_username'] ) ? sanitize_text_field( wp_unslash( $_POST['http_auth_username'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
				// Keep credential characters intact; strip NUL bytes and bound the length.
				$password = isset( $_POST['http_auth_password'] ) && is_scalar( $_POST['http_auth_password'] ) ? siteassure_sanitize_request( wp_unslash( $_POST['http_auth_password'] ), 'http_auth_password' ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Caller verifies the action nonce; secret bytes are validated without text filtering.
				$result   = $this->cloud->save_site_access_credentials( $username, $password );
				if ( is_wp_error( $result ) ) {
					$this->set_onboarding_notice( 'error', $result->get_error_message() );
					$this->redirect_onboarding( 'access' );
				}
			} elseif ( ! empty( $current['configured'] ) ) {
				$result = $this->cloud->remove_site_access_credentials();
				if ( is_wp_error( $result ) ) {
					$this->set_onboarding_notice( 'error', $result->get_error_message() );
					$this->redirect_onboarding( 'access' );
				}
			}
			update_option( 'siteassure_settings', $settings, false );
			$this->redirect_onboarding( 'pages' );
		}

		if ( 'pages' === $step ) {
			$previous_settings = $settings;
			$rows  = isset( $_POST['critical_pages'] ) && is_array( $_POST['critical_pages'] ) ? siteassure_sanitize_request( wp_unslash( $_POST['critical_pages'] ), 'critical_pages' ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$pages = array();
			foreach ( $rows as $row ) {
				if ( empty( $row['enabled'] ) ) {
					continue;
				}
				$url = SiteAssure_Utils::sanitize_monitor_url( preg_replace( '/#.*$/', '', (string) ( $row['url'] ?? '' ) ) );
				if ( ! $url ) {
					continue;
				}
				$page_key = strtolower( untrailingslashit( $url ) );
				$pages[ $page_key ] = array(
					'label'   => sanitize_text_field( $row['label'] ?? __( 'Critical page', 'site-assurance' ) ),
					'url'     => $url,
					'post_id' => absint( $row['post_id'] ?? 0 ),
				);
			}
			if ( ! $pages && empty( $settings['onboarding_rerun_active'] ) ) {
				$pages[] = array( 'label' => __( 'Homepage', 'site-assurance' ), 'url' => home_url( '/' ), 'post_id' => absint( get_option( 'page_on_front' ) ) );
			}
			$settings['critical_pages'] = array_values( $pages );
			update_option( 'siteassure_settings', $settings, false );
			$this->scanner->reconcile_monitoring_configuration( $previous_settings, $settings );
			do_action( 'siteassure_monitoring_settings_changed' );
			if ( $this->cloud->is_connected() ) {
				$remote_result = $this->cloud->send_remote_monitors();
				if ( ! is_wp_error( $remote_result ) ) {
					wp_clear_scheduled_hook( 'siteassure_cloud_remote_monitors_soon' );
				}
			}
			$this->redirect_onboarding( 'plugins' );
		}

		if ( 'plugins' === $step ) {
			// This step is intentionally explanatory and read-only. Protected-plugin
			// selections remain owned by the Monitoring screen, including on reruns.
			$this->redirect_onboarding( 'forms' );
		}

		if ( 'forms' === $step ) {
			$previous_settings = $settings;
			$groups         = $this->form_auditor->get_provider_groups();
			$available_keys = array();
			$initialized    = array();
			foreach ( $groups as $group ) {
				if ( empty( $group['available'] ) ) {
					continue;
				}
				$initialized[ sanitize_key( $group['id'] ) ] = 1;
				foreach ( (array) $group['forms'] as $form ) {
					$available_keys[] = sanitize_text_field( $form['key'] );
				}
			}
			$tracked = isset( $_POST['tracked_forms'] ) && is_array( $_POST['tracked_forms'] )
				? array_values( array_unique( array_filter( siteassure_sanitize_request( wp_unslash( $_POST['tracked_forms'] ), 'text_list' ) ) ) ) // phpcs:ignore WordPress.Security.NonceVerification.Missing
				: array();
			$tracked = array_values( array_intersect( $tracked, $available_keys ) );
			$selection_was_limited = count( $tracked ) > SiteAssure_Utils::FORM_MONITOR_LIMIT;
			$settings['tracked_forms']                       = array_slice( $tracked, 0, SiteAssure_Utils::FORM_MONITOR_LIMIT );
			if ( $selection_was_limited ) {
				$this->set_settings_notice( 'error', __( 'A maximum of five forms can be monitored on one website. The first five selections were kept.', 'site-assurance' ) );
			}
			$settings['form_monitor_urls'] = $this->posted_form_monitor_preferences( $settings['tracked_forms'], $settings );
			$settings['tracked_cf7_forms']                   = array();
			foreach ( $settings['tracked_forms'] as $form_key ) {
				$parsed = $this->form_auditor->parse_form_key( $form_key );
				if ( 'cf7' === $parsed['provider'] && absint( $parsed['id'] ) ) {
					$settings['tracked_cf7_forms'][] = absint( $parsed['id'] );
				}
			}
			$settings['form_tracking_initialized_providers'] = $initialized;
			$settings['form_tracking_initialized']           = 1;
			$settings['form_inactivity_days_global']         = isset( $_POST['form_inactivity_days_global'] ) && is_scalar( $_POST['form_inactivity_days_global'] ) ? siteassure_sanitize_request( wp_unslash( $_POST['form_inactivity_days_global'] ), 'integer' ) : 7; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			update_option( 'siteassure_settings', $settings, false );
			$this->scanner->reconcile_monitoring_configuration( $previous_settings, $settings );
			do_action( 'siteassure_form_settings_changed' );
			if ( $this->cloud->is_connected() ) {
				$form_result   = $this->cloud->send_form_monitors();
				$remote_result = $this->cloud->send_remote_monitors();
				if ( ! is_wp_error( $form_result ) ) {
					wp_clear_scheduled_hook( 'siteassure_cloud_form_monitors_soon' );
				}
				if ( ! is_wp_error( $remote_result ) ) {
					wp_clear_scheduled_hook( 'siteassure_cloud_remote_monitors_soon' );
				}
			}
			$this->redirect_onboarding( SiteAssure_Utils::is_woocommerce_active() ? 'woocommerce' : 'cloud' );
		}

		if ( 'woocommerce' === $step ) {
			$valid_ids = array_values( array_filter( array_map( static function ( $gateway ) { return ! empty( $gateway['enabled'] ) ? sanitize_key( $gateway['id'] ?? '' ) : ''; }, $this->scanner->get_gateway_data() ) ) );
			$selected  = isset( $_POST['expected_gateways'] ) && is_array( $_POST['expected_gateways'] )
				? array_values( array_unique( siteassure_sanitize_request( wp_unslash( $_POST['expected_gateways'] ), 'key_list' ) ) ) // phpcs:ignore WordPress.Security.NonceVerification.Missing
				: array();
			$settings['expected_gateways']            = array_values( array_intersect( $selected, $valid_ids ) );
			$settings['gateway_baseline_initialized'] = 1;
			$checkout_access_mode = SiteAssure_Utils::woocommerce_checkout_access_mode();
			$test_user_status       = $this->cloud->get_woocommerce_test_user_status();
			if ( 'login_required' === $checkout_access_mode ) {
				$test_user_choice = isset( $_POST['woocommerce_test_customer_enabled'] ) && is_string( $_POST['woocommerce_test_customer_enabled'] ) ? sanitize_key( wp_unslash( $_POST['woocommerce_test_customer_enabled'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The onboarding nonce is verified above.
				if ( '1' === $test_user_choice && empty( $test_user_status['configured'] ) ) {
					$test_user_result = $this->cloud->ensure_woocommerce_test_user();
				} elseif ( '0' === $test_user_choice && ! empty( $test_user_status['configured'] ) ) {
					$test_user_result = $this->cloud->remove_woocommerce_test_user();
				} else {
					$test_user_result = true;
				}
				if ( is_wp_error( $test_user_result ) ) {
					$this->set_onboarding_notice( 'error', $test_user_result->get_error_message() );
					$this->redirect_onboarding( 'woocommerce' );
				}
			}
			$posted_profiles = isset( $_POST['cloud_woocommerce_profiles'] ) && is_array( $_POST['cloud_woocommerce_profiles'] )
				? siteassure_sanitize_request( wp_unslash( $_POST['cloud_woocommerce_profiles'] ), 'checkout_profiles' ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Caller verifies the action nonce and manage_options.
				: array();
			$settings = $this->save_onboarding_default_checkout_profile( $settings, $posted_profiles, $valid_ids );
			update_option( 'siteassure_settings', $settings, false );
			do_action( 'siteassure_woocommerce_settings_changed' );
			$this->redirect_onboarding( 'cloud' );
		}

		if ( 'alerts' === $step ) {
			$email       = isset( $_POST['notification_email'] ) && is_scalar( $_POST['notification_email'] ) ? sanitize_email( wp_unslash( $_POST['notification_email'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$admin_email = sanitize_email( get_option( 'admin_email' ) );
			if ( ! $email || strtolower( $email ) === strtolower( $admin_email ) ) {
				$settings['notification_email']            = '';
				$settings['notification_email_customized'] = 0;
			} else {
				$settings['notification_email']            = $email;
				$settings['notification_email_customized'] = 1;
			}
			$settings['email_alerts']             = isset( $_POST['email_alerts'] ) && is_scalar( $_POST['email_alerts'] ) ? 1 : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$settings['recovery_emails']           = isset( $_POST['recovery_emails'] ) && is_scalar( $_POST['recovery_emails'] ) ? 1 : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$settings['weekly_assurance_summary']  = isset( $_POST['weekly_assurance_summary'] ) && is_scalar( $_POST['weekly_assurance_summary'] ) ? 1 : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			update_option( 'siteassure_settings', $settings, false );
			$this->complete_onboarding();
		}

		if ( 'cloud' === $step ) {
			$intent = isset( $_POST['cloud_intent'] ) && is_scalar( $_POST['cloud_intent'] ) ? sanitize_key( wp_unslash( $_POST['cloud_intent'] ) ) : 'skip'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( 'change_email' === $intent ) {
				$this->cloud->cancel_pairing();
				$this->set_onboarding_notice( 'success', __( 'Enter the correct email address to request a new verification code.', 'site-assurance' ) );
				$this->redirect_onboarding( 'cloud' );
			}
			if ( 'request' === $intent ) {
				$email  = isset( $_POST['cloud_email'] ) && is_scalar( $_POST['cloud_email'] ) ? sanitize_email( wp_unslash( $_POST['cloud_email'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$result = $this->cloud->request_pairing( $email );
				if ( is_wp_error( $result ) ) {
					$this->set_onboarding_notice( 'error', $result->get_error_message() );
				} else {
					$this->set_onboarding_notice( 'success', __( 'Verification code sent. Enter the six-digit code to connect this website.', 'site-assurance' ) );
				}
				$this->redirect_onboarding( 'cloud' );
			}
			if ( 'verify' === $intent ) {
				$pairing = $this->cloud->get_pairing();
				$code   = isset( $_POST['cloud_code'] ) && is_scalar( $_POST['cloud_code'] ) ? sanitize_text_field( wp_unslash( $_POST['cloud_code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$result = $this->cloud->verify_pairing( $code );
				if ( is_wp_error( $result ) ) {
					$this->set_onboarding_notice( 'error', $result->get_error_message() );
					$this->redirect_onboarding( 'cloud' );
				}

				// During first-run setup, keep local and cloud alert recipients aligned.
				// Preserve an existing administrator-selected override when onboarding is rerun.
				$cloud_email = isset( $pairing['email'] ) ? sanitize_email( $pairing['email'] ) : '';
				$settings    = SiteAssure_Utils::get_settings();
				if ( $cloud_email && is_email( $cloud_email ) && empty( $settings['notification_email_customized'] ) ) {
					$admin_email = sanitize_email( get_option( 'admin_email' ) );
					if ( strtolower( $cloud_email ) === strtolower( $admin_email ) ) {
						$settings['notification_email']            = '';
						$settings['notification_email_customized'] = 0;
					} else {
						$settings['notification_email']            = $cloud_email;
						$settings['notification_email_customized'] = 1;
					}
					update_option( 'siteassure_settings', $settings, false );
				}
			}
			$this->redirect_onboarding( 'alerts' );
		}

		$this->redirect_onboarding( 'welcome' );
	}

	/** Allow an administrator to rerun onboarding without deleting configuration. */
	public function restart_onboarding() {
		$this->guard();
		check_admin_referer( 'siteassure_restart_onboarding' );
		$settings                            = SiteAssure_Utils::get_settings();
		$settings['onboarding_rerun_active'] = 1;
		$settings['onboarding_started_at']    = time();
		update_option( 'siteassure_settings', $settings, false );
		wp_safe_redirect( admin_url( 'admin.php?page=site-assurance-onboarding' ) );
		exit;
	}

	/** Exit a voluntary onboarding rerun without changing saved configuration. */
	public function exit_onboarding() {
		$this->guard();
		check_admin_referer( 'siteassure_exit_onboarding' );
		$settings = SiteAssure_Utils::get_settings();
		if ( ! empty( $settings['onboarding_completed'] ) ) {
			$settings['onboarding_rerun_active'] = 0;
			update_option( 'siteassure_settings', $settings, false );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=site-assurance' ) );
		exit;
	}

	/** Finish onboarding and queue the visible initial baseline scan. */
	private function complete_onboarding() {
		$settings                              = SiteAssure_Utils::get_settings();
		$settings['onboarding_completed']      = 1;
		$settings['onboarding_version']        = 1;
		$settings['onboarding_completed_at'] = time();
		$settings['onboarding_rerun_active'] = 0;
		update_option( 'siteassure_settings', $settings, false );
		delete_option( 'siteassure_queued_alerts' );
		delete_option( 'siteassure_last_alert_fingerprint' );
		update_option( 'siteassure_weekly_summary_started_at', time(), false );
		delete_option( 'siteassure_onboarding_initial_scan_completed_at' );
		delete_option( 'siteassure_onboarding_initial_scan_started_at' );
		update_option( 'siteassure_onboarding_initial_scan_queued_at', time(), false );
		if ( ! wp_next_scheduled( 'siteassure_onboarding_initial_scan' ) ) {
			wp_schedule_single_event( time(), 'siteassure_onboarding_initial_scan' );
		}
		// Start the due event through WordPress's non-blocking loopback request. The
		// authenticated-request fallback below still covers hosts that disable it.
		if ( function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
		$tracked_forms = array_filter(
			$this->form_auditor->get_forms(),
			static function ( $form ) {
				return ! empty( $form['tracked'] );
			}
		);
		$discover_forms = ! empty( $tracked_forms );
		if ( $discover_forms ) {
			// Reuse or continue the discovery shown on the Forms step. Clearing a
			// completed run here retained its placement map but lost the checked-URL
			// total, which made the completion screen report 0 URLs and look stuck.
			$discovery = $this->form_auditor->get_form_location_discovery_status();
			if ( 'idle' === $discovery['status'] && ! wp_next_scheduled( 'siteassure_discover_form_placements_batch' ) ) {
				wp_schedule_single_event( time() + 10, 'siteassure_discover_form_placements_batch' );
			}
		}
		$this->logger->log_event(
			'onboarding_completed',
			'info',
			__( 'SiteAssure setup completed', 'site-assurance' ),
			__( 'Critical pages, tracked forms, payment gateways, and local alert preferences were configured.', 'site-assurance' ),
			array( 'area' => 'settings' )
		);
		if ( $this->cloud->is_reporting_active() ) {
			$this->cloud->send_heartbeat();
		}
		wp_safe_redirect( add_query_arg( array( 'page' => 'site-assurance-onboarding', 'step' => 'complete', 'discover_forms' => $discover_forms ? 1 : 0 ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/** Redirect to one onboarding step. */
	private function redirect_onboarding( $step ) {
		wp_safe_redirect( add_query_arg( array( 'page' => 'site-assurance-onboarding', 'step' => sanitize_key( $step ) ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/** Store a user-scoped onboarding notice. */
	private function set_onboarding_notice( $type, $message ) {
		set_transient( 'siteassure_onboarding_notice_' . get_current_user_id(), array( 'type' => sanitize_key( $type ), 'message' => sanitize_text_field( $message ) ), MINUTE_IN_SECONDS );
	}

	/** Read and clear the current onboarding notice. */
	private function get_onboarding_notice() {
		$key    = 'siteassure_onboarding_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		delete_transient( $key );
		return is_array( $notice ) ? $notice : array();
	}

	/** Onboarding step sequence. */
	private function onboarding_steps() {
		$steps = array(
			'access'  => __( 'Site access', 'site-assurance' ),
			'pages'   => __( 'Critical pages', 'site-assurance' ),
			'plugins' => __( 'Protected plugins', 'site-assurance' ),
			'forms'   => __( 'Forms', 'site-assurance' ),
		);
		if ( SiteAssure_Utils::is_woocommerce_active() ) {
			$steps['woocommerce'] = __( 'WooCommerce', 'site-assurance' );
		}
		$steps['cloud']  = __( 'Cloud', 'site-assurance' );
		$steps['alerts'] = __( 'Alerts', 'site-assurance' );
		return $steps;
	}

	/** Build a concise initial page list for onboarding. */
	private function onboarding_page_choices() {
		$settings = SiteAssure_Utils::get_settings();
		$preselect_recommendations = empty( $settings['onboarding_completed'] ) && empty( $settings['onboarding_rerun_active'] );
		$selected = array();
		foreach ( (array) $settings['critical_pages'] as $page ) {
			if ( ! empty( $page['url'] ) ) {
				$page['url'] = preg_replace( '/#.*$/', '', (string) $page['url'] );
				$selected[ strtolower( untrailingslashit( $page['url'] ) ) ] = $page;
			}
		}

		$choices = array();
		$woocommerce_active = SiteAssure_Utils::is_woocommerce_active();
		$checkout_id = $woocommerce_active ? (int) wc_get_page_id( 'checkout' ) : 0;
		$account_id = $woocommerce_active ? (int) wc_get_page_id( 'myaccount' ) : 0;
		$add     = function ( $label, $url, $post_id = 0, $recommended = false ) use ( &$choices, $selected, $preselect_recommendations, $checkout_id, $account_id ) {
			$url = preg_replace( '/#.*$/', '', esc_url_raw( $url ) );
			if ( ! $url ) {
				return;
			}
			// Checkout normally redirects when the cart is empty. Account pages
			// often require login. Both can be selected explicitly.
			if ( $recommended && $post_id > 0 && in_array( (int) $post_id, array( $checkout_id, $account_id ), true ) ) {
				$recommended = false;
			}
			$key = strtolower( untrailingslashit( $url ) );
			if ( $post_id && $this->is_onboarding_template_post( $post_id, $url ) ) {
				return;
			}
			if ( isset( $choices[ $key ] ) ) {
				if ( $recommended ) {
					$choices[ $key ]['recommended'] = true;
					if ( $preselect_recommendations ) {
						$choices[ $key ]['selected'] = true;
					}
				}
				return;
			}
			$post_type   = $post_id ? get_post_type( absint( $post_id ) ) : '';
			$type_object = $post_type ? get_post_type_object( $post_type ) : null;
			$choices[ $key ] = array(
				'label'       => sanitize_text_field( $label ),
				'url'         => $url,
				'post_id'     => absint( $post_id ),
				'type_label'  => $type_object && isset( $type_object->labels->singular_name ) ? sanitize_text_field( $type_object->labels->singular_name ) : '',
				'recommended' => (bool) $recommended,
				'selected'    => isset( $selected[ $key ] ) || ( $recommended && $preselect_recommendations ),
			);
		};

		$front_id = absint( get_option( 'page_on_front' ) );
		$add( __( 'Homepage', 'site-assurance' ), home_url( '/' ), $front_id, true );

		// Preserve every page already selected on an existing configuration.
		foreach ( $selected as $page ) {
			$add(
				isset( $page['label'] ) ? $page['label'] : __( 'Critical page', 'site-assurance' ),
				$page['url'] ?? '',
				absint( $page['post_id'] ?? 0 ),
				false
			);
		}

		if ( $woocommerce_active ) {
			foreach ( array( 'shop' => __( 'Shop', 'site-assurance' ), 'cart' => __( 'Cart', 'site-assurance' ), 'myaccount' => __( 'My account', 'site-assurance' ) ) as $key => $label ) {
				$page_id = absint( wc_get_page_id( $key ) );
				if ( $page_id > 0 ) {
					$add( $label, get_permalink( $page_id ), $page_id, true );
				}
			}
		}

		global $wpdb;
		$post_types = $this->critical_content_post_types();

		// Public custom content remains searchable, but onboarding should not
		// guess that every keyword-matching product or event is critical. Pages
		// are the safe default; installations can opt in to other types.
		$recommended_post_types = apply_filters( 'siteassure_onboarding_recommended_post_types', array( 'page' ) );
		$recommended_post_types = array_values(
			array_intersect(
				$post_types,
				array_values( array_filter( array_map( 'sanitize_key', (array) $recommended_post_types ), 'post_type_exists' ) )
			)
		);
		if ( empty( $recommended_post_types ) ) {
			$recommended_post_types = in_array( 'page', $post_types, true ) ? array( 'page' ) : array( reset( $post_types ) );
		}

		$placeholders = implode( ', ', array_fill( 0, count( $recommended_post_types ), '%s' ) );
		$terms = array( 'about', 'contact', 'donate', 'join', 'quote', 'book', 'appointment', 'support', 'wholesale', 'b2b', 'lead', 'inquiry', 'enquiry' );
		$where = array();
		$args  = array();
		foreach ( $terms as $term ) {
			$like    = '%' . $wpdb->esc_like( $term ) . '%';
			$where[] = '(post_title LIKE %s OR post_name LIKE %s)';
			$args[]  = $like;
			$args[]  = $like;
		}
		$sql = "SELECT ID FROM %i WHERE post_type IN ({$placeholders}) AND post_status = 'publish' AND (" . implode( ' OR ', $where ) . ') ORDER BY post_title ASC LIMIT 60'; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		// Query fragments contain only generated placeholders; each post type, LIKE pattern, and identifier is prepared.
		$recommended_ids = $wpdb->get_col( $wpdb->prepare( $sql, array_merge( array( $wpdb->posts ), $recommended_post_types, $args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		foreach ( (array) $recommended_ids as $page_id ) {
			$label = get_the_title( $page_id );
			$slug = get_post_field( 'post_name', $page_id );
			if ( preg_match( '/\b(?:log[\s_-]*in|sign[\s_-]*(?:in|up)|register|registration|create[\s_-]+(?:an[\s_-]+)?account|thank[\s_-]*you|order[\s_-]+received)\b/i', str_replace( '_', ' ', $label . ' ' . $slug ) ) ) {
				continue;
			}
			$add( $label, get_permalink( $page_id ), $page_id, true );
		}

		$event_post_types = array_values(
			array_filter(
				$post_types,
				function ( $post_type ) {
					return $this->is_onboarding_event_post_type( $post_type, get_post_type_object( $post_type ) );
				}
			)
		);
		$starter_excluded_post_types = apply_filters( 'siteassure_onboarding_starter_excluded_post_types', array_merge( array( 'product' ), $event_post_types ) );
		$starter_excluded_post_types = array_values( array_filter( array_map( 'sanitize_key', (array) $starter_excluded_post_types ), 'post_type_exists' ) );
		$starter_post_types          = array_values( array_diff( $post_types, $starter_excluded_post_types ) );
		if ( empty( $starter_post_types ) ) {
			$starter_post_types = $recommended_post_types;
		}

		// Put ordinary WordPress pages first. Custom public content follows in a
		// smaller secondary sample, while events and products remain searchable.
		$starter_ids = get_posts(
			array(
				'post_type'      => in_array( 'page', $post_types, true ) ? array( 'page' ) : $starter_post_types,
				'post_status'    => 'publish',
				'posts_per_page' => 100,
				'orderby'        => array( 'menu_order' => 'ASC', 'title' => 'ASC' ),
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		$custom_starter_types = array_values( array_diff( $starter_post_types, array( 'page' ) ) );
		if ( $custom_starter_types ) {
			$starter_ids = array_merge(
				$starter_ids,
				get_posts(
					array(
						'post_type'      => $custom_starter_types,
						'post_status'    => 'publish',
						'posts_per_page' => 30,
						'orderby'        => array( 'menu_order' => 'ASC', 'title' => 'ASC' ),
						'fields'         => 'ids',
						'no_found_rows'  => true,
					)
				)
			);
		}
		foreach ( (array) $starter_ids as $page_id ) {
			$add( get_the_title( $page_id ), get_permalink( $page_id ), $page_id, false );
		}

		$choices = array_values( $choices );
		usort(
			$choices,
			static function ( $a, $b ) {
				$a_priority = ! empty( $a['selected'] ) ? 0 : ( ! empty( $a['recommended'] ) ? 1 : 2 );
				$b_priority = ! empty( $b['selected'] ) ? 0 : ( ! empty( $b['recommended'] ) ? 1 : 2 );
				if ( $a_priority !== $b_priority ) {
					return $a_priority <=> $b_priority;
				}
				return strcasecmp( $a['label'], $b['label'] );
			}
		);
		return $choices;
	}

	/** Build payment-gateway choices with selected gateways first. */
	private function onboarding_gateway_choices( $settings ) {
		$rows = array();
		foreach ( $this->scanner->get_gateway_data() as $gateway ) {
			if ( empty( $gateway['enabled'] ) ) {
				continue;
			}
			$checked = ! empty( $settings['gateway_baseline_initialized'] )
				? in_array( $gateway['id'], (array) $settings['expected_gateways'], true )
				: ! empty( $gateway['enabled'] );
			$gateway['checked'] = $checked;
			$rows[]             = $gateway;
		}
		usort(
			$rows,
			static function ( $a, $b ) {
				if ( (bool) $a['checked'] !== (bool) $b['checked'] ) {
					return $a['checked'] ? -1 : 1;
				}
				if ( (bool) $a['enabled'] !== (bool) $b['enabled'] ) {
					return $a['enabled'] ? -1 : 1;
				}
				return strcasecmp( (string) ( $a['title'] ?: $a['method_title'] ), (string) ( $b['title'] ?: $b['method_title'] ) );
			}
		);
		return $rows;
	}

	/**
	 * Save the permanent default checkout profile shown during onboarding.
	 *
	 * Additional profiles are preserved when an administrator reruns setup.
	 *
	 * @param array $settings            Current settings.
	 * @param array $posted_profiles     Submitted checkout-profile rows.
	 * @param array $enabled_gateway_ids Enabled gateway IDs.
	 * @return array
	 */
	private function save_onboarding_default_checkout_profile( $settings, $posted_profiles, $enabled_gateway_ids ) {
		$submitted = array();
		foreach ( (array) $posted_profiles as $profile ) {
			if ( ! is_array( $profile ) ) {
				continue;
			}
			$submitted = $profile;
			if ( isset( $profile['id'] ) && 'default' === sanitize_key( $profile['id'] ) ) {
				break;
			}
		}

		if ( ! $submitted ) {
			return $settings;
		}

		$available_currencies     = SiteAssure_Utils::checkout_available_currencies();
		$available_currency_codes = array_keys( $available_currencies );
		$store_currency           = substr( preg_replace( '/[^A-Z0-9]/', '', strtoupper( (string) get_option( 'woocommerce_currency', '' ) ) ), 0, 8 );
		$currency                 = substr( preg_replace( '/[^A-Z0-9]/', '', strtoupper( isset( $submitted['currency'] ) ? $submitted['currency'] : '' ) ), 0, 8 );
		if ( ! $currency || ! in_array( $currency, $available_currency_codes, true ) ) {
			$currency = in_array( $store_currency, $available_currency_codes, true ) ? $store_currency : ( $available_currency_codes ? reset( $available_currency_codes ) : $store_currency );
		}

		$woocommerce       = function_exists( 'WC' ) ? WC() : null;
		$countries         = $woocommerce && $woocommerce->countries ? $woocommerce->countries : null;
		$allowed_countries = $countries ? (array) $countries->get_allowed_countries() : array();
		if ( empty( $allowed_countries ) && $countries ) {
			$allowed_countries = (array) $countries->get_countries();
		}
		$base_location   = function_exists( 'wc_get_base_location' ) ? wc_get_base_location() : array();
		$billing_country = substr( preg_replace( '/[^A-Z]/', '', strtoupper( isset( $submitted['billing_country'] ) ? $submitted['billing_country'] : '' ) ), 0, 2 );
		if ( ! $billing_country || ! isset( $allowed_countries[ $billing_country ] ) ) {
			$billing_country = isset( $base_location['country'] ) && isset( $allowed_countries[ $base_location['country'] ] ) ? $base_location['country'] : '';
		}
		$billing_state = substr( sanitize_text_field( isset( $submitted['billing_state'] ) ? $submitted['billing_state'] : '' ), 0, 80 );
		$country_states = $countries && $billing_country ? (array) $countries->get_states( $billing_country ) : array();
		if ( $country_states && ! isset( $country_states[ $billing_state ] ) ) {
			$billing_state = '';
		}

		$product_id = absint( isset( $submitted['product_id'] ) ? $submitted['product_id'] : 0 );
		$product    = $product_id && function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : false;
		if ( $product_id && ( ! $product || ! in_array( $product->get_type(), array( 'simple', 'variable' ), true ) || empty( SiteAssure_Utils::woocommerce_checkout_candidates( $product_id, 1 ) ) ) ) {
			$product_id = 0;
			$product    = false;
		}

		$profile_gateways = isset( $submitted['expected_gateways'] ) && is_array( $submitted['expected_gateways'] )
			? array_values( array_intersect( array_unique( array_map( 'sanitize_key', $submitted['expected_gateways'] ) ), $enabled_gateway_ids, (array) $settings['expected_gateways'] ) )
			: array();
		$site_language    = get_option( 'WPLANG' );
		$site_language    = str_replace( '_', '-', (string) ( $site_language ? $site_language : 'en_US' ) );
		$default_profile  = array(
			'id'                => 'default',
			'name'              => sanitize_text_field( ! empty( $submitted['name'] ) ? $submitted['name'] : __( 'Default profile', 'site-assurance' ) ),
			'product_id'        => $product_id,
			'language'          => substr( preg_replace( '/[^A-Za-z0-9_-]/', '', $site_language ), 0, 35 ),
			'currency'          => $currency,
			'billing_country'   => $billing_country,
			'billing_state'     => $billing_state,
			'billing_postcode'  => substr( sanitize_text_field( isset( $submitted['billing_postcode'] ) ? $submitted['billing_postcode'] : '' ), 0, 30 ),
			'product_url'       => $product ? esc_url_raw( $product->get_permalink() ) : '',
			'cart_url'          => function_exists( 'wc_get_cart_url' ) ? esc_url_raw( wc_get_cart_url() ) : '',
			'checkout_url'      => function_exists( 'wc_get_checkout_url' ) ? esc_url_raw( wc_get_checkout_url() ) : '',
			'expected_gateways' => $profile_gateways,
		);

		$optional_profiles = array_values( array_filter( SiteAssure_Utils::checkout_profiles( $settings ), static function ( $profile ) {
			return ! isset( $profile['id'] ) || 'default' !== $profile['id'];
		} ) );
		$settings['cloud_woocommerce_profiles']   = array_merge( array( $default_profile ), array_slice( $optional_profiles, 0, SiteAssure_Utils::CHECKOUT_PROFILE_LIMIT - 1 ) );
		$settings['cloud_woocommerce_product_id'] = $product_id;

		return $settings;
	}

	/** Explain the optional service before an administrator begins pairing. */
	private function render_cloud_service_notice() {
		echo '<p class="siteassure-muted">' . esc_html__( 'Sending a verification code shares this website URL, your email, and software/version information with SiteAssure at api.wpsiteassure.com. Completing the connection enables health and monitoring-data synchronization.', 'site-assurance' ) . ' ';
		echo '<a href="' . esc_url( 'https://www.wpsiteassure.com/terms/' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Terms of Service', 'site-assurance' ) . '</a> · ';
		echo '<a href="' . esc_url( 'https://www.wpsiteassure.com/privacy/' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Privacy Policy', 'site-assurance' ) . '</a></p>';
	}

	/** Render the optional first-run configuration wizard. */
	public function render_onboarding() {
		$this->guard();
		$steps   = $this->onboarding_steps();
		$step    = isset( $_GET['step'] ) && is_scalar( $_GET['step'] ) ? sanitize_key( wp_unslash( $_GET['step'] ) ) : 'welcome'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notice  = $this->get_onboarding_notice();
		if ( 'welcome' !== $step && 'complete' !== $step && ! isset( $steps[ $step ] ) ) {
			$step = 'access';
		}
		$settings = SiteAssure_Utils::get_settings();
		$rerun_active = ! empty( $settings['onboarding_completed'] ) && ! empty( $settings['onboarding_rerun_active'] );
		?>
		<div class="wrap siteassure-onboarding">
			<div class="siteassure-onboarding__brand"><span class="siteassure-brand__mark"><?php echo wp_kses( $this->icon( 'shield', 24 ), SiteAssure_Utils::icon_allowed_html() ); ?></span><strong><?php esc_html_e( 'SiteAssure', 'site-assurance' ); ?></strong><span><?php echo esc_html( 'v' . SITEASSURE_VERSION ); ?></span></div>
			<?php if ( 'welcome' !== $step ) : ?>
				<nav class="siteassure-onboarding__progress" aria-label="<?php esc_attr_e( 'Setup progress', 'site-assurance' ); ?>">
					<?php $current_index = 'complete' === $step ? count( $steps ) : array_search( $step, array_keys( $steps ), true ); foreach ( $steps as $key => $label ) : $index = array_search( $key, array_keys( $steps ), true ); ?>
						<span class="<?php echo esc_attr( $index < $current_index ? 'is-complete' : ( $key === $step ? 'is-current' : '' ) ); ?>"><i><?php echo esc_html( $index + 1 ); ?></i><?php echo esc_html( $label ); ?></span>
					<?php endforeach; ?>
				</nav>
			<?php endif; ?>
			<?php if ( $notice ) : ?><div class="siteassure-inline-notice siteassure-inline-notice--<?php echo esc_attr( 'error' === $notice['type'] ? 'critical' : 'pass' ); ?>"><div><strong><?php echo esc_html( 'error' === $notice['type'] ? __( 'Setup needs attention', 'site-assurance' ) : __( 'Setup updated', 'site-assurance' ) ); ?></strong><p><?php echo esc_html( $notice['message'] ); ?></p></div></div><?php endif; ?>
			<div class="siteassure-onboarding__loading" data-siteassure-onboarding-loading hidden><span class="siteassure-spinner is-active"></span><div><strong><?php esc_html_e( 'Saving your setup…', 'site-assurance' ); ?></strong><p><?php esc_html_e( 'Preparing the next step.', 'site-assurance' ); ?></p></div></div>

			<?php if ( 'welcome' === $step ) : ?>
				<section class="siteassure-onboarding__welcome siteassure-card">
					<div class="siteassure-onboarding__hero-icon"><?php echo wp_kses( $this->icon( 'shield', 42 ), SiteAssure_Utils::icon_allowed_html() ); ?></div>
					<span class="siteassure-eyebrow"><?php esc_html_e( 'Welcome to SiteAssure', 'site-assurance' ); ?></span>
					<h1><?php esc_html_e( 'Protect the website functions that generate leads and sales', 'site-assurance' ); ?></h1>
					<p><?php esc_html_e( 'This setup will confirm site access, choose critical pages, select forms and payment gateways, and configure alert delivery. No assurance alerts or emails are sent until setup is finished.', 'site-assurance' ); ?></p>
					<div class="siteassure-onboarding__feature-row"><span><?php echo wp_kses( $this->icon( 'pages', 18 ), SiteAssure_Utils::icon_allowed_html() ); ?><?php esc_html_e( 'Critical pages', 'site-assurance' ); ?></span><span><?php echo wp_kses( $this->icon( 'form', 18 ), SiteAssure_Utils::icon_allowed_html() ); ?><?php esc_html_e( 'Lead forms', 'site-assurance' ); ?></span><span><?php echo wp_kses( $this->icon( 'bell', 18 ), SiteAssure_Utils::icon_allowed_html() ); ?><?php esc_html_e( 'Alerts', 'site-assurance' ); ?></span></div>
					<a class="siteassure-button siteassure-button--primary" href="<?php echo esc_url( add_query_arg( array( 'page' => 'site-assurance-onboarding', 'step' => 'access' ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Start setup', 'site-assurance' ); ?></a>
				</section>
			<?php elseif ( 'access' === $step ) : $access = $this->cloud->get_site_access_status(); ?>
				<section class="siteassure-onboarding__panel siteassure-card">
					<span class="siteassure-eyebrow"><?php esc_html_e( 'Step 1', 'site-assurance' ); ?></span><h1><?php esc_html_e( 'Can SiteAssure reach the frontend?', 'site-assurance' ); ?></h1><p><?php esc_html_e( 'SiteAssure first confirms that the public website is reachable. Authentication fields appear only when server-level protection is detected or the access check needs review.', 'site-assurance' ); ?></p>
					<div class="siteassure-onboarding-access" data-siteassure-onboarding-access role="status" aria-busy="true"><span class="siteassure-spinner is-active" aria-hidden="true"></span><div><strong data-access-title><?php esc_html_e( 'Checking frontend access…', 'site-assurance' ); ?></strong><p data-access-message><?php esc_html_e( 'Testing the homepage without saved credentials.', 'site-assurance' ); ?></p></div></div>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="siteassure-onboarding-form">
						<input type="hidden" name="action" value="siteassure_onboarding_save"><input type="hidden" name="onboarding_step" value="access"><?php wp_nonce_field( 'siteassure_onboarding_save' ); ?>
						<div class="siteassure-onboarding-auth-settings" data-onboarding-auth-settings <?php echo empty( $access['configured'] ) ? 'hidden' : ''; ?>>
							<label class="siteassure-toggle-row"><span><strong><?php esc_html_e( 'This site uses HTTP Basic Authentication', 'site-assurance' ); ?></strong><small><?php esc_html_e( 'Use server-level staging credentials, not a WordPress user account.', 'site-assurance' ); ?></small></span><input type="checkbox" name="http_auth_enabled" value="1" <?php checked( ! empty( $access['configured'] ) ); ?> data-onboarding-auth-toggle><span class="siteassure-toggle"></span></label>
							<div class="siteassure-field-grid" data-onboarding-auth-fields <?php echo empty( $access['configured'] ) ? 'hidden' : ''; ?>><div class="siteassure-field"><label><?php esc_html_e( 'Username', 'site-assurance' ); ?></label><input type="text" name="http_auth_username" value="<?php echo esc_attr( $access['username'] ?? '' ); ?>" autocomplete="username"></div><div class="siteassure-field"><label><?php esc_html_e( 'Password', 'site-assurance' ); ?></label><input type="password" name="http_auth_password" value="" autocomplete="current-password" placeholder="<?php echo ! empty( $access['configured'] ) ? esc_attr__( 'Leave blank to keep saved password', 'site-assurance' ) : ''; ?>"></div></div>
						</div>
						<div class="siteassure-onboarding__actions"><span></span><button class="siteassure-button siteassure-button--primary" type="submit" data-onboarding-access-continue disabled><?php esc_html_e( 'Continue', 'site-assurance' ); ?></button></div>
					</form>
				</section>
			<?php elseif ( 'pages' === $step ) : $choices = $this->onboarding_page_choices(); ?>
				<section class="siteassure-onboarding__panel siteassure-card"><span class="siteassure-eyebrow"><?php esc_html_e( 'Step 2', 'site-assurance' ); ?></span><h1><?php esc_html_e( 'Select critical pages and content', 'site-assurance' ); ?></h1><p><?php esc_html_e( 'Choose the public pages, services, locations, products, or other content that must remain reachable for leads, customers, or sales. Blog posts are excluded.', 'site-assurance' ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="siteassure-onboarding-form"><input type="hidden" name="action" value="siteassure_onboarding_save"><input type="hidden" name="onboarding_step" value="pages"><?php wp_nonce_field( 'siteassure_onboarding_save' ); ?>
						<div class="siteassure-onboarding-page-search"><label for="siteassure-onboarding-page-search"><?php esc_html_e( 'Find other published public content', 'site-assurance' ); ?></label><div><input id="siteassure-onboarding-page-search" type="search" placeholder="<?php esc_attr_e( 'Search by title or slug', 'site-assurance' ); ?>" data-onboarding-page-search autocomplete="off"><span class="siteassure-spinner" data-onboarding-page-search-spinner></span></div><small data-onboarding-page-search-status><?php esc_html_e( 'Recommended and commonly used public content is shown first.', 'site-assurance' ); ?></small></div>
						<div class="siteassure-onboarding-choice-list" data-onboarding-page-list><?php foreach ( $choices as $index => $choice ) : ?><label class="siteassure-choice-card" data-page-url="<?php echo esc_attr( strtolower( untrailingslashit( $choice['url'] ) ) ); ?>"><input type="checkbox" name="critical_pages[<?php echo esc_attr( $index ); ?>][enabled]" value="1" <?php checked( ! empty( $choice['selected'] ) ); ?>><input type="hidden" name="critical_pages[<?php echo esc_attr( $index ); ?>][label]" value="<?php echo esc_attr( $choice['label'] ); ?>"><input type="hidden" name="critical_pages[<?php echo esc_attr( $index ); ?>][url]" value="<?php echo esc_attr( $choice['url'] ); ?>"><input type="hidden" name="critical_pages[<?php echo esc_attr( $index ); ?>][post_id]" value="<?php echo esc_attr( $choice['post_id'] ); ?>"><span class="siteassure-choice-card__check"><?php echo wp_kses( $this->icon( 'check', 14 ), SiteAssure_Utils::icon_allowed_html() ); ?></span><span class="siteassure-choice-card__body"><strong><?php echo esc_html( $choice['label'] ); ?><?php if ( ! empty( $choice['type_label'] ) ) : ?> <small><?php echo esc_html( $choice['type_label'] ); ?></small><?php endif; ?><?php if ( $choice['recommended'] ) : ?> <small><?php esc_html_e( 'Recommended', 'site-assurance' ); ?></small><?php endif; ?></strong><span><?php echo esc_html( $choice['url'] ); ?></span></span></label><?php endforeach; ?></div>
						<div class="siteassure-onboarding__actions"><a class="siteassure-text-button" href="<?php echo esc_url( add_query_arg( array( 'page' => 'site-assurance-onboarding', 'step' => 'access' ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Back', 'site-assurance' ); ?></a><button class="siteassure-button siteassure-button--primary" type="submit"><?php esc_html_e( 'Continue', 'site-assurance' ); ?></button></div></form>
				</section>
			<?php elseif ( 'plugins' === $step ) : $protected_plugins = array_values( array_filter( $this->capabilities->get_plugin_inventory(), static function ( $plugin ) { return ! empty( $plugin['active'] ) && ! empty( $plugin['protected'] ); } ) ); ?>
				<section class="siteassure-onboarding__panel siteassure-card"><span class="siteassure-eyebrow"><?php esc_html_e( 'Step 3', 'site-assurance' ); ?></span><h1><?php esc_html_e( 'Know which plugins are protected', 'site-assurance' ); ?></h1><p><?php esc_html_e( 'Protected plugins support functionality that matters to this website. SiteAssure reports every unplanned deactivation so you can investigate before leads, layouts, email, bookings, or sales are affected.', 'site-assurance' ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="siteassure-onboarding-form"><input type="hidden" name="action" value="siteassure_onboarding_save"><input type="hidden" name="onboarding_step" value="plugins"><?php wp_nonce_field( 'siteassure_onboarding_save' ); ?>
						<div class="siteassure-inline-notice"><div><strong><?php esc_html_e( 'You can protect more plugins later', 'site-assurance' ); ?></strong><p><?php esc_html_e( 'Only the active plugins already protected are shown here. Visit Monitoring at any time to add other active plugins. Continuing from this screen does not change your selections.', 'site-assurance' ); ?></p></div></div>
						<div class="siteassure-onboarding-choice-list siteassure-onboarding-protected-list"><?php foreach ( $protected_plugins as $plugin ) : ?><div class="siteassure-choice-card siteassure-choice-card--display"><span class="siteassure-choice-card__body"><strong><?php echo esc_html( $plugin['name'] ); ?></strong><span><?php echo esc_html( $plugin['version'] ? sprintf( /* translators: %s: software version. */ __( 'Version %s', 'site-assurance' ), $plugin['version'] ) : __( 'Version not reported', 'site-assurance' ) ); ?></span></span><span class="siteassure-badge siteassure-badge--pass"><?php esc_html_e( 'Protected', 'site-assurance' ); ?></span></div><?php endforeach; ?><?php if ( ! $protected_plugins ) : ?><div class="siteassure-empty"><h3><?php esc_html_e( 'No active plugins are protected yet', 'site-assurance' ); ?></h3><p><?php esc_html_e( 'You can continue now and choose important active plugins from Monitoring later.', 'site-assurance' ); ?></p></div><?php endif; ?></div>
						<div class="siteassure-onboarding__actions"><a class="siteassure-text-button" href="<?php echo esc_url( add_query_arg( array( 'page' => 'site-assurance-onboarding', 'step' => 'pages' ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Back', 'site-assurance' ); ?></a><button class="siteassure-button siteassure-button--primary" type="submit"><?php esc_html_e( 'Continue', 'site-assurance' ); ?></button></div></form>
				</section>
			<?php elseif ( 'forms' === $step ) : $groups = $this->form_auditor->get_provider_groups(); $has_forms = (bool) array_filter( $groups, static function ( $group ) { return ! empty( $group['forms'] ); } ); ?>
				<section class="siteassure-onboarding__panel siteassure-card"><span class="siteassure-eyebrow"><?php esc_html_e( 'Step 4', 'site-assurance' ); ?></span><h1><?php esc_html_e( 'Choose forms to track', 'site-assurance' ); ?></h1><p><?php esc_html_e( 'Select the forms whose availability and submission activity matter to the business. Opt-in-only forms can be tracked for visibility and real activity, but are not submitted by controlled cloud tests. Published pages are scanned to locate forms before you choose what to monitor. Each form appears once with its known locations.', 'site-assurance' ); ?></p>
					<?php if ( $has_forms ) { $this->onboarding_form_discovery_panel(); } ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="siteassure-onboarding-form"><input type="hidden" name="action" value="siteassure_onboarding_save"><input type="hidden" name="onboarding_step" value="forms"><?php wp_nonce_field( 'siteassure_onboarding_save' ); ?>
						<div class="siteassure-onboarding-provider-list" data-form-monitor-limit="<?php echo esc_attr( SiteAssure_Utils::FORM_MONITOR_LIMIT ); ?>"><?php $this->form_discovery_inventory( $groups, (array) $settings['tracked_forms'], $settings ); ?><p class="siteassure-muted" data-form-monitor-limit-message aria-live="polite"><?php echo esc_html( sprintf( /* translators: %d: maximum tracked forms per website. */ __( 'Choose up to %d forms on this website.', 'site-assurance' ), SiteAssure_Utils::FORM_MONITOR_LIMIT ) ); ?></p></div>
						<div class="siteassure-field"><label><?php esc_html_e( 'Default no-submission alert', 'site-assurance' ); ?></label><select name="form_inactivity_days_global"><?php foreach ( array( 0 => __( 'Disabled', 'site-assurance' ), 3 => __( 'After 3 days', 'site-assurance' ), 7 => __( 'After 7 days', 'site-assurance' ), 14 => __( 'After 14 days', 'site-assurance' ), 30 => __( 'After 30 days', 'site-assurance' ) ) as $days => $label ) : ?><option value="<?php echo esc_attr( $days ); ?>" <?php selected( absint( $settings['form_inactivity_days_global'] ), $days ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></div>
						<div class="siteassure-onboarding__actions"><a class="siteassure-text-button" href="<?php echo esc_url( add_query_arg( array( 'page' => 'site-assurance-onboarding', 'step' => 'plugins' ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Back', 'site-assurance' ); ?></a><button class="siteassure-button siteassure-button--primary" type="submit"><?php esc_html_e( 'Continue', 'site-assurance' ); ?></button></div></form>
				</section>
			<?php elseif ( 'woocommerce' === $step ) :
				$gateways             = $this->onboarding_gateway_choices( $settings );
				$cloud_products       = $this->woocommerce_cloud_products();
				$checkout_profiles    = SiteAssure_Utils::checkout_profiles( $settings );
				$default_profile      = ! empty( $checkout_profiles[0] ) ? $checkout_profiles[0] : array();
				$checkout_currencies  = SiteAssure_Utils::checkout_available_currencies();
				$checkout_countries   = array();
				$checkout_states      = array();
				$checkout_access_mode   = SiteAssure_Utils::woocommerce_checkout_access_mode();
				$test_user_status       = $this->cloud->get_woocommerce_test_user_status();
				$can_toggle_test_user   = $test_user_status['configured']
					? $this->cloud->can_manage_woocommerce_test_user( 'remove', $test_user_status['user_id'] )
					: ! $test_user_status['has_record'] && $this->cloud->can_manage_woocommerce_test_user( 'create' );
				$preselected_gateways = array_values( array_filter( array_map( static function ( $gateway ) {
					return ! empty( $gateway['checked'] ) ? sanitize_key( $gateway['id'] ) : '';
				}, $gateways ) ) );
				foreach ( $checkout_profiles as $profile ) {
					if ( isset( $profile['id'] ) && 'default' === $profile['id'] ) {
						$default_profile = $profile;
						break;
					}
				}
				$default_profile['id'] = 'default';
				if ( empty( $default_profile['name'] ) ) {
					$default_profile['name'] = __( 'Default profile', 'site-assurance' );
				}
				if ( empty( $settings['gateway_baseline_initialized'] ) && empty( $default_profile['expected_gateways'] ) ) {
					$default_profile['expected_gateways'] = $preselected_gateways;
				}
				if ( function_exists( 'WC' ) && WC()->countries ) {
					$checkout_countries = (array) WC()->countries->get_allowed_countries();
					if ( empty( $checkout_countries ) ) {
						$checkout_countries = (array) WC()->countries->get_countries();
					}
					$checkout_states = (array) WC()->countries->get_states();
				}
			?>
				<section class="siteassure-onboarding__panel siteassure-card">
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="siteassure-onboarding-form" data-siteassure-test-user-configured="<?php echo esc_attr( $test_user_status['configured'] ? '1' : '0' ); ?>" data-siteassure-test-user-removal-warning="<?php esc_attr_e( 'Remove the Assurance Test User and revoke its saved checkout credentials?', 'site-assurance' ); ?>">
						<input type="hidden" name="action" value="siteassure_onboarding_save"><input type="hidden" name="onboarding_step" value="woocommerce"><?php wp_nonce_field( 'siteassure_onboarding_save' ); ?>
						<div class="siteassure-onboarding-commerce-step">
							<span class="siteassure-eyebrow"><?php esc_html_e( 'WooCommerce · Step 1 of 2', 'site-assurance' ); ?></span>
							<h1><?php esc_html_e( 'Select expected payment gateways', 'site-assurance' ); ?></h1>
							<p><?php esc_html_e( 'Active gateways are preselected. SiteAssure will report when an expected gateway is disabled, unregistered, or missing from supported cloud checkout checks.', 'site-assurance' ); ?></p>
							<div class="siteassure-onboarding-choice-list"><?php foreach ( $gateways as $gateway ) : $checked = ! empty( $gateway['checked'] ); ?><label class="siteassure-choice-card"><input type="checkbox" name="expected_gateways[]" value="<?php echo esc_attr( $gateway['id'] ); ?>" <?php checked( $checked ); ?>><span class="siteassure-choice-card__check"><?php echo wp_kses( $this->icon( 'check', 14 ), SiteAssure_Utils::icon_allowed_html() ); ?></span><span class="siteassure-choice-card__body"><strong><?php echo esc_html( $gateway['title'] ?: $gateway['method_title'] ); ?></strong><span><?php echo esc_html( $gateway['id'] ); ?></span></span><span class="siteassure-badge siteassure-badge--pass"><?php esc_html_e( 'Enabled', 'site-assurance' ); ?></span></label><?php endforeach; ?></div>
						</div>
						<div class="siteassure-onboarding-commerce-step siteassure-onboarding-commerce-step--profile">
							<span class="siteassure-eyebrow"><?php esc_html_e( 'WooCommerce · Step 2 of 2', 'site-assurance' ); ?></span>
							<h2><?php esc_html_e( 'Confirm your default checkout profile', 'site-assurance' ); ?></h2>
							<p><?php esc_html_e( 'The default profile tells the cloud journey which currency, customer location, and payment gateways to expect. Product selection is automatic unless you choose an advanced override.', 'site-assurance' ); ?></p>
							<div class="siteassure-onboarding-profile-intro">
								<div class="siteassure-checkout-profiles" data-siteassure-checkout-profiles data-checkout-profile-limit="<?php echo esc_attr( SiteAssure_Utils::CHECKOUT_PROFILE_LIMIT ); ?>" data-checkout-states="<?php echo esc_attr( wp_json_encode( $checkout_states ) ); ?>">
									<?php $this->checkout_profile_row( 0, $default_profile, $cloud_products, $gateways, $checkout_countries, $checkout_states, $checkout_currencies, true ); ?>
								</div>
								<div class="siteassure-onboarding-profile-note"><strong><?php esc_html_e( 'Sell to multiple markets?', 'site-assurance' ); ?></strong><p><?php esc_html_e( 'When cloud checkout monitoring is available, you can create additional profiles from the WooCommerce screen for other countries, provinces or states, currencies, and gateway combinations.', 'site-assurance' ); ?></p></div>
							</div>
							<?php if ( 'login_required' === $checkout_access_mode ) : ?>
								<div class="siteassure-inline-notice siteassure-inline-notice--warning siteassure-section-card--spaced">
									<div><strong><?php esc_html_e( 'Customer login is required for checkout', 'site-assurance' ); ?></strong><p><?php esc_html_e( 'To verify products, the cart, checkout, and payment gateways, SiteAssure can create a least-privilege WooCommerce customer named “Assurance Test User.” Its strong password is encrypted locally and in the cloud, no order is placed, and no administrator access is granted.', 'site-assurance' ); ?></p>
										<?php if ( $can_toggle_test_user ) : ?>
											<input type="hidden" name="woocommerce_test_customer_enabled" value="0">
											<label class="siteassure-toggle-row"><span><strong><?php esc_html_e( 'Create and use an Assurance Test User', 'site-assurance' ); ?></strong><small><?php esc_html_e( 'Turning this option off removes the managed test customer and revokes its saved checkout credentials.', 'site-assurance' ); ?></small></span><input type="checkbox" name="woocommerce_test_customer_enabled" value="1" data-siteassure-test-user-toggle <?php checked( $test_user_status['configured'] ); ?>><span class="siteassure-toggle"></span></label>
										<?php elseif ( $test_user_status['has_record'] && ! $test_user_status['configured'] ) : ?>
											<p><?php esc_html_e( 'Review the saved Assurance Test User on the WooCommerce screen before creating a replacement.', 'site-assurance' ); ?></p>
										<?php else : ?>
											<p><?php esc_html_e( 'You can continue with setup. Creating or removing the Assurance Test User requires WordPress user-management permission.', 'site-assurance' ); ?></p>
										<?php endif; ?>
									</div>
								</div>
							<?php elseif ( 'account_creation_at_checkout' === $checkout_access_mode ) : ?>
								<div class="siteassure-inline-notice siteassure-inline-notice--pass siteassure-section-card--spaced">
									<div><strong><?php esc_html_e( 'Checkout creates the customer account', 'site-assurance' ); ?></strong><p><?php esc_html_e( 'The cloud journey can verify checkout and payment gateways anonymously because WooCommerce creates an account only if an order is submitted. SiteAssure never submits the order, so no test customer is required.', 'site-assurance' ); ?></p></div>
								</div>
							<?php endif; ?>
						</div>
						<div class="siteassure-onboarding__actions"><a class="siteassure-text-button" href="<?php echo esc_url( add_query_arg( array( 'page' => 'site-assurance-onboarding', 'step' => 'forms' ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Back', 'site-assurance' ); ?></a><button class="siteassure-button siteassure-button--primary" type="submit"><?php esc_html_e( 'Continue', 'site-assurance' ); ?></button></div>
					</form>
				</section>
			<?php elseif ( 'alerts' === $step ) : $notification_email = SiteAssure_Utils::get_notification_email( $settings ); $connection = $this->cloud->get_connection(); $cloud_alerts_active = $this->cloud->is_reporting_active(); if ( empty( $settings['notification_email_customized'] ) && ! empty( $connection['email'] ) && is_email( $connection['email'] ) ) { $notification_email = sanitize_email( $connection['email'] ); } ?>
				<section class="siteassure-onboarding__panel siteassure-card"><span class="siteassure-eyebrow"><?php esc_html_e( 'Alerts', 'site-assurance' ); ?></span><h1><?php esc_html_e( 'Choose how SiteAssure should notify you', 'site-assurance' ); ?></h1><p><?php echo esc_html( $cloud_alerts_active ? __( 'Cloud reporting is active, so monitoring alerts, recoveries, and summaries will be sent once by SiteAssure Cloud. These choices sync with the cloud app. SiteAssure also verifies outgoing WordPress email automatically when recent form testing has not already provided coverage.', 'site-assurance' ) : __( 'Enter the email address that should receive notifications, then choose the types of updates you want SiteAssure to send.', 'site-assurance' ) ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="siteassure-onboarding-form"><input type="hidden" name="action" value="siteassure_onboarding_save"><input type="hidden" name="onboarding_step" value="alerts"><?php wp_nonce_field( 'siteassure_onboarding_save' ); ?><div class="siteassure-field"><label><?php esc_html_e( 'Notification email', 'site-assurance' ); ?></label><input type="email" name="notification_email" value="<?php echo esc_attr( $notification_email ); ?>" required></div><div class="siteassure-field-grid"><label class="siteassure-toggle-row"><span><strong><?php esc_html_e( 'Scheduled issue alerts', 'site-assurance' ); ?></strong><small><?php esc_html_e( 'Email when a scheduled scan finds a new warning or critical issue.', 'site-assurance' ); ?></small></span><input type="checkbox" name="email_alerts" value="1" <?php checked( ! empty( $settings['email_alerts'] ) ); ?>><span class="siteassure-toggle"></span></label><label class="siteassure-toggle-row"><span><strong><?php esc_html_e( 'Recovery confirmations', 'site-assurance' ); ?></strong><small><?php esc_html_e( 'Email when a previously reported issue becomes healthy.', 'site-assurance' ); ?></small></span><input type="checkbox" name="recovery_emails" value="1" <?php checked( ! empty( $settings['recovery_emails'] ) ); ?>><span class="siteassure-toggle"></span></label><label class="siteassure-toggle-row"><span><strong><?php esc_html_e( 'Weekly assurance summary', 'site-assurance' ); ?></strong><small><?php esc_html_e( 'Receive a weekly status summary even when the site is healthy.', 'site-assurance' ); ?></small></span><input type="checkbox" name="weekly_assurance_summary" value="1" <?php checked( ! empty( $settings['weekly_assurance_summary'] ) ); ?>><span class="siteassure-toggle"></span></label><div class="siteassure-toggle-row"><span><strong><?php esc_html_e( 'Automatic email delivery backup', 'site-assurance' ); ?></strong><small><?php esc_html_e( 'SiteAssure sends a privacy-safe backup message only when a recent controlled form email has not already verified delivery.', 'site-assurance' ); ?></small></span><span class="siteassure-badge siteassure-badge--pass"><?php esc_html_e( 'Automatic', 'site-assurance' ); ?></span></div></div><div class="siteassure-onboarding__actions"><a class="siteassure-text-button" href="<?php echo esc_url( add_query_arg( array( 'page' => 'site-assurance-onboarding', 'step' => 'cloud' ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Back', 'site-assurance' ); ?></a><button class="siteassure-button siteassure-button--primary" type="submit"><?php esc_html_e( 'Finish setup', 'site-assurance' ); ?></button></div></form>
				</section>
			<?php elseif ( 'cloud' === $step ) : $pairing = $this->cloud->get_pairing(); $connected = $this->cloud->is_connected(); ?>
				<section class="siteassure-onboarding__panel siteassure-card"><span class="siteassure-eyebrow"><?php esc_html_e( 'Free cloud monitoring', 'site-assurance' ); ?></span><h1><?php esc_html_e( 'Connect Free SiteAssure Cloud', 'site-assurance' ); ?></h1><p><?php esc_html_e( 'Connect this website for independent uptime monitoring, centralized status history, and supported remote transaction checks. Enter your email address and use the one-time verification code to create or access your free cloud account.', 'site-assurance' ); ?></p>
					<?php if ( $connected ) : ?>
						<div class="siteassure-inline-notice siteassure-inline-notice--pass"><div><strong><?php esc_html_e( 'Cloud account connected', 'site-assurance' ); ?></strong><p><?php esc_html_e( 'This website can now send monitoring results to SiteAssure Cloud and receive the features included with its plan.', 'site-assurance' ); ?></p></div></div>
					<?php elseif ( ! empty( $pairing['pairing_id'] ) ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="siteassure-onboarding-form" data-siteassure-cloud-connect><input type="hidden" name="action" value="siteassure_onboarding_save"><input type="hidden" name="onboarding_step" value="cloud"><input type="hidden" name="cloud_intent" value="verify"><?php wp_nonce_field( 'siteassure_onboarding_save' ); ?><div class="siteassure-field"><label><?php esc_html_e( 'Verification code', 'site-assurance' ); ?></label><input type="text" name="cloud_code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required placeholder="123456"><p><?php echo esc_html( sprintf( /* translators: %s: verification email address. */ __( 'Code sent to %s.', 'site-assurance' ), $pairing['email'] ?? '' ) ); ?></p></div>
							<div class="siteassure-onboarding__actions siteassure-onboarding__actions--cloud">
								<button class="siteassure-button siteassure-button--primary" type="submit"><?php esc_html_e( 'Verify and continue', 'site-assurance' ); ?></button>
							</div>
						</form>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="siteassure-onboarding-change-email"><input type="hidden" name="action" value="siteassure_onboarding_save"><input type="hidden" name="onboarding_step" value="cloud"><input type="hidden" name="cloud_intent" value="change_email"><?php wp_nonce_field( 'siteassure_onboarding_save' ); ?><button class="siteassure-text-button" type="submit"><?php esc_html_e( 'Use a different email address', 'site-assurance' ); ?></button></form>
					<?php else : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="siteassure-onboarding-form"><input type="hidden" name="action" value="siteassure_onboarding_save"><input type="hidden" name="onboarding_step" value="cloud"><input type="hidden" name="cloud_intent" value="request"><?php wp_nonce_field( 'siteassure_onboarding_save' ); ?><div class="siteassure-field"><label><?php esc_html_e( 'Cloud account email', 'site-assurance' ); ?></label><input type="email" name="cloud_email" value="<?php echo esc_attr( SiteAssure_Utils::get_notification_email( $settings ) ); ?>" required><p><?php esc_html_e( 'This address will also be suggested for local SiteAssure notifications on the next step.', 'site-assurance' ); ?></p></div><?php $this->render_cloud_service_notice(); ?>
							<div class="siteassure-onboarding__actions siteassure-onboarding__actions--cloud">
								<button class="siteassure-button siteassure-button--secondary siteassure-onboarding__send-code" type="submit"><?php esc_html_e( 'Send verification code', 'site-assurance' ); ?></button>
							</div>
						</form>
					<?php endif; ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="siteassure-onboarding-skip"><input type="hidden" name="action" value="siteassure_onboarding_save"><input type="hidden" name="onboarding_step" value="cloud"><input type="hidden" name="cloud_intent" value="skip"><?php wp_nonce_field( 'siteassure_onboarding_save' ); ?><a class="siteassure-text-button" href="<?php echo esc_url( add_query_arg( array( 'page' => 'site-assurance-onboarding', 'step' => SiteAssure_Utils::is_woocommerce_active() ? 'woocommerce' : 'forms' ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Back', 'site-assurance' ); ?></a><button class="siteassure-button siteassure-button--primary" type="submit"><?php echo $connected ? esc_html__( 'Continue to alerts', 'site-assurance' ) : esc_html__( 'Skip cloud and continue', 'site-assurance' ); ?></button></form>
				</section>
			<?php elseif ( 'complete' === $step ) : $discover_forms = ! empty( $_GET['discover_forms'] ) /* phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only discovery status; no state changes. */; $location_discovery = $discover_forms ? $this->form_auditor->get_form_location_discovery_status() : array(); $discovery_status = $discover_forms ? sanitize_key( $location_discovery['status'] ) : 'skipped'; $discovery_pending = $discover_forms && ( in_array( $discovery_status, array( 'idle', 'running' ), true ) || ! get_option( 'siteassure_form_frontend_initial_discovery_v1', 0 ) ); ?>
				<section class="siteassure-onboarding__panel siteassure-card siteassure-onboarding__complete">
					<div class="siteassure-onboarding__hero-icon"><?php echo wp_kses( $this->icon( 'check', 34 ), SiteAssure_Utils::icon_allowed_html() ); ?></div>
					<span class="siteassure-eyebrow"><?php esc_html_e( 'Setup complete', 'site-assurance' ); ?></span>
					<h1><?php esc_html_e( 'SiteAssure is preparing your first baseline', 'site-assurance' ); ?></h1>
					<p><?php echo esc_html( $discover_forms ? ( $discovery_pending ? __( 'A smart frontend scan is locating supported forms on published pages. You can go to the dashboard now; discovery will continue in the background if you leave this screen.', 'site-assurance' ) : __( 'Your form discovery is complete. SiteAssure is establishing the remaining page, plugin, mail, and commerce baseline in the background.', 'site-assurance' ) ) : __( 'Your monitoring selections are saved. SiteAssure is establishing the first page, plugin, mail, and commerce baseline in the background.', 'site-assurance' ) ); ?></p>
					<?php if ( $discover_forms ) : ?><div class="siteassure-form-location-discovery siteassure-form-location-discovery--onboarding"
						data-siteassure-form-location-discovery
						data-status="<?php echo esc_attr( $discovery_status ); ?>"
						data-mode="smart"
						data-auto-start="<?php echo esc_attr( $discovery_pending ? '1' : '0' ); ?>"
						data-complete-heading="<?php esc_attr_e( 'Form discovery complete', 'site-assurance' ); ?>"
						data-complete-message="<?php esc_attr_e( 'Smart discovery is complete. Your form locations have been saved.', 'site-assurance' ); ?>">
						<div class="siteassure-form-location-discovery__content"><div class="siteassure-form-icon"><?php echo wp_kses( $this->icon( 'form', 20 ), SiteAssure_Utils::icon_allowed_html() ); ?></div><div><h2 data-form-location-heading><?php echo esc_html( $discovery_pending ? __( 'Finding forms in rendered pages', 'site-assurance' ) : __( 'Form discovery complete', 'site-assurance' ) ); ?></h2><p data-form-location-message><?php echo esc_html( 'complete' === $discovery_status ? ( absint( $location_discovery['total'] ) ? sprintf( /* translators: %1$d: checked URL count, %2$d: placement count. */ __( 'Smart discovery checked %1$d URLs and found %2$d placements.', 'site-assurance' ), absint( $location_discovery['total'] ), absint( $location_discovery['found'] ) ) : sprintf( /* translators: %d: placement count from an earlier completed discovery. */ __( 'The latest available discovery found %d form placements.', 'site-assurance' ), absint( $location_discovery['found'] ) ) ) : sprintf( /* translators: %1$d: processed URL count, %2$d: total URL count. */ __( 'Checking frontend URLs: %1$d of %2$d.', 'site-assurance' ), absint( $location_discovery['processed'] ), absint( $location_discovery['total'] ) ) ); ?></p></div></div>
						<div class="siteassure-form-location-discovery__progress" aria-hidden="true"><span style="width: <?php echo esc_attr( absint( $location_discovery['percent'] ) ); ?>%" data-form-location-progress></span></div>
						<small data-form-location-error hidden></small>
					</div><?php endif; ?>
					<div class="siteassure-onboarding__actions siteassure-onboarding__actions--complete"><a class="siteassure-button siteassure-button--primary" href="<?php echo esc_url( admin_url( 'admin.php?page=site-assurance' ) ); ?>"><?php esc_html_e( 'Go to dashboard', 'site-assurance' ); ?></a></div>
				</section>
			<?php endif; ?>
			<?php if ( $rerun_active && 'complete' !== $step ) : ?><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="siteassure-onboarding__exit"><input type="hidden" name="action" value="siteassure_exit_onboarding"><?php wp_nonce_field( 'siteassure_exit_onboarding' ); ?><button type="submit" class="siteassure-text-button"><?php esc_html_e( 'Exit setup wizard', 'site-assurance' ); ?></button></form><?php endif; ?>
			<?php $this->cloud_connection_overlay(); ?>
		</div>
		<?php
	}

	/**
	 * AJAX scan endpoint.
	 *
	 * @return void
	 */
	public function ajax_run_scan() {
		check_ajax_referer( 'siteassure_admin', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to run this scan.', 'site-assurance' ) ), 403 );
		}

		$scan = $this->scanner->run( 'manual' );
		if ( empty( $scan['id'] ) ) {
			wp_send_json_error(
				array( 'message' => __( 'The scan completed, but WordPress could not save the result. SiteAssure attempted to repair its database tables; check the database error log and try again.', 'site-assurance' ) ),
				500
			);
		}
		$this->cloud->flush_outbox( true );
		$cloud_connected  = $this->cloud->is_connected();
		$cloud_score      = $cloud_connected ? $this->cloud->get_monitoring_score() : array();
		$cloud_score_value = $cloud_connected && isset( $cloud_score['score'] ) && is_numeric( $cloud_score['score'] ) ? max( 0, min( 100, absint( $cloud_score['score'] ) ) ) : null;
		$score_limited    = ( $cloud_connected && isset( $cloud_score['score_cap'] ) && is_numeric( $cloud_score['score_cap'] ) && absint( $cloud_score['score_cap'] ) < 100 );

		wp_send_json_success(
			array(
				'score'    => $cloud_connected ? $cloud_score_value : $this->display_score( $scan['score'] ),
				'score_limited' => $score_limited,
				'status'   => $scan['status'],
				'counts'   => $scan['counts'],
				'duration' => $scan['duration_ms'],
				'message'  => __( 'Assurance scan completed.', 'site-assurance' ),
			)
		);
	}

	/**
	 * Report when the dashboard can replace its first-scan animation with a score.
	 *
	 * @return void
	 */
	public function ajax_initial_scan_status() {
		check_ajax_referer( 'siteassure_admin', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to refresh the scan status.', 'site-assurance' ) ), 403 );
		}

		$latest          = $this->normalize_latest_scan( $this->logger->get_latest_scan() );
		$cloud_connected = $this->cloud->is_connected();
		$cloud_score     = array();
		if ( $cloud_connected ) {
			// Refresh at a bounded cadence while the first local and cloud results are
			// settling so a completed score can replace the animation without a
			// manual browser refresh.
			$this->cloud->maybe_sync_state( 10 );
			$cloud_score = $this->cloud->get_monitoring_score();
		}

		$cloud_ready = $cloud_connected && isset( $cloud_score['score'] ) && is_numeric( $cloud_score['score'] );
		$ready       = $cloud_connected ? $cloud_ready : (bool) $latest;
		wp_send_json_success(
			array(
				'ready'          => $ready,
				'local_complete' => (bool) $latest,
				'running'        => (bool) get_transient( 'siteassure_onboarding_initial_scan_running' ),
			)
		);
	}

	/**
	 * Save monitoring configuration.
	 *
	 * @return void
	 */
	public function save_monitoring() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'site-assurance' ) );
		}

		check_admin_referer( 'siteassure_save_monitoring' );

		$settings          = SiteAssure_Utils::get_settings();
		$previous_settings = $settings;
		$pages             = isset( $_POST['critical_pages'] ) && is_array( $_POST['critical_pages'] ) ? siteassure_sanitize_request( wp_unslash( $_POST['critical_pages'] ), 'critical_pages' ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$clean             = array();

		foreach ( $pages as $page ) {
			$label   = isset( $page['label'] ) ? sanitize_text_field( $page['label'] ) : '';
			$url     = isset( $page['url'] ) ? SiteAssure_Utils::sanitize_monitor_url( $page['url'] ) : '';
			$post_id = isset( $page['post_id'] ) ? absint( $page['post_id'] ) : 0;

			if ( $url ) {
				if ( ! $post_id ) {
					$site_host = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
					$url_host  = wp_parse_url( $url, PHP_URL_HOST );
					if ( $site_host && $url_host && strtolower( $site_host ) === strtolower( $url_host ) ) {
						$post_id = absint( url_to_postid( $url ) );
					}
				}

				$clean[] = array(
					'label'   => $label ? $label : __( 'Critical page', 'site-assurance' ),
					'url'     => $url,
					'post_id' => $post_id,
				);
			}
		}

		$settings['critical_pages'] = $clean;

		$inventory       = $this->capabilities->get_plugin_inventory();
		$installed_files = array_values( wp_list_pluck( $inventory, 'file' ) );
		$active_files    = array_values( wp_list_pluck( array_filter( $inventory, static function ( $plugin ) { return ! empty( $plugin['active'] ); } ), 'file' ) );
		$provider_counts = SiteAssure_Utils::monitored_form_provider_counts( $settings );
		$optional_form_files = array_values( array_filter( $installed_files, static function ( $file ) use ( $provider_counts ) {
			$provider = SiteAssure_Utils::form_provider_for_plugin( $file );
			return in_array( $provider, array( 'cf7', 'wpforms', 'gravityforms', 'formidable', 'ninjaforms' ), true ) && empty( $provider_counts[ $provider ] );
		} ) );
		$inactive_protected = array_values( array_diff( array_intersect( (array) $settings['protected_plugins'], $installed_files ), $active_files ) );
		$inactive_protected = array_values( array_diff( $inactive_protected, $optional_form_files ) );
		$unavailable_protected = array_values( array_diff( (array) $settings['protected_plugins'], $installed_files ) );
		$protected       = isset( $_POST['protected_plugins'] ) && is_array( $_POST['protected_plugins'] )
			? array_values( array_unique( siteassure_sanitize_request( wp_unslash( $_POST['protected_plugins'] ), 'text_list' ) ) ) // phpcs:ignore WordPress.Security.NonceVerification.Missing
			: array();
		$protected       = array_values( array_intersect( $protected, array_merge( $active_files, $optional_form_files ) ) );
		$protected       = array_values( array_unique( array_merge( $protected, $this->capabilities->get_automatically_protected_plugins(), $inactive_protected, $unavailable_protected ) ) );
		$protected       = $this->capabilities->expand_protected_selection( $protected );

		$settings['protected_plugins']             = $protected;
		$settings['protected_plugins_initialized'] = 1;
		$settings['protection_ui_version']          = 2;
		$settings['protected_capabilities']         = $this->capabilities->build_capabilities_from_selection(
			$protected,
			isset( $settings['protected_capabilities'] ) ? (array) $settings['protected_capabilities'] : array()
		);
		$settings['capability_tracking_initialized'] = 1;

		update_option( 'siteassure_settings', $settings, false );
		$this->scanner->reconcile_monitoring_configuration( $previous_settings, $settings );
		delete_option( 'siteassure_protected_runtime' );
		do_action( 'siteassure_monitoring_settings_changed' );
		if ( $this->cloud->is_connected() ) {
			$remote_result = $this->cloud->send_remote_monitors();
			if ( ! is_wp_error( $remote_result ) ) {
				wp_clear_scheduled_hook( 'siteassure_cloud_remote_monitors_soon' );
			}
		}

		$this->logger->log_event(
			'monitoring_protection_updated',
			'info',
			__( 'Business protection settings updated', 'site-assurance' ),
			sprintf(
				/* translators: 1: protected plugin count, 2: automatically detected functionality group count. */
				__( '%1$d plugins are protected across %2$d automatically detected functionality groups.', 'site-assurance' ),
				count( $settings['protected_plugins'] ),
				count( $settings['protected_capabilities'] )
			),
			array( 'area' => 'capabilities' )
		);

		wp_safe_redirect( add_query_arg( 'updated', '1', admin_url( 'admin.php?page=site-assurance-monitoring' ) ) );
		exit;
	}

	/** Stop monitoring an inactive or no-longer-installed protected plugin. */
	public function stop_monitoring_plugin() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to change protected plugin monitoring.', 'site-assurance' ) );
		}
		check_admin_referer( 'siteassure_stop_monitoring_plugin' );
		$plugin = isset( $_POST['plugin_file'] ) && is_scalar( $_POST['plugin_file'] )
			? sanitize_text_field( wp_unslash( $_POST['plugin_file'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The action nonce is verified above.
			: '';
		$result = $this->capabilities->stop_monitoring_plugin( $plugin );
		if ( is_wp_error( $result ) ) {
			wp_safe_redirect( add_query_arg( 'plugin_monitoring_stopped', '0', admin_url( 'admin.php?page=site-assurance' ) ) );
			exit;
		}
		$this->scanner->reconcile_active_incidents_with_current_configuration( $result['settings'] );
		$this->scanner->run( 'settings_change' );
		$this->logger->log_event(
			'protected_plugin_monitoring_stopped',
			'info',
			__( 'Protected plugin monitoring stopped', 'site-assurance' ),
			sprintf(
				/* translators: %s: plugin name. */
				__( '%s was intentionally removed from the protected functionality baseline.', 'site-assurance' ),
				$this->capabilities->plugin_name( $plugin )
			),
			array( 'area' => 'capabilities', 'plugin' => $plugin )
		);
		if ( $this->cloud->is_connected() ) {
			$this->cloud->send_capabilities();
		}
		wp_safe_redirect( add_query_arg( 'plugin_monitoring_stopped', '1', admin_url( 'admin.php?page=site-assurance' ) ) );
		exit;
	}


	/**
	 * Save the Contact Form 7 forms selected for local monitoring.
	 *
	 * @return void
	 */
	public function save_form_tracking() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'site-assurance' ) );
		}

		check_admin_referer( 'siteassure_save_form_tracking' );

		$groups         = $this->form_auditor->get_provider_groups();
		$forms          = array();
		$available_keys = array();
		$initialized    = array();
		foreach ( $groups as $group ) {
			if ( empty( $group['available'] ) ) {
				continue;
			}
			$initialized[ sanitize_key( $group['id'] ) ] = 1;
			foreach ( (array) $group['forms'] as $form ) {
				$forms[]          = $form;
				$available_keys[] = sanitize_text_field( $form['key'] );
			}
		}

		$tracked = isset( $_POST['tracked_forms'] ) && is_array( $_POST['tracked_forms'] )
			? array_values( array_unique( array_filter( siteassure_sanitize_request( wp_unslash( $_POST['tracked_forms'] ), 'text_list' ) ) ) ) // phpcs:ignore WordPress.Security.NonceVerification.Missing
			: array();
		$tracked = array_values( array_intersect( $tracked, $available_keys ) );

		$tracked = array_values( array_unique( $tracked ) );
		if ( count( $tracked ) > SiteAssure_Utils::FORM_MONITOR_LIMIT ) {
			$this->set_settings_notice( 'error', __( 'A maximum of five forms can be monitored on one website. Deselect forms until five or fewer remain, then save again.', 'site-assurance' ) );
			wp_safe_redirect( admin_url( 'admin.php?page=site-assurance-forms' ) );
			exit;
		}

		$settings                                        = SiteAssure_Utils::get_settings();
		$previous_settings                               = $settings;
		$inactivity_days                                 = isset( $_POST['form_inactivity_days_global'] ) && is_scalar( $_POST['form_inactivity_days_global'] ) ? absint( wp_unslash( $_POST['form_inactivity_days_global'] ) ) : 7; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$inactivity_days                                 = in_array( $inactivity_days, array( 0, 3, 7, 14, 30 ), true ) ? $inactivity_days : 7;
		$settings['tracked_forms']                       = $tracked;
		$settings['form_monitor_urls'] = $this->posted_form_monitor_preferences( $tracked, $settings );
		$settings['tracked_cf7_forms']                   = array();
		$settings['form_inactivity_days_global']         = $inactivity_days;
		$posted_overrides = isset( $_POST['form_inactivity_overrides'] ) && is_array( $_POST['form_inactivity_overrides'] )
			? siteassure_sanitize_request( wp_unslash( $_POST['form_inactivity_overrides'] ), 'text_map' ) // phpcs:ignore WordPress.Security.NonceVerification.Missing
			: array();
		$inactivity_overrides = array();
		foreach ( $tracked as $form_key ) {
			$value = isset( $posted_overrides[ $form_key ] ) ? sanitize_text_field( $posted_overrides[ $form_key ] ) : 'inherit';
			if ( 'inherit' === $value || ! ctype_digit( $value ) ) {
				continue;
			}
			$value = absint( $value );
			if ( in_array( $value, array( 0, 3, 7, 14, 30 ), true ) ) {
				$inactivity_overrides[ $form_key ] = $value;
			}
		}
		$settings['form_inactivity_overrides']              = $inactivity_overrides;
		$settings['form_inactivity_default_initialized']    = 1;
		$settings['form_tracking_initialized']           = 1;
		$settings['form_tracking_initialized_providers'] = $initialized;
		foreach ( $tracked as $form_key ) {
			$parsed = $this->form_auditor->parse_form_key( $form_key );
			if ( 'cf7' === $parsed['provider'] ) {
				$settings['tracked_cf7_forms'][] = absint( $parsed['id'] );
			}
		}
		$settings['tracked_cf7_forms'] = array_values( array_unique( array_filter( $settings['tracked_cf7_forms'] ) ) );
		unset( $settings['form_inactivity_days'] );
		update_option( 'siteassure_settings', $settings, false );
		$this->scanner->reconcile_monitoring_configuration( $previous_settings, $settings );

		$baseline = array();
		foreach ( $forms as $form ) {
			if ( ! in_array( $form['key'], $tracked, true ) ) {
				continue;
			}
			$baseline[ $form['key'] ] = array(
				'key'         => sanitize_text_field( $form['key'] ),
				'provider'    => sanitize_key( $form['provider'] ),
				'id'          => sanitize_text_field( (string) $form['id'] ),
				'title'       => sanitize_text_field( $form['title'] ),
				'health'      => sanitize_key( $form['health'] ),
				'fingerprint' => sanitize_text_field( $form['fingerprint'] ),
			);
		}
		update_option( 'siteassure_form_baseline', $baseline, false );

		$this->logger->log_event(
			'form_tracking_updated',
			'info',
			__( 'Form monitoring selection updated', 'site-assurance' ),
			sprintf(
				/* translators: %1$d: selected form count, %2$d: available form count. */ __( '%1$d of %2$d available forms are selected for local assurance.', 'site-assurance' ),
				count( $tracked ),
				count( $available_keys )
			),
			array(
				'area'         => 'forms',
				'tracked_keys' => $tracked,
			)
		);

		do_action( 'siteassure_form_settings_changed' );
		if ( $this->cloud->is_connected() ) {
			// Form selection is an explicit administrator action. Sync it now so
			// removed forms disappear from cloud inventory without waiting for cron.
			$form_result   = $this->cloud->send_form_monitors();
			$remote_result = $this->cloud->send_remote_monitors();
			if ( ! is_wp_error( $form_result ) ) {
				wp_clear_scheduled_hook( 'siteassure_cloud_form_monitors_soon' );
			}
			if ( ! is_wp_error( $remote_result ) ) {
				wp_clear_scheduled_hook( 'siteassure_cloud_remote_monitors_soon' );
			}
		}

		wp_safe_redirect( add_query_arg( 'updated', '1', admin_url( 'admin.php?page=site-assurance-forms' ) ) );
		exit;
	}



	/**
	 * Accept the current word count as the new critical-page content baseline.
	 *
	 * @return void
	 */
	public function accept_page_content_baseline() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'site-assurance' ) );
		}

		check_admin_referer( 'siteassure_accept_page_content_baseline' );
		$url        = isset( $_POST['page_url'] ) && is_scalar( $_POST['page_url'] ) ? SiteAssure_Utils::sanitize_monitor_url( esc_url_raw( wp_unslash( $_POST['page_url'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$word_count = isset( $_POST['word_count'] ) && is_scalar( $_POST['word_count'] ) ? siteassure_sanitize_request( wp_unslash( $_POST['word_count'] ), 'integer' ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! $url ) {
			wp_safe_redirect( admin_url( 'admin.php?page=site-assurance-diagnostics' ) );
			exit;
		}

		if ( ! $this->scanner->accept_critical_page_content_baseline( $url, $word_count ) ) {
			wp_die( esc_html__( 'The content baseline changed while you were reviewing it. Refresh diagnostics and try again.', 'site-assurance' ) );
		}
		if ( $this->cloud->is_reporting_active() ) {
			$this->cloud->send_remote_monitors();
		}
		$this->logger->log_event(
			'critical_page_content_baseline_accepted',
			'info',
			__( 'Critical-page content baseline accepted', 'site-assurance' ),
			sprintf( /* translators: %1$d: current primary-content word count, %2$s: page title or URL. */ __( 'The current %1$d-word page content was accepted as the new baseline for %2$s.', 'site-assurance' ), $word_count, $url ),
			array( 'area' => 'pages', 'url' => $url, 'word_count' => $word_count )
		);
		$this->scanner->run( 'baseline_acceptance' );

		wp_safe_redirect( add_query_arg( 'updated', '1', admin_url( 'admin.php?page=site-assurance-diagnostics' ) ) );
		exit;
	}

	/** Confirm a deliberate permalink change after reviewing the current warning. */
	public function accept_permalink_baseline() {
		$this->guard();
		check_admin_referer( 'siteassure_accept_permalink_baseline' );
		$revision = isset( $_POST['permalink_revision'] ) && is_string( $_POST['permalink_revision'] ) ? sanitize_text_field( wp_unslash( $_POST['permalink_revision'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! $this->scanner->accept_permalink_structure_baseline( $revision ) ) {
			wp_die( esc_html__( 'The permalink structure changed while you were reviewing it. Refresh diagnostics and try again.', 'site-assurance' ) );
		}
		$this->logger->log_event( 'permalink_baseline_accepted', 'info', __( 'Permalink structure accepted', 'site-assurance' ), __( 'An administrator confirmed the current permalink structure as intentional.', 'site-assurance' ), array( 'area' => 'core' ) );
		$scan = $this->scanner->run( 'baseline_acceptance' );
		if ( ! empty( $scan['changes']['resolved'] ) ) { siteassure()->notifier->send_recovery_alert( $scan['changes']['resolved'], 'baseline_acceptance' ); }
		wp_safe_redirect( add_query_arg( 'updated', '1', admin_url( 'admin.php?page=site-assurance-diagnostics' ) ) );
		exit;
	}

	/**
	 * Save WooCommerce assurance configuration.
	 *
	 * @return void
	 */
	public function save_woocommerce() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'site-assurance' ) );
		}

		check_admin_referer( 'siteassure_save_woocommerce' );

		if ( ! SiteAssure_Utils::is_woocommerce_active() ) {
			wp_safe_redirect( admin_url( 'admin.php?page=site-assurance-woocommerce' ) );
			exit;
		}

		$settings = SiteAssure_Utils::get_settings();
		$enabled_gateway_ids = array_values( array_filter( array_map( static function ( $gateway ) {
			return ! empty( $gateway['enabled'] ) && ! empty( $gateway['id'] ) ? sanitize_key( $gateway['id'] ) : '';
		}, $this->scanner->get_gateway_data() ) ) );
		$settings['expected_gateways'] = isset( $_POST['expected_gateways'] ) && is_array( $_POST['expected_gateways'] )
			? array_values( array_intersect( array_unique( siteassure_sanitize_request( wp_unslash( $_POST['expected_gateways'] ), 'key_list' ) ), $enabled_gateway_ids ) )
			: array();
		$settings['gateway_baseline_initialized'] = 1;
		$entitlements = $this->cloud->get_entitlements();
		$features     = isset( $entitlements['features'] ) && is_array( $entitlements['features'] ) ? $entitlements['features'] : array();
		$can_configure_cloud_checkout = $this->cloud->is_connected() && ! empty( $features['woocommerce_browser_checks'] );

		if ( $can_configure_cloud_checkout ) {
			$previous_schedule    = $settings['cloud_woocommerce_schedule'];
			$previous_post_update = ! empty( $settings['cloud_woocommerce_post_update'] );
			$schedule = isset( $_POST['cloud_woocommerce_schedule'] ) && is_scalar( $_POST['cloud_woocommerce_schedule'] ) ? sanitize_key( wp_unslash( $_POST['cloud_woocommerce_schedule'] ) ) : 'disabled';
			$settings['cloud_woocommerce_schedule'] = in_array( $schedule, array( 'disabled', 'daily', 'weekly' ), true ) ? $schedule : 'disabled';
			$settings['cloud_woocommerce_post_update'] = isset( $_POST['cloud_woocommerce_post_update'] ) && is_scalar( $_POST['cloud_woocommerce_post_update'] ) ? 1 : 0;
			if ( $previous_schedule !== $settings['cloud_woocommerce_schedule'] || $previous_post_update !== (bool) $settings['cloud_woocommerce_post_update'] ) {
				$settings['cloud_woocommerce_schedule_updated_at'] = ( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) )->format( 'Y-m-d\TH:i:s.v\Z' );
			}
			$available_currencies = SiteAssure_Utils::checkout_available_currencies();
			$available_currency_codes = array_keys( $available_currencies );
			$store_currency = substr( preg_replace( '/[^A-Z0-9]/', '', strtoupper( (string) get_option( 'woocommerce_currency', '' ) ) ), 0, 8 );
			$site_language  = get_option( 'WPLANG' );
			$site_language  = str_replace( '_', '-', $site_language ? $site_language : 'en_US' );
			$countries      = WC()->countries;
			$allowed_countries = $countries ? (array) $countries->get_allowed_countries() : array();
			if ( empty( $allowed_countries ) && $countries ) {
				$allowed_countries = (array) $countries->get_countries();
			}
			$base_location = function_exists( 'wc_get_base_location' ) ? wc_get_base_location() : array();
			$existing_profiles = SiteAssure_Utils::checkout_profiles( $settings );
			$default_profile   = ! empty( $existing_profiles[0] ) ? $existing_profiles[0] : array();
			foreach ( $existing_profiles as $existing_profile ) {
				if ( isset( $existing_profile['id'] ) && 'default' === $existing_profile['id'] ) {
					$default_profile = $existing_profile;
					break;
				}
			}
			$posted_profiles = isset( $_POST['cloud_woocommerce_profiles'] ) && is_array( $_POST['cloud_woocommerce_profiles'] )
				? siteassure_sanitize_request( wp_unslash( $_POST['cloud_woocommerce_profiles'] ), 'checkout_profiles' )
				: array();
			$profiles = array();
			foreach ( $posted_profiles as $index => $profile ) {
				if ( ! is_array( $profile ) ) {
					continue;
				}
				$product_id = absint( isset( $profile['product_id'] ) ? $profile['product_id'] : 0 );
				$product    = $product_id && function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : false;
				if ( $product_id && ( ! $product || ! in_array( $product->get_type(), array( 'simple', 'variable' ), true ) || empty( SiteAssure_Utils::woocommerce_checkout_candidates( $product_id, 1 ) ) ) ) {
					$product_id = 0;
					$product    = false;
				}
				$profile_gateways = isset( $profile['expected_gateways'] ) && is_array( $profile['expected_gateways'] )
					? array_values( array_intersect( array_unique( array_map( 'sanitize_key', $profile['expected_gateways'] ) ), $enabled_gateway_ids ) )
					: array();
				$currency = substr( preg_replace( '/[^A-Z0-9]/', '', strtoupper( isset( $profile['currency'] ) ? $profile['currency'] : '' ) ), 0, 8 );
				if ( ! $currency || ! in_array( $currency, $available_currency_codes, true ) ) {
					$currency = in_array( $store_currency, $available_currency_codes, true ) ? $store_currency : ( $available_currency_codes ? reset( $available_currency_codes ) : $store_currency );
				}
				$billing_country = substr( preg_replace( '/[^A-Z]/', '', strtoupper( isset( $profile['billing_country'] ) ? $profile['billing_country'] : '' ) ), 0, 2 );
				if ( ! $billing_country || ! isset( $allowed_countries[ $billing_country ] ) ) {
					$billing_country = isset( $base_location['country'] ) && isset( $allowed_countries[ $base_location['country'] ] ) ? $base_location['country'] : '';
				}
				$billing_state = substr( sanitize_text_field( isset( $profile['billing_state'] ) ? $profile['billing_state'] : '' ), 0, 80 );
				$country_states = $countries && $billing_country ? (array) $countries->get_states( $billing_country ) : array();
				if ( $country_states && ! isset( $country_states[ $billing_state ] ) ) {
					$billing_state = '';
				}
				$profiles[] = array(
					'id'                => sanitize_key( isset( $profile['id'] ) && $profile['id'] ? $profile['id'] : 'profile-' . ( $index + 1 ) ),
					'name'              => sanitize_text_field( isset( $profile['name'] ) && $profile['name'] ? $profile['name'] : sprintf( /* translators: %d: checkout profile number. */ __( 'Checkout profile %d', 'site-assurance' ), $index + 1 ) ),
					'product_id'        => $product_id,
					'language'          => substr( preg_replace( '/[^A-Za-z0-9_-]/', '', $site_language ), 0, 35 ),
					'currency'          => $currency,
					'billing_country'   => $billing_country,
					'billing_state'     => $billing_state,
					'billing_postcode'  => substr( sanitize_text_field( isset( $profile['billing_postcode'] ) ? $profile['billing_postcode'] : '' ), 0, 30 ),
					'product_url'       => $product ? esc_url_raw( $product->get_permalink() ) : '',
					'cart_url'          => esc_url_raw( wc_get_cart_url() ),
					'checkout_url'      => esc_url_raw( wc_get_checkout_url() ),
					'expected_gateways' => $profile_gateways,
				);
			}

			// The default profile is permanent. If it is absent from the request,
			// preserve the previously saved default and discard excess optional
			// profiles so the checkout-profile limit still includes it.
			$submitted_default = null;
			$optional_profiles = array();
			$used_profile_ids  = array( 'default' => true );
			foreach ( $profiles as $index => $profile ) {
				if ( 'default' === $profile['id'] && null === $submitted_default ) {
					$submitted_default = $profile;
					continue;
				}
				$profile_id = $profile['id'];
				if ( ! $profile_id || isset( $used_profile_ids[ $profile_id ] ) ) {
					$profile_id = 'profile-' . ( $index + 1 ) . '-' . substr( md5( wp_json_encode( $profile ) ), 0, 8 );
				}
				$profile['id']                 = $profile_id;
				$used_profile_ids[ $profile_id ] = true;
				$optional_profiles[]            = $profile;
			}
			if ( null === $submitted_default ) {
				$submitted_default = $default_profile;
			}
			$submitted_default['id'] = 'default';
			$default_product = ! empty( $submitted_default['product_id'] ) && function_exists( 'wc_get_product' ) ? wc_get_product( $submitted_default['product_id'] ) : false;
			$submitted_default['product_url']  = $default_product ? esc_url_raw( $default_product->get_permalink() ) : '';
			$submitted_default['cart_url']     = esc_url_raw( wc_get_cart_url() );
			$submitted_default['checkout_url'] = esc_url_raw( wc_get_checkout_url() );
			$profiles = array_merge( array( $submitted_default ), array_slice( $optional_profiles, 0, SiteAssure_Utils::CHECKOUT_PROFILE_LIMIT - 1 ) );
			$settings['cloud_woocommerce_profiles'] = $profiles;
			$settings['cloud_woocommerce_product_id'] = ! empty( $profiles[0]['product_id'] ) ? absint( $profiles[0]['product_id'] ) : 0;

			// Retain the legacy setting for older plugin versions.
			$has_cloud_trigger = 'disabled' !== $settings['cloud_woocommerce_schedule'] || ! empty( $settings['cloud_woocommerce_post_update'] );
			$ready_profiles = array_filter( $profiles, static function( $profile ) {
				return ! empty( SiteAssure_Utils::woocommerce_checkout_candidates( ! empty( $profile['product_id'] ) ? absint( $profile['product_id'] ) : 0, 1 ) )
					&& ! empty( $profile['language'] ) && ! empty( $profile['currency'] ) && ! empty( $profile['expected_gateways'] );
			} );
			$settings['cloud_woocommerce_enabled'] = $has_cloud_trigger && ! empty( $profiles ) && count( $ready_profiles ) === count( $profiles ) ? 1 : 0;
		}

		update_option( 'siteassure_settings', $settings, false );
		do_action( 'siteassure_woocommerce_settings_changed' );

		// Synchronize the independent checkout monitor immediately so the cloud app
		// reflects the saved product and schedule without waiting for WP-Cron. The
		// scheduled event remains as a retry if the immediate request cannot complete.
		if ( $can_configure_cloud_checkout ) {
			$this->cloud->send_capabilities();
			$this->cloud->send_remote_monitors();
		}

		wp_safe_redirect( add_query_arg( 'updated', '1', admin_url( 'admin.php?page=site-assurance-woocommerce' ) ) );
		exit;
	}

	/** Create or remove the least-privilege customer used for authenticated checkout tests. */
	public function manage_woocommerce_test_user() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage the assurance test customer.', 'site-assurance' ) );
		}

		check_admin_referer( 'siteassure_manage_woocommerce_test_user' );
		if ( ! SiteAssure_Utils::is_woocommerce_active() ) {
			$this->set_settings_notice( 'error', __( 'WooCommerce must be active before the assurance test customer can be managed.', 'site-assurance' ) );
			wp_safe_redirect( admin_url( 'admin.php?page=site-assurance-woocommerce' ) );
			exit;
		}

		$operation = isset( $_POST['test_user_operation'] ) && is_scalar( $_POST['test_user_operation'] ) ? sanitize_key( wp_unslash( $_POST['test_user_operation'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! in_array( $operation, array( 'create', 'refresh', 'remove' ), true ) ) {
			$this->set_settings_notice( 'error', __( 'Choose a valid Assurance Test User action and try again.', 'site-assurance' ) );
			wp_safe_redirect( admin_url( 'admin.php?page=site-assurance-woocommerce' ) );
			exit;
		}
		if ( 'remove' === $operation ) {
			$result = $this->cloud->remove_woocommerce_test_user();
		} elseif ( 'refresh' === $operation ) {
			$result = $this->cloud->refresh_woocommerce_test_user();
		} else {
			$result = $this->cloud->ensure_woocommerce_test_user();
		}
		if ( is_wp_error( $result ) ) {
			$this->set_settings_notice( 'error', $result->get_error_message() );
		} else {
			$this->set_settings_notice(
				'success',
				'remove' === $operation
					? __( 'The Assurance Test User configuration and its saved checkout credentials were removed.', 'site-assurance' )
					: ( 'refresh' === $operation
						? __( 'The Assurance Test User password was rotated and synchronized with the cloud.', 'site-assurance' )
						: __( 'The Assurance Test User is ready for authenticated cloud checkout journeys.', 'site-assurance' ) )
			);
		}

		wp_safe_redirect( admin_url( 'admin.php?page=site-assurance-woocommerce' ) );
		exit;
	}

	/**
	 * Save general settings.
	 *
	 * @return void
	 */
	public function save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'site-assurance' ) );
		}

		check_admin_referer( 'siteassure_save_settings' );

		$settings          = SiteAssure_Utils::get_settings();
		$email             = isset( $_POST['notification_email'] ) && is_scalar( $_POST['notification_email'] ) ? sanitize_email( wp_unslash( $_POST['notification_email'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$admin_email       = sanitize_email( get_option( 'admin_email' ) );
		$notice_type       = 'success';
		$notice_message    = __( 'Settings saved successfully.', 'site-assurance' );

		if ( ! $email || strtolower( $email ) === strtolower( $admin_email ) ) {
			$settings['notification_email']            = '';
			$settings['notification_email_customized'] = 0;
		} else {
			$settings['notification_email']            = $email;
			$settings['notification_email_customized'] = 1;
		}
		$settings['email_alerts']              = isset( $_POST['email_alerts'] ) && is_scalar( $_POST['email_alerts'] ) ? 1 : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$settings['weekly_assurance_summary']   = isset( $_POST['weekly_assurance_summary'] ) && is_scalar( $_POST['weekly_assurance_summary'] ) ? 1 : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$settings['recovery_emails']            = isset( $_POST['recovery_emails'] ) && is_scalar( $_POST['recovery_emails'] ) ? 1 : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$settings['event_retention_days']       = isset( $_POST['event_retention_days'] ) && is_scalar( $_POST['event_retention_days'] ) ? max( 7, min( 365, siteassure_sanitize_request( wp_unslash( $_POST['event_retention_days'] ), 'integer' ) ) ) : 90; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$settings['delete_data_on_uninstall']   = isset( $_POST['delete_data_on_uninstall'] ) && is_scalar( $_POST['delete_data_on_uninstall'] ) ? 1 : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		update_option( 'siteassure_settings', $settings, false );


		$this->set_settings_notice( $notice_type, $notice_message );
		wp_safe_redirect( add_query_arg( 'updated', '1', admin_url( 'admin.php?page=site-assurance-settings' ) ) );
		exit;
	}


	/** Save cloud monitoring preferences and protected staging access. */
	public function cloud_save_monitoring() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to change cloud monitoring settings.', 'site-assurance' ) );
		}
		check_admin_referer( 'siteassure_cloud_save_monitoring' );

		$settings        = SiteAssure_Utils::get_settings();
		$previous_uptime = ! empty( $settings['cloud_uptime_monitoring'] );
		$settings['cloud_uptime_monitoring'] = isset( $_POST['cloud_uptime_monitoring'] ) && is_scalar( $_POST['cloud_uptime_monitoring'] ) ? 1 : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		update_option( 'siteassure_settings', $settings, false );

		$access_enabled = isset( $_POST['http_auth_enabled'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$test_access    = isset( $_POST['siteassure_test_cloud_access'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$access_status  = $this->cloud->get_site_access_status();
		$type           = 'success';
		$message        = __( 'Cloud monitoring settings saved.', 'site-assurance' );

		if ( $access_enabled ) {
			$username = isset( $_POST['http_auth_username'] ) && is_scalar( $_POST['http_auth_username'] ) ? sanitize_text_field( wp_unslash( $_POST['http_auth_username'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			// Keep credential characters intact; strip NUL bytes and bound the length.
			$password = isset( $_POST['http_auth_password'] ) && is_scalar( $_POST['http_auth_password'] ) ? siteassure_sanitize_request( wp_unslash( $_POST['http_auth_password'] ), 'http_auth_password' ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Caller verifies the action nonce; secret bytes are validated without text filtering.
			$result   = $this->cloud->save_site_access_credentials( $username, $password );
			if ( ! is_wp_error( $result ) ) {
				$result = $this->cloud->sync_site_access_credentials( $test_access );
			}
			if ( is_wp_error( $result ) ) {
				$type    = 'error';
				$message = $result->get_error_message();
			} elseif ( $test_access ) {
				$status  = isset( $result['status'] ) ? sanitize_key( $result['status'] ) : '';
				$message = in_array( $status, array( 'verified', 'verified_http_error' ), true )
					? __( 'Cloud monitoring settings saved and protected-site access was verified.', 'site-assurance' )
					: __( 'Settings saved, but the external access test needs attention.', 'site-assurance' );
				if ( ! in_array( $status, array( 'verified', 'verified_http_error' ), true ) ) {
					$type = 'error';
				}
			}
		} elseif ( ! empty( $access_status['configured'] ) ) {
			$result = $this->cloud->remove_site_access_credentials();
			if ( is_wp_error( $result ) ) {
				$type    = 'error';
				$message = $result->get_error_message();
			} else {
				$message = __( 'Cloud settings saved and protected-site credentials were removed.', 'site-assurance' );
			}
		}

		if ( $previous_uptime !== ! empty( $settings['cloud_uptime_monitoring'] ) ) {
			do_action( 'siteassure_monitoring_settings_changed' );
		}
		$remote_result = $this->cloud->send_remote_monitors();
		if ( is_wp_error( $remote_result ) && 'success' === $type ) {
			$type    = 'error';
			$message = $remote_result->get_error_message();
		}
		$state_result = $this->cloud->sync_state();
		if ( is_wp_error( $state_result ) && 'success' === $type ) {
			$type    = 'error';
			$message = $state_result->get_error_message();
		}
		$this->set_cloud_notice( $type, $message );
		wp_safe_redirect( admin_url( 'admin.php?page=site-assurance-cloud' ) );
		exit;
	}

	/**
	 * Clear the local activity log.
	 *
	 * Scan history is retained separately so clearing the audit trail does not
	 * remove the latest assurance result or historical scan summaries.
	 *
	 * @return void
	 */
	public function clear_activity() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to clear the activity log.', 'site-assurance' ) );
		}

		check_admin_referer( 'siteassure_clear_activity' );
		$this->logger->clear_events();

		wp_safe_redirect( add_query_arg( 'activity_cleared', '1', admin_url( 'admin.php?page=site-assurance-activity' ) ) );
		exit;
	}


	/**
	 * Download a privacy-minimized local assurance report as a standalone HTML file.
	 *
	 * @return void
	 */
	public function export_report() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to export this report.', 'site-assurance' ) );
		}

		check_admin_referer( 'siteassure_export_report' );

		$latest       = $this->normalize_latest_scan( $this->logger->get_latest_scan() );
		$schedule     = SiteAssure_Utils::get_schedule_status();
		$capabilities = $this->capabilities->evaluate();
		$form_summary = $this->form_auditor->get_operational_summary();
		$mail_runtime = $this->form_auditor->get_mail_runtime();
		$metrics      = $this->form_auditor->get_period_metrics( 7 );
		$incidents    = $this->logger->get_recent_incidents( 20 );
		$open_incidents = array_values( array_filter( (array) $incidents, function( $incident ) {
			return in_array( isset( $incident['status'] ) ? $incident['status'] : '', array( 'open', 'acknowledged' ), true );
		} ) );
		$recent_incidents = array_values( array_filter( (array) $incidents, function( $incident ) {
			return ! in_array( isset( $incident['status'] ) ? $incident['status'] : '', array( 'open', 'acknowledged' ), true );
		} ) );
		$form_outcomes = absint( $metrics['form_successes'] ) + absint( $metrics['form_failures'] );
		$mail_outcomes = absint( $metrics['mail_successes'] ) + absint( $metrics['mail_failures'] );
		$form_report_status = absint( $metrics['form_failures'] ) ? 'warning' : ( $form_outcomes ? 'pass' : 'info' );
		$form_report_label = absint( $metrics['form_failures'] ) ? __( 'Review', 'site-assurance' ) : ( $form_outcomes ? __( 'Healthy', 'site-assurance' ) : __( 'Information', 'site-assurance' ) );
		$mail_report_status = 'critical' === $mail_runtime['last_status'] ? 'critical' : ( $mail_outcomes ? 'pass' : 'info' );
		$mail_report_label = 'critical' === $mail_runtime['last_status'] ? __( 'Attention', 'site-assurance' ) : ( $mail_outcomes ? __( 'Healthy', 'site-assurance' ) : __( 'Information', 'site-assurance' ) );
		$cloud_connected = $this->cloud->is_connected();
		if ( $cloud_connected ) {
			$this->cloud->maybe_sync_state( 45 );
			$cloud_connected = $this->cloud->is_connected();
		}
		$email_verification = $this->cloud->get_email_delivery_backup_status();
		$cloud_score       = $cloud_connected ? $this->cloud->get_monitoring_score() : array();
		$cloud_score_value = $cloud_connected && isset( $cloud_score['score'] ) && is_numeric( $cloud_score['score'] ) ? max( 0, min( 100, absint( $cloud_score['score'] ) ) ) : null;
		$display_score     = $cloud_connected ? $cloud_score_value : ( $latest ? $this->display_score( $latest['score'] ) : null );
		$score_limited     = ( $cloud_connected && isset( $cloud_score['score_cap'] ) && is_numeric( $cloud_score['score_cap'] ) && absint( $cloud_score['score_cap'] ) < 100 );
		$events       = $this->logger->get_events( 20 );
		$site_name    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$filename     = 'site-assurance-' . sanitize_title( $site_name ? $site_name : 'website' ) . '-' . wp_date( 'Y-m-d' ) . '.html';

		wp_register_style( 'siteassure-report', false, array(), SITEASSURE_VERSION );
		wp_enqueue_style( 'siteassure-report' );
		wp_add_inline_style( 'siteassure-report', file_get_contents( SITEASSURE_DIR . 'admin/assets/report.css' ) );

		nocache_headers();
		header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		?>
<!doctype html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
<meta charset="<?php echo esc_attr( get_option( 'blog_charset' ) ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo esc_html( sprintf( /* translators: %s: website name. */ __( 'SiteAssure report — %s', 'site-assurance' ), $site_name ) ); ?></title>
<?php wp_print_styles( 'siteassure-report' ); ?>
</head>
<body><main class="wrap">
<section class="hero"><span class="muted"><?php echo esc_html( $cloud_connected ? __( 'Cloud assurance report', 'site-assurance' ) : __( 'Local assurance report', 'site-assurance' ) ); ?></span><h1><?php echo esc_html( $site_name ); ?></h1><div><?php echo esc_html( home_url( '/' ) ); ?></div><p class="muted"><?php echo esc_html( sprintf( /* translators: %1$s: formatted generation date and time, %2$s: SiteAssure version. */ __( 'Generated %1$s by SiteAssure %2$s.', 'site-assurance' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ), SITEASSURE_VERSION ) ); ?></p></section>
<div class="grid">
<div class="card metric"><span class="muted"><?php esc_html_e( 'Assurance score', 'site-assurance' ); ?></span><strong><?php echo esc_html( null !== $display_score ? absint( $display_score ) . '/100' : '—' ); ?></strong><?php if ( $score_limited ) : ?><small><?php echo esc_html( $this->cloud_score_limit_message( $cloud_score ) ); ?></small><?php endif; ?></div>
<div class="card metric"><span class="muted"><?php esc_html_e( 'Schedule', 'site-assurance' ); ?></span><strong><?php echo esc_html( SiteAssure_Utils::status_label( $schedule['status'] ) ); ?></strong></div>
<div class="card metric"><span class="muted"><?php esc_html_e( 'Tracked forms', 'site-assurance' ); ?></span><strong><?php echo esc_html( absint( $form_summary['tracked'] ) ); ?></strong></div>
<div class="card metric"><span class="muted"><?php esc_html_e( 'Open incidents', 'site-assurance' ); ?></span><strong><?php echo esc_html( count( $open_incidents ) ); ?></strong></div>
</div>
<section class="card"><h2><?php esc_html_e( 'Open incidents', 'site-assurance' ); ?></h2><?php if ( ! $open_incidents ) : ?><p class="muted"><?php esc_html_e( 'No open incidents require attention.', 'site-assurance' ); ?></p><?php else : foreach ( $open_incidents as $incident ) : ?><div class="row"><div><strong><?php echo esc_html( $incident['title'] ); ?></strong><small><?php echo esc_html( SiteAssure_Utils::format_date( $incident['opened_at'] ) ); ?></small></div><div><?php echo esc_html( $incident['summary'] ); ?></div><div><span class="badge <?php echo esc_attr( $incident['severity'] ); ?>"><?php echo esc_html( 'acknowledged' === $incident['status'] ? __( 'Acknowledged', 'site-assurance' ) : __( 'Open', 'site-assurance' ) ); ?></span></div></div><?php endforeach; endif; ?></section>
<section class="card"><h2><?php esc_html_e( 'Automatic assurance', 'site-assurance' ); ?></h2><div class="row"><div><strong><?php echo esc_html( $schedule['title'] ); ?></strong></div><div><?php echo esc_html( $schedule['message'] ); ?><small><?php echo esc_html( $schedule['last_completed'] ? sprintf( /* translators: %s: human-readable elapsed time. */ __( 'Last scheduled scan: %s ago', 'site-assurance' ), human_time_diff( $schedule['last_completed'], time() ) ) : __( 'No scheduled scan has completed yet.', 'site-assurance' ) ); ?></small></div><div><span class="badge <?php echo esc_attr( $schedule['status'] ); ?>"><?php echo esc_html( SiteAssure_Utils::status_label( $schedule['status'] ) ); ?></span></div></div></section>
<section class="card"><h2><?php esc_html_e( 'Protected functionality', 'site-assurance' ); ?></h2>
<?php if ( ! $capabilities ) : ?><p class="muted"><?php esc_html_e( 'No protected plugin functionality is currently selected.', 'site-assurance' ); ?></p><?php else : foreach ( $capabilities as $capability ) : ?><div class="row"><div><strong><?php echo esc_html( $capability['title'] ); ?></strong></div><div><?php echo esc_html( $capability['message'] ); ?></div><div><span class="badge <?php echo esc_attr( $capability['status'] ); ?>"><?php echo esc_html( SiteAssure_Utils::status_label( $capability['status'] ) ); ?></span></div></div><?php endforeach; endif; ?>
</section>
<section class="card"><h2><?php esc_html_e( 'Forms and WordPress mail — last 7 days', 'site-assurance' ); ?></h2><div class="row"><div><strong><?php esc_html_e( 'Form outcomes', 'site-assurance' ); ?></strong></div><div><?php echo esc_html( sprintf( /* translators: %1$d: successful submission count, %2$d: failed submission count. */ __( '%1$d successful submissions observed; %2$d failed outcomes observed.', 'site-assurance' ), absint( $metrics['form_successes'] ), absint( $metrics['form_failures'] ) ) ); ?></div><div><span class="badge <?php echo esc_attr( $form_report_status ); ?>"><?php echo esc_html( $form_report_label ); ?></span></div></div><div class="row"><div><strong><?php esc_html_e( 'WordPress mail', 'site-assurance' ); ?></strong></div><div><?php echo esc_html( sprintf( /* translators: %1$d: accepted mail handoff count, %2$d: immediate failure count. */ __( '%1$d handoffs accepted; %2$d immediate failures observed.', 'site-assurance' ), absint( $metrics['mail_successes'] ), absint( $metrics['mail_failures'] ) ) ); ?><?php if ( ! empty( $mail_runtime['last_error'] ) ) : ?><small><?php echo esc_html( $mail_runtime['last_error'] ); ?></small><?php endif; ?></div><div><span class="badge <?php echo esc_attr( $mail_report_status ); ?>"><?php echo esc_html( $mail_report_label ); ?></span></div></div></section>
<section class="card"><h2><?php esc_html_e( 'Current diagnostic findings', 'site-assurance' ); ?></h2>
<?php if ( ! $latest ) : ?><p class="muted"><?php esc_html_e( 'No local assurance scan has been completed.', 'site-assurance' ); ?></p><?php else : foreach ( (array) $latest['checks'] as $check ) : ?><div class="row"><div><strong><?php echo esc_html( $check['title'] ); ?></strong><small><?php echo esc_html( ucfirst( $check['category'] ) ); ?></small></div><div><?php echo esc_html( $check['message'] ); ?></div><div><span class="badge <?php echo esc_attr( $check['status'] ); ?>"><?php echo esc_html( SiteAssure_Utils::status_label( $check['status'] ) ); ?></span></div></div><?php endforeach; endif; ?>
</section>
<section class="card"><h2><?php esc_html_e( 'Recent incident history', 'site-assurance' ); ?></h2><?php if ( ! $recent_incidents ) : ?><p class="muted"><?php esc_html_e( 'No resolved incidents have been recorded.', 'site-assurance' ); ?></p><?php else : foreach ( $recent_incidents as $incident ) : ?><div class="row"><div><strong><?php echo esc_html( $incident['title'] ); ?></strong><small><?php echo esc_html( SiteAssure_Utils::format_date( $incident['resolved_at'] ) ); ?></small></div><div><?php echo esc_html( $incident['summary'] ); ?></div><div><span class="badge pass"><?php esc_html_e( 'Recovered', 'site-assurance' ); ?></span></div></div><?php endforeach; endif; ?></section>
<section class="card"><h2><?php esc_html_e( 'Recent changes and assurance activity', 'site-assurance' ); ?></h2><?php if ( ! $events ) : ?><p class="muted"><?php esc_html_e( 'No activity has been recorded.', 'site-assurance' ); ?></p><?php else : foreach ( $events as $event ) : ?><div class="row"><div><strong><?php echo esc_html( $event['title'] ); ?></strong><small><?php echo esc_html( SiteAssure_Utils::format_date( $event['created_at'] ) ); ?></small></div><div><?php echo esc_html( $event['message'] ); ?></div><div><span class="badge <?php echo esc_attr( $event['severity'] ); ?>"><?php echo esc_html( SiteAssure_Utils::status_label( $event['severity'] ) ); ?></span></div></div><?php endforeach; endif; ?></section>
<footer><?php esc_html_e( 'This local report contains operational statuses and timestamps. It does not include submitted form content, email recipients, subjects, or message bodies.', 'site-assurance' ); ?></footer>
</main></body></html>
		<?php
		exit;
	}

	/**
	 * Dashboard page.
	 *
	 * @return void
	 */
	public function render_dashboard() {
		$this->guard();

		$latest          = $this->normalize_latest_scan( $this->logger->get_latest_scan() );
		$settings        = SiteAssure_Utils::get_settings();
		$events          = $this->logger->get_events( 5 );
		$incidents       = $this->logger->get_recent_incidents( 6 );
		$schedule        = SiteAssure_Utils::get_schedule_status();
		$capability_rows = $this->capabilities->evaluate();
		$form_summary    = $this->form_auditor->get_operational_summary();
		$mail_runtime    = $this->form_auditor->get_mail_runtime();
		$period_metrics  = $this->form_auditor->get_period_metrics( 7 );
		$has_store       = SiteAssure_Utils::has_woocommerce_context();
		$initial_scan_running = ! $latest && (bool) get_transient( 'siteassure_onboarding_initial_scan_running' );
		$initial_scan_pending = ! $latest && (
			$initial_scan_running
			|| (bool) wp_next_scheduled( 'siteassure_onboarding_initial_scan' )
			|| ( absint( get_option( 'siteassure_onboarding_initial_scan_queued_at', 0 ) ) && ! absint( get_option( 'siteassure_onboarding_initial_scan_completed_at', 0 ) ) )
		);
		$cloud_connected = $this->cloud->is_connected();
		if ( $cloud_connected ) {
			$this->cloud->maybe_sync_state( 45 );
			$cloud_connected = $this->cloud->is_connected();
		}
		$cloud_score       = $cloud_connected ? $this->cloud->get_monitoring_score() : array();
		$cloud_score_value = $cloud_connected && isset( $cloud_score['score'] ) && is_numeric( $cloud_score['score'] ) ? max( 0, min( 100, absint( $cloud_score['score'] ) ) ) : null;
		$cloud_score_cap   = $cloud_connected && isset( $cloud_score['score_cap'] ) && is_numeric( $cloud_score['score_cap'] ) ? max( 0, min( 100, absint( $cloud_score['score_cap'] ) ) ) : 100;
		$display_score     = $cloud_connected ? $cloud_score_value : ( $latest ? $this->display_score( $latest['score'] ) : null );
		$score_limited     = ( $cloud_connected && $cloud_score_cap < 100 );
		$score_limit_message = $score_limited ? $this->cloud_score_limit_message( $cloud_score ) : '';
		$score_eyebrow      = $cloud_connected ? __( 'Cloud assurance status', 'site-assurance' ) : __( 'Local assurance status', 'site-assurance' );
		$score_heading      = $cloud_connected
			? ( null !== $display_score ? $this->cloud_score_heading( $display_score ) : __( 'Cloud validation is in progress', 'site-assurance' ) )
			: ( $latest ? $this->score_heading( $display_score ) : ( $initial_scan_running ? __( 'Your first assurance scan is running', 'site-assurance' ) : ( $initial_scan_pending ? __( 'Preparing your first assurance scan', 'site-assurance' ) : __( 'Run your first assurance scan', 'site-assurance' ) ) ) );
		$score_description = $cloud_connected
			? $this->cloud_score_description( $cloud_score )
			: ( $latest ? $this->score_description( $latest ) : ( $initial_scan_pending ? __( 'You can leave this screen. SiteAssure is checking protected functionality, forms, mail, critical content, and WooCommerce in the background.', 'site-assurance' ) : __( 'SiteAssure will establish a baseline for protected functionality, forms, mail, critical content, and WooCommerce when applicable.', 'site-assurance' ) ) );
		$score_empty_label = $cloud_connected ? __( 'Cloud validation in progress', 'site-assurance' ) : ( $initial_scan_pending ? __( 'Initial scan in progress', 'site-assurance' ) : __( 'No scan completed', 'site-assurance' ) );
		$score_footer = $cloud_connected
			? ( null !== $display_score ? __( 'Cloud score reflects the latest independent checks.', 'site-assurance' ) : __( 'Waiting for the first completed cloud check.', 'site-assurance' ) )
			: ( $latest ? sprintf( /* translators: %s: formatted last-scan date and time. */ __( 'Last checked %s', 'site-assurance' ), SiteAssure_Utils::format_date( $latest['created_at'] ) ) : ( $initial_scan_pending ? __( 'Scanning in the background — results will appear automatically on refresh.', 'site-assurance' ) : __( 'No scan has been completed yet.', 'site-assurance' ) ) );
		$issues          = $latest ? array_values( array_filter( $latest['checks'], function( $check ) {
			return in_array( $check['status'], array( 'critical', 'warning' ), true );
		} ) ) : array();
		$open_incidents  = $this->logger->count_incidents( 'open' );
		$since           = time() - WEEK_IN_SECONDS;
		$post_update_ok  = $this->logger->count_events_since( array( 'post_update_assurance_passed' ), $since );
		$function_rows   = array();

		foreach ( $capability_rows as $result ) {
			$function_rows[] = array(
				'label'   => $result['title'],
				'status'  => $result['status'],
				'message' => $result['message'],
				'url'     => admin_url( 'admin.php?page=site-assurance-monitoring' ),
			);
		}
		if ( $this->form_auditor->supports_any_form_provider() ) {
			$form_status = $form_summary['validation_critical'] || $form_summary['notification_critical'] || $form_summary['presence_critical'] || $form_summary['recent_failures'] ? 'critical' : ( $form_summary['validation_warning'] || $form_summary['notification_warning'] || $form_summary['presence_warning'] || $form_summary['inactivity_warnings'] ? 'warning' : ( $form_summary['tracked'] ? 'pass' : 'info' ) );
			$function_rows[] = array(
				'label'   => __( 'Lead forms', 'site-assurance' ),
				'status'  => $form_status,
				'message' => $form_summary['tracked'] ? sprintf( /* translators: %d: form count. */ _n( '%d tracked form', '%d tracked forms', $form_summary['tracked'], 'site-assurance' ), $form_summary['tracked'] ) : __( 'No tracked forms.', 'site-assurance' ),
				'url'     => admin_url( 'admin.php?page=site-assurance-forms' ),
			);
		}
		$function_rows[] = array(
			'label'   => __( 'Transactional email', 'site-assurance' ),
			'status'  => 'critical' === $mail_runtime['last_status'] ? 'critical' : ( 'pass' === $mail_runtime['last_status'] ? 'pass' : 'info' ),
			'message' => 'critical' === $mail_runtime['last_status'] ? $mail_runtime['last_error'] : ( $mail_runtime['last_success_at'] ? __( 'Latest observed WordPress mail handoff succeeded.', 'site-assurance' ) : __( 'No WordPress mail outcome observed yet.', 'site-assurance' ) ),
			'url'     => admin_url( 'admin.php?page=site-assurance-forms' ),
		);
		if ( $has_store ) {
			$store_status = $this->worst_status_for_category( $latest, 'ecommerce' );
			$function_rows[] = array(
				'label'   => __( 'Ecommerce checkout', 'site-assurance' ),
				'status'  => $store_status,
				'message' => 'pass' === $store_status ? __( 'Local WooCommerce and expected gateway checks are healthy.', 'site-assurance' ) : __( 'Review the WooCommerce assurance findings.', 'site-assurance' ),
				'url'     => admin_url( 'admin.php?page=site-assurance-woocommerce' ),
			);
		}
		$page_status = $this->worst_status_for_category( $latest, 'pages' );
		$function_rows[] = array(
			'label'   => __( 'Critical pages', 'site-assurance' ),
			'status'  => $page_status,
			'message' => sprintf( /* translators: %d: page count. */ _n( '%d monitored page', '%d monitored pages', count( $settings['critical_pages'] ), 'site-assurance' ), count( $settings['critical_pages'] ) ),
			'url'     => admin_url( 'admin.php?page=site-assurance-diagnostics' ),
		);

		$this->page_start( __( 'Dashboard', 'site-assurance' ), __( 'See whether the WordPress functions that support leads, bookings, payments, and customer access are still healthy.', 'site-assurance' ), true, true );

		if ( isset( $_GET['onboarding'] ) && 'complete' === sanitize_key( wp_unslash( $_GET['onboarding'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			?>
			<div class="siteassure-toast siteassure-toast--success"><?php echo wp_kses( $this->icon( 'check', 17 ), SiteAssure_Utils::icon_allowed_html() ); ?><span><?php esc_html_e( 'Setup completed. Your first assurance scan is running in the background.', 'site-assurance' ); ?></span></div>
			<?php
		}
		if ( isset( $_GET['schedule_repaired'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$repaired = '1' === sanitize_key( wp_unslash( $_GET['schedule_repaired'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			?>
			<div class="siteassure-toast siteassure-toast--<?php echo $repaired ? 'success' : 'critical'; ?>"><?php echo wp_kses( $this->icon( $repaired ? 'check' : 'alert', 17 ), SiteAssure_Utils::icon_allowed_html() ); ?><span><?php echo esc_html( $repaired ? __( 'The automatic assurance schedule was created successfully.', 'site-assurance' ) : __( 'WordPress did not create the schedule. Check whether WP-Cron is disabled or blocked by the server.', 'site-assurance' ) ); ?></span></div>
			<?php
		}
		if ( isset( $_GET['plugin_monitoring_stopped'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$stopped = '1' === sanitize_key( wp_unslash( $_GET['plugin_monitoring_stopped'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			?>
			<div class="siteassure-toast siteassure-toast--<?php echo $stopped ? 'success' : 'critical'; ?>"><?php echo wp_kses( $this->icon( $stopped ? 'check' : 'alert', 17 ), SiteAssure_Utils::icon_allowed_html() ); ?><span><?php echo esc_html( $stopped ? __( 'The plugin was removed from protected monitoring and the assurance baseline was refreshed.', 'site-assurance' ) : __( 'SiteAssure could not stop monitoring that plugin. Refresh the page and confirm that it is inactive or no longer installed.', 'site-assurance' ) ); ?></span></div>
			<?php
		}

		?>
		<?php if ( 'critical' === $mail_runtime['last_status'] ) : ?>
			<div class="siteassure-inline-notice siteassure-inline-notice--critical siteassure-section-card--spaced"><?php echo wp_kses( $this->icon( 'alert', 18 ), SiteAssure_Utils::icon_allowed_html() ); ?><div><strong><?php esc_html_e( 'WordPress mail is failing', 'site-assurance' ); ?></strong><p><?php echo esc_html( sprintf( /* translators: %1$s: preceding WordPress mail health message. */ __( '%1$s Local SiteAssure email alerts may not be delivered. Alert attempts are limited while the mail path remains unhealthy.', 'site-assurance' ), $mail_runtime['last_error'] ? $mail_runtime['last_error'] : __( 'The latest recorded mail attempt failed.', 'site-assurance' ) ) ); ?></p><a href="<?php echo esc_url( admin_url( 'admin.php?page=site-assurance-forms' ) ); ?>"><?php esc_html_e( 'Review mail health', 'site-assurance' ); ?></a></div></div>
		<?php endif; ?>
		<?php if ( ! empty( $email_verification['form_testing_blocked'] ) ) : ?>
			<div class="siteassure-inline-notice siteassure-inline-notice--warning siteassure-section-card--spaced"><?php echo wp_kses( $this->icon( 'mail', 18 ), SiteAssure_Utils::icon_allowed_html() ); ?><div><strong><?php esc_html_e( 'Email delivery verification required', 'site-assurance' ); ?></strong><p><?php echo esc_html( $email_verification['summary'] ); ?></p><p><?php esc_html_e( 'Controlled form submissions are paused. Other monitoring continues.', 'site-assurance' ); ?></p><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="siteassure_retry_email_verification"><?php wp_nonce_field( 'siteassure_retry_email_verification' ); ?><button type="submit" class="siteassure-button siteassure-button--secondary" <?php disabled( empty( $email_verification['can_retry'] ) ); ?>><?php esc_html_e( 'Retry email verification', 'site-assurance' ); ?></button></form></div></div>
		<?php endif; ?>
		<div class="siteassure-dashboard-grid">
			<section class="siteassure-score-card siteassure-card">
				<div class="siteassure-score-card__content">
					<div><span class="siteassure-eyebrow"><?php echo esc_html( $score_eyebrow ); ?></span><h2><?php echo esc_html( $score_heading ); ?></h2><p><?php echo esc_html( $score_description ); ?></p></div>
					<?php if ( null !== $display_score ) : ?><div class="siteassure-score-ring" style="--score: <?php echo esc_attr( $display_score ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %d: assurance score. */ __( 'Assurance score %d out of 100', 'site-assurance' ), absint( $display_score ) ) ); ?>"><div><strong><?php echo esc_html( $display_score ); ?></strong><span>/100</span></div><?php if ( $score_limited ) : ?><span class="siteassure-score-limit-indicator" role="img" data-score-tooltip="<?php echo esc_attr( $score_limit_message ); ?>" aria-label="<?php echo esc_attr( $score_limit_message ); ?>" tabindex="0">!</span><?php endif; ?></div><?php else : ?><div class="siteassure-score-ring siteassure-score-ring--empty<?php echo ( $initial_scan_pending || $cloud_connected ) ? ' siteassure-score-ring--scanning' : ''; ?>" aria-label="<?php echo esc_attr( $score_empty_label ); ?>"><div><?php echo wp_kses( $this->icon( 'pulse', 28 ), SiteAssure_Utils::icon_allowed_html() ); ?></div></div><?php endif; ?>
				</div>
				<div class="siteassure-score-card__footer"><span><?php echo esc_html( $score_footer ); ?></span><div class="siteassure-score-card__actions"><a class="siteassure-button siteassure-button--light" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=siteassure_export_report' ), 'siteassure_export_report' ) ); ?>"><?php echo wp_kses( $this->icon( 'download', 17 ), SiteAssure_Utils::icon_allowed_html() ); ?><?php esc_html_e( 'Export report', 'site-assurance' ); ?></a></div></div>
			</section>

			<aside class="siteassure-schedule-card siteassure-card siteassure-schedule-card--<?php echo esc_attr( $schedule['status'] ); ?>">
				<div class="siteassure-schedule-card__head"><span class="siteassure-status-icon siteassure-status-icon--<?php echo esc_attr( $schedule['status'] ); ?>"><?php echo wp_kses( $this->status_icon( $schedule['status'] ), SiteAssure_Utils::icon_allowed_html() ); ?></span><div><span class="siteassure-eyebrow"><?php esc_html_e( 'Automatic assurance', 'site-assurance' ); ?></span><h2><?php echo esc_html( $schedule['title'] ); ?></h2></div></div>
				<p><?php echo esc_html( $schedule['message'] ); ?></p>
				<div class="siteassure-schedule-meta"><span><small><?php esc_html_e( 'Last scheduled scan', 'site-assurance' ); ?></small><strong><?php echo esc_html( $schedule['last_completed'] ? human_time_diff( $schedule['last_completed'], time() ) . ' ' . __( 'ago', 'site-assurance' ) : __( 'Not completed yet', 'site-assurance' ) ); ?></strong></span><span><small><?php esc_html_e( 'Next event', 'site-assurance' ); ?></small><strong><?php echo esc_html( $schedule['next_scheduled'] ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $schedule['next_scheduled'] ) : __( 'Not scheduled', 'site-assurance' ) ); ?></strong></span></div>
				<?php if ( ! $schedule['next_scheduled'] ) : ?><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="siteassure-schedule-repair"><input type="hidden" name="action" value="siteassure_repair_schedule"><?php wp_nonce_field( 'siteassure_repair_schedule' ); ?><button type="submit" class="siteassure-button siteassure-button--secondary"><?php esc_html_e( 'Create schedule', 'site-assurance' ); ?></button></form><?php endif; ?>
			</aside>
		</div>

		<div class="siteassure-stat-grid">
			<?php
			$this->stat_card( __( 'Open incidents', 'site-assurance' ), $open_incidents, $open_incidents ? 'critical' : 'positive', 'alert' );
			$this->stat_card( __( 'Tracked forms', 'site-assurance' ), absint( $form_summary['tracked'] ), 'neutral', 'form' );
			$this->stat_card( __( 'Form submissions · 7 days', 'site-assurance' ), absint( $period_metrics['form_successes'] ), 'neutral', 'activity' );
			$this->stat_card( __( 'Post-update checks · 7 days', 'site-assurance' ), $post_update_ok, 'positive', 'check' );
			?>
		</div>

		<div class="siteassure-outcome-grid">
			<section class="siteassure-card siteassure-section-card">
				<div class="siteassure-section-heading"><div><span class="siteassure-eyebrow"><?php esc_html_e( 'Business outcomes', 'site-assurance' ); ?></span><h2><?php esc_html_e( 'Protected functionality', 'site-assurance' ); ?></h2><p><?php esc_html_e( 'See the current health of monitored website functions and the plugins they depend on.', 'site-assurance' ); ?></p></div><a href="<?php echo esc_url( admin_url( 'admin.php?page=site-assurance-monitoring' ) ); ?>"><?php esc_html_e( 'Manage protection', 'site-assurance' ); ?></a></div>
				<div class="siteassure-function-list"><?php foreach ( $function_rows as $row ) : ?><?php $this->function_status_row( $row ); ?><?php endforeach; ?></div>
			</section>

			<section class="siteassure-card siteassure-section-card">
				<div class="siteassure-section-heading"><div><span class="siteassure-eyebrow"><?php esc_html_e( 'Last 7 days', 'site-assurance' ); ?></span><h2><?php esc_html_e( 'Assurance activity', 'site-assurance' ); ?></h2><p><?php esc_html_e( 'Operational signals recorded locally without storing submitted form content or email message data.', 'site-assurance' ); ?></p></div></div>
				<div class="siteassure-week-grid"><div><strong><?php echo esc_html( absint( $period_metrics['form_successes'] ) ); ?></strong><span><?php esc_html_e( 'successful form submissions', 'site-assurance' ); ?></span></div><div><strong><?php echo esc_html( absint( $period_metrics['form_failures'] ) ); ?></strong><span><?php esc_html_e( 'failed form outcomes', 'site-assurance' ); ?></span></div><div><strong><?php echo esc_html( absint( $period_metrics['mail_successes'] ) ); ?></strong><span><?php esc_html_e( 'mail handoffs accepted', 'site-assurance' ); ?></span></div><div><strong><?php echo esc_html( absint( $period_metrics['mail_failures'] ) ); ?></strong><span><?php esc_html_e( 'immediate mail failures', 'site-assurance' ); ?></span></div></div>
			</section>
		</div>

		<div class="siteassure-content-grid">
			<section class="siteassure-card siteassure-section-card"><div class="siteassure-section-heading"><div><span class="siteassure-eyebrow"><?php esc_html_e( 'Priority', 'site-assurance' ); ?></span><h2><?php esc_html_e( 'What needs attention', 'site-assurance' ); ?></h2></div><a href="<?php echo esc_url( admin_url( 'admin.php?page=site-assurance-diagnostics' ) ); ?>"><?php esc_html_e( 'View diagnostics', 'site-assurance' ); ?></a></div><?php if ( ! $latest ) : ?><?php $this->empty_state( 'scan', $initial_scan_pending ? __( 'First scan in progress', 'site-assurance' ) : __( 'No scan results yet', 'site-assurance' ), $initial_scan_pending ? __( 'SiteAssure is establishing the initial baseline in the background.', 'site-assurance' ) : __( 'Run a scan to establish the site’s first assurance baseline.', 'site-assurance' ) ); ?><?php elseif ( ! $issues ) : ?><?php $this->empty_state( 'check', __( 'No current issues', 'site-assurance' ), __( 'All local checks passed. Scheduled local scans will continue daily.', 'site-assurance' ), 'success' ); ?><?php else : ?><div class="siteassure-issue-list"><?php foreach ( array_slice( $issues, 0, 6 ) as $issue ) : ?><?php $this->issue_row( $issue ); ?><?php endforeach; ?></div><?php endif; ?></section>
			<section class="siteassure-card siteassure-section-card"><div class="siteassure-section-heading"><div><span class="siteassure-eyebrow"><?php esc_html_e( 'Incidents', 'site-assurance' ); ?></span><h2><?php esc_html_e( 'Failures and recoveries', 'site-assurance' ); ?></h2></div><a href="<?php echo esc_url( admin_url( 'admin.php?page=site-assurance-activity' ) ); ?>"><?php esc_html_e( 'View activity', 'site-assurance' ); ?></a></div><?php if ( ! $incidents ) : ?><?php $this->empty_state( 'check', __( 'No incidents recorded', 'site-assurance' ), __( 'New assurance failures will be grouped with their recovery and likely preceding changes.', 'site-assurance' ), 'success' ); ?><?php else : ?><div class="siteassure-incident-list"><?php foreach ( $incidents as $incident ) : ?><?php $this->incident_row( $incident ); ?><?php endforeach; ?></div><?php endif; ?></section>
		</div>

		<section class="siteassure-card siteassure-section-card siteassure-section-card--spaced"><div class="siteassure-section-heading"><div><span class="siteassure-eyebrow"><?php esc_html_e( 'Timeline', 'site-assurance' ); ?></span><h2><?php esc_html_e( 'Recent site activity', 'site-assurance' ); ?></h2></div><a href="<?php echo esc_url( admin_url( 'admin.php?page=site-assurance-activity' ) ); ?>"><?php esc_html_e( 'View all', 'site-assurance' ); ?></a></div><?php if ( ! $events ) : ?><?php $this->empty_state( 'activity', __( 'No activity recorded', 'site-assurance' ), __( 'Plugin changes, settings updates, scans, and detected errors will appear here.', 'site-assurance' ) ); ?><?php else : ?><div class="siteassure-timeline"><?php foreach ( $events as $event ) : ?><?php $this->event_row( $event ); ?><?php endforeach; ?></div><?php endif; ?></section>

		<?php if ( ! $cloud_connected ) : ?>
		<section class="siteassure-cloud-card siteassure-card siteassure-section-card--spaced"><div class="siteassure-cloud-card__badge"><?php echo wp_kses( $this->icon( 'cloud', 15 ), SiteAssure_Utils::icon_allowed_html() ); ?><?php esc_html_e( 'Optional cloud monitoring', 'site-assurance' ); ?></div><h2><?php esc_html_e( 'Keep local assurance free. Add independent reporting when WordPress itself cannot alert you.', 'site-assurance' ); ?></h2><p><?php esc_html_e( 'Connect this site for signed heartbeats, cloud scan history, and alerts delivered independently through SiteAssure Cloud.', 'site-assurance' ); ?></p><a class="siteassure-button siteassure-button--light" href="<?php echo esc_url( admin_url( 'admin.php?page=site-assurance-cloud' ) ); ?>"><?php esc_html_e( 'Connect cloud monitoring', 'site-assurance' ); ?><?php echo wp_kses( $this->icon( 'arrow', 16 ), SiteAssure_Utils::icon_allowed_html() ); ?></a></section>
		<?php endif; ?>
		<?php
		$this->page_end();
	}

	/**
	 * Diagnostics page.
	 *
	 * @return void
	 */
	public function export_support_diagnostics() {
		$this->guard();
		check_admin_referer( 'siteassure_export_support_diagnostics' );
		$export = new SiteAssure_Support_Diagnostics( $this->logger, $this->cloud );
		$payload = $export->build();
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="siteassure-plugin-diagnostics-' . gmdate( 'Y-m-d-His' ) . '.json"' );
		echo wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download, allowlisted and minimized above.
		exit;
	}

	public function render_diagnostics() {
		$this->guard();
		$latest = $this->normalize_latest_scan( $this->logger->get_latest_scan() );
		$groups = array(
			'site'    => __( 'WordPress environment', 'site-assurance' ),
			'plugins'      => __( 'Plugins and error recovery', 'site-assurance' ),
			'capabilities' => __( 'Protected functionality', 'site-assurance' ),
			'pages'        => __( 'Critical pages', 'site-assurance' ),
		);
		$core_checks = $latest ? array_values( array_filter( $latest['checks'], function( $check ) use ( $groups ) {
			return isset( $groups[ $check['category'] ] );
		} ) ) : array();
		$core_counts = array( 'pass' => 0, 'warning' => 0, 'critical' => 0, 'info' => 0 );

		foreach ( $core_checks as $check ) {
			if ( isset( $core_counts[ $check['status'] ] ) ) {
				++$core_counts[ $check['status'] ];
			}
		}

		$core_score = max( 0, 100 - ( $core_counts['critical'] * 18 ) - ( $core_counts['warning'] * 7 ) );
		$core_status = $core_counts['critical'] ? 'critical' : ( $core_counts['warning'] ? 'warning' : 'pass' );

		$this->page_start( __( 'Diagnostics', 'site-assurance' ), __( 'Review WordPress, plugin recovery, protected functionality, and critical-page checks.', 'site-assurance' ), true );
		?>
		<?php if ( ! $latest ) : ?>
			<section class="siteassure-card siteassure-section-card">
				<?php $this->empty_state( 'scan', __( 'Run your first scan', 'site-assurance' ), __( 'Diagnostics will be grouped here after the initial assurance scan.', 'site-assurance' ) ); ?>
			</section>
		<?php else : ?>
			<div class="siteassure-diagnostic-summary siteassure-card">
				<div><span class="siteassure-status-dot siteassure-status-dot--<?php echo esc_attr( $core_status ); ?>"></span><strong><?php echo esc_html( $this->score_heading( $core_score ) ); ?></strong><span><?php echo esc_html( sprintf( /* translators: %s: scan duration in seconds. */ __( 'Scan completed in %s seconds', 'site-assurance' ), number_format_i18n( max( 0, absint( $latest['duration_ms'] ) ) / 1000, 2 ) ) ); ?></span></div>
				<div><?php echo esc_html( sprintf( /* translators: %1$d: healthy check count, %2$d: warning count, %3$d: critical check count. */ __( '%1$d healthy · %2$d warnings · %3$d critical', 'site-assurance' ), $core_counts['pass'], $core_counts['warning'], $core_counts['critical'] ) ); ?></div>
			</div>
			<?php foreach ( $groups as $group_key => $group_label ) : ?>
				<?php $group_checks = array_values( array_filter( $latest['checks'], function( $check ) use ( $group_key ) { return $group_key === $check['category']; } ) ); ?>
				<?php if ( ! $group_checks ) { continue; } ?>
				<section class="siteassure-card siteassure-diagnostic-group">
					<div class="siteassure-section-heading"><div><h2><?php echo esc_html( $group_label ); ?></h2><p><?php echo esc_html( sprintf( /* translators: %d: check count. */ _n( '%d check', '%d checks', count( $group_checks ), 'site-assurance' ), count( $group_checks ) ) ); ?></p></div></div>
					<div class="siteassure-diagnostic-list">
						<?php foreach ( $group_checks as $check ) : ?>
							<details class="siteassure-diagnostic-row" <?php echo 'critical' === $check['status'] ? 'open' : ''; ?>>
								<summary>
									<span class="siteassure-status-icon siteassure-status-icon--<?php echo esc_attr( $check['status'] ); ?>"><?php echo wp_kses( $this->status_icon( $check['status'] ), SiteAssure_Utils::icon_allowed_html() ); ?></span>
									<span class="siteassure-diagnostic-row__main"><strong><?php echo esc_html( $check['title'] ); ?></strong><span><?php echo esc_html( $check['message'] ); ?></span></span>
									<span class="siteassure-badge siteassure-badge--<?php echo esc_attr( $check['status'] ); ?>"><?php echo esc_html( SiteAssure_Utils::status_label( $check['status'] ) ); ?></span>
									<span class="siteassure-chevron"><?php echo wp_kses( $this->icon( 'chevron', 16 ), SiteAssure_Utils::icon_allowed_html() ); ?></span>
								</summary>
								<div class="siteassure-diagnostic-details">
									<p><?php echo esc_html( $check['message'] ); ?></p>
									<?php $this->render_check_details( $check ); ?>
								</div>
							</details>
						<?php endforeach; ?>
					</div>
				</section>
			<?php endforeach; ?>
		<?php endif; ?>
		<section class="siteassure-card siteassure-section-card siteassure-section-card--spaced"><div class="siteassure-section-heading"><div><h2><?php esc_html_e( 'Support diagnostics', 'site-assurance' ); ?></h2><p><?php esc_html_e( 'Download local software, form-check, discovery and schedule details for support. Form submissions, email recipients, passwords, CAPTCHA keys and webhook destinations are excluded. Downloading does not run tests or send email.', 'site-assurance' ); ?></p></div><a class="siteassure-button siteassure-button--secondary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=siteassure_export_support_diagnostics' ), 'siteassure_export_support_diagnostics' ) ); ?>"><?php esc_html_e( 'Download', 'site-assurance' ); ?></a></div></section>
		<?php
		$this->page_end();
	}

	/**
	 * Forms page.
	 *
	 * @return void
	 */
	public function render_forms() {
		$this->guard();

		$groups               = $this->form_auditor->get_provider_groups();
		$forms                = $this->form_auditor->get_forms();
		$selected_form_keys   = $this->form_auditor->get_selected_form_keys();
		$tracked_forms        = array_values( array_filter( $forms, static function ( $form ) use ( $selected_form_keys ) {
			return ! empty( $form['key'] ) && in_array( $form['key'], $selected_form_keys, true );
		} ) );
		$summary              = $this->form_auditor->summarize_forms( $forms );
		$operational          = $this->form_auditor->get_operational_summary();
		$mail_runtime         = $this->form_auditor->get_mail_runtime();
		$email_verification   = $this->cloud->get_email_delivery_backup_status();
		$email_verification_notice_class = isset( $email_verification['state'] ) && 'verified' === $email_verification['state'] ? ' siteassure-inline-notice--info' : '';
		$mail_source_labels   = array(
			'website'          => __( 'a website email', 'site-assurance' ),
			'manual_test'      => __( 'the manual WordPress mail test', 'site-assurance' ),
			'weekly_heartbeat' => __( 'the legacy mail heartbeat', 'site-assurance' ),
			'scan_alert'       => __( 'a scheduled SiteAssure alert', 'site-assurance' ),
			'immediate_alert'  => __( 'an immediate SiteAssure alert', 'site-assurance' ),
			'weekly_summary'   => __( 'the weekly SiteAssure summary', 'site-assurance' ),
		);
		$mail_failure_source = ! empty( $mail_runtime['last_failure_source'] ) && isset( $mail_source_labels[ $mail_runtime['last_failure_source'] ] ) ? $mail_source_labels[ $mail_runtime['last_failure_source'] ] : '';
		$settings             = SiteAssure_Utils::get_settings();
		$latest_mail_test       = $this->form_auditor->get_latest_mail_test();
		$detected_challenge   = $this->form_auditor->get_detected_challenge_integration( $forms );
		$validation_total   = absint( $operational['validation_supported'] );
		$validation_value   = $validation_total ? sprintf( /* translators: %1$d: healthy component count, %2$d: total component count. */ __( '%1$d of %2$d healthy', 'site-assurance' ), $operational['validation_pass'], $validation_total ) : '—';
		$validation_tone    = $operational['validation_critical'] ? 'critical' : ( $operational['validation_warning'] ? 'warning' : ( $operational['validation_pass'] ? 'positive' : 'neutral' ) );
		$notification_total = absint( $operational['notification_supported'] );
		$notification_value = $notification_total ? sprintf( /* translators: %1$d: healthy component count, %2$d: total component count. */ __( '%1$d of %2$d healthy', 'site-assurance' ), $operational['notification_pass'], $notification_total ) : '—';
		$notification_tone  = $operational['notification_critical'] ? 'critical' : ( $operational['notification_warning'] ? 'warning' : ( $operational['notification_pass'] ? 'positive' : 'neutral' ) );
		$presence_total     = absint( $operational['presence_supported'] );
		$presence_value     = $presence_total ? sprintf( /* translators: %1$d: form count with a detected placement, %2$d: tracked form count. */ __( '%1$d of %2$d found', 'site-assurance' ), $operational['presence_pass'], $presence_total ) : '—';
		$presence_tone      = $operational['presence_critical'] ? 'critical' : ( $operational['presence_warning'] ? 'warning' : ( $operational['presence_pass'] ? 'positive' : 'neutral' ) );
		$mail_value         = 'critical' === $mail_runtime['last_status'] ? __( 'Attention', 'site-assurance' ) : ( 'pass' === $mail_runtime['last_status'] ? __( 'Healthy', 'site-assurance' ) : __( 'No data', 'site-assurance' ) );
		$mail_tone          = 'critical' === $mail_runtime['last_status'] ? 'critical' : ( 'pass' === $mail_runtime['last_status'] ? 'positive' : 'neutral' );
		$challenge_value    = $detected_challenge ? sanitize_text_field( $detected_challenge['name'] ) : __( 'None detected', 'site-assurance' );
		$challenge_tone     = ! $detected_challenge
			? 'neutral'
			: ( 'pass' === $detected_challenge['tone'] ? 'positive' : ( in_array( $detected_challenge['tone'], array( 'warning', 'critical' ), true ) ? $detected_challenge['tone'] : 'neutral' ) );
		$has_adapter        = $this->form_auditor->supports_any_form_provider();
		$missing_locations  = count( array_filter( $tracked_forms, function ( $form ) { return empty( $form['placement_count'] ); } ) );
		$location_discovery = $this->form_auditor->get_form_location_discovery_status();

		$this->page_start( __( 'Forms', 'site-assurance' ), __( 'Monitor forms across supported providers, confirm live placement, and watch real submission and WordPress mail outcomes.', 'site-assurance' ), true );
		$this->updated_notice();
		?>
		<div class="siteassure-stat-grid siteassure-stat-grid--compact">
			<?php
			$this->stat_card( __( 'Tracked forms', 'site-assurance' ), $has_adapter ? $summary['tracked'] : '—', 'neutral', 'form' );
			$this->stat_card( __( 'Validation / submission', 'site-assurance' ), $validation_value, $validation_tone, 'scan' );
			$this->stat_card( __( 'Notification handoff', 'site-assurance' ), $notification_value, $notification_tone, 'mail' );
			$this->stat_card( __( 'Frontend presence', 'site-assurance' ), $presence_value, $presence_tone, 'pages' );
			$this->stat_card( __( 'Challenge protection', 'site-assurance' ), $challenge_value, $challenge_tone, 'shield' );
			$this->stat_card( __( 'WordPress mail', 'site-assurance' ), $mail_value, $mail_tone, 'mail' );
			?>
		</div>

		<?php if ( $has_adapter && $forms ) : ?>
			<?php
			$discovery_status = sanitize_key( $location_discovery['status'] );
			$discovery_mode   = isset( $location_discovery['mode'] ) && 'full' === $location_discovery['mode'] ? 'full' : 'smart';
			$discovery_label  = 'full' === $discovery_mode ? __( 'Full discovery', 'site-assurance' ) : __( 'Smart discovery', 'site-assurance' );
			$discovery_text   = 'running' === $discovery_status
				? sprintf( /* translators: %1$s: discovery mode label, %2$d: processed URL count, %3$d: total URL count. */ __( '%1$s: checking frontend URLs %2$d of %3$d.', 'site-assurance' ), $discovery_label, absint( $location_discovery['processed'] ), absint( $location_discovery['total'] ) )
				: ( 'complete' === $discovery_status
					? sprintf( /* translators: %1$s: discovery mode label, %2$d: checked URL count, %3$d: rendered placement count. */ __( '%1$s last checked %2$d URLs and found %3$d rendered form placements.', 'site-assurance' ), $discovery_label, absint( $location_discovery['total'] ), absint( $location_discovery['found'] ) )
					: __( 'Rendered-page discovery has not run yet.', 'site-assurance' ) );
			$discovery_badge  = 'running' === $discovery_status ? __( 'Scanning', 'site-assurance' ) : ( 'complete' === $discovery_status ? __( 'Complete', 'site-assurance' ) : __( 'Not run', 'site-assurance' ) );
			$discovery_summary = 'running' === $discovery_status
				? sprintf( /* translators: %s: smart or full discovery label. */ __( '%s in progress', 'site-assurance' ), $discovery_label )
				: ( 'complete' === $discovery_status ? sprintf( /* translators: %s: smart or full discovery label. */ __( '%s complete', 'site-assurance' ), $discovery_label ) : __( 'Discovery has not run yet', 'site-assurance' ) );
			$discovery_detail = $discovery_text;
			if ( 'complete' === $discovery_status && ! empty( $location_discovery['completed_at'] ) ) {
				$completed_mysql  = get_date_from_gmt( gmdate( 'Y-m-d H:i:s', absint( $location_discovery['completed_at'] ) ) );
				$discovery_detail = sprintf( /* translators: %s: human-readable elapsed time. */ __( 'Last checked %s.', 'site-assurance' ), SiteAssure_Utils::format_date( $completed_mysql ) );
			}
			$checked_urls = 'running' === $discovery_status ? absint( $location_discovery['processed'] ) : absint( $location_discovery['total'] );
			?>
			<section class="siteassure-card siteassure-form-location-discovery siteassure-form-location-discovery--forms"
				data-siteassure-form-location-discovery
				data-status="<?php echo esc_attr( $discovery_status ); ?>"
				data-mode="<?php echo esc_attr( $discovery_mode ); ?>"
				data-auto-start="<?php echo esc_attr( ! get_option( 'siteassure_form_frontend_initial_discovery_v1', 0 ) ? '1' : '0' ); ?>">
				<header class="siteassure-form-location-discovery__header">
					<div class="siteassure-form-location-discovery__content">
						<div class="siteassure-form-icon"><?php echo wp_kses( $this->icon( 'pages', 20 ), SiteAssure_Utils::icon_allowed_html() ); ?></div>
						<div>
							<span class="siteassure-eyebrow"><?php esc_html_e( 'Form Discovery', 'site-assurance' ); ?></span>
							<h2><?php esc_html_e( 'Find forms in rendered pages', 'site-assurance' ); ?></h2>
							<p><?php esc_html_e( 'Smart discovery checks important pages and a representative sample of public content to locate supported forms and keep their test locations current.', 'site-assurance' ); ?></p>
						</div>
					</div>
					<span class="siteassure-form-location-discovery__badge siteassure-form-location-discovery__badge--<?php echo esc_attr( $discovery_status ); ?>" data-form-location-status-label><?php echo esc_html( $discovery_badge ); ?></span>
				</header>
				<div class="siteassure-form-location-discovery__status-panel">
					<div class="siteassure-form-location-discovery__status">
						<div class="siteassure-form-location-discovery__status-heading"><strong data-form-location-summary><?php echo esc_html( $discovery_summary ); ?></strong><span data-form-location-message><?php echo esc_html( $discovery_detail ); ?></span></div>
						<div class="siteassure-form-location-discovery__progress" aria-hidden="true"><span style="width: <?php echo esc_attr( absint( $location_discovery['percent'] ) ); ?>%" data-form-location-progress></span></div>
						<small data-form-location-error hidden></small>
					</div>
					<div class="siteassure-form-location-discovery__metrics">
						<div><span><?php esc_html_e( 'URLs checked', 'site-assurance' ); ?></span><strong data-form-location-checked><?php echo esc_html( $checked_urls ); ?></strong></div>
						<div><span><?php esc_html_e( 'Placements found', 'site-assurance' ); ?></span><strong data-form-location-found><?php echo esc_html( absint( $location_discovery['found'] ) ); ?></strong></div>
					</div>
				</div>
				<div class="siteassure-form-location-discovery__actions">
					<button type="button" class="siteassure-text-button" data-full-form-location-scan data-discovery-mode="full"><?php esc_html_e( 'Scan every frontend URL', 'site-assurance' ); ?></button>
					<button type="button" class="siteassure-button siteassure-button--secondary" data-refresh-form-locations data-discovery-mode="smart"><?php esc_html_e( 'Refresh form locations', 'site-assurance' ); ?></button>
				</div>
			</section>
		<?php endif; ?>

		<section class="siteassure-card siteassure-section-card siteassure-section-card--spaced">
			<div class="siteassure-section-heading"><div><span class="siteassure-eyebrow"><?php esc_html_e( 'Current health', 'site-assurance' ); ?></span><h2><?php esc_html_e( 'Form-provider assurance', 'site-assurance' ); ?></h2><p><?php esc_html_e( 'Local validation checks test values without creating a lead. Notification handoff checks ask the form provider to prepare enabled notifications, then intercept them before delivery. Real submissions and WordPress mail outcomes remain monitored separately.', 'site-assurance' ); ?></p></div></div>

			<?php if ( ! $has_adapter ) : ?>
				<?php $this->empty_state( 'form', __( 'No form assurance adapter detected', 'site-assurance' ), __( 'Supported forms: Contact Form 7, WPForms, Gravity Forms, Formidable Forms, Divi 4 & 5 forms, and Elementor Pro forms.', 'site-assurance' ) ); ?>
			<?php else : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="siteassure-form-tracking-form">
					<input type="hidden" name="action" value="siteassure_save_form_tracking">
					<?php wp_nonce_field( 'siteassure_save_form_tracking' ); ?>
					<div class="siteassure-form-tracking-intro"><div class="siteassure-form-tracking-intro__actions"><button type="button" class="siteassure-button siteassure-button--secondary" data-open-form-picker><?php esc_html_e( 'Choose forms to monitor', 'site-assurance' ); ?></button></div></div>
					<div class="siteassure-form-global-settings">
						<label class="siteassure-form-inactivity-field"><span><?php esc_html_e( 'Default no-submission alert', 'site-assurance' ); ?></span><select name="form_inactivity_days_global"><?php foreach ( array( 0 => __( 'Disabled', 'site-assurance' ), 3 => __( 'After 3 days (busy sites)', 'site-assurance' ), 7 => __( 'After 7 days', 'site-assurance' ), 14 => __( 'After 14 days', 'site-assurance' ), 30 => __( 'After 30 days', 'site-assurance' ) ) as $days => $label ) : ?><option value="<?php echo esc_attr( $days ); ?>" <?php selected( absint( isset( $settings['form_inactivity_days_global'] ) ? $settings['form_inactivity_days_global'] : 7 ), $days ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select><small><?php esc_html_e( 'Used by tracked forms unless an individual form override is selected below. Use 3 days for consistently busy lead forms; 7 days remains the safer default for most sites. Monitoring begins only after the first successful real submission.', 'site-assurance' ); ?></small></label>
					</div>

					<?php if ( ! $tracked_forms ) : ?>
						<?php $this->empty_state( 'form', __( 'No forms selected for monitoring', 'site-assurance' ), __( 'Open the complete form list to choose the forms that should appear here and receive assurance checks.', 'site-assurance' ) ); ?>
					<?php endif; ?>

					<?php foreach ( $groups as $group ) : ?>
						<?php if ( empty( $group['available'] ) ) { continue; } ?>
						<?php
						$provider_forms_all = (array) $group['forms'];
						$provider_forms = array_values( array_filter( $provider_forms_all, static function ( $form ) use ( $selected_form_keys ) {
							return ! empty( $form['key'] ) && in_array( $form['key'], $selected_form_keys, true );
						} ) );
						$capabilities          = (array) $group['capabilities'];
						$has_validation        = ! empty( $capabilities['validation_check'] );
						$has_notification      = ! empty( $capabilities['notification_handoff'] );
						$is_formidable         = isset( $group['id'] ) && 'formidable' === $group['id'];
						$provider_check_text   = $has_validation
							? ( $has_notification ? __( 'Includes local validation and notification handoff checks.', 'site-assurance' ) : __( 'Includes a safe local validation check.', 'site-assurance' ) )
							: ( $has_notification ? __( 'Includes notification handoff, live presence, and passive real-outcome monitoring. A separate validation-only check is not run locally.', 'site-assurance' ) : __( 'Includes configuration and live presence monitoring. Eligible forms can also receive controlled cloud tests.', 'site-assurance' ) );
						$provider_badge_text   = $has_validation && $has_notification ? __( 'Validation + handoff', 'site-assurance' ) : ( $has_notification ? __( 'Handoff check', 'site-assurance' ) : __( 'Presence + cloud', 'site-assurance' ) );
						$provider_badge_status = $has_validation || $has_notification ? 'pass' : 'info';
						if ( $is_formidable ) {
							$provider_check_text = __( 'Configuration, frontend presence, and real submissions are monitored locally. Cloud Monitoring can run controlled tests manually, daily, weekly, or after relevant updates.', 'site-assurance' );
							$provider_badge_text = __( 'Passive + cloud assurance', 'site-assurance' );
						}
						if ( ! $provider_forms ) {
							continue;
						}
						?>
						<div class="siteassure-section-heading siteassure-section-heading--compact"><div><h2><?php echo esc_html( $group['name'] ); ?></h2><p><?php echo esc_html( $provider_check_text ); ?></p></div><span class="siteassure-badge siteassure-badge--<?php echo esc_attr( $provider_badge_status ); ?>"><?php echo esc_html( $provider_badge_text ); ?></span></div>

							<div class="siteassure-form-audit-list siteassure-form-health-list">
								<div class="siteassure-form-audit-list__head"><span><?php esc_html_e( 'Form', 'site-assurance' ); ?></span><span><?php esc_html_e( 'Validation / submission', 'site-assurance' ); ?></span><span><?php esc_html_e( 'Notification handoff', 'site-assurance' ); ?></span><span><?php esc_html_e( 'Frontend presence', 'site-assurance' ); ?></span><span><?php esc_html_e( 'Real activity', 'site-assurance' ); ?></span><span><?php esc_html_e( 'Overall', 'site-assurance' ); ?></span></div>
								<?php foreach ( $provider_forms as $form ) : ?>
									<?php
									$runtime             = isset( $form['runtime'] ) && is_array( $form['runtime'] ) ? $form['runtime'] : array();
									$cloud_transaction_supported = ! empty( $form['transaction_supported'] );
									$cloud_submission    = $this->form_auditor->get_cloud_transaction_signal( $runtime, 'submission' );
									$cloud_handoff       = $this->form_auditor->get_cloud_transaction_signal( $runtime, 'handoff' );
									$validation_status   = $has_validation && isset( $runtime['validation_status'] ) && in_array( $runtime['validation_status'], array( 'pass', 'limited', 'warning', 'critical' ), true ) ? $runtime['validation_status'] : ( $cloud_transaction_supported && ! empty( $cloud_submission['available'] ) ? $cloud_submission['status'] : 'info' );
									$notification_status = $has_notification && isset( $runtime['notification_status'] ) && in_array( $runtime['notification_status'], array( 'pass', 'warning', 'critical' ), true ) ? $runtime['notification_status'] : ( $cloud_transaction_supported && ! empty( $cloud_handoff['available'] ) ? $cloud_handoff['status'] : 'info' );
									$presence_status     = isset( $runtime['presence_status'] ) && in_array( $runtime['presence_status'], array( 'pass', 'warning', 'critical' ), true ) ? $runtime['presence_status'] : 'info';
									$overall_status    = isset( $form['operational_health'] ) && in_array( $form['operational_health'], array( 'pass', 'warning', 'critical' ), true ) ? $form['operational_health'] : 'info';
									foreach ( array( $validation_status, $notification_status ) as $effective_status ) {
										if ( 'critical' === $effective_status ) {
											$overall_status = 'critical';
										} elseif ( 'warning' === $effective_status && 'critical' !== $overall_status ) {
											$overall_status = 'warning';
										}
									}
									$overall_inactive  = ! empty( $form['tracked'] ) && isset( $form['inactivity']['status'] ) && 'warning' === $form['inactivity']['status'] && 'critical' !== $overall_status;
									$overall_label     = $overall_inactive ? __( 'Inactive', 'site-assurance' ) : SiteAssure_Utils::status_label( $overall_status );
									$last_real_status  = ! empty( $runtime['last_status'] ) ? sanitize_key( $runtime['last_status'] ) : '';
									$last_real_label   = $last_real_status ? ucwords( str_replace( '_', ' ', $last_real_status ) ) : __( 'No submissions observed', 'site-assurance' );
									$inactivity_override = $this->form_auditor->get_inactivity_override( $form['key'] );
									$monitoring_scope_label = ! empty( $form['monitoring_scope'] ) ? sanitize_text_field( $form['monitoring_scope'] ) : __( 'Visibility and activity only.', 'site-assurance' );
									$validation_label = $has_validation
										? SiteAssure_Utils::status_label( $validation_status )
										: ( $cloud_transaction_supported && ! empty( $cloud_submission['available'] ) ? SiteAssure_Utils::status_label( $validation_status ) : ( $is_formidable ? __( 'Not tested yet', 'site-assurance' ) : ( $cloud_transaction_supported ? __( 'Cloud test available', 'site-assurance' ) : __( 'Not checked locally', 'site-assurance' ) ) ) );
									$validation_detail = $has_validation && ! empty( $runtime['last_validation_check_at'] )
										? SiteAssure_Utils::format_date( $runtime['last_validation_check_at'] )
										: ( $cloud_transaction_supported && ! empty( $cloud_submission['available'] ) ? $cloud_submission['detail'] : ( $cloud_transaction_supported ? __( 'Available in controlled cloud test', 'site-assurance' ) : __( 'No separate local check', 'site-assurance' ) ) );
									$notification_label = $has_notification
										? SiteAssure_Utils::status_label( $notification_status )
										: ( $cloud_transaction_supported && ! empty( $cloud_handoff['available'] ) ? SiteAssure_Utils::status_label( $notification_status ) : ( $is_formidable ? __( 'Passive monitoring', 'site-assurance' ) : ( $cloud_transaction_supported ? __( 'Cloud test available', 'site-assurance' ) : __( 'Not checked locally', 'site-assurance' ) ) ) );
									$notification_detail = $has_notification && ! empty( $runtime['last_notification_check_at'] )
										? SiteAssure_Utils::format_date( $runtime['last_notification_check_at'] )
										: ( $cloud_transaction_supported && ! empty( $cloud_handoff['available'] ) ? $cloud_handoff['detail'] : ( $is_formidable ? __( 'Real submissions + cloud tests', 'site-assurance' ) : ( $cloud_transaction_supported ? __( 'Cloud test verifies mail handoff', 'site-assurance' ) : __( 'No separate local check', 'site-assurance' ) ) ) );
									$validation_signal_title = $has_validation ? __( 'Local validation-only check', 'site-assurance' ) : __( 'Controlled cloud submission', 'site-assurance' );
									$validation_signal_message = $has_validation && ! empty( $runtime['validation_message'] ) ? $runtime['validation_message'] : ( $cloud_transaction_supported && ! empty( $cloud_submission['available'] ) ? $cloud_submission['message'] : __( 'No controlled cloud submission result is available yet.', 'site-assurance' ) );
									$notification_signal_message = $has_notification && ! empty( $runtime['notification_message'] ) ? $runtime['notification_message'] : ( $cloud_transaction_supported && ! empty( $cloud_handoff['available'] ) ? $cloud_handoff['message'] : __( 'No controlled cloud notification result is available yet.', 'site-assurance' ) );
									$notification_signal_detail = $has_notification
										? ( ! empty( $runtime['notification_count'] ) ? sprintf( /* translators: %d: notification count. */ _n( '%d notification prepared', '%d notifications prepared', absint( $runtime['notification_count'] ), 'site-assurance' ), absint( $runtime['notification_count'] ) ) : __( 'No test message delivered', 'site-assurance' ) )
										: ( $cloud_transaction_supported && ! empty( $cloud_handoff['available'] ) ? $cloud_handoff['detail'] : __( 'Cloud test not run yet', 'site-assurance' ) );
									$configuration_issues = array_values(
										array_filter(
											isset( $form['issues'] ) && is_array( $form['issues'] ) ? $form['issues'] : array(),
											'is_array'
										)
									);
									?>
									<details class="siteassure-form-audit-row <?php echo empty( $form['tracked'] ) ? 'is-untracked' : ''; ?>">
										<summary>
											<span class="siteassure-form-audit-row__name">
												<span class="siteassure-form-audit-row__tracked-icon" title="<?php esc_attr_e( 'Selected for monitoring', 'site-assurance' ); ?>"><?php echo wp_kses( $this->icon( 'form', 14 ), SiteAssure_Utils::icon_allowed_html() ); ?></span>
												<span class="siteassure-form-system-row__icon"><?php echo wp_kses( $this->icon( 'form', 19 ), SiteAssure_Utils::icon_allowed_html() ); ?></span>
												<span class="siteassure-form-audit-row__identity"><a class="siteassure-form-audit-row__title-link" href="<?php echo esc_url( $form['edit_url'] ); ?>"><strong><?php echo esc_html( $form['title'] ); ?></strong></a><small><?php echo esc_html( sprintf( /* translators: %1$s: form provider name, %2$s: form ID. */ __( '%1$s · ID %2$s', 'site-assurance' ), $form['provider_name'], $form['id'] ) ); ?></small></span>
											</span>
											<span class="siteassure-form-signal siteassure-form-signal--<?php echo esc_attr( $validation_status ); ?>"><span class="siteassure-badge siteassure-badge--<?php echo esc_attr( $validation_status ); ?>"><?php echo esc_html( $validation_label ); ?></span><small><?php echo esc_html( $validation_detail ); ?></small></span>
											<span class="siteassure-form-signal siteassure-form-signal--<?php echo esc_attr( $notification_status ); ?>"><span class="siteassure-badge siteassure-badge--<?php echo esc_attr( $notification_status ); ?>"><?php echo esc_html( $notification_label ); ?></span><small><?php echo esc_html( $notification_detail ); ?></small></span>
											<span class="siteassure-form-signal siteassure-form-signal--<?php echo esc_attr( $presence_status ); ?>"><span class="siteassure-badge siteassure-badge--<?php echo esc_attr( $presence_status ); ?>"><?php echo esc_html( ! empty( $runtime['presence_failure_kind'] ) && empty( $runtime['presence_cloud_authority'] ) ? __( 'Unverified', 'site-assurance' ) : SiteAssure_Utils::status_label( $presence_status ) ); ?></span><small><?php echo esc_html( ! empty( $runtime['last_presence_check_at'] ) ? SiteAssure_Utils::format_date( $runtime['last_presence_check_at'] ) : $form['placement_label'] ); ?></small></span>
											<span><strong><?php echo esc_html( $last_real_label ); ?></strong><small><?php echo esc_html( ! empty( $runtime['last_submission_at'] ) ? SiteAssure_Utils::format_date( $runtime['last_submission_at'] ) : __( 'Watching future submissions', 'site-assurance' ) ); ?></small></span>
											<span><?php if ( empty( $form['tracked'] ) ) : ?><span class="siteassure-badge siteassure-badge--info"><?php esc_html_e( 'Not monitored', 'site-assurance' ); ?></span><small><?php esc_html_e( 'Inventory only', 'site-assurance' ); ?></small><?php else : ?><span class="siteassure-badge siteassure-badge--<?php echo esc_attr( $overall_status ); ?>"><?php echo esc_html( $overall_label ); ?></span><small><?php echo esc_html( $overall_inactive ? __( 'No submissions within the configured period', 'site-assurance' ) : ( 'pass' === $overall_status ? __( 'No current issues', 'site-assurance' ) : __( 'Open for details', 'site-assurance' ) ) ); ?></small><?php endif; ?></span>
										</summary>
										<div class="siteassure-form-audit-row__details">
											<?php if ( empty( $form['tracked'] ) ) : ?>
												<div class="siteassure-inline-info"><span><?php esc_html_e( 'This form remains in inventory, but automatic checks and findings are disabled.', 'site-assurance' ); ?></span></div>
										<?php else : ?>
											<?php if ( array_key_exists( 'transaction_supported', $form ) && empty( $form['transaction_supported'] ) ) : ?><div class="siteassure-inline-info"><span><strong><?php echo esc_html( $monitoring_scope_label ); ?></strong> <?php echo esc_html( ! empty( $form['transaction_reason'] ) ? $form['transaction_reason'] : __( 'Controlled transaction testing is unavailable for this form configuration.', 'site-assurance' ) ); ?></span></div><?php endif; ?>
											<div class="siteassure-form-config-audit"><h3><?php esc_html_e( 'Configuration audit', 'site-assurance' ); ?></h3><?php if ( ! $configuration_issues ) : ?><div class="siteassure-inline-success"><?php echo wp_kses( $this->icon( 'check', 16 ), SiteAssure_Utils::icon_allowed_html() ); ?><span><?php echo esc_html( sprintf( /* translators: %s: form provider name. */ __( 'No local %s configuration problems were detected.', 'site-assurance' ), $form['provider_name'] ) ); ?></span></div><?php else : ?><?php foreach ( $configuration_issues as $issue ) : ?><div class="siteassure-form-audit-issue"><span class="siteassure-status-dot siteassure-status-dot--<?php echo esc_attr( isset( $issue['severity'] ) ? $issue['severity'] : 'warning' ); ?>"></span><div><strong><?php echo esc_html( isset( $issue['title'] ) ? $issue['title'] : __( 'Configuration review', 'site-assurance' ) ); ?></strong><small><?php echo esc_html( isset( $issue['message'] ) ? $issue['message'] : '' ); ?></small></div></div><?php endforeach; ?><?php endif; ?></div>
											<div class="siteassure-form-runtime-grid">
														<div class="siteassure-form-signal siteassure-form-signal--<?php echo esc_attr( $validation_status ); ?>"><span><?php echo esc_html( $validation_signal_title ); ?></span><strong><?php echo esc_html( $validation_signal_message ); ?></strong><?php if ( $has_validation && ! empty( $runtime['validation_diagnostic_source'] ) ) : ?><small><?php echo esc_html( sprintf( /* translators: %s: diagnostic source label. */ __( 'Diagnostic source: %s', 'site-assurance' ), $runtime['validation_diagnostic_source'] ) ); ?></small><?php elseif ( ! $has_validation && ! empty( $cloud_submission['available'] ) ) : ?><small><?php echo esc_html( $cloud_submission['detail'] ); ?></small><?php endif; ?></div>
															<div class="siteassure-form-signal siteassure-form-signal--<?php echo esc_attr( $notification_status ); ?>"><span><?php esc_html_e( 'Notification handoff', 'site-assurance' ); ?></span><strong><?php echo esc_html( $notification_signal_message ); ?></strong><small><?php echo esc_html( $notification_signal_detail ); ?></small></div>
													<div class="siteassure-form-signal siteassure-form-signal--<?php echo esc_attr( $presence_status ); ?>"><span><?php esc_html_e( 'Frontend presence', 'site-assurance' ); ?></span><strong><?php echo esc_html( isset( $runtime['presence_message'] ) ? $runtime['presence_message'] : __( 'Not checked yet.', 'site-assurance' ) ); ?></strong><?php if ( ! empty( $runtime['presence_url'] ) ) : ?><a href="<?php echo esc_url( $runtime['presence_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open checked page', 'site-assurance' ); ?> <?php echo wp_kses( $this->icon( 'external', 13 ), SiteAssure_Utils::icon_allowed_html() ); ?></a><?php endif; ?></div>
													<div><span><?php esc_html_e( 'Challenge protection', 'site-assurance' ); ?></span><strong><?php echo esc_html( isset( $form['challenge']['label'] ) ? $form['challenge']['label'] : __( 'None detected', 'site-assurance' ) ); ?></strong><small><?php echo esc_html( isset( $runtime['challenge_frontend_message'] ) ? $runtime['challenge_frontend_message'] : ( isset( $form['challenge']['message'] ) ? $form['challenge']['message'] : __( 'Not checked yet.', 'site-assurance' ) ) ); ?></small></div>
													<div><span><?php esc_html_e( 'Last successful real submission', 'site-assurance' ); ?></span><strong><?php echo esc_html( SiteAssure_Utils::format_date( isset( $runtime['last_success_at'] ) ? $runtime['last_success_at'] : '' ) ); ?></strong></div>
													<div><span><?php esc_html_e( 'No-submission monitoring', 'site-assurance' ); ?></span><strong><?php echo esc_html( isset( $form['inactivity']['message'] ) ? $form['inactivity']['message'] : __( 'No-submission alerts are disabled.', 'site-assurance' ) ); ?></strong></div>
													<div><label class="siteassure-form-inactivity-field"><span><?php esc_html_e( 'Form-specific alert', 'site-assurance' ); ?></span><select name="form_inactivity_overrides[<?php echo esc_attr( $form['key'] ); ?>]"><option value="inherit" <?php selected( $inactivity_override, 'inherit' ); ?>><?php echo esc_html( sprintf( /* translators: %s: site-wide inactivity threshold label. */ __( 'Use site default (%s)', 'site-assurance' ), 0 === absint( $settings['form_inactivity_days_global'] ) ? __( 'Disabled', 'site-assurance' ) : sprintf( /* translators: %d: number of days. */ __( '%d days', 'site-assurance' ), absint( $settings['form_inactivity_days_global'] ) ) ) ); ?></option><?php foreach ( array( 0 => __( 'Disabled for this form', 'site-assurance' ), 3 => __( 'After 3 days (busy sites)', 'site-assurance' ), 7 => __( 'After 7 days', 'site-assurance' ), 14 => __( 'After 14 days', 'site-assurance' ), 30 => __( 'After 30 days', 'site-assurance' ) ) as $override_days => $override_label ) : ?><option value="<?php echo esc_attr( $override_days ); ?>" <?php selected( (string) $override_days, $inactivity_override ); ?>><?php echo esc_html( $override_label ); ?></option><?php endforeach; ?></select><small><?php esc_html_e( 'Overrides only the inactivity alert. Other assurance checks remain active.', 'site-assurance' ); ?></small></label></div>
													<div><span><?php esc_html_e( 'Last real mail handoff', 'site-assurance' ); ?></span><strong><?php echo esc_html( SiteAssure_Utils::format_date( isset( $runtime['last_mail_handoff_at'] ) ? $runtime['last_mail_handoff_at'] : '' ) ); ?></strong><small><?php echo esc_html( isset( $runtime['last_real_mail_message'] ) ? $runtime['last_real_mail_message'] : __( 'No WordPress mail outcome linked yet.', 'site-assurance' ) ); ?></small></div>
													<div><span><?php esc_html_e( 'Known placement', 'site-assurance' ); ?></span><strong><?php echo esc_html( $form['placement_label'] ); ?></strong></div>
													<div><span><?php esc_html_e( 'Notification', 'site-assurance' ); ?></span><strong><?php echo esc_html( $form['mail_enabled'] ? __( 'Enabled', 'site-assurance' ) : __( 'Disabled', 'site-assurance' ) ); ?></strong><small title="<?php echo esc_attr( $form['recipient'] ); ?>"><?php echo esc_html( $form['recipient'] ? $form['recipient'] : __( 'No recipient', 'site-assurance' ) ); ?></small></div>
												</div>
	
											<?php endif; ?>
										</div>
									</details>
								<?php endforeach; ?>
							</div>
					<?php endforeach; ?>


					<div class="siteassure-form-picker" data-form-picker data-form-monitor-limit="<?php echo esc_attr( SiteAssure_Utils::FORM_MONITOR_LIMIT ); ?>" hidden aria-hidden="true">
						<div class="siteassure-form-picker__backdrop" data-close-form-picker></div>
						<div class="siteassure-form-picker__dialog" role="dialog" aria-modal="true" aria-labelledby="siteassure-form-picker-title">
							<div class="siteassure-form-picker__header"><div><span class="siteassure-eyebrow"><?php esc_html_e( 'Form inventory', 'site-assurance' ); ?></span><h2 id="siteassure-form-picker-title"><?php esc_html_e( 'Select forms to monitor', 'site-assurance' ); ?></h2><p><?php esc_html_e( 'Choose only the forms that matter to this website. Forms marked visibility and activity only can be monitored, but SiteAssure will not spend a browser session submitting them.', 'site-assurance' ); ?></p></div><button type="button" class="siteassure-form-picker__close" data-close-form-picker aria-label="<?php esc_attr_e( 'Close form list', 'site-assurance' ); ?>">&times;</button></div>
							<div class="siteassure-form-picker__search"><label for="siteassure-form-picker-search"><?php esc_html_e( 'Search forms', 'site-assurance' ); ?></label><input id="siteassure-form-picker-search" type="search" placeholder="<?php esc_attr_e( 'Search by form name, provider, page, or URL', 'site-assurance' ); ?>" data-form-picker-search></div>
							<div class="siteassure-form-picker__list" data-form-picker-list><?php $this->form_discovery_inventory( $groups, $selected_form_keys, $settings ); ?></div>
							<div class="siteassure-form-picker__footer"><span><span data-form-picker-selection-count><?php echo esc_html( sprintf( /* translators: %d: form count. */ _n( '%d form selected', '%d forms selected', count( $selected_form_keys ), 'site-assurance' ), count( $selected_form_keys ) ) ); ?></span><small class="siteassure-form-picker__limit" data-form-monitor-limit-message aria-live="polite"><?php echo esc_html( sprintf( /* translators: %d: maximum tracked forms per website. */ __( 'Maximum %d per website', 'site-assurance' ), SiteAssure_Utils::FORM_MONITOR_LIMIT ) ); ?></small></span><div><button type="button" class="siteassure-text-button" data-close-form-picker><?php esc_html_e( 'Cancel', 'site-assurance' ); ?></button><button type="submit" class="siteassure-button siteassure-button--primary"><?php esc_html_e( 'Save tracked forms', 'site-assurance' ); ?></button></div></div>
						</div>
					</div>

					<div class="siteassure-save-bar siteassure-save-bar--embedded"><div><strong><?php esc_html_e( 'Form assurance settings', 'site-assurance' ); ?></strong><span><?php esc_html_e( 'Save tracked forms, the site default, and any form-specific inactivity overrides.', 'site-assurance' ); ?></span></div><button type="submit" class="siteassure-button siteassure-button--primary"><?php esc_html_e( 'Save form settings', 'site-assurance' ); ?></button></div>
				</form>
			<?php endif; ?>
		</section>

		<section class="siteassure-card siteassure-form-card siteassure-mail-health-card">
			<div class="siteassure-form-card__header"><div class="siteassure-form-icon"><?php echo wp_kses( $this->icon( 'mail', 21 ), SiteAssure_Utils::icon_allowed_html() ); ?></div><div><h2><?php esc_html_e( 'WordPress mail health', 'site-assurance' ); ?></h2><p><?php esc_html_e( 'SiteAssure passively records whether WordPress reports successful or failed mail processing. It stores counters, timestamps, and error text only—not recipients, subjects, or message bodies.', 'site-assurance' ); ?></p></div></div>
			<div class="siteassure-mail-health-grid"><div><span><?php esc_html_e( 'Current status', 'site-assurance' ); ?></span><strong><?php echo esc_html( $mail_value ); ?></strong></div><div><span><?php esc_html_e( 'Last successful handoff', 'site-assurance' ); ?></span><strong><?php echo esc_html( SiteAssure_Utils::format_date( $mail_runtime['last_success_at'] ) ); ?></strong></div><div><span><?php esc_html_e( 'Last recorded failure', 'site-assurance' ); ?></span><strong><?php echo esc_html( SiteAssure_Utils::format_date( $mail_runtime['last_failure_at'] ) ); ?></strong></div><div><span><?php esc_html_e( 'Observed website outcomes', 'site-assurance' ); ?></span><strong><?php echo esc_html( sprintf( /* translators: %1$d: accepted mail handoff count, %2$d: mail failure count. */ __( '%1$d accepted · %2$d failed', 'site-assurance' ), absint( $mail_runtime['success_count'] ), absint( $mail_runtime['failure_count'] ) ) ); ?></strong></div></div>
			<?php if ( ! empty( $mail_runtime['last_error'] ) ) : ?><div class="siteassure-inline-notice siteassure-inline-notice--critical siteassure-mail-health-error"><?php echo wp_kses( $this->icon( 'alert', 17 ), SiteAssure_Utils::icon_allowed_html() ); ?><div><strong><?php esc_html_e( 'Most recent mail error', 'site-assurance' ); ?></strong><p><?php echo esc_html( $mail_runtime['last_error'] ); ?></p><?php if ( $mail_failure_source ) : ?><p><?php echo esc_html( sprintf( /* translators: %s: mail failure source label. */ __( 'Detected during %s.', 'site-assurance' ), $mail_failure_source ) ); ?></p><?php endif; ?><p><?php esc_html_e( 'Local SiteAssure email alerts may not be delivered through the same failing mail path. Alert attempts are limited to prevent repeated failures until mail health recovers.', 'site-assurance' ); ?></p></div></div><?php endif; ?>
			<div class="siteassure-inline-notice<?php echo esc_attr( $email_verification_notice_class ); ?> siteassure-section-card--spaced"><div><strong><?php esc_html_e( 'Cloud email delivery verification', 'site-assurance' ); ?></strong><p><?php echo esc_html( $email_verification['summary'] ); ?></p><?php if ( ! empty( $email_verification['form_testing_blocked'] ) ) : ?><p><?php esc_html_e( 'Controlled form submissions are paused; visibility, uptime, and critical-page monitoring continue.', 'site-assurance' ); ?></p><?php endif; ?></div><?php if ( ! empty( $email_verification['form_testing_blocked'] ) ) : ?><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="siteassure_retry_email_verification"><?php wp_nonce_field( 'siteassure_retry_email_verification' ); ?><button type="submit" class="siteassure-button siteassure-button--secondary" <?php disabled( empty( $email_verification['can_retry'] ) ); ?>><?php esc_html_e( 'Retry email verification', 'site-assurance' ); ?></button></form><?php endif; ?></div>
			<div class="siteassure-mail-test-controls"><div class="siteassure-field"><label for="siteassure-mail-test-recipient"><?php esc_html_e( 'Optional test recipient', 'site-assurance' ); ?></label><input id="siteassure-mail-test-recipient" type="email" value="<?php echo esc_attr( SiteAssure_Utils::get_notification_email() ); ?>"><p><?php esc_html_e( 'Send a real message through the current WordPress mail configuration. Check the inbox to confirm delivery for this individual test.', 'site-assurance' ); ?></p></div><button type="button" class="siteassure-button siteassure-button--secondary" data-siteassure-mail-test><?php echo wp_kses( $this->icon( 'mail', 16 ), SiteAssure_Utils::icon_allowed_html() ); ?><?php esc_html_e( 'Send WordPress mail test', 'site-assurance' ); ?></button></div>
			<div class="siteassure-mail-test-result" hidden data-siteassure-mail-test-result></div>
			<?php if ( $latest_mail_test ) : ?><p class="siteassure-muted siteassure-mail-test-last"><?php echo esc_html( sprintf( /* translators: %1$s: formatted test date and time, %2$s: test outcome message. */ __( 'Last manual test: %1$s — %2$s', 'site-assurance' ), SiteAssure_Utils::format_date( $latest_mail_test['created_at'] ), $latest_mail_test['message'] ) ); ?></p><?php endif; ?>
		</section>

		<?php
		$this->form_tracking_save_overlay();
		$this->form_discovery_popup();
		$this->page_end();
	}

	private function form_discovery_popup() {
		?>
		<div class="siteassure-cloud-connection-overlay siteassure-form-discovery-popup" data-form-discovery-popup hidden aria-hidden="true">
			<div class="siteassure-cloud-connection-dialog" role="dialog" aria-modal="true" aria-labelledby="siteassure-new-form-title" aria-describedby="siteassure-new-form-message" tabindex="-1">
				<button type="button" class="siteassure-form-picker__close" data-dismiss-form-discovery aria-label="<?php esc_attr_e( 'Close', 'site-assurance' ); ?>">&times;</button>
				<div class="siteassure-new-form-icon" aria-hidden="true"><?php echo wp_kses( $this->icon( 'form', 28 ), SiteAssure_Utils::icon_allowed_html() ); ?></div>
				<h2 id="siteassure-new-form-title"><?php esc_html_e( 'Form discovery update', 'site-assurance' ); ?></h2>
				<p id="siteassure-new-form-message"><?php esc_html_e( 'A form or additional public form location was discovered', 'site-assurance' ); ?></p>
				<div class="siteassure-new-form-actions"><button type="button" class="siteassure-button siteassure-button--primary" data-review-discovered-forms><?php esc_html_e( 'Review forms', 'site-assurance' ); ?></button></div>
			</div>
		</div>
		<?php
	}

	/** Saving feedback shared by the picker and the Forms settings button. */
	private function form_tracking_save_overlay() {
		?>
		<div class="siteassure-cloud-connection-overlay" data-siteassure-form-save-overlay hidden aria-hidden="true">
			<div class="siteassure-cloud-connection-dialog" role="dialog" aria-modal="true" aria-labelledby="siteassure-form-save-title" tabindex="-1">
				<div class="siteassure-scan-animation" aria-hidden="true"><span></span><span></span><span></span><div><?php echo wp_kses( $this->icon( 'form', 30 ), SiteAssure_Utils::icon_allowed_html() ); ?></div></div>
				<h2 id="siteassure-form-save-title"><?php esc_html_e( 'Saving form settings…', 'site-assurance' ); ?></h2>
				<p><?php esc_html_e( 'Updating your monitored forms and assurance settings.', 'site-assurance' ); ?></p>
				<div class="siteassure-progress" aria-hidden="true"><span></span></div>
			</div>
		</div>
		<?php
	}

	/** Retry the cloud-owned email-delivery verification. */
	public function retry_email_verification() {
		$this->guard();
		check_admin_referer( 'siteassure_retry_email_verification' );
		$result = $this->cloud->retry_email_delivery_verification();
		if ( is_wp_error( $result ) ) {
			$this->set_settings_notice( 'error', $result->get_error_message() );
		} else {
			$this->set_settings_notice( 'success', __( 'Email delivery verification was requested. SiteAssure will unlock controlled form testing when the message reaches its verification mailbox.', 'site-assurance' ) );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=site-assurance-forms' ) );
		exit;
	}

	/**
	 * WooCommerce page.
	 *
	 * @return void
	 */
	public function render_woocommerce() {
		$this->guard();

		if ( ! SiteAssure_Utils::has_woocommerce_context() ) {
			wp_safe_redirect( admin_url( 'admin.php?page=site-assurance' ) );
			exit;
		}

		$is_active = SiteAssure_Utils::is_woocommerce_active();
		$settings  = SiteAssure_Utils::get_settings();
		$all_gateways = $this->scanner->get_gateway_data();
		$gateways  = array_values( array_filter( $all_gateways, static function ( $gateway ) { return ! empty( $gateway['enabled'] ); } ) );
		$latest   = $this->normalize_latest_scan( $this->logger->get_latest_scan() );
		$checks   = $latest ? array_values( array_filter( $latest['checks'], function( $check ) {
			return 'ecommerce' === $check['category'];
		} ) ) : array();
		$enabled_count = count( $gateways );
		$cloud_connected = $this->cloud->is_connected();
		$cloud_features  = $this->cloud->get_entitlements();
		$cloud_features  = isset( $cloud_features['features'] ) ? $cloud_features['features'] : array();
		$cloud_checkout_included = ! empty( $cloud_features['woocommerce_browser_checks'] );
		$cloud_products = $is_active ? $this->woocommerce_cloud_products() : array();
		$checkout_profiles = $is_active ? SiteAssure_Utils::checkout_profiles( $settings ) : array();
		$currency_adapter = $is_active ? SiteAssure_Utils::checkout_currency_adapter() : array();
		$checkout_currencies = $is_active ? SiteAssure_Utils::checkout_available_currencies() : array();
		$checkout_countries  = array();
		$checkout_states     = array();
		$base_location       = $is_active && function_exists( 'wc_get_base_location' ) ? wc_get_base_location() : array();
		if ( $is_active && WC()->countries ) {
			$checkout_countries = (array) WC()->countries->get_allowed_countries();
			if ( empty( $checkout_countries ) ) {
				$checkout_countries = (array) WC()->countries->get_countries();
			}
			$checkout_states = (array) WC()->countries->get_states();
		}
		$connection = $this->cloud->get_connection();
		$checkout_access_mode   = SiteAssure_Utils::woocommerce_checkout_access_mode();
		$test_user_status       = $this->cloud->get_woocommerce_test_user_status();

		$this->page_start( __( 'WooCommerce', 'site-assurance' ), __( 'Review checkout health and define the payment gateways that must remain available.', 'site-assurance' ), true );
		$this->updated_notice();
		?>
		<div class="siteassure-stat-grid siteassure-stat-grid--compact">
			<?php
			$this->stat_card( __( 'Registered gateways', 'site-assurance' ), count( $all_gateways ), 'neutral', 'card' );
			$this->stat_card( __( 'Enabled gateways', 'site-assurance' ), $enabled_count, 'neutral', 'check' );
			$this->stat_card( __( 'Expected gateways', 'site-assurance' ), count( $settings['expected_gateways'] ), 'neutral', 'shield' );
			$this->stat_card( __( 'WooCommerce version', 'site-assurance' ), $is_active && defined( 'WC_VERSION' ) ? WC_VERSION : __( 'Unavailable', 'site-assurance' ), 'neutral', 'cart' );
			?>
		</div>

		<?php if ( ! $is_active ) : ?>
			<div class="siteassure-inline-notice siteassure-inline-notice--critical siteassure-section-card--spaced"><?php echo wp_kses( $this->icon( 'alert', 18 ), SiteAssure_Utils::icon_allowed_html() ); ?><div><strong><?php esc_html_e( 'WooCommerce is no longer active', 'site-assurance' ); ?></strong><p><?php esc_html_e( 'This site previously established a store baseline. Checkout and payment gateway monitoring remain visible so the outage is not mistaken for a non-store website.', 'site-assurance' ); ?></p></div></div>
		<?php endif; ?>

		<?php if ( $checks ) : ?>
			<section class="siteassure-card siteassure-diagnostic-group siteassure-section-card--spaced">
				<div class="siteassure-section-heading"><div><h2><?php esc_html_e( 'Checkout diagnostics', 'site-assurance' ); ?></h2><p><?php echo esc_html( sprintf( /* translators: %d: check count. */ _n( '%d current check', '%d current checks', count( $checks ), 'site-assurance' ), count( $checks ) ) ); ?></p></div></div>
				<div class="siteassure-diagnostic-list">
					<?php foreach ( $checks as $check ) : ?>
						<details class="siteassure-diagnostic-row" <?php echo 'critical' === $check['status'] ? 'open' : ''; ?>>
							<summary><span class="siteassure-status-icon siteassure-status-icon--<?php echo esc_attr( $check['status'] ); ?>"><?php echo wp_kses( $this->status_icon( $check['status'] ), SiteAssure_Utils::icon_allowed_html() ); ?></span><span class="siteassure-diagnostic-row__main"><strong><?php echo esc_html( $check['title'] ); ?></strong><span><?php echo esc_html( $check['message'] ); ?></span></span><span class="siteassure-badge siteassure-badge--<?php echo esc_attr( $check['status'] ); ?>"><?php echo esc_html( SiteAssure_Utils::status_label( $check['status'] ) ); ?></span><span class="siteassure-chevron"><?php echo wp_kses( $this->icon( 'chevron', 16 ), SiteAssure_Utils::icon_allowed_html() ); ?></span></summary>
							<div class="siteassure-diagnostic-details"><p><?php echo esc_html( $check['message'] ); ?></p><?php $this->render_check_details( $check ); ?></div>
						</details>
					<?php endforeach; ?>
				</div>
			</section>
		<?php endif; ?>

		<?php if ( $is_active && ( 'login_required' === $checkout_access_mode || $test_user_status['has_record'] ) ) : ?>
			<section class="siteassure-card siteassure-form-card siteassure-section-card--spaced">
				<div class="siteassure-form-card__header"><div class="siteassure-form-icon"><?php echo wp_kses( $this->icon( 'profiles', 21 ), SiteAssure_Utils::icon_allowed_html() ); ?></div><div><h2><?php esc_html_e( 'Authenticated checkout test customer', 'site-assurance' ); ?></h2><p><?php esc_html_e( 'Used only when WooCommerce requires visitors to sign in before checkout. The managed account has Customer access, never administrator access, and its password is stored encrypted.', 'site-assurance' ); ?></p></div></div>
				<?php
				$test_user_required = 'login_required' === $checkout_access_mode;
				$test_user_blocked  = $test_user_status['has_record'] && ! $test_user_status['configured'];
				$test_user_notice   = $test_user_blocked ? 'warning' : ( ! $test_user_required ? 'info' : ( $test_user_status['configured'] ? 'pass' : 'warning' ) );
				?>
				<div class="siteassure-inline-notice siteassure-inline-notice--<?php echo esc_attr( $test_user_notice ); ?>">
					<?php echo wp_kses( $this->status_icon( $test_user_notice ), SiteAssure_Utils::icon_allowed_html() ); ?>
					<?php if ( $test_user_blocked ) : ?>
						<div><strong><?php esc_html_e( 'Assurance Test User needs attention', 'site-assurance' ); ?></strong><p><?php esc_html_e( 'The saved account is unavailable for checkout tests. Remove its saved configuration before creating a new test customer.', 'site-assurance' ); ?></p></div>
					<?php else : ?>
						<div><strong><?php echo esc_html( ! $test_user_required ? __( 'Assurance Test User is not required', 'site-assurance' ) : ( $test_user_status['configured'] ? __( 'Assurance Test User configured', 'site-assurance' ) : __( 'Customer login is required for checkout', 'site-assurance' ) ) ); ?></strong><p><?php echo esc_html( ! $test_user_required ? __( 'WooCommerce allows the checkout itself to create an account. The cloud journey remains anonymous and will not use this saved customer.', 'site-assurance' ) : ( $test_user_status['configured'] ? sprintf( /* translators: %s: managed test customer username. */ __( 'Managed username: %s. The password is never displayed in wp-admin.', 'site-assurance' ), $test_user_status['username'] ) : __( 'Create the managed test customer before running the independent checkout journey.', 'site-assurance' ) ) ); ?></p></div>
					<?php endif; ?>
				</div>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="siteassure-inline-action-form">
					<input type="hidden" name="action" value="siteassure_manage_woocommerce_test_user">
					<?php wp_nonce_field( 'siteassure_manage_woocommerce_test_user' ); ?>
					<?php if ( $test_user_status['has_record'] ) : ?>
						<?php if ( $test_user_required && $test_user_status['configured'] && $this->cloud->can_manage_woocommerce_test_user( 'refresh', $test_user_status['user_id'] ) ) : ?><button type="submit" name="test_user_operation" value="refresh" class="siteassure-button siteassure-button--primary"><?php esc_html_e( 'Refresh Cloud Credentials', 'site-assurance' ); ?></button><?php endif; ?>
						<?php if ( $this->cloud->can_manage_woocommerce_test_user( 'remove', $test_user_status['user_id'] ) ) : ?>
							<button type="submit" name="test_user_operation" value="remove" class="siteassure-button siteassure-button--secondary" data-siteassure-remove-test-user data-confirm-message="<?php esc_attr_e( 'Remove the Assurance Test User configuration and revoke its saved checkout credentials?', 'site-assurance' ); ?>"><?php echo esc_html( $test_user_blocked ? __( 'Remove Test User Configuration', 'site-assurance' ) : __( 'Remove Assurance Test User', 'site-assurance' ) ); ?></button>
						<?php endif; ?>
					<?php elseif ( $this->cloud->can_manage_woocommerce_test_user( 'create' ) ) : ?>
						<button type="submit" name="test_user_operation" value="create" class="siteassure-button siteassure-button--primary"><?php esc_html_e( 'Create Assurance Test User', 'site-assurance' ); ?></button>
					<?php else : ?>
						<p><?php esc_html_e( 'Creating the Assurance Test User requires WordPress permission to create users.', 'site-assurance' ); ?></p>
					<?php endif; ?>
				</form>
			</section>
		<?php endif; ?>

		<?php if ( $is_active ) : ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="siteassure-settings-form">
			<input type="hidden" name="action" value="siteassure_save_woocommerce">
			<?php wp_nonce_field( 'siteassure_save_woocommerce' ); ?>
			<section class="siteassure-card siteassure-form-card">
				<div class="siteassure-form-card__header"><div class="siteassure-form-icon"><?php echo wp_kses( $this->icon( 'card', 21 ), SiteAssure_Utils::icon_allowed_html() ); ?></div><div><h2><?php esc_html_e( 'Expected payment gateways', 'site-assurance' ); ?></h2><p><?php esc_html_e( 'Select the enabled gateways that should remain available at checkout. A missing expected gateway is treated as critical.', 'site-assurance' ); ?></p></div></div>
				<?php if ( ! $gateways ) : ?>
					<div class="siteassure-inline-notice siteassure-inline-notice--warning"><?php echo wp_kses( $this->icon( 'warning', 18 ), SiteAssure_Utils::icon_allowed_html() ); ?><div><strong><?php esc_html_e( 'No gateways registered', 'site-assurance' ); ?></strong><p><?php esc_html_e( 'WooCommerce loaded, but no payment gateway classes were registered.', 'site-assurance' ); ?></p></div></div>
				<?php else : ?>
					<div class="siteassure-choice-grid">
						<?php foreach ( $gateways as $gateway ) : ?>
							<label class="siteassure-choice-card"><input type="checkbox" name="expected_gateways[]" value="<?php echo esc_attr( $gateway['id'] ); ?>" <?php checked( in_array( $gateway['id'], $settings['expected_gateways'], true ) ); ?>><span class="siteassure-choice-card__check"><?php echo wp_kses( $this->icon( 'check', 14 ), SiteAssure_Utils::icon_allowed_html() ); ?></span><span class="siteassure-choice-card__body"><strong><?php echo esc_html( $gateway['title'] ?: $gateway['method_title'] ); ?></strong><span><?php echo esc_html( $gateway['id'] ); ?></span></span><span class="siteassure-badge siteassure-badge--pass"><?php esc_html_e( 'Enabled', 'site-assurance' ); ?></span></label>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>

			</section>

			<?php if ( $cloud_connected && $cloud_checkout_included ) : ?>
			<section class="siteassure-card siteassure-form-card siteassure-section-card--spaced">
				<div class="siteassure-form-card__header siteassure-profile-section__header">
					<div class="siteassure-form-icon"><?php echo wp_kses( $this->icon( 'profiles', 21 ), SiteAssure_Utils::icon_allowed_html() ); ?></div>
					<div><h2><?php esc_html_e( 'Profiles', 'site-assurance' ); ?></h2><p><?php echo esc_html( sprintf( /* translators: 1: checkout-profile limit, 2: currency integration label. */ __( 'Configure up to %1$d checkout contexts, including the default profile. Currency adapter: %2$s.', 'site-assurance' ), SiteAssure_Utils::CHECKOUT_PROFILE_LIMIT, ! empty( $currency_adapter['label'] ) ? $currency_adapter['label'] : __( 'WooCommerce default currency', 'site-assurance' ) ) ); ?></p></div>
					<button type="button" class="siteassure-profile-add-button" data-add-checkout-profile aria-label="<?php esc_attr_e( 'Add checkout profile', 'site-assurance' ); ?>" title="<?php esc_attr_e( 'Add checkout profile', 'site-assurance' ); ?>"><?php echo wp_kses( $this->icon( 'plus', 19 ), SiteAssure_Utils::icon_allowed_html() ); ?></button>
				</div>
				<div class="siteassure-checkout-profiles" data-siteassure-checkout-profiles data-checkout-profile-limit="<?php echo esc_attr( SiteAssure_Utils::CHECKOUT_PROFILE_LIMIT ); ?>" data-checkout-states="<?php echo esc_attr( wp_json_encode( $checkout_states ) ); ?>">
					<?php foreach ( $checkout_profiles as $profile_index => $profile ) : ?>
						<?php $this->checkout_profile_row( $profile_index, $profile, $cloud_products, $gateways, $checkout_countries, $checkout_states, $checkout_currencies ); ?>
					<?php endforeach; ?>
				</div>
				<template data-checkout-profile-template><?php $this->checkout_profile_row( '__INDEX__', array( 'id' => '', 'name' => '', 'product_id' => 0, 'currency' => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '', 'billing_country' => isset( $base_location['country'] ) ? $base_location['country'] : '', 'billing_state' => isset( $base_location['state'] ) ? $base_location['state'] : '', 'billing_postcode' => '', 'expected_gateways' => array() ), $cloud_products, $gateways, $checkout_countries, $checkout_states, $checkout_currencies ); ?></template>
			</section>
			<?php endif; ?>

			<section class="siteassure-card siteassure-form-card siteassure-section-card--spaced">
				<div class="siteassure-form-card__header"><div class="siteassure-form-icon"><?php echo wp_kses( $this->icon( 'cloud', 21 ), SiteAssure_Utils::icon_allowed_html() ); ?></div><div><h2><?php esc_html_e( 'Cloud checkout journey', 'site-assurance' ); ?></h2><p><?php esc_html_e( 'Schedule and review the independent checkout journey. The browser stops at checkout and never attempts an order or payment.', 'site-assurance' ); ?></p></div></div>
				<?php if ( ! $cloud_connected ) : ?>
					<div class="siteassure-inline-notice siteassure-inline-notice--warning"><?php echo wp_kses( $this->icon( 'cloud', 18 ), SiteAssure_Utils::icon_allowed_html() ); ?><div><strong><?php esc_html_e( 'Connect SiteAssure Cloud first', 'site-assurance' ); ?></strong><p><?php esc_html_e( 'Checkout journey testing runs from the independent cloud service and requires a connected cloud account.', 'site-assurance' ); ?></p><p><a href="<?php echo esc_url( admin_url( 'admin.php?page=site-assurance-cloud' ) ); ?>"><?php esc_html_e( 'Open Cloud Monitoring', 'site-assurance' ); ?></a></p></div></div>
				<?php elseif ( ! $cloud_checkout_included ) : ?>
					<div class="siteassure-inline-notice siteassure-inline-notice--warning"><?php echo wp_kses( $this->icon( 'lock', 18 ), SiteAssure_Utils::icon_allowed_html() ); ?><div><strong><?php esc_html_e( 'Available with paid cloud plans', 'site-assurance' ); ?></strong><p><?php esc_html_e( 'The current cloud plan does not include WooCommerce browser checks. The local checkout and gateway baseline remains available.', 'site-assurance' ); ?></p></div></div>
				<?php else : ?>
					<div class="siteassure-journey-controls">
						<div class="siteassure-field"><label for="siteassure-cloud-woocommerce-schedule"><?php esc_html_e( 'Scheduled journey', 'site-assurance' ); ?></label><select id="siteassure-cloud-woocommerce-schedule" name="cloud_woocommerce_schedule"><option value="disabled" <?php selected( $settings['cloud_woocommerce_schedule'], 'disabled' ); ?>><?php esc_html_e( 'No recurring schedule', 'site-assurance' ); ?></option><option value="daily" <?php selected( $settings['cloud_woocommerce_schedule'], 'daily' ); ?>><?php esc_html_e( 'Daily', 'site-assurance' ); ?></option><option value="weekly" <?php selected( $settings['cloud_woocommerce_schedule'], 'weekly' ); ?>><?php esc_html_e( 'Weekly', 'site-assurance' ); ?></option></select><p><?php esc_html_e( 'You can run a checkout test manually from the SiteAssure app.', 'site-assurance' ); ?></p></div>
						<label class="siteassure-toggle-row"><span><strong><?php esc_html_e( 'Run after relevant updates', 'site-assurance' ); ?></strong><small><?php esc_html_e( 'Run after WooCommerce, an expected gateway plugin, WordPress core, or the active theme is updated.', 'site-assurance' ); ?></small></span><span class="siteassure-switch"><input type="checkbox" name="cloud_woocommerce_post_update" value="1" <?php checked( ! empty( $settings['cloud_woocommerce_post_update'] ) ); ?>><span></span></span></label>
					</div>
					<?php if ( ! $cloud_products ) : ?><div class="siteassure-inline-notice siteassure-inline-notice--warning"><?php echo wp_kses( $this->icon( 'warning', 18 ), SiteAssure_Utils::icon_allowed_html() ); ?><div><strong><?php esc_html_e( 'No eligible checkout product found', 'site-assurance' ); ?></strong><p><?php esc_html_e( 'Create or publish a purchasable, in-stock simple product or variable-product variation before enabling the cloud checkout journey.', 'site-assurance' ); ?></p></div></div><?php endif; ?>
					<?php if ( ! empty( $connection['woocommerce_status'] ) ) : ?>
						<div class="siteassure-cloud-status-grid siteassure-cloud-status-grid--compact">
							<div><span><?php esc_html_e( 'Latest cloud result', 'site-assurance' ); ?></span><strong><?php echo esc_html( ucfirst( str_replace( '_', ' ', $connection['woocommerce_status'] ) ) ); ?></strong></div>
							<div><span><?php esc_html_e( 'Last checked', 'site-assurance' ); ?></span><strong><?php echo esc_html( ! empty( $connection['woocommerce_last_checked_at'] ) ? SiteAssure_Utils::format_iso_date( $connection['woocommerce_last_checked_at'] ) : __( 'Not checked yet', 'site-assurance' ) ); ?></strong></div>
							<div><span><?php esc_html_e( 'Response time', 'site-assurance' ); ?></span><strong><?php echo ! empty( $connection['woocommerce_response_ms'] ) ? esc_html( absint( $connection['woocommerce_response_ms'] ) . ' ms' ) : esc_html__( 'Not available', 'site-assurance' ); ?></strong></div>
						</div>
					<?php endif; ?>
					<?php if ( ! empty( $connection['woocommerce_last_error'] ) ) : ?>
						<div class="siteassure-inline-notice siteassure-inline-notice--<?php echo 'failed' === $connection['woocommerce_status'] ? 'critical' : 'warning'; ?>"><?php echo wp_kses( $this->icon( 'alert', 18 ), SiteAssure_Utils::icon_allowed_html() ); ?><div><strong><?php esc_html_e( 'Latest cloud checkout issue', 'site-assurance' ); ?></strong><p><?php echo esc_html( $connection['woocommerce_last_error'] ); ?></p></div></div>
					<?php endif; ?>
				<?php endif; ?>
			</section>
			<div class="siteassure-save-bar"><div><strong><?php esc_html_e( 'WooCommerce assurance', 'site-assurance' ); ?></strong><span><?php esc_html_e( 'Save the local gateway baseline and any eligible cloud checkout configuration.', 'site-assurance' ); ?></span></div><button type="submit" class="siteassure-button siteassure-button--primary"><?php esc_html_e( 'Save WooCommerce settings', 'site-assurance' ); ?></button></div>
		</form>
		<?php elseif ( ! empty( $settings['expected_gateways'] ) ) : ?>
			<section class="siteassure-card siteassure-form-card">
				<div class="siteassure-form-card__header"><div class="siteassure-form-icon"><?php echo wp_kses( $this->icon( 'card', 21 ), SiteAssure_Utils::icon_allowed_html() ); ?></div><div><h2><?php esc_html_e( 'Expected payment gateways', 'site-assurance' ); ?></h2><p><?php esc_html_e( 'These saved gateway expectations remain part of the store baseline, but cannot be checked until WooCommerce loads again.', 'site-assurance' ); ?></p></div></div>
				<div class="siteassure-mini-table">
					<?php foreach ( $settings['expected_gateways'] as $gateway_id ) : ?><div><span><strong><?php echo esc_html( $gateway_id ); ?></strong><small><?php esc_html_e( 'Expected gateway', 'site-assurance' ); ?></small></span><span class="siteassure-badge siteassure-badge--critical"><?php esc_html_e( 'Unavailable', 'site-assurance' ); ?></span></div><?php endforeach; ?>
				</div>
			</section>
		<?php endif; ?>
		<?php
		$this->page_end();
	}

	/** Render one cloud checkout profile. */
	private function checkout_profile_row( $index, $profile, $products, $gateways, $countries, $states, $currencies, $onboarding = false ) {
		$name              = 'cloud_woocommerce_profiles[' . $index . ']';
		$selected_gateways = isset( $profile['expected_gateways'] ) ? (array) $profile['expected_gateways'] : array();
		$is_default        = isset( $profile['id'] ) && 'default' === $profile['id'];
		$dialog_id         = 'siteassure-checkout-profile-dialog-' . sanitize_html_class( (string) $index );
		$dialog_title_id   = 'siteassure-checkout-profile-title-' . sanitize_html_class( (string) $index );
		$selected_currency = isset( $profile['currency'] ) ? strtoupper( (string) $profile['currency'] ) : '';
		$selected_country  = isset( $profile['billing_country'] ) ? strtoupper( (string) $profile['billing_country'] ) : '';
		$selected_state    = isset( $profile['billing_state'] ) ? (string) $profile['billing_state'] : '';
		$state_options     = $selected_country && isset( $states[ $selected_country ] ) && is_array( $states[ $selected_country ] ) ? $states[ $selected_country ] : array();
		$summary_parts     = array_filter( array(
			$selected_currency,
			$selected_country,
		) );
		$selected_product_label = __( 'Automatic product selection', 'site-assurance' );
		foreach ( $products as $product ) {
			if ( absint( isset( $profile['product_id'] ) ? $profile['product_id'] : 0 ) === absint( $product['id'] ) ) {
				$selected_product_label = $product['name'];
				break;
			}
		}
		$location_parts = array();
		if ( $selected_country ) {
			$location_parts[] = isset( $countries[ $selected_country ] ) ? $countries[ $selected_country ] : $selected_country;
		}
		if ( $selected_state ) {
			$location_parts[] = isset( $state_options[ $selected_state ] ) ? $state_options[ $selected_state ] : $selected_state;
		}
		$selected_gateway_labels = array();
		foreach ( $gateways as $gateway ) {
			if ( in_array( $gateway['id'], $selected_gateways, true ) ) {
				$selected_gateway_labels[] = $gateway['title'] ? $gateway['title'] : ( $gateway['method_title'] ? $gateway['method_title'] : $gateway['id'] );
			}
		}
		?>
		<section class="siteassure-checkout-profile<?php echo $onboarding ? ' siteassure-checkout-profile--onboarding' : ''; ?>" data-checkout-profile<?php echo $is_default ? ' data-default-profile' : ''; ?>>
			<input type="hidden" name="<?php echo esc_attr( $name ); ?>[id]" value="<?php echo esc_attr( isset( $profile['id'] ) ? $profile['id'] : '' ); ?>">
			<div class="siteassure-checkout-profile__card">
				<button type="button" class="siteassure-checkout-profile__name" data-edit-checkout-profile aria-controls="<?php echo esc_attr( $dialog_id ); ?>">
					<strong><?php echo esc_html( ! empty( $profile['name'] ) ? $profile['name'] : __( 'New checkout profile', 'site-assurance' ) ); ?></strong>
					<small><?php echo esc_html( $summary_parts ? implode( ' · ', $summary_parts ) : __( 'Configure checkout context', 'site-assurance' ) ); ?></small>
				</button>
				<?php if ( $is_default ) : ?><span class="siteassure-badge siteassure-badge--neutral"><?php esc_html_e( 'Default', 'site-assurance' ); ?></span><?php endif; ?>
				<div class="siteassure-checkout-profile__actions">
					<?php if ( $onboarding ) : ?>
						<button type="button" class="siteassure-button siteassure-button--secondary" data-edit-checkout-profile aria-controls="<?php echo esc_attr( $dialog_id ); ?>"><?php esc_html_e( 'Review profile', 'site-assurance' ); ?></button>
					<?php else : ?>
						<button type="button" class="siteassure-profile-icon-button" data-edit-checkout-profile aria-controls="<?php echo esc_attr( $dialog_id ); ?>" aria-label="<?php esc_attr_e( 'Edit checkout profile', 'site-assurance' ); ?>" title="<?php esc_attr_e( 'Edit checkout profile', 'site-assurance' ); ?>"><?php echo wp_kses( $this->icon( 'edit', 17 ), SiteAssure_Utils::icon_allowed_html() ); ?></button>
						<?php if ( ! $is_default ) : ?><button type="button" class="siteassure-profile-icon-button siteassure-profile-icon-button--delete" data-remove-checkout-profile aria-label="<?php esc_attr_e( 'Delete checkout profile', 'site-assurance' ); ?>" title="<?php esc_attr_e( 'Delete checkout profile', 'site-assurance' ); ?>"><?php echo wp_kses( $this->icon( 'trash', 17 ), SiteAssure_Utils::icon_allowed_html() ); ?></button><?php endif; ?>
					<?php endif; ?>
				</div>
			</div>
			<?php if ( $onboarding ) : ?>
				<div class="siteassure-onboarding-profile-summary">
					<div><span><?php esc_html_e( 'Product selection', 'site-assurance' ); ?></span><strong data-checkout-summary-product><?php echo esc_html( $selected_product_label ); ?></strong></div>
					<div><span><?php esc_html_e( 'Currency', 'site-assurance' ); ?></span><strong data-checkout-summary-currency><?php echo esc_html( $selected_currency ? $selected_currency : __( 'Not selected', 'site-assurance' ) ); ?></strong></div>
					<div><span><?php esc_html_e( 'Customer location', 'site-assurance' ); ?></span><strong data-checkout-summary-location><?php echo esc_html( $location_parts ? implode( ', ', $location_parts ) : __( 'Not selected', 'site-assurance' ) ); ?></strong></div>
					<div><span><?php esc_html_e( 'Expected gateways', 'site-assurance' ); ?></span><strong data-checkout-summary-gateways><?php echo esc_html( $selected_gateway_labels ? implode( ', ', $selected_gateway_labels ) : __( 'None selected', 'site-assurance' ) ); ?></strong></div>
				</div>
			<?php endif; ?>
			<dialog id="<?php echo esc_attr( $dialog_id ); ?>" class="siteassure-profile-dialog" aria-labelledby="<?php echo esc_attr( $dialog_title_id ); ?>">
				<div class="siteassure-profile-dialog__header"><div><h3 id="<?php echo esc_attr( $dialog_title_id ); ?>"><?php echo esc_html( ! empty( $profile['name'] ) ? $profile['name'] : __( 'New checkout profile', 'site-assurance' ) ); ?></h3><p><?php esc_html_e( 'Set the product-selection mode, currency, customer location, and gateways for this journey.', 'site-assurance' ); ?></p></div><button type="button" class="siteassure-profile-dialog__close" data-close-checkout-profile aria-label="<?php esc_attr_e( 'Close profile editor', 'site-assurance' ); ?>"><?php echo wp_kses( $this->icon( 'close', 18 ), SiteAssure_Utils::icon_allowed_html() ); ?></button></div>
				<div class="siteassure-profile-dialog__body">
					<div class="siteassure-settings-grid siteassure-checkout-profile__grid">
						<div class="siteassure-field"><label><?php esc_html_e( 'Profile name', 'site-assurance' ); ?></label><input type="text" name="<?php echo esc_attr( $name ); ?>[name]" value="<?php echo esc_attr( isset( $profile['name'] ) ? $profile['name'] : '' ); ?>" placeholder="<?php esc_attr_e( 'Canada — CAD', 'site-assurance' ); ?>"></div>
						<div class="siteassure-field"><label><?php esc_html_e( 'Product selection', 'site-assurance' ); ?></label><select name="<?php echo esc_attr( $name ); ?>[product_id]" data-checkout-product><option value="0"><?php esc_html_e( 'Automatic product selection (recommended)', 'site-assurance' ); ?></option><?php foreach ( $products as $product ) : ?><option value="<?php echo esc_attr( $product['id'] ); ?>" <?php selected( absint( isset( $profile['product_id'] ) ? $profile['product_id'] : 0 ), $product['id'] ); ?>><?php echo esc_html( $product['name'] ); ?></option><?php endforeach; ?></select><p><?php esc_html_e( 'Automatic mode reuses the last successful candidate, then tries other eligible products or variations if it becomes unavailable.', 'site-assurance' ); ?></p></div>
						<div class="siteassure-field"><label><?php esc_html_e( 'Currency', 'site-assurance' ); ?></label><select name="<?php echo esc_attr( $name ); ?>[currency]"><?php foreach ( $currencies as $currency_code => $currency_label ) : ?><option value="<?php echo esc_attr( $currency_code ); ?>" <?php selected( $selected_currency, $currency_code ); ?>><?php echo esc_html( $currency_label ); ?></option><?php endforeach; ?></select></div>
						<div class="siteassure-field"><label><?php esc_html_e( 'Billing / shipping country', 'site-assurance' ); ?></label><select name="<?php echo esc_attr( $name ); ?>[billing_country]" data-checkout-country><option value=""><?php esc_html_e( 'Select a country', 'site-assurance' ); ?></option><?php foreach ( $countries as $country_code => $country_label ) : ?><option value="<?php echo esc_attr( $country_code ); ?>" <?php selected( $selected_country, $country_code ); ?>><?php echo esc_html( $country_label ); ?></option><?php endforeach; ?></select></div>
						<div class="siteassure-field"><label><?php esc_html_e( 'Province / state', 'site-assurance' ); ?></label><select name="<?php echo esc_attr( $name ); ?>[billing_state]" data-checkout-state-select<?php echo $state_options ? '' : ' hidden disabled'; ?>><option value=""><?php esc_html_e( 'Select a province / state', 'site-assurance' ); ?></option><?php foreach ( $state_options as $state_code => $state_label ) : ?><option value="<?php echo esc_attr( $state_code ); ?>" <?php selected( $selected_state, $state_code ); ?>><?php echo esc_html( $state_label ); ?></option><?php endforeach; ?></select><input type="text" name="<?php echo esc_attr( $name ); ?>[billing_state]" value="<?php echo esc_attr( $selected_state ); ?>" data-checkout-state-input placeholder="<?php esc_attr_e( 'Province / state', 'site-assurance' ); ?>"<?php echo $state_options ? ' hidden disabled' : ''; ?>></div>
						<div class="siteassure-field"><label><?php esc_html_e( 'Postal / ZIP code', 'site-assurance' ); ?></label><input type="text" name="<?php echo esc_attr( $name ); ?>[billing_postcode]" value="<?php echo esc_attr( isset( $profile['billing_postcode'] ) ? $profile['billing_postcode'] : '' ); ?>" placeholder="M5V 2T6"></div>
					</div>
					<div class="siteassure-field siteassure-checkout-profile__gateway-field"><label><?php esc_html_e( 'Expected gateways for this profile', 'site-assurance' ); ?></label><div class="siteassure-checkout-profile__gateways"><?php foreach ( $gateways as $gateway ) : ?><label class="siteassure-choice-card"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[expected_gateways][]" value="<?php echo esc_attr( $gateway['id'] ); ?>" <?php checked( in_array( $gateway['id'], $selected_gateways, true ) ); ?>><span class="siteassure-choice-card__check"><?php echo wp_kses( $this->icon( 'check', 14 ), SiteAssure_Utils::icon_allowed_html() ); ?></span><span class="siteassure-choice-card__body"><strong><?php echo esc_html( $gateway['title'] ? $gateway['title'] : ( $gateway['method_title'] ? $gateway['method_title'] : $gateway['id'] ) ); ?></strong><span><?php echo esc_html( $gateway['id'] ); ?></span></span></label><?php endforeach; ?></div></div>
				</div>
				<div class="siteassure-profile-dialog__footer"><button type="button" class="siteassure-button siteassure-button--primary" data-close-checkout-profile><?php esc_html_e( 'Done', 'site-assurance' ); ?></button></div>
			</dialog>
		</section>
		<?php
	}


	/** Return eligible simple and variable parents for the optional product override. */
	private function woocommerce_cloud_products() {
		if ( ! function_exists( 'wc_get_products' ) ) {
			return array();
		}
		$products = wc_get_products( array(
			'status'  => 'publish',
			'type'    => array( 'simple', 'variable' ),
			'limit'   => 100,
			'orderby' => 'name',
			'order'   => 'ASC',
			'return'  => 'objects',
		) );
		$out = array();
		foreach ( $products as $product ) {
			if ( ! is_object( $product ) || empty( SiteAssure_Utils::woocommerce_checkout_candidates( $product->get_id(), 1 ) ) ) {
				continue;
			}
			$out[] = array(
				'id'   => $product->get_id(),
				'name' => sprintf( '%1$s (%2$s)', $product->get_name(), $product->is_type( 'variable' ) ? __( 'Variable', 'site-assurance' ) : __( 'Simple', 'site-assurance' ) ),
			);
		}
		return $out;
	}

	/**
	 * Monitoring page.
	 *
	 * @return void
	 */
	public function render_monitoring() {
		$this->guard();
		$settings      = SiteAssure_Utils::get_settings();
		$plugins       = array_values( array_filter( $this->capabilities->get_plugin_inventory(), static function ( $plugin ) { return ! empty( $plugin['active'] ); } ) );
		$plugin_groups = $this->capabilities->get_grouped_plugin_inventory( $plugins );
		$page_choices  = $this->onboarding_page_choices();
		$selected_page_urls = array();
		foreach ( (array) $settings['critical_pages'] as $selected_page ) {
			if ( ! empty( $selected_page['url'] ) ) {
				$selected_page_urls[ strtolower( untrailingslashit( $selected_page['url'] ) ) ] = true;
			}
		}

		$this->page_start( __( 'Monitoring', 'site-assurance' ), __( 'Protect critical pages and the plugins that support important website functionality. Related plugin families are grouped automatically.', 'site-assurance' ) );
		$this->updated_notice();
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="siteassure-settings-form">
			<input type="hidden" name="action" value="siteassure_save_monitoring">
			<?php wp_nonce_field( 'siteassure_save_monitoring' ); ?>

			<section class="siteassure-card siteassure-form-card">
				<div class="siteassure-form-card__header">
					<div class="siteassure-form-icon"><?php echo wp_kses( $this->icon( 'pages', 21 ), SiteAssure_Utils::icon_allowed_html() ); ?></div>
					<div><h2><?php esc_html_e( 'Critical pages', 'site-assurance' ); ?></h2><p><?php echo esc_html( $this->cloud->is_reporting_active() ? __( 'WordPress publication state is checked locally, while the connected cloud service checks public responses, rendered word count, unexpected content loss, and visible builder code.', 'site-assurance' ) : __( 'These pages are checked during every local scan for response errors, deleted content, unexpectedly thin content, and visible builder code. Search-indexing directives are shown for context but do not create assurance alerts.', 'site-assurance' ) ); ?></p></div>
				</div>
				<div class="siteassure-repeater" data-siteassure-pages>
					<div class="siteassure-repeater__labels"><span><?php esc_html_e( 'Label', 'site-assurance' ); ?></span><span><?php esc_html_e( 'URL', 'site-assurance' ); ?></span><span></span></div>
					<?php foreach ( $settings['critical_pages'] as $index => $page ) : ?>
						<?php $this->page_repeater_row( $index, $page ); ?>
					<?php endforeach; ?>
				</div>
				<div class="siteassure-form-actions siteassure-form-actions--split">
					<button type="button" class="siteassure-button siteassure-button--secondary" data-add-page><?php echo wp_kses( $this->icon( 'plus', 16 ), SiteAssure_Utils::icon_allowed_html() ); ?><?php esc_html_e( 'Add page', 'site-assurance' ); ?></button>
					<?php if ( SiteAssure_Utils::is_woocommerce_active() ) : ?><button type="button" class="siteassure-text-button" data-add-suggested-pages><?php esc_html_e( 'Add suggested store pages', 'site-assurance' ); ?></button><?php endif; ?>
				</div>
			</section>

			<div class="siteassure-form-picker siteassure-page-picker" data-page-picker hidden aria-hidden="true">
				<div class="siteassure-form-picker__backdrop" data-close-page-picker></div>
				<div class="siteassure-form-picker__dialog" role="dialog" aria-modal="true" aria-labelledby="siteassure-page-picker-title">
					<div class="siteassure-form-picker__header"><div><span class="siteassure-eyebrow"><?php esc_html_e( 'Published content', 'site-assurance' ); ?></span><h2 id="siteassure-page-picker-title"><?php esc_html_e( 'Add a critical page', 'site-assurance' ); ?></h2><p><?php esc_html_e( 'Search published pages and public content, then select one or more URLs to monitor. WooCommerce checkout remains searchable but is not recommended because an empty cart normally redirects away from it.', 'site-assurance' ); ?></p></div><button type="button" class="siteassure-form-picker__close" data-close-page-picker aria-label="<?php esc_attr_e( 'Close page search', 'site-assurance' ); ?>">&times;</button></div>
					<div class="siteassure-form-picker__search"><label for="siteassure-page-picker-search"><?php esc_html_e( 'Search pages', 'site-assurance' ); ?></label><input id="siteassure-page-picker-search" type="search" placeholder="<?php esc_attr_e( 'Search by title or slug', 'site-assurance' ); ?>" data-page-picker-search autocomplete="off"><small data-page-picker-status><?php esc_html_e( 'Recommended and commonly used public content is shown first.', 'site-assurance' ); ?></small></div>
					<div class="siteassure-form-picker__list"><div class="siteassure-form-picker__choices siteassure-page-picker__choices" data-page-picker-list>
						<?php foreach ( $page_choices as $choice ) : ?>
							<?php $page_key = strtolower( untrailingslashit( $choice['url'] ) ); $already_monitored = isset( $selected_page_urls[ $page_key ] ); ?>
							<label class="siteassure-choice-card siteassure-form-picker__choice" data-page-picker-item data-page-url="<?php echo esc_attr( $page_key ); ?>" data-page-value="<?php echo esc_attr( $choice['url'] ); ?>" data-page-label="<?php echo esc_attr( $choice['label'] ); ?>" data-page-post-id="<?php echo esc_attr( $choice['post_id'] ); ?>" data-search-text="<?php echo esc_attr( strtolower( $choice['label'] . ' ' . $choice['url'] . ' ' . $choice['type_label'] ) ); ?>"><input type="checkbox" data-page-picker-checkbox <?php checked( $already_monitored ); ?> <?php disabled( $already_monitored ); ?>><span class="siteassure-choice-card__check"><?php echo wp_kses( $this->icon( 'check', 14 ), SiteAssure_Utils::icon_allowed_html() ); ?></span><span class="siteassure-choice-card__body"><strong><?php echo esc_html( $choice['label'] ); ?><?php if ( ! empty( $choice['type_label'] ) ) : ?> <small><?php echo esc_html( $choice['type_label'] ); ?></small><?php endif; ?><?php if ( ! empty( $choice['recommended'] ) ) : ?> <small><?php esc_html_e( 'Recommended', 'site-assurance' ); ?></small><?php endif; ?></strong><span><?php echo esc_html( $choice['url'] ); ?></span></span><span class="siteassure-badge siteassure-badge--pass" <?php echo $already_monitored ? '' : 'hidden'; ?>><?php esc_html_e( 'Monitored', 'site-assurance' ); ?></span></label>
						<?php endforeach; ?>
					</div><p class="siteassure-form-picker__empty" data-page-picker-empty hidden><?php esc_html_e( 'No published content matches this search.', 'site-assurance' ); ?></p></div>
					<div class="siteassure-form-picker__footer"><span data-page-picker-selection-count><?php esc_html_e( 'No new pages selected', 'site-assurance' ); ?></span><div><button type="button" class="siteassure-text-button" data-add-custom-page><?php esc_html_e( 'Use a custom URL', 'site-assurance' ); ?></button><button type="button" class="siteassure-text-button" data-close-page-picker><?php esc_html_e( 'Cancel', 'site-assurance' ); ?></button><button type="button" class="siteassure-button siteassure-button--primary" data-confirm-page-picker disabled><?php esc_html_e( 'Add selected pages', 'site-assurance' ); ?></button></div></div>
				</div>
			</div>


			<section class="siteassure-card siteassure-form-card">
				<div class="siteassure-form-card__header">
					<div class="siteassure-form-icon"><?php echo wp_kses( $this->icon( 'shield', 21 ), SiteAssure_Utils::icon_allowed_html() ); ?></div>
					<div><h2><?php esc_html_e( 'Protected functionality', 'site-assurance' ); ?></h2><p><?php esc_html_e( 'Select plugins whose failure could interrupt leads, bookings, events, purchases, page layouts, customer access, email, or other important website functions.', 'site-assurance' ); ?></p></div>
				</div>

				<div class="siteassure-inline-notice siteassure-inline-notice--info">
					<?php echo wp_kses( $this->icon( 'info', 18 ), SiteAssure_Utils::icon_allowed_html() ); ?>
					<div><strong><?php esc_html_e( 'Related plugins are protected together', 'site-assurance' ); ?></strong><p><?php esc_html_e( 'Selecting any plugin in a recognized family automatically protects the other installed components in that family. Form providers are protected while their forms are selected for monitoring. Providers with no monitored forms are optional. Page builders, anti-spam integrations, email transports, and WooCommerce retain their automatic protection.', 'site-assurance' ); ?></p></div>
				</div>

				<div class="siteassure-protection-groups">
					<?php foreach ( $plugin_groups as $group ) : ?>
						<?php
						$group_protected = (bool) array_filter( $group['plugins'], static function( $plugin ) { return ! empty( $plugin['protected'] ); } );
						$group_required = (bool) array_filter( $group['plugins'], static function( $plugin ) { return ! empty( $plugin['auto_protected'] ); } );
						$group_value     = ! empty( $group['plugins'][0]['file'] ) ? $group['plugins'][0]['file'] : '';
						?>
						<div class="siteassure-protection-group">
							<div class="siteassure-protection-group__header">
								<div><strong><?php echo esc_html( $group['name'] ); ?></strong><small><?php echo esc_html( $this->capability_category_label( $group['category'] ) ); ?></small></div>
								<?php if ( $group['automatic'] ) : ?>
									<label class="siteassure-toggle-row siteassure-toggle-row--compact"><span><strong><?php esc_html_e( 'Protect this functionality', 'site-assurance' ); ?></strong><small><?php echo $group_required ? esc_html__( 'Required by monitored forms or other protected website functionality.', 'site-assurance' ) : esc_html__( 'All active related components will be monitored.', 'site-assurance' ); ?></small></span><input type="checkbox" name="protected_plugins[]" value="<?php echo esc_attr( $group_value ); ?>" <?php checked( $group_protected ); ?> <?php disabled( $group_required ); ?>><span class="siteassure-toggle"></span></label>
								<?php endif; ?>
							</div>
							<div class="siteassure-choice-grid siteassure-choice-grid--plugins">
								<?php foreach ( $group['plugins'] as $plugin ) : ?>
									<?php if ( $group['automatic'] ) : ?>
										<div class="siteassure-choice-card siteassure-choice-card--display">
											<span class="siteassure-choice-card__body"><strong><?php echo esc_html( $plugin['name'] ); ?></strong><span><?php echo esc_html( $plugin['version'] ? sprintf( /* translators: %s: software version. */ __( 'Version %s', 'site-assurance' ), $plugin['version'] ) : __( 'Version not reported', 'site-assurance' ) ); ?></span></span>
											<span class="siteassure-badge siteassure-badge--<?php echo $plugin['active'] ? 'pass' : 'critical'; ?>"><?php echo $plugin['active'] ? esc_html__( 'Active', 'site-assurance' ) : esc_html__( 'Inactive', 'site-assurance' ); ?></span>
										</div>
									<?php else : ?>
										<?php if ( ! empty( $plugin['auto_protected'] ) ) : ?>
											<label class="siteassure-choice-card siteassure-choice-card--automatic">
												<input type="hidden" name="protected_plugins[]" value="<?php echo esc_attr( $plugin['file'] ); ?>">
												<input type="checkbox" checked disabled aria-label="<?php esc_attr_e( 'Protected automatically', 'site-assurance' ); ?>">
												<span class="siteassure-choice-card__check"><?php echo wp_kses( $this->icon( 'check', 14 ), SiteAssure_Utils::icon_allowed_html() ); ?></span>
												<span class="siteassure-choice-card__body"><strong><?php echo esc_html( $plugin['name'] ); ?></strong><span><?php echo esc_html( $plugin['version'] ? sprintf( /* translators: %s: software version. */ __( 'Version %s', 'site-assurance' ), $plugin['version'] ) : __( 'Version not reported', 'site-assurance' ) ); ?></span></span>
												<span class="siteassure-choice-card__badges"><span class="siteassure-badge siteassure-badge--automatic"><?php echo ! empty( $plugin['monitored_form_count'] ) ? esc_html__( 'Required by monitored forms', 'site-assurance' ) : esc_html__( 'Protected automatically', 'site-assurance' ); ?></span><span class="siteassure-badge siteassure-badge--<?php echo $plugin['active'] ? 'pass' : 'critical'; ?>"><?php echo $plugin['active'] ? esc_html__( 'Active', 'site-assurance' ) : esc_html__( 'Inactive', 'site-assurance' ); ?></span></span>
											</label>
										<?php else : ?>
											<label class="siteassure-choice-card">
												<input type="checkbox" name="protected_plugins[]" value="<?php echo esc_attr( $plugin['file'] ); ?>" <?php checked( $plugin['protected'] ); ?>>
												<span class="siteassure-choice-card__check"><?php echo wp_kses( $this->icon( 'check', 14 ), SiteAssure_Utils::icon_allowed_html() ); ?></span>
												<span class="siteassure-choice-card__body"><strong><?php echo esc_html( $plugin['name'] ); ?></strong><span><?php echo esc_html( $plugin['version'] ? sprintf( /* translators: %s: software version. */ __( 'Version %s', 'site-assurance' ), $plugin['version'] ) : __( 'Version not reported', 'site-assurance' ) ); ?></span></span>
												<span class="siteassure-badge siteassure-badge--<?php echo $plugin['active'] ? 'pass' : 'critical'; ?>"><?php echo $plugin['active'] ? esc_html__( 'Active', 'site-assurance' ) : esc_html__( 'Inactive', 'site-assurance' ); ?></span>
											</label>
										<?php endif; ?>
									<?php endif; ?>
								<?php endforeach; ?>
							</div>
						</div>
					<?php endforeach; ?>
				</div>
			</section>

			<div class="siteassure-save-bar"><div><strong><?php esc_html_e( 'Local protection baseline', 'site-assurance' ); ?></strong><span><?php esc_html_e( 'Protected components are checked on ordinary requests, during daily scans, and shortly after WordPress update operations.', 'site-assurance' ); ?></span></div><button type="submit" class="siteassure-button siteassure-button--primary"><?php esc_html_e( 'Save monitoring', 'site-assurance' ); ?></button></div>
		</form>
		<?php
		$this->page_end();
	}


	/**
	 * Return a readable business-function category.
	 *
	 * @param string $category Category key.
	 * @return string
	 */
	private function capability_category_label( $category ) {
		$labels = array(
			'booking'    => __( 'Online booking', 'site-assurance' ),
			'leads'      => __( 'Lead generation', 'site-assurance' ),
			'membership' => __( 'Membership', 'site-assurance' ),
			'donations'  => __( 'Donations', 'site-assurance' ),
			'learning'   => __( 'Learning system', 'site-assurance' ),
			'forms'        => __( 'Forms', 'site-assurance' ),
			'antispam'     => __( 'Form anti-spam', 'site-assurance' ),
			'email'        => __( 'Transactional email', 'site-assurance' ),
			'events'       => __( 'Events and calendars', 'site-assurance' ),
			'tickets'      => __( 'Tickets and registration', 'site-assurance' ),
			'page_builder' => __( 'Page builder', 'site-assurance' ),
			'other'        => __( 'Other plugins', 'site-assurance' ),
		);
		return isset( $labels[ $category ] ) ? $labels[ $category ] : $labels['other'];
	}

	/**
	 * Find an installed plugin row by basename.
	 *
	 * @param array  $plugins Plugin inventory.
	 * @param string $file Plugin basename.
	 * @return array|null
	 */
	private function find_plugin_inventory_row( $plugins, $file ) {
		foreach ( $plugins as $plugin ) {
			if ( isset( $plugin['file'] ) && $plugin['file'] === $file ) {
				return $plugin;
			}
		}
		return null;
	}

	/**
	 * Activity page.
	 *
	 * @return void
	 */
	public function render_activity() {
		$this->guard();
		$severity = isset( $_GET['severity'] ) && is_scalar( $_GET['severity'] ) ? sanitize_key( wp_unslash( $_GET['severity'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$events   = $this->logger->get_events( 150, $severity );

		$this->page_start( __( 'Activity', 'site-assurance' ), __( 'A curated audit trail of site-critical updates, settings changes, user access changes, scan issues, recoveries, and captured fatal errors.', 'site-assurance' ) );
		if ( isset( $_GET['activity_cleared'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			?>
			<div class="siteassure-toast siteassure-toast--success"><?php echo wp_kses( $this->icon( 'check', 17 ), SiteAssure_Utils::icon_allowed_html() ); ?><span><?php esc_html_e( 'Activity log cleared. Scan history was preserved.', 'site-assurance' ); ?></span></div>
			<?php
		endif;
		?>
		<section class="siteassure-card siteassure-section-card">
			<div class="siteassure-filter-bar">
				<div class="siteassure-filter-tabs">
					<?php foreach ( array( '' => __( 'All', 'site-assurance' ), 'critical' => __( 'Critical', 'site-assurance' ), 'warning' => __( 'Warnings', 'site-assurance' ), 'pass' => __( 'Resolved', 'site-assurance' ), 'info' => __( 'Information', 'site-assurance' ) ) as $key => $label ) : ?>
						<a class="<?php echo $severity === $key ? 'is-active' : ''; ?>" href="<?php echo esc_url( add_query_arg( array( 'page' => 'site-assurance-activity', 'severity' => $key ), admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html( $label ); ?></a>
					<?php endforeach; ?>
				</div>
				<div class="siteassure-filter-bar__actions">
					<span><?php echo esc_html( sprintf( /* translators: %d: activity event count. */ _n( '%d event shown', '%d events shown', count( $events ), 'site-assurance' ), count( $events ) ) ); ?></span>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return window.confirm('<?php echo esc_js( __( 'Clear the entire local Activity log? Scan history will be preserved.', 'site-assurance' ) ); ?>');">
						<input type="hidden" name="action" value="siteassure_clear_activity">
						<?php wp_nonce_field( 'siteassure_clear_activity' ); ?>
						<button type="submit" class="siteassure-text-button siteassure-text-button--danger" <?php disabled( empty( $events ) && '' === $severity ); ?>><?php echo wp_kses( $this->icon( 'trash', 15 ), SiteAssure_Utils::icon_allowed_html() ); ?><?php esc_html_e( 'Clear activity log', 'site-assurance' ); ?></button>
					</form>
				</div>
			</div>
			<?php if ( ! $events ) : ?>
				<?php $this->empty_state( 'activity', __( 'No matching activity', 'site-assurance' ), __( 'Events matching this filter will appear here.', 'site-assurance' ) ); ?>
			<?php else : ?>
				<div class="siteassure-activity-table">
					<div class="siteassure-activity-table__head"><span><?php esc_html_e( 'Status', 'site-assurance' ); ?></span><span><?php esc_html_e( 'Area', 'site-assurance' ); ?></span><span><?php esc_html_e( 'Event', 'site-assurance' ); ?></span><span><?php esc_html_e( 'Performed by', 'site-assurance' ); ?></span><span><?php esc_html_e( 'When', 'site-assurance' ); ?></span></div>
					<?php foreach ( $events as $event ) : ?>
						<?php $actor_initial = strtoupper( substr( wp_strip_all_tags( $event['actor_name'] ), 0, 1 ) ); ?>
						<div class="siteassure-activity-table__row">
							<span><span class="siteassure-badge siteassure-badge--<?php echo esc_attr( $event['severity'] ); ?>"><?php echo esc_html( SiteAssure_Utils::status_label( $event['severity'] ) ); ?></span></span>
							<span><span class="siteassure-area-label siteassure-area-label--<?php echo esc_attr( $event['area'] ); ?>"><?php echo esc_html( $event['area_label'] ); ?></span></span>
							<span><strong><?php echo esc_html( $event['title'] ); ?></strong><small><?php echo esc_html( $event['message'] ); ?></small></span>
							<span class="siteassure-activity-actor siteassure-activity-actor--<?php echo esc_attr( $event['actor_type'] ); ?>"><span aria-hidden="true"><?php echo esc_html( $actor_initial ?: 'S' ); ?></span><strong><?php echo esc_html( $event['actor_name'] ); ?></strong></span>
							<span title="<?php echo esc_attr( $event['created_at'] ); ?>"><?php echo esc_html( SiteAssure_Utils::format_date( $event['created_at'] ) ); ?></span>
						</div>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</section>
		<?php
		$this->page_end();
	}

	/**
	 * Settings page.
	 *
	 * @return void
	 */
	public function render_settings() {
		$this->guard();
		$settings            = SiteAssure_Utils::get_settings();
		$notification_email  = SiteAssure_Utils::get_notification_email( $settings );
		$uses_admin_email    = ! SiteAssure_Utils::has_custom_notification_email( $settings );
		$cloud_alerts_active = $this->cloud->is_reporting_active();
		$email_backup        = $this->cloud->get_email_delivery_backup_status();
		$email_backup_tone   = in_array( $email_backup['state'], array( 'attention', 'cloud_required', 'unavailable' ), true ) ? 'warning' : ( 'checking' === $email_backup['state'] ? 'info' : 'pass' );

		$this->page_start( __( 'Settings', 'site-assurance' ), __( 'Control local alerts, history retention, and plugin data.', 'site-assurance' ) );
		$this->updated_notice();
		$mail_runtime = $this->form_auditor->get_mail_runtime();
		if ( 'critical' === $mail_runtime['last_status'] ) {
			echo '<div class="siteassure-inline-notice siteassure-inline-notice--critical siteassure-section-card--spaced">' . wp_kses( $this->icon( 'alert', 18 ), SiteAssure_Utils::icon_allowed_html() ) . '<div><strong>' . esc_html__( 'Local email alerts may be unavailable', 'site-assurance' ) . '</strong><p>' . esc_html__( 'WordPress mail is currently failing. SiteAssure will keep recording issues locally, but email alerts and summaries may not arrive until the mail service recovers.', 'site-assurance' ) . '</p></div></div>';
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="siteassure-settings-form">
			<input type="hidden" name="action" value="siteassure_save_settings">
			<?php wp_nonce_field( 'siteassure_save_settings' ); ?>

			<section class="siteassure-card siteassure-form-card">
				<div class="siteassure-form-card__header"><div class="siteassure-form-icon"><?php echo wp_kses( $this->icon( 'bell', 21 ), SiteAssure_Utils::icon_allowed_html() ); ?></div><div><h2><?php esc_html_e( 'Local email alerts', 'site-assurance' ); ?></h2><p><?php echo esc_html( $cloud_alerts_active ? __( 'Cloud reporting is active and owns monitoring alerts, recoveries, and summaries. These local settings remain saved and resume automatically if cloud reporting becomes inactive.', 'site-assurance' ) : __( 'The free plugin can send a WordPress email after a scheduled scan finds a new warning or critical issue.', 'site-assurance' ) ); ?></p></div></div>
				<div class="siteassure-field"><label for="siteassure-notification-email"><?php esc_html_e( 'Notification email', 'site-assurance' ); ?></label><input id="siteassure-notification-email" type="email" name="notification_email" value="<?php echo esc_attr( $notification_email ); ?>"><p><?php echo $uses_admin_email ? esc_html__( 'Following the current WordPress administration email automatically. Enter a different address to create an override.', 'site-assurance' ) : esc_html__( 'Using a custom override. Enter the current WordPress administration email to resume automatic synchronization.', 'site-assurance' ); ?></p></div>
				<div class="siteassure-field-grid siteassure-field-grid--notifications">
					<label class="siteassure-toggle-row"><span><strong><?php esc_html_e( 'Enable scheduled email alerts', 'site-assurance' ); ?></strong><small><?php esc_html_e( 'Avoids repeating the same unchanged alert.', 'site-assurance' ); ?></small></span><input type="checkbox" name="email_alerts" value="1" <?php checked( ! empty( $settings['email_alerts'] ) ); ?>><span class="siteassure-toggle"></span></label>
					<label class="siteassure-toggle-row"><span><strong><?php esc_html_e( 'Send recovery confirmations', 'site-assurance' ); ?></strong><small><?php esc_html_e( 'Email when a previously reported issue or protected function becomes healthy again.', 'site-assurance' ); ?></small></span><input type="checkbox" name="recovery_emails" value="1" <?php checked( ! empty( $settings['recovery_emails'] ) ); ?>><span class="siteassure-toggle"></span></label>
					<label class="siteassure-toggle-row"><span><strong><?php esc_html_e( 'Send weekly summary', 'site-assurance' ); ?></strong><small><?php esc_html_e( 'A concise weekly report of protected functionality, forms, mail, changes, and incidents—even when everything is healthy.', 'site-assurance' ); ?></small></span><input type="checkbox" name="weekly_assurance_summary" value="1" <?php checked( ! empty( $settings['weekly_assurance_summary'] ) ); ?>><span class="siteassure-toggle"></span></label>
					<div class="siteassure-toggle-row"><span><strong><?php esc_html_e( 'Email delivery verification', 'site-assurance' ); ?></strong><small><?php echo esc_html( $email_backup['summary'] ); ?></small></span><span class="siteassure-badge siteassure-badge--<?php echo esc_attr( $email_backup_tone ); ?>"><?php echo esc_html( 'attention' === $email_backup['state'] ? __( 'Needs attention', 'site-assurance' ) : ( 'checking' === $email_backup['state'] ? __( 'Checking', 'site-assurance' ) : ( 'cloud_required' === $email_backup['state'] ? __( 'Cloud required', 'site-assurance' ) : __( 'Automatic', 'site-assurance' ) ) ) ); ?></span></div>
				</div>
			</section>


			<section class="siteassure-card siteassure-form-card">
				<div class="siteassure-form-card__header"><div class="siteassure-form-icon"><?php echo wp_kses( $this->icon( 'database', 21 ), SiteAssure_Utils::icon_allowed_html() ); ?></div><div><h2><?php esc_html_e( 'Data and retention', 'site-assurance' ); ?></h2><p><?php esc_html_e( 'Local scan history remains in this WordPress database and is never transmitted unless a cloud account is connected later.', 'site-assurance' ); ?></p></div></div>
				<div class="siteassure-field-grid">
					<div class="siteassure-field"><label for="siteassure-retention"><?php esc_html_e( 'History retention', 'site-assurance' ); ?></label><select id="siteassure-retention" name="event_retention_days"><?php foreach ( array( 30, 60, 90, 180, 365 ) as $days ) : ?><option value="<?php echo esc_attr( $days ); ?>" <?php selected( absint( $settings['event_retention_days'] ), $days ); ?>><?php echo esc_html( sprintf( /* translators: %d: number of days. */ __( '%d days', 'site-assurance' ), $days ) ); ?></option><?php endforeach; ?></select></div>
					<label class="siteassure-toggle-row"><span><strong><?php esc_html_e( 'Delete local data on uninstall', 'site-assurance' ); ?></strong><small><?php esc_html_e( 'Drops the plugin’s scan, Activity, and incident tables when uninstalled.', 'site-assurance' ); ?></small></span><input type="checkbox" name="delete_data_on_uninstall" value="1" <?php checked( ! empty( $settings['delete_data_on_uninstall'] ) ); ?>><span class="siteassure-toggle"></span></label>
				</div>
			</section>

			<section class="siteassure-card siteassure-form-card siteassure-system-card">
				<div class="siteassure-section-heading"><div><h2><?php esc_html_e( 'System information', 'site-assurance' ); ?></h2><p><?php esc_html_e( 'Useful when diagnosing compatibility issues.', 'site-assurance' ); ?></p></div></div>
				<div class="siteassure-system-grid">
					<div><span><?php esc_html_e( 'Plugin version', 'site-assurance' ); ?></span><strong><?php echo esc_html( SITEASSURE_VERSION ); ?></strong></div>
					<div><span><?php esc_html_e( 'WordPress', 'site-assurance' ); ?></span><strong><?php echo esc_html( get_bloginfo( 'version' ) ); ?></strong></div>
					<div><span><?php esc_html_e( 'PHP', 'site-assurance' ); ?></span><strong><?php echo esc_html( PHP_VERSION ); ?></strong></div>
					<div><span><?php esc_html_e( 'WooCommerce', 'site-assurance' ); ?></span><strong><?php echo SiteAssure_Utils::is_woocommerce_active() ? esc_html( defined( 'WC_VERSION' ) ? WC_VERSION : __( 'Active', 'site-assurance' ) ) : esc_html__( 'Not active', 'site-assurance' ); ?></strong></div>
				</div>
			</section>

			<div class="siteassure-save-bar"><div><strong><?php esc_html_e( 'Plugin settings', 'site-assurance' ); ?></strong><span><?php esc_html_e( 'Your settings remain on this website.', 'site-assurance' ); ?></span></div><button type="submit" class="siteassure-button siteassure-button--primary"><?php esc_html_e( 'Save settings', 'site-assurance' ); ?></button></div>
		</form>
		<section class="siteassure-card siteassure-form-card siteassure-section-card--spaced">
			<div class="siteassure-section-heading">
				<div><h2><?php esc_html_e( 'Setup wizard', 'site-assurance' ); ?></h2><p><?php esc_html_e( 'Rerun onboarding to review site access, critical pages, protected plugins, forms, WooCommerce gateways, and alert preferences. Existing selections are preserved.', 'site-assurance' ); ?></p></div>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="siteassure_restart_onboarding"><?php wp_nonce_field( 'siteassure_restart_onboarding' ); ?>
					<button type="submit" class="siteassure-button siteassure-button--secondary"><?php esc_html_e( 'Restart setup wizard', 'site-assurance' ); ?></button>
				</form>
			</div>
		</section>
		<?php
		$this->page_end();
	}

	/**
	 * Cloud marketing page.
	 *
	 * @return void
	 */
	/** Request a cloud pairing code. */
	public function cloud_request_pairing() {
		$this->guard();
		check_admin_referer( 'siteassure_cloud_request_pairing' );
		$email  = isset( $_POST['cloud_email'] ) && is_scalar( $_POST['cloud_email'] ) ? sanitize_email( wp_unslash( $_POST['cloud_email'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$result = $this->cloud->request_pairing( $email );
		if ( is_wp_error( $result ) ) {
			$this->set_cloud_notice( 'error', $result->get_error_message() );
		} else {
			$this->set_cloud_notice( 'success', __( 'Verification code sent. Check your email and enter the six-digit code below.', 'site-assurance' ) );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=site-assurance-cloud' ) );
		exit;
	}

	/** Verify a cloud pairing code. */
	public function cloud_verify_pairing() {
		$this->guard();
		check_admin_referer( 'siteassure_cloud_verify_pairing' );
		$code   = isset( $_POST['cloud_code'] ) && is_scalar( $_POST['cloud_code'] ) ? sanitize_text_field( wp_unslash( $_POST['cloud_code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$result = $this->cloud->verify_pairing( $code );
		if ( is_wp_error( $result ) ) {
			$this->set_cloud_notice( 'error', $result->get_error_message() );
		} else {
			$this->set_cloud_notice( 'success', __( 'This website is now connected to SiteAssure Cloud.', 'site-assurance' ) );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=site-assurance-cloud' ) );
		exit;
	}

	/** Request another code for the pending email address. */
	public function cloud_resend_pairing() {
		$this->guard();
		check_admin_referer( 'siteassure_cloud_resend_pairing' );
		$pairing = $this->cloud->get_pairing();
		$result  = $this->cloud->request_pairing( isset( $pairing['email'] ) ? $pairing['email'] : '' );
		if ( is_wp_error( $result ) ) {
			$this->set_cloud_notice( 'error', $result->get_error_message() );
		} else {
			$this->set_cloud_notice( 'success', __( 'A new verification code was sent.', 'site-assurance' ) );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=site-assurance-cloud' ) );
		exit;
	}

	/** Return a pending cloud connection to the email-entry step. */
	public function cloud_cancel_pairing() {
		$this->guard();
		check_admin_referer( 'siteassure_cloud_cancel_pairing' );
		$this->cloud->cancel_pairing();
		$this->set_cloud_notice( 'success', __( 'The pending code was cancelled. Enter the correct email address to begin again.', 'site-assurance' ) );
		wp_safe_redirect( admin_url( 'admin.php?page=site-assurance-cloud' ) );
		exit;
	}

	/** Recreate the daily assurance and hourly cron-health events. */
	public function repair_schedule() {
		$this->guard();
		check_admin_referer( 'siteassure_repair_schedule' );
		SiteAssure_Activator::schedule_scan();
		$repaired = (bool) wp_next_scheduled( 'siteassure_scheduled_scan' );
		wp_safe_redirect(
			add_query_arg(
				'schedule_repaired',
				$repaired ? '1' : '0',
				admin_url( 'admin.php?page=site-assurance' )
			)
		);
		exit;
	}

	/** Refresh lifecycle state, then report current health when active. */
	public function cloud_sync() {
		$this->guard();
		check_admin_referer( 'siteassure_cloud_sync' );
		$state = $this->cloud->maybe_sync_state( 15 );
		if ( is_wp_error( $state ) ) {
			$this->set_cloud_notice( 'cloud_disconnected' === $state->get_error_code() ? 'success' : 'error', $state->get_error_message() );
		} elseif ( isset( $state['status'] ) && 'paused' === $state['status'] ) {
			$this->set_cloud_notice( 'success', __( 'Cloud state synced. Monitoring remains paused.', 'site-assurance' ) );
		} else {
			$heartbeat       = $this->cloud->send_heartbeat();
			$capabilities    = $this->cloud->send_capabilities();
			$form_monitors   = $this->cloud->send_form_monitors();
			$remote_monitors = $this->cloud->send_remote_monitors();
			$site_access     = $this->cloud->get_site_access_status();
			$access_sync     = ! empty( $site_access['configured'] ) ? $this->cloud->sync_site_access_credentials( false ) : true;
			$commands        = $this->cloud->poll_commands();
			$this->cloud->flush_outbox( true );
			if ( is_wp_error( $heartbeat ) ) {
				$this->set_cloud_notice( 'error', $heartbeat->get_error_message() );
			} elseif ( is_wp_error( $capabilities ) ) {
				$this->set_cloud_notice( 'error', $capabilities->get_error_message() );
			} elseif ( is_wp_error( $form_monitors ) ) {
				$this->set_cloud_notice( 'error', $form_monitors->get_error_message() );
			} elseif ( is_wp_error( $remote_monitors ) ) {
				$this->set_cloud_notice( 'error', $remote_monitors->get_error_message() );
			} elseif ( is_wp_error( $access_sync ) ) {
				$this->set_cloud_notice( 'error', $access_sync->get_error_message() );
			} elseif ( is_wp_error( $commands ) ) {
				$this->set_cloud_notice( 'error', $commands->get_error_message() );
			} else {
				$this->set_cloud_notice( 'success', __( 'Cloud state, heartbeat, capabilities, form activity, uptime and remote monitors, staging access, and commands were synced successfully.', 'site-assurance' ) );
			}
		}
		wp_safe_redirect( admin_url( 'admin.php?page=site-assurance-cloud' ) );
		exit;
	}

	/** Pause scheduled cloud reporting. */
	public function cloud_pause() {
		$this->guard();
		check_admin_referer( 'siteassure_cloud_pause' );
		$result = $this->cloud->pause();
		$this->set_cloud_notice( is_wp_error( $result ) ? 'error' : 'success', is_wp_error( $result ) ? $result->get_error_message() : __( 'Cloud monitoring is paused. The connection and history are retained.', 'site-assurance' ) );
		wp_safe_redirect( admin_url( 'admin.php?page=site-assurance-cloud' ) );
		exit;
	}

	/** Resume scheduled cloud reporting. */
	public function cloud_resume() {
		$this->guard();
		check_admin_referer( 'siteassure_cloud_resume' );
		$result = $this->cloud->resume();
		$this->set_cloud_notice( is_wp_error( $result ) ? 'error' : 'success', is_wp_error( $result ) ? $result->get_error_message() : __( 'Cloud monitoring resumed and the site reported immediately.', 'site-assurance' ) );
		wp_safe_redirect( admin_url( 'admin.php?page=site-assurance-cloud' ) );
		exit;
	}

	/** Rotate the site credential. */
	public function cloud_rotate() {
		$this->guard();
		check_admin_referer( 'siteassure_cloud_rotate' );
		$result = $this->cloud->rotate_credentials();
		$this->set_cloud_notice( is_wp_error( $result ) ? 'error' : 'success', is_wp_error( $result ) ? $result->get_error_message() : __( 'The cloud credential was rotated successfully.', 'site-assurance' ) );
		wp_safe_redirect( admin_url( 'admin.php?page=site-assurance-cloud' ) );
		exit;
	}

	/** Revoke the cloud credential and disconnect this WordPress installation. */
	public function cloud_disconnect() {
		$this->guard();
		check_admin_referer( 'siteassure_cloud_disconnect' );
		$result = $this->cloud->disconnect();
		if ( is_wp_error( $result ) ) {
			$this->set_cloud_notice( 'error', $result->get_error_message() );
		} else {
			$this->set_cloud_notice( 'success', __( 'The cloud credential was revoked. This website can now be connected to a different SiteAssure account.', 'site-assurance' ) );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=site-assurance-cloud' ) );
		exit;
	}

	/** Store a one-request cloud notice. */
	private function set_cloud_notice( $type, $message ) {
		set_transient(
			'siteassure_cloud_notice_' . get_current_user_id(),
			array(
				'type'    => 'error' === $type ? 'error' : 'success',
				'message' => sanitize_text_field( $message ),
			),
			MINUTE_IN_SECONDS
		);
	}

	/** Store a one-request settings notice. */
	private function set_settings_notice( $type, $message ) {
		set_transient(
			'siteassure_settings_notice_' . get_current_user_id(),
			array(
				'type'    => 'error' === $type ? 'error' : 'success',
				'message' => sanitize_text_field( $message ),
			),
			MINUTE_IN_SECONDS
		);
	}

	/** Read and clear the current administrator's settings notice. */
	private function get_settings_notice() {
		$key    = 'siteassure_settings_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		delete_transient( $key );
		return is_array( $notice ) ? $notice : array();
	}

	/** Read and clear the current administrator's cloud notice. */
	private function get_cloud_notice() {
		$key    = 'siteassure_cloud_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		delete_transient( $key );
		return is_array( $notice ) ? $notice : array();
	}

	/** Return fresh cloud uptime state for the open Monitoring screen. */
	public function ajax_cloud_status_refresh() {
		check_ajax_referer( 'siteassure_admin', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to refresh cloud status.', 'site-assurance' ) ), 403 );
		}
		$state = $this->cloud->sync_state();
		if ( is_wp_error( $state ) ) {
			if ( 'cloud_disconnected' === $state->get_error_code() ) {
				wp_send_json_success( array( 'disconnected' => true, 'message' => $state->get_error_message() ) );
			}
			wp_send_json_error( array( 'message' => $state->get_error_message() ), 502 );
		}
		$connection      = $this->cloud->get_connection();
		$entitlements    = $this->cloud->get_entitlements();
		$limits          = isset( $entitlements['limits'] ) && is_array( $entitlements['limits'] ) ? $entitlements['limits'] : array();
		$uptime_interval = isset( $limits['uptime_interval_minutes'] ) ? max( 10, absint( $limits['uptime_interval_minutes'] ) ) : 60;
		$last_checked    = isset( $connection['uptime_last_checked_at'] ) ? $connection['uptime_last_checked_at'] : '';
		$response        = ! empty( $connection['uptime_http_status'] )
			? sprintf( /* translators: %1$d: HTTP status code, %2$d: response time in milliseconds. */ __( 'HTTP %1$d · %2$d ms', 'site-assurance' ), absint( $connection['uptime_http_status'] ), absint( isset( $connection['uptime_response_ms'] ) ? $connection['uptime_response_ms'] : 0 ) )
			: __( 'Not yet', 'site-assurance' );
		wp_send_json_success(
			array(
				'last_checked' => $this->format_cloud_timestamp( $last_checked ),
				'response'     => $response,
				'overdue'      => $this->cloud_check_is_overdue( $last_checked, $uptime_interval ),
			)
		);
	}

	public function render_cloud() {
		$this->guard();
		$connected = $this->cloud->is_connected();
		if ( $connected ) {
			$this->cloud->maybe_sync_state( 45 );
			$connected = $this->cloud->is_connected();
		}
		$connection       = $this->cloud->get_connection();
		$pairing          = $this->cloud->get_pairing();
		$runtime          = $this->cloud->get_runtime();
		$notice           = $this->get_cloud_notice();
		$settings         = SiteAssure_Utils::get_settings();
		$site_access      = $this->cloud->get_site_access_status();
		$paused           = $connected && isset( $connection['status'] ) && 'paused' === $connection['status'];
		$uptime_enabled   = ! empty( $settings['cloud_uptime_monitoring'] );
		$cloud_uptime_on  = ! empty( $connection['uptime_monitoring_enabled'] );
		$entitlements     = $this->cloud->get_entitlements();
		$plan             = isset( $entitlements['plan'] ) ? $entitlements['plan'] : array();
		$limits           = isset( $entitlements['limits'] ) ? $entitlements['limits'] : array();
		$features         = isset( $entitlements['features'] ) ? $entitlements['features'] : array();
		$usage            = isset( $entitlements['usage'] ) ? $entitlements['usage'] : array();
		$uptime_interval  = isset( $limits['uptime_interval_minutes'] ) ? max( 10, absint( $limits['uptime_interval_minutes'] ) ) : 60;
		$site_plan_locked = $connected && isset( $connection['entitlement_status'] ) && 'blocked_by_plan' === $connection['entitlement_status'];

		$this->page_start( __( 'Cloud Monitoring', 'site-assurance' ), __( 'Monitor website uptime from outside WordPress, retain offsite health history, and receive independent alerts.', 'site-assurance' ) );
		?>
		<?php if ( $notice ) : ?>
			<div class="siteassure-inline-notice siteassure-inline-notice--<?php echo esc_attr( 'error' === $notice['type'] ? 'critical' : 'pass' ); ?> siteassure-section-card--spaced">
				<?php echo wp_kses( $this->status_icon( 'error' === $notice['type'] ? 'critical' : 'pass' ), SiteAssure_Utils::icon_allowed_html() ); ?>
				<div><strong><?php echo esc_html( 'error' === $notice['type'] ? __( 'Cloud connection needs attention', 'site-assurance' ) : __( 'Cloud connection updated', 'site-assurance' ) ); ?></strong><p><?php echo esc_html( $notice['message'] ); ?></p></div>
			</div>
		<?php endif; ?>

		<?php if ( $connected ) : ?>
			<section class="siteassure-card siteassure-section-card siteassure-cloud-connection">
				<div class="siteassure-section-heading">
					<div><span class="siteassure-eyebrow"><?php echo esc_html( $paused ? __( 'Paused', 'site-assurance' ) : __( 'Connected', 'site-assurance' ) ); ?></span><h2><?php echo esc_html( $paused ? __( 'Cloud monitoring is paused', 'site-assurance' ) : __( 'This website is monitored by SiteAssure Cloud', 'site-assurance' ) ); ?></h2><p><?php echo esc_html( $paused ? __( 'The credential and cloud history are retained, but heartbeats, uptime checks, and remote tests are stopped until monitoring resumes.', 'site-assurance' ) : __( 'The plugin sends a signed heartbeat every ten minutes while the cloud independently checks the homepage at the interval included with the current cloud plan.', 'site-assurance' ) ); ?></p></div>
					<div class="siteassure-cloud-plan-badges"><span class="siteassure-badge siteassure-badge--info"><?php echo esc_html( isset( $plan['name'] ) ? $plan['name'] : __( 'Free Cloud', 'site-assurance' ) ); ?></span><span class="siteassure-badge siteassure-badge--<?php echo esc_attr( $paused ? 'warning' : 'pass' ); ?>"><?php echo esc_html( $paused ? __( 'Paused', 'site-assurance' ) : __( 'Active', 'site-assurance' ) ); ?></span></div>
				</div>
				<?php if ( $site_plan_locked ) : ?>
					<div class="siteassure-inline-notice siteassure-inline-notice--warning">
						<?php echo wp_kses( $this->icon( 'lock', 18 ), SiteAssure_Utils::icon_allowed_html() ); ?>
						<div><strong><?php esc_html_e( 'Cloud monitoring is locked by the current plan', 'site-assurance' ); ?></strong><p><?php echo esc_html( ! empty( $connection['entitlement_reason'] ) ? $connection['entitlement_reason'] : __( 'This account has more connected websites than the current cloud plan includes.', 'site-assurance' ) ); ?></p></div>
					</div>
				<?php endif; ?>
				<?php if ( ! empty( $runtime['last_error'] ) ) : ?>
					<div class="siteassure-inline-notice siteassure-inline-notice--critical">
						<?php echo wp_kses( $this->icon( 'alert', 18 ), SiteAssure_Utils::icon_allowed_html() ); ?>
						<div><strong><?php esc_html_e( 'The last cloud request failed', 'site-assurance' ); ?></strong><p><?php echo esc_html( $runtime['last_error'] ); ?></p><?php if ( ! empty( $runtime['last_request_id'] ) ) : ?><small><?php echo esc_html( sprintf( /* translators: %s: cloud request identifier. */ __( 'Request ID: %s', 'site-assurance' ), $runtime['last_request_id'] ) ); ?></small><?php endif; ?></div>
					</div>
				<?php endif; ?>
				<div class="siteassure-cloud-status-grid">
					<div><span><?php esc_html_e( 'Cloud plan', 'site-assurance' ); ?></span><strong><?php echo esc_html( isset( $plan['name'] ) ? $plan['name'] : __( 'Free Cloud', 'site-assurance' ) ); ?></strong></div>
					<div><span><?php esc_html_e( 'Cloud status', 'site-assurance' ); ?></span><strong><?php echo esc_html( $site_plan_locked ? __( 'Locked by plan', 'site-assurance' ) : ( $paused ? __( 'Paused', 'site-assurance' ) : __( 'Active', 'site-assurance' ) ) ); ?></strong></div>
					<div><span><?php esc_html_e( 'Alert email', 'site-assurance' ); ?></span><strong><?php echo esc_html( isset( $connection['email'] ) ? $connection['email'] : '' ); ?></strong></div>
					<div><span><?php esc_html_e( 'Plugin heartbeat', 'site-assurance' ); ?></span><strong><?php echo esc_html( isset( $connection['heartbeat_status'] ) && $connection['heartbeat_status'] ? ucfirst( sanitize_key( $connection['heartbeat_status'] ) ) : __( 'Waiting', 'site-assurance' ) ); ?></strong></div>
					<div><span><?php esc_html_e( 'Last heartbeat', 'site-assurance' ); ?></span><strong><?php echo esc_html( $this->format_cloud_time( $runtime['last_heartbeat_at'] ) ); ?></strong></div>
					<div><span><?php esc_html_e( 'Last scan', 'site-assurance' ); ?></span><strong><?php echo esc_html( $this->format_cloud_time( $runtime['last_scan_report_at'] ) ); ?></strong></div>
					<?php if ( ! empty( $runtime['outbox_pending'] ) ) : ?><div><span><?php esc_html_e( 'Reports waiting to send', 'site-assurance' ); ?></span><strong><?php echo esc_html( absint( $runtime['outbox_pending'] ) ); ?></strong></div><?php endif; ?>
				</div>
				<div class="siteassure-cloud-actions">
					<a class="siteassure-button siteassure-button--secondary" href="<?php echo esc_url( $this->cloud->customer_account_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php echo wp_kses( $this->icon( 'external', 16 ), SiteAssure_Utils::icon_allowed_html() ); ?><?php esc_html_e( 'Plan and billing', 'site-assurance' ); ?></a>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="siteassure_cloud_sync">
						<?php wp_nonce_field( 'siteassure_cloud_sync' ); ?>
						<button type="submit" class="siteassure-button siteassure-button--primary"><?php echo wp_kses( $this->icon( 'refresh', 16 ), SiteAssure_Utils::icon_allowed_html() ); ?><?php esc_html_e( 'Sync cloud status', 'site-assurance' ); ?></button>
					</form>
					<?php if ( $paused ) : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="siteassure_cloud_resume">
							<?php wp_nonce_field( 'siteassure_cloud_resume' ); ?>
							<button type="submit" class="siteassure-button siteassure-button--primary"><?php esc_html_e( 'Resume monitoring', 'site-assurance' ); ?></button>
						</form>
					<?php else : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Pause cloud monitoring? The connection and history will be retained.', 'site-assurance' ) ); ?>');">
							<input type="hidden" name="action" value="siteassure_cloud_pause">
							<?php wp_nonce_field( 'siteassure_cloud_pause' ); ?>
							<button type="submit" class="siteassure-button siteassure-button--secondary"><?php esc_html_e( 'Pause monitoring', 'site-assurance' ); ?></button>
						</form>
					<?php endif; ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Disconnect and release this website? The cloud credential will be revoked, monitoring will stop, and this WordPress installation can then be connected to a different SiteAssure account.', 'site-assurance' ) ); ?>');">
						<input type="hidden" name="action" value="siteassure_cloud_disconnect">
						<?php wp_nonce_field( 'siteassure_cloud_disconnect' ); ?>
						<button type="submit" class="siteassure-button siteassure-button--secondary"><?php esc_html_e( 'Disconnect and release', 'site-assurance' ); ?></button>
					</form>
				</div>
				<p class="siteassure-cloud-privacy"><?php esc_html_e( 'SiteAssure sends health results, uptime and critical-page URLs, software capability flags, tracked form names and IDs, inactivity settings, submission timestamps, public form-placement URLs, browser selectors, selected WooCommerce product, cart and checkout URLs, expected gateway IDs and labels, and privacy-minimized counters. A connected heartbeat also sends the server hostname and server address so the service can coordinate security-challenge recovery for sites on the same hosting account; the service immediately converts them to a keyed fingerprint and does not retain either source value. When HTTP Basic Authentication is enabled, its username and password are encrypted separately and used only for cloud requests to this site. Submitted field values, recipients, message bodies, CAPTCHA keys, mail credentials, visitor IP addresses, and visitor data are not sent.', 'site-assurance' ); ?></p>
			</section>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="siteassure-settings-form">
				<input type="hidden" name="action" value="siteassure_cloud_save_monitoring">
				<?php wp_nonce_field( 'siteassure_cloud_save_monitoring' ); ?>
				<section class="siteassure-card siteassure-form-card siteassure-section-card--spaced">
					<div class="siteassure-form-card__header"><div class="siteassure-form-icon"><?php echo wp_kses( $this->icon( 'pulse', 21 ), SiteAssure_Utils::icon_allowed_html() ); ?></div><div><h2><?php esc_html_e( 'Uptime monitoring', 'site-assurance' ); ?></h2><p><?php echo esc_html( sprintf( /* translators: %d: interval in minutes. */ __( 'The cloud checks the homepage every %d minutes from outside WordPress.', 'site-assurance' ), $uptime_interval ) ); ?></p></div></div>
					<?php $uptime_overdue = $uptime_enabled && $cloud_uptime_on && $this->cloud_check_is_overdue( isset( $connection['uptime_last_checked_at'] ) ? $connection['uptime_last_checked_at'] : '', $uptime_interval ); ?>
					<?php if ( $uptime_enabled && ! $cloud_uptime_on && ! $paused && ! $site_plan_locked ) : ?><div class="siteassure-inline-notice siteassure-inline-notice--warning"><div><strong><?php esc_html_e( 'Uptime monitor is waiting to sync', 'site-assurance' ); ?></strong><p><?php esc_html_e( 'Use Sync cloud status or save this section to create the plan-controlled homepage check.', 'site-assurance' ); ?></p></div></div><?php elseif ( $uptime_overdue ) : ?><div class="siteassure-inline-notice siteassure-inline-notice--warning"><div><strong><?php esc_html_e( 'Uptime checks are overdue', 'site-assurance' ); ?></strong><p><?php echo esc_html( sprintf( /* translators: %1$s: formatted last-check date and time, %2$d: expected interval in minutes. */ __( 'The last completed cloud check was %1$s. Checks are expected every %2$d minutes. Sync the cloud status; if the time remains stale, review the cloud scheduler and remote-check queue.', 'site-assurance' ), $this->format_cloud_timestamp( isset( $connection['uptime_last_checked_at'] ) ? $connection['uptime_last_checked_at'] : '' ), $uptime_interval ) ); ?></p></div></div><?php elseif ( $uptime_enabled && ! empty( $connection['uptime_last_error'] ) ) : ?><div class="siteassure-inline-notice siteassure-inline-notice--warning"><div><strong><?php esc_html_e( 'Latest uptime check details', 'site-assurance' ); ?></strong><p><?php echo esc_html( $connection['uptime_last_error'] ); ?></p></div></div><?php endif; ?>
					<div class="siteassure-cloud-status-grid">
						<div><span><?php esc_html_e( 'Frequency', 'site-assurance' ); ?></span><strong><?php echo esc_html( sprintf( /* translators: %d: interval in minutes. */ __( 'Every %d minutes', 'site-assurance' ), $uptime_interval ) ); ?></strong></div>
						<div><span><?php esc_html_e( 'Last checked', 'site-assurance' ); ?></span><strong data-siteassure-uptime-last-checked><?php echo esc_html( $this->format_cloud_timestamp( isset( $connection['uptime_last_checked_at'] ) ? $connection['uptime_last_checked_at'] : '' ) ); ?></strong></div>
						<div><span><?php esc_html_e( 'Latest response', 'site-assurance' ); ?></span><strong data-siteassure-uptime-response><?php echo ! empty( $connection['uptime_http_status'] ) ? esc_html( sprintf( /* translators: %1$d: HTTP status code, %2$d: response time in milliseconds. */ __( 'HTTP %1$d · %2$d ms', 'site-assurance' ), absint( $connection['uptime_http_status'] ), absint( isset( $connection['uptime_response_ms'] ) ? $connection['uptime_response_ms'] : 0 ) ) ) : esc_html__( 'Not yet', 'site-assurance' ); ?></strong></div>
					</div>
					<label class="siteassure-toggle-row"><span><strong><?php esc_html_e( 'Enable cloud uptime monitoring', 'site-assurance' ); ?></strong><small><?php esc_html_e( 'An outage is confirmed after two consecutive failed checks.', 'site-assurance' ); ?></small></span><input type="checkbox" name="cloud_uptime_monitoring" value="1" <?php checked( $uptime_enabled ); ?>><span class="siteassure-toggle"></span></label>
					<div class="siteassure-form-actions"><button type="submit" class="siteassure-button siteassure-button--primary"><?php esc_html_e( 'Save uptime settings', 'site-assurance' ); ?></button></div>
				</section>

				<section class="siteassure-card siteassure-form-card siteassure-section-card--spaced">
					<div class="siteassure-form-card__header"><div class="siteassure-form-icon"><?php echo wp_kses( $this->icon( 'lock', 21 ), SiteAssure_Utils::icon_allowed_html() ); ?></div><div><h2><?php esc_html_e( 'Protected access', 'site-assurance' ); ?></h2><p><?php esc_html_e( 'Configure HTTP Basic Authentication only when the website is protected by a server-level username and password.', 'site-assurance' ); ?></p></div></div>
					<?php if ( ! empty( $site_access['configured'] ) ) : ?>
						<p class="siteassure-cloud-meta-line"><strong><?php esc_html_e( 'Last access test:', 'site-assurance' ); ?></strong> <?php echo esc_html( ! empty( $connection['site_access_last_tested_at'] ) ? $this->format_cloud_time( $connection['site_access_last_tested_at'] ) : __( 'Not yet', 'site-assurance' ) ); ?><?php if ( ! empty( $connection['site_access_last_test_status'] ) ) : ?> · <?php echo esc_html( $this->cloud_access_status_label( $connection['site_access_last_test_status'] ) ); ?><?php endif; ?></p>
					<?php endif; ?>
					<label class="siteassure-toggle-row"><span><strong><?php esc_html_e( 'Use HTTP Basic Authentication', 'site-assurance' ); ?></strong><small><?php esc_html_e( 'Allows uptime, browser checks, screenshots, and supported transactions to access the protected site.', 'site-assurance' ); ?></small></span><input type="checkbox" name="http_auth_enabled" value="1" <?php checked( ! empty( $site_access['configured'] ) ); ?>><span class="siteassure-toggle"></span></label>
					<div class="siteassure-field-grid"><div class="siteassure-field"><label for="siteassure-http-auth-username"><?php esc_html_e( 'Username', 'site-assurance' ); ?></label><input id="siteassure-http-auth-username" type="text" name="http_auth_username" value="<?php echo esc_attr( isset( $site_access['username'] ) ? $site_access['username'] : '' ); ?>" autocomplete="username" maxlength="255"><p><?php esc_html_e( 'Use the server-level staging username, not a WordPress administrator account.', 'site-assurance' ); ?></p></div><div class="siteassure-field"><label for="siteassure-http-auth-password"><?php esc_html_e( 'Password', 'site-assurance' ); ?></label><input id="siteassure-http-auth-password" type="password" name="http_auth_password" autocomplete="new-password" maxlength="2048" placeholder="<?php echo esc_attr( ! empty( $site_access['configured'] ) ? __( 'Saved securely — leave blank to keep it', 'site-assurance' ) : '' ); ?>"><p><?php esc_html_e( 'The password is encrypted locally and in the cloud and is never shown in logs.', 'site-assurance' ); ?></p></div></div>
					<div class="siteassure-form-actions"><button type="submit" class="siteassure-button siteassure-button--primary"><?php esc_html_e( 'Save credentials', 'site-assurance' ); ?></button><button type="submit" name="siteassure_test_cloud_access" value="1" class="siteassure-button siteassure-button--secondary"><?php esc_html_e( 'Save and test access', 'site-assurance' ); ?></button></div>
				</section>
			</form>

			<section class="siteassure-card siteassure-section-card siteassure-section-card--spaced">
				<div class="siteassure-section-heading"><div><span class="siteassure-eyebrow"><?php echo esc_html( isset( $plan['name'] ) ? $plan['name'] : __( 'Free Cloud', 'site-assurance' ) ); ?></span><h2><?php esc_html_e( 'Cloud plan capabilities', 'site-assurance' ); ?></h2><p><?php esc_html_e( 'The cloud service enforces these limits. Locked monitors remain configured and can resume after a plan change.', 'site-assurance' ); ?></p></div></div>
				<div class="siteassure-cloud-status-grid">
					<div><span><?php esc_html_e( 'Scheduled form transactions', 'site-assurance' ); ?></span><strong><?php echo ! empty( $features['scheduled_form_transactions'] ) ? esc_html__( 'Included', 'site-assurance' ) : esc_html__( 'Pro Cloud', 'site-assurance' ); ?></strong></div>
					<div><span><?php esc_html_e( 'Post-update cloud transactions', 'site-assurance' ); ?></span><strong><?php echo ! empty( $features['post_update_form_transactions'] ) ? esc_html__( 'Included', 'site-assurance' ) : esc_html__( 'Pro Cloud', 'site-assurance' ); ?></strong></div>
					<div><span><?php esc_html_e( 'Critical-page monitoring', 'site-assurance' ); ?></span><strong><?php echo ! empty( $features['critical_page_monitoring'] ) ? esc_html( sprintf( /* translators: %d: page count. */ __( '%d pages', 'site-assurance' ), absint( isset( $limits['critical_pages'] ) ? $limits['critical_pages'] : 0 ) ) ) : esc_html__( 'Pro Cloud', 'site-assurance' ); ?></strong></div>
					<div><span><?php esc_html_e( 'Screenshots and evidence', 'site-assurance' ); ?></span><strong><?php echo ! empty( $features['screenshots_evidence'] ) ? esc_html__( 'Included', 'site-assurance' ) : esc_html__( 'Pro Cloud', 'site-assurance' ); ?></strong></div>
					<div><span><?php esc_html_e( 'WooCommerce browser checks', 'site-assurance' ); ?></span><strong><?php echo ! empty( $features['woocommerce_browser_checks'] ) ? esc_html__( 'Included', 'site-assurance' ) : esc_html__( 'Pro Commerce', 'site-assurance' ); ?></strong></div>
					<div><span><?php esc_html_e( 'Agency dashboard', 'site-assurance' ); ?></span><strong><?php echo ! empty( $features['agency_dashboard'] ) ? esc_html__( 'Included', 'site-assurance' ) : esc_html__( 'Planned', 'site-assurance' ); ?></strong></div>
				</div>
				<p class="siteassure-cloud-privacy"><?php esc_html_e( 'Plan changes and payment details are managed securely in the SiteAssure customer application.', 'site-assurance' ); ?></p>
			</section>
		<?php elseif ( ! empty( $pairing['pairing_id'] ) ) : ?>
			<section class="siteassure-card siteassure-section-card siteassure-cloud-connect-card">
				<div class="siteassure-form-card__header"><span class="siteassure-form-icon"><?php echo wp_kses( $this->icon( 'mail', 21 ), SiteAssure_Utils::icon_allowed_html() ); ?></span><div><h2><?php esc_html_e( 'Enter the verification code', 'site-assurance' ); ?></h2><p><?php echo esc_html( sprintf( /* translators: %s: verification email address. */ __( 'A six-digit code was sent to %s. The code expires shortly and can be used only once.', 'site-assurance' ), isset( $pairing['email'] ) ? $pairing['email'] : '' ) ); ?></p></div></div>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="siteassure-settings-form" data-siteassure-cloud-connect>
					<input type="hidden" name="action" value="siteassure_cloud_verify_pairing">
					<?php wp_nonce_field( 'siteassure_cloud_verify_pairing' ); ?>
					<div class="siteassure-field siteassure-cloud-code-field"><label for="siteassure-cloud-code"><?php esc_html_e( 'Verification code', 'site-assurance' ); ?></label><input id="siteassure-cloud-code" type="text" name="cloud_code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required placeholder="123456"><p><?php esc_html_e( 'The site credential will be encrypted using this WordPress installation’s security salts.', 'site-assurance' ); ?></p></div>
					<div class="siteassure-cloud-actions"><button type="submit" class="siteassure-button siteassure-button--primary"><?php esc_html_e( 'Verify and connect', 'site-assurance' ); ?></button></div>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="siteassure-cloud-resend-form">
					<input type="hidden" name="action" value="siteassure_cloud_resend_pairing">
					<?php wp_nonce_field( 'siteassure_cloud_resend_pairing' ); ?>
					<button type="submit" class="siteassure-text-button"><?php esc_html_e( 'Send a new code', 'site-assurance' ); ?></button>
				</form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="siteassure-cloud-resend-form">
					<input type="hidden" name="action" value="siteassure_cloud_cancel_pairing">
					<?php wp_nonce_field( 'siteassure_cloud_cancel_pairing' ); ?>
					<button type="submit" class="siteassure-text-button"><?php esc_html_e( 'Use a different email address', 'site-assurance' ); ?></button>
				</form>
			</section>
		<?php else : ?>
			<section class="siteassure-card siteassure-section-card siteassure-cloud-connect-card">
				<div class="siteassure-form-card__header"><span class="siteassure-form-icon"><?php echo wp_kses( $this->icon( 'cloud', 21 ), SiteAssure_Utils::icon_allowed_html() ); ?></span><div><h2><?php esc_html_e( 'Connect this website', 'site-assurance' ); ?></h2><p><?php esc_html_e( 'Start by verifying the email address that should receive independent cloud alerts for this website.', 'site-assurance' ); ?></p></div></div>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="siteassure-settings-form">
					<input type="hidden" name="action" value="siteassure_cloud_request_pairing">
					<?php wp_nonce_field( 'siteassure_cloud_request_pairing' ); ?>
					<div class="siteassure-field"><label for="siteassure-cloud-email"><?php esc_html_e( 'Cloud alert email', 'site-assurance' ); ?></label><input id="siteassure-cloud-email" type="email" name="cloud_email" value="<?php echo esc_attr( SiteAssure_Utils::get_notification_email() ); ?>" autocomplete="email" required><p><?php esc_html_e( 'SiteAssure Cloud will email a one-time verification code through Maileroo. This does not change the local WordPress alert recipient.', 'site-assurance' ); ?></p></div>
					<?php $this->render_cloud_service_notice(); ?>
					<div class="siteassure-cloud-actions"><button type="submit" class="siteassure-button siteassure-button--primary"><?php esc_html_e( 'Send verification code', 'site-assurance' ); ?></button></div>
				</form>
			</section>
		<?php endif; ?>

		<section class="siteassure-cloud-hero siteassure-card siteassure-section-card--spaced">
			<div class="siteassure-cloud-hero__copy"><span class="siteassure-eyebrow"><?php esc_html_e( 'Independent assurance', 'site-assurance' ); ?></span><h2><?php esc_html_e( 'A website can be online and still lose every lead or sale.', 'site-assurance' ); ?></h2><p><?php esc_html_e( 'The cloud service checks website uptime and eligible pages externally, confirms tracked forms remain visible, and can run controlled transactions for supported forms. Challenge protection is never bypassed.', 'site-assurance' ); ?></p><div class="siteassure-coming-soon"><?php echo wp_kses( $this->icon( 'spark', 17 ), SiteAssure_Utils::icon_allowed_html() ); ?><?php echo esc_html( $connected ? __( 'Secure cloud reporting is active.', 'site-assurance' ) : __( 'Connect now to enable secure cloud reporting.', 'site-assurance' ) ); ?></div></div>
			<div class="siteassure-browser-preview">
				<div class="siteassure-browser-preview__bar"><span></span><span></span><span></span><div><?php esc_html_e( 'Remote browser test result', 'site-assurance' ); ?></div></div>
				<div class="siteassure-browser-preview__body"><div class="siteassure-preview-status"><?php echo wp_kses( $this->icon( 'alert', 19 ), SiteAssure_Utils::icon_allowed_html() ); ?><div><strong><?php esc_html_e( 'Payment Gateway missing from checkout', 'site-assurance' ); ?></strong></div></div><div class="siteassure-preview-line"><span><?php esc_html_e( 'Likely cause', 'site-assurance' ); ?></span><strong><?php esc_html_e( 'Gateway plugin deactivated after fatal error', 'site-assurance' ); ?></strong></div><div class="siteassure-preview-line"><span><?php esc_html_e( 'Detected', 'site-assurance' ); ?></span><strong><?php esc_html_e( '2 minutes after update', 'site-assurance' ); ?></strong></div></div>
			</div>
		</section>

		<div class="siteassure-feature-grid">
			<?php
			$this->feature_card( 'form', __( 'Remote form visibility', 'site-assurance' ), __( 'Confirm supported forms render publicly, their submit controls remain available, and expected challenge widgets load without bypassing them.', 'site-assurance' ), ! empty( $features['form_visibility'] ), __( 'Free Cloud', 'site-assurance' ) );
			$this->feature_card( 'cart', __( 'Checkout journey testing', 'site-assurance' ), __( 'Add a test product, preserve login-required flows, and verify that checkout remains reachable and interactive.', 'site-assurance' ), ! empty( $features['woocommerce_browser_checks'] ), __( 'Paid cloud', 'site-assurance' ) );
			$this->feature_card( 'card', __( 'Payment gateway assurance', 'site-assurance' ), __( 'Confirm each selected gateway appears for the configured product and the website’s current checkout conditions.', 'site-assurance' ), ! empty( $features['woocommerce_browser_checks'] ), __( 'Paid cloud', 'site-assurance' ) );
			$this->feature_card( 'image', __( 'Screenshots and evidence', 'site-assurance' ), __( 'Capture the actual browser state, console errors, failed requests, and the change that preceded an incident.', 'site-assurance' ), ! empty( $features['screenshots_evidence'] ), __( 'Pro Cloud', 'site-assurance' ) );
			$this->feature_card( 'agency', __( 'Agency dashboard', 'site-assurance' ), __( 'Monitor client sites, assign incidents, and create branded reports that demonstrate maintenance value.', 'site-assurance' ), ! empty( $features['agency_dashboard'] ), __( 'Planned', 'site-assurance' ) );
			$this->feature_card( 'bell', __( 'Independent alerts', 'site-assurance' ), __( 'Receive cloud email notifications even when the WordPress website cannot send mail.', 'site-assurance' ), true, __( 'Included', 'site-assurance' ) );
			?>
		</div>
		<?php
		$this->page_end();
	}

	/** Convert a cloud access test status to administrator-facing copy. */
	private function cloud_access_status_label( $status ) {
		$labels = array(
			'verified'            => __( 'Cloud access verified', 'site-assurance' ),
			'verified_http_error' => __( 'Authentication succeeded; the website returned an HTTP error', 'site-assurance' ),
			'rejected'             => __( 'Authentication rejected', 'site-assurance' ),
			'authentication_failed' => __( 'Authentication rejected', 'site-assurance' ),
			'forbidden'            => __( 'Access forbidden after authentication', 'site-assurance' ),
			'access_forbidden'     => __( 'Access forbidden after authentication', 'site-assurance' ),
			'unreachable'          => __( 'Website could not be reached', 'site-assurance' ),
			'not_configured'       => __( 'Credentials are not configured', 'site-assurance' ),
		);
		$status = sanitize_key( (string) $status );
		return isset( $labels[ $status ] ) ? $labels[ $status ] : ucfirst( str_replace( '_', ' ', $status ) );
	}

	/** Convert a cloud uptime status to administrator-facing copy. */
	private function cloud_uptime_status_label( $status, $enabled = true ) {
		if ( ! $enabled ) {
			return __( 'Disabled', 'site-assurance' );
		}
		$labels = array(
			'healthy'   => __( 'Online', 'site-assurance' ),
			'passing'   => __( 'Online', 'site-assurance' ),
			'passed'    => __( 'Online', 'site-assurance' ),
			'suspected' => __( 'Possible outage', 'site-assurance' ),
			'failing'   => __( 'Unavailable', 'site-assurance' ),
			'failed'    => __( 'Unavailable', 'site-assurance' ),
			'open'      => __( 'Unavailable', 'site-assurance' ),
			'warning'   => __( 'Access needs attention', 'site-assurance' ),
			'pending'   => __( 'Waiting for first check', 'site-assurance' ),
		);
		$status = sanitize_key( (string) $status );
		return isset( $labels[ $status ] ) ? $labels[ $status ] : ( $status ? ucfirst( str_replace( '_', ' ', $status ) ) : __( 'Waiting for first check', 'site-assurance' ) );
	}

	/** Format an exact cloud timestamp with relative context. */
	private function format_cloud_timestamp( $value ) {
		$timestamp = $value ? strtotime( $value ) : 0;
		if ( ! $timestamp ) {
			return __( 'Not yet', 'site-assurance' );
		}
		$exact = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
		return sprintf(
			/* translators: 1: exact date and time, 2: relative time. */
			__( '%1$s (%2$s ago)', 'site-assurance' ),
			$exact,
			human_time_diff( $timestamp, time() )
		);
	}

	/** Whether a cloud monitor timestamp is materially older than its schedule. */
	private function cloud_check_is_overdue( $value, $interval_minutes ) {
		$timestamp = $value ? strtotime( $value ) : 0;
		if ( ! $timestamp ) {
			return true;
		}
		$grace_minutes = max( 15, absint( $interval_minutes ) * 3 );
		return ( time() - $timestamp ) > $grace_minutes * MINUTE_IN_SECONDS;
	}

	/** Format an ISO cloud timestamp for the WordPress administrator. */
	private function format_cloud_time( $value ) {
		$timestamp = $value ? strtotime( $value ) : 0;
		if ( ! $timestamp ) {
			return __( 'Not yet', 'site-assurance' );
		}
		return sprintf(
			/* translators: %s: human time difference. */
			__( '%s ago', 'site-assurance' ),
			human_time_diff( $timestamp, time() )
		);
	}

	/**
	 * Return the most serious status in one scan category.
	 *
	 * @param array|null $scan Scan.
	 * @param string     $category Category.
	 * @return string
	 */
	private function worst_status_for_category( $scan, $category ) {
		if ( ! is_array( $scan ) || empty( $scan['checks'] ) ) {
			return 'info';
		}
		$status = 'pass';
		$found  = false;
		foreach ( $scan['checks'] as $check ) {
			if ( empty( $check['category'] ) || $category !== $check['category'] ) {
				continue;
			}
			$found = true;
			if ( 'critical' === $check['status'] ) {
				return 'critical';
			}
			if ( 'warning' === $check['status'] ) {
				$status = 'warning';
			}
		}
		return $found ? $status : 'info';
	}

	/**
	 * Render one protected-function status row.
	 *
	 * @param array $row Row.
	 * @return void
	 */
	private function function_status_row( $row ) {
		$status = ! empty( $row['status'] ) && in_array( $row['status'], array( 'pass', 'warning', 'critical', 'info' ), true ) ? $row['status'] : 'info';
		?>
		<a class="siteassure-function-row" href="<?php echo esc_url( $row['url'] ); ?>"><span class="siteassure-status-icon siteassure-status-icon--<?php echo esc_attr( $status ); ?>"><?php echo wp_kses( $this->status_icon( $status ), SiteAssure_Utils::icon_allowed_html() ); ?></span><span><strong><?php echo esc_html( $row['label'] ); ?></strong><small><?php echo esc_html( $row['message'] ); ?></small></span><span class="siteassure-badge siteassure-badge--<?php echo esc_attr( $status ); ?>"><?php echo esc_html( SiteAssure_Utils::status_label( $status ) ); ?></span></a>
		<?php
	}

	/**
	 * Render one incident summary.
	 *
	 * @param array $incident Incident.
	 * @return void
	 */
	private function incident_row( $incident ) {
		$open       = 'open' === $incident['status'];
		$severity   = $open ? $incident['severity'] : 'pass';
		$triggers   = ! empty( $incident['context']['possible_triggers'] ) && is_array( $incident['context']['possible_triggers'] ) ? $incident['context']['possible_triggers'] : array();
		$event_date = $open ? $incident['opened_at'] : ( ! empty( $incident['resolved_at'] ) ? $incident['resolved_at'] : $incident['updated_at'] );
		$stoppable_plugins = $open ? $this->stoppable_incident_plugins( $incident ) : array();
		?>
		<div class="siteassure-incident-row"><span class="siteassure-status-icon siteassure-status-icon--<?php echo esc_attr( $severity ); ?>"><?php echo wp_kses( $this->status_icon( $severity ), SiteAssure_Utils::icon_allowed_html() ); ?></span><div><div class="siteassure-incident-row__title"><strong><?php echo esc_html( $incident['title'] ); ?></strong><span class="siteassure-badge siteassure-badge--<?php echo esc_attr( $severity ); ?>"><?php echo esc_html( $open ? __( 'Open', 'site-assurance' ) : __( 'Recovered', 'site-assurance' ) ); ?></span></div><p><?php echo esc_html( $incident['summary'] ); ?></p><?php if ( $triggers ) : ?><small><?php echo esc_html( sprintf( /* translators: %s: preceding activity event title. */ __( 'Possible preceding change: %s', 'site-assurance' ), $triggers[0]['title'] ) ); ?></small><?php endif; ?><time><?php echo esc_html( SiteAssure_Utils::format_date( $event_date ) ); ?></time><?php if ( $stoppable_plugins ) : ?><div class="siteassure-incident-row__actions"><?php foreach ( $stoppable_plugins as $plugin => $name ) : ?><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return window.confirm('<?php echo esc_js( sprintf( /* translators: %s: plugin name. */ __( 'Stop monitoring %s? The plugin itself will not be changed.', 'site-assurance' ), $name ) ); ?>');"><input type="hidden" name="action" value="siteassure_stop_monitoring_plugin"><input type="hidden" name="plugin_file" value="<?php echo esc_attr( $plugin ); ?>"><?php wp_nonce_field( 'siteassure_stop_monitoring_plugin' ); ?><button type="submit" class="siteassure-text-button siteassure-text-button--danger"><?php echo esc_html( sprintf( /* translators: %s: plugin name. */ __( 'Stop monitoring %s', 'site-assurance' ), $name ) ); ?></button></form><?php endforeach; ?></div><?php endif; ?></div></div>
		<?php
	}

	/** Return inactive or unavailable protected plugins represented by an incident. */
	private function stoppable_incident_plugins( $incident ) {
		$details = ! empty( $incident['context']['details'] ) && is_array( $incident['context']['details'] ) ? $incident['context']['details'] : array();
		$result  = ! empty( $details['result'] ) && is_array( $details['result'] ) ? $details['result'] : array();
		$files   = array();
		if ( ! empty( $result['plugin'] ) ) {
			$files[ sanitize_text_field( $result['plugin'] ) ] = ! empty( $result['title'] ) ? sanitize_text_field( $result['title'] ) : $this->capabilities->plugin_name( $result['plugin'] );
		}
		if ( ! empty( $result['capability']['required_plugins'] ) && is_array( $result['capability']['required_plugins'] ) ) {
			foreach ( $result['capability']['required_plugins'] as $plugin => $name ) {
				$files[ sanitize_text_field( $plugin ) ] = sanitize_text_field( $name );
			}
		}
		$settings  = SiteAssure_Utils::get_settings();
		$protected = array_fill_keys( (array) $settings['protected_plugins'], true );
		$active    = array();
		foreach ( $this->capabilities->get_plugin_inventory() as $plugin ) {
			if ( ! empty( $plugin['file'] ) && ! empty( $plugin['active'] ) ) {
				$active[ $plugin['file'] ] = true;
			}
		}
		return array_filter( $files, static function ( $name, $plugin ) use ( $protected, $active ) {
			return isset( $protected[ $plugin ] ) && ! isset( $active[ $plugin ] );
		}, ARRAY_FILTER_USE_BOTH );
	}

	/**
	 * Page wrapper start.
	 *
	 * @param string $title Title.
	 * @param string $description Description.
	 * @param bool   $scan_button Show scan button.
	 * @param bool   $cloud_button Show cloud application button.
	 * @return void
	 */
	private function page_start( $title, $description, $scan_button = false, $cloud_button = false ) {
		?>
		<div class="wrap siteassure-app">
			<div class="siteassure-topbar">
				<div class="siteassure-brand"><span class="siteassure-brand__mark"><?php echo wp_kses( $this->icon( 'shield', 22 ), SiteAssure_Utils::icon_allowed_html() ); ?></span><span><strong><?php esc_html_e( 'SiteAssure', 'site-assurance' ); ?></strong><small><?php esc_html_e( 'Local monitor', 'site-assurance' ); ?></small></span></div>
				<div class="siteassure-topbar__meta"><span class="siteassure-version">v<?php echo esc_html( SITEASSURE_VERSION ); ?></span></div>
			</div>
			<header class="siteassure-page-header">
				<div><h1><?php echo esc_html( $title ); ?></h1><p><?php echo esc_html( $description ); ?></p></div>
				<?php if ( $scan_button || $cloud_button ) : ?>
					<div class="siteassure-page-header__actions">
						<?php if ( $cloud_button ) : ?>
							<?php if ( $this->cloud->is_connected() ) : ?>
								<a class="siteassure-button siteassure-button--secondary" href="<?php echo esc_url( $this->cloud->customer_site_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php echo wp_kses( $this->icon( 'cloud', 17 ), SiteAssure_Utils::icon_allowed_html() ); ?><?php esc_html_e( 'Open Cloud Dashboard', 'site-assurance' ); ?></a>
							<?php else : ?>
								<a class="siteassure-button siteassure-button--secondary" href="<?php echo esc_url( admin_url( 'admin.php?page=site-assurance-cloud' ) ); ?>"><?php echo wp_kses( $this->icon( 'cloud', 17 ), SiteAssure_Utils::icon_allowed_html() ); ?><?php esc_html_e( 'Connect Free Cloud', 'site-assurance' ); ?></a>
							<?php endif; ?>
						<?php endif; ?>
						<?php if ( $scan_button ) : ?><button type="button" class="siteassure-button siteassure-button--primary siteassure-run-scan"><?php echo wp_kses( $this->icon( 'scan', 17 ), SiteAssure_Utils::icon_allowed_html() ); ?><?php esc_html_e( 'Run assurance scan', 'site-assurance' ); ?></button><?php endif; ?>
					</div>
				<?php endif; ?>
			</header>
			<?php $this->scan_overlay(); ?>
			<?php $this->cloud_connection_overlay(); ?>
		<?php
	}

	/**
	 * Page wrapper end.
	 *
	 * @return void
	 */
	private function page_end() {
		?>
		</div>
		<?php
	}

	/**
	 * Scan overlay markup.
	 *
	 * @return void
	 */
	private function scan_overlay() {
		?>
		<div class="siteassure-scan-overlay" hidden>
			<div class="siteassure-scan-dialog" role="status" aria-live="polite">
				<div class="siteassure-scan-animation"><span></span><span></span><span></span><div><?php echo wp_kses( $this->icon( 'shield', 30 ), SiteAssure_Utils::icon_allowed_html() ); ?></div></div>
				<h2><?php esc_html_e( 'Running assurance checks…', 'site-assurance' ); ?></h2>
				<p data-scan-step><?php esc_html_e( 'Checking the WordPress environment and recent errors.', 'site-assurance' ); ?></p>
				<div class="siteassure-progress"><span></span></div>
			</div>
		</div>
		<?php
	}

	/**
	 * Cloud connection progress modal.
	 *
	 * @return void
	 */
	private function cloud_connection_overlay() {
		?>
		<div class="siteassure-cloud-connection-overlay" data-siteassure-cloud-connection-overlay hidden aria-hidden="true">
			<div class="siteassure-cloud-connection-dialog" role="dialog" aria-modal="true" aria-labelledby="siteassure-cloud-connection-title" tabindex="-1">
				<div class="siteassure-scan-animation" aria-hidden="true"><span></span><span></span><span></span><div><?php echo wp_kses( $this->icon( 'cloud', 30 ), SiteAssure_Utils::icon_allowed_html() ); ?></div></div>
				<h2 id="siteassure-cloud-connection-title"><?php esc_html_e( 'Connecting to SiteAssure Cloud…', 'site-assurance' ); ?></h2>
				<p><?php esc_html_e( 'Verifying your code and securely connecting this website. Keep this page open for a moment.', 'site-assurance' ); ?></p>
				<div class="siteassure-progress" aria-hidden="true"><span></span></div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render a stat card.
	 *
	 * @param string     $label Label.
	 * @param int|string $value Value.
	 * @param string     $tone Tone.
	 * @param string     $icon Icon.
	 * @return void
	 */
	private function stat_card( $label, $value, $tone, $icon ) {
		?>
		<div class="siteassure-stat-card siteassure-card"><span class="siteassure-stat-card__icon siteassure-stat-card__icon--<?php echo esc_attr( $tone ); ?>"><?php echo wp_kses( $this->icon( $icon, 20 ), SiteAssure_Utils::icon_allowed_html() ); ?></span><div><strong><?php echo esc_html( $value ); ?></strong><span><?php echo esc_html( $label ); ?></span></div></div>
		<?php
	}

	/**
	 * Render an issue row.
	 *
	 * @param array $issue Issue.
	 * @return void
	 */
	private function issue_row( $issue ) {
		?>
		<div class="siteassure-issue-row"><span class="siteassure-status-icon siteassure-status-icon--<?php echo esc_attr( $issue['status'] ); ?>"><?php echo wp_kses( $this->status_icon( $issue['status'] ), SiteAssure_Utils::icon_allowed_html() ); ?></span><div><strong><?php echo esc_html( $issue['title'] ); ?></strong><p><?php echo esc_html( $issue['message'] ); ?></p></div><span class="siteassure-badge siteassure-badge--<?php echo esc_attr( $issue['status'] ); ?>"><?php echo esc_html( SiteAssure_Utils::status_label( $issue['status'] ) ); ?></span></div>
		<?php
	}

	/**
	 * Render timeline event.
	 *
	 * @param array $event Event.
	 * @return void
	 */
	private function event_row( $event ) {
		?>
		<div class="siteassure-timeline__row"><span class="siteassure-timeline__dot siteassure-timeline__dot--<?php echo esc_attr( $event['severity'] ); ?>"></span><div><strong><?php echo esc_html( $event['title'] ); ?></strong><p><?php echo esc_html( $event['message'] ); ?></p></div><time title="<?php echo esc_attr( $event['created_at'] ); ?>"><?php echo esc_html( SiteAssure_Utils::format_date( $event['created_at'] ) ); ?></time></div>
		<?php
	}

	/**
	 * Empty state.
	 *
	 * @param string $icon Icon.
	 * @param string $title Title.
	 * @param string $description Description.
	 * @param string $tone Tone.
	 * @return void
	 */
	private function empty_state( $icon, $title, $description, $tone = 'neutral' ) {
		?>
		<div class="siteassure-empty siteassure-empty--<?php echo esc_attr( $tone ); ?>"><span><?php echo wp_kses( $this->icon( $icon, 25 ), SiteAssure_Utils::icon_allowed_html() ); ?></span><h3><?php echo esc_html( $title ); ?></h3><p><?php echo esc_html( $description ); ?></p></div>
		<?php
	}

	/**
	 * Render a critical page repeater row.
	 *
	 * @param int   $index Index.
	 * @param array $page Page.
	 * @return void
	 */
	private function page_repeater_row( $index, $page ) {
		?>
		<div class="siteassure-repeater__row" data-page-row><input type="text" name="critical_pages[<?php echo esc_attr( $index ); ?>][label]" value="<?php echo esc_attr( $page['label'] ); ?>" placeholder="<?php esc_attr_e( 'Page name', 'site-assurance' ); ?>"><input type="url" name="critical_pages[<?php echo esc_attr( $index ); ?>][url]" value="<?php echo esc_attr( $page['url'] ); ?>" placeholder="https://example.com/important-page/"><input type="hidden" name="critical_pages[<?php echo esc_attr( $index ); ?>][post_id]" value="<?php echo esc_attr( absint( isset( $page['post_id'] ) ? $page['post_id'] : 0 ) ); ?>"><button type="button" class="siteassure-icon-button" data-remove-page aria-label="<?php esc_attr_e( 'Remove page', 'site-assurance' ); ?>"><?php echo wp_kses( $this->icon( 'trash', 17 ), SiteAssure_Utils::icon_allowed_html() ); ?></button></div>
		<?php
	}

	/**
	 * Render check details.
	 *
	 * @param array $check Check.
	 * @return void
	 */
	private function render_check_details( $check ) {
		if ( empty( $check['details'] ) ) {
			echo '<p class="siteassure-muted">' . esc_html__( 'No additional evidence was recorded for this check.', 'site-assurance' ) . '</p>';
			return;
		}

		$details = $check['details'];

		if ( ! empty( $details['url'] ) ) {
			echo '<a class="siteassure-detail-link" href="' . esc_url( $details['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $details['url'] ) . wp_kses( $this->icon( 'external', 14 ), SiteAssure_Utils::icon_allowed_html() ) . '</a>';
		}

		if ( ! empty( $details['setting_url'] ) ) {
			$settings_label = 'permalinks' === ( $check['id'] ?? '' ) ? __( 'Review WordPress Permalink settings', 'site-assurance' ) : __( 'Review WordPress Reading settings', 'site-assurance' );
			echo '<a class="siteassure-detail-link" href="' . esc_url( $details['setting_url'] ) . '">' . esc_html( $settings_label ) . wp_kses( $this->icon( 'external', 14 ), SiteAssure_Utils::icon_allowed_html() ) . '</a>';
		}

		if ( 'permalinks' === ( $check['id'] ?? '' ) && ! empty( $details['changed'] ) && ! empty( $details['current_structure'] ) ) {
			echo '<form class="siteassure-detail-action" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="siteassure_accept_permalink_baseline">';
			echo '<input type="hidden" name="permalink_revision" value="' . esc_attr( hash( 'sha256', (string) $details['current_structure'] ) ) . '">';
			wp_nonce_field( 'siteassure_accept_permalink_baseline' );
			echo '<button class="siteassure-button siteassure-button--secondary" type="submit">' . esc_html__( 'Accept current permalink structure', 'site-assurance' ) . '</button>';
			echo '<p class="siteassure-muted">' . esc_html__( 'Use this only if the permalink change was intentional. Future scans will compare against the accepted structure.', 'site-assurance' ) . '</p></form>';
		}

		if ( ! empty( $details['expected_redirect'] ) && 'empty_cart_to_cart' === $details['expected_redirect'] ) {
			echo '<div class="siteassure-mini-table">';
			echo '<div><span><strong>' . esc_html__( 'Checkout behaviour', 'site-assurance' ) . '</strong><small>' . esc_html__( 'WooCommerce sends an empty checkout session back to the cart until a product is added.', 'site-assurance' ) . '</small></span><span>' . esc_html__( 'Expected redirect', 'site-assurance' ) . '</span></div>';
			if ( ! empty( $details['final_url'] ) ) {
				echo '<div><span><strong>' . esc_html__( 'Redirected to', 'site-assurance' ) . '</strong><small>' . esc_html__( 'Final URL returned during this scan.', 'site-assurance' ) . '</small></span><span><a href="' . esc_url( $details['final_url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $details['final_url'] ) . '</a></span></div>';
			}
			echo '</div>';
		}

		if ( array_key_exists( 'word_count', $details ) ) {
			$source_text = ! empty( $details['content_source'] )
				? sanitize_text_field( str_replace( '-', ' ', $details['content_source'] ) )
				: __( 'Response body', 'site-assurance' );

			echo '<div class="siteassure-mini-table">';
			echo '<div><span><strong>' . esc_html__( 'Primary content words', 'site-assurance' ) . '</strong><small>' . esc_html__( 'Global header, navigation, footer, forms, and scripts are excluded.', 'site-assurance' ) . '</small></span><span>' . esc_html( absint( $details['word_count'] ) ) . '</span></div>';
			if ( isset( $details['baseline_word_count'] ) ) {
				echo '<div><span><strong>' . esc_html__( 'Accepted baseline', 'site-assurance' ) . '</strong><small>' . esc_html__( 'Content warnings are based on a substantial drop from this page-specific baseline.', 'site-assurance' ) . '</small></span><span>' . esc_html( absint( $details['baseline_word_count'] ) ) . '</span></div>';
			}
			echo '<div><span><strong>' . esc_html__( 'Content region', 'site-assurance' ) . '</strong><small>' . esc_html__( 'The region used for the content-health check.', 'site-assurance' ) . '</small></span><span>' . esc_html( ucwords( $source_text ) ) . '</span></div>';
			if ( ! empty( $details['builder_artifacts'] ) && is_array( $details['builder_artifacts'] ) ) {
				$builder_text = implode( ', ', array_map( 'sanitize_text_field', $details['builder_artifacts'] ) );
				echo '<div><span><strong>' . esc_html__( 'Visible builder markup', 'site-assurance' ) . '</strong><small>' . esc_html__( 'Unprocessed builder shortcodes visible in the page response.', 'site-assurance' ) . '</small></span><span>' . esc_html( $builder_text ) . '</span></div>';
			}
			if ( empty( $details['sitewide_noindex'] ) ) {
				echo '<div><span><strong>' . esc_html__( 'Search indexing', 'site-assurance' ) . '</strong><small>' . esc_html__( 'Shown for context only; noindex does not create an assurance warning.', 'site-assurance' ) . '</small></span><span>' . ( ! empty( $details['noindex'] ) ? esc_html__( 'Noindex', 'site-assurance' ) : esc_html__( 'Indexable', 'site-assurance' ) ) . '</span></div>';
			}
			echo '</div>';
			if ( ! empty( $details['content_baseline_warning'] ) && ! empty( $details['url'] ) ) {
				echo '<form class="siteassure-detail-action" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				echo '<input type="hidden" name="action" value="siteassure_accept_page_content_baseline">';
				echo '<input type="hidden" name="page_url" value="' . esc_attr( $details['url'] ) . '">';
				echo '<input type="hidden" name="word_count" value="' . esc_attr( absint( $details['word_count'] ) ) . '">';
				wp_nonce_field( 'siteassure_accept_page_content_baseline' );
				echo '<button class="siteassure-button siteassure-button--secondary" type="submit">' . esc_html__( 'Accept current content as baseline', 'site-assurance' ) . '</button>';
				echo '<p class="siteassure-muted">' . esc_html__( 'Use this when the shorter content is intentional. Future scans will compare against the accepted count.', 'site-assurance' ) . '</p>';
				echo '</form>';
			}
		}

		if ( ! empty( $details['gateways'] ) && is_array( $details['gateways'] ) ) {
			echo '<div class="siteassure-mini-table">';
			foreach ( $details['gateways'] as $gateway ) {
				echo '<div><span><strong>' . esc_html( $gateway['title'] ?: $gateway['method_title'] ) . '</strong><small>' . esc_html( $gateway['id'] ) . '</small></span><span class="siteassure-badge siteassure-badge--' . ( $gateway['enabled'] ? 'pass' : 'warning' ) . '">' . ( $gateway['enabled'] ? esc_html__( 'Enabled', 'site-assurance' ) : esc_html__( 'Disabled', 'site-assurance' ) ) . '</span></div>';
			}
			echo '</div>';
		}

		if ( ! empty( $details['antispam'] ) && is_array( $details['antispam'] ) ) {
			echo '<div class="siteassure-mini-table">';
			foreach ( $details['antispam'] as $integration ) {
				$tone = isset( $integration['tone'] ) && in_array( $integration['tone'], array( 'pass', 'warning', 'critical', 'info' ), true ) ? $integration['tone'] : 'info';
				echo '<div><span><strong>' . esc_html( $integration['name'] ) . '</strong><small>' . esc_html( $integration['scope'] ) . ' — ' . esc_html( $integration['message'] ) . '</small></span><span class="siteassure-badge siteassure-badge--' . esc_attr( $tone ) . '">' . esc_html( $integration['status'] ) . '</span></div>';
			}
			echo '</div>';
		}


		if ( ! empty( $details['challenge'] ) && is_array( $details['challenge'] ) ) {
			echo '<div class="siteassure-mini-table">';
			foreach ( $details['challenge'] as $challenge ) {
				$tone = isset( $challenge['status'] ) && in_array( $challenge['status'], array( 'pass', 'warning', 'critical', 'info', 'neutral' ), true ) ? $challenge['status'] : 'info';
				echo '<div><span><strong>' . esc_html( $challenge['name'] ) . '</strong><small>' . esc_html( $challenge['message'] ) . '</small></span><span class="siteassure-badge siteassure-badge--' . esc_attr( $tone ) . '">' . esc_html( isset( $challenge['label'] ) ? $challenge['label'] : SiteAssure_Utils::status_label( $tone ) ) . '</span></div>';
			}
			echo '</div>';
		}

		if ( ! empty( $details['systems'] ) && is_array( $details['systems'] ) ) {
			echo '<div class="siteassure-mini-table">';
			foreach ( $details['systems'] as $system ) {
				$configured = array_key_exists( 'configured_forms', $system ) ? $system['configured_forms'] : ( isset( $system['forms'] ) ? absint( $system['forms'] ) : null );
				$references = isset( $system['content_references'] ) ? absint( $system['content_references'] ) : 0;
				$count_text = null === $configured
					? __( 'Saved total unavailable', 'site-assurance' )
					: sprintf( /* translators: %d: form count. */ _n( '%d form configured', '%d forms configured', $configured, 'site-assurance' ), $configured );
				$reference_text = sprintf( /* translators: %d: content placement count. */ _n( '%d published reference', '%d content placements', $references, 'site-assurance' ), $references );

				echo '<div><span><strong>' . esc_html( $system['name'] ) . '</strong><small>' . esc_html( $system['plugin'] ) . '</small></span><span class="siteassure-form-counts"><strong>' . esc_html( $count_text ) . '</strong><small>' . esc_html( $reference_text ) . '</small></span></div>';
			}
			echo '</div>';
		}

		if ( ! empty( $details['forms'] ) && is_array( $details['forms'] ) ) {
			echo '<div class="siteassure-mini-table">';
			foreach ( $details['forms'] as $form ) {
				$health = isset( $form['health'] ) ? sanitize_key( $form['health'] ) : 'info';
				echo '<div><span><strong>' . esc_html( isset( $form['title'] ) ? $form['title'] : __( 'Contact form', 'site-assurance' ) ) . '</strong><small>' . esc_html( isset( $form['summary'] ) ? $form['summary'] : '' ) . '</small></span><span class="siteassure-badge siteassure-badge--' . esc_attr( $health ) . '">' . esc_html( SiteAssure_Utils::status_label( $health ) ) . '</span></div>';
			}
			echo '</div>';
		}

		if ( ! empty( $details['events'] ) && is_array( $details['events'] ) ) {
			echo '<div class="siteassure-mini-table">';
			foreach ( array_slice( $details['events'], 0, 5 ) as $event ) {
				echo '<div><span><strong>' . esc_html( $event['title'] ) . '</strong><small>' . esc_html( $event['message'] ) . '</small></span><span>' . esc_html( SiteAssure_Utils::format_date( $event['created_at'] ) ) . '</span></div>';
			}
			echo '</div>';
		}
	}

	/**
	 * Feature card.
	 *
	 * @param string $icon Icon.
	 * @param string $title Title.
	 * @param string $description Description.
	 * @return void
	 */
	private function feature_card( $icon, $title, $description, $included = true, $plan_label = '' ) {
		?>
		<div class="siteassure-feature-card siteassure-card <?php echo $included ? '' : 'is-locked'; ?>"><span><?php echo wp_kses( $this->icon( $icon, 22 ), SiteAssure_Utils::icon_allowed_html() ); ?></span><?php if ( $plan_label ) : ?><small class="siteassure-feature-plan"><?php echo esc_html( $plan_label ); ?></small><?php endif; ?><h3><?php echo esc_html( $title ); ?></h3><p><?php echo esc_html( $description ); ?></p></div>
		<?php
	}

	/**
	 * Plan preview card.
	 *
	 * @param string $name Name.
	 * @param string $subtitle Subtitle.
	 * @param array  $features Features.
	 * @param bool   $featured Featured.
	 * @return void
	 */
	private function plan_card( $name, $subtitle, $features, $featured ) {
		?>
		<div class="siteassure-plan-card <?php echo $featured ? 'is-featured' : ''; ?>"><?php if ( $featured ) : ?><span class="siteassure-plan-card__label"><?php esc_html_e( 'Most popular', 'site-assurance' ); ?></span><?php endif; ?><h3><?php echo esc_html( $name ); ?></h3><p><?php echo esc_html( $subtitle ); ?></p><ul><?php foreach ( $features as $feature ) : ?><li><?php echo wp_kses( $this->icon( 'check', 15 ), SiteAssure_Utils::icon_allowed_html() ); ?><?php echo esc_html( $feature ); ?></li><?php endforeach; ?></ul><button type="button" class="siteassure-button <?php echo $featured ? 'siteassure-button--primary' : 'siteassure-button--secondary'; ?>" disabled><?php echo 'Free' === $name ? esc_html__( 'Current plan', 'site-assurance' ) : esc_html__( 'Coming soon', 'site-assurance' ); ?></button></div>
		<?php
	}

	/**
	 * Updated notice.
	 *
	 * @return void
	 */
	private function updated_notice() {
		$notice = $this->get_settings_notice();
		if ( $notice ) {
			$status = 'error' === $notice['type'] ? 'critical' : 'pass';
			?>
			<div class="siteassure-inline-notice siteassure-inline-notice--<?php echo esc_attr( $status ); ?> siteassure-section-card--spaced">
				<?php echo wp_kses( $this->status_icon( $status ), SiteAssure_Utils::icon_allowed_html() ); ?>
				<div><strong><?php echo esc_html( 'error' === $notice['type'] ? __( 'Settings need attention', 'site-assurance' ) : __( 'Settings updated', 'site-assurance' ) ); ?></strong><p><?php echo esc_html( $notice['message'] ); ?></p></div>
			</div>
			<?php
		} elseif ( isset( $_GET['updated'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			?>
			<div class="siteassure-toast siteassure-toast--success"><?php echo wp_kses( $this->icon( 'check', 17 ), SiteAssure_Utils::icon_allowed_html() ); ?><span><?php esc_html_e( 'Settings saved successfully.', 'site-assurance' ); ?></span></div>
			<?php
		}
	}


	/**
	 * Normalize stored scan results against settings that are authoritative now.
	 *
	 * Older scan rows can remain visible after a plugin update. Search visibility is
	 * a live WordPress setting, so the diagnostic screen should never repeat a
	 * sitewide noindex condition on every page merely because the stored scan was
	 * produced by an earlier SiteAssure version.
	 *
	 * @param array|null $latest Latest stored scan.
	 * @return array|null
	 */
	private function normalize_latest_scan( $latest ) {
		if ( ! is_array( $latest ) || empty( $latest['checks'] ) || ! is_array( $latest['checks'] ) ) {
			return $latest;
		}

		$sitewide_noindex = '0' === (string) get_option( 'blog_public', '1' );
		$checks           = array();
		$visibility_found = false;

		foreach ( $latest['checks'] as $check ) {
			if ( empty( $check['id'] ) ) {
				continue;
			}

			if ( 'sitewide_search_visibility' === $check['id'] ) {
				$checks[]          = $this->live_search_visibility_check( $sitewide_noindex );
				$visibility_found = true;
				continue;
			}

			if ( isset( $check['category'] ) && 'pages' === $check['category'] ) {
				$check = $this->suppress_page_noindex_finding( $check, $sitewide_noindex );
			}

			$checks[] = $check;
		}

		if ( ! $visibility_found ) {
			array_unshift( $checks, $this->live_search_visibility_check( $sitewide_noindex ) );
		}

		$latest['checks'] = $checks;
		$latest           = $this->recalculate_scan_summary( $latest );

		return $latest;
	}

	/**
	 * Build the live sitewide search visibility diagnostic.
	 *
	 * @param bool $sitewide_noindex Whether WordPress discourages indexing.
	 * @return array
	 */
	private function live_search_visibility_check( $sitewide_noindex ) {
		$protected_staging = SiteAssure_Utils::has_site_access_credentials();
		$status            = $sitewide_noindex ? ( $protected_staging ? 'info' : 'warning' ) : 'pass';
		return array(
			'id'       => 'sitewide_search_visibility',
			'category' => 'site',
			'status'   => $status,
			'title'    => __( 'Sitewide search engine visibility', 'site-assurance' ),
			'message'  => $sitewide_noindex
				? ( $protected_staging
					? __( 'WordPress discourages search indexing, which is expected for this HTTP-authenticated staging site.', 'site-assurance' )
					: __( 'WordPress is configured to discourage search engines from indexing the entire site. Confirm this is intentional.', 'site-assurance' ) )
				: __( 'WordPress is configured to allow search engines to index the site.', 'site-assurance' ),
			'details'  => array(
				'setting_url'       => admin_url( 'options-reading.php' ),
				'blog_public'       => $sitewide_noindex ? 0 : 1,
				'protected_staging' => $protected_staging,
			),
		);
	}

	/**
	 * Remove legacy noindex warnings from stored page checks. Noindex is useful context for landing, cart, checkout, account, and staging pages, but it is not a functionality failure.
	 *
	 * @param array $check Stored page check.
	 * @return array
	 */
	private function suppress_page_noindex_finding( $check, $sitewide_noindex = false ) {
		$details = ! empty( $check['details'] ) && is_array( $check['details'] ) ? $check['details'] : array();
		$message = isset( $check['message'] ) ? (string) $check['message'] : '';
		$noindex = ! empty( $details['noindex'] ) || false !== stripos( $message, 'noindex' );

		if ( ! $noindex || ( isset( $check['status'] ) && 'critical' === $check['status'] ) ) {
			return $check;
		}

		$details['sitewide_noindex']    = (bool) $sitewide_noindex;
		$details['noindex']             = true;
		$details['noindex_informational'] = true;
		$findings                    = array();

		if ( ! empty( $details['findings'] ) && is_array( $details['findings'] ) ) {
			foreach ( $details['findings'] as $finding ) {
				if ( false === stripos( (string) $finding, 'noindex' ) ) {
					$findings[] = sanitize_text_field( $finding );
				}
			}
		}

		$details['findings'] = $findings;
		$check['details']     = $details;

		if ( $findings ) {
			$check['status']  = 'warning';
			$check['message'] = 1 === count( $findings )
				? $findings[0]
				: sprintf(
					/* translators: 1: finding count, 2: semicolon-separated findings. */
					__( 'The page loaded with %1$d findings: %2$s', 'site-assurance' ),
					count( $findings ),
					implode( ' ', $findings )
				);
			return $check;
		}

		$http             = isset( $details['http'] ) ? absint( $details['http'] ) : 0;
		$check['status']  = 'pass';
		$check['message'] = $http
			? sprintf(
				/* translators: %d: HTTP status code. */
				__( 'The page returned HTTP %d.', 'site-assurance' ),
				$http
			)
			: __( 'The page loaded successfully.', 'site-assurance' );

		return $check;
	}

	/**
	 * Recalculate counts and score after display-time normalization.
	 *
	 * @param array $scan Scan payload.
	 * @return array
	 */
	private function recalculate_scan_summary( $scan ) {
		$counts = array(
			'pass'     => 0,
			'warning'  => 0,
			'critical' => 0,
			'info'     => 0,
		);

		foreach ( $scan['checks'] as $check ) {
			$status = isset( $check['status'] ) ? sanitize_key( $check['status'] ) : 'info';
			if ( isset( $counts[ $status ] ) ) {
				++$counts[ $status ];
			}
		}

		$scan['counts'] = $counts;
		$scan['score']  = max( 0, 100 - ( $counts['critical'] * 18 ) - ( $counts['warning'] * 7 ) );
		$scan['status'] = $counts['critical'] ? 'critical' : ( $counts['warning'] ? 'warning' : 'pass' );

		return $scan;
	}

	/** Return the complete score calculated from the available local checks. */
	private function display_score( $score ) {
		return max( 0, min( 100, absint( $score ) ) );
	}

	/** Explain a score cap applied by the connected cloud plan. */
	private function cloud_score_limit_message( $score ) {
		$components = is_array( $score ) && isset( $score['plan_limited_components'] ) && is_array( $score['plan_limited_components'] ) ? $score['plan_limited_components'] : array();
		$has_woocommerce = false;
		foreach ( $components as $component ) {
			if ( is_scalar( $component ) && 'woocommerce' === sanitize_key( (string) $component ) ) {
				$has_woocommerce = true;
				break;
			}
		}
		if ( $has_woocommerce ) {
			return __( 'Full WooCommerce journey validation is available with Pro Commerce.', 'site-assurance' );
		}
		return __( 'The cloud score is limited until all independent monitoring features for this website are included.', 'site-assurance' );
	}

	/** Headline for the score calculated from independent cloud checks. */
	private function cloud_score_heading( $score ) {
		$score = absint( $score );
		if ( $score >= 90 ) {
			return __( 'Cloud checks look healthy', 'site-assurance' );
		}
		if ( $score >= 70 ) {
			return __( 'A few cloud checks need attention', 'site-assurance' );
		}
		return __( 'Cloud checks found business-critical issues', 'site-assurance' );
	}

	/** Describe coverage and limitations for the cloud-authoritative score. */
	private function cloud_score_description( $score ) {
		if ( ! is_array( $score ) || empty( $score['total'] ) ) {
			return __( 'Cloud checks are still being collected.', 'site-assurance' );
		}
		$issues = array();
		foreach ( isset( $score['component_results'] ) ? (array) $score['component_results'] : array() as $component ) {
			if ( ! is_array( $component ) || ! isset( $component['score'] ) || $component['score'] >= 100 ) continue;
			$label = ! empty( $component['label'] ) ? $component['label'] : $component['monitor_key'];
			$issues[] = sanitize_text_field( $label );
		}
		foreach ( array( 'plugin_findings', 'uncovered_incidents' ) as $field ) {
			foreach ( isset( $score[ $field ] ) ? (array) $score[ $field ] : array() as $issue ) {
				if ( is_array( $issue ) && ! empty( $issue['summary'] ) ) $issues[] = sanitize_text_field( $issue['summary'] );
			}
		}
		if ( ! empty( $score['performance_penalty'] ) ) $issues[] = __( 'Slow response time', 'site-assurance' );
		$issues = array_slice( array_unique( array_filter( $issues ) ), 0, 8 );
		if ( $issues ) {
			$description = sprintf( /* translators: %s: semicolon-separated issue descriptions. */ __( 'Issues affecting the score: %s.', 'site-assurance' ), implode( '; ', $issues ) );
		} elseif ( absint( isset( $score['completed'] ) ? $score['completed'] : 0 ) < absint( $score['total'] ) ) {
			$description = __( 'Some cloud checks are still pending.', 'site-assurance' );
		} else {
			$description = __( 'No issues are affecting the score.', 'site-assurance' );
		}
		if ( isset( $score['score_cap'] ) && is_numeric( $score['score_cap'] ) && absint( $score['score_cap'] ) < 100 ) {
			$description .= ' ' . $this->cloud_score_limit_message( $score );
		}
		return $description;
	}

	/**
	 * Score headline.
	 *
	 * @param int $score Score.
	 * @return string
	 */
	private function score_heading( $score ) {
		if ( $score >= 90 ) {
			return __( 'Your local checks look healthy', 'site-assurance' );
		}
		if ( $score >= 70 ) {
			return __( 'A few items need attention', 'site-assurance' );
		}
		return __( 'Business-critical issues detected', 'site-assurance' );
	}

	/**
	 * Score description.
	 *
	 * @param array $latest Latest scan.
	 * @return string
	 */
	private function score_description( $latest ) {
		$description = '';
		if ( $latest['counts']['critical'] ) {
			$description = sprintf(
				/* translators: %d: critical issue count. */
				_n( '%d critical issue may affect leads or sales.', '%d critical issues may affect leads or sales.', $latest['counts']['critical'], 'site-assurance' ),
				$latest['counts']['critical']
			);
		} elseif ( $latest['counts']['warning'] ) {
			$description = sprintf(
				/* translators: %d: warning count. */
				_n( '%d warning should be reviewed.', '%d warnings should be reviewed.', $latest['counts']['warning'], 'site-assurance' ),
				$latest['counts']['warning']
			);
		} else {
			$description = __( 'No local warning or critical conditions were found.', 'site-assurance' );
		}
		return $description;
	}

	/**
	 * Status icon.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	private function status_icon( $status ) {
		if ( 'pass' === $status ) {
			return wp_kses( $this->icon( 'check', 16 ), SiteAssure_Utils::icon_allowed_html() );
		}
		if ( 'critical' === $status ) {
			return wp_kses( $this->icon( 'alert', 16 ), SiteAssure_Utils::icon_allowed_html() );
		}
		if ( 'warning' === $status ) {
			return wp_kses( $this->icon( 'warning', 16 ), SiteAssure_Utils::icon_allowed_html() );
		}
		return wp_kses( $this->icon( 'info', 16 ), SiteAssure_Utils::icon_allowed_html() );
	}

	/**
	 * Detect server-level HTTP Basic Authentication on the current admin request.
	 *
	 * Some hosts bypass authentication for loopback requests from the same server,
	 * so the onboarding homepage request can return 200 even though external
	 * visitors receive a login challenge.
	 *
	 * @return bool
	 */
	private function current_request_uses_http_basic_auth() {
		$auth_type = isset( $_SERVER['AUTH_TYPE'] ) && is_string( $_SERVER['AUTH_TYPE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['AUTH_TYPE'] ) ) : '';
		if ( 'basic' === strtolower( trim( $auth_type ) ) ) {
			return true;
		}
		foreach ( array( 'PHP_AUTH_USER', 'REMOTE_USER' ) as $key ) {
			$value = isset( $_SERVER[ $key ] ) && is_string( $_SERVER[ $key ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) : '';
			if ( '' !== $value ) {
				return true;
			}
		}
		foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION' ) as $key ) {
			$value = isset( $_SERVER[ $key ] ) && is_string( $_SERVER[ $key ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) : '';
			if ( preg_match( '/^Basic [A-Za-z0-9+\/=]+$/iD', trim( $value ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Inline SVG icon library.
	 *
	 * @param string $name Icon name.
	 * @param int    $size Size.
	 * @return string
	 */
	private function icon( $name, $size = 18 ) {
		$paths = array(
			'shield'   => '<path d="M12 2.5 20 6v5.3c0 5.1-3.2 8.7-8 10.2-4.8-1.5-8-5.1-8-10.2V6l8-3.5Z"/><path d="m8.8 12 2.1 2.1 4.5-5"/>',
			'scan'     => '<path d="M8 3H5a2 2 0 0 0-2 2v3M16 3h3a2 2 0 0 1 2 2v3M8 21H5a2 2 0 0 1-2-2v-3M16 21h3a2 2 0 0 0 2-2v-3"/><path d="M8 12h8M12 8v8"/>',
			'pulse'    => '<path d="M3 12h4l2-5 4 10 2-5h6"/>',
			'cloud'    => '<path d="M17.5 19H7a5 5 0 1 1 1-9.9A6 6 0 0 1 19.5 11 4 4 0 0 1 17.5 19Z"/>',
			'arrow'    => '<path d="M5 12h14M13 6l6 6-6 6"/>',
			'alert'    => '<circle cx="12" cy="12" r="9"/><path d="M12 7v6M12 17h.01"/>',
			'warning'  => '<path d="m12 3 10 18H2L12 3Z"/><path d="M12 9v5M12 17h.01"/>',
			'pages'    => '<path d="M7 3h10a2 2 0 0 1 2 2v14H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z"/><path d="M9 8h6M9 12h6M9 16h4"/>',
			'card'     => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 10h18M7 15h3"/>',
			'check'    => '<path d="m5 12 4 4L19 6"/>',
			'activity' => '<path d="M3 12h4l2-4 4 8 2-4h6"/>',
			'chevron'  => '<path d="m9 18 6-6-6-6"/>',
			'external' => '<path d="M14 3h7v7M10 14 21 3"/><path d="M21 14v5a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5"/>',
			'download' => '<path d="M12 3v12M7 10l5 5 5-5"/><path d="M5 21h14"/>',
			'plus'     => '<path d="M12 5v14M5 12h14"/>',
			'edit'     => '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L8 18l-4 1 1-4Z"/>',
			'profiles' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.9M16 3.1a4 4 0 0 1 0 7.8"/>',
			'trash'    => '<path d="M3 6h18M8 6V4h8v2M19 6l-1 15H6L5 6M10 11v5M14 11v5"/>',
			'info'     => '<circle cx="12" cy="12" r="9"/><path d="M12 11v6M12 7h.01"/>',
			'bell'     => '<path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/>',
			'mail'     => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/>',
			'database' => '<ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v6c0 1.7 3.6 3 8 3s8-1.3 8-3V5M4 11v6c0 1.7 3.6 3 8 3s8-1.3 8-3v-6"/>',
			'spark'    => '<path d="m12 3 1.4 4.6L18 9l-4.6 1.4L12 15l-1.4-4.6L6 9l4.6-1.4L12 3ZM19 15l.7 2.3L22 18l-2.3.7L19 21l-.7-2.3L16 18l2.3-.7L19 15Z"/>',
			'form'     => '<path d="M6 3h12a2 2 0 0 1 2 2v14H4V5a2 2 0 0 1 2-2Z"/><path d="M8 8h8M8 12h5M8 16h3"/>',
			'cart'     => '<path d="M3 4h2l2.4 10.4A2 2 0 0 0 9.3 16H18a2 2 0 0 0 1.9-1.4L22 8H7"/><circle cx="10" cy="20" r="1"/><circle cx="18" cy="20" r="1"/>',
			'image'    => '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="2"/><path d="m21 15-5-5L5 20"/>',
			'agency'   => '<path d="M4 21V8l8-5 8 5v13M9 21v-6h6v6M8 10h.01M12 10h.01M16 10h.01"/>',
			'close'    => '<path d="M6 6l12 12M18 6 6 18"/>',
			'lock'     => '<rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/>',
			'refresh'  => '<path d="M20 6v5h-5M4 18v-5h5"/><path d="M18.5 9A7 7 0 0 0 6.2 6.2L4 8M5.5 15A7 7 0 0 0 17.8 17.8L20 16"/>',
		);

		if ( ! is_string( $name ) || ! isset( $paths[ $name ] ) ) {
			$name = 'info';
		}

		return sprintf(
			'<svg class="siteassure-icon" width="%1$d" height="%1$d" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">%2$s</svg>',
			absint( $size ),
			$paths[ $name ]
		);
	}

	/**
	 * Ensure access.
	 *
	 * @return void
	 */
	private function guard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'site-assurance' ) );
		}
	}

	/**
	 * Current page URL.
	 *
	 * @return string
	 */
	private function current_page_url() {
		$page = isset( $_GET['page'] ) && is_scalar( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : 'site-assurance'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		return admin_url( 'admin.php?page=' . $page );
	}
	/** Read explicit form locations from a nonce-verified settings submission. */
	private function posted_form_monitor_preferences( $tracked, $settings ) {
		$posted = isset( $_POST['form_monitor_urls'] ) && is_array( $_POST['form_monitor_urls'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Both callers verify the action nonce and manage_options first.
			? siteassure_sanitize_request( wp_unslash( $_POST['form_monitor_urls'] ), 'text_map' ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Caller verifies the form nonce.
		$custom = isset( $_POST['form_monitor_custom_urls'] ) && is_array( $_POST['form_monitor_custom_urls'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Both callers verify the action nonce and manage_options first.
			? siteassure_sanitize_request( wp_unslash( $_POST['form_monitor_custom_urls'] ), 'text_map' ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Caller verifies the form nonce.
		return $this->form_auditor->form_monitor_preferences( $tracked, $posted, $custom, $settings['form_monitor_urls'] ?? array() );
	}

	/** Render one grouped inventory for both onboarding and the form picker. */
	private function form_discovery_inventory( $groups, $selected, $settings ) {
		$buckets = $this->form_auditor->get_form_discovery_groups( $groups );
		?>
		<div data-form-discovery-inventory>
		<?php foreach ( $buckets as $bucket => $providers ) : ?>
			<section class="siteassure-form-discovery-group" data-form-discovery-group>
				<h3><?php echo esc_html( 'located' === $bucket ? __( 'Forms found on live pages', 'site-assurance' ) : __( 'Not located on scanned pages', 'site-assurance' ) ); ?></h3>
				<p><?php echo esc_html( 'located' === $bucket
					? __( 'Choose the forms to monitor and one page for each cloud test. Each form is listed once, with its discovered locations grouped together.', 'site-assurance' )
					: __( 'These form definitions have no confirmed placement in scanned HTML. They may be unused, in a popup, or loaded after an interaction. You can select one and enter its public page URL.', 'site-assurance' ) ); ?></p>
				<?php if ( ! $providers ) : ?><p class="siteassure-form-picker__empty" data-form-discovery-placeholder><?php echo esc_html( 'located' === $bucket ? __( 'No live-page placements have been confirmed yet.', 'site-assurance' ) : __( 'All available forms have a discovered location.', 'site-assurance' ) ); ?></p><?php endif; ?>
				<?php foreach ( $providers as $group ) : ?>
					<section class="siteassure-form-picker__provider"><h4><?php echo esc_html( $group['name'] ); ?></h4><div class="siteassure-form-picker__choices">
					<?php foreach ( $group['forms'] as $form ) :
						$placements = $form['discovered_placements'];
						$key = $form['key'];
						$preferred = isset( $settings['form_monitor_urls'][ $key ] ) ? SiteAssure_Utils::sanitize_form_monitor_url( $settings['form_monitor_urls'][ $key ] ) : '';
						$urls = array_column( $placements, 'url' );
						$search_text = strtolower( $group['name'] . ' ' . $form['title'] . ' ' . $form['id'] . ' ' . implode( ' ', $urls ) . ' ' . implode( ' ', array_column( $placements, 'title' ) ) );
						$transaction_supported = ! array_key_exists( 'transaction_supported', $form ) || ! empty( $form['transaction_supported'] );
						?>
						<div class="siteassure-form-picker__entry" data-form-picker-item data-search-text="<?php echo esc_attr( $search_text ); ?>">
							<label class="siteassure-choice-card siteassure-form-picker__choice"><input type="checkbox" name="tracked_forms[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, $selected, true ) ); ?> data-form-picker-checkbox><span class="siteassure-choice-card__check"><?php echo wp_kses( $this->icon( 'check', 14 ), SiteAssure_Utils::icon_allowed_html() ); ?></span><span class="siteassure-choice-card__body"><strong><?php echo esc_html( $form['title'] ); ?></strong><span><?php echo esc_html( sprintf( /* translators: %1$s: form provider, %2$s: form ID. */ __( '%1$s · ID %2$s', 'site-assurance' ), $group['name'], $form['id'] ) ); ?></span>
							<?php if ( ! $transaction_supported ) : ?><small><?php esc_html_e( 'Visibility and activity only', 'site-assurance' ); ?></small><?php endif; ?>
							<?php if ( $placements ) : ?><span class="siteassure-form-picker__placement-summary"><?php echo esc_html( sprintf( /* translators: %d: page count. */ _n( 'Found on %d page', 'Found on %d pages', count( $placements ), 'site-assurance' ), count( $placements ) ) ); ?></span><span class="siteassure-form-picker__placements"><?php foreach ( array_slice( $placements, 0, 3 ) as $placement ) : ?><a href="<?php echo esc_url( $placement['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $placement['title'] ?: $placement['url'] ); ?></a><?php endforeach; ?></span><?php endif; ?>
							</span><span class="siteassure-badge siteassure-badge--pass" <?php echo in_array( $key, $selected, true ) ? '' : 'hidden'; ?>><?php esc_html_e( 'Tracked', 'site-assurance' ); ?></span></label>
							<div class="siteassure-form-picker__location"><label><span><?php esc_html_e( 'Cloud test page', 'site-assurance' ); ?></span><select name="form_monitor_urls[<?php echo esc_attr( $key ); ?>]"><option value=""><?php esc_html_e( 'Choose automatically', 'site-assurance' ); ?></option><?php foreach ( $placements as $placement ) : ?><option value="<?php echo esc_attr( $placement['url'] ); ?>" <?php selected( $preferred, $placement['url'] ); ?>><?php echo esc_html( ( $placement['title'] ?: __( 'Page', 'site-assurance' ) ) . ' — ' . $placement['url'] ); ?></option><?php endforeach; ?></select></label><label><span><?php esc_html_e( 'Custom page URL (optional)', 'site-assurance' ); ?></span><input type="url" name="form_monitor_custom_urls[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $preferred && ! in_array( $preferred, $urls, true ) ? $preferred : '' ); ?>" placeholder="<?php echo esc_attr( home_url( '/contact/' ) ); ?>"></label></div>
						</div>
					<?php endforeach; ?>
					</div></section>
				<?php endforeach; ?>
			</section>
		<?php endforeach; ?>
		<p class="siteassure-form-picker__empty" data-form-picker-empty hidden><?php esc_html_e( 'No forms match this search.', 'site-assurance' ); ?></p>
		</div>
		<?php
	}

	/** Begin page discovery before onboarding monitoring choices are saved. */
	private function onboarding_form_discovery_panel() {
		$discovery = $this->form_auditor->get_form_location_discovery_status();
		$auto_start = ! get_option( 'siteassure_form_frontend_initial_discovery_v1', 0 );
		$discovery_active = 'running' === $discovery['status'] || $auto_start;
		?>
		<div class="siteassure-form-location-discovery siteassure-form-location-discovery--onboarding"
			data-siteassure-form-location-discovery data-status="<?php echo esc_attr( $discovery['status'] ); ?>" data-mode="smart"
			data-auto-start="<?php echo esc_attr( $auto_start ? '1' : '0' ); ?>" aria-busy="<?php echo esc_attr( $discovery_active ? 'true' : 'false' ); ?>">
			<div class="siteassure-form-location-discovery__content"><div><h2><?php esc_html_e( 'Discover forms on published pages', 'site-assurance' ); ?></h2><p data-form-location-message><?php esc_html_e( 'Published pages are checked independently of your monitoring selections.', 'site-assurance' ); ?></p></div></div>
			<div class="siteassure-form-location-discovery__progress" aria-hidden="true"><span style="width: <?php echo esc_attr( absint( $discovery['percent'] ) ); ?>%" data-form-location-progress></span></div><small data-form-location-error hidden></small>
			<button type="button" class="siteassure-text-button" data-refresh-form-locations <?php disabled( $discovery_active ); ?>><?php esc_html_e( 'Refresh form locations', 'site-assurance' ); ?></button>
		</div>
		<?php
	}

}
