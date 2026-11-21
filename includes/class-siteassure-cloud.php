<?php
/**
 * SiteAssure Cloud connection and reporting client.
 *
 * @package SiteAssure
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Schema sanitizers are implemented in SiteAssure_Utils and validate input types
// as well as values. Register them so PHPCS can follow these explicit boundaries.
// phpcs:set WordPress.Security.ValidatedSanitizedInput customSanitizingFunctions[] siteassure_sanitize_request

class SiteAssure_Cloud {

	const DEFAULT_API_BASE = 'https://api.wpsiteassure.com/v1';
	const DEFAULT_APP_BASE = 'https://app.wpsiteassure.com';
	const OPTION_CREDENTIALS = 'siteassure_cloud_credentials';
	const OPTION_PAIRING     = 'siteassure_cloud_pairing';
	const OPTION_RUNTIME     = 'siteassure_cloud_runtime';
	const OPTION_OUTBOX      = 'siteassure_cloud_outbox';
	const OPTION_FORM_TEST_RESULTS = 'siteassure_cloud_form_test_results';
	const OPTION_SITE_ACCESS = 'siteassure_site_access_credentials';
	const OPTION_WOOCOMMERCE_TEST_USER = 'siteassure_woocommerce_test_user';
	const META_WOOCOMMERCE_TEST_USER = '_siteassure_managed_test_customer';
	const CHECKOUT_TEST_USER_CAPABILITIES = array( 'read', 'level_0', 'exist', 'customer', 'subscriber' );

	/** @var SiteAssure_Logger */
	private $logger;

	/** @var SiteAssure_Form_Auditor */
	private $form_auditor;

	/** @var SiteAssure_Capabilities */
	private $capabilities;

	/** @var SiteAssure_Scanner */
	private $scanner;

	/** @var array Request-scoped authorized cloud form test. */
	private $authorized_form_test = array();

	/** Avoid treating a received cloud preference as a new local edit. */
	private $applying_notification_preferences = false;

	/**
	 * Constructor.
	 *
	 * @param SiteAssure_Logger       $logger Logger.
	 * @param SiteAssure_Form_Auditor $form_auditor Form auditor.
	 * @param SiteAssure_Capabilities $capabilities Capability monitor.
	 * @param SiteAssure_Scanner      $scanner Scanner.
	 */
	public function __construct( SiteAssure_Logger $logger, SiteAssure_Form_Auditor $form_auditor, SiteAssure_Capabilities $capabilities, SiteAssure_Scanner $scanner ) {
		$this->logger       = $logger;
		$this->form_auditor = $form_auditor;
		$this->capabilities = $capabilities;
		$this->scanner      = $scanner;
	}

	/** Register hooks. */
	public function register() {
		global $wpdb;
		add_filter( 'authenticate', array( $this, 'check_woocommerce_test_user_login' ), PHP_INT_MAX );
		add_filter( 'determine_current_user', array( $this, 'check_woocommerce_test_user_session' ), PHP_INT_MAX );
		add_filter( 'user_has_cap', array( $this, 'limit_woocommerce_test_user_capabilities' ), PHP_INT_MAX, 4 );
		foreach ( array( 'added_user_meta', 'updated_user_meta', 'deleted_user_meta' ) as $hook ) {
			add_action( $hook, array( $this, 'check_woocommerce_test_user_capability_change' ), 10, 3 );
		}
		add_action( 'granted_super_admin', array( $this, 'reconcile_woocommerce_test_user' ) );
		add_action( 'update_option_' . $wpdb->get_blog_prefix() . 'user_roles', array( $this, 'check_woocommerce_test_user_role_change' ), 10, 2 );
		// WPForms and Gravity Forms browser tests must be authorized before frontend rendering and
		// before either AJAX or standard form processing begins. CF7 continues to
		// authorize late on rest_api_init so all downstream CF7 hooks can be removed.
		add_action( 'init', array( $this, 'maybe_authorize_wpforms_form_test_request' ), 0 );
		add_action( 'init', array( $this, 'maybe_authorize_ninja_test_render' ), 0 );
		add_action( 'admin_init', array( $this, 'maybe_authorize_ninja_test_request' ), PHP_INT_MAX );
		add_action( 'siteassure_cleanup_ninja_test_claim', array( $this, 'cleanup_ninja_test_claim' ) );
		add_action( 'rest_api_init', array( $this, 'maybe_authorize_form_test_request' ), PHP_INT_MAX );
		add_filter( 'rest_request_before_callbacks', array( $this, 'authorize_cf7mls_test_step' ), PHP_INT_MAX, 3 );
		add_action( 'shutdown', array( $this, 'report_authorized_form_test_result' ), PHP_INT_MAX );
		add_action( SiteAssure_WPForms_Test_Uploads::CLEANUP_HOOK, array( 'SiteAssure_WPForms_Test_Uploads', 'cleanup' ) );
		add_action( SiteAssure_Formidable_Registration_Test::CLEANUP_HOOK, array( 'SiteAssure_Formidable_Registration_Test', 'cleanup_pending' ) );
		add_filter( 'cron_schedules', array( $this, 'cron_schedules' ) );
		add_action( 'init', array( $this, 'ensure_schedule' ), 30 );
		add_action( 'siteassure_cloud_heartbeat', array( $this, 'send_heartbeat' ) );
		add_action( 'siteassure_cloud_notifications_soon', array( $this, 'send_heartbeat' ) );
		add_action( 'updated_option', array( $this, 'notification_settings_updated' ), 10, 3 );
		add_action( 'siteassure_cloud_capabilities', array( $this, 'send_capabilities' ) );
		add_action( 'siteassure_cloud_form_monitors', array( $this, 'send_form_monitors' ) );
		add_action( 'siteassure_cloud_form_monitors_soon', array( $this, 'send_form_monitors' ) );
		add_action( 'siteassure_cloud_remote_monitors', array( $this, 'send_remote_monitors' ) );
		add_action( 'siteassure_cloud_remote_monitors_soon', array( $this, 'send_remote_monitors' ) );
		add_action( 'siteassure_cloud_content_baseline_soon', array( $this, 'send_remote_monitors' ) );
		add_action( 'siteassure_cloud_commands', array( $this, 'poll_commands' ) );
		add_action( 'siteassure_cloud_flush', array( $this, 'flush_outbox' ) );
		add_action( 'siteassure_cloud_form_test_results', array( $this, 'flush_form_test_result_outbox' ) );
		add_action( 'siteassure_scan_completed', array( $this, 'queue_scan_report' ), 10, 2 );
		add_action( 'siteassure_scan_completed', array( $this, 'maybe_opportunistic_heartbeat' ), 30 );
		add_action( 'admin_init', array( $this, 'maybe_opportunistic_heartbeat' ), 40 );
		add_action( 'admin_init', array( $this, 'maybe_poll_commands' ), 45 );
		add_action( 'activated_plugin', array( $this, 'schedule_capability_sync' ), 40 );
		add_action( 'deactivated_plugin', array( $this, 'schedule_capability_sync' ), 40 );
		add_action( 'switch_theme', array( $this, 'schedule_capability_sync' ), 40 );
		add_action( 'upgrader_process_complete', array( $this, 'schedule_capability_sync' ), 40 );
		add_action( 'siteassure_form_runtime_changed', array( $this, 'schedule_form_monitor_sync' ), 10, 2 );
		add_action( 'siteassure_form_settings_changed', array( $this, 'schedule_form_monitor_sync' ) );
		add_action( 'siteassure_form_settings_changed', array( $this, 'schedule_remote_monitor_sync' ) );
		add_action( 'siteassure_form_location_discovery_completed', array( $this, 'sync_discovered_form_locations' ), 10, 2 );
		add_action( 'siteassure_monitoring_settings_changed', array( $this, 'schedule_remote_monitor_sync' ) );
		add_action( 'siteassure_critical_page_content_changed', array( $this, 'schedule_critical_page_content_sync' ) );
		add_action( 'siteassure_woocommerce_settings_changed', array( $this, 'schedule_remote_monitor_sync' ) );
		add_filter( 'http_request_args', array( $this, 'add_site_access_to_local_presence_request' ), 20, 2 );
	}

	/** Add cloud polling intervals. */
	public function cron_schedules( $schedules ) {
		// wp_get_schedules() can be called by another plugin before init. Returning
		// the untranslated fallback at that point avoids triggering WordPress's
		// just-in-time textdomain loader too early; later calls remain translated.
		$five_minute_label = did_action( 'init' )
			? __( 'Every 5 minutes (SiteAssure Cloud)', 'site-assurance' )
			: 'Every 5 minutes (SiteAssure Cloud)';
		$ten_minute_label = did_action( 'init' )
			? __( 'Every 10 minutes (SiteAssure Cloud)', 'site-assurance' )
			: 'Every 10 minutes (SiteAssure Cloud)';
		if ( ! isset( $schedules['siteassure_five_minutes'] ) ) {
			$schedules['siteassure_five_minutes'] = array(
				'interval' => 5 * MINUTE_IN_SECONDS,
				'display'  => $five_minute_label,
			);
		}
		if ( ! isset( $schedules['siteassure_ten_minutes'] ) ) {
			$schedules['siteassure_ten_minutes'] = array(
				'interval' => 10 * MINUTE_IN_SECONDS,
				'display'  => $ten_minute_label,
			);
		}
		return $schedules;
	}

	/** Schedule or remove cloud jobs according to connection state. */
	public function ensure_schedule() {
		if ( $this->is_reporting_active() ) {
			if ( ! wp_next_scheduled( 'siteassure_cloud_heartbeat' ) ) {
				wp_schedule_event( time() + 60, 'siteassure_ten_minutes', 'siteassure_cloud_heartbeat' );
			}
			if ( ! wp_next_scheduled( 'siteassure_cloud_commands' ) ) {
				wp_schedule_event( time() + 2 * MINUTE_IN_SECONDS, 'siteassure_five_minutes', 'siteassure_cloud_commands' );
			}
			if ( ! wp_next_scheduled( 'siteassure_cloud_form_monitors' ) ) {
				wp_schedule_event( time() + 3 * MINUTE_IN_SECONDS, 'hourly', 'siteassure_cloud_form_monitors' );
			}
			if ( ! wp_next_scheduled( 'siteassure_cloud_remote_monitors' ) ) {
				wp_schedule_event( time() + 4 * MINUTE_IN_SECONDS, 'hourly', 'siteassure_cloud_remote_monitors' );
			}
			if ( $this->get_outbox() && ! wp_next_scheduled( 'siteassure_cloud_flush' ) ) {
				wp_schedule_single_event( time() + 15, 'siteassure_cloud_flush' );
			}
			if ( $this->get_form_test_result_outbox() && ! wp_next_scheduled( 'siteassure_cloud_form_test_results' ) ) {
				wp_schedule_single_event( time() + 30, 'siteassure_cloud_form_test_results' );
			}
		} else {
			wp_clear_scheduled_hook( 'siteassure_cloud_heartbeat' );
			wp_clear_scheduled_hook( 'siteassure_cloud_notifications_soon' );
			wp_clear_scheduled_hook( 'siteassure_cloud_capabilities' );
			wp_clear_scheduled_hook( 'siteassure_cloud_form_monitors' );
			wp_clear_scheduled_hook( 'siteassure_cloud_form_monitors_soon' );
			wp_clear_scheduled_hook( 'siteassure_cloud_remote_monitors' );
			wp_clear_scheduled_hook( 'siteassure_cloud_remote_monitors_soon' );
			wp_clear_scheduled_hook( 'siteassure_cloud_content_baseline_soon' );
			wp_clear_scheduled_hook( 'siteassure_cloud_commands' );
			wp_clear_scheduled_hook( 'siteassure_cloud_flush' );
			wp_clear_scheduled_hook( 'siteassure_cloud_form_test_results' );
		}
	}

	/** Whether valid local credentials are available. */
	public function is_connected() {
		$credentials = $this->get_credentials();
		return ! empty( $credentials['site_id'] ) && ! empty( $credentials['site_secret'] );
	}

	/** Whether cloud reporting is currently active rather than paused. */
	public function is_reporting_active() {
		$credentials = $this->get_credentials();
		return ! empty( $credentials['site_id'] ) && ! empty( $credentials['site_secret'] ) && 'active' === ( isset( $credentials['status'] ) ? $credentials['status'] : 'active' ) && 'revoked' !== ( isset( $credentials['access_status'] ) ? $credentials['access_status'] : 'valid' );
	}

	/** Return non-sensitive connection details. */
	public function get_connection() {
		$credentials = $this->get_credentials();
		if ( empty( $credentials['site_id'] ) ) {
			return array();
		}
		unset( $credentials['site_secret'] );
		return $credentials;
	}

	/** Return the sanitized cloud plan, limits, features, and current usage. */
	public function get_entitlements() {
		$credentials = $this->get_credentials();
		return isset( $credentials['entitlements'] ) && is_array( $credentials['entitlements'] )
			? $credentials['entitlements']
			: $this->sanitize_entitlements( array() );
	}

	/** Return the latest sanitized score calculated from independent cloud evidence. */
	public function get_monitoring_score() {
		$credentials = $this->get_credentials();
		return isset( $credentials['monitoring_score'] ) && is_array( $credentials['monitoring_score'] )
			? $credentials['monitoring_score']
			: array();
	}

	/** Check whether the connected cloud plan includes a feature. */
	public function feature_enabled( $feature ) {
		$entitlements = $this->get_entitlements();
		$feature      = sanitize_key( (string) $feature );
		return ! empty( $entitlements['features'][ $feature ] );
	}

	/** Return a numeric cloud-plan limit. */
	public function limit_value( $limit, $fallback = 0 ) {
		$entitlements = $this->get_entitlements();
		$limit        = sanitize_key( (string) $limit );
		return isset( $entitlements['limits'][ $limit ] ) ? absint( $entitlements['limits'][ $limit ] ) : absint( $fallback );
	}

	/** Return pairing state. */
	public function get_pairing() {
		$value = get_option( self::OPTION_PAIRING, array() );
		return is_array( $value ) ? $value : array();
	}

	/** Discard a pending code so the administrator can use another email. */
	public function cancel_pairing() {
		delete_option( self::OPTION_PAIRING );
	}

	/** Return cloud runtime state. */
	public function get_runtime() {
		$value = get_option( self::OPTION_RUNTIME, array() );
		return wp_parse_args(
			is_array( $value ) ? $value : array(),
			array(
				'last_success_at'       => '',
				'last_heartbeat_at'     => '',
				'last_capabilities_at'  => '',
				'last_form_monitors_at'   => '',
				'last_remote_monitors_at' => '',
				'last_site_access_sync_at' => '',
				'last_site_access_test_at' => '',
				'last_commands_at'        => '',
				'last_command_at'         => '',
				'last_form_tests_at'      => '',
				'last_scan_report_at'   => '',
				'last_error_at'         => '',
				'last_error_code'       => '',
				'last_error'            => '',
				'last_request_id'       => '',
				'last_state_sync_at'    => '',
				'last_rotation_at'      => '',
				'connection_state'      => '',
				'outbox_pending'        => 0,
			)
		);
	}

	/** Return non-sensitive HTTP Basic Authentication settings. */
	public function get_site_access_status() {
		$credentials = $this->get_encrypted_option( self::OPTION_SITE_ACCESS );
		return array(
			'configured' => ! empty( $credentials['username'] ) && ! empty( $credentials['password'] ),
			'username'   => isset( $credentials['username'] ) ? sanitize_text_field( $credentials['username'] ) : '',
			'updated_at' => isset( $credentials['updated_at'] ) ? sanitize_text_field( $credentials['updated_at'] ) : '',
		);
	}

	/** Save HTTP Basic Authentication credentials locally in encrypted form. */
	public function save_site_access_credentials( $username, $password ) {
		$username = substr( sanitize_text_field( (string) $username ), 0, 255 );
		$password = substr( str_replace( "\0", '', (string) $password ), 0, 2048 );
		$current  = $this->get_encrypted_option( self::OPTION_SITE_ACCESS );

		if ( '' === $password && ! empty( $current['password'] ) ) {
			$password = (string) $current['password'];
		}
		if ( '' === $username || '' === $password ) {
			return new WP_Error( 'site_access_incomplete', __( 'Enter both the HTTP authentication username and password.', 'site-assurance' ) );
		}

		$saved = $this->save_encrypted_option(
			self::OPTION_SITE_ACCESS,
			array(
				'username'   => $username,
				'password'   => $password,
				'updated_at' => $this->iso_now(),
			)
		);
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		// Any prior frontend scan or rendered-form discovery may contain a 401
		// response captured before these credentials were saved. Keep the historical
		// rows, but mark their display as stale and restart placement discovery.
		update_option( 'siteassure_site_access_changed_at', time(), false );
		update_option( 'siteassure_site_access_scan_floor', absint( get_option( 'siteassure_last_scan_id', 0 ) ), false );
		if ( $this->form_auditor && method_exists( $this->form_auditor, 'clear_frontend_form_placement_cache' ) ) {
			$this->form_auditor->clear_frontend_form_placement_cache();
		}

		$this->logger->log_event(
			'site_access_saved',
			'info',
			__( 'Staging-site access saved', 'site-assurance' ),
			__( 'Encrypted HTTP Basic Authentication credentials were saved for cloud monitoring.', 'site-assurance' ),
			array( 'area' => 'cloud' )
		);
		return true;
	}

	/** Remove HTTP Basic Authentication credentials locally and from the cloud. */
	public function remove_site_access_credentials() {
		if ( $this->is_connected() ) {
			$result = $this->signed_request( 'DELETE', 'access-credentials', null );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		delete_option( self::OPTION_SITE_ACCESS );
		update_option( 'siteassure_site_access_changed_at', time(), false );
		update_option( 'siteassure_site_access_scan_floor', absint( get_option( 'siteassure_last_scan_id', 0 ) ), false );
		if ( $this->form_auditor && method_exists( $this->form_auditor, 'clear_frontend_form_placement_cache' ) ) {
			$this->form_auditor->clear_frontend_form_placement_cache();
		}
		$this->logger->log_event(
			'site_access_removed',
			'info',
			__( 'Staging-site access removed', 'site-assurance' ),
			__( 'Saved HTTP Basic Authentication credentials were removed.', 'site-assurance' ),
			array( 'area' => 'cloud' )
		);
		return true;
	}

	/** Sync encrypted staging credentials to the cloud and optionally verify access. */
	public function sync_site_access_credentials( $test = false ) {
		if ( ! $this->is_connected() ) {
			return new WP_Error( 'not_connected', __( 'Connect this website to SiteAssure Cloud before testing staging access.', 'site-assurance' ) );
		}
		$credentials = $this->get_encrypted_option( self::OPTION_SITE_ACCESS );
		if ( empty( $credentials['username'] ) || empty( $credentials['password'] ) ) {
			return new WP_Error( 'site_access_missing', __( 'No HTTP authentication credentials are saved.', 'site-assurance' ) );
		}

		$result = $this->signed_request(
			'PUT',
			'access-credentials',
			array(
				'username' => (string) $credentials['username'],
				'password' => (string) $credentials['password'],
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$this->mark_success( 'last_site_access_sync_at' );

		if ( ! $test ) {
			return $result;
		}
		$test_result = $this->signed_request( 'POST', 'access-credentials/test', array() );
		if ( is_wp_error( $test_result ) ) {
			$test_error = $test_result;
			$this->sync_state();
			return $test_error;
		}
		$this->mark_success( 'last_site_access_test_at' );
		$state = $this->sync_state();
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		return $test_result;
	}

	/** Use WordPress's permission for the exact operation on this site. */
	public function can_manage_woocommerce_test_user( $operation, $user_id = 0 ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}
		if ( 'create' === $operation ) {
			return current_user_can( 'create_users' );
		}
		if ( 'refresh' === $operation ) {
			return $user_id && current_user_can( 'edit_user', $user_id );
		}
		return 'remove' === $operation && ( ! $user_id || current_user_can( is_multisite() ? 'remove_user' : 'delete_user', $user_id ) );
	}

	private function managed_woocommerce_test_user( $credentials ) {
		$user_id = absint( $credentials['user_id'] ?? 0 );
		$user    = $user_id ? get_user_by( 'id', $user_id ) : false;
		return $user && $user->user_login === ( $credentials['username'] ?? '' )
			&& get_user_meta( $user_id, self::META_WOOCOMMERCE_TEST_USER, true ) ? $user : false;
	}

	private function has_only_checkout_capabilities( $capabilities, $role ) {
		return ! empty( $capabilities['read'] )
			&& ! array_diff( array_keys( array_filter( $capabilities ) ), array( 'read', 'level_0', 'exist', $role ) );
	}

	private function is_woocommerce_test_user_eligible( $user ) {
		$roles = array_values( (array) $user->roles );
		if ( 1 !== count( $roles ) || ! in_array( $roles[0], array( 'customer', 'subscriber' ), true )
			|| ! $this->has_only_checkout_capabilities( $user->allcaps, $roles[0] ) ) {
			return false;
		}
		if ( is_multisite() ) {
			$sites = get_blogs_of_user( $user->ID, true );
			return ! is_super_admin( $user->ID ) && 1 === count( $sites ) && isset( $sites[ get_current_blog_id() ] );
		}
		return true;
	}

	/** Block the account while its saved checkout access is unsafe or revoked. */
	private function is_woocommerce_test_user_login_blocked( $user ) {
		if ( ! $user || ! get_user_meta( $user->ID, self::META_WOOCOMMERCE_TEST_USER, true ) ) {
			return false;
		}
		$credentials = $this->get_encrypted_option( self::OPTION_WOOCOMMERCE_TEST_USER );
		return (int) $user->ID !== absint( $credentials['user_id'] ?? 0 ) || $user->user_login !== ( $credentials['username'] ?? '' )
			|| empty( $credentials['password'] ) || ! empty( $credentials['revoked'] ) || ! $this->is_woocommerce_test_user_eligible( $user );
	}

	public function check_woocommerce_test_user_login( $user ) {
		return $user instanceof WP_User && $this->is_woocommerce_test_user_login_blocked( $user )
			? new WP_Error( 'woocommerce_test_customer_login_blocked', __( 'Assurance Test User sign-in is disabled. Review the account in SiteAssure.', 'site-assurance' ) )
			: $user;
	}

	public function check_woocommerce_test_user_session( $user_id ) {
		return $user_id && $this->is_woocommerce_test_user_login_blocked( get_user_by( 'id', $user_id ) ) ? 0 : $user_id;
	}

	/** Keep capability filters from granting additional access to the managed customer. */
	public function limit_woocommerce_test_user_capabilities( $capabilities, $required, $args, $user ) {
		return get_user_meta( $user->ID, self::META_WOOCOMMERCE_TEST_USER, true )
			? array_intersect_key( $capabilities, array_fill_keys( self::CHECKOUT_TEST_USER_CAPABILITIES, true ) )
			: $capabilities;
	}

	/** Recheck the managed account when WordPress changes its per-site roles or capabilities. */
	public function check_woocommerce_test_user_capability_change( $meta_id, $user_id, $key ) {
		global $wpdb;
		if ( preg_match( '/^' . preg_quote( $wpdb->base_prefix, '/' ) . '(?:[0-9]+_)?capabilities$/D', $key )
			&& get_user_meta( $user_id, self::META_WOOCOMMERCE_TEST_USER, true ) ) {
			$this->reconcile_woocommerce_test_user( $user_id );
		}
	}

	/** Check the new role definition even if WordPress has cached the old role. */
	public function check_woocommerce_test_user_role_change( $old_roles, $new_roles ) {
		$this->reconcile_woocommerce_test_user( 0, (array) $new_roles );
	}

	/** Revoke credentials after a privilege change and retry an interrupted cloud removal. */
	public function reconcile_woocommerce_test_user( $changed_user_id = 0, $role_definitions = null ) {
		$credentials = $this->get_encrypted_option( self::OPTION_WOOCOMMERCE_TEST_USER );
		$user_id     = absint( $credentials['user_id'] ?? 0 );
		if ( ! $user_id || ( $changed_user_id && $user_id !== (int) $changed_user_id ) ) {
			return;
		}
		$user = $this->managed_woocommerce_test_user( $credentials );
		$role = $user ? reset( $user->roles ) : '';
		$role_allowed = null === $role_definitions || $this->has_only_checkout_capabilities( (array) ( $role_definitions[ $role ]['capabilities'] ?? array() ), $role );
		if ( ! $user || empty( $credentials['password'] ) || ! empty( $credentials['revoked'] ) || ! $role_allowed || ! $this->is_woocommerce_test_user_eligible( $user ) ) {
			$this->revoke_woocommerce_test_user_credentials( $credentials, $user );
		}
	}

	private function revoke_remote_woocommerce_test_user_credentials() {
		if ( ! $this->is_connected() ) {
			return true;
		}
		$result = $this->signed_request( 'DELETE', 'woocommerce-test-credentials', null );
		return is_wp_error( $result ) && ! in_array( strtolower( (string) $result->get_error_code() ), array( 'http_404', 'cloud_http_404', 'remote_not_found', 'cloud_disconnected' ), true ) ? $result : true;
	}

	private function revoke_woocommerce_test_user_credentials( $credentials, $user, $retry_remote = false ) {
		if ( empty( $credentials['revoked'] ) || ( $retry_remote && empty( $credentials['revocation_pending'] ) ) ) {
			if ( $user && empty( $credentials['revoked'] ) ) {
				// Retire only the password that SiteAssure previously issued and saved.
				if ( ! empty( $credentials['password'] ) && wp_check_password( $credentials['password'], $user->user_pass, $user->ID ) ) {
					wp_set_password( wp_generate_password( 32, true, false ), $user->ID );
				}
				WP_Session_Tokens::get_instance( $user->ID )->destroy_all();
			}
			unset( $credentials['password'] );
			$credentials['revoked']            = true;
			$credentials['revocation_pending'] = true;
			$saved = $this->save_woocommerce_test_user_credentials( $credentials );
			if ( is_wp_error( $saved ) ) {
				$this->revoke_remote_woocommerce_test_user_credentials();
				return $saved;
			}
		}
		if ( empty( $credentials['revocation_pending'] ) ) {
			return true;
		}
		$result = $this->revoke_remote_woocommerce_test_user_credentials();
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( $credentials === $this->get_encrypted_option( self::OPTION_WOOCOMMERCE_TEST_USER ) ) {
			unset( $credentials['revocation_pending'] );
			return $this->save_woocommerce_test_user_credentials( $credentials );
		}
		return true;
	}

	private function save_woocommerce_test_user_credentials( $credentials ) {
		$result = $this->save_encrypted_option( self::OPTION_WOOCOMMERCE_TEST_USER, $credentials );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return $credentials === $this->get_encrypted_option( self::OPTION_WOOCOMMERCE_TEST_USER )
			? true
			: new WP_Error( 'woocommerce_test_customer_save_failed', __( 'WordPress could not save the Assurance Test User configuration.', 'site-assurance' ) );
	}

	private function woocommerce_test_user_ineligible_error() {
		return new WP_Error( 'woocommerce_test_customer_ineligible', __( 'This Assurance Test User can no longer be used for checkout. Remove its saved configuration on the WooCommerce screen, then create a new test customer.', 'site-assurance' ) );
	}

	/** Return non-sensitive details for the managed WooCommerce test customer. */
	public function get_woocommerce_test_user_status() {
		$credentials = $this->get_encrypted_option( self::OPTION_WOOCOMMERCE_TEST_USER );
		$user        = $this->managed_woocommerce_test_user( $credentials );
		$eligible    = $user && $this->is_woocommerce_test_user_eligible( $user );
		return array(
			'configured' => $eligible && ! empty( $credentials['password'] ) && empty( $credentials['revoked'] ),
			'has_record' => ! empty( $credentials['user_id'] ),
			'user_id'    => $user ? (int) $user->ID : 0,
			'username'   => $user ? sanitize_user( $user->user_login, true ) : '',
			'updated_at' => isset( $credentials['updated_at'] ) ? sanitize_text_field( $credentials['updated_at'] ) : '',
		);
	}

	/**
	 * Create or restore the approved least-privilege WooCommerce test customer.
	 *
	 * The password is generated once, encrypted with the WordPress salts, and
	 * never rendered back into wp-admin. WordPress user-notification email is not
	 * dispatched because wp_insert_user() is used directly.
	 */
	public function ensure_woocommerce_test_user() {
		if ( ! $this->can_manage_woocommerce_test_user( 'create' ) ) {
			return new WP_Error( 'woocommerce_test_customer_create_forbidden', __( 'Your WordPress role cannot create the Assurance Test User.', 'site-assurance' ) );
		}
		$status = $this->get_woocommerce_test_user_status();
		if ( ! empty( $status['configured'] ) ) {
			if ( $this->is_connected() ) {
				$sync_result = $this->sync_woocommerce_test_user();
				if ( is_wp_error( $sync_result ) ) {
					return $sync_result;
				}
			}
			return $status;
		}
		if ( $status['has_record'] ) {
			$this->reconcile_woocommerce_test_user();
			return $this->woocommerce_test_user_ineligible_error();
		}
		$role = get_role( 'customer' ) ?: get_role( 'subscriber' );
		if ( ! $role || ! $this->has_only_checkout_capabilities( $role->capabilities, $role->name ) ) {
			return new WP_Error( 'woocommerce_test_customer_role_unsafe', __( 'The site’s checkout customer role has unexpected permissions. Review its capabilities before creating a test user.', 'site-assurance' ) );
		}

		$suffix   = strtolower( substr( hash( 'sha256', home_url( '/' ) . wp_generate_uuid4() ), 0, 10 ) );
		$username = sanitize_user( 'siteassure_test_' . $suffix, true );
		// Keep the password strong while avoiding the extended punctuation set.
		// Custom login plugins may normalize slashes or reject characters such as
		// backslashes even though WordPress core accepts them.
		$password = wp_generate_password( 32, true, false );
		$host     = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		$host     = preg_replace( '/^www\./i', '', $host );
		$email    = 'siteassure-test+' . $suffix . '@' . $host;
		if ( ! is_email( $email ) ) {
			$admin_email = sanitize_email( get_option( 'admin_email' ) );
			$domain      = false !== strpos( $admin_email, '@' ) ? substr( strrchr( $admin_email, '@' ), 1 ) : 'example.com';
			$email       = 'siteassure-test+' . $suffix . '@' . $domain;
		}
		$user_id = wp_insert_user(
			array(
				'user_login'   => $username,
				'user_pass'    => $password,
				'user_email'   => $email,
				'display_name' => __( 'Assurance Test User', 'site-assurance' ),
				'first_name'   => __( 'Assurance', 'site-assurance' ),
				'last_name'    => __( 'Test User', 'site-assurance' ),
				'role'         => $role->name,
			)
		);
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
		update_user_meta( $user_id, self::META_WOOCOMMERCE_TEST_USER, 1 );
		$this->approve_woocommerce_test_user_for_ultimate_member( $user_id );
		$saved = $this->save_woocommerce_test_user_credentials(
			array(
				'user_id'    => absint( $user_id ),
				'username'   => $username,
				'password'   => $password,
				'updated_at' => $this->iso_now(),
			)
		);
		if ( is_wp_error( $saved ) ) {
			if ( ! function_exists( 'wp_delete_user' ) ) {
				require_once ABSPATH . 'wp-admin/includes/user.php';
			}
			$user = get_user_by( 'id', $user_id );
			if ( $user && $this->is_woocommerce_test_user_eligible( $user ) ) {
				wp_delete_user( $user_id );
			}
			return $saved;
		}
		if ( ! $this->get_woocommerce_test_user_status()['configured'] ) {
			$this->reconcile_woocommerce_test_user();
			return $this->woocommerce_test_user_ineligible_error();
		}
		$this->logger->log_event(
			'woocommerce_test_customer_created',
			'info',
			__( 'Assurance Test User created', 'site-assurance' ),
			__( 'A least-privilege WooCommerce customer was created for authenticated cloud checkout journeys.', 'site-assurance' ),
			array( 'area' => 'woocommerce', 'user_id' => absint( $user_id ) )
		);
		if ( $this->is_connected() ) {
			$sync_result = $this->sync_woocommerce_test_user();
			if ( is_wp_error( $sync_result ) ) {
				return $sync_result;
			}
		}
		return $this->get_woocommerce_test_user_status();
	}

	/**
	 * Rotate and resend the managed test customer's browser credentials.
	 *
	 * A refresh must do more than retransmit possibly stale data. Rotating the
	 * plugin-owned password repairs manual password changes and replaces legacy
	 * generated passwords that custom login forms could normalize incorrectly.
	 */
	public function refresh_woocommerce_test_user() {
		$credentials = $this->get_encrypted_option( self::OPTION_WOOCOMMERCE_TEST_USER );
		$user        = $this->managed_woocommerce_test_user( $credentials );
		if ( ! $user ) {
			return new WP_Error( 'woocommerce_test_customer_missing', __( 'The managed Assurance Test User could not be found. Remove the saved test-user configuration and create it again.', 'site-assurance' ) );
		}
		$user_id = (int) $user->ID;
		if ( ! $this->can_manage_woocommerce_test_user( 'refresh', $user_id ) ) {
			return new WP_Error( 'woocommerce_test_customer_edit_forbidden', __( 'Your WordPress role cannot change the Assurance Test User’s password.', 'site-assurance' ) );
		}
		if ( ! empty( $credentials['revoked'] ) || ! $this->is_woocommerce_test_user_eligible( $user ) ) {
			$this->revoke_woocommerce_test_user_credentials( $credentials, $user );
			return $this->woocommerce_test_user_ineligible_error();
		}

		$password = wp_generate_password( 32, true, false );
		wp_set_password( $password, $user_id );
		$credentials = array(
			'user_id'    => $user_id,
			'username'   => sanitize_user( $user->user_login, true ),
			'password'   => $password,
			'updated_at' => $this->iso_now(),
		);
		$saved = $this->save_woocommerce_test_user_credentials( $credentials );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$this->approve_woocommerce_test_user_for_ultimate_member( $user_id );
		if ( ! $this->get_woocommerce_test_user_status()['configured'] ) {
			$this->reconcile_woocommerce_test_user();
			return $this->woocommerce_test_user_ineligible_error();
		}

		if ( $this->is_connected() ) {
			return $this->sync_woocommerce_test_user();
		}

		return $this->get_woocommerce_test_user_status();
	}

	/** Remove the managed WooCommerce test customer locally and from the cloud. */
	public function remove_woocommerce_test_user() {
		$credentials = $this->get_encrypted_option( self::OPTION_WOOCOMMERCE_TEST_USER );
		$user        = $this->managed_woocommerce_test_user( $credentials );
		if ( ! $this->can_manage_woocommerce_test_user( 'remove', $user ? (int) $user->ID : 0 ) ) {
			return new WP_Error( 'woocommerce_test_customer_remove_forbidden', __( 'Your WordPress role cannot remove the Assurance Test User.', 'site-assurance' ) );
		}
		$result = $credentials ? $this->revoke_woocommerce_test_user_credentials( $credentials, $user ) : $this->revoke_remote_woocommerce_test_user_credentials();
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$latest = $this->get_encrypted_option( self::OPTION_WOOCOMMERCE_TEST_USER );
		if ( ( $latest['user_id'] ?? 0 ) !== ( $credentials['user_id'] ?? 0 )
			|| ( $latest['username'] ?? '' ) !== ( $credentials['username'] ?? '' )
			|| ( $credentials && empty( $latest['revoked'] ) ) ) {
			return new WP_Error( 'woocommerce_test_customer_changed', __( 'The Assurance Test User configuration changed during removal. Try again.', 'site-assurance' ) );
		}
		$user = $this->managed_woocommerce_test_user( $credentials );
		if ( $user ) {
			if ( $this->is_woocommerce_test_user_eligible( $user ) ) {
				if ( is_multisite() ) {
					$removed = remove_user_from_blog( $user->ID, get_current_blog_id() );
				} else {
					if ( ! function_exists( 'wp_delete_user' ) ) {
						require_once ABSPATH . 'wp-admin/includes/user.php';
					}
					$removed = wp_delete_user( $user->ID );
				}
				if ( true !== $removed ) {
					return new WP_Error( 'woocommerce_test_customer_removal_failed', __( 'WordPress could not remove the test customer. Its checkout credentials have been revoked.', 'site-assurance' ) );
				}
			}
			delete_user_meta( $user->ID, self::META_WOOCOMMERCE_TEST_USER );
		}
		delete_option( self::OPTION_WOOCOMMERCE_TEST_USER );
		$this->logger->log_event(
			'woocommerce_test_customer_removed',
			'info',
			__( 'Assurance Test User removed', 'site-assurance' ),
			__( 'The managed WooCommerce checkout configuration and cloud credential were removed.', 'site-assurance' ),
			array( 'area' => 'woocommerce' )
		);
		return true;
	}

	/** Send the encrypted local test-customer credential to the connected cloud. */
	public function sync_woocommerce_test_user() {
		if ( ! $this->is_connected() ) {
			return new WP_Error( 'not_connected', __( 'Connect this website to SiteAssure Cloud before synchronizing the test customer.', 'site-assurance' ) );
		}
		$credentials = $this->get_encrypted_option( self::OPTION_WOOCOMMERCE_TEST_USER );
		if ( empty( $credentials['user_id'] ) ) {
			return new WP_Error( 'woocommerce_test_customer_missing', __( 'No managed WooCommerce test customer is saved.', 'site-assurance' ) );
		}
		$user = $this->managed_woocommerce_test_user( $credentials );
		if ( ! $user || ! empty( $credentials['revoked'] ) || ! $this->is_woocommerce_test_user_eligible( $user ) ) {
			$this->revoke_woocommerce_test_user_credentials( $credentials, $user );
			return $this->woocommerce_test_user_ineligible_error();
		}
		$entitlements = $this->get_entitlements();
		$features     = isset( $entitlements['features'] ) && is_array( $entitlements['features'] ) ? $entitlements['features'] : array();
		if ( empty( $features['woocommerce_browser_checks'] ) ) {
			return new WP_Error( 'woocommerce_test_customer_not_included', __( 'The current cloud plan does not include authenticated WooCommerce browser checks.', 'site-assurance' ) );
		}
		if ( empty( $credentials['password'] ) ) {
			return new WP_Error( 'woocommerce_test_customer_missing', __( 'No managed WooCommerce test customer is saved.', 'site-assurance' ) );
		}
		$this->approve_woocommerce_test_user_for_ultimate_member( $user->ID );
		$login_url = $this->woocommerce_test_user_login_url();
		if ( $credentials !== $this->get_encrypted_option( self::OPTION_WOOCOMMERCE_TEST_USER ) ) {
			return new WP_Error( 'woocommerce_test_customer_changed', __( 'The Assurance Test User changed during synchronization. Try again.', 'site-assurance' ) );
		}
		$user = $this->managed_woocommerce_test_user( $credentials );
		if ( ! $user || ! $this->is_woocommerce_test_user_eligible( $user ) ) {
			$this->revoke_woocommerce_test_user_credentials( $credentials, $user );
			return $this->woocommerce_test_user_ineligible_error();
		}
		if ( ! wp_check_password( (string) $credentials['password'], $user->user_pass, $user->ID ) ) {
			return new WP_Error( 'woocommerce_test_customer_password_changed', __( 'The Assurance Test User password changed locally. Use Refresh Cloud Credentials to rotate and synchronize it.', 'site-assurance' ) );
		}
		$result = $this->signed_request(
			'PUT',
			'woocommerce-test-credentials',
			array(
				'username'  => (string) $credentials['username'],
				'password'  => (string) $credentials['password'],
				'login_url' => $login_url,
			)
		);
		$latest = $this->get_encrypted_option( self::OPTION_WOOCOMMERCE_TEST_USER );
		if ( $latest === $credentials ) {
			return $result;
		}
		// A credential upload already in flight can finish after a revocation.
		if ( ! $latest ) {
			$this->revoke_remote_woocommerce_test_user_credentials();
		} elseif ( ! empty( $latest['revoked'] ) ) {
			$this->revoke_woocommerce_test_user_credentials( $latest, false, true );
		} else {
			$this->schedule_remote_monitor_sync();
		}
		return new WP_Error( 'woocommerce_test_customer_changed', __( 'The Assurance Test User changed during synchronization. Try again.', 'site-assurance' ) );
	}

	/** Return the current WordPress login route with checkout as its destination. */
	private function woocommerce_test_user_login_url() {
		$redirect_url = function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : home_url( '/' );
		if ( ! is_string( $redirect_url ) || '' === $redirect_url ) {
			$redirect_url = home_url( '/' );
		}
		return esc_url_raw( wp_login_url( $redirect_url ) );
	}

	/**
	 * Approve only SiteAssure's managed customer when Ultimate Member owns
	 * the site's login form. This is silent and grants no additional WP role.
	 */
	private function approve_woocommerce_test_user_for_ultimate_member( $user_id ) {
		if ( ! function_exists( 'UM' ) ) {
			return;
		}
		$ultimate_member = UM();
		if ( ! is_object( $ultimate_member ) || ! method_exists( $ultimate_member, 'common' ) ) {
			return;
		}
		$common = $ultimate_member->common();
		if ( ! is_object( $common ) || ! method_exists( $common, 'users' ) ) {
			return;
		}
		$users = $common->users();
		if ( is_object( $users ) && method_exists( $users, 'approve' ) ) {
			$users->approve( absint( $user_id ), true, true );
		}
	}

	/**
	 * Apply saved HTTP Basic Authentication to SiteAssure's local
	 * frontend checks, rendered-placement discovery, and WP-Cron loopbacks.
	 *
	 * Placement discovery happens from the WordPress database, but the local
	 * presence check still requests the public URL. Auth-protected staging sites
	 * therefore need the same credentials used by cloud monitoring.
	 *
	 * @param array  $args HTTP request arguments.
	 * @param string $url Requested URL.
	 * @return array
	 */
	public function add_site_access_to_local_presence_request( $args, $url ) {
		$is_presence_request   = is_string( $url ) && false !== strpos( $url, '_siteassure_form_presence=' );
		$is_discovery_request  = is_string( $url ) && false !== strpos( $url, '_siteassure_form_discovery=' );
		$is_scan_request       = is_string( $url ) && false !== strpos( $url, '_siteassure_scan=' );
		$is_capability_request = is_string( $url ) && false !== strpos( $url, 'siteassure_check=' );
		$is_fatal_request = is_string( $url ) && false !== strpos( $url, '_siteassure_fatal=' );
		$request_path          = is_string( $url ) ? (string) wp_parse_url( $url, PHP_URL_PATH ) : '';
		$is_cron_request       = $request_path && 'wp-cron.php' === basename( $request_path );
		if ( ! is_array( $args ) || ( ! $is_presence_request && ! $is_discovery_request && ! $is_scan_request && ! $is_capability_request && ! $is_cron_request && ! $is_fatal_request ) ) {
			return $args;
		}

		$url_parts  = wp_parse_url( $url );
		$home_parts = wp_parse_url( home_url( '/' ) );
		if ( empty( $url_parts['host'] ) || empty( $home_parts['host'] ) || strtolower( $url_parts['host'] ) !== strtolower( $home_parts['host'] ) ) {
			return $args;
		}

		$url_port  = isset( $url_parts['port'] ) ? absint( $url_parts['port'] ) : ( isset( $url_parts['scheme'] ) && 'http' === strtolower( $url_parts['scheme'] ) ? 80 : 443 );
		$home_port = isset( $home_parts['port'] ) ? absint( $home_parts['port'] ) : ( isset( $home_parts['scheme'] ) && 'http' === strtolower( $home_parts['scheme'] ) ? 80 : 443 );
		if ( $url_port !== $home_port ) {
			return $args;
		}

		$credentials = $this->get_encrypted_option( self::OPTION_SITE_ACCESS );
		if ( empty( $credentials['username'] ) || empty( $credentials['password'] ) ) {
			return $args;
		}

		$headers = isset( $args['headers'] ) && is_array( $args['headers'] ) ? $args['headers'] : array();
		foreach ( $headers as $name => $value ) {
			if ( 'authorization' === strtolower( (string) $name ) ) {
				return $args;
			}
		}
		$headers['Authorization'] = 'Basic ' . base64_encode( (string) $credentials['username'] . ':' . (string) $credentials['password'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$args['headers']          = $headers;

		return $args;
	}

	/** Whether encrypted staging credentials are available locally. */
	private function has_site_access_credentials() {
		$status = $this->get_site_access_status();
		return ! empty( $status['configured'] );
	}

	/** Use the site's default WPGlobus language for its cloud name. */
	private function reported_site_name() {
		$name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		if ( preg_match( '/^\s*\{:[a-z][a-z0-9_-]+\}/i', $name )
			&& preg_match_all( '/\{:([a-z][a-z0-9_-]+)\}(.*?)\{:\}/is', $name, $translations, PREG_SET_ORDER ) ) {
			$language = is_callable( array( 'WPGlobus', 'Config' ) ) ? ( WPGlobus::Config()->default_language ?? '' ) : '';
			$fallback = '';
			foreach ( $translations as $translation ) {
				$title = sanitize_text_field( $translation[2] );
				if ( '' === $title ) continue;
				if ( '' === $fallback ) $fallback = $title;
				if ( 0 === strcasecmp( $language, $translation[1] ) ) {
					$fallback = $title;
					break;
				}
			}
			$name = $fallback;
		}
		return wp_html_excerpt( sanitize_text_field( $name ), 160 );
	}

	/** Request a verification code. */
	public function request_pairing( $email ) {
		$email = sanitize_email( $email );
		if ( ! $email || ! is_email( $email ) ) {
			return new WP_Error( 'invalid_email', __( 'Enter a valid email address.', 'site-assurance' ) );
		}

		$response = $this->unsigned_post(
			'/pairings',
			array(
				'email'     => $email,
				'site_url'  => home_url( '/' ),
				'site_name' => $this->reported_site_name() ?: wp_parse_url( home_url( '/' ), PHP_URL_HOST ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$pairing = array(
			'pairing_id'  => sanitize_text_field( isset( $response['pairing_id'] ) ? $response['pairing_id'] : '' ),
			'email'       => $email,
			'expires_at'  => sanitize_text_field( isset( $response['expires_at'] ) ? $response['expires_at'] : '' ),
			'requested_at'=> $this->iso_now(),
		);
		if ( empty( $pairing['pairing_id'] ) ) {
			return new WP_Error( 'invalid_pairing_response', __( 'The cloud service did not return a pairing identifier.', 'site-assurance' ) );
		}

		update_option( self::OPTION_PAIRING, $pairing, false );
		$this->logger->log_event(
			'cloud_pairing_requested',
			'info',
			__( 'Cloud verification requested', 'site-assurance' ),
			__( 'A SiteAssure Cloud verification code was requested for this website.', 'site-assurance' ),
			array( 'area' => 'cloud' )
		);
		return $pairing;
	}

	/** Verify the pairing code and save the returned credential. */
	public function verify_pairing( $code ) {
		$pairing = $this->get_pairing();
		$code    = preg_replace( '/\D+/', '', (string) $code );
		if ( empty( $pairing['pairing_id'] ) ) {
			return new WP_Error( 'pairing_missing', __( 'Request a new verification code first.', 'site-assurance' ) );
		}
		if ( 6 !== strlen( $code ) ) {
			return new WP_Error( 'invalid_code', __( 'Enter the six-digit verification code.', 'site-assurance' ) );
		}

		$response = $this->unsigned_post(
			'/pairings/verify',
			array(
				'pairing_id' => $pairing['pairing_id'],
				'code'       => $code,
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$site_id     = sanitize_text_field( isset( $response['site_id'] ) ? $response['site_id'] : '' );
		$site_secret = isset( $response['site_secret'] ) ? (string) $response['site_secret'] : '';
		if ( ! $site_id || ! $site_secret ) {
			return new WP_Error( 'invalid_credentials', __( 'The cloud service did not return a complete site credential.', 'site-assurance' ) );
		}

		$credentials = array(
			'site_id'            => $site_id,
			'site_secret'        => $site_secret,
			'credential_version' => absint( isset( $response['credential_version'] ) ? $response['credential_version'] : 1 ),
			'api_base_url'       => esc_url_raw( isset( $response['api_base_url'] ) ? $response['api_base_url'] : $this->api_base() ),
			'email'              => sanitize_email( isset( $pairing['email'] ) ? $pairing['email'] : '' ),
			'connected_at'       => $this->iso_now(),
			'status'             => 'active',
			'access_status'      => 'valid',
			'entitlements'       => $this->sanitize_entitlements( isset( $response['entitlements'] ) ? $response['entitlements'] : array() ),
		);
		$saved = $this->save_credentials( $credentials );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		delete_option( self::OPTION_PAIRING );

		$settings                    = SiteAssure_Utils::get_settings();
		$settings['cloud_connected'] = 1;
		$settings['cloud_site_id']   = $site_id;
		update_option( 'siteassure_settings', $settings, false );

		$this->clear_error();
		$this->ensure_schedule();
		$this->logger->log_event(
			'cloud_connected',
			'pass',
			__( 'SiteAssure Cloud connected', 'site-assurance' ),
			__( 'This website can now report heartbeats, capabilities, and assurance scan results to the cloud service.', 'site-assurance' ),
			array( 'area' => 'cloud' )
		);

		// Confirm the connection immediately. A reporting failure does not discard
		// the newly issued credential, so the administrator can retry safely.
		$this->send_heartbeat();
		$this->send_capabilities();
		$this->send_form_monitors();
		$this->send_remote_monitors();
		if ( $this->has_site_access_credentials() ) {
			$this->sync_site_access_credentials( true );
		}
		$test_user = $this->get_woocommerce_test_user_status();
		if ( ! empty( $test_user['configured'] ) ) {
			$this->sync_woocommerce_test_user();
		}
		$this->poll_commands();
		$latest = $this->logger->get_latest_scan();
		if ( is_array( $latest ) && ! empty( $latest['checks'] ) ) {
			$this->queue_scan_report( $latest, isset( $latest['source'] ) ? $latest['source'] : 'system' );
			$this->flush_outbox();
		}
		return $this->get_connection();
	}

	/** Return the customer application URL for this connected website. */
	public function customer_site_url() {
		$base = defined( 'SITEASSURE_CLOUD_APP_URL' ) ? SITEASSURE_CLOUD_APP_URL : self::DEFAULT_APP_BASE;
		$base = untrailingslashit( esc_url_raw( apply_filters( 'siteassure_cloud_app_url', $base ) ) );
		$credentials = $this->get_credentials();
		if ( empty( $credentials['site_id'] ) ) {
			return $base;
		}
		return $base . '/#site/' . rawurlencode( (string) $credentials['site_id'] );
	}

	/** Return the customer application's account and billing screen. */
	public function customer_account_url() {
		$base = defined( 'SITEASSURE_CLOUD_APP_URL' ) ? SITEASSURE_CLOUD_APP_URL : self::DEFAULT_APP_BASE;
		$base = untrailingslashit( esc_url_raw( apply_filters( 'siteassure_cloud_app_url', $base ) ) );
		return $base . '/#account';
	}

	/** Pause cloud reporting while retaining the credential and history. */
	public function pause() {
		if ( ! $this->is_connected() ) {
			return new WP_Error( 'not_connected', __( 'This website is not connected to SiteAssure Cloud.', 'site-assurance' ) );
		}
		$result = $this->signed_post( 'pause', array() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$this->update_connection_state( $result );
		wp_clear_scheduled_hook( 'siteassure_cloud_heartbeat' );
		wp_clear_scheduled_hook( 'siteassure_cloud_notifications_soon' );
		wp_clear_scheduled_hook( 'siteassure_cloud_capabilities' );
		wp_clear_scheduled_hook( 'siteassure_cloud_form_monitors' );
		wp_clear_scheduled_hook( 'siteassure_cloud_form_monitors_soon' );
		wp_clear_scheduled_hook( 'siteassure_cloud_remote_monitors' );
		wp_clear_scheduled_hook( 'siteassure_cloud_remote_monitors_soon' );
		wp_clear_scheduled_hook( 'siteassure_cloud_commands' );
		wp_clear_scheduled_hook( 'siteassure_cloud_flush' );
		wp_clear_scheduled_hook( 'siteassure_cloud_form_test_results' );
		$this->logger->log_event(
			'cloud_paused',
			'info',
			__( 'Cloud monitoring paused', 'site-assurance' ),
			__( 'The cloud credential and history were retained, but scheduled reporting was paused.', 'site-assurance' ),
			array( 'area' => 'cloud' )
		);
		return $result;
	}

	/** Resume cloud reporting and immediately confirm the connection. */
	public function resume() {
		if ( ! $this->is_connected() ) {
			return new WP_Error( 'not_connected', __( 'This website is not connected to SiteAssure Cloud.', 'site-assurance' ) );
		}
		$result = $this->signed_post( 'resume', array() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$this->update_connection_state( $result );
		$this->ensure_schedule();
		$this->logger->log_event(
			'cloud_resumed',
			'pass',
			__( 'Cloud monitoring resumed', 'site-assurance' ),
			__( 'Scheduled heartbeats and cloud reporting resumed for this website.', 'site-assurance' ),
			array( 'area' => 'cloud' )
		);
		$this->send_heartbeat();
		$this->send_capabilities();
		$this->send_form_monitors();
		$this->send_remote_monitors();
		if ( $this->has_site_access_credentials() ) {
			$this->sync_site_access_credentials( false );
		}
		$this->poll_commands();
		$this->flush_outbox();
		return $result;
	}

	/** Refresh the cloud-side lifecycle state. */
	public function sync_state() {
		if ( ! $this->is_connected() ) {
			return new WP_Error( 'not_connected', __( 'This website is not connected to SiteAssure Cloud.', 'site-assurance' ) );
		}
		$result = $this->signed_post( 'status', array() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$this->update_connection_state( $result );
		$this->mark_success( 'last_state_sync_at' );
		$this->ensure_schedule();
		return $result;
	}


	/** Refresh cloud lifecycle state when the locally stored copy is stale. */
	public function maybe_sync_state( $max_age = 45 ) {
		if ( ! $this->is_connected() ) {
			return new WP_Error( 'not_connected', __( 'This website is not connected to SiteAssure Cloud.', 'site-assurance' ) );
		}
		$runtime   = $this->get_runtime();
		$last_sync = ! empty( $runtime['last_state_sync_at'] ) ? strtotime( $runtime['last_state_sync_at'] ) : 0;
		$max_age   = max( 15, absint( $max_age ) );
		if ( $last_sync && ( time() - $last_sync ) < $max_age ) {
			return $this->get_connection();
		}
		$lock_key = 'siteassure_cloud_state_sync_lock';
		if ( get_transient( $lock_key ) ) {
			return $this->get_connection();
		}
		set_transient( $lock_key, 1, MINUTE_IN_SECONDS );
		$result = $this->sync_state();
		delete_transient( $lock_key );
		return $result;
	}

	/** Rotate the cloud credential and replace the encrypted local secret. */
	public function rotate_credentials() {
		if ( ! $this->is_connected() ) {
			return new WP_Error( 'not_connected', __( 'This website is not connected to SiteAssure Cloud.', 'site-assurance' ) );
		}
		$result = $this->signed_post( 'rotate-credential', array() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( empty( $result['site_secret'] ) || empty( $result['credential_version'] ) ) {
			return new WP_Error( 'invalid_rotation_response', __( 'The cloud service did not return the rotated credential.', 'site-assurance' ) );
		}
		$credentials                       = $this->get_credentials();
		$credentials['site_secret']         = (string) $result['site_secret'];
		$credentials['credential_version']  = absint( $result['credential_version'] );
		$credentials['credential_rotated_at']= $this->iso_now();
		if ( isset( $result['status'] ) ) {
			$credentials['status'] = sanitize_key( $result['status'] );
		}
		$saved = $this->save_credentials( $credentials );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$runtime                     = $this->get_runtime();
		$runtime['last_rotation_at'] = $this->iso_now();
		update_option( self::OPTION_RUNTIME, $runtime, false );
		$this->logger->log_event(
			'cloud_credential_rotated',
			'pass',
			__( 'Cloud credential rotated', 'site-assurance' ),
			__( 'The previous site credential was revoked and replaced with a new encrypted credential.', 'site-assurance' ),
			array( 'area' => 'cloud', 'credential_version' => absint( $credentials['credential_version'] ) )
		);
		return $result;
	}

	/** Revoke the cloud credential before removing local connection data. */
	public function disconnect() {
		if ( ! $this->is_connected() ) {
			$this->remove_local_connection();
			return true;
		}
		$result = $this->signed_post( 'disconnect', array() );
		if ( is_wp_error( $result ) ) {
			// A customer or operator may already have revoked this credential in
			// the cloud application. Treat that state as a completed disconnect so
			// the plugin cannot remain stuck with a dead local credential.
			if ( 'cloud_disconnected' === $result->get_error_code() ) {
				return true;
			}
			return $result;
		}
		$this->remove_local_connection();
		$this->logger->log_event(
			'cloud_disconnected',
			'info',
			__( 'Cloud connection removed', 'site-assurance' ),
			__( 'The cloud credential was revoked and the local connection data was removed.', 'site-assurance' ),
			array( 'area' => 'cloud' )
		);
		return true;
	}

	/** Remove local cloud data after a successful cloud-side revocation. */
	private function remove_local_connection() {
		delete_option( self::OPTION_CREDENTIALS );
		delete_option( self::OPTION_PAIRING );
		delete_option( self::OPTION_OUTBOX );
		delete_option( self::OPTION_FORM_TEST_RESULTS );
		wp_clear_scheduled_hook( 'siteassure_cloud_heartbeat' );
			wp_clear_scheduled_hook( 'siteassure_cloud_notifications_soon' );
		wp_clear_scheduled_hook( 'siteassure_cloud_capabilities' );
		wp_clear_scheduled_hook( 'siteassure_cloud_form_monitors' );
		wp_clear_scheduled_hook( 'siteassure_cloud_form_monitors_soon' );
		wp_clear_scheduled_hook( 'siteassure_cloud_remote_monitors' );
		wp_clear_scheduled_hook( 'siteassure_cloud_remote_monitors_soon' );
		wp_clear_scheduled_hook( 'siteassure_cloud_commands' );
		wp_clear_scheduled_hook( 'siteassure_cloud_flush' );
		wp_clear_scheduled_hook( 'siteassure_cloud_form_test_results' );

		$settings                    = SiteAssure_Utils::get_settings();
		$settings['cloud_connected'] = 0;
		$settings['cloud_site_id']   = '';
		update_option( 'siteassure_settings', $settings, false );
		$runtime                       = $this->get_runtime();
		$runtime['connection_state']   = 'disconnected';
		$runtime['last_error']         = '';
		$runtime['last_error_code']    = '';
		$runtime['last_request_id']    = '';
		$runtime['outbox_pending']     = 0;
		update_option( self::OPTION_RUNTIME, $runtime, false );
	}

	/** Send a heartbeat to the cloud service. */
	public function send_heartbeat( $acknowledging = false ) {
		if ( ! $this->is_reporting_active() ) {
			return new WP_Error( $this->is_connected() ? 'cloud_paused' : 'not_connected', $this->is_connected() ? __( 'Cloud monitoring is currently paused for this website.', 'site-assurance' ) : __( 'This website is not connected to SiteAssure Cloud.', 'site-assurance' ) );
		}
		$latest = $this->logger->get_latest_scan();
		$status = 'healthy';
		if ( isset( $latest['status'] ) && 'critical' === $latest['status'] ) {
			$status = 'critical';
		} elseif ( isset( $latest['status'] ) && 'warning' === $latest['status'] ) {
			$status = 'warning';
		}
		$notification_sync = $this->notification_preference_payload();
		$payload = array(
				'plugin_version'    => SITEASSURE_VERSION,
				'wordpress_version' => get_bloginfo( 'version' ),
				'site_name'         => $this->reported_site_name(),
				'php_version'       => PHP_VERSION,
				'site_time'         => $this->iso_now(),
				'status'            => $status,
				'onboarding_complete' => SiteAssure_Utils::is_onboarding_complete(),
				'hosting_identity'  => $this->hosting_identity_payload(),
				'notification_preferences' => $notification_sync,
				'weekly_metrics' => SiteAssure_Plugin::instance()->weekly_summary_snapshot(),
		);
		$daily_metrics = class_exists( 'SiteAssure_Daily_Metrics' ) ? SiteAssure_Daily_Metrics::snapshot() : null;
		if ( is_array( $daily_metrics ) ) $payload['daily_metrics'] = $daily_metrics;
		$mail_failure_at = SiteAssure_Utils::mail_failure_timestamp( $this->form_auditor->get_mail_runtime() );
		if ( $mail_failure_at ) {
			$payload['wordpress_mail_failure_at'] = $this->iso_now( $mail_failure_at );
		}
		$result = $this->signed_post( 'heartbeat', $payload );
		if ( ! is_wp_error( $result ) ) {
			$this->update_connection_state( $result );
			$this->mark_success( 'last_heartbeat_at' );
			SiteAssure_Utils::recover_mail_from_cloud( $mail_failure_at, $result['wordpress_mail_recovery'] ?? null );
			if ( ! empty( $result['email_delivery_backup'] ) && is_array( $result['email_delivery_backup'] ) ) {
				$this->process_email_delivery_backup( $result['email_delivery_backup'] );
			}
			if ( ! empty( $result['notification_preferences']['supported'] ) ) {
				$this->apply_notification_preferences( $result['notification_preferences'], $notification_sync['values'] );
				if ( ! $acknowledging && ! empty( $result['notification_preferences']['pending'] ) ) {
					$this->send_heartbeat( true );
				}
			}
		}
		return $result;
	}

	/**
	 * Return short-lived server identity inputs for privacy-safe cloud cohorting.
	 *
	 * The cloud immediately converts these values to a keyed fingerprint and
	 * never stores the hostname or address themselves. Sending both avoids
	 * grouping unrelated sites that share a generic hostname or proxy address.
	 *
	 * @return array
	 */
	private function hosting_identity_payload() {
		$hostname = function_exists( 'gethostname' ) ? gethostname() : '';
		if ( ! is_string( $hostname ) || '' === trim( $hostname ) ) {
			$hostname = php_uname( 'n' );
		}
		$hostname = is_string( $hostname ) ? strtolower( rtrim( trim( $hostname ), '.' ) ) : '';
		$hostname = preg_match( '/^[a-z0-9][a-z0-9._:-]*$/', $hostname ) ? substr( $hostname, 0, 255 ) : '';

		$server_addr = isset( $_SERVER['SERVER_ADDR'] ) && is_string( $_SERVER['SERVER_ADDR'] )
			? trim( wp_unslash( $_SERVER['SERVER_ADDR'] ) )
			: '';
		if ( '' === $server_addr && isset( $_SERVER['LOCAL_ADDR'] ) && is_string( $_SERVER['LOCAL_ADDR'] ) ) {
			$server_addr = trim( wp_unslash( $_SERVER['LOCAL_ADDR'] ) );
		}
		$server_addr = filter_var( $server_addr, FILTER_VALIDATE_IP ) ? strtolower( $server_addr ) : '';

		return array(
			'version'     => 1,
			'hostname'    => $hostname,
			'server_addr' => $server_addr,
		);
	}

	/**
	 * Return the cloud-owned outgoing-email backup state for read-only admin UI.
	 *
	 * @return array
	 */
	public function get_email_delivery_backup_status() {
		$saved = get_option( 'siteassure_email_delivery_backup', array() );
		$saved = is_array( $saved ) ? $saved : array();
		if ( ! $this->is_reporting_active() ) {
			return array(
				'active'  => false,
				'state'   => 'cloud_required',
				'summary' => __( 'Connect SiteAssure Cloud to verify outgoing email automatically.', 'site-assurance' ),
			);
		}
		return wp_parse_args(
			$saved,
			array(
				'active'  => true,
				'state'   => 'active',
				'summary' => __( 'SiteAssure verifies that WordPress email can reach its independent verification mailbox.', 'site-assurance' ),
				'form_testing_blocked' => false,
				'can_retry' => false,
			)
		);
	}

	/** Store only the bounded public status returned by the authenticated API. */
	private function store_email_delivery_backup_status( $status ) {
		if ( ! is_array( $status ) ) {
			return;
		}
		$current = (array) get_option( 'siteassure_email_delivery_backup', array() );
		$next    = array(
			'active'             => ! empty( $status['active'] ),
			'state'              => isset( $status['state'] ) ? sanitize_key( $status['state'] ) : 'active',
			'summary'            => isset( $status['summary'] ) ? sanitize_text_field( $status['summary'] ) : '',
			'last_verified_at'   => isset( $status['last_verified_at'] ) ? sanitize_text_field( $status['last_verified_at'] ) : '',
			'next_check_after'   => isset( $status['next_check_after'] ) ? sanitize_text_field( $status['next_check_after'] ) : '',
			'deadline_at'        => isset( $status['deadline_at'] ) ? sanitize_text_field( $status['deadline_at'] ) : '',
			'next_retry_at'      => isset( $status['next_retry_at'] ) ? sanitize_text_field( $status['next_retry_at'] ) : '',
			'retry_available_at' => isset( $status['retry_available_at'] ) ? sanitize_text_field( $status['retry_available_at'] ) : '',
			'can_retry'          => ! empty( $status['can_retry'] ),
			'form_testing_blocked' => ! empty( $status['form_testing_blocked'] ),
			'last_check_id'      => isset( $current['last_check_id'] ) ? sanitize_text_field( $current['last_check_id'] ) : '',
			'attempted_at'       => isset( $current['attempted_at'] ) ? sanitize_text_field( $current['attempted_at'] ) : '',
			'send_accepted'      => ! empty( $current['send_accepted'] ),
			'send_error'         => isset( $current['send_error'] ) ? sanitize_text_field( $current['send_error'] ) : '',
			'attempt_reported'   => ! empty( $current['attempt_reported'] ),
		);
		update_option( 'siteassure_email_delivery_backup', $next, false );
	}

	/**
	 * Send an idempotent cloud-directed backup message and report the local
	 * wp_mail handoff result. The cloud inbox, not wp_mail(), determines pass.
	 */
	private function process_email_delivery_backup( $status ) {
		$this->store_email_delivery_backup_status( $status );
		if ( empty( $status['check'] ) || ! is_array( $status['check'] ) ) {
			return;
		}
		$check     = $status['check'];
		$check_id  = isset( $check['id'] ) ? sanitize_text_field( $check['id'] ) : '';
		$recipient = isset( $check['recipient'] ) ? sanitize_email( $check['recipient'] ) : '';
		$reference = isset( $check['reference'] ) ? strtoupper( sanitize_text_field( $check['reference'] ) ) : '';
		$expires   = isset( $check['expires_at'] ) ? strtotime( sanitize_text_field( $check['expires_at'] ) ) : 0;
		$domain    = false !== strrpos( $recipient, '@' ) ? strtolower( substr( $recipient, strrpos( $recipient, '@' ) + 1 ) ) : '';
		if ( ! preg_match( '/^mailcheck_[a-f0-9]{32}$/', $check_id )
			|| ! is_email( $recipient ) || 'inbound.wpsiteassure.com' !== $domain
			|| ! preg_match( '/^SA-EMAIL-[A-F0-9]{12}$/', $reference )
			|| ! $expires || $expires < time() - 300 ) {
			return;
		}

		$runtime = (array) get_option( 'siteassure_email_delivery_backup', array() );
		if ( isset( $runtime['last_check_id'] ) && hash_equals( (string) $runtime['last_check_id'], $check_id ) ) {
			if ( empty( $runtime['attempt_reported'] ) && isset( $runtime['attempted_at'] ) && '' !== $runtime['attempted_at'] ) {
				$this->report_email_delivery_attempt( $runtime );
			}
			return;
		}
		if ( get_transient( 'siteassure_email_delivery_check_lock' ) ) {
			return;
		}
		set_transient( 'siteassure_email_delivery_check_lock', 1, 5 * MINUTE_IN_SECONDS );

		$attempted_at = $this->iso_now();
		$runtime      = array_merge(
			$runtime,
			array(
				'last_check_id'    => $check_id,
				'attempted_at'     => $attempted_at,
				'send_accepted'    => false,
				'send_error'       => '',
				'attempt_reported' => false,
			)
		);
		update_option( 'siteassure_email_delivery_backup', $runtime, false );

		try {
			$mail_result = array();
			try {
				$sent = SiteAssure_Utils::send_internal_mail(
					$recipient,
					sprintf( /* translators: %s: opaque verification reference. */ __( '[SiteAssure Test %s] Automatic email delivery check', 'site-assurance' ), $reference ),
					sprintf( /* translators: %s: opaque verification reference. */ __( "SiteAssure requested this privacy-safe automatic message to verify that WordPress email can reach the monitoring service.\n\nReference: %s\n\nNo customer or form-submission data is included.", 'site-assurance' ), $reference ),
					array( 'Content-Type: text/plain; charset=UTF-8' ),
					array(),
					'email_delivery_backup'
				);
				$mail_result = SiteAssure_Utils::get_last_internal_mail_result();
			} catch ( Throwable $mail_error ) {
				$sent        = false;
				$mail_result = array( 'error' => $mail_error->getMessage() );
			}
			$runtime['send_accepted'] = (bool) $sent;
			$runtime['send_error']    = ! $sent && ! empty( $mail_result['error'] ) ? SiteAssure_Utils::sanitize_mail_error( $mail_result['error'] ) : '';
			update_option( 'siteassure_email_delivery_backup', $runtime, false );
			$this->report_email_delivery_attempt( $runtime );
		} finally {
			delete_transient( 'siteassure_email_delivery_check_lock' );
		}
	}

	/** Ask the cloud to start a new email-delivery verification attempt. */
	public function retry_email_delivery_verification() {
		if ( ! $this->is_reporting_active() ) {
			return new WP_Error( 'cloud_required', __( 'Connect SiteAssure Cloud before retrying email verification.', 'site-assurance' ) );
		}
		$result = $this->signed_post(
			'email-delivery-retry',
			array( 'plugin_version' => SITEASSURE_VERSION )
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( ! empty( $result['email_delivery_backup'] ) && is_array( $result['email_delivery_backup'] ) ) {
			$this->process_email_delivery_backup( $result['email_delivery_backup'] );
		}
		return $result;
	}

	/** Report or retry the signed handoff observation without resending mail. */
	private function report_email_delivery_attempt( $runtime ) {
		if ( empty( $runtime['last_check_id'] ) || empty( $runtime['attempted_at'] ) ) {
			return;
		}
		$result = $this->signed_post(
			'email-delivery-check',
			array(
				'check_id'    => sanitize_text_field( $runtime['last_check_id'] ),
				'accepted'    => ! empty( $runtime['send_accepted'] ),
				'error'       => ! empty( $runtime['send_error'] ) ? sanitize_text_field( $runtime['send_error'] ) : null,
				'attempted_at' => sanitize_text_field( $runtime['attempted_at'] ),
			)
		);
		if ( is_wp_error( $result ) ) {
			return;
		}
		$runtime['attempt_reported'] = true;
		update_option( 'siteassure_email_delivery_backup', $runtime, false );
		if ( ! empty( $result['email_delivery_backup'] ) && is_array( $result['email_delivery_backup'] ) ) {
			$this->store_email_delivery_backup_status( $result['email_delivery_backup'] );
		}
	}

	/** Schedule a preference report after any WordPress settings save. */
	public function notification_settings_updated( $option, $old_value, $value ) {
		if ( 'siteassure_settings' !== $option || $this->applying_notification_preferences || ! $this->is_reporting_active() ) return;
		foreach ( $this->notification_preference_keys() as $key ) {
			if ( ! empty( $old_value[ $key ] ) !== ! empty( $value[ $key ] ) ) {
				if ( ! wp_next_scheduled( 'siteassure_cloud_notifications_soon' ) ) wp_schedule_single_event( time() + 5, 'siteassure_cloud_notifications_soon' );
				return;
			}
		}
	}

	private function notification_preference_keys() {
		return array( 'email_alerts', 'recovery_emails', 'weekly_assurance_summary', 'weekly_mail_heartbeat' );
	}

	/** Only changed fields are proposed; stale unchanged fields never overwrite cloud edits. */
	private function notification_preference_payload() {
		$connection = $this->get_connection();
		$state = (array) get_option( 'siteassure_notification_sync', array() );
		if ( empty( $state['site_id'] ) || $state['site_id'] !== $connection['site_id'] ) $state = array();
		$settings = SiteAssure_Utils::get_settings();
		$values = array(); $changes = array();
		foreach ( $this->notification_preference_keys() as $key ) {
			$values[ $key ] = ! empty( $settings[ $key ] );
			if ( isset( $state['values'][ $key ] ) && $values[ $key ] !== $state['values'][ $key ] ) $changes[ $key ] = $values[ $key ];
		}
		$last = absint( get_option( 'siteassure_last_weekly_summary', 0 ) );
		return array( 'revision' => absint( isset( $state['revision'] ) ? $state['revision'] : 0 ), 'values' => $values,
			'changes' => (object) $changes, 'last_summary_sent_at' => $last ? gmdate( 'Y-m-d\TH:i:s\Z', $last ) : null );
	}

	/** Preserve a concurrent local edit made while the HTTP request was in flight. */
	private function apply_notification_preferences( $preferences, $sent_values ) {
		if ( empty( $preferences['revision'] ) || empty( $preferences['values'] ) || ! is_array( $preferences['values'] ) ) return;
		foreach ( $this->notification_preference_keys() as $key ) {
			if ( ! isset( $preferences['values'][ $key ] ) || ! is_bool( $preferences['values'][ $key ] ) ) return;
		}
		$settings = SiteAssure_Utils::get_settings();
		foreach ( $this->notification_preference_keys() as $key ) {
			if ( ( ! empty( $settings[ $key ] ) ) === $sent_values[ $key ] ) $settings[ $key ] = $preferences['values'][ $key ] ? 1 : 0;
		}
		$this->applying_notification_preferences = true;
		try { update_option( 'siteassure_settings', $settings, false ); }
		finally { $this->applying_notification_preferences = false; }
		$connection = $this->get_connection();
		update_option( 'siteassure_notification_sync', array( 'site_id' => $connection['site_id'], 'revision' => absint( $preferences['revision'] ), 'values' => $preferences['values'] ), false );
		$last = ! empty( $preferences['last_summary_sent_at'] ) ? strtotime( $preferences['last_summary_sent_at'] ) : 0;
		if ( $last && $last <= time() && $last > absint( get_option( 'siteassure_last_weekly_summary', 0 ) ) ) update_option( 'siteassure_last_weekly_summary', $last, false );
	}

	/** Send current supported integration capabilities. */
	public function send_capabilities() {
		if ( ! $this->is_reporting_active() ) {
			return new WP_Error( $this->is_connected() ? 'cloud_paused' : 'not_connected', $this->is_connected() ? __( 'Cloud monitoring is currently paused for this website.', 'site-assurance' ) : __( 'This website is not connected to SiteAssure Cloud.', 'site-assurance' ) );
		}
		$result = $this->signed_post( 'capabilities', $this->capability_payload() );
		if ( ! is_wp_error( $result ) ) {
			$this->mark_success( 'last_capabilities_at' );
		}
		return $result;
	}


	/** Report discoveries to the site's existing cloud notification recipients. */
	public function report_form_discovery( $report ) {
		if ( ! $this->is_reporting_active() ) return new WP_Error( 'cloud_paused', __( 'Cloud monitoring is not active.', 'site-assurance' ) );
		$result = $this->signed_post( 'form-discovery', $report );
		if ( is_wp_error( $result ) ) return $result;
		return ! empty( $result['accepted'] ) ? true : new WP_Error( 'discovery_not_accepted', __( 'The discovery report was not acknowledged.', 'site-assurance' ) );
	}

	/** Send privacy-minimized tracked-form activity metadata. */
	public function send_form_monitors() {
		if ( ! $this->is_reporting_active() ) {
			return new WP_Error( $this->is_connected() ? 'cloud_paused' : 'not_connected', $this->is_connected() ? __( 'Cloud monitoring is currently paused for this website.', 'site-assurance' ) : __( 'This website is not connected to SiteAssure Cloud.', 'site-assurance' ) );
		}

		$forms = array();
		foreach ( $this->form_auditor->get_cloud_form_monitors() as $form ) {
			foreach ( array( 'first_success_at', 'last_submission_at', 'last_success_at', 'last_validation_check_at', 'last_notification_check_at' ) as $date_field ) {
				$form[ $date_field ] = $this->mysql_to_iso( isset( $form[ $date_field ] ) ? $form[ $date_field ] : '' );
			}
			$forms[] = $form;
		}

		$result = $this->signed_post(
			'form-monitors',
			array(
				'plugin_version' => SITEASSURE_VERSION,
				'reported_at'    => $this->iso_now(),
				'forms'          => $forms,
			)
		);
		if ( ! is_wp_error( $result ) ) {
			$reset_applied = $this->apply_cloud_inactivity_resets( isset( $result['inactivity_resets'] ) ? $result['inactivity_resets'] : array() );
			$this->update_connection_state( $result );
			$this->mark_success( 'last_form_monitors_at' );
			if ( $reset_applied ) {
				$this->scanner->run( 'cloud_sync' );
			}
		}
		return $result;
	}

	/** Send external critical-page and browser form-visibility monitor definitions. */
	public function send_remote_monitors() {
		$this->reconcile_woocommerce_test_user();
		if ( ! $this->is_reporting_active() ) {
			return new WP_Error( $this->is_connected() ? 'cloud_paused' : 'not_connected', $this->is_connected() ? __( 'Cloud monitoring is currently paused for this website.', 'site-assurance' ) : __( 'This website is not connected to SiteAssure Cloud.', 'site-assurance' ) );
		}

		$monitors       = array();
		$settings       = SiteAssure_Utils::get_settings();
		$uptime_enabled = ! empty( $settings['cloud_uptime_monitoring'] );
		$uptime_url     = SiteAssure_Utils::sanitize_monitor_url( home_url( '/' ) );
		$uptime_interval = max( 10, $this->limit_value( 'uptime_interval_minutes', 60 ) );
		$form_interval   = max( 5, $this->limit_value( 'form_visibility_interval_minutes', 60 ) );

		if ( $uptime_url ) {
			$uptime_baseline = $this->scanner->get_critical_page_content_baseline( $uptime_url );
			$uptime_refresh  = $this->scanner->get_critical_page_content_refresh( $uptime_url );
			$uptime_baseline_updated_at = ! empty( $uptime_baseline['updated_at_utc'] ) ? $uptime_baseline['updated_at_utc']
				: ( ! empty( $uptime_baseline['updated_at'] ) ? get_gmt_from_date( $uptime_baseline['updated_at'], 'Y-m-d\TH:i:s.000\Z' ) : null );
			$uptime_refresh_requested_at = ! empty( $uptime_refresh['requested_at'] ) && strtotime( $uptime_refresh['requested_at'] )
				? gmdate( 'Y-m-d\TH:i:s.000\Z', strtotime( $uptime_refresh['requested_at'] ) )
				: null;
			$monitors[] = array(
				'monitor_key'         => 'uptime:primary',
				'monitor_type'        => 'critical_page',
				'label'               => __( 'Website uptime', 'site-assurance' ),
				'url'                 => esc_url_raw( $uptime_url ),
				'selector'            => '',
				'submit_selector'     => '',
				'challenge_expected'  => false,
				'challenge_selectors' => array(),
				'enabled'             => $uptime_enabled,
				'interval_minutes'    => $uptime_interval,
				'browser_enabled'     => false,
				'content_baseline_word_count' => isset( $uptime_baseline['word_count'] ) ? absint( $uptime_baseline['word_count'] ) : null,
				'content_baseline_updated_at' => $uptime_baseline_updated_at,
				'content_baseline_accepted'   => ! empty( $uptime_baseline['accepted_by_user'] ),
				'content_refresh_revision'     => ! empty( $uptime_refresh['revision'] ) ? sanitize_text_field( $uptime_refresh['revision'] ) : null,
				'content_refresh_requested_at' => $uptime_refresh_requested_at,
			);
		}

		foreach ( isset( $settings['critical_pages'] ) ? (array) $settings['critical_pages'] : array() as $index => $page ) {
			$url = isset( $page['url'] ) ? SiteAssure_Utils::sanitize_monitor_url( $page['url'] ) : '';
			if ( ! $url ) {
				continue;
			}
			if ( $uptime_enabled && $uptime_url && untrailingslashit( strtolower( $url ) ) === untrailingslashit( strtolower( $uptime_url ) ) ) {
				continue;
			}
			$label       = isset( $page['label'] ) && $page['label'] ? sanitize_text_field( $page['label'] ) : __( 'Critical page', 'site-assurance' );
			$post_id     = absint( isset( $page['post_id'] ) ? $page['post_id'] : 0 );
			$monitor_key = $post_id ? 'critical-page:post-' . $post_id : 'critical-page:' . substr( sha1( strtolower( untrailingslashit( $url ) ) ), 0, 20 );
			$permalink_change = $this->scanner->critical_page_permalink_change( $page );
			$baseline            = $this->scanner->get_critical_page_content_baseline( $url );
			$refresh             = $this->scanner->get_critical_page_content_refresh( $url );
			$baseline_updated_at = ! empty( $baseline['updated_at_utc'] ) ? $baseline['updated_at_utc']
				: ( ! empty( $baseline['updated_at'] ) ? get_gmt_from_date( $baseline['updated_at'], 'Y-m-d\TH:i:s.000\Z' ) : null );
			$refresh_requested_at = ! empty( $refresh['requested_at'] ) && strtotime( $refresh['requested_at'] )
				? gmdate( 'Y-m-d\TH:i:s.000\Z', strtotime( $refresh['requested_at'] ) )
				: null;
			$monitors[] = array(
				'monitor_key'        => $monitor_key,
				'monitor_type'       => 'critical_page',
				'label'              => $label,
				'url'                => esc_url_raw( $url ),
				'selector'           => '',
				'submit_selector'    => '',
				'challenge_expected' => false,
				'challenge_selectors'=> array(),
				'enabled'            => true,
				'interval_minutes'   => 15,
				'browser_enabled'    => false,
				'content_baseline_word_count' => isset( $baseline['word_count'] ) ? absint( $baseline['word_count'] ) : null,
				'content_baseline_updated_at' => $baseline_updated_at,
				'content_baseline_accepted'   => ! empty( $baseline['accepted_by_user'] ),
				'content_refresh_revision'    => ! empty( $refresh['revision'] ) ? sanitize_text_field( $refresh['revision'] ) : null,
				'content_refresh_requested_at'=> $refresh_requested_at,
				'permalink_change'   => $permalink_change ?: null,
			);
		}


		if ( SiteAssure_Utils::is_woocommerce_active() ) {
			$schedule     = sanitize_key( $settings['cloud_woocommerce_schedule'] );
			$schedule     = in_array( $schedule, array( 'disabled', 'daily', 'weekly' ), true ) ? $schedule : 'disabled';
			$gateway_data = array();
			foreach ( $this->scanner->get_gateway_data() as $gateway ) {
				if ( empty( $gateway['id'] ) || empty( $gateway['enabled'] ) ) {
					continue;
				}
				$gateway_data[ sanitize_key( $gateway['id'] ) ] = array(
					'id'     => sanitize_key( $gateway['id'] ),
					'label'  => sanitize_text_field( $gateway['title'] ? $gateway['title'] : ( $gateway['method_title'] ? $gateway['method_title'] : $gateway['id'] ) ),
					'plugin' => sanitize_text_field( isset( $gateway['plugin'] ) ? $gateway['plugin'] : '' ),
				);
			}
			$profiles         = array();
			$invalid_profile  = false;
			$currency_adapter = SiteAssure_Utils::checkout_currency_adapter();
			$store_currency   = substr( preg_replace( '/[^A-Z0-9]/', '', strtoupper( get_option( 'woocommerce_currency', '' ) ) ), 0, 8 );
			$configured_profiles = SiteAssure_Utils::checkout_profiles( $settings );
			foreach ( $configured_profiles as $profile ) {
				$product_id = absint( $profile['product_id'] );
				$expected   = array();
				foreach ( (array) $profile['expected_gateways'] as $gateway_id ) {
					if ( isset( $gateway_data[ $gateway_id ] ) ) {
						$expected[] = $gateway_data[ $gateway_id ];
					}
				}
				if ( empty( $profile['language'] ) || empty( $profile['currency'] ) || empty( $expected ) ) {
					$invalid_profile = true;
					continue;
				}
				$candidate_rows = SiteAssure_Utils::woocommerce_checkout_candidates( $product_id, 50 );
				if ( empty( $candidate_rows ) ) {
					$invalid_profile = true;
					continue;
				}
				$candidates = array();
				foreach ( $candidate_rows as $candidate ) {
					$attributes = array_map( 'sanitize_text_field', (array) $candidate['attributes'] );
					$candidate_payload = array(
						'id'           => sanitize_key( $candidate['id'] ),
						'product_id'   => (string) absint( $candidate['product_id'] ),
						'variation_id' => ! empty( $candidate['variation_id'] ) ? (string) absint( $candidate['variation_id'] ) : '',
						'product_type' => 'variation' === $candidate['product_type'] ? 'variation' : 'simple',
						'product_name' => sanitize_text_field( $candidate['product_name'] ),
						'product_url'  => esc_url_raw( $candidate['product_url'] ),
					);
					if ( ! empty( $attributes ) ) {
						$candidate_payload['attributes'] = $attributes;
					}
					$candidate_key = $candidate_payload['id'] ? $candidate_payload['id'] : 'candidate-' . ( count( $candidates ) + 1 );
					$candidates[ $candidate_key ] = $candidate_payload;
				}
				$primary_candidate = reset( $candidates );
				$profiles[] = array(
					'id'                     => sanitize_key( $profile['id'] ),
					'name'                   => sanitize_text_field( $profile['name'] ),
					'product_selection'      => $product_id ? 'specific' : 'automatic',
					'product_id'             => $primary_candidate['product_id'],
					'product_name'           => $primary_candidate['product_name'],
					'product_url'            => $primary_candidate['product_url'],
					'product_candidates'     => $candidates,
					'cart_url'               => esc_url_raw( $profile['cart_url'] ),
					'checkout_url'           => esc_url_raw( $profile['checkout_url'] ),
					'context_url'            => esc_url_raw( rest_url( 'site-assurance/v1/checkout-context' ) ),
					'language'               => sanitize_text_field( $profile['language'] ),
					'currency'               => sanitize_text_field( $profile['currency'] ),
					'store_currency'         => $store_currency ? $store_currency : sanitize_text_field( $profile['currency'] ),
					'billing_country'        => sanitize_text_field( $profile['billing_country'] ),
					'billing_state'          => sanitize_text_field( $profile['billing_state'] ),
					'billing_postcode'       => sanitize_text_field( $profile['billing_postcode'] ),
					'expected_gateways'      => $expected,
					'guest_checkout_enabled' => 'yes' === get_option( 'woocommerce_enable_guest_checkout', 'yes' ),
					'checkout_access_mode'   => SiteAssure_Utils::woocommerce_checkout_access_mode(),
					'currency_adapter'       => $currency_adapter,
				);
			}

			if ( $profiles && ! $invalid_profile && count( $profiles ) === count( $configured_profiles ) ) {
				$primary = $profiles[0];
				$monitors[] = array(
					'monitor_key'        => 'woocommerce:checkout',
					'monitor_type'       => 'critical_page',
					'label'              => __( 'WooCommerce checkout journey', 'site-assurance' ),
					'url'                => esc_url_raw( $primary['product_url'] ),
					'selector'           => '',
					'submit_selector'    => '',
					'challenge_expected' => false,
					'challenge_selectors'=> array(),
					'enabled'            => true,
					'interval_minutes'   => 'weekly' === $schedule ? 10080 : 1440,
					'browser_enabled'    => true,
					'journey_schedule'   => $schedule,
					'journey_post_update_enabled' => ! empty( $settings['cloud_woocommerce_post_update'] ),
					'journey_settings_updated_at' => $settings['cloud_woocommerce_schedule_updated_at'] ?: null,
					'woocommerce'        => array( 'profiles' => $profiles ),
				);
			}
		}

		foreach ( $this->form_auditor->get_forms() as $form ) {
			if ( empty( $form['tracked'] ) || empty( $form['key'] ) ) {
				continue;
			}
			$url = $this->primary_form_monitor_url( $form );
			if ( ! $url ) {
				continue;
			}

			$selectors = $this->remote_form_selectors( $form );
			if ( empty( $selectors['form'] ) ) {
				continue;
			}
			$challenge_expected = ! empty( $form['challenge']['protected'] );
			$challenge_selectors = $challenge_expected ? array(
				'.cf-turnstile',
				// Selectors inspect an existing challenge; they do not load assets.
				'iframe[src*="challenges.cloudflare.com"]', // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent
				'.g-recaptcha',
				'iframe[src*="recaptcha"]',
				'.h-captcha',
				'iframe[src*="hcaptcha"]',
			) : array();
			$provider_key   = isset( $form['provider'] ) ? sanitize_key( $form['provider'] ) : '';
			$provider_map = array( 'cf7' => 'contact_form_7', 'wpforms' => 'wpforms', 'gravityforms' => 'gravity_forms', 'formidable' => 'formidable_forms', 'elementor' => 'elementor_forms', 'divi' => 'divi_forms', 'ninjaforms' => 'ninja_forms' );
			$cloud_provider = isset( $provider_map[ $provider_key ] ) ? $provider_map[ $provider_key ] : 'gravity_forms';
			$monitors[] = array(
				'provider'              => $cloud_provider,
				'form_key'              => sanitize_text_field( $form['key'] ),
				'previous_form_key'     => 'elementor' === $provider_key ? ( SiteAssure_Utils::get_settings()['elementor_identity_migrations'][ $form['key'] ] ?? null ) : null,
				'form_id'               => sanitize_text_field( (string) $form['id'] ),
				'transaction_supported' => ! empty( $form['transaction_supported'] ) && ! in_array( isset( $form['lifecycle_status'] ) ? $form['lifecycle_status'] : '', array( 'deleted', 'unpublished' ), true ),
				'transaction_reason'    => isset( $form['transaction_reason'] ) ? wp_html_excerpt( sanitize_text_field( $form['transaction_reason'] ), 500, '…' ) : '',
				'formidable_registration_validation' => 'formidable' === $provider_key && ! empty( $form['registration_validation'] ),
				'monitor_key'           => 'form-visibility:' . sanitize_key( str_replace( ':', '-', $form['key'] ) ) . ':' . substr( sha1( strtolower( $url ) ), 0, 12 ),
				'monitor_type'          => 'form_visibility',
				'label'                 => sprintf( /* translators: %s: form or protected-function name. */ __( '%s form visibility', 'site-assurance' ), sanitize_text_field( isset( $form['title'] ) ? $form['title'] : $form['key'] ) ),
				'url'                   => $url,
				'selector'              => $selectors['form'],
				'submit_selector'       => $selectors['submit'],
				'challenge_expected'    => $challenge_expected,
				'challenge_selectors'   => $challenge_selectors,
				'enabled'               => true,
				'interval_minutes'      => $form_interval,
				'browser_enabled'       => true,
			);
		}

		$result = $this->signed_post(
			'remote-monitors',
			array(
				'plugin_version' => SITEASSURE_VERSION,
				'reported_at'    => $this->iso_now(),
				'site_timezone'  => $this->site_timezone_string(),
				'selected_form_keys' => $this->form_auditor->get_selected_form_keys(),
				'monitors'       => $monitors,
			)
		);
		if ( ! is_wp_error( $result ) ) {
			$this->update_connection_state( $result );
			$this->mark_success( 'last_remote_monitors_at' );
			$test_user = $this->get_woocommerce_test_user_status();
			$entitlements = $this->get_entitlements();
			$features = isset( $entitlements['features'] ) && is_array( $entitlements['features'] ) ? $entitlements['features'] : array();
			if ( ! empty( $features['woocommerce_browser_checks'] ) && ! empty( $test_user['configured'] ) && 'login_required' === SiteAssure_Utils::woocommerce_checkout_access_mode() ) {
				// A website can be upgraded after onboarding. Retry the encrypted
				// credential sync once the remote monitor confirms WooCommerce access.
				$this->sync_woocommerce_test_user();
			}
		}
		return $result;
	}

	/**
	 * Choose one stable public browser location for an explicitly tracked form.
	 * Discovery can retain every known placement locally without consuming a
	 * separate cloud-plan monitor for every header or footer occurrence.
	 *
	 * @param array $form Form inventory row.
	 * @return string
	 */
	private function primary_form_monitor_url( $form ) {
		$settings = SiteAssure_Utils::get_settings();
		$preferred = isset( $form['key'], $settings['form_monitor_urls'][ $form['key'] ] )
			? SiteAssure_Utils::sanitize_form_monitor_url( $settings['form_monitor_urls'][ $form['key'] ] ) : '';
		if ( $preferred ) {
			return $preferred;
		}
		$elementor = 'elementor' === ( $form['provider'] ?? '' );
		$urls         = array();
		$has_template = false;
		foreach ( isset( $form['placements'] ) ? (array) $form['placements'] : array() as $placement ) {
			if ( ! empty( $placement['is_template'] ) ) {
				$has_template = true;
				continue;
			}
			if ( $elementor && empty( $placement['discovered_rendered'] ) ) continue;
			$post = ! empty( $placement['id'] ) ? get_post( $placement['id'] ) : null;
			if ( $post && ( 'publish' !== $post->post_status || ! empty( $post->post_password ) ) ) continue;
			$url = ! empty( $placement['url'] ) ? SiteAssure_Utils::sanitize_monitor_url( $placement['url'] ) : '';
			if ( $url ) {
				$urls[ strtolower( untrailingslashit( $url ) ) ] = esc_url_raw( $url );
			}
		}

		// Prefer the homepage when the form was discovered in its rendered HTML.
		// An older presence URL can point to a reusable layout instead.
		$home     = SiteAssure_Utils::sanitize_monitor_url( home_url( '/' ) );
		$home_key = $home ? strtolower( untrailingslashit( $home ) ) : '';
		if ( $home_key && isset( $urls[ $home_key ] ) ) {
			return $urls[ $home_key ];
		}

		// Retain a runtime URL only while it is a known public placement.
		$runtime_url = isset( $form['runtime']['presence_url'] ) ? SiteAssure_Utils::sanitize_monitor_url( $form['runtime']['presence_url'] ) : '';
		if ( $runtime_url && isset( $urls[ strtolower( untrailingslashit( $runtime_url ) ) ] ) ) {
			return esc_url_raw( $runtime_url );
		}

		if ( ! $elementor && ! $urls && $has_template ) {
			$home = SiteAssure_Utils::sanitize_monitor_url( home_url( '/' ) );
			return $home ? esc_url_raw( $home ) : '';
		}
		if ( ! $urls ) {
			return ! $elementor && ! empty( $form['last_known_url'] ) ? SiteAssure_Utils::sanitize_form_monitor_url( $form['last_known_url'] ) : '';
		}

		uasort(
			$urls,
			static function ( $left, $right ) {
				$left_path  = (string) wp_parse_url( $left, PHP_URL_PATH );
				$right_path = (string) wp_parse_url( $right, PHP_URL_PATH );
				$left_depth = count( array_filter( explode( '/', trim( $left_path, '/' ) ) ) );
				$right_depth = count( array_filter( explode( '/', trim( $right_path, '/' ) ) ) );
				if ( $left_depth !== $right_depth ) {
					return $left_depth <=> $right_depth;
				}
				if ( strlen( $left_path ) !== strlen( $right_path ) ) {
					return strlen( $left_path ) <=> strlen( $right_path );
				}
				return strcasecmp( $left, $right );
			}
		);
		return (string) reset( $urls );
	}

	/** Return the website timezone for cloud-owned scheduling. */
	private function site_timezone_string() {
		$timezone = sanitize_text_field( (string) get_option( 'timezone_string', '' ) );
		return $timezone ? $timezone : 'UTC';
	}

	/** Return provider-specific selectors used only to confirm a form is visible and usable. */
	private function remote_form_selectors( $form ) {
		$provider = isset( $form['provider'] ) ? sanitize_key( $form['provider'] ) : '';
		$form_id  = isset( $form['id'] ) ? sanitize_text_field( (string) $form['id'] ) : '';
		if ( ! $form_id ) {
			return array( 'form' => '', 'submit' => '' );
		}
		if ( 'cf7' === $provider ) {
			$cf7_id = absint( $form_id );
			if ( ! $cf7_id ) {
				return array( 'form' => '', 'submit' => '' );
			}

			$base_selectors = array(
				'div.wpcf7[data-wpcf7-id="' . $cf7_id . '"] form.wpcf7-form',
				'div[id^="wpcf7-f' . $cf7_id . '-"] form.wpcf7-form',
				'form.wpcf7-form:has(input[name="_wpcf7"][value="' . $cf7_id . '"])',
			);
			$submit_selectors = array();
			foreach ( $base_selectors as $base_selector ) {
				$submit_selectors[] = $base_selector . ' .wpcf7-submit';
				$submit_selectors[] = $base_selector . ' input[type="submit"]';
				$submit_selectors[] = $base_selector . ' button[type="submit"]';
				$submit_selectors[] = $base_selector . ' button:not([type])';
			}

			return array(
				'form'   => implode( ', ', $base_selectors ),
				'submit' => implode( ', ', $submit_selectors ),
			);
		}
		if ( 'ninjaforms' === $provider ) {
			return array( 'form' => SiteAssure_Form_Adapter_Ninja_Forms::form_selector( absint( $form_id ) ), 'submit' => SiteAssure_Form_Adapter_Ninja_Forms::submit_selector() . ', .nf-next' );
		}
		if ( 'wpforms' === $provider ) {
			return array( 'form' => '#wpforms-form-' . absint( $form_id ), 'submit' => '#wpforms-submit-' . absint( $form_id ) );
		}
		if ( 'gravityforms' === $provider ) {
			return array( 'form' => '#gform_' . absint( $form_id ), 'submit' => '#gform_submit_button_' . absint( $form_id ) );
		}
		if ( 'formidable' === $provider ) {
			$form_key = ! empty( $form['form_key'] ) ? sanitize_html_class( $form['form_key'] ) : '';
			$form_selectors = array( '#frm_form_' . absint( $form_id ) . '_container form', 'form.frm-show-form:has(input[name="form_id"][value="' . absint( $form_id ) . '"])' );
			if ( $form_key ) {
				$form_selectors[] = 'form#form_' . $form_key;
			}
			$submit_selectors = array();
			foreach ( $form_selectors as $selector ) {
				$submit_selectors[] = $selector . ' .frm_button_submit';
				$submit_selectors[] = $selector . ' [type="submit"]';
			}
			return array( 'form' => implode( ', ', $form_selectors ), 'submit' => implode( ', ', $submit_selectors ) );
		}
		if ( 'elementor' === $provider ) {
			if ( ! preg_match( '/^[A-Za-z0-9_-]{1,80}$/D', $form_id ) ) return array( 'form' => '', 'submit' => '' );
			return SiteAssure_Utils::elementor_form_selectors( $form_id, 'elementor_atomic' === ( $form['implementation'] ?? '' ) );
		}
		if ( 'divi' === $provider ) {
			if ( ! preg_match( '/^[A-Za-z0-9_-]{1,80}$/', $form_id ) ) { return array( 'form' => '', 'submit' => '' ); }
			$base = 'div.et_pb_contact_form_container[data-form_unique_id="' . $form_id . '"] form.et_pb_contact_form';
			return array( 'form' => $base, 'submit' => $base . ' .et_pb_contact_submit, ' . $base . ' button[type="submit"]' );
		}
		return array( 'form' => '', 'submit' => '' );
	}

	/** Schedule a near-term remote monitor definition sync. */
	public function schedule_remote_monitor_sync() {
		if ( ! $this->is_reporting_active() || wp_next_scheduled( 'siteassure_cloud_remote_monitors_soon' ) ) {
			return;
		}
		wp_schedule_single_event( time() + 20, 'siteassure_cloud_remote_monitors_soon' );
	}

	/**
	 * Promptly publish an intentional critical-page edit to the cloud.
	 *
	 * A separate one-shot hook avoids an unrelated delayed monitor sync preventing
	 * the baseline-refresh token from reaching the cloud before its next check.
	 */
	public function schedule_critical_page_content_sync() {
		if ( ! $this->is_reporting_active() ) {
			return;
		}
		if ( ! wp_next_scheduled( 'siteassure_cloud_content_baseline_soon' ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'siteassure_cloud_content_baseline_soon' );
		}
		if ( false === has_action( 'shutdown', array( $this, 'flush_critical_page_content_sync' ) ) ) {
			add_action( 'shutdown', array( $this, 'flush_critical_page_content_sync' ), 20 );
		}
	}

	/** Publish an intentional-edit token immediately, retaining cron as a retry. */
	public function flush_critical_page_content_sync() {
		$result = $this->send_remote_monitors();
		if ( ! is_wp_error( $result ) ) {
			wp_clear_scheduled_hook( 'siteassure_cloud_content_baseline_soon' );
		}
	}

	/**
	 * Verify a signed direct cloud wake request and poll immediately.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_cloud_wake( WP_REST_Request $request ) {
		$credentials = $this->get_credentials();
		if ( empty( $credentials['site_id'] ) || empty( $credentials['site_secret'] ) || ! $this->is_reporting_active() ) {
			return new WP_Error( 'cloud_wake_unavailable', __( 'This website is not available for direct cloud requests.', 'site-assurance' ), array( 'status' => 409 ) );
		}

		$site_id   = sanitize_text_field( (string) $request->get_header( 'x-siteassure-site-id' ) );
		$timestamp = sanitize_text_field( (string) $request->get_header( 'x-siteassure-timestamp' ) );
		$nonce     = sanitize_text_field( (string) $request->get_header( 'x-siteassure-nonce' ) );
		$signature = strtolower( sanitize_text_field( (string) $request->get_header( 'x-siteassure-signature' ) ) );
		$body      = (string) $request->get_body();

		if ( ! $site_id || ! $timestamp || ! $nonce || ! $signature || ! hash_equals( (string) $credentials['site_id'], $site_id ) ) {
			return new WP_Error( 'cloud_wake_auth_missing', __( 'The direct cloud request could not be authenticated.', 'site-assurance' ), array( 'status' => 401 ) );
		}
		if ( ! ctype_digit( $timestamp ) || abs( time() - absint( $timestamp ) ) > 300 ) {
			return new WP_Error( 'cloud_wake_timestamp_invalid', __( 'The direct cloud request has expired.', 'site-assurance' ), array( 'status' => 401 ) );
		}
		if ( ! preg_match( '/^[A-Za-z0-9_-]{16,128}$/', $nonce ) ) {
			return new WP_Error( 'cloud_wake_nonce_invalid', __( 'The direct cloud request nonce is invalid.', 'site-assurance' ), array( 'status' => 401 ) );
		}

		$canonical = implode( "\n", array( 'wake-v1', $site_id, $timestamp, $nonce, hash( 'sha256', $body ) ) );
		$expected  = hash_hmac( 'sha256', $canonical, (string) $credentials['site_secret'] );
		if ( ! hash_equals( $expected, $signature ) ) {
			return new WP_Error( 'cloud_wake_signature_invalid', __( 'The direct cloud request signature is invalid.', 'site-assurance' ), array( 'status' => 401 ) );
		}

		$payload = json_decode( $body, true );
		if ( ! is_array( $payload ) || empty( $payload['site_id'] ) || ! is_string( $payload['site_id'] ) || ! hash_equals( $site_id, $payload['site_id'] ) ) {
			return new WP_Error( 'cloud_wake_payload_invalid', __( 'The direct cloud request payload is invalid.', 'site-assurance' ), array( 'status' => 400 ) );
		}

		$nonce_key = 'siteassure_wake_' . substr( hash( 'sha256', $site_id . '|' . $nonce ), 0, 32 );
		if ( get_transient( $nonce_key ) ) {
			return new WP_Error( 'cloud_wake_replay', __( 'This direct cloud request has already been used.', 'site-assurance' ), array( 'status' => 409 ) );
		}
		set_transient( $nonce_key, 1, 10 * MINUTE_IN_SECONDS );

		$lock_key = 'siteassure_cloud_wake_lock';
		if ( get_transient( $lock_key ) ) {
			return rest_ensure_response( array( 'accepted' => true, 'processing' => true, 'form_tests_polled' => false, 'preparation_state' => 'deferred', 'deferred_reason' => 'wake_in_progress', 'retry_after_seconds' => 60, 'message' => __( 'A cloud request is already being processed.', 'site-assurance' ) ) );
		}
		set_transient( $lock_key, 1, 60 );
		try {
			// A form-test wake must not wait behind unrelated operator commands.
			$result = isset( $payload['reason'] ) && 'form_test' === $payload['reason']
				? $this->poll_form_tests()
				: $this->poll_commands();
		} finally {
			delete_transient( $lock_key );
		}

		if ( is_wp_error( $result ) ) {
			return new WP_Error( 'cloud_wake_poll_failed', $result->get_error_message(), array( 'status' => 502, 'preparation_state' => 'failed', 'preparation_error_code' => sanitize_key( $result->get_error_code() ) ) );
		}
		return rest_ensure_response(
			array(
				'accepted'     => true,
				'processing'   => false,
				'form_tests_polled' => ! empty( $result['form_tests_polled'] ),
				'preparation_state' => ! empty( $result['form_tests_polled'] ) ? 'completed' : 'not_requested',
				'form_test_count' => isset( $result['form_test_count'] ) ? absint( $result['form_test_count'] ) : 0,
				'form_tests_ready' => isset( $result['form_tests_ready'] ) ? absint( $result['form_tests_ready'] ) : 0,
				'command_count'=> isset( $result['commands'] ) && is_array( $result['commands'] ) ? count( $result['commands'] ) : 0,
				'message'      => __( 'The website accepted and processed the cloud request.', 'site-assurance' ),
			)
		);
	}

	/** Poll the cloud for operator commands and report each result. */
	public function poll_commands() {
		if ( ! $this->is_reporting_active() ) {
			return new WP_Error( $this->is_connected() ? 'cloud_paused' : 'not_connected', __( 'Cloud command polling is unavailable.', 'site-assurance' ) );
		}
		$response = $this->signed_request( 'GET', 'commands', null );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$this->mark_success( 'last_commands_at' );
		$commands = isset( $response['commands'] ) && is_array( $response['commands'] ) ? $response['commands'] : array();
		foreach ( $commands as $command ) {
			$this->execute_command( $command );
		}
		$forms = $this->poll_form_tests();
		if ( is_wp_error( $forms ) ) {
			return $forms;
		}
		foreach ( array( 'form_tests_polled', 'form_test_count', 'form_tests_ready' ) as $field ) {
			$response[ $field ] = isset( $forms[ $field ] ) ? $forms[ $field ] : 0;
		}
		return $response;
	}


	/** Poll for pending controlled form transaction tests. */
	private function poll_form_tests() {
		$response = $this->signed_request( 'GET', 'form-tests', null );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$tests = isset( $response['tests'] ) && is_array( $response['tests'] ) ? $response['tests'] : array();
		$first_error = null;
		$ready_count = 0;
		foreach ( $tests as $test ) {
			$run_id        = isset( $test['run_id'] ) ? sanitize_text_field( $test['run_id'] ) : '';
			$provider      = isset( $test['provider'] ) ? sanitize_key( $test['provider'] ) : '';
			$form_id       = $this->is_string_form_provider( $provider ) ? sanitize_text_field( isset( $test['form_id'] ) ? $test['form_id'] : '' ) : ( isset( $test['form_id'] ) ? absint( $test['form_id'] ) : 0 );
			$form_url      = isset( $test['form_url'] ) ? esc_url_raw( $test['form_url'] ) : '';
			$inbox_address = isset( $test['inbox_address'] ) ? sanitize_email( $test['inbox_address'] ) : '';
			$token         = isset( $test['authorization_token'] ) ? sanitize_text_field( $test['authorization_token'] ) : '';
			$scenario      = isset( $test['scenario'] ) ? sanitize_key( $test['scenario'] ) : 'standard';
			$run_type      = isset( $test['run_type'] ) ? sanitize_key( $test['run_type'] ) : ( 'standard' === $scenario ? 'operational' : 'diagnostic' );
			if ( ! $run_id || ! in_array( $provider, array( 'contact_form_7', 'wpforms', 'gravity_forms', 'formidable_forms', 'elementor_forms', 'divi_forms', 'ninja_forms' ), true ) || ! $form_id || ! $form_url || ! is_email( $inbox_address ) || ! $token ) {
				$first_error = $first_error ? $first_error : new WP_Error( 'cloud_form_test_invalid', __( 'The cloud returned an invalid form preparation request.', 'site-assurance' ) );
				continue;
			}

			$context = $this->validate_form_test_token( $token, $test );
			if ( is_wp_error( $context ) ) {
				$this->report_form_test_preparation_failure( $run_id, $context );
				$first_error = $first_error ? $first_error : $context;
				continue;
			}

			if ( 'wpforms' === $provider ) {
				$profile = $this->form_auditor->get_wpforms_transaction_profile( $form_id, $form_url, $run_id, $inbox_address, $scenario );
			} elseif ( 'gravity_forms' === $provider ) {
				$profile = $this->form_auditor->get_gravity_forms_transaction_profile( $form_id, $form_url, $run_id, $inbox_address, $scenario );
			} elseif ( 'formidable_forms' === $provider ) {
				$profile = $this->form_auditor->get_formidable_transaction_profile( $form_id, $form_url, $run_id, $inbox_address, $scenario );
			} elseif ( 'elementor_forms' === $provider ) {
				$profile = $this->form_auditor->get_elementor_forms_transaction_profile( $form_id, $form_url, $run_id, $inbox_address, $scenario );
			} elseif ( 'divi_forms' === $provider ) {
				$profile = $this->form_auditor->get_divi_forms_transaction_profile( $form_id, $form_url, $run_id, $inbox_address, $scenario );
			} elseif ( 'ninja_forms' === $provider ) {
				$profile = $this->form_auditor->get_adapter( 'ninjaforms' )->get_transaction_profile( $form_id, $form_url, $inbox_address );
			} else {
				$profile = $this->form_auditor->get_cf7_transaction_profile( $form_id, $form_url, $run_id, $inbox_address, $scenario );
			}
			if ( is_wp_error( $profile ) ) {
				$this->report_form_test_preparation_failure( $run_id, $profile );
				$first_error = $first_error ? $first_error : $profile;
				continue;
			}
			if ( 'contact_form_7' === $provider && isset( $profile['workflow']['mode'] ) && 'cross_page' === sanitize_key( $profile['workflow']['mode'] ) ) {
				$this->report_form_test_preparation_failure(
					$run_id,
					new WP_Error(
						'siteassure_cf7_linked_workflow',
						__( 'A linked-page Contact Form 7 workflow was detected. Controlled testing requires authorization for every form and page in the chain and is not available yet.', 'site-assurance' )
					)
				);
				$first_error = $first_error ? $first_error : new WP_Error( 'siteassure_cf7_linked_workflow', __( 'The linked-page form could not be prepared for controlled testing.', 'site-assurance' ) );
				continue;
			}

			$context['authorization_token'] = $token;
			$context['prepared_form_url']   = $profile['form_url'];
			$context['scenario']            = $scenario;
			$context['run_type']            = $run_type;
			$context['workflow']            = isset( $profile['workflow'] ) && is_array( $profile['workflow'] ) ? $profile['workflow'] : array();
			$context['form_implementation'] = isset( $context['workflow']['implementation'] ) ? sanitize_key( $context['workflow']['implementation'] ) : '';
			$context['formidable_registration_validation'] = 'formidable_forms' === $provider && ! empty( $profile['registration_validation_url'] );
			$context['formidable_registration_submission'] = $context['formidable_registration_validation']
				&& 'standard' === $scenario && true === ( $test['formidable_registration_submission'] ?? false );
			$context['antispam_profile']     = isset( $profile['antispam'] ) && is_array( $profile['antispam'] ) ? $profile['antispam'] : array();
			$compatibility                  = isset( $profile['compatibility'] ) && is_array( $profile['compatibility'] ) ? $profile['compatibility'] : array();
			$context['action_suppression_required'] = ! empty( $compatibility['action_suppression_required'] );
			$context['expected_configured_action_types'] = isset( $compatibility['configured_action_types'] ) && is_array( $compatibility['configured_action_types'] )
				? array_slice( $compatibility['configured_action_types'], 0, 50 )
				: array();
			$context['expected_suppressed_actions'] = isset( $compatibility['suppressed_actions'] ) && is_array( $compatibility['suppressed_actions'] )
				? array_slice( $compatibility['suppressed_actions'], 0, 50 )
				: array();
			$context['used']                = false;
			if ( 'wpforms' === $provider ) {
				$context['wpforms_render_url'] = $profile['form_url'];
				$context['wpforms_modern_upload_fields'] = array();
				foreach ( $profile['fields'] as $field ) {
					if ( 'modern' === ( $field['upload_mode'] ?? '' ) && preg_match( '/^wpforms\[fields\]\[(\d{1,10})\]$/D', $field['name'], $matches ) ) {
						$context['wpforms_modern_upload_fields'][] = $matches[1];
					}
				}
			}
			set_transient( $this->form_test_transient_key( $run_id ), $context, 12 * MINUTE_IN_SECONDS );
			$ready = $this->signed_request(
				'POST',
				'form-tests/' . rawurlencode( $run_id ) . '/ready',
				array(
					'plugin_version' => SITEASSURE_VERSION,
					'profile'        => $profile,
				)
			);
			if ( is_wp_error( $ready ) ) {
				delete_transient( $this->form_test_transient_key( $run_id ) );
				$first_error = $first_error ? $first_error : $ready;
			} else {
				++$ready_count;
			}
		}

		if ( is_wp_error( $first_error ) ) {
			$this->mark_error( $first_error->get_error_code(), $first_error->get_error_message() );
			return $first_error;
		}
		$response['form_tests_polled'] = true;
		$response['form_test_count']   = count( $tests );
		$response['form_tests_ready']  = $ready_count;
		$this->mark_success( 'last_form_tests_at' );
		return $response;
	}

	/** Report that a requested transaction profile could not be prepared. */
	private function report_form_test_preparation_failure( $run_id, WP_Error $error ) {
		$this->signed_request(
			'POST',
			'form-tests/' . rawurlencode( $run_id ) . '/site-result',
			array(
				'submission_status'   => 'failed',
				'mail_handoff_status' => 'unknown',
				'response_code'       => sanitize_key( $error->get_error_code() ),
				'response_message'    => wp_html_excerpt( sanitize_text_field( $error->get_error_message() ), 1000, '…' ),
				'mail_successes'      => 0,
				'mail_failures'       => 0,
				'evidence'            => array( 'stage' => 'profile_preparation' ),
			)
		);
	}

	/** Whether a cloud form provider uses a non-numeric stable identifier. */
	private function is_string_form_provider( $provider ) {
		return in_array( sanitize_key( $provider ), array( 'elementor_forms', 'divi_forms' ), true );
	}

	/** Process the assigned registration test outside the public signup controller. */
	public function validate_formidable_registration_test( WP_REST_Request $request ) {
		$body   = strlen( $request->get_body() ) <= 100000 ? $request->get_json_params() : null;
		$run_id = is_string( $body['run_id'] ?? null ) ? sanitize_text_field( $body['run_id'] ) : '';
		$token  = is_string( $body['authorization_token'] ?? null ) ? sanitize_text_field( $body['authorization_token'] ) : '';
		$form_id = $body['form_id'] ?? '';
		$values  = $body['form_values'] ?? null;
		$denied  = new WP_Error( 'siteassure_formidable_validation_not_authorized', __( 'The registration field check was not authorized.', 'site-assurance' ), array( 'status' => 409 ) );
		if ( ! $run_id || ! $token || ! is_string( $form_id ) || ! is_string( $values ) || strlen( $values ) > 65000 ) {
			return $denied;
		}
		$key    = $this->form_test_transient_key( $run_id );
		$stored = get_transient( $key );
		if ( ! is_array( $stored ) || ! empty( $stored['used'] ) || empty( $stored['formidable_registration_validation'] )
			|| 'formidable_forms' !== ( $stored['provider'] ?? '' ) || $form_id !== (string) $stored['form_id']
			|| ! hash_equals( (string) ( $stored['authorization_token'] ?? '' ), $token ) ) {
			return $denied;
		}
		$context = $this->validate_form_test_token( $token, $stored );
		if ( is_wp_error( $context ) ) {
			return $denied;
		}
		$claim = false;
		$adapter = $this->form_auditor->get_adapter( 'formidable' );
		$storage_disabled = $adapter && ! $adapter->entry_storage_enabled( $context['form_id'] );
		if ( ! $storage_disabled && ! empty( $stored['formidable_registration_submission'] ) && 'standard' === $context['scenario']
			&& SiteAssure_Formidable_Registration_Test::available() ) {
			$claim = SiteAssure_Formidable_Registration_Test::reserve( $context, $token );
			if ( ! $claim ) {
				return $denied;
			}
		}
		$stored['used'] = true;
		if ( ! set_transient( $key, $stored, 5 * MINUTE_IN_SECONDS ) ) {
			if ( $claim ) {
				SiteAssure_Formidable_Registration_Test::release( $claim );
			}
			return $denied;
		}

		list( $attempt, $maspik_exempted ) = $this->form_auditor->run_authorized_formidable_registration_test(
			$context['form_id'],
			static function() use ( $adapter, $context, $values, $denied, $claim ) {
				$prepared = $adapter ? $adapter->prepare_registration_test( $context['form_id'], $values ) : $denied;
				$result = $claim && is_array( $prepared ) && ! $prepared['errors']
					? SiteAssure_Formidable_Registration_Test::run( $prepared['values'], $prepared['sensitive_fields'], $prepared['automation_actions'], $context, $claim )
					: null;
				return array( $prepared, $result );
			}
		);
		list( $prepared, $result ) = $attempt;
		$checked = is_array( $prepared );
		$errors  = $checked ? $prepared['errors'] : array();
		$passed  = $checked && ! $errors;
		$code    = $checked ? ( $passed ? 'validation_only_passed' : 'validation_only_failed' ) : 'FORM_REGISTRATION_VALIDATION_INCONCLUSIVE';
		$message = $passed
			? __( 'Formidable accepted the registration fields. The check finished before saving an entry or running signup actions.', 'site-assurance' )
			: ( $checked ? __( 'Formidable rejected one or more registration fields during the read-only check.', 'site-assurance' ) : $prepared->get_error_message() );
		$invalid_fields = array();
		foreach ( $checked ? array_slice( array_keys( $errors ), 0, 20 ) : array() as $key_name ) {
			if ( preg_match( '/^field([0-9]+)$/D', (string) $key_name, $match ) ) {
				$invalid_fields[] = $match[1];
			}
		}
		if ( $invalid_fields ) {
			$message = sprintf( /* translators: %s: Formidable field IDs. */ __( 'Formidable rejected registration values for field IDs %s.', 'site-assurance' ), implode( ', ', $invalid_fields ) );
		}
		$payload = array(
			'submission_status'   => $passed ? 'passed' : 'failed',
			'mail_handoff_status' => 'unknown',
			'response_code'       => $code,
			'response_message'    => $message,
			'evidence'            => array(
				'registration_validation'   => true,
				'provider_result_observed'  => $checked,
				'validation_only'           => true,
				'provider_submission_skipped' => true,
				'entry_created'             => false,
				'entry_cleanup'             => 'not_applicable',
				'invalid_field_ids'         => $invalid_fields,
			),
		);
		if ( $storage_disabled ) {
			$payload['evidence']['entry_cleanup_reason'] = 'storage_disabled';
			if ( $passed ) {
				$payload['response_message'] = __( 'Formidable accepted the registration fields. Entry storage is disabled, so SiteAssure ran the read-only field check.', 'site-assurance' );
			}
		}
		if ( $maspik_exempted ) {
			$payload['evidence']['antispam_bypasses'] = array( array( 'integration' => 'maspik', 'hook' => 'maspik/skip_check', 'observed_at' => $this->iso_now() ) );
		}
		if ( ! $checked ) {
			$error_data = $prepared->get_error_data();
			$payload['evidence']['registration_validation_diagnostic'] = $error_data['diagnostic'] ?? $prepared->get_error_code();
		}
		if ( $claim && ! $result ) {
			SiteAssure_Formidable_Registration_Test::release( $claim );
		}
		if ( $result ) {
			$sent    = count( array_filter( $result['notifications'], static function( $action ) { return 'handed_off' === $action['status']; } ) );
			$failed  = count( array_filter( $result['notifications'], static function( $action ) { return 'failed' === $action['status']; } ) );
			$cleaned = 'deleted' === $result['entry_cleanup'];
			$saved   = $result['entry_created'] && $cleaned;
			$payload['submission_status']   = $saved ? 'passed' : 'failed';
			$payload['mail_handoff_status'] = $failed ? 'failed' : ( $sent ? 'passed' : 'unknown' );
			$payload['mail_successes']      = $sent;
			$payload['mail_failures']       = $failed;
			$payload['response_code']       = ! $cleaned ? 'entry_cleanup_failed' : ( $saved ? 'formidable_registration_entry_saved' : 'entry_not_created' );
			$payload['response_message']    = ! $cleaned
				? __( 'SiteAssure could not confirm removal of the temporary Formidable entry. Cleanup will be retried.', 'site-assurance' )
				: ( $saved
					? __( 'Formidable saved and removed the temporary entry. Account creation and other entry actions were skipped.', 'site-assurance' )
					: __( 'Formidable accepted the fields but could not confirm the temporary entry save.', 'site-assurance' ) );
			$payload['evidence'] = array_merge( $payload['evidence'], array(
				'formidable_registration_submission' => true,
				'registration_actions_suppressed'    => true,
				'validation_only'                    => false,
				'provider_submission_skipped'       => false,
				'entry_created'                      => $result['entry_created'],
				'entry_cleanup'                      => $result['entry_cleanup'],
				'registration_notifications'        => $result['notifications'],
			) );
		}
		delete_transient( $key );
		$this->deliver_form_test_site_result( $run_id, $payload );
		// Keep the browser response compatible with runners that report field validation.
		// The signed site result above is authoritative for entry and email evidence.
		return rest_ensure_response( array( 'code' => $code, 'accepted' => $passed, 'validation_failed' => $checked && ! $passed ) );
	}

	/** Validate a cloud-issued form-test token against this site's current secret. */
	private function validate_form_test_token( $token, $expected = array() ) {
		$parts = explode( '.', (string) $token, 2 );
		if ( 2 !== count( $parts ) || ! $parts[0] || ! $parts[1] ) {
			return new WP_Error( 'form_test_token_invalid', __( 'The cloud form-test authorization is invalid.', 'site-assurance' ) );
		}
		$credentials = $this->get_credentials();
		if ( empty( $credentials['site_id'] ) || empty( $credentials['site_secret'] ) ) {
			return new WP_Error( 'form_test_not_connected', __( 'The website is not connected to SiteAssure Cloud.', 'site-assurance' ) );
		}
		$expected_signature = $this->base64url( hash_hmac( 'sha256', $parts[0], $credentials['site_secret'], true ) );
		if ( ! hash_equals( $expected_signature, $parts[1] ) ) {
			return new WP_Error( 'form_test_signature_invalid', __( 'The cloud form-test authorization signature is invalid.', 'site-assurance' ) );
		}
		$decoded = $this->base64url_decode( $parts[0] );
		$payload = $decoded ? json_decode( $decoded, true ) : array();
		if ( ! is_array( $payload ) ) {
			return new WP_Error( 'form_test_payload_invalid', __( 'The cloud form-test authorization payload is invalid.', 'site-assurance' ) );
		}
		$expires_value = ! empty( $payload['expires_at'] ) ? sanitize_text_field( $payload['expires_at'] ) : '';
		$expires       = $expires_value ? strtotime( $expires_value ) : 0;
		if ( ! $expires && $expires_value ) {
			$expires = strtotime( $expires_value . ' UTC' );
		}
		if ( ! $expires || $expires <= time() ) {
			return new WP_Error( 'form_test_expired', __( 'The cloud form-test authorization has expired.', 'site-assurance' ) );
		}
		if ( ! hash_equals( (string) $credentials['site_id'], (string) ( isset( $payload['site_id'] ) ? $payload['site_id'] : '' ) ) ) {
			return new WP_Error( 'form_test_site_mismatch', __( 'The cloud form-test authorization belongs to another site.', 'site-assurance' ) );
		}
		foreach ( array( 'run_id', 'form_key', 'provider', 'form_id', 'inbox_address', 'nonce', 'run_type', 'scenario' ) as $field ) {
			if ( isset( $expected[ $field ] ) && ! hash_equals( (string) $expected[ $field ], (string) ( isset( $payload[ $field ] ) ? $payload[ $field ] : '' ) ) ) {
				return new WP_Error( 'form_test_context_mismatch', __( 'The cloud form-test authorization context did not match the requested form.', 'site-assurance' ) );
			}
		}
		$context = array(
			'run_id'         => sanitize_text_field( $payload['run_id'] ),
			'site_id'        => sanitize_text_field( $payload['site_id'] ),
			'form_key'       => sanitize_text_field( $payload['form_key'] ),
			'provider'       => sanitize_key( $payload['provider'] ),
			'form_id'        => $this->is_string_form_provider( isset( $payload['provider'] ) ? $payload['provider'] : '' ) ? sanitize_text_field( $payload['form_id'] ) : absint( $payload['form_id'] ),
			'inbox_address'  => sanitize_email( $payload['inbox_address'] ),
			'expires_at'     => sanitize_text_field( $payload['expires_at'] ),
			'expires'        => $expires,
			'nonce'          => sanitize_text_field( $payload['nonce'] ),
			'run_type'       => sanitize_key( isset( $payload['run_type'] ) ? $payload['run_type'] : 'operational' ),
			'scenario'       => sanitize_key( isset( $payload['scenario'] ) ? $payload['scenario'] : 'standard' ),
		);
		$context['action_suppression_required'] = ! empty( $expected['action_suppression_required'] );
		$context['expected_configured_action_types'] = isset( $expected['expected_configured_action_types'] ) && is_array( $expected['expected_configured_action_types'] )
			? array_slice( $expected['expected_configured_action_types'], 0, 50 )
			: array();
		$context['expected_suppressed_actions'] = isset( $expected['expected_suppressed_actions'] ) && is_array( $expected['expected_suppressed_actions'] )
			? array_slice( $expected['expected_suppressed_actions'], 0, 50 )
			: array();
		$context['antispam_profile'] = isset( $expected['antispam_profile'] ) && is_array( $expected['antispam_profile'] )
			? $expected['antispam_profile']
			: array();
		$context['form_implementation'] = sanitize_key( isset( $expected['form_implementation'] ) ? $expected['form_implementation'] : ( isset( $expected['workflow']['implementation'] ) ? $expected['workflow']['implementation'] : '' ) );
		return $context;
	}

	/** Authorize an incoming CF7 REST request carrying a valid test token. */
	public function maybe_authorize_form_test_request() {
		$this->maybe_authorize_form_test_submission( 'contact_form_7' );
	}

	/** Isolate a NinjaTeam Next request before the native validator runs. */
	public function authorize_cf7mls_test_step( $response, $handler, $request ) {
		if ( null !== $response || 'POST' !== $request->get_method() || '/cf7mls/v1/cf7mls_validation' !== rtrim( $request->get_route(), '/' ) ) {
			return $response;
		}
		$credentials = $this->request_form_test_credentials();
		if ( ! $credentials['run_id'] && ! $credentials['token'] ) {
			return $response;
		}

		$stored = get_transient( $this->form_test_transient_key( $credentials['run_id'] ) );
		$posted = $request->get_body_params()['_wpcf7'] ?? '';
		if ( ! is_array( $stored ) || ! empty( $stored['used'] )
			|| empty( $stored['authorization_token'] ) || ! hash_equals( $stored['authorization_token'], $credentials['token'] )
			|| 'contact_form_7' !== ( $stored['provider'] ?? '' ) || empty( $stored['workflow']['step_validation_url'] )
			|| ! is_scalar( $posted ) || (string) $posted !== (string) $stored['form_id'] ) {
			return new WP_Error( 'siteassure_cf7_step_not_authorized', __( 'The controlled Contact Form 7 step was not authorized.', 'site-assurance' ), array( 'status' => 409 ) );
		}
		$context = $this->validate_form_test_token( $credentials['token'], $stored );
		if ( is_wp_error( $context ) ) {
			return $context;
		}

		$callback = $handler['callback'] ?? null;
		$method   = is_array( $callback ) ? ( $callback[1] ?? '' ) : $callback;
		if ( ! in_array( $method, array( 'cf7mls_validation_callback', 'cf7mls_validation_callback_new' ), true )
			|| 'yes' === get_post_meta( $stored['form_id'], '_cf7mls_db_save_every_step', true )
			|| isset( $request->get_body_params()['_cf7mls_db_form_data_id'] ) ) {
			return new WP_Error( 'siteassure_cf7_step_unsafe', __( 'The Contact Form 7 step cannot be isolated from partial-entry storage or a custom validator.', 'site-assurance' ), array( 'status' => 409 ) );
		}

		$context['request_transport'] = 'workflow_preflight';
		if ( ! $this->form_auditor->authorize_cloud_cf7_test( $context ) ) {
			return new WP_Error( 'siteassure_cf7_step_not_authorized', __( 'The controlled Contact Form 7 step was not authorized.', 'site-assurance' ), array( 'status' => 409 ) );
		}
		// Some NinjaTeam integrations call CF7 submit even for intermediate validation.
		add_filter( 'wpcf7_skip_mail', '__return_true', PHP_INT_MAX );
		add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
		return $response;
	}

	/**
	 * Authenticate the private Ninja Forms page before CAPTCHA initialization.
	 * Rendering preserves the one-time authorization for the native submission.
	 */
	public function maybe_authorize_ninja_test_render() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The expiring signed proof is checked below.
		$method = $_SERVER['REQUEST_METHOD'] ?? '';
		$proof = $_COOKIE['__Host-siteassure-ninja-render'] ?? '';
		$run_id = $_GET['_siteassure_transaction'] ?? '';
		if ( 'GET' !== $method || wp_doing_ajax() || ! is_string( $proof ) || ! preg_match( '/^[a-f0-9]{64}$/D', $proof )
			|| ! is_string( $run_id ) || ! preg_match( '/^[a-zA-Z0-9_-]{1,128}$/D', $run_id ) ) {
			return;
		}
		$stored = get_transient( $this->form_test_transient_key( $run_id ) );
		if ( ! is_array( $stored ) || 'ninja_forms' !== ( $stored['provider'] ?? '' ) || ! empty( $stored['used'] )
			|| empty( $stored['authorization_token'] ) || empty( $stored['prepared_form_url'] ) ) {
			return;
		}
		$expected = hash_hmac( 'sha256', "ninjaforms-render-v1\n" . $stored['form_id'], $stored['authorization_token'] );
		if ( ! hash_equals( $expected, $proof ) ) {
			return;
		}
		$uri = $_SERVER['REQUEST_URI'] ?? '';
		if ( ! is_string( $uri ) ) {
			return;
		}
		$request = wp_parse_url( wp_unslash( $uri ) );
		$target = wp_parse_url( $stored['prepared_form_url'] );
		parse_str( $request['query'] ?? '', $query );
		parse_str( $target['query'] ?? '', $target_query );
		unset( $query['_siteassure_transaction'], $target_query['_siteassure_transaction'] );
		ksort( $query );
		ksort( $target_query );
		if ( untrailingslashit( $request['path'] ?? '/' ) !== untrailingslashit( $target['path'] ?? '/' ) || $query !== $target_query ) {
			return;
		}
		$context = $this->validate_form_test_token( $stored['authorization_token'], $stored );
		if ( is_wp_error( $context ) || ! $this->form_auditor->authorize_cloud_ninja_render( $context ) ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
		header( 'Cache-Control: private, no-store, max-age=0' );
		header( 'X-SiteAssure-Ninja-Render: authorized' );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	/** Authenticate marked Ninja Forms AJAX requests before native processing. */
	public function maybe_authorize_ninja_test_request() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Signed request and native nonce are checked below.
		$action = $_REQUEST['action'] ?? '';
		if ( ! wp_doing_ajax() || ! in_array( $action, array( 'nf_ajax_submit', 'nf_fu_upload' ), true ) ) {
			return;
		}
		$credentials = $this->request_form_test_credentials();
		if ( ! $credentials['run_id'] && ! $credentials['token'] && ! isset( $_SERVER['HTTP_X_WP_SITEASSURE_TEST_RUN'] ) && ! isset( $_SERVER['HTTP_X_WP_SITEASSURE_TEST_TOKEN'] ) ) {
			return;
		}
		$reject = static function () {
			wp_send_json_error( array( 'code' => 'siteassure_ninja_test_not_authorized' ), 409 );
		};
		$run_id = $credentials['run_id'];
		$stored = $run_id ? get_transient( $this->form_test_transient_key( $run_id ) ) : false;
		if ( ! is_array( $stored ) || 'ninja_forms' !== ( $stored['provider'] ?? '' ) || ! empty( $stored['used'] )
			|| empty( $stored['authorization_token'] ) || ! hash_equals( $stored['authorization_token'], $credentials['token'] ) ) {
			$reject();
		}
		$context = $this->validate_form_test_token( $credentials['token'], $stored );
		$adapter = $this->form_auditor->get_adapter( 'ninjaforms' );
		if ( is_wp_error( $context ) || ! $adapter || ! $adapter->is_available() ) {
			$reject();
		}
		$form_id = (string) $context['form_id'];
		$claim = 'siteassure_ninja_claim_' . hash( 'sha256', $run_id );
		if ( 'nf_fu_upload' === $action ) {
			if ( get_option( $claim, false ) ) {
				$reject();
			}
			$upload_nonce = $_POST['nonce'] ?? '';
			$posted_form = $_POST['form_id'] ?? '';
			$posted_field = $_POST['field_id'] ?? '';
			if ( ! is_string( $posted_form ) || ! is_string( $posted_field ) || ! preg_match( '/^' . preg_quote( $form_id, '/' ) . '(?:_\d+)?$/D', $posted_form )
				|| ! preg_match( '/^([1-9]\d{0,9})(?:_\d+)?$/D', $posted_field, $field )
				|| ! is_string( $upload_nonce ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $upload_nonce ) ), 'nf-file-upload-' . $field[1] )
				|| ! $adapter->authorize_upload( $context, absint( $field[1] ), $_FILES ) ) {
				$reject();
			}
			return;
		}

		$raw = $_POST['formData'] ?? '';
		$payload = is_string( $raw ) && strlen( $raw ) <= 524288 ? json_decode( wp_unslash( $raw ), true, 20 ) : null;
		$posted_id = $payload['id'] ?? null;
		$nonce = $_POST['security'] ?? '';
		$nonce_timestamp = $_POST['nonce_ts'] ?? '';
		if ( isset( $_POST['nf_resume'] ) || ! is_array( $payload['fields'] ?? null ) || ( ! is_int( $posted_id ) && ! is_string( $posted_id ) )
			|| ! preg_match( '/^' . preg_quote( $form_id, '/' ) . '(?:_\d+)?$/D', (string) $posted_id )
			|| ! is_string( $nonce ) || ! is_string( $nonce_timestamp ) || ( '' !== $nonce_timestamp && ! ctype_digit( $nonce_timestamp ) )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $nonce ) ), 'ninja_forms_display_nonce' . ( $nonce_timestamp ? '_' . $nonce_timestamp : '' ) )
			|| ! $this->form_auditor->authorize_cloud_ninja_test( $context, $payload ) ) {
			$reject();
		}
		if ( ! add_option( $claim, '1', '', false ) ) {
			$reject();
		}
		wp_schedule_single_event( $context['expires'] + MINUTE_IN_SECONDS, 'siteassure_cleanup_ninja_test_claim', array( $claim ) );
		$stored['used'] = true;
		set_transient( $this->form_test_transient_key( $run_id ), $stored, 5 * MINUTE_IN_SECONDS );
		$this->authorized_form_test = $context;
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	public function cleanup_ninja_test_claim( $option ) {
		if ( is_string( $option ) && preg_match( '/^siteassure_ninja_claim_[a-f0-9]{64}$/D', $option ) ) {
			delete_option( $option );
		}
	}

	public function maybe_authorize_wpforms_form_test_request() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_scalar( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		if ( 'GET' === $method && isset( $_COOKIE['__Host-siteassure-wpforms-render'] ) ) {
			$this->maybe_authorize_wpforms_test_render();
		}
		$credentials = $this->request_form_test_credentials();
		if ( 'GET' === $method && isset( $_COOKIE['__Host-siteassure-gravity-render'], $_GET['_siteassure_transaction'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Signed proof is checked below.
			$rendered_run = siteassure_sanitize_request( wp_unslash( $_GET['_siteassure_transaction'] ), 'text' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$proof = siteassure_sanitize_request( wp_unslash( $_COOKIE['__Host-siteassure-gravity-render'] ), 'text' );
			if ( preg_match( '/^[a-f0-9]{64}$/D', $proof ) && preg_match( '/^[a-zA-Z0-9_-]{1,100}$/D', $rendered_run ) ) {
				$prepared = get_transient( $this->form_test_transient_key( $rendered_run ) );
				if ( is_array( $prepared ) && 'gravity_forms' === ( $prepared['provider'] ?? '' ) && empty( $prepared['used'] ) && ! empty( $prepared['authorization_token'] )
					&& hash_equals( hash_hmac( 'sha256', "gravityforms-render-v1\n" . $prepared['form_id'], $prepared['authorization_token'] ), $proof ) ) {
					$credentials = array( 'run_id' => $rendered_run, 'token' => $prepared['authorization_token'] );
				}
			}
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Only classify the request before checking the signed token.
		$action = isset( $_POST['action'] ) && is_string( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';
		$wpforms_post = 'POST' === $method && ( isset( $_POST['wpforms']['id'] ) || 'wpforms_submit' === $action || SiteAssure_WPForms_Test_Uploads::is_upload_action( $action ) );
		$gravity_post = 'POST' === $method && ( isset( $_POST['gform_submit'] ) || in_array( $action, array( 'gf_submit_form', 'gf_submit', 'gform_submit_form' ), true ) );
		$elementor_post = 'POST' === $method && in_array( $action, array( 'elementor_pro_forms_send_form', 'elementor_pro_atomic_forms_send_form' ), true );
		$elementor_test_marked = $elementor_post && ( isset( $_POST['_siteassure_test_run'] ) || isset( $_POST['_siteassure_test_token'] ) || isset( $_SERVER['HTTP_X_WP_SITEASSURE_TEST_RUN'] ) || isset( $_SERVER['HTTP_X_WP_SITEASSURE_TEST_TOKEN'] ) );
		if ( $gravity_post && ! $credentials['run_id'] && ! $credentials['token'] && isset( $_POST['formData'] ) && is_string( $_POST['formData'] ) ) {
			$parameters = array();
			parse_str( wp_unslash( $_POST['formData'] ), $parameters );
			$credentials['run_id'] = isset( $parameters['_siteassure_test_run'] ) && is_string( $parameters['_siteassure_test_run'] ) ? sanitize_text_field( $parameters['_siteassure_test_run'] ) : '';
			$credentials['token'] = isset( $parameters['_siteassure_test_token'] ) && is_string( $parameters['_siteassure_test_token'] ) ? sanitize_text_field( $parameters['_siteassure_test_token'] ) : '';
		}
		$formidable_action = $action ?: ( isset( $_GET['action'] ) && is_string( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '' );
		$formidable_post = 'POST' === $method && ( isset( $_POST['frm_action'], $_POST['form_id'] )
			|| in_array( $formidable_action, array( 'frm_entries_create', 'frm_entries_update', 'frm_entries_validate', 'frm_submit_form', 'frm_validate_form' ), true ) );
		$formidable_test_marked = $formidable_post && ( isset( $_POST['_siteassure_test_run'] ) || isset( $_POST['_siteassure_test_token'] )
			|| isset( $_SERVER['HTTP_X_WP_SITEASSURE_TEST_RUN'] ) || isset( $_SERVER['HTTP_X_WP_SITEASSURE_TEST_TOKEN'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( ! $credentials['run_id'] && ! $credentials['token'] && ! $formidable_test_marked && ! $elementor_test_marked ) {
			return;
		}
		$stored = $credentials['run_id'] ? get_transient( $this->form_test_transient_key( $credentials['run_id'] ) ) : false;
		$provider = is_array( $stored ) ? sanitize_key( $stored['provider'] ?? '' ) : '';
		$formidable_post = $formidable_post || ( 'POST' === $method && 'formidable_forms' === $provider );
		$rejection_code = $formidable_post ? 'siteassure_formidable_test_not_authorized' : ( $wpforms_post ? 'siteassure_wpforms_test_not_authorized' : ( $gravity_post ? 'siteassure_gravity_test_not_authorized' : '' ) );
		if ( $elementor_post ) $rejection_code = 'siteassure_elementor_test_not_authorized';
		if ( $wpforms_post && wp_doing_ajax() && SiteAssure_WPForms_Test_Uploads::is_upload_action( $action ) && ! empty( $stored['authorization_token'] ) ) {
			$proof = isset( $_SERVER['HTTP_X_WP_SITEASSURE_UPLOAD_PROOF'] ) && is_string( $_SERVER['HTTP_X_WP_SITEASSURE_UPLOAD_PROOF'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WP_SITEASSURE_UPLOAD_PROOF'] ) ) : '';
			$expected = hash_hmac( 'sha256', "wpforms-modern-upload-v1\n" . (string) $stored['form_id'], (string) $stored['authorization_token'] );
			if ( hash_equals( $expected, $proof ) ) {
				$credentials['token'] = $stored['authorization_token'];
			}
		}
		if ( ! in_array( $provider, array( 'contact_form_7', 'wpforms', 'gravity_forms', 'formidable_forms', 'elementor_forms', 'divi_forms' ), true ) || empty( $stored['authorization_token'] ) || ! hash_equals( (string) $stored['authorization_token'], $credentials['token'] ) ) {
			if ( $rejection_code ) {
				wp_send_json_error( array( 'code' => $rejection_code ), 409 );
			}
			return;
		}
		$context = $this->validate_form_test_token( $credentials['token'], $stored );
		if ( is_wp_error( $context ) ) {
			if ( $rejection_code ) {
				wp_send_json_error( array( 'code' => $rejection_code ), 409 );
			}
			return;
		}

		if ( $wpforms_post && ( 'wpforms' !== $provider || ! empty( $stored['used'] ) ) ) {
			wp_send_json_error( array( 'code' => 'siteassure_wpforms_test_not_authorized' ), 409 );
		}
		if ( $formidable_post && 'formidable_forms' !== $provider ) {
			wp_send_json_error( array( 'code' => 'siteassure_formidable_test_not_authorized' ), 409 );
		}
		if ( $wpforms_post && wp_doing_ajax() && $this->authorize_wpforms_test_upload( $stored, $context, $action ) ) {
			return;
		}
		if ( in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			if ( 'contact_form_7' === $provider ) {
				$this->form_auditor->authorize_cloud_cf7_test( $context );
			} elseif ( 'gravity_forms' === $provider && empty( $stored['used'] ) && ! empty( $stored['prepared_form_url'] ) ) {
				$request_path = wp_parse_url( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ), PHP_URL_PATH );
				if ( untrailingslashit( (string) $request_path ) === untrailingslashit( (string) wp_parse_url( $stored['prepared_form_url'], PHP_URL_PATH ) )
					&& $this->form_auditor->authorize_cloud_gravity_forms_test( $context ) ) {
					if ( ! defined( 'DONOTCACHEPAGE' ) ) {
						define( 'DONOTCACHEPAGE', true );
					}
					nocache_headers();
				}
			} elseif ( 'formidable_forms' === $provider ) {
				$this->form_auditor->authorize_cloud_formidable_test( $context );
			} elseif ( 'elementor_forms' === $provider ) {
				$this->form_auditor->authorize_cloud_elementor_forms_test( $context );
			} elseif ( 'divi_forms' === $provider ) {
				$this->form_auditor->authorize_cloud_divi_forms_test( $context );
			}
			return;
		}
		$this->maybe_authorize_form_test_submission( $provider, $credentials, $stored, $context );
		if ( $elementor_post && ( 'elementor_forms' !== $provider || ! $this->authorized_form_test ) ) {
			wp_send_json_error( array( 'code' => 'siteassure_elementor_test_not_authorized' ), 409 );
		}
		if ( $gravity_post && ! $this->form_auditor->is_cloud_gravity_forms_test_running() ) {
			wp_send_json_error( array( 'code' => 'siteassure_gravity_test_not_authorized' ), 409 );
		}
		if ( $wpforms_post && ! $this->authorized_form_test ) {
			wp_send_json_error( array( 'code' => 'siteassure_wpforms_test_not_authorized' ), 409 );
		}
		if ( $formidable_post && ! $this->form_auditor->is_cloud_formidable_test_running() ) {
			wp_send_json_error( array( 'code' => 'siteassure_formidable_test_not_authorized' ), 409 );
		}
	}

	/** Authenticate the private test page before WPForms initializes CAPTCHA. */
	private function maybe_authorize_wpforms_test_render() {
		$proof = is_string( $_COOKIE['__Host-siteassure-wpforms-render'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['__Host-siteassure-wpforms-render'] ) ) : '';
		if ( ! preg_match( '/^[a-f0-9]{64}$/D', $proof ) || wp_doing_ajax() ) {
			return;
		}
		$uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$request = wp_parse_url( $uri );
		parse_str( $request['query'] ?? '', $query );
		$run_id = $query['_siteassure_transaction'] ?? '';
		if ( ! is_string( $run_id ) || ! preg_match( '/^[a-zA-Z0-9_-]{1,128}$/D', $run_id ) ) {
			return;
		}
		$stored = get_transient( $this->form_test_transient_key( $run_id ) );
		if ( ! is_array( $stored ) || 'wpforms' !== ( $stored['provider'] ?? '' ) || ! empty( $stored['used'] )
			|| empty( $stored['authorization_token'] ) || empty( $stored['wpforms_render_url'] ) ) {
			return;
		}
		$expected = hash_hmac( 'sha256', "wpforms-render-v1\n" . (string) $stored['form_id'], $stored['authorization_token'] );
		if ( ! hash_equals( $expected, $proof ) ) {
			return;
		}
		$target = wp_parse_url( $stored['wpforms_render_url'] );
		parse_str( $target['query'] ?? '', $target_query );
		unset( $query['_siteassure_transaction'], $target_query['_siteassure_transaction'] );
		ksort( $query );
		ksort( $target_query );
		if ( rtrim( $request['path'] ?? '/', '/' ) !== rtrim( $target['path'] ?? '/', '/' ) || $query !== $target_query ) {
			return;
		}
		$context = $this->validate_form_test_token( $stored['authorization_token'], $stored );
		if ( is_wp_error( $context ) || ! $this->form_auditor->authorize_cloud_wpforms_test( $context ) ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
		header( 'Cache-Control: private, no-store, max-age=0' );
		header( 'X-SiteAssure-WPForms-Render: authorized' );
	}

	/** Keep the final submission authorization available during a native upload. */
	private function authorize_wpforms_test_upload( $stored, $context, $action ) {
		if ( ! SiteAssure_WPForms_Test_Uploads::is_upload_action( $action ) ) {
			return false;
		}
		// The caller has already authenticated the expiring SiteAssure test token.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$form_id = $_POST['form_id'] ?? ( $_POST['formId'] ?? '' );
		$field_id = $_POST['field_id'] ?? ( $_POST['fieldId'] ?? '' );
		$uuid = $_POST['dzuuid'] ?? '';
		$name = $_POST['name'] ?? '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( ! is_string( $form_id ) || ! is_string( $field_id ) || (string) $context['form_id'] !== $form_id
			|| ! in_array( $field_id, $stored['wpforms_modern_upload_fields'] ?? array(), true )
			|| ! is_string( $uuid ) || ! preg_match( '/^[a-zA-Z0-9-]{1,80}$/D', $uuid )
			|| ! SiteAssure_WPForms_Test_Uploads::matches_fixture( $action, 'wpforms_' . $form_id . '_' . $field_id, $name, $_FILES )
			|| ! SiteAssure_WPForms_Test_Uploads::isolate( $context['run_id'], true ) ) {
			wp_send_json_error( array( 'code' => 'siteassure_wpforms_upload_not_authorized' ), 409 );
		}
		return true;
	}

	/** Authorize and consume one provider-specific form submission request. */
	private function maybe_authorize_form_test_submission( $provider, $credentials = array(), $stored = array(), $context = null ) {
		if ( $this->authorized_form_test ) {
			return;
		}
		$provider    = sanitize_key( $provider );
		$credentials = $credentials ? $credentials : $this->request_form_test_credentials();
		$run_id      = isset( $credentials['run_id'] ) ? sanitize_text_field( $credentials['run_id'] ) : '';
		$token       = isset( $credentials['token'] ) ? sanitize_text_field( $credentials['token'] ) : '';
		if ( ! $run_id || ! $token ) {
			return;
		}
		$stored = $stored ? $stored : get_transient( $this->form_test_transient_key( $run_id ) );
		if ( ! is_array( $stored ) || ! empty( $stored['used'] ) || empty( $stored['authorization_token'] ) || ! hash_equals( (string) $stored['authorization_token'], $token ) || $provider !== sanitize_key( isset( $stored['provider'] ) ? $stored['provider'] : '' ) ) {
			return;
		}
		$context = is_array( $context ) ? $context : $this->validate_form_test_token( $token, $stored );
		if ( is_wp_error( $context ) ) {
			return;
		}

		$form_id           = $this->is_string_form_provider( $provider ) ? '' : 0;
		$gravity_form_data = array();
		if ( 'gravity_forms' === $provider && isset( $_POST['formData'] ) && is_string( $_POST['formData'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			parse_str( sanitize_text_field( wp_unslash( $_POST['formData'] ) ), $gravity_form_data ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}
		if ( 'contact_form_7' === $provider && isset( $_POST['_wpcf7'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$form_id = siteassure_sanitize_request( wp_unslash( $_POST['_wpcf7'] ), 'integer' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		} elseif ( 'wpforms' === $provider && isset( $_POST['wpforms']['id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$form_id = siteassure_sanitize_request( wp_unslash( $_POST['wpforms']['id'] ), 'integer' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		} elseif ( 'gravity_forms' === $provider ) {
			if ( isset( $_POST['gform_submit'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$form_id = siteassure_sanitize_request( wp_unslash( $_POST['gform_submit'] ), 'integer' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			} elseif ( isset( $_POST['form_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$form_id = siteassure_sanitize_request( wp_unslash( $_POST['form_id'] ), 'integer' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			} elseif ( isset( $gravity_form_data['gform_submit'] ) ) {
				$form_id = siteassure_sanitize_request( $gravity_form_data['gform_submit'], 'integer' );
			}
		} elseif ( 'formidable_forms' === $provider && isset( $_POST['form_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$form_id = siteassure_sanitize_request( wp_unslash( $_POST['form_id'] ), 'integer' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		} elseif ( 'elementor_forms' === $provider && isset( $_POST['form_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$form_id = sanitize_text_field( is_string( $_POST['form_id'] ) ? wp_unslash( $_POST['form_id'] ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		} elseif ( 'divi_forms' === $provider && isset( $_POST['_siteassure_divi_form_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$form_id = sanitize_text_field( is_string( $_POST['_siteassure_divi_form_id'] ) ? wp_unslash( $_POST['_siteassure_divi_form_id'] ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}
		$stored_form_id = $this->is_string_form_provider( $provider ) ? sanitize_text_field( $stored['form_id'] ) : absint( $stored['form_id'] );
		if ( 'elementor_forms' === $provider && SiteAssure_Utils::elementor_form_identity_parts( $stored_form_id )['document_id'] ) {
			$post_id = isset( $_POST['post_id'] ) && is_string( $_POST['post_id'] ) && preg_match( '/^[1-9][0-9]{0,19}$/D', $_POST['post_id'] ) ? $_POST['post_id'] : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Signed one-time token verified above.
			$form_id = SiteAssure_Utils::elementor_form_identity( $post_id, $form_id );
		}

		if ( ! $form_id || $form_id !== $stored_form_id ) {
			return;
		}
		if ( 'formidable_forms' === $provider ) {
			$adapter = $this->form_auditor->get_adapter( 'formidable' );
			// Older plugin versions may already have prepared a registration run.
			// Check both its saved mode and the current form before native processing.
			if ( ! empty( $stored['formidable_registration_validation'] ) || ! empty( $stored['formidable_registration_actions_suppressed'] ) || ! empty( $stored['formidable_verification_mail_expected'] )
				|| ! $adapter || ! $adapter->allows_cloud_submission( $form_id ) ) {
				wp_send_json_error( array( 'code' => 'siteassure_formidable_test_blocked' ), 409 );
			}
		}
		if ( 'wpforms' === $provider ) {
			if ( wp_doing_ajax() && ( $_POST['action'] ?? '' ) !== 'wpforms_submit' ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The signed token has already been verified.
				return;
			}
			$context['request_transport'] = wp_doing_ajax() ? 'wpforms_ajax' : 'standard_post';
			$context['wpforms_modern_upload_fields'] = $stored['wpforms_modern_upload_fields'] ?? array();
			if ( $context['wpforms_modern_upload_fields'] ) {
				$context['wpforms_upload_root'] = SiteAssure_WPForms_Test_Uploads::isolate( $run_id, false );
				if ( ! $context['wpforms_upload_root'] ) {
					wp_send_json_error( array( 'code' => 'siteassure_wpforms_upload_not_prepared' ), 409 );
				}
			}
		}

		// Same-page CF7 step plugins may validate through their own REST route before
		// the final Contact Form 7 feedback request. Authorize compatibility for
		// that preflight without consuming the one-time transaction. A normal page
		// POST is different: CF7 can submit without AJAX, so it must be consumed and
		// reported as the final provider request.
		$request_uri       = isset( $_SERVER['REQUEST_URI'] ) && is_scalar( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$decoded_uri       = rawurldecode( $request_uri );
		$rest_route        = isset( $_GET['rest_route'] ) && is_scalar( $_GET['rest_route'] ) ? sanitize_text_field( wp_unslash( $_GET['rest_route'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$rest_route        = sanitize_text_field( rawurldecode( $rest_route ) );
		if ( 'contact_form_7' === $provider ) {
			$rest_path    = (string) wp_parse_url( $decoded_uri, PHP_URL_PATH );
			$cf7mls_route = '/cf7mls/v1/cf7mls_validation';
			if ( rtrim( $rest_route, '/' ) === $cf7mls_route || substr( rtrim( $rest_path, '/' ), -strlen( $cf7mls_route ) ) === $cf7mls_route ) {
				// The REST callback guard checks the actual route and leaves the final token unused.
				return;
			}
		}
		$cf7_final_path    = '/contact-form-7/v1/contact-forms/' . $form_id . '/feedback';
		$is_cf7_final_post = false !== strpos( $request_uri, $cf7_final_path ) || false !== strpos( $decoded_uri, $cf7_final_path ) || false !== strpos( $rest_route, $cf7_final_path );
		if ( 'contact_form_7' === $provider && ! $is_cf7_final_post ) {
			$workflow_detected = ! empty( $stored['workflow']['detected'] );
			$preflight_marker  = isset( $_POST['cf7mls_step'] ) || isset( $_POST['cf7mls_next'] ) || isset( $_POST['cf7mls_back'] ) || isset( $_POST['_cf7mls'] ) || isset( $_POST['cf7msm_step'] ) || isset( $_POST['cf7msm_next'] ) || isset( $_POST['cf7msm_prev'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$is_rest_preflight = false !== strpos( $decoded_uri, '/wp-json/' ) || false !== strpos( $decoded_uri, 'rest_route=' ) || false !== strpos( $decoded_uri, 'admin-ajax.php' ) || wp_doing_ajax();
			if ( $is_rest_preflight || ( $workflow_detected && $preflight_marker ) ) {
				$context['request_transport'] = 'workflow_preflight';
				$this->form_auditor->authorize_cloud_cf7_test( $context );
				return;
			}
			$context['request_transport'] = 'standard_post';
		} elseif ( 'contact_form_7' === $provider ) {
			$context['request_transport'] = 'rest_ajax';
		}

		// Native Gravity Forms page turns post the form to validate the current page.
		// A positive target page means this is paging rather than the final submission,
		// so keep the one-time authorization available for the eventual target page 0 POST.
		$gravity_target_key  = 'gform_target_page_number_' . $form_id;
		$gravity_source_key  = 'gform_source_page_number_' . $form_id;
		$gravity_target_page = 0;
		$gravity_source_page = 0;
		if ( 'gravity_forms' === $provider ) {
			$gravity_target_page = isset( $_POST[ $gravity_target_key ] ) ? siteassure_sanitize_request( wp_unslash( $_POST[ $gravity_target_key ] ), 'integer' ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$gravity_source_page = isset( $_POST[ $gravity_source_key ] ) ? siteassure_sanitize_request( wp_unslash( $_POST[ $gravity_source_key ] ), 'integer' ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( ! $gravity_target_page && isset( $_POST['target_page'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$gravity_target_page = siteassure_sanitize_request( wp_unslash( $_POST['target_page'] ), 'integer' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			}
			if ( ! $gravity_source_page && isset( $_POST['source_page'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$gravity_source_page = siteassure_sanitize_request( wp_unslash( $_POST['source_page'] ), 'integer' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			}
			if ( ! $gravity_target_page && isset( $gravity_form_data[ $gravity_target_key ] ) ) {
				$gravity_target_page = siteassure_sanitize_request( $gravity_form_data[ $gravity_target_key ], 'integer' );
			}
			if ( ! $gravity_source_page && isset( $gravity_form_data[ $gravity_source_key ] ) ) {
				$gravity_source_page = siteassure_sanitize_request( $gravity_form_data[ $gravity_source_key ], 'integer' );
			}
		}
		if ( 'gravity_forms' === $provider && $gravity_target_page > 0 && $gravity_target_page !== $gravity_source_page ) {
			if ( ! $this->form_auditor->authorize_cloud_gravity_forms_test( $context ) ) {
				wp_send_json_error( array( 'code' => 'siteassure_gravity_test_not_authorized' ), 409 );
			}
			return;
		}

		// Native Formidable page turns submit the form to validate the current page.
		// Keep the transaction authorization available until the final submit request.
		$is_formidable_page_turn = 'formidable_forms' === $provider
			&& ( isset( $_POST['frm_next_page'] ) || isset( $_POST['frm_prev_page'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( $is_formidable_page_turn ) {
			$this->form_auditor->authorize_cloud_formidable_test( $context );
			return;
		}
		if ( 'elementor_forms' === $provider && 'elementor_atomic' === sanitize_key( isset( $context['form_implementation'] ) ? $context['form_implementation'] : '' ) ) {
			$context['request_transport'] = 'atomic_ajax_headers';
		}

		$stored['used'] = true;
		set_transient( $this->form_test_transient_key( $run_id ), $stored, 5 * MINUTE_IN_SECONDS );
		if ( 'wpforms' === $provider ) {
			$authorized = $this->form_auditor->authorize_cloud_wpforms_test( $context );
		} elseif ( 'gravity_forms' === $provider ) {
			$authorized = $this->form_auditor->authorize_cloud_gravity_forms_test( $context );
		} elseif ( 'formidable_forms' === $provider ) {
			$authorized = $this->form_auditor->authorize_cloud_formidable_test( $context );
		} elseif ( 'elementor_forms' === $provider ) {
			$authorized = $this->form_auditor->authorize_cloud_elementor_forms_test( $context );
		} elseif ( 'divi_forms' === $provider ) {
			$authorized = $this->form_auditor->authorize_cloud_divi_forms_test( $context );
		} else {
			$authorized = $this->form_auditor->authorize_cloud_cf7_test( $context );
		}
		if ( $authorized ) {
			$this->authorized_form_test = $context;
		} elseif ( 'gravity_forms' === $provider ) {
			wp_send_json_error( array( 'code' => 'siteassure_gravity_test_not_authorized' ), 409 );
		}
	}

	/** Read the one-time transaction credentials from form fields or headers. */
	private function request_form_test_credentials() {
		$run_id = isset( $_POST['_siteassure_test_run'] ) && is_scalar( $_POST['_siteassure_test_run'] ) ? sanitize_text_field( wp_unslash( $_POST['_siteassure_test_run'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$token  = isset( $_POST['_siteassure_test_token'] ) && is_scalar( $_POST['_siteassure_test_token'] ) ? sanitize_text_field( wp_unslash( $_POST['_siteassure_test_token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! $run_id && isset( $_SERVER['HTTP_X_WP_SITEASSURE_TEST_RUN'] ) ) {
			$run_id = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WP_SITEASSURE_TEST_RUN'] ) );
		}
		if ( ! $token && isset( $_SERVER['HTTP_X_WP_SITEASSURE_TEST_TOKEN'] ) ) {
			$token = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WP_SITEASSURE_TEST_TOKEN'] ) );
		}
		return array( 'run_id' => $run_id, 'token' => $token );
	}

	/** Report the request-scoped form outcome after WordPress finishes processing. */
	public function report_authorized_form_test_result() {
		if ( ! $this->authorized_form_test ) {
			return;
		}
		$result = $this->form_auditor->get_cloud_form_test_result();
		$run_id = isset( $this->authorized_form_test['run_id'] ) ? sanitize_text_field( $this->authorized_form_test['run_id'] ) : '';
		if ( $run_id && $result ) {
			$payload = array(
				'submission_status'   => isset( $result['submission_status'] ) ? $result['submission_status'] : 'failed',
				'mail_handoff_status' => isset( $result['mail_handoff_status'] ) ? $result['mail_handoff_status'] : 'unknown',
				'response_code'       => isset( $result['response_code'] ) ? $result['response_code'] : '',
				'response_message'    => isset( $result['response_message'] ) ? $result['response_message'] : '',
				'mail_successes'      => isset( $result['mail_successes'] ) ? absint( $result['mail_successes'] ) : 0,
				'mail_failures'       => isset( $result['mail_failures'] ) ? absint( $result['mail_failures'] ) : 0,
				'evidence'            => isset( $result['evidence'] ) && is_array( $result['evidence'] ) ? $result['evidence'] : array(),
			);
			if ( ! empty( $this->authorized_form_test['wpforms_upload_root'] ) ) {
				$cleaned = SiteAssure_WPForms_Test_Uploads::cleanup( $run_id );
				$payload['evidence']['upload_cleanup'] = $cleaned ? 'deleted' : 'failed';
				if ( $cleaned ) {
					wp_clear_scheduled_hook( SiteAssure_WPForms_Test_Uploads::CLEANUP_HOOK, array( $run_id ) );
				}
			}
			$this->deliver_form_test_site_result( $run_id, $payload );
		}
		delete_transient( $this->form_test_transient_key( $run_id ) );
		$this->authorized_form_test = array();
	}

	/** Send signed website evidence and retain retryable delivery failures. */
	private function deliver_form_test_site_result( $run_id, $payload ) {
		$payload['evidence']['result_recorded_at'] = $this->iso_now();
		$payload['evidence']['result_report_attempt'] = 1;
		$delivery = $this->signed_request( 'POST', 'form-tests/' . rawurlencode( $run_id ) . '/site-result', $payload );
		if ( is_wp_error( $delivery ) ) {
			if ( $this->is_retryable_error( $delivery ) ) {
				$this->queue_form_test_result( $run_id, $payload, 1 );
			} else {
				$this->log_form_test_result_delivery_failure( $run_id, $delivery );
			}
		}
	}

	/** Queue a privacy-safe form-test site result for bounded redelivery. */
	private function queue_form_test_result( $run_id, $payload, $attempts = 0 ) {
		$run_id = sanitize_text_field( $run_id );
		if ( ! $run_id || ! is_array( $payload ) ) {
			return;
		}
		$outbox = array_values(
			array_filter(
				$this->get_form_test_result_outbox(),
				static function ( $item ) use ( $run_id ) {
					return empty( $item['run_id'] ) || ! hash_equals( (string) $run_id, (string) $item['run_id'] );
				}
			)
		);
		$outbox[] = array(
			'run_id'       => $run_id,
			'payload'      => $payload,
			'attempts'     => absint( $attempts ),
			'next_attempt' => time() + 30,
			'created_at'   => time(),
		);
		if ( count( $outbox ) > 20 ) {
			$outbox = array_slice( $outbox, -20 );
		}
		$this->save_form_test_result_outbox( $outbox );
		if ( ! wp_next_scheduled( 'siteassure_cloud_form_test_results' ) ) {
			wp_schedule_single_event( time() + 30, 'siteassure_cloud_form_test_results' );
		}
	}

	/** Redeliver signed form-test results without re-running or retaining field data. */
	public function flush_form_test_result_outbox( $force = false ) {
		if ( ! $this->is_reporting_active() ) {
			return;
		}
		$now       = time();
		$remaining = array();
		foreach ( $this->get_form_test_result_outbox() as $item ) {
			$run_id  = isset( $item['run_id'] ) ? sanitize_text_field( $item['run_id'] ) : '';
			$payload = isset( $item['payload'] ) && is_array( $item['payload'] ) ? $item['payload'] : array();
			if ( ! $run_id || ! $payload ) {
				continue;
			}
			if ( ! $force && ! empty( $item['next_attempt'] ) && absint( $item['next_attempt'] ) > $now ) {
				$remaining[] = $item;
				continue;
			}
			$attempts = absint( isset( $item['attempts'] ) ? $item['attempts'] : 0 ) + 1;
			if ( empty( $payload['evidence'] ) || ! is_array( $payload['evidence'] ) ) {
				$payload['evidence'] = array();
			}
			$payload['evidence']['result_report_attempt'] = $attempts;
			$result = $this->signed_request( 'POST', 'form-tests/' . rawurlencode( $run_id ) . '/site-result', $payload );
			if ( ! is_wp_error( $result ) ) {
				continue;
			}
			if ( $attempts >= 6 || ! $this->is_retryable_error( $result ) ) {
				$this->log_form_test_result_delivery_failure( $run_id, $result );
				continue;
			}
			$item['payload']      = $payload;
			$item['attempts']     = $attempts;
			$item['next_attempt'] = $now + min( 10 * MINUTE_IN_SECONDS, 30 * (int) pow( 2, max( 0, $attempts - 1 ) ) );
			$remaining[]          = $item;
		}
		$this->save_form_test_result_outbox( $remaining );
		if ( $remaining && ! wp_next_scheduled( 'siteassure_cloud_form_test_results' ) ) {
			$next = min( array_map( static function ( $item ) { return absint( $item['next_attempt'] ); }, $remaining ) );
			wp_schedule_single_event( max( time() + 30, $next ), 'siteassure_cloud_form_test_results' );
		}
	}

	/** Record only delivery metadata after bounded site-result reporting fails. */
	private function log_form_test_result_delivery_failure( $run_id, $error ) {
		$this->logger->log_event(
			'cloud_form_test_result_delivery_failed',
			'warning',
			__( 'Cloud form-test result delivery failed', 'site-assurance' ),
			is_wp_error( $error ) ? $error->get_error_message() : __( 'The cloud result could not be delivered.', 'site-assurance' ),
			array( 'area' => 'cloud', 'run_reference' => substr( hash( 'sha256', (string) $run_id ), 0, 12 ) ),
			SiteAssure_Utils::fingerprint( array( 'cloud-form-result-delivery', $run_id, gmdate( 'Y-m-d-H' ) ) )
		);
	}

	/** Stable transient name for a one-time form-test authorization. */
	private function form_test_transient_key( $run_id ) {
		return 'siteassure_form_test_' . substr( hash( 'sha256', (string) $run_id ), 0, 32 );
	}

	/** Run one claimed cloud command and report completion. */
	private function execute_command( $command ) {
		$command_id   = isset( $command['id'] ) ? sanitize_text_field( $command['id'] ) : '';
		$command_type = isset( $command['command_type'] ) ? sanitize_key( $command['command_type'] ) : '';
		$command_payload = isset( $command['payload'] ) && is_array( $command['payload'] ) ? $command['payload'] : array();
		if ( ! $command_id || ! $command_type ) {
			return;
		}

		$result = null;
		switch ( $command_type ) {
			case 'heartbeat':
				$result = 'probe_public_access' === ( isset( $command_payload['operation'] ) ? sanitize_key( $command_payload['operation'] ) : '' )
					? $this->probe_public_access( $command_payload ) : $this->send_heartbeat();
				break;
			case 'sync_all':
				$result = $this->run_full_sync();
				break;
			case 'sync_capabilities':
				$result = 'stop_monitoring_plugin' === ( isset( $command_payload['operation'] ) ? sanitize_key( $command_payload['operation'] ) : '' )
					? $this->stop_monitoring_plugin( $command_payload ) : $this->send_capabilities();
				break;
			case 'sync_forms':
				$operation = isset( $command_payload['operation'] ) ? sanitize_key( $command_payload['operation'] ) : '';
				$result = 'update_inactivity_days' === $operation
					? $this->apply_cloud_form_inactivity_setting( $command_payload )
					: ( 'remove_form' === $operation ? $this->apply_cloud_monitor_setting( $command_payload )
						: ( 'reset_inactivity_timer' === $operation ? $this->apply_cloud_form_inactivity_reset( $command_payload ) : $this->send_form_monitors() ) );
				break;
			case 'sync_remote_monitors':
				$operation = isset( $command_payload['operation'] ) ? sanitize_key( $command_payload['operation'] ) : '';
				if ( 'accept_page_permalink' === $operation ) {
					$result = $this->apply_cloud_page_permalink( $command_payload );
					break;
				}
				if ( 'accept_permalink_structure' === $operation ) {
					$result = $this->apply_cloud_permalink_structure( $command_payload );
					break;
				}
				if ( in_array( $operation, array( 'confirm_update_fatal', 'confirm_fatal_impact' ), true ) ) {
					$credentials = $this->get_credentials();
					$result = empty( $credentials['site_id'] ) || ( $command_payload['site_id'] ?? '' ) !== $credentials['site_id']
						? new WP_Error( 'fatal_confirmation_site_invalid', __( 'The fatal confirmation belongs to another website.', 'site-assurance' ) )
						: siteassure()->fatal_assurance->apply_cloud_result( $command_payload );
					break;
				}
				$result = 'accept_content_baseline' === $operation ? $this->apply_cloud_content_baseline( $command_payload )
					: ( in_array( $operation, array( 'remove_critical_page', 'set_uptime' ), true )
						? $this->apply_cloud_monitor_setting( $command_payload ) : $this->send_remote_monitors() );
				break;
			case 'run_scan':
				$result = $this->run_and_sync_cloud_command_scan( array( 'command_type' => 'run_scan' ) );
				break;
			default:
				$result = new WP_Error( 'command_not_supported', __( 'This plugin version does not support the requested cloud command.', 'site-assurance' ) );
				break;
		}

		$command_operation      = isset( $command_payload['operation'] ) ? sanitize_key( $command_payload['operation'] ) : '';
		$include_command_result = 'run_scan' === $command_type
			|| ( 'sync_forms' === $command_type && in_array( $command_operation, array( 'update_inactivity_days', 'reset_inactivity_timer' ), true ) )
			|| ( 'heartbeat' === $command_type && 'probe_public_access' === $command_operation )
			|| ( 'sync_remote_monitors' === $command_type && in_array( $command_operation, array( 'accept_content_baseline', 'accept_permalink_structure', 'confirm_update_fatal', 'confirm_fatal_impact' ), true ) );
		if ( is_wp_error( $result ) ) {
			$payload = array(
				'status' => 'failed',
				'error'  => wp_html_excerpt( sanitize_text_field( $result->get_error_message() ), 500, '…' ),
			);
		} else {
			$command_result = array( 'completed_at' => $this->iso_now(), 'command_type' => $command_type );
			if ( $include_command_result && is_array( $result ) ) {
				$command_result = $result;
			}
			$payload        = array(
				'status' => 'completed',
				'result' => $command_result,
			);
		}
		$completion = $this->signed_request( 'POST', 'commands/' . rawurlencode( $command_id ) . '/complete', $payload );
		if ( ! is_wp_error( $completion ) ) {
			$this->mark_success( 'last_command_at' );
		}
	}

	/** Run a local command scan and prove its cloud delivery before acknowledgement. */
	private function run_and_sync_cloud_command_scan( $completion = array() ) {
		$scan = $this->scanner->run( 'cloud_command' );
		if ( is_wp_error( $scan ) ) {
			return $scan;
		}
		if ( empty( $scan['id'] ) ) {
			return new WP_Error( 'cloud_scan_not_saved', __( 'The assurance scan completed, but WordPress could not save its result.', 'site-assurance' ) );
		}
		$scan_run_id = $this->scan_run_id( $scan );
		$delivery    = $this->flush_outbox( true );
		if ( ! in_array( $scan_run_id, $delivery['delivered_run_ids'], true ) ) {
			return new WP_Error(
				'cloud_scan_sync_pending',
				__( 'The assurance scan completed locally, but its result could not be synchronized with SiteAssure Cloud yet. The result remains queued for delivery.', 'site-assurance' )
			);
		}
		return array_merge(
			is_array( $completion ) ? $completion : array(),
			array(
				'scan_run_id'   => $scan_run_id,
				'local_scan_id' => absint( $scan['id'] ),
				'score'         => max( 0, min( 100, absint( isset( $scan['score'] ) ? $scan['score'] : 0 ) ) ),
				'completed_at'  => ! empty( $scan['completed_at'] ) ? sanitize_text_field( $scan['completed_at'] ) : $this->iso_now(),
			)
		);
	}

	/** Apply an approved URL for the same still-published page. */
	private function apply_cloud_page_permalink( $payload ) {
		$credentials = $this->get_credentials();
		$id = absint( $payload['post_id'] ?? 0 );
		$old = SiteAssure_Utils::sanitize_monitor_url( $payload['old_url'] ?? '' );
		$new = SiteAssure_Utils::sanitize_monitor_url( $payload['new_url'] ?? '' );
		if ( ! $id || ! $old || ! $new || empty( $credentials['site_id'] ) || ( $payload['site_id'] ?? '' ) !== $credentials['site_id']
			|| ( $payload['revision'] ?? '' ) !== hash( 'sha256', $id . "\n" . $old . "\n" . $new ) ) {
			return new WP_Error( 'page_permalink_invalid', __( 'The reviewed page permalink could not be verified.', 'site-assurance' ) );
		}
		$settings = SiteAssure_Utils::get_settings();
		foreach ( (array) $settings['critical_pages'] as $index => $page ) {
			if ( $id !== absint( $page['post_id'] ?? 0 ) ) continue;
			$change = $this->scanner->critical_page_permalink_change( array( 'post_id' => $id, 'url' => $old ) );
			if ( $new !== ( $change['new_url'] ?? '' ) || ! in_array( $page['url'] ?? '', array( $old, $new ), true ) ) continue;
			$baselines = (array) get_option( 'siteassure_critical_page_content_baselines', array() );
			$old_key = sha1( strtolower( untrailingslashit( $old ) ) );
			$new_key = sha1( strtolower( untrailingslashit( $new ) ) );
			if ( isset( $baselines[ $old_key ] ) && ! isset( $baselines[ $new_key ] ) ) {
				$baselines[ $new_key ] = $baselines[ $old_key ];
				$baselines[ $new_key ]['url'] = $new;
				update_option( 'siteassure_critical_page_content_baselines', $baselines, false );
			}
			if ( $old === $page['url'] ) {
				$settings['critical_pages'][ $index ]['url'] = $new;
				if ( ! update_option( 'siteassure_settings', $settings, false ) && ( SiteAssure_Utils::get_settings()['critical_pages'][ $index ]['url'] ?? '' ) !== $new ) {
					return new WP_Error( 'page_permalink_save_failed', __( 'The reviewed address could not be saved.', 'site-assurance' ) );
				}
			}
			$result = $this->send_remote_monitors();
			if ( is_wp_error( $result ) ) $this->schedule_remote_monitor_sync();
			return $result;
		}
		return new WP_Error( 'page_permalink_stale', __( 'The page or its permalink changed. Review the current notification.', 'site-assurance' ) );
	}

	/** Accept only the exact permalink structure reviewed for this connected site. */
	private function apply_cloud_permalink_structure( $payload ) {
		$credentials = $this->get_credentials();
		$structure   = isset( $payload['current_structure'] ) && is_string( $payload['current_structure'] ) ? $payload['current_structure'] : '';
		$revision    = isset( $payload['permalink_revision'] ) && is_string( $payload['permalink_revision'] ) ? $payload['permalink_revision'] : '';
		$previous    = get_option( 'siteassure_permalink_expected_structure', null );
		if ( empty( $credentials['site_id'] ) || ( $payload['site_id'] ?? '' ) !== $credentials['site_id']
			|| '' === $structure || ! preg_match( '/^[a-f0-9]{64}$/D', $revision )
			|| ! hash_equals( hash( 'sha256', $structure ), $revision ) ) {
			return new WP_Error( 'cloud_permalink_acceptance_invalid', __( 'The accepted permalink structure could not be verified for this website.', 'site-assurance' ) );
		}
		// Do not sanitize the raw template: WordPress text sanitization removes
		// percent sequences in valid tags such as %day%, changing its revision.
		if ( (string) get_option( 'permalink_structure', '' ) !== $structure
			|| ! $this->scanner->accept_permalink_structure_baseline( $revision ) ) {
			return new WP_Error( 'cloud_permalink_acceptance_stale', __( 'The permalink structure changed after it was reviewed. Refresh the issue and review the current structure.', 'site-assurance' ) );
		}
		if ( get_option( 'siteassure_permalink_expected_structure', null ) !== $structure ) {
			return new WP_Error( 'cloud_permalink_acceptance_not_saved', __( 'WordPress could not save the accepted permalink comparison. Please try again.', 'site-assurance' ) );
		}
		if ( $previous !== $structure ) {
			$this->logger->log_event( 'permalink_baseline_accepted', 'info', __( 'Permalink structure accepted', 'site-assurance' ), __( 'The connected cloud account confirmed the current permalink structure as intentional.', 'site-assurance' ), array( 'area' => 'core', 'source' => 'cloud', 'permalink_revision' => $revision ) );
		}
		$result = $this->run_and_sync_cloud_command_scan(
			array(
				'operation'          => 'accept_permalink_structure',
				'site_id'            => $credentials['site_id'],
				'permalink_revision' => $revision,
				'accepted_structure' => $structure,
				'current_revision'   => $revision,
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( (string) get_option( 'permalink_structure', '' ) !== $structure ) {
			return new WP_Error( 'cloud_permalink_acceptance_stale', __( 'The permalink structure changed after it was reviewed. Refresh the issue and review the current structure.', 'site-assurance' ) );
		}
		return $result;
	}

	/** Remove an inactive or unavailable protected plugin by its exact saved basename. */
	private function stop_monitoring_plugin( $payload ) {
		$plugin = isset( $payload['plugin_file'] ) ? sanitize_text_field( $payload['plugin_file'] ) : '';
		if ( ! $plugin || $plugin === SITEASSURE_BASENAME || ! preg_match( '~^[a-zA-Z0-9_.-]+(?:/[a-zA-Z0-9_.-]+)?$~', $plugin ) ) {
			return new WP_Error( 'cloud_plugin_invalid', __( 'The protected plugin identifier is invalid.', 'site-assurance' ) );
		}
		$removed = $this->capabilities->stop_monitoring_plugin( $plugin );
		if ( is_wp_error( $removed ) ) return $removed;
		$settings = $removed['settings'];
		$this->scanner->reconcile_active_incidents_with_current_configuration( $settings );
		$scan = $this->scanner->run( 'cloud_command' );
		if ( is_wp_error( $scan ) ) return $scan;
		$capabilities = $this->send_capabilities();
		return is_wp_error( $capabilities ) ? $capabilities : array(
			'updated'     => true,
			'operation'   => 'stop_monitoring_plugin',
			'plugin_file' => $plugin,
			'installed'   => ! empty( $removed['installed'] ),
		);
	}

	/** Probe exactly one public URL already configured as a monitored page or tracked form. */
	private function probe_public_access( $payload ) {
		$url  = isset( $payload['url'] ) ? SiteAssure_Utils::sanitize_monitor_url( $payload['url'] ) : '';
		$home = SiteAssure_Utils::sanitize_monitor_url( home_url( '/' ) );
		if ( ! $url || ! $home || ! in_array( wp_parse_url( $url, PHP_URL_SCHEME ), array( 'http', 'https' ), true )
			|| strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) !== strtolower( (string) wp_parse_url( $home, PHP_URL_HOST ) )
			|| (int) wp_parse_url( $url, PHP_URL_PORT ) !== (int) wp_parse_url( $home, PHP_URL_PORT )
			|| wp_parse_url( $url, PHP_URL_USER ) || wp_parse_url( $url, PHP_URL_PASS ) ) {
			return new WP_Error( 'access_probe_url_invalid', __( 'The public access probe URL must belong to this website.', 'site-assurance' ) );
		}
		$allowed = array( $home );
		$settings = SiteAssure_Utils::get_settings();
		foreach ( isset( $settings['critical_pages'] ) ? (array) $settings['critical_pages'] : array() as $page ) {
			if ( ! empty( $page['url'] ) ) {
				$allowed[] = SiteAssure_Utils::sanitize_monitor_url( $page['url'] );
			}
		}
		foreach ( $this->form_auditor->get_forms() as $form ) {
			if ( ! empty( $form['tracked'] ) ) {
				$allowed[] = $this->primary_form_monitor_url( $form );
			}
		}
		if ( ! in_array( $url, $allowed, true ) ) {
			return new WP_Error( 'access_probe_not_monitored', __( 'This URL is no longer monitored by the website.', 'site-assurance' ) );
		}
		$started = microtime( true );
		$response = wp_safe_remote_get( $url, array(
			'timeout'             => 8,
			'redirection'         => 0,
			'reject_unsafe_urls'  => true,
			'sslverify'           => true,
			'limit_response_size' => 512,
			'user-agent'          => 'WP-SiteAssure-Plugin-AccessProbe/' . SITEASSURE_VERSION,
			'headers'             => array( 'Accept' => 'text/html,application/xhtml+xml;q=0.9,*/*;q=0.8' ),
		) );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'access_probe_request_failed', __( 'The website could not complete its anonymous public request.', 'site-assurance' ) );
		}
		return array(
			'operation'   => 'probe_public_access',
			'url'         => $url,
			'http_status' => (int) wp_remote_retrieve_response_code( $response ),
			'response_ms' => max( 0, (int) round( ( microtime( true ) - $started ) * 1000 ) ),
			'checked_at'  => $this->iso_now(),
		);
	}

	/**
	 * Apply a cloud-managed no-submission threshold and report the result.
	 *
	 * @param array $payload Command payload.
	 * @return array|WP_Error
	 */
	/** Apply only an authenticated, current cloud decision for a monitored page. */
	private function apply_cloud_content_baseline( $payload ) {
		$credentials = $this->get_credentials();
		$url = ! empty( $payload['url'] ) ? SiteAssure_Utils::sanitize_monitor_url( $payload['url'] ) : '';
		$revision = isset( $payload['revision'] ) ? sanitize_text_field( $payload['revision'] ) : '';
		$at = isset( $payload['accepted_at_utc'] ) ? (string) $payload['accepted_at_utc'] : '';
		$observed_at = isset( $payload['content_checked_at'] ) ? (string) $payload['content_checked_at'] : '';
		$utc = new DateTimeZone( 'UTC' );
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:s.v\Z', $at, $utc );
		$observed = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:s.v\Z', $observed_at, $utc );
		if ( empty( $credentials['site_id'] ) || ( $payload['site_id'] ?? '' ) !== $credentials['site_id']
			|| ! $url || ! $revision || ! $date || $date->format( 'Y-m-d\TH:i:s.v\Z' ) !== $at
			|| ! $observed || $observed->format( 'Y-m-d\TH:i:s.v\Z' ) !== $observed_at || $observed > $date
			|| $date->getTimestamp() > time() + 300 || ! isset( $payload['word_count'] ) || ! is_int( $payload['word_count'] )
			|| $payload['word_count'] < 0 || $payload['word_count'] > 10000000 ) {
			return new WP_Error( 'cloud_content_baseline_invalid', __( 'The accepted content baseline could not be verified for this website.', 'site-assurance' ) );
		}
		$result = array( 'operation' => 'accept_content_baseline', 'site_id' => $credentials['site_id'],
			'url' => $url, 'word_count' => $payload['word_count'], 'accepted_at_utc' => $at, 'revision' => $revision );
		$settings = SiteAssure_Utils::get_settings();
		$monitored = ! empty( $settings['cloud_uptime_monitoring'] )
			&& strtolower( untrailingslashit( $url ) ) === strtolower( untrailingslashit( home_url( '/' ) ) );
		foreach ( (array) ( $settings['critical_pages'] ?? array() ) as $page ) {
			if ( ! empty( $page['url'] ) && strtolower( untrailingslashit( $url ) ) === strtolower( untrailingslashit( $page['url'] ) ) ) $monitored = true;
		}
		if ( ! $monitored ) return array_merge( $result, array( 'outcome' => 'not_monitored' ) );
		$stored_baselines = get_option( 'siteassure_critical_page_content_baselines', null );
		$baselines = is_array( $stored_baselines ) ? $stored_baselines : array();
		$key = sha1( strtolower( untrailingslashit( $url ) ) );
		$baseline = isset( $baselines[ $key ] ) && is_array( $baselines[ $key ] ) ? $baselines[ $key ] : array();
		$previous_at = ! empty( $baseline['updated_at_utc'] ) ? $baseline['updated_at_utc']
			: ( ! empty( $baseline['updated_at'] ) ? get_gmt_from_date( $baseline['updated_at'], 'Y-m-d\TH:i:s.000\Z' ) : '' );
		if ( ( $baseline['cloud_revision'] ?? '' ) === $revision && $previous_at === $at && ( $baseline['word_count'] ?? null ) === $payload['word_count'] ) {
			return array_merge( $result, array( 'outcome' => 'already_applied' ) );
		}
		$refresh = $this->scanner->get_critical_page_content_refresh( $url );
		try {
			$previous = $previous_at ? new DateTimeImmutable( $previous_at, $utc ) : null;
			$edit = ! empty( $refresh['requested_at'] ) ? new DateTimeImmutable( $refresh['requested_at'], $utc ) : null;
		} catch ( Exception $error ) {
			return new WP_Error( 'cloud_content_baseline_timestamp', __( 'The local baseline timestamp needs to be checked before synchronization.', 'site-assurance' ) );
		}
		if ( ( $previous && $previous >= $date ) || ( $edit && $edit > $observed ) ) {
			$this->schedule_remote_monitor_sync();
			return array_merge( $result, array( 'outcome' => 'superseded' ) );
		}
		$baselines[ $key ] = array( 'url' => $url, 'word_count' => $payload['word_count'], 'accepted_by_user' => 1,
			'updated_at' => get_date_from_gmt( $date->format( 'Y-m-d H:i:s' ), 'Y-m-d H:i:s' ), 'updated_at_utc' => $at,
			'content_revision' => ! empty( $refresh['revision'] ) ? sanitize_text_field( $refresh['revision'] ) : ( $baseline['content_revision'] ?? '' ),
			'source' => 'cloud', 'cloud_revision' => $revision,
			'actor_id' => sanitize_text_field( $payload['actor_id'] ?? '' ), 'actor_email' => sanitize_text_field( $payload['actor_email'] ?? '' ) );
		if ( ! SiteAssure_Utils::compare_and_save_content_baselines( $stored_baselines, $baselines ) ) {
			return new WP_Error( 'cloud_content_baseline_save_failed', __( 'The baseline changed while synchronization was running. It will be retried.', 'site-assurance' ) );
		}
		$stored = $this->scanner->get_critical_page_content_baseline( $url );
		if ( ( $stored['cloud_revision'] ?? '' ) !== $revision || ( $stored['updated_at_utc'] ?? '' ) !== $at
			|| ( $stored['word_count'] ?? null ) !== $payload['word_count'] ) {
			return new WP_Error( 'cloud_content_baseline_save_failed', __( 'The accepted baseline could not be saved yet.', 'site-assurance' ) );
		}
		$this->logger->log_event( 'critical_page_content_baseline_synced', 'info', __( 'Cloud content baseline synchronized', 'site-assurance' ),
			sprintf( /* translators: %1$d: accepted word count, %2$s: monitored page URL. */ __( 'The cloud-accepted %1$d-word baseline was saved for %2$s.', 'site-assurance' ), $payload['word_count'], $url ),
			array_merge( array( 'area' => 'pages' ), $result, array( 'actor_id' => $payload['actor_id'] ?? null ) ) );
		$this->schedule_remote_monitor_sync();
		return array_merge( $result, array( 'outcome' => 'applied' ) );
	}

	private function apply_cloud_monitor_setting( $payload ) {
		$operation = isset( $payload['operation'] ) ? sanitize_key( $payload['operation'] ) : '';
		$settings  = SiteAssure_Utils::get_settings();
		if ( 'remove_form' === $operation ) {
			$key = isset( $payload['form_key'] ) ? sanitize_text_field( $payload['form_key'] ) : '';
			$tracked = $this->form_auditor->get_selected_form_keys();
			if ( ! $key ) return new WP_Error( 'cloud_form_invalid', __( 'A form identifier is required.', 'site-assurance' ) );
			if ( ! in_array( $key, $tracked, true ) ) return array( 'updated' => true, 'operation' => $operation, 'form_key' => $key );
			$settings['tracked_forms'] = array_values( array_diff( $tracked, array( $key ) ) );
			if ( 0 === strpos( $key, 'cf7:' ) ) {
				$settings['tracked_cf7_forms'] = array_values( array_diff( (array) ( isset( $settings['tracked_cf7_forms'] ) ? $settings['tracked_cf7_forms'] : array() ), array( absint( substr( $key, 4 ) ) ) ) );
			}
			if ( isset( $settings['form_inactivity_overrides'][ $key ] ) ) {
				unset( $settings['form_inactivity_overrides'][ $key ] );
			}
			if ( isset( $settings['form_inactivity_resets'][ $key ] ) ) {
				unset( $settings['form_inactivity_resets'][ $key ] );
			}
			update_option( 'siteassure_settings', $settings, false );
			$this->scanner->reconcile_active_incidents_with_current_configuration( $settings );
			do_action( 'siteassure_form_settings_changed' );
			$forms = $this->send_form_monitors();
			if ( is_wp_error( $forms ) ) return $forms;
			$remote = $this->send_remote_monitors();
			return is_wp_error( $remote ) ? $remote : array( 'updated' => true, 'operation' => $operation, 'form_key' => $key );
		}
		if ( 'remove_critical_page' === $operation ) {
			$key = isset( $payload['monitor_key'] ) ? sanitize_text_field( $payload['monitor_key'] ) : '';
			if ( 0 !== strpos( $key, 'critical-page:' ) ) return new WP_Error( 'cloud_page_invalid', __( 'This critical page cannot be removed.', 'site-assurance' ) );
			$pages = isset( $settings['critical_pages'] ) && is_array( $settings['critical_pages'] ) ? $settings['critical_pages'] : array();
			$found = false;
			foreach ( $pages as $index => $page ) {
				$url = isset( $page['url'] ) ? SiteAssure_Utils::sanitize_monitor_url( $page['url'] ) : '';
				$post_id = absint( isset( $page['post_id'] ) ? $page['post_id'] : 0 );
				$page_key = $post_id ? 'critical-page:post-' . $post_id : 'critical-page:' . substr( sha1( strtolower( untrailingslashit( $url ) ) ), 0, 20 );
				if ( $url && hash_equals( $page_key, $key ) ) { unset( $pages[ $index ] ); $found = true; break; }
			}
			if ( ! $found ) return array( 'updated' => true, 'operation' => $operation, 'monitor_key' => $key );
			$settings['critical_pages'] = array_values( $pages );
			update_option( 'siteassure_settings', $settings, false );
			$this->scanner->reconcile_active_incidents_with_current_configuration( $settings );
			do_action( 'siteassure_monitoring_settings_changed' );
			$result = $this->send_remote_monitors();
			return is_wp_error( $result ) ? $result : array( 'updated' => true, 'operation' => $operation, 'monitor_key' => $key );
		}
		if ( 'set_uptime' === $operation && isset( $payload['enabled'] ) && is_bool( $payload['enabled'] ) ) {
			$settings['cloud_uptime_monitoring'] = $payload['enabled'] ? 1 : 0;
			update_option( 'siteassure_settings', $settings, false );
			do_action( 'siteassure_monitoring_settings_changed' );
			$result = $this->send_remote_monitors();
			return is_wp_error( $result ) ? $result : array( 'updated' => true, 'operation' => $operation, 'enabled' => $payload['enabled'] );
		}
		return new WP_Error( 'cloud_monitor_setting_invalid', __( 'The cloud monitor setting is invalid.', 'site-assurance' ) );
	}

	private function apply_cloud_form_inactivity_setting( $payload ) {
		$form_key = isset( $payload['form_key'] ) ? sanitize_text_field( $payload['form_key'] ) : '';
		$days     = isset( $payload['inactivity_days'] ) ? absint( $payload['inactivity_days'] ) : -1;
		if ( ! $form_key || ! in_array( $days, array( 0, 3, 7, 14, 30 ), true ) ) {
			return new WP_Error( 'cloud_form_setting_invalid', __( 'The cloud form-monitoring setting is invalid.', 'site-assurance' ) );
		}

		$available_keys = array();
		foreach ( $this->form_auditor->get_forms() as $form ) {
			if ( ! empty( $form['key'] ) ) {
				$available_keys[] = sanitize_text_field( $form['key'] );
			}
		}
		if ( ! in_array( $form_key, $available_keys, true ) ) {
			return new WP_Error( 'cloud_form_not_found', __( 'The selected form is no longer available on this website.', 'site-assurance' ) );
		}

		$settings = SiteAssure_Utils::get_settings();
		$tracked  = isset( $settings['tracked_forms'] ) && is_array( $settings['tracked_forms'] ) ? $settings['tracked_forms'] : array();
		if ( ! in_array( $form_key, $tracked, true ) ) {
			$tracked[] = $form_key;
		}
		$settings['tracked_forms'] = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $tracked ) ) ) );
		$overrides = isset( $settings['form_inactivity_overrides'] ) && is_array( $settings['form_inactivity_overrides'] ) ? $settings['form_inactivity_overrides'] : array();
		$overrides[ $form_key ] = $days;
		$settings['form_inactivity_overrides'] = $overrides;
		update_option( 'siteassure_settings', $settings, false );
		do_action( 'siteassure_form_settings_changed' );

		$result = $this->send_form_monitors();
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return $this->run_and_sync_cloud_command_scan(
			array( 'updated' => true, 'form_key' => $form_key, 'inactivity_days' => $days )
		);
	}

	/** Persist only newer cloud-acknowledged reminder resets for tracked forms. */
	private function apply_cloud_inactivity_resets( $resets ) {
		if ( ! is_array( $resets ) || ! $resets ) return false;
		$settings = SiteAssure_Utils::get_settings();
		$tracked = $this->form_auditor->get_selected_form_keys();
		$stored = isset( $settings['form_inactivity_resets'] ) && is_array( $settings['form_inactivity_resets'] ) ? $settings['form_inactivity_resets'] : array();
		$changed = false;
		foreach ( array_slice( $resets, 0, 100 ) as $reset ) {
			if ( ! is_array( $reset ) ) continue;
			$key = isset( $reset['form_key'] ) ? sanitize_text_field( $reset['form_key'] ) : '';
			$at = isset( $reset['reset_at'] ) ? sanitize_text_field( $reset['reset_at'] ) : '';
			$timestamp = $at ? strtotime( $at ) : false;
			if ( ! in_array( $key, $tracked, true ) || ! $timestamp || $timestamp > time() + 300 ) continue;
			$previous = isset( $stored[ $key ] ) ? strtotime( $stored[ $key ] ) : false;
			if ( $previous && $previous >= $timestamp ) continue;
			$stored[ $key ] = gmdate( 'Y-m-d\TH:i:s\Z', $timestamp );
			$changed = true;
		}
		if ( $changed ) {
			$settings['form_inactivity_resets'] = $stored;
			update_option( 'siteassure_settings', $settings, false );
		}
		return $changed;
	}

	private function apply_cloud_form_inactivity_reset( $payload ) {
		$key = isset( $payload['form_key'] ) ? sanitize_text_field( $payload['form_key'] ) : '';
		$at = isset( $payload['inactivity_reset_at'] ) ? sanitize_text_field( $payload['inactivity_reset_at'] ) : '';
		if ( ! $key || ! $at || ! in_array( $key, $this->form_auditor->get_selected_form_keys(), true ) || ! strtotime( $at ) ) {
			return new WP_Error( 'cloud_form_reset_invalid', __( 'The no-submission reminder reset could not be verified.', 'site-assurance' ) );
		}
		$this->apply_cloud_inactivity_resets( array( array( 'form_key' => $key, 'reset_at' => $at ) ) );
		return $this->run_and_sync_cloud_command_scan(
			array( 'updated' => true, 'form_key' => $key, 'inactivity_reset_at' => $at )
		);
	}

	/**
	 * Synchronize the cloud-facing website state in one command.
	 *
	 * @return array|WP_Error
	 */
	private function run_full_sync() {
		$steps = array(
			'heartbeat'       => array( $this, 'send_heartbeat' ),
			'capabilities'    => array( $this, 'send_capabilities' ),
			'forms'           => array( $this, 'send_form_monitors' ),
			'remote_monitors' => array( $this, 'send_remote_monitors' ),
		);
		$completed = array();

		foreach ( $steps as $step => $callback ) {
			$result = call_user_func( $callback );
			if ( is_wp_error( $result ) ) {
				return new WP_Error(
					'full_sync_failed',
					sprintf(
						/* translators: 1: synchronization step, 2: error message. */
						__( 'Website synchronization stopped during %1$s: %2$s', 'site-assurance' ),
						str_replace( '_', ' ', $step ),
						$result->get_error_message()
					),
					array( 'step' => $step )
				);
			}
			$completed[] = $step;
		}

		return array(
			'synced'       => true,
			'completed_at' => $this->iso_now(),
			'steps'        => $completed,
		);
	}

	/** Opportunistically poll commands during administrator activity. */
	public function maybe_poll_commands() {
		if ( ! $this->is_reporting_active() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}
		$runtime = $this->get_runtime();
		$last    = ! empty( $runtime['last_commands_at'] ) ? strtotime( $runtime['last_commands_at'] ) : 0;
		if ( $last && ( time() - $last ) < 2 * MINUTE_IN_SECONDS ) {
			return;
		}
		if ( get_transient( 'siteassure_cloud_commands_lock' ) ) {
			return;
		}
		set_transient( 'siteassure_cloud_commands_lock', 1, 2 * MINUTE_IN_SECONDS );
		$this->poll_commands();
	}

	/** Synchronize newly discovered form locations with the cloud immediately. */
	public function sync_discovered_form_locations( $placements = array(), $state = array() ) {
		unset( $placements, $state );
		if ( ! $this->is_reporting_active() ) {
			return;
		}
		$form_result   = $this->send_form_monitors();
		$remote_result = $this->send_remote_monitors();
		if ( is_wp_error( $form_result ) || is_wp_error( $remote_result ) ) {
			$this->schedule_form_monitor_sync();
			$this->schedule_remote_monitor_sync();
		}
	}


	/** Schedule a near-term form monitor sync after activity or settings changes. */
	public function schedule_form_monitor_sync() {
		if ( ! $this->is_reporting_active() || wp_next_scheduled( 'siteassure_cloud_form_monitors_soon' ) ) {
			return;
		}
		wp_schedule_single_event( time() + 15, 'siteassure_cloud_form_monitors_soon' );
	}


	/** Send a bounded opportunistic heartbeat outside WP-Cron. */
	public function maybe_opportunistic_heartbeat() {
		if ( ! $this->is_reporting_active() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}
		$runtime = $this->get_runtime();
		$last    = ! empty( $runtime['last_heartbeat_at'] ) ? strtotime( $runtime['last_heartbeat_at'] ) : 0;
		if ( $last && ( time() - $last ) < 5 * MINUTE_IN_SECONDS ) {
			return;
		}
		if ( get_transient( 'siteassure_cloud_heartbeat_lock' ) ) {
			return;
		}
		set_transient( 'siteassure_cloud_heartbeat_lock', 1, 2 * MINUTE_IN_SECONDS );
		$this->send_heartbeat();
	}

	/** Schedule a capabilities refresh after plugin/theme changes. */
	public function schedule_capability_sync() {
		if ( $this->is_reporting_active() && ! wp_next_scheduled( 'siteassure_cloud_capabilities' ) ) {
			wp_schedule_single_event( time() + 90, 'siteassure_cloud_capabilities' );
		}
	}

	/** Queue a completed local scan for reliable cloud delivery. */
	public function queue_scan_report( $scan, $source = 'manual' ) {
		if ( ! $this->is_reporting_active() || ! is_array( $scan ) || empty( $scan['checks'] ) ) {
			return;
		}
		$payload = $this->scan_payload( $scan, $source );
		if ( empty( $payload['checks'] ) ) {
			return;
		}
		$outbox   = $this->get_outbox();
		$outbox[] = array(
			'id'          => wp_generate_uuid4(),
			'type'        => 'scan-results',
			'payload'     => $payload,
			'attempts'    => 0,
			'created_at'  => time(),
			'next_attempt'=> time(),
		);
		if ( count( $outbox ) > 20 ) {
			$outbox = array_slice( $outbox, -20 );
		}
		$this->save_outbox( $outbox );
		if ( ! wp_next_scheduled( 'siteassure_cloud_flush' ) ) {
			wp_schedule_single_event( time() + 5, 'siteassure_cloud_flush' );
		}
	}

	/**
	 * Deliver queued reports with bounded retries.
	 *
	 * @return array Delivery summary keyed by scan run identifier.
	 */
	public function flush_outbox( $force = false ) {
		$summary = array(
			'delivered_run_ids' => array(),
			'failed_run_ids'    => array(),
			'remaining_run_ids' => array(),
		);
		if ( ! $this->is_reporting_active() ) {
			return $summary;
		}
		$outbox = $this->get_outbox();
		if ( ! $outbox ) {
			$this->save_outbox( array() );
			return $summary;
		}

		$remaining = array();
		$now       = time();
		foreach ( $outbox as $item ) {
			if ( empty( $item['payload'] ) || ! is_array( $item['payload'] ) || empty( $item['type'] ) ) {
				continue;
			}
			$run_id = isset( $item['payload']['run_id'] ) ? sanitize_text_field( $item['payload']['run_id'] ) : '';
			if ( ! $force && ! empty( $item['next_attempt'] ) && absint( $item['next_attempt'] ) > $now ) {
				$remaining[] = $item;
				if ( $run_id ) {
					$summary['remaining_run_ids'][] = $run_id;
				}
				continue;
			}
			$result = $this->signed_post( sanitize_key( $item['type'] ), $item['payload'] );
			if ( ! is_wp_error( $result ) ) {
				$this->mark_success( 'last_scan_report_at' );
				if ( $run_id ) {
					$summary['delivered_run_ids'][] = $run_id;
				}
				continue;
			}
			if ( ! $this->is_retryable_error( $result ) ) {
				if ( $run_id ) {
					$summary['failed_run_ids'][] = $run_id;
				}
				$this->logger->log_event(
					'cloud_report_rejected',
					'warning',
					__( 'Cloud report rejected', 'site-assurance' ),
					$result->get_error_message(),
					array( 'area' => 'cloud', 'error_code' => $result->get_error_code() )
				);
				continue;
			}
			$item['attempts'] = absint( isset( $item['attempts'] ) ? $item['attempts'] : 0 ) + 1;
			if ( $item['attempts'] < 6 ) {
				$item['next_attempt'] = $now + min( 6 * HOUR_IN_SECONDS, (int) pow( 2, $item['attempts'] ) * 5 * MINUTE_IN_SECONDS );
				$remaining[] = $item;
				if ( $run_id ) {
					$summary['remaining_run_ids'][] = $run_id;
				}
			} elseif ( $run_id ) {
				$summary['failed_run_ids'][] = $run_id;
			}
		}
		$this->save_outbox( $remaining );
		if ( $remaining && ! wp_next_scheduled( 'siteassure_cloud_flush' ) ) {
			$next = min( array_map( static function( $item ) { return absint( $item['next_attempt'] ); }, $remaining ) );
			wp_schedule_single_event( max( time() + 60, $next ), 'siteassure_cloud_flush' );
		}
		return $summary;
	}


	/** Whether a failed cloud request is safe to retry automatically. */
	private function is_retryable_error( $error ) {
		if ( ! is_wp_error( $error ) ) {
			return false;
		}
		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? absint( $data['status'] ) : 0;
		if ( $status ) {
			return 429 === $status || $status >= 500;
		}
		$code = sanitize_key( $error->get_error_code() );
		if ( 0 === strpos( $code, 'auth_' ) || in_array( $code, array( 'validation_failed', 'invalid_json', 'route_not_found' ), true ) ) {
			return false;
		}
		return true;
	}

	/** Describe the locally saved WooCommerce checkout-journey configuration. */
	private function woocommerce_checkout_capability() {
		$settings         = SiteAssure_Utils::get_settings();
		$woocommerce     = SiteAssure_Utils::is_woocommerce_active();
		$profiles        = SiteAssure_Utils::checkout_profiles( $settings );
		$primary         = ! empty( $profiles[0] ) ? $profiles[0] : array();
		$product_id      = absint( isset( $primary['product_id'] ) ? $primary['product_id'] : 0 );
		$product         = $product_id && function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : false;
		$primary_candidates = SiteAssure_Utils::woocommerce_checkout_candidates( $product_id, 50 );
		$schedule        = isset( $settings['cloud_woocommerce_schedule'] ) ? sanitize_key( $settings['cloud_woocommerce_schedule'] ) : 'disabled';
		$schedule        = in_array( $schedule, array( 'disabled', 'daily', 'weekly' ), true ) ? $schedule : 'disabled';
		$post_update_enabled = ! empty( $settings['cloud_woocommerce_post_update'] );
		$ready_profiles  = array_filter( $profiles, static function( $profile ) {
			return ! empty( SiteAssure_Utils::woocommerce_checkout_candidates( ! empty( $profile['product_id'] ) ? absint( $profile['product_id'] ) : 0, 1 ) )
				&& ! empty( $profile['language'] ) && ! empty( $profile['currency'] ) && ! empty( $profile['expected_gateways'] );
		} );
		$expected        = array();
		foreach ( $profiles as $profile ) {
			$expected = array_merge( $expected, (array) $profile['expected_gateways'] );
		}
		$expected        = array_values( array_unique( array_filter( array_map( 'sanitize_key', $expected ) ) ) );
		$configured      = $product_id > 0 || ! empty( $expected ) || 'disabled' !== $schedule || $post_update_enabled;
		$ready           = $woocommerce && count( $ready_profiles ) === count( $profiles ) && ! empty( $ready_profiles );
		$issue_code      = '';
		$issue_message   = '';

		if ( ! $woocommerce ) {
			$issue_code    = 'woocommerce_inactive';
			$issue_message = __( 'WooCommerce is not active on the website.', 'site-assurance' );
		} elseif ( empty( $primary_candidates ) ) {
			$issue_code    = 'product_pool_empty';
			$issue_message = __( 'No purchasable, in-stock simple product or variable-product variation is available for checkout testing.', 'site-assurance' );
		} elseif ( count( $ready_profiles ) !== count( $profiles ) ) {
			$issue_code    = 'profiles_incomplete';
			$issue_message = __( 'Complete the currency, customer location, and expected gateways for every checkout profile.', 'site-assurance' );
		}

		return array(
			'enabled'                 => $woocommerce && $configured,
			'configured'              => $configured,
			'ready'                   => $ready,
			'product_id'              => $product_id ? (string) $product_id : '',
			'product_name'            => $product ? sanitize_text_field( $product->get_name() ) : ( $primary_candidates ? __( 'Automatic product selection', 'site-assurance' ) : '' ),
			'product_selection'       => $product_id ? 'specific' : 'automatic',
			'eligible_candidate_count'=> count( $primary_candidates ),
			'schedule'                => $schedule,
			'post_update_enabled'     => $post_update_enabled,
			'profile_count'           => count( $profiles ),
			'ready_profile_count'     => count( $ready_profiles ),
			'currency_adapter'        => SiteAssure_Utils::checkout_currency_adapter(),
			'checkout_access_mode'    => SiteAssure_Utils::woocommerce_checkout_access_mode(),
			'expected_gateways_count' => count( $expected ),
			'issue_code'              => $issue_code,
			'issue_message'           => $issue_message,
		);
	}

	/** Build cloud capability payload without transmitting secrets or form data. */
	private function capability_payload() {
		$forms = array(
			'contact_form_7' => false,
			'wpforms'        => false,
			'gravity_forms'  => false,
			'formidable_forms'=> false,
			'elementor_forms' => false,
			'divi_forms'      => false,
			'ninja_forms'     => false,
		);
		foreach ( $this->form_auditor->get_adapters() as $id => $adapter ) {
			$available = (bool) $adapter->is_available();
			if ( 'cf7' === $id ) {
				$forms['contact_form_7'] = $available;
			} elseif ( 'gravityforms' === $id ) {
				$forms['gravity_forms'] = $available;
			} elseif ( 'wpforms' === $id ) {
				$forms['wpforms'] = $available;
			} elseif ( 'formidable' === $id ) {
				$forms['formidable_forms'] = $available;
			} elseif ( 'elementor' === $id ) {
				$forms['elementor_forms'] = $available;
			} elseif ( 'divi' === $id ) {
				$forms['divi_forms'] = $available;
			} elseif ( 'ninjaforms' === $id ) {
				$forms['ninja_forms'] = $available;
			}
		}
		$technology_labels = array(
			'contact_form_7' => 'Contact Form 7',
			'wpforms'        => 'WPForms',
			'gravity_forms'  => 'Gravity Forms',
			'formidable_forms' => 'Formidable Forms',
			'elementor_forms' => 'Elementor Forms',
			'divi_forms'      => 'Divi Contact Forms',
			'ninja_forms'     => 'Ninja Forms',
		);
		$technologies = array();
		foreach ( $forms as $form_provider => $available ) {
			if ( $available && isset( $technology_labels[ $form_provider ] ) ) {
				$technologies[] = $technology_labels[ $form_provider ];
			}
		}
		if ( SiteAssure_Utils::is_woocommerce_active() ) {
			$technologies[] = 'WooCommerce';
		}
		$theme      = wp_get_theme();
		$theme_haystack = strtolower( implode( ' ', array_filter( array( $theme->get( 'Name' ), $theme->get_template(), $theme->get_stylesheet() ) ) ) );
		if ( post_type_exists( 'et_pb_layout' ) || defined( 'ET_BUILDER_VERSION' ) || false !== strpos( $theme_haystack, 'divi' ) ) {
			$technologies[] = 'Divi';
		}
		if ( class_exists( '\\Elementor\\Plugin' ) || did_action( 'elementor/loaded' ) ) {
			$technologies[] = 'Elementor';
		}

		// Builder detection is intentionally based on active plugins (and known
		// runtime markers), so an installed-but-unused builder is not advertised
		// as part of the site's technology profile.
		$active_plugin_files = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$network_active = (array) get_site_option( 'active_sitewide_plugins', array() );
			$active_plugin_files = array_merge( $active_plugin_files, array_keys( $network_active ) );
		}
		$active_plugin_haystack = strtolower( implode( ' ', $active_plugin_files ) );
		if ( ! function_exists( 'get_plugins' ) && defined( 'ABSPATH' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( function_exists( 'get_plugins' ) ) {
			$installed_plugins = get_plugins();
			foreach ( $active_plugin_files as $active_plugin_file ) {
				if ( isset( $installed_plugins[ $active_plugin_file ] ) ) {
					$plugin = $installed_plugins[ $active_plugin_file ];
					$plugin_signals = array();
					foreach ( array( 'Name', 'TextDomain', 'PluginURI' ) as $plugin_field ) {
						if ( isset( $plugin[ $plugin_field ] ) && '' !== (string) $plugin[ $plugin_field ] ) {
							$plugin_signals[] = (string) $plugin[ $plugin_field ];
						}
					}
					$active_plugin_haystack .= ' ' . strtolower( implode( ' ', $plugin_signals ) );
				}
			}
		}
		$builder_signatures = array(
			'SiteOrigin'     => array( 'siteorigin-panels', 'siteorigin-widgets', 'siteorigin' ),
			'SeedProd'       => array( 'seedprod', 'seedprod-pro' ),
			'Beaver Builder' => array( 'beaver-builder', 'beaver builder', 'fl-builder' ),
			'Bold Builder'   => array( 'bold-page-builder', 'bold-builder', 'bold builder' ),
			'WPBakery'       => array( 'js_composer', 'wpbakery', 'visual-composer' ),
			'Oxygen Builder' => array( 'oxygen', 'oxygen-builder', 'oxygen builder' ),
		);
		foreach ( $builder_signatures as $builder_label => $signatures ) {
			foreach ( $signatures as $signature ) {
				if ( false !== strpos( $active_plugin_haystack, $signature ) ) {
					$technologies[] = $builder_label;
					break;
				}
			}
		}
		if ( defined( 'WPB_VC_VERSION' ) || class_exists( 'Vc_Manager' ) ) {
			$technologies[] = 'WPBakery';
		}
		if ( class_exists( 'FLBuilder' ) ) {
			$technologies[] = 'Beaver Builder';
		}

		$antispam = array( 'maspik' => false, 'akismet' => false, 'wp_armour' => false );
		foreach ( $this->form_auditor->get_antispam_integrations() as $integration ) {
			$id = isset( $integration['id'] ) ? sanitize_key( $integration['id'] ) : '';
			if ( 'wp-armour' === $id ) {
				$id = 'wp_armour';
			}
			if ( isset( $antispam[ $id ] ) ) {
				$antispam[ $id ] = ! empty( $integration['active'] );
			}
		}

		$challenge_ids = array();
		$summary       = $this->form_auditor->get_challenge_summary();
		foreach ( isset( $summary['integrations'] ) ? (array) $summary['integrations'] : array() as $integration ) {
			if ( ! empty( $integration['id'] ) && ! empty( $integration['active'] ) ) {
				$challenge_ids[] = sanitize_key( $integration['id'] );
			}
		}

		$latest_scan = $this->logger->get_latest_scan();
		$latest_assurance = null;
		if ( is_array( $latest_scan ) && isset( $latest_scan['score'] ) ) {
			$created_timestamp = ! empty( $latest_scan['created_at'] ) ? strtotime( $latest_scan['created_at'] ) : time();
			$latest_assurance = array(
				'score'        => max( 0, min( 100, absint( $latest_scan['score'] ) ) ),
				'status'       => in_array( isset( $latest_scan['status'] ) ? sanitize_key( $latest_scan['status'] ) : '', array( 'pass', 'warning', 'critical' ), true ) ? sanitize_key( $latest_scan['status'] ) : 'pass',
				'completed_at' => ! empty( $latest_scan['completed_at'] ) ? sanitize_text_field( $latest_scan['completed_at'] ) : gmdate( 'Y-m-d\TH:i:s.000\Z', $created_timestamp ? $created_timestamp : time() ),
			);
		}

		$settings            = SiteAssure_Utils::get_settings();
		$protected_inventory = array_values( array_map( static function ( $plugin ) {
			return array( 'file' => $plugin['file'], 'name' => $plugin['name'], 'active' => (bool) $plugin['active'], 'installed' => true );
		}, array_filter( $this->capabilities->get_plugin_inventory(), static function ( $plugin ) {
			return ! empty( $plugin['protected'] );
		} ) ) );
		$reported_files       = array_fill_keys( array_map( static function ( $plugin ) { return $plugin['file']; }, $protected_inventory ), true );
		$required_names       = $this->capabilities->get_required_plugin_files( $settings );
		foreach ( array_values( array_unique( array_filter( array_map( 'sanitize_text_field', (array) $settings['protected_plugins'] ) ) ) ) as $plugin_file ) {
			if ( SITEASSURE_BASENAME === $plugin_file || isset( $reported_files[ $plugin_file ] ) ) {
				continue;
			}
			$fallback_name = pathinfo( basename( $plugin_file ), PATHINFO_FILENAME );
			$protected_inventory[] = array(
				'file'      => $plugin_file,
				'name'      => isset( $required_names[ $plugin_file ] ) ? sanitize_text_field( $required_names[ $plugin_file ] ) : ucwords( str_replace( array( '-', '_' ), ' ', $fallback_name ) ),
				'active'    => false,
				'installed' => false,
			);
		}

		return array(
			'plugin_version'        => SITEASSURE_VERSION,
			'protected_plugins'     => $protected_inventory,
			'wordpress_version'     => get_bloginfo( 'version' ),
			'php_version'           => PHP_VERSION,
				'forms'                 => $forms,
				'technologies'          => array_values( array_unique( array_map( 'sanitize_text_field', $technologies ) ) ),
			'antispam'              => $antispam,
			'challenge_integrations'=> array_values( array_unique( array_filter( $challenge_ids ) ) ),
			'woocommerce_checkout'  => $this->woocommerce_checkout_capability(),
			'latest_assurance'       => $latest_assurance,
			'features'              => array(
				'woocommerce_active' => SiteAssure_Utils::is_woocommerce_active(),
				'local_synthetic_tests' => true,
				'critical_page_checks'  => true,
				'post_update_scans'     => true,
				'cloud_form_inactivity' => true,
				'cloud_commands'        => true,
				'permalink_baseline_acceptance' => true,
				'scheduled_cf7_transactions' => true,
				'scheduled_wpforms_transactions' => true,
				'scheduled_gravity_forms_transactions' => true,
				'scheduled_formidable_forms_transactions' => true,
				'scheduled_elementor_forms_transactions' => true,
				'scheduled_divi_forms_transactions' => true,
				'scheduled_ninja_forms_transactions' => true,
				'remote_page_checks'     => true,
				'remote_form_visibility' => true,
				'woocommerce_browser_checks' => true,
			),
		);
	}

	/** Return the stable cloud identifier for one saved local scan. */
	private function scan_run_id( $scan ) {
		$completed = ! empty( $scan['completed_at'] ) ? $scan['completed_at'] : $this->iso_now();
		$run_id    = sprintf( 'wp-%s-%s', absint( isset( $scan['id'] ) ? $scan['id'] : 0 ), preg_replace( '/[^0-9]/', '', $completed ) );
		return substr( $run_id, 0, 100 );
	}

	/** Normalize one local scan to the v1 cloud contract. */
	private function scan_payload( $scan, $source ) {
		$completed = ! empty( $scan['completed_at'] ) ? $scan['completed_at'] : $this->iso_now();
		$started   = ! empty( $scan['started_at'] ) ? $scan['started_at'] : $this->iso_now( max( 0, time() - (int) ceil( absint( isset( $scan['duration_ms'] ) ? $scan['duration_ms'] : 0 ) / 1000 ) ) );
		$checks    = array();
		foreach ( (array) $scan['checks'] as $check ) {
			if ( empty( $check['id'] ) ) {
				continue;
			}
			// The cloud stores the aggregate inactivity finding to explain the plugin
			// score. Dedicated per-form cloud monitors still own inactivity incidents.
			$local_status = isset( $check['status'] ) ? sanitize_key( $check['status'] ) : 'info';
			$status       = 'unknown';
			$severity     = 'info';
			if ( 'pass' === $local_status ) {
				$status = 'passed';
			} elseif ( 'warning' === $local_status ) {
				$status   = 'warning';
				$severity = 'warning';
			} elseif ( 'critical' === $local_status ) {
				$status   = 'failed';
				$severity = 'critical';
			} elseif ( 'info' === $local_status ) {
				$status = 'skipped';
			}

			$category = $this->cloud_category( isset( $check['category'] ) ? $check['category'] : '', $check['id'] );
			$code     = preg_replace( '/[^A-Z0-9_]+/', '_', strtoupper( (string) $check['id'] ) );
			$code     = trim( $code, '_' );
			if ( strlen( $code ) < 3 ) {
				$code .= '_CHECK';
			}
			$summary      = SiteAssure_Utils::sanitize_mail_error( trim( (string) ( isset( $check['title'] ) ? $check['title'] : '' ) . ': ' . (string) ( isset( $check['message'] ) ? $check['message'] : '' ), ': ' ) );
			$details      = isset( $check['details'] ) && is_array( $check['details'] ) ? $check['details'] : array();
			// A policy retirement must explicitly close the former cloud finding.
			// Ordinary informational observations remain skipped, not evidence of recovery.
			if ( 'info' === $local_status && ! empty( $details['notification_suppressed'] )
				&& 'unused_form_provider' === ( $details['suppression_reason'] ?? '' )
				&& ( in_array( $check['id'], array( 'form_systems', 'form_systems_removed' ), true )
					|| preg_match( '/^form_inventory_(cf7|wpforms|gravityforms|formidable|ninjaforms|elementor|divi)$/D', $check['id'] ) ) ) {
				$status = 'passed';
			}
			$fatal_events = array();
			if ( 'RECENT_FATAL_ERRORS' === $code && ! empty( $details['events'] ) ) {
				$fatal_events = $this->fatal_event_evidence( $details['events'] );
				unset( $details['events'] );
			}
			$details = $this->minimize_scan_evidence( $details );
			if ( $fatal_events ) {
				$details['events'] = $fatal_events;
			}
			$monitor_key  = $category . ':' . sanitize_key( $check['id'] );
			if ( 'critical_page' === $category && preg_match( '/^critical_page_[0-9]+(?:_security_challenge)?$/', sanitize_key( $check['id'] ) ) ) {
				$post_id = absint( isset( $details['post_id'] ) ? $details['post_id'] : 0 );
				$url     = isset( $details['url'] ) ? SiteAssure_Utils::sanitize_monitor_url( $details['url'] ) : '';
				if ( $post_id ) {
					$monitor_key = 'critical-page:post-' . $post_id;
				} elseif ( $url ) {
					$monitor_key = 'critical-page:' . substr( sha1( strtolower( untrailingslashit( $url ) ) ), 0, 20 );
				}
			}
			$evidence = array_merge(
				$details,
				array(
					'local_check_id' => sanitize_key( $check['id'] ),
					'local_category' => sanitize_key( isset( $check['category'] ) ? $check['category'] : '' ),
					'local_scan_id'  => absint( isset( $scan['id'] ) ? $scan['id'] : 0 ),
					'label'          => SiteAssure_Utils::sanitize_mail_error( isset( $check['title'] ) ? $check['title'] : '' ),
					'message'        => SiteAssure_Utils::sanitize_mail_error( isset( $check['message'] ) ? $check['message'] : '' ),
				)
			);
			if ( 'RECENT_FATAL_ERRORS' === $code && 'impact-v2' !== ( $details['fatal_policy'] ?? '' ) && 1 === count( isset( $details['events'] ) ? (array) $details['events'] : array() ) ) {
				$fatal_event  = reset( $details['events'] );
				$fatal_title = is_array( $fatal_event ) && ! empty( $fatal_event['title'] ) ? SiteAssure_Utils::sanitize_mail_error( $fatal_event['title'] ) : '';
				if ( $fatal_title ) {
					$evidence['label'] = $fatal_title;
					$summary = SiteAssure_Utils::sanitize_mail_error( $fatal_title . ': ' . ( isset( $check['message'] ) ? $check['message'] : '' ) );
				}
			}
			$checks[] = array(
				'monitor_key' => substr( $monitor_key, 0, 190 ),
				'category'    => $category,
				'status'      => $status,
				'severity'    => $severity,
				'code'        => substr( $code, 0, 100 ),
				'summary'     => wp_html_excerpt( wp_strip_all_tags( $summary ), 500, '…' ),
				'evidence'    => $evidence,
			);
		}

		$trigger_map = array(
			'scheduled'       => 'scheduled',
			'manual'          => 'manual',
			'post_update'     => 'post_update',
			'cloud_command'   => 'cloud_command',
			'settings_change' => 'system',
		);
		$trigger = isset( $trigger_map[ $source ] ) ? $trigger_map[ $source ] : 'system';
		$run_id  = $this->scan_run_id( $scan );

		$payload = array(
			'run_id'         => substr( $run_id, 0, 100 ),
			'started_at'     => $started,
			'completed_at'   => $completed,
			'trigger'        => $trigger,
			'plugin_version' => SITEASSURE_VERSION,
			'score'          => max( 0, min( 100, absint( isset( $scan['score'] ) ? $scan['score'] : 0 ) ) ),
			'checks'         => $checks,
		);
		if ( 'post_update' === $source ) {
			$payload['update_context'] = $this->post_update_context();
		}
		return $payload;
	}

	/** Preserve occurrence identity and a diagnostic excerpt without transmitting the stack trace or server path. */
	public function fatal_event_evidence( $events ) {
		$result = array();
		foreach ( (array) $events as $event ) {
			$context = (array) ( $event['context'] ?? array() );
			$file = wp_normalize_path( (string) ( $context['file'] ?? '' ) );
			$file = preg_match( '~(?:^|/)((?:wp-content|wp-includes|wp-admin)/[^\s]+)$~i', $file, $matches ) ? $matches[1] : basename( $file );
			$message = preg_split( '/\s+Stack trace\s*:/i', (string) ( $event['message'] ?? '' ), 2 )[0];
			$message = preg_replace( '/\b(?:password|passwd|token|client[_ -]?secret|api[_ -]?key|access[_ -]?token|refresh[_ -]?token|cookie|nonce|authorization|signature)\s*[:=]\s*(?:"[^"]*"|\'[^\']*\'|[^\s,;]+)/i', '[redacted]', $message );
			$message = preg_replace( '~\b(?:https?|ftp|mysql|postgres(?:ql)?|redis|mongodb(?:\+srv)?):\/\/[^\s<>"\']+~i', '[URL removed]', $message );
			$message = preg_replace( '/\b(?:\d{1,3}\.){3}\d{1,3}\b/', '[address removed]', $message );
			$message = preg_replace( '~(?<![\w/])(?:[A-Za-z]:[\\\\/]|/)[^\s<>"\'(),;]+~', '[path removed]', $message );
			$result[] = array(
				'id'          => absint( $event['id'] ?? 0 ),
				'fingerprint' => $event['fingerprint'] ?? '',
				'created_at'  => $event['created_at'] ?? '',
				'occurred_at' => $this->mysql_to_iso( $event['created_at'] ?? '' ),
				'title'       => SiteAssure_Utils::sanitize_monitoring_diagnostic( $event['title'] ?? '' ),
				'message'     => SiteAssure_Utils::sanitize_monitoring_diagnostic( $message ),
				'context'     => array(
					'file'            => preg_match( '~^[\w./-]{1,300}$~', $file ) ? $file : '',
					'line'            => absint( $context['line'] ?? 0 ),
					'update_group_id' => sanitize_key( $context['update_group_id'] ?? '' ),
					'fatal_group_id' => sanitize_key( $context['fatal_group_id'] ?? '' ),
					'request_kind' => sanitize_key( $context['request_kind'] ?? 'unknown' ),
					'request_method' => sanitize_key( $context['request_method'] ?? 'unknown' ),
				),
			);
		}
		return $result;
	}

	/**
	 * Omit local attribution and sensitive fields from cloud scan evidence.
	 *
	 * Diagnostic strings may originate in another plugin. Redact recognizable
	 * emails and credentials without altering operational URLs or identifiers.
	 * Explicitly approved test credentials use their separate service contract.
	 *
	 * @param array $evidence Local check evidence.
	 * @param bool  $diagnostic Whether this branch contains diagnostic text.
	 * @return array
	 */
	private function minimize_scan_evidence( $evidence, $diagnostic = false ) {
		$omit = array(
			'actor', 'actor_name', 'actor_id', 'actor_type', 'user_id', 'user_email',
			'user_login', 'display_name', 'username', 'email', 'to', 'cc', 'bcc',
			'recipient', 'recipients', 'subject', 'headers', 'body', 'message_body',
			'post_content', 'page_text', 'field_values', 'submitted_values',
			'request_data', 'post_data', 'ip_address', 'remote_addr', 'client_ip',
			'password', 'passwd', 'secret', 'client_secret', 'access_token',
			'refresh_token', 'api_key', 'authorization', 'credentials',
			'captcha_key', 'captcha_secret', 'site_key', 'secret_key',
		);
		$text_fields = array( 'message', 'error', 'last_error', 'error_message', 'summary', 'issues', 'reason', 'title', 'label', 'diagnostic' );
		$clean       = array();
		foreach ( $evidence as $key => $value ) {
			$field = is_string( $key ) ? sanitize_key( $key ) : '';
			if ( in_array( $field, $omit, true ) ) {
				continue;
			}
			$is_text = $diagnostic || in_array( $field, $text_fields, true );
			if ( is_array( $value ) ) {
				$clean[ $key ] = $this->minimize_scan_evidence( $value, $is_text );
			} elseif ( is_string( $value ) && $is_text ) {
				$clean[ $key ] = SiteAssure_Utils::sanitize_mail_error( $value );
			} elseif ( is_scalar( $value ) || null === $value ) {
				$clean[ $key ] = $value;
			}
		}
		return $clean;
	}

	/** Return a sanitized post-update context for cloud-owned follow-up checks. */
	private function post_update_context() {
		$snapshot   = (array) get_option( 'siteassure_pending_update_snapshot', array() );
		$operations = array();
		foreach ( isset( $snapshot['operations'] ) ? (array) $snapshot['operations'] : array() as $operation ) {
			if ( ! is_array( $operation ) ) { continue; }
			$clean = array(
				'type' => sanitize_key( isset( $operation['type'] ) ? $operation['type'] : '' ),
				'action' => sanitize_key( isset( $operation['action'] ) ? $operation['action'] : '' ),
			);
			foreach ( array( 'plugin', 'theme' ) as $field ) { if ( ! empty( $operation[ $field ] ) ) { $clean[ $field ] = sanitize_text_field( $operation[ $field ] ); } }
			foreach ( array( 'plugins', 'themes' ) as $field ) { if ( ! empty( $operation[ $field ] ) ) { $clean[ $field ] = array_values( array_map( 'sanitize_text_field', (array) $operation[ $field ] ) ); } }
			$operations[] = $clean;
		}

		$relevant_plugins = array( 'woocommerce/woocommerce.php' );
		$settings = SiteAssure_Utils::get_settings();
		foreach ( $this->scanner->get_gateway_data() as $gateway ) {
			if ( ! empty( $gateway['id'] ) && in_array( $gateway['id'], (array) $settings['expected_gateways'], true ) && ! empty( $gateway['plugin'] ) ) {
				$relevant_plugins[] = sanitize_text_field( $gateway['plugin'] );
			}
		}
		$woocommerce_relevant = false;
		foreach ( $operations as $operation ) {
			$type = isset( $operation['type'] ) ? $operation['type'] : '';
			if ( in_array( $type, array( 'core', 'theme' ), true ) ) { $woocommerce_relevant = true; break; }
			$plugins = array();
			if ( ! empty( $operation['plugin'] ) ) { $plugins[] = $operation['plugin']; }
			if ( ! empty( $operation['plugins'] ) ) { $plugins = array_merge( $plugins, (array) $operation['plugins'] ); }
			if ( array_intersect( $relevant_plugins, $plugins ) ) { $woocommerce_relevant = true; break; }
		}

		return array(
			'woocommerce_relevant' => $woocommerce_relevant,
			'operations' => array_slice( $operations, 0, 50 ),
		);
	}

	/** Map local categories to the cloud contract. */
	private function cloud_category( $category, $check_id ) {
		$category = sanitize_key( $category );
		$check_id = sanitize_key( $check_id );
		if ( false !== strpos( $check_id, 'challenge' ) || false !== strpos( $check_id, 'captcha' ) ) {
			return 'challenge';
		}
		if ( false !== strpos( $check_id, 'antispam' ) || false !== strpos( $check_id, 'akismet' ) || false !== strpos( $check_id, 'maspik' ) || false !== strpos( $check_id, 'armour' ) ) {
			return 'antispam';
		}
		if ( false !== strpos( $check_id, 'wordpress_mail' ) || false !== strpos( $check_id, 'mail_heartbeat' ) ) {
			return 'mail';
		}
		$map = array(
			'site'         => 'site',
			'pages'        => 'critical_page',
			'forms'        => 'form',
			'mail'         => 'mail',
			'plugins'      => 'plugin',
			'capabilities' => 'plugin',
			'ecommerce'    => 'woocommerce',
			'woocommerce'  => 'woocommerce',
		);
		return isset( $map[ $category ] ) ? $map[ $category ] : 'site';
	}

	/** Perform an unsigned pairing request. */
	private function unsigned_post( $path, $payload ) {
		$url      = untrailingslashit( $this->api_base() ) . '/' . ltrim( $path, '/' );
		$response = wp_remote_post(
			$url,
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
			)
		);
		return $this->parse_response( $response );
	}

	/** Perform an authenticated site POST request. */
	private function signed_post( $action, $payload ) {
		return $this->signed_request( 'POST', sanitize_key( $action ), $payload );
	}

	/** Perform one authenticated site request using the shared HMAC contract. */
	private function signed_request( $method, $relative_path, $payload = null ) {
		$credentials = $this->get_credentials();
		if ( empty( $credentials['site_id'] ) || empty( $credentials['site_secret'] ) ) {
			return new WP_Error( 'not_connected', __( 'The cloud site credential is unavailable.', 'site-assurance' ) );
		}

		$method        = strtoupper( sanitize_key( $method ) );
		$relative_path = trim( (string) $relative_path, '/' );
		$segments      = array_values( array_filter( explode( '/', $relative_path ), 'strlen' ) );
		$segments      = array_map( 'rawurlencode', array_map( 'rawurldecode', $segments ) );
		$path          = '/v1/sites/' . rawurlencode( $credentials['site_id'] ) . ( $segments ? '/' . implode( '/', $segments ) : '' );
		$base_root     = preg_replace( '#/v1/?$#', '', untrailingslashit( $this->api_base() ) );
		$url           = $base_root . $path;
		$body          = null === $payload ? '' : wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$timestamp     = (string) time();
		$nonce         = $this->base64url( random_bytes( 24 ) );
		$canonical     = $method . "\n" . $path . "\n" . $timestamp . "\n" . $nonce . "\n" . hash( 'sha256', $body );
		$signature     = hash_hmac( 'sha256', $canonical, $credentials['site_secret'] );
		$args          = array(
			'method'      => $method,
			'timeout'     => 30,
			'redirection' => 0,
			'headers'     => array(
				'Content-Type'           => 'application/json',
				'X-SiteAssure-Site-Id'   => $credentials['site_id'],
				'X-SiteAssure-Timestamp' => $timestamp,
				'X-SiteAssure-Nonce'     => $nonce,
				'X-SiteAssure-Signature' => $signature,
			),
		);
		if ( '' !== $body ) {
			$args['body'] = $body;
		}
		return $this->parse_response( wp_remote_request( $url, $args ) );
	}


	/** Save non-sensitive lifecycle state returned by the cloud service. */
	private function update_connection_state( $state ) {
		if ( ! is_array( $state ) ) {
			return;
		}
		if ( ( isset( $state['status'] ) && 'disconnected' === sanitize_key( $state['status'] ) ) || ( isset( $state['access_status'] ) && 'revoked' === sanitize_key( $state['access_status'] ) ) ) {
			$this->remove_local_connection();
			return;
		}
		$credentials = $this->get_credentials();
		if ( ! $credentials ) {
			return;
		}
		foreach ( array( 'status', 'access_status', 'heartbeat_status', 'last_seen_at', 'paused_at', 'disconnected_at', 'credential_rotated_at', 'credential_revoked_at', 'uptime_status', 'uptime_last_checked_at', 'uptime_http_status', 'uptime_response_ms', 'uptime_last_error', 'site_access_last_test_status', 'site_access_last_tested_at', 'site_access_last_http_status', 'site_access_last_error', 'entitlement_status', 'entitlement_reason', 'woocommerce_status', 'woocommerce_last_checked_at', 'woocommerce_last_error', 'woocommerce_http_status', 'woocommerce_response_ms' ) as $field ) {
			if ( array_key_exists( $field, $state ) ) {
				if ( in_array( $field, array( 'uptime_http_status', 'uptime_response_ms', 'site_access_last_http_status', 'woocommerce_http_status', 'woocommerce_response_ms' ), true ) ) {
					$credentials[ $field ] = null === $state[ $field ] ? '' : absint( $state[ $field ] );
				} else {
					$credentials[ $field ] = is_string( $state[ $field ] ) ? sanitize_text_field( $state[ $field ] ) : '';
				}
			}
		}
		foreach ( array( 'uptime_monitoring_enabled', 'site_access_configured' ) as $field ) {
			if ( array_key_exists( $field, $state ) ) {
				$credentials[ $field ] = ! empty( $state[ $field ] ) ? 1 : 0;
			}
		}
		if ( isset( $state['entitlements'] ) && is_array( $state['entitlements'] ) ) {
			$credentials['entitlements'] = $this->sanitize_entitlements( $state['entitlements'] );
		}
		if ( array_key_exists( 'monitoring_score', $state ) ) {
			$credentials['monitoring_score'] = is_array( $state['monitoring_score'] )
				? $this->sanitize_monitoring_score( $state['monitoring_score'] )
				: array();
		}
		if ( isset( $state['credential_version'] ) ) {
			$credentials['credential_version'] = absint( $state['credential_version'] );
		}
		$this->save_credentials( $credentials );
		$runtime                       = $this->get_runtime();
		$runtime['connection_state']   = isset( $credentials['status'] ) ? sanitize_key( $credentials['status'] ) : 'active';
		$runtime['last_state_sync_at'] = $this->iso_now();
		update_option( self::OPTION_RUNTIME, $runtime, false );
		if ( isset( $state['monitoring_score'] ) && is_array( $state['monitoring_score'] ) ) {
			$this->form_auditor->reconcile_cloud_presence( $credentials['monitoring_score'] );
		}
		if ( isset( $state['form_transaction_results'] ) && is_array( $state['form_transaction_results'] ) ) {
			$this->form_auditor->reconcile_cloud_transactions( $state['form_transaction_results'] );
		}
	}

	/** Sanitize the non-sensitive cloud score before encrypted local storage. */
	private function sanitize_monitoring_score( $value ) {
		$value = is_array( $value ) ? $value : array();
		$clean = array();
		$numeric_fields = array(
			'score', 'base_score', 'plugin_score', 'completed', 'total', 'pending', 'coverage_percent',
			'component_count', 'performance_penalty', 'average_response_ms', 'incident_penalty',
			'calculated_incident_penalty', 'covered_incident_count', 'uncovered_incident_count',
			'critical_incidents', 'warning_incidents', 'completed_passed', 'completed_slow',
			'completed_warnings', 'completed_inconclusive', 'completed_failed', 'score_cap',
		);
		foreach ( $numeric_fields as $field ) {
			if ( ! array_key_exists( $field, $value ) ) {
				continue;
			}
			if ( in_array( $field, array( 'score', 'average_response_ms' ), true ) && ( null === $value[ $field ] || '' === $value[ $field ] ) ) {
				$clean[ $field ] = null;
				continue;
			}
			if ( is_numeric( $value[ $field ] ) ) {
				$clean[ $field ] = max( 0, absint( $value[ $field ] ) );
			}
		}
		$components       = isset( $value['plan_limited_components'] ) && is_array( $value['plan_limited_components'] ) ? $value['plan_limited_components'] : array();
		$clean_components = array();
		foreach ( $components as $component ) {
			if ( ! is_scalar( $component ) ) {
				continue;
			}
			$component = sanitize_key( (string) $component );
			if ( $component && ! in_array( $component, $clean_components, true ) ) {
				$clean_components[] = $component;
			}
			if ( count( $clean_components ) >= 10 ) {
				break;
			}
		}
		$clean['plan_limited_components'] = $clean_components;
		$clean['plugin_findings'] = array();
		foreach ( isset( $value['plugin_findings'] ) ? (array) $value['plugin_findings'] : array() as $finding ) {
			if ( ! is_array( $finding ) || empty( $finding['score_penalty'] ) ) continue;
			$clean['plugin_findings'][] = array( 'summary' => sanitize_text_field( isset( $finding['summary'] ) ? $finding['summary'] : '' ) );
			if ( count( $clean['plugin_findings'] ) >= 20 ) break;
		}
		$clean['uncovered_incidents'] = array();
		foreach ( isset( $value['uncovered_incidents'] ) ? (array) $value['uncovered_incidents'] : array() as $incident ) {
			if ( ! is_array( $incident ) || empty( $incident['score_penalty'] ) ) continue;
			$clean['uncovered_incidents'][] = array( 'summary' => sanitize_text_field( isset( $incident['summary'] ) ? $incident['summary'] : '' ) );
			if ( count( $clean['uncovered_incidents'] ) >= 20 ) break;
		}
		$clean_results = array();
		foreach ( isset( $value['component_results'] ) ? (array) $value['component_results'] : array() as $result ) {
			if ( ! is_array( $result ) || empty( $result['monitor_key'] ) ) {
				continue;
			}
			$clean_results[] = array(
				'monitor_key' => substr( sanitize_text_field( $result['monitor_key'] ), 0, 190 ),
				'label'       => substr( sanitize_text_field( isset( $result['label'] ) ? $result['label'] : '' ), 0, 160 ),
				'score'       => isset( $result['score'] ) && is_numeric( $result['score'] ) ? max( 0, min( 100, absint( $result['score'] ) ) ) : null,
				'category'    => sanitize_key( isset( $result['category'] ) ? $result['category'] : '' ),
				'status'      => sanitize_key( isset( $result['status'] ) ? $result['status'] : '' ),
				'observed_at' => sanitize_text_field( isset( $result['observed_at'] ) ? $result['observed_at'] : '' ),
			);
			if ( count( $clean_results ) >= 100 ) {
				break;
			}
		}
		$clean['component_results'] = $clean_results;
		return $clean;
	}

	/** Sanitize the cloud entitlement envelope before encrypted local storage. */
	private function sanitize_entitlements( $value ) {
		$value    = is_array( $value ) ? $value : array();
		$plan     = isset( $value['plan'] ) && is_array( $value['plan'] ) ? $value['plan'] : array();
		$limits   = isset( $value['limits'] ) && is_array( $value['limits'] ) ? $value['limits'] : array();
		$features = isset( $value['features'] ) && is_array( $value['features'] ) ? $value['features'] : array();
		$usage    = isset( $value['usage'] ) && is_array( $value['usage'] ) ? $value['usage'] : array();
		$clean_limits = array(
			'sites' => 1, 'monitored_forms' => 1, 'critical_pages' => 2,
			'uptime_interval_minutes' => 60, 'form_visibility_interval_minutes' => 60,
			'manual_form_transactions_monthly' => 3, 'woocommerce_monitors' => 0, 'history_days' => 7, 'team_members' => 1,
		);
		foreach ( $limits as $key => $number ) {
			$clean_key = sanitize_key( $key );
			$clean_limits[ $clean_key ] = 'sites' === $clean_key && is_numeric( $number ) && -1 === (int) $number
				? -1
				: max( 0, absint( $number ) );
		}
		$clean_limits['uptime_interval_minutes'] = max( 10, absint( $clean_limits['uptime_interval_minutes'] ) );
		$clean_features = array(
			'uptime_monitoring' => 1, 'form_visibility' => 1, 'manual_form_transactions' => 1,
			'scheduled_form_transactions' => 0, 'post_update_form_transactions' => 0,
			'critical_page_monitoring' => 1, 'http_basic_auth' => 1, 'screenshots_evidence' => 0,
			'woocommerce_browser_checks' => 0, 'scheduled_woocommerce_checks' => 0, 'post_update_woocommerce_checks' => 0, 'agency_dashboard' => 0, 'client_grouping' => 0,
			'team_roles' => 0, 'pooled_usage' => 0,
		);
		foreach ( $features as $key => $enabled ) {
			$clean_features[ sanitize_key( $key ) ] = ! empty( $enabled ) ? 1 : 0;
		}
		$clean_usage = array();
		foreach ( $usage as $key => $number ) {
			$clean_usage[ sanitize_key( $key ) ] = max( 0, absint( $number ) );
		}
		return array(
			'plan' => array(
				'key'         => sanitize_key( isset( $plan['key'] ) ? $plan['key'] : 'free' ),
				'name'        => sanitize_text_field( isset( $plan['name'] ) ? $plan['name'] : __( 'Free Cloud', 'site-assurance' ) ),
				'description' => sanitize_text_field( isset( $plan['description'] ) ? $plan['description'] : '' ),
				'status'      => sanitize_key( isset( $plan['status'] ) ? $plan['status'] : 'active' ),
			),
			'limits'   => $clean_limits,
			'features' => $clean_features,
			'usage'    => $clean_usage,
			'period'   => array(
				'start' => sanitize_text_field( isset( $value['period']['start'] ) ? $value['period']['start'] : '' ),
				'end'   => sanitize_text_field( isset( $value['period']['end'] ) ? $value['period']['end'] : '' ),
			),
		);
	}

	/** Parse a cloud JSON response and update the runtime error state. */
	private function parse_response( $response ) {
		if ( is_wp_error( $response ) ) {
			$this->mark_error( $response->get_error_code(), $response->get_error_message() );
			return $response;
		}
		$status     = wp_remote_retrieve_response_code( $response );
		$body       = wp_remote_retrieve_body( $response );
		$request_id = sanitize_text_field( wp_remote_retrieve_header( $response, 'x-request-id' ) );
		$data       = json_decode( $body, true );
		$data       = is_array( $data ) ? $data : array();
		if ( $status < 200 || $status >= 300 ) {
			$code    = isset( $data['error']['code'] ) ? sanitize_key( strtolower( $data['error']['code'] ) ) : 'cloud_http_' . absint( $status );
			$message = isset( $data['error']['message'] ) ? sanitize_text_field( $data['error']['message'] ) : sprintf( /* translators: %d: HTTP status code. */ __( 'The cloud service returned HTTP %d.', 'site-assurance' ), absint( $status ) );
			$details = array();
			if ( ! empty( $data['error']['details'] ) && is_array( $data['error']['details'] ) ) {
				foreach ( array_slice( $data['error']['details'], 0, 3 ) as $issue ) {
					if ( ! is_array( $issue ) ) {
						continue;
					}
					$path = isset( $issue['path'] ) && is_array( $issue['path'] )
						? implode( '.', array_map( 'sanitize_text_field', array_slice( $issue['path'], 0, 6 ) ) )
						: '';
					$issue_message = isset( $issue['message'] ) ? sanitize_text_field( $issue['message'] ) : '';
					if ( ! $issue_message ) {
						continue;
					}
					$details[] = array(
						'path'    => $path,
						'code'    => isset( $issue['code'] ) ? sanitize_key( $issue['code'] ) : '',
						'message' => wp_html_excerpt( $issue_message, 180, '…' ),
					);
				}
			}
			if ( ! empty( $details ) ) {
				$summary = array();
				foreach ( $details as $detail ) {
					$summary[] = ( ! empty( $detail['path'] ) ? $detail['path'] . ': ' : '' ) . $detail['message'];
				}
				$message .= ' ' . implode( ' ', $summary );
			}
			$remote_disconnect = in_array( $code, array( 'auth_site_invalid', 'auth_site_not_found', 'auth_site_revoked' ), true );
			if ( $remote_disconnect ) {
				$remote_code = $code;
				$this->remove_local_connection();
				$this->logger->log_event(
					'cloud_disconnected_remotely',
					'info',
					__( 'Cloud connection ended remotely', 'site-assurance' ),
					__( 'The cloud credential was revoked or the website was removed from the cloud account. Local connection data was removed.', 'site-assurance' ),
					array( 'area' => 'cloud', 'cloud_error_code' => $remote_code )
				);
				$code    = 'cloud_disconnected';
				$message = __( 'The cloud connection was revoked or removed remotely. This website has been disconnected locally. Reconnect it from the Cloud Monitoring page if needed.', 'site-assurance' );
			} elseif ( 'auth_site_paused' === $code ) {
				$this->update_connection_state( array( 'status' => 'paused', 'heartbeat_status' => 'paused' ) );
				$this->ensure_schedule();
			}
			if ( 'cloud_disconnected' !== $code ) {
				$this->mark_error( $code, $message, $request_id );
			}
			return new WP_Error( $code, $message, array( 'status' => $status, 'request_id' => $request_id, 'details' => $details ) );
		}
		$this->clear_error( $request_id );
		return $data;
	}

	/** Store a successful operation timestamp. */
	private function mark_success( $field ) {
		$runtime                    = $this->get_runtime();
		$runtime['last_success_at'] = $this->iso_now();
		$runtime[ $field ]          = $this->iso_now();
		$runtime['last_error']      = '';
		$runtime['last_error_code'] = '';
		update_option( self::OPTION_RUNTIME, $runtime, false );
	}

	/** Store a sanitized connection failure. */
	private function mark_error( $code, $message, $request_id = '' ) {
		$runtime                       = $this->get_runtime();
		$runtime['last_error_at']      = $this->iso_now();
		$runtime['last_error_code']    = sanitize_key( $code );
		$runtime['last_error']         = wp_html_excerpt( sanitize_text_field( $message ), 500, '…' );
		$runtime['last_request_id']    = sanitize_text_field( $request_id );
		update_option( self::OPTION_RUNTIME, $runtime, false );
	}

	/** Clear the current error while retaining historical timestamps. */
	private function clear_error( $request_id = '' ) {
		$runtime                    = $this->get_runtime();
		$runtime['last_error_code'] = '';
		$runtime['last_error']      = '';
		if ( $request_id ) {
			$runtime['last_request_id'] = sanitize_text_field( $request_id );
		}
		update_option( self::OPTION_RUNTIME, $runtime, false );
	}


	/** Convert a WordPress local MySQL timestamp to an ISO-8601 UTC value. */
	private function mysql_to_iso( $value ) {
		$value = sanitize_text_field( (string) $value );
		if ( ! $value ) {
			return null;
		}

		// mysql2date( 'U' ) intentionally returns the timestamp plus the site's
		// UTC offset for legacy compatibility. Passing that value to gmdate()
		// would therefore label local wall-clock time as UTC and apply the site
		// offset a second time when the cloud displays it. Parse the stored local
		// value in the WordPress timezone, then explicitly convert it to UTC.
		$datetime = date_create_immutable_from_format( '!Y-m-d H:i:s', $value, wp_timezone() );
		$errors   = DateTimeImmutable::getLastErrors();
		if ( false === $datetime || ( is_array( $errors ) && ( $errors['warning_count'] || $errors['error_count'] ) ) ) {
			return null;
		}

		return $datetime
			->setTimezone( new DateTimeZone( 'UTC' ) )
			->format( 'Y-m-d\TH:i:s\Z' );
	}

	/** Return configured API base. */
	private function api_base() {
		$base = defined( 'SITEASSURE_CLOUD_API_BASE' ) ? SITEASSURE_CLOUD_API_BASE : self::DEFAULT_API_BASE;
		return untrailingslashit( esc_url_raw( apply_filters( 'siteassure_cloud_api_base', $base ) ) );
	}

	/** Encrypt and save the cloud credential using the WordPress installation salts. */
	private function save_credentials( $credentials ) {
		return $this->save_encrypted_option( self::OPTION_CREDENTIALS, $credentials );
	}

	/** Decrypt and return the saved cloud credential. */
	private function get_credentials() {
		return $this->get_encrypted_option( self::OPTION_CREDENTIALS );
	}

	/** Encrypt a sensitive option using the WordPress installation salts. */
	private function save_encrypted_option( $option_name, $data ) {
		$plain = wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$key   = hash( 'sha256', wp_salt( 'auth' ) . wp_salt( 'secure_auth' ), true );
		$value = array();
		if ( function_exists( 'sodium_crypto_secretbox' ) ) {
			$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$value = array(
				'method' => 'sodium',
				'nonce'  => base64_encode( $nonce ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				'data'   => base64_encode( sodium_crypto_secretbox( $plain, $nonce, $key ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			);
		} elseif ( function_exists( 'openssl_encrypt' ) ) {
			$iv  = random_bytes( 12 );
			$tag = '';
			$enc = openssl_encrypt( $plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
			$value = array(
				'method' => 'openssl',
				'iv'     => base64_encode( $iv ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				'tag'    => base64_encode( $tag ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				'data'   => base64_encode( $enc ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			);
		} else {
			return new WP_Error( 'cloud_encryption_unavailable', __( 'This server cannot securely encrypt the credential because neither Sodium nor OpenSSL is available.', 'site-assurance' ) );
		}
		update_option( $option_name, $value, false );
		return true;
	}

	/** Decrypt a sensitive option. */
	private function get_encrypted_option( $option_name ) {
		$value = get_option( $option_name, array() );
		if ( ! is_array( $value ) || empty( $value['method'] ) || empty( $value['data'] ) ) {
			return array();
		}
		$key   = hash( 'sha256', wp_salt( 'auth' ) . wp_salt( 'secure_auth' ), true );
		$plain = '';
		if ( 'sodium' === $value['method'] && function_exists( 'sodium_crypto_secretbox_open' ) && ! empty( $value['nonce'] ) ) {
			$cipher = base64_decode( $value['data'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			$nonce  = base64_decode( $value['nonce'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false !== $cipher && false !== $nonce ) {
				$plain = sodium_crypto_secretbox_open( $cipher, $nonce, $key );
			}
		} elseif ( 'openssl' === $value['method'] && function_exists( 'openssl_decrypt' ) && ! empty( $value['iv'] ) && ! empty( $value['tag'] ) ) {
			$cipher = base64_decode( $value['data'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			$iv     = base64_decode( $value['iv'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			$tag    = base64_decode( $value['tag'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false !== $cipher && false !== $iv && false !== $tag ) {
				$plain = openssl_decrypt( $cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
			}
		}
		$data = $plain ? json_decode( $plain, true ) : array();
		return is_array( $data ) ? $data : array();
	}

	/** Get queued cloud jobs. */
	private function get_outbox() {
		$value = get_option( self::OPTION_OUTBOX, array() );
		return is_array( $value ) ? array_values( $value ) : array();
	}

	/** Save queued cloud jobs and runtime count. */
	private function save_outbox( $outbox ) {
		$outbox = is_array( $outbox ) ? array_values( $outbox ) : array();
		update_option( self::OPTION_OUTBOX, $outbox, false );
		$runtime                   = $this->get_runtime();
		$runtime['outbox_pending'] = count( $outbox );
		update_option( self::OPTION_RUNTIME, $runtime, false );
	}

	/** Return queued signed form-test site results. */
	private function get_form_test_result_outbox() {
		$value = get_option( self::OPTION_FORM_TEST_RESULTS, array() );
		return is_array( $value ) ? array_values( $value ) : array();
	}

	/** Save queued signed form-test site results. */
	private function save_form_test_result_outbox( $outbox ) {
		$outbox = is_array( $outbox ) ? array_values( $outbox ) : array();
		update_option( self::OPTION_FORM_TEST_RESULTS, $outbox, false );
		$runtime                             = $this->get_runtime();
		$runtime['form_test_results_pending'] = count( $outbox );
		update_option( self::OPTION_RUNTIME, $runtime, false );
	}

	/** Return an API-compatible UTC timestamp. */
	private function iso_now( $timestamp = null ) {
		$timestamp = null === $timestamp ? time() : absint( $timestamp );
		return gmdate( 'Y-m-d\TH:i:s.000\Z', $timestamp );
	}

	/** Base64 URL-safe encoding. */
	private function base64url( $value ) {
		return rtrim( strtr( base64_encode( $value ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/** Base64 URL-safe decoding. */
	private function base64url_decode( $value ) {
		$value = strtr( (string) $value, '-_', '+/' );
		$pad   = strlen( $value ) % 4;
		if ( $pad ) {
			$value .= str_repeat( '=', 4 - $pad );
		}
		return base64_decode( $value, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	}
}
