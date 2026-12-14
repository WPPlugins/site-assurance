<?php
/**
 * Main plugin bootstrap.
 *
 * @package SiteAssure
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SiteAssure_Plugin {

	/**
	 * Singleton.
	 *
	 * @var SiteAssure_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Logger.
	 *
	 * @var SiteAssure_Logger
	 */
	public $logger;

	/**
	 * Scanner.
	 *
	 * @var SiteAssure_Scanner
	 */
	public $scanner;

	/**
	 * Form auditor.
	 *
	 * @var SiteAssure_Form_Auditor
	 */
	public $form_auditor;
	private $form_discovery;

	/**
	 * Protected capability monitor.
	 *
	 * @var SiteAssure_Capabilities
	 */
	public $capabilities;

	/**
	 * Notifier.
	 *
	 * @var SiteAssure_Notifier
	 */
	public $notifier;

	/**
	 * Cloud connection client.
	 *
	 * @var SiteAssure_Cloud
	 */
	public $cloud;
	public $fatal_assurance;

	/**
	 * Get singleton.
	 *
	 * @return SiteAssure_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		if ( class_exists( 'SiteAssure_Daily_Metrics' ) ) SiteAssure_Daily_Metrics::bootstrap();
		$this->logger       = new SiteAssure_Logger();
		$this->notifier     = new SiteAssure_Notifier();
		$this->capabilities = new SiteAssure_Capabilities( $this->logger, $this->notifier );
		$this->form_auditor = new SiteAssure_Form_Auditor( $this->logger );
		$this->scanner      = new SiteAssure_Scanner( $this->logger, $this->form_auditor, $this->capabilities );
		$this->cloud        = new SiteAssure_Cloud( $this->logger, $this->form_auditor, $this->capabilities, $this->scanner );
		$this->scanner->set_cloud( $this->cloud );
		$this->form_auditor->set_cloud( $this->cloud );
		$this->notifier->set_cloud( $this->cloud );
		$this->form_discovery = new SiteAssure_Form_Discovery( $this->form_auditor, $this->notifier, $this->cloud );
		$this->form_discovery->register();
		$this->fatal_assurance = new SiteAssure_Fatal_Impact( $this->scanner, $this->notifier, $this->cloud );
		$this->fatal_assurance->register();

		$this->notifier->register();
		$this->capabilities->register();
		$this->form_auditor->register();
		$this->cloud->register();

		$events = new SiteAssure_Events( $this->logger, $this->capabilities, $this->notifier );
		$events->register();

		$rest = new SiteAssure_REST( $this->logger, $this->cloud );
		$rest->register();

		if ( is_admin() ) {
			$admin = new SiteAssure_Admin( $this->logger, $this->scanner, $this->form_auditor, $this->capabilities, $this->cloud, $this->form_discovery );
			$admin->register();
		}

		// WordPress loads this plugin's translations on demand. Keep upgrade
		// routines at init so their translated strings do not load too early.
		if ( class_exists( 'SiteAssure_Daily_Metrics' ) ) add_action( 'init', array( 'SiteAssure_Daily_Metrics', 'maybe_install' ), 1 );
		add_action( 'init', array( $this, 'observe_cron_request' ), 1 );
		add_action( 'init', array( $this, 'maybe_upgrade' ), 2 );
		add_action( 'init', array( $this, 'maybe_initialize_form_inactivity_default' ), 3 );
		add_action( 'init', array( $this->capabilities, 'maybe_seed_defaults' ), 4 );
		add_action( 'init', array( $this, 'ensure_assurance_schedule' ), 20 );
		add_action( 'siteassure_cron_heartbeat', array( $this, 'cron_heartbeat' ) );
		add_action( 'siteassure_scheduled_scan', array( $this, 'scheduled_scan' ) );
		add_action( 'siteassure_form_presence_updated', array( $this, 'form_presence_updated' ) );
		add_action( 'siteassure_mail_recovery_check', array( $this, 'mail_recovery_check' ) );
		add_action( 'siteassure_form_provider_retry', array( $this, 'form_provider_inventory_retry' ) );
		add_action( 'siteassure_form_provider_policy_upgrade', array( $this, 'form_provider_policy_upgrade' ) );
		add_action( 'siteassure_targeted_assurance', array( $this, 'targeted_assurance' ) );
		add_action( 'siteassure_onboarding_initial_scan', array( $this, 'onboarding_initial_scan' ) );
		add_action( 'save_post', array( $this->scanner, 'observe_critical_page_update' ), 100, 3 );
		add_action( 'wp_loaded', array( $this, 'maybe_run_overdue_targeted_assurance' ), 96 );
		add_action( 'wp_loaded', array( $this, 'maybe_run_overdue_initial_scan' ), 97 );
		add_filter( 'plugin_action_links_' . SITEASSURE_BASENAME, array( $this, 'action_links' ) );
		add_filter( 'site_status_tests', array( $this, 'site_health_tests' ) );
	}

	/**
	 * Initialize the revised no-submission default once without requiring a
	 * version increment. Future administrator choices, including Disabled, are
	 * preserved after the initialization marker is saved.
	 *
	 * @return void
	 */
	public function maybe_initialize_form_inactivity_default() {
		$settings = get_option( 'siteassure_settings', array() );
		$settings = is_array( $settings ) ? $settings : array();

		if ( ! empty( $settings['form_inactivity_default_initialized'] ) ) {
			return;
		}

		$current = isset( $settings['form_inactivity_days_global'] ) ? absint( $settings['form_inactivity_days_global'] ) : 0;
		if ( ! $current ) {
			$settings['form_inactivity_days_global'] = 7;
		}
		$settings['form_inactivity_default_initialized'] = 1;
		update_option( 'siteassure_settings', $settings, false );
	}

	/**
	 * Apply lightweight upgrade tasks on the first request after replacement.
	 *
	 * @return void
	 */
	public function maybe_upgrade() {
		$installed = (string) get_option( 'siteassure_version', '0.0.0' );
		// Refresh definitions once even when replacing an earlier ZIP of this version.
		if ( ! get_option( 'siteassure_localized_page_permalink_sync_v1', false ) && $this->cloud->is_reporting_active() ) {
			$this->cloud->schedule_remote_monitor_sync();
			update_option( 'siteassure_localized_page_permalink_sync_v1', 1, false );
		}
		if ( function_exists( 'Ninja_Forms' ) && ! get_option( 'siteassure_ninja_form_eligibility_sync_v2', false ) && $this->cloud->is_reporting_active() ) {
			$this->cloud->schedule_form_monitor_sync();
			$this->cloud->schedule_remote_monitor_sync();
			update_option( 'siteassure_ninja_form_eligibility_sync_v2', 1, false );
		}
		if ( ( defined( 'ELEMENTOR_PRO_VERSION' ) || class_exists( '\\ElementorPro\\Plugin' ) )
			&& SiteAssure_Utils::is_onboarding_complete() && ! get_option( 'siteassure_elementor_document_identity_v1', false ) ) {
			// Cached widget-only results cannot prove which copied Elementor form was seen.
			update_option( 'siteassure_elementor_document_identity_v1', 1, false );
			$this->form_discovery->rebaseline_after_identity_upgrade();
			$this->form_auditor->upgrade_elementor_discovery();
			$this->cloud->schedule_form_monitor_sync();
			$this->cloud->schedule_remote_monitor_sync();
		}

		// Unpublished development builds were consolidated into the next SVN release.
		// Keep the upgrade marker current so later public upgrades are not skipped.
		if ( '0.21.93' === SITEASSURE_VERSION && in_array( $installed, array( '0.21.94', '0.21.95' ), true ) ) {
			update_option( 'siteassure_version', SITEASSURE_VERSION, false );
			return;
		}
		if ( ! version_compare( $installed, SITEASSURE_VERSION, '<' ) ) {
			return;
		}

		SiteAssure_Activator::create_tables();
		SiteAssure_Activator::seed_settings();
		SiteAssure_Activator::schedule_scan();
		$this->capabilities->maybe_seed_defaults();
		$this->fatal_assurance->reconcile_upgrade( $installed );
		if ( version_compare( $installed, '0.22.13', '<' ) && SiteAssure_Utils::is_onboarding_complete() ) {
			update_option( 'siteassure_form_provider_inventory_retry', array( 'started_at' => time(), 'attempts' => 0 ), false );
			if ( ! wp_next_scheduled( 'siteassure_form_provider_retry' ) ) { wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'siteassure_form_provider_retry' ); }
		}
		if ( version_compare( $installed, '0.22.11', '<' ) ) {
			$this->form_auditor->upgrade_multilingual_form_discovery();
		}
		if ( version_compare( $installed, '0.22.08', '<' ) && SiteAssure_Utils::is_onboarding_complete()
			&& ! wp_next_scheduled( 'siteassure_form_provider_policy_upgrade' ) ) {
			wp_schedule_single_event( time() + 20, 'siteassure_form_provider_policy_upgrade' );
		}
		if ( version_compare( $installed, '0.21.98', '<' ) ) {
			$this->capabilities->reconcile_healthy_incidents( null, true, true );
		}
		if ( version_compare( $installed, '0.21.67', '<' ) ) {
			$this->form_auditor->upgrade_form_url_discovery();
		}
		if ( version_compare( $installed, '0.21.64', '<' ) ) {
			// Repair older incidents even when the saved runtime and latest scan
			// already say the component is active. This repair sends no old alerts.
			$this->capabilities->reconcile_healthy_incidents( null, true );
		}

		if ( version_compare( $installed, '0.21.41', '<' ) ) {
			// Older releases could strand an incident when its page or form was
			// removed before another scan supplied a passing result.
			$this->scanner->reconcile_active_incidents_with_current_configuration();
		}
		if ( version_compare( $installed, '0.21.58', '<' ) && version_compare( $installed, '0.21.41', '>=' ) ) {
			// Close issues for forms and pages removed through an older cloud
			// command before this release reconciled the local incident history.
			$this->scanner->reconcile_active_incidents_with_current_configuration();
		}

		if ( version_compare( $installed, '0.21.42', '<' ) ) {
			$settings = get_option( 'siteassure_settings', array() );
			$settings = is_array( $settings ) ? $settings : array();
			if ( empty( $settings['onboarding_completed'] ) && ! empty( $settings['onboarding_completed_at'] ) ) {
				// Releases before 0.21.42 marked a voluntary rerun as incomplete,
				// which could trap an already configured site in the wizard.
				$settings['onboarding_completed']    = 1;
				$settings['onboarding_rerun_active'] = 0;
				update_option( 'siteassure_settings', $settings, false );
			}
			// Publish critical-page baselines and enable cloud-owned content checks
			// promptly instead of waiting for the next hourly monitor-definition sync.
			$this->cloud->schedule_remote_monitor_sync();
		}

		if ( version_compare( $installed, '0.6.1', '<' ) ) {
			$settings = get_option( 'siteassure_settings', array() );
			$settings = is_array( $settings ) ? $settings : array();
			if ( ! array_key_exists( 'form_inactivity_days_global', $settings ) ) {
				$legacy_values = isset( $settings['form_inactivity_days'] ) && is_array( $settings['form_inactivity_days'] ) ? array_map( 'absint', $settings['form_inactivity_days'] ) : array();
				$legacy_values = array_values( array_filter( $legacy_values ) );
				$global_days   = $legacy_values ? min( $legacy_values ) : 0;
				$settings['form_inactivity_days_global'] = $global_days ? min( 30, $global_days ) : 7;
			}
			unset( $settings['form_inactivity_days'] );
			update_option( 'siteassure_settings', $settings, false );
		}

		if ( version_compare( $installed, '0.7.0', '<' ) ) {
			$settings    = get_option( 'siteassure_settings', array() );
			$settings    = is_array( $settings ) ? $settings : array();
			$tracked     = isset( $settings['tracked_forms'] ) && is_array( $settings['tracked_forms'] ) ? $settings['tracked_forms'] : array();
			$legacy_cf7  = isset( $settings['tracked_cf7_forms'] ) && is_array( $settings['tracked_cf7_forms'] ) ? array_values( array_unique( array_filter( array_map( 'absint', $settings['tracked_cf7_forms'] ) ) ) ) : array();
			$initialized = isset( $settings['form_tracking_initialized_providers'] ) && is_array( $settings['form_tracking_initialized_providers'] ) ? $settings['form_tracking_initialized_providers'] : array();

			foreach ( $legacy_cf7 as $form_id ) {
				$tracked[] = 'cf7:' . $form_id;
			}
			if ( ! empty( $settings['form_tracking_initialized'] ) || $legacy_cf7 ) {
				$initialized['cf7'] = 1;
			}
			$settings['tracked_forms']                       = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $tracked ) ) ) );
			$settings['form_tracking_initialized_providers'] = $initialized;
			update_option( 'siteassure_settings', $settings, false );

			$runtime = get_option( 'siteassure_form_runtime', array() );
			if ( is_array( $runtime ) ) {
				foreach ( array_keys( $runtime ) as $legacy_key ) {
					if ( false !== strpos( (string) $legacy_key, ':' ) ) {
						continue;
					}
					$form_id = absint( $legacy_key );
					if ( $form_id && ! isset( $runtime[ 'cf7:' . $form_id ] ) ) {
						$runtime[ 'cf7:' . $form_id ] = $runtime[ $legacy_key ];
					}
					unset( $runtime[ $legacy_key ] );
				}
				update_option( 'siteassure_form_runtime', $runtime, false );
			}

			$baseline = get_option( 'siteassure_form_baseline', array() );
			if ( is_array( $baseline ) ) {
				$normalized = array();
				foreach ( $baseline as $legacy_key => $entry ) {
					$key = false !== strpos( (string) $legacy_key, ':' ) ? sanitize_text_field( $legacy_key ) : 'cf7:' . absint( $legacy_key );
					if ( 'cf7:0' === $key ) {
						continue;
					}
					$entry             = is_array( $entry ) ? $entry : array();
					$entry['key']      = $key;
					$entry['provider'] = isset( $entry['provider'] ) ? sanitize_key( $entry['provider'] ) : 'cf7';
					$entry['id']       = isset( $entry['id'] ) ? sanitize_text_field( (string) $entry['id'] ) : (string) absint( $legacy_key );
					$normalized[ $key ] = $entry;
				}
				update_option( 'siteassure_form_baseline', $normalized, false );
			}
		}

		if ( version_compare( $installed, '0.7.1', '<' ) ) {
			$runtime = get_option( 'siteassure_form_runtime', array() );
			if ( is_array( $runtime ) ) {
				foreach ( $runtime as $form_key => $entry ) {
					if ( ! is_array( $entry ) ) {
						continue;
					}
					if ( ! array_key_exists( 'last_validation_check_at', $entry ) && array_key_exists( 'last_processing_check_at', $entry ) ) {
						$entry['last_validation_check_at'] = $entry['last_processing_check_at'];
					}
					if ( ! array_key_exists( 'validation_status', $entry ) && array_key_exists( 'processing_status', $entry ) ) {
						$entry['validation_status'] = $entry['processing_status'];
					}
					if ( ! array_key_exists( 'validation_message', $entry ) && array_key_exists( 'processing_message', $entry ) ) {
						$entry['validation_message'] = $entry['processing_message'];
					}
					$entry += array(
						'last_notification_check_at' => '',
						'notification_status'        => 'unknown',
						'notification_message'       => __( 'Notification handoff has not been checked yet.', 'site-assurance' ),
						'notification_count'         => 0,
						'last_real_mail_status'      => 'unknown',
						'last_real_mail_message'     => __( 'No WordPress mail outcome has been linked to a real submission yet.', 'site-assurance' ),
					);
					unset( $entry['last_processing_check_at'], $entry['processing_status'], $entry['processing_message'] );
					$runtime[ $form_key ] = $entry;
				}
				update_option( 'siteassure_form_runtime', $runtime, false );
			}
		}


		if ( version_compare( $installed, '0.7.4', '<' ) ) {
			$runtime = get_option( 'siteassure_form_runtime', array() );
			if ( is_array( $runtime ) ) {
				foreach ( $runtime as $form_key => $entry ) {
					if ( ! is_array( $entry ) ) {
						continue;
					}
					$entry += array(
						'last_challenge_check_at'    => '',
						'challenge_status'           => 'unknown',
						'challenge_message'          => __( 'Challenge protection has not been checked yet.', 'site-assurance' ),
						'challenge_frontend_status'  => 'unknown',
						'challenge_frontend_message' => __( 'Frontend challenge presence has not been checked yet.', 'site-assurance' ),
					);
					$runtime[ $form_key ] = $entry;
				}
				update_option( 'siteassure_form_runtime', $runtime, false );
			}
		}

		if ( version_compare( $installed, '0.7.5', '<' ) ) {
			$legacy_heartbeat = absint( get_option( 'siteassure_last_mail_heartbeat', 0 ) );
			if ( $legacy_heartbeat ) {
				$heartbeat_events = $this->logger->get_events_by_type( 'mail_heartbeat', 1 );
				$latest_heartbeat = $heartbeat_events ? reset( $heartbeat_events ) : array();
				if ( isset( $latest_heartbeat['severity'] ) && 'critical' === $latest_heartbeat['severity'] ) {
					update_option( 'siteassure_last_mail_heartbeat_attempt', $legacy_heartbeat, false );
					update_option( 'siteassure_last_mail_heartbeat_failure', $legacy_heartbeat, false );
					delete_option( 'siteassure_last_mail_heartbeat' );
				} else {
					update_option( 'siteassure_last_mail_heartbeat_attempt', $legacy_heartbeat, false );
				}
			}
		}


		if ( version_compare( $installed, '0.16.0', '<' ) ) {
			$settings = get_option( 'siteassure_settings', array() );
			$settings = is_array( $settings ) ? $settings : array();

			// Do not force the new onboarding wizard on established installations.
			if ( ! array_key_exists( 'onboarding_completed', $settings ) ) {
				$settings['onboarding_completed'] = 1;
				$settings['onboarding_version']   = 1;
			}
			update_option( 'siteassure_settings', $settings, false );
		}

		if ( version_compare( $installed, '0.21.68', '<' ) && ! wp_next_scheduled( 'siteassure_upgrade_form_presence' ) ) {
			wp_schedule_single_event( time() + 30, 'siteassure_upgrade_form_presence' );
		}

		if ( version_compare( $installed, '0.21.105', '<' ) ) {
			$this->cloud->schedule_form_monitor_sync();
			$this->cloud->schedule_remote_monitor_sync();
		}

		update_option( 'siteassure_version', SITEASSURE_VERSION, false );
		if ( ! get_option( 'siteassure_activated_at', 0 ) ) {
			update_option( 'siteassure_activated_at', time(), false );
		}
		if ( ! get_option( 'siteassure_weekly_summary_started_at', 0 ) ) {
			update_option( 'siteassure_weekly_summary_started_at', time(), false );
		}

		if ( $this->form_auditor->supports_any_form_provider() && ! wp_next_scheduled( 'siteassure_run_form_assurance' ) ) {
			wp_schedule_single_event( time() + 60, 'siteassure_run_form_assurance' );
		}
	}


	/**
	 * Record that WordPress is currently processing a cron request.
	 *
	 * This observes both page-load spawning and external server schedulers that
	 * call wp-cron.php. Writes are throttled to avoid updating an option for
	 * every event in the same cron request.
	 *
	 * @return void
	 */
	public function observe_cron_request() {
		if ( ! wp_doing_cron() ) {
			return;
		}

		$last = absint( get_option( 'siteassure_last_cron_request_at', 0 ) );
		if ( ! $last || time() - $last >= 5 * MINUTE_IN_SECONDS ) {
			update_option( 'siteassure_last_cron_request_at', time(), false );
		}
	}

	/**
	 * Self-heal both SiteAssure schedules when another plugin, a database
	 * cleanup, or a failed activation request removed either WP-Cron event.
	 *
	 * @return void
	 */
	public function ensure_assurance_schedule() {
		SiteAssure_Activator::schedule_scan();
	}

	/**
	 * Record execution of a SiteAssure-owned cron callback.
	 *
	 * @return void
	 */
	public function cron_heartbeat() {
		$now = time();
		update_option( 'siteassure_last_cron_request_at', $now, false );
		update_option( 'siteassure_last_cron_heartbeat_at', $now, false );
	}

	/**
	 * Run scheduled local scan.
	 *
	 * @return void
	 */
	public function scheduled_scan() {
		$this->cron_heartbeat();
		if ( ! SiteAssure_Utils::is_onboarding_complete() ) {
			return;
		}
		update_option( 'siteassure_last_scheduled_scan_started_at', time(), false );
		set_transient( 'siteassure_scheduled_scan_running', 1, 30 * MINUTE_IN_SECONDS );
		try {
			$this->form_auditor->maybe_send_weekly_heartbeat();
			$scan = $this->scanner->run( 'scheduled' );
			update_option( 'siteassure_last_scheduled_scan_completed_at', time(), false );
			$this->notifier->maybe_send_scan_alert( $scan );
			if ( ! empty( $scan['changes']['resolved'] ) ) {
				$this->notifier->send_recovery_alert( $scan['changes']['resolved'], 'scheduled' );
			}
			$this->notifier->maybe_send_weekly_summary( $scan, $this->weekly_summary_metrics() );
		} finally {
			delete_transient( 'siteassure_scheduled_scan_running' );
		}
	}

	/** Deliver only changes produced by a lightweight presence recovery. */
	public function form_presence_updated() {
		$scan = $this->scanner->refresh_form_presence_scan();
		if ( ! $scan ) { return; }
		$this->notifier->maybe_send_scan_alert( $scan );
		if ( ! empty( $scan['changes']['resolved'] ) ) {
			$this->notifier->send_recovery_alert( $scan['changes']['resolved'], 'form_presence_retry' );
		}
	}

	/** A provider unavailable during an update is checked from a separate request. */
	public function form_provider_inventory_retry() {
		if ( ! SiteAssure_Utils::is_onboarding_complete() || ! get_option( 'siteassure_form_provider_inventory_retry' ) ) { return; }
		$scan = $this->scanner->run( 'provider_inventory_retry' );
		$this->notifier->maybe_send_scan_alert( $scan );
		if ( ! empty( $scan['changes']['resolved'] ) ) { $this->notifier->send_recovery_alert( $scan['changes']['resolved'], 'provider_inventory_retry' ); }
	}

	/** Publish the current mail health through the normal scan and incident flow. */
	public function mail_recovery_check() {
		$scan = $this->scanner->refresh_wordpress_mail_assurance();
		if ( $scan ) { $this->notifier->maybe_send_scan_alert( $scan ); }
		if ( ! empty( $scan['changes']['resolved'] ) ) {
			$this->notifier->send_recovery_alert( $scan['changes']['resolved'], 'wordpress_mail' );
		}
	}

	/** Send the quiet provider-policy reconciliation through the normal scan report. */
	public function form_provider_policy_upgrade() {
		$this->scanner->refresh_form_inventory_policy();
	}

	/**
	 * Run one consolidated assurance scan after important configuration changes.
	 *
	 * @return void
	 */
	public function targeted_assurance() {
		if ( ! SiteAssure_Utils::is_onboarding_complete() ) {
			return;
		}

		$pending = (array) get_option( 'siteassure_pending_targeted_assurance', array() );
		if ( ! $pending ) {
			return;
		}

		// A plugin update can schedule post-update assurance just before the
		// settings-change assurance scheduled by updated_option(). If the two
		// callbacks run in the opposite order, give the post-update scan a chance
		// to finish first. That scan already covers the complete site and should be
		// the authoritative result for the update.
		if ( $this->post_update_assurance_is_pending() ) {
			if ( ! wp_next_scheduled( 'siteassure_targeted_assurance' ) ) {
				wp_schedule_single_event( time() + 30, 'siteassure_targeted_assurance' );
			}
			return;
		}

		// Reuse a completed post-update scan only while it still describes the
		// settings being checked. A later correction needs its own recovery scan.
		if ( $this->post_update_scan_covers_pending_assurance( $pending ) ) {
			$this->logger->log_event(
				'settings_assurance_coalesced',
				'info',
				__( 'Post-settings assurance used the completed update scan', 'site-assurance' ),
				__( 'The completed post-update assurance scan already covered the recent settings change, so a duplicate targeted scan was not run.', 'site-assurance' ),
				array(
					'area'      => 'core',
					'options'   => isset( $pending['options'] ) ? $pending['options'] : array(),
					'source'    => 'post_update',
					'coalesced' => true,
				)
			);
			delete_option( 'siteassure_pending_targeted_assurance' );
			wp_clear_scheduled_hook( 'siteassure_targeted_assurance' );
			return;
		}

		$scan  = $this->scanner->run( 'settings_change' );
		$areas = isset( $pending['areas'] ) ? array_values( array_unique( array_map( 'sanitize_key', (array) $pending['areas'] ) ) ) : array();
		$map   = array(
			'core'      => array( 'site', 'pages' ),
			'themes'    => array( 'pages', 'forms' ),
			'ecommerce' => array( 'ecommerce', 'pages' ),
			'plugins'   => array( 'capabilities', 'forms', 'plugins' ),
		);
		$cats = array();
		foreach ( $areas as $area ) {
			$cats = array_merge( $cats, isset( $map[ $area ] ) ? $map[ $area ] : array( $area ) );
		}
		$cats         = array_values( array_unique( array_filter( $cats ) ) );
		$options      = isset( $pending['options'] ) ? array_values( array_unique( array_map( 'sanitize_key', (array) $pending['options'] ) ) ) : array();
		$direct_alerts = array();
		if ( in_array( 'blog_public', $options, true ) ) {
			$direct_alerts[] = 'sitewide_search_visibility';
		}
		if ( in_array( 'woocommerce_checkout_page_id', $options, true ) ) {
			$direct_alerts[] = 'checkout_page';
		}
		$issues = array();

		// Attribute only newly introduced or materially changed findings to this
		// settings operation. Existing unrelated warnings remain in the scan but
		// are not reported as consequences of the current change.
		foreach ( ! empty( $scan['changes']['new'] ) ? (array) $scan['changes']['new'] : array() as $check ) {
			if ( ! empty( $check['id'] ) && in_array( $check['id'], $direct_alerts, true ) ) {
				continue;
			}
			if ( ! in_array( isset( $check['status'] ) ? $check['status'] : '', array( 'warning', 'critical' ), true ) ) {
				continue;
			}
			if ( $cats && ! in_array( isset( $check['category'] ) ? $check['category'] : '', $cats, true ) ) {
				continue;
			}
			// Keep the verification evidence until the local notifier filters PHP alerts.
			if ( 'recent_fatal_errors' === ( $check['id'] ?? '' ) ) {
				$issues[] = $check;
				continue;
			}
			$issues[] = array(
				'status'  => $check['status'],
				'title'   => $check['title'],
				'message' => $check['message'],
			);
		}

		if ( $issues ) {
			$this->logger->log_event(
				'settings_assurance_issue',
				'warning',
				__( 'Post-settings assurance needs attention', 'site-assurance' ),
				__( 'A targeted assurance scan found a new problem after important WordPress settings changed.', 'site-assurance' ),
				array( 'area' => 'core', 'options' => isset( $pending['options'] ) ? $pending['options'] : array() )
			);
			$this->notifier->send_immediate_alert( __( 'A critical website setting changed', 'site-assurance' ), $issues, 'settings_change' );
		} else {
			$this->logger->log_event(
				'settings_assurance_passed',
				'pass',
				__( 'Post-settings assurance passed', 'site-assurance' ),
				__( 'The targeted local assurance scan found no new problems after the settings change.', 'site-assurance' ),
				array( 'area' => 'core', 'options' => isset( $pending['options'] ) ? $pending['options'] : array() )
			);
		}
		if ( ! empty( $scan['changes']['resolved'] ) ) {
			$this->notifier->send_recovery_alert( $scan['changes']['resolved'], 'settings_change' );
		}
		delete_option( 'siteassure_pending_targeted_assurance' );
		wp_clear_scheduled_hook( 'siteassure_targeted_assurance' );
	}

	/**
	 * Whether a recently completed update still has post-update assurance work
	 * scheduled. This prevents targeted assurance from racing that scan.
	 *
	 * @return bool
	 */
	private function post_update_assurance_is_pending() {
		$snapshot = get_option( 'siteassure_pending_update_snapshot', array() );
		if ( ! is_array( $snapshot ) || empty( $snapshot['completed_at'] ) ) {
			return false;
		}

		$completed_at = absint( $snapshot['completed_at'] );
		if ( ! $completed_at || $completed_at > time() || $completed_at < time() - 10 * MINUTE_IN_SECONDS ) {
			return false;
		}

		return (bool) wp_next_scheduled( 'siteassure_post_update_assurance' );
	}

	/**
	 * Determine whether the latest full update scan already covers this pending
	 * settings change. A full post-update scan makes the targeted scan redundant.
	 *
	 * @param array $pending Pending settings assurance data.
	 * @return bool
	 */
	private function post_update_scan_covers_pending_assurance( $pending ) {
		$scan = $this->logger->get_latest_scan();
		if ( ! is_array( $scan ) || 'post_update' !== ( isset( $scan['source'] ) ? sanitize_key( $scan['source'] ) : '' ) || empty( $scan['checks'] ) ) {
			return false;
		}

		$pending_at = ! empty( $pending['created_at'] ) ? absint( $pending['created_at'] ) : 0;
		$scan_at    = ! empty( $scan['completed_at'] ) ? strtotime( (string) $scan['completed_at'] ) : 0;
		if ( $pending_at && $scan_at && $scan_at < $pending_at ) {
			return false;
		}

		if ( in_array( 'permalink_structure', (array) ( $pending['options'] ?? array() ), true ) ) {
			$observed = null;
			foreach ( $scan['checks'] as $check ) {
				if ( 'permalinks' === ( $check['id'] ?? '' ) ) { $observed = $check['details']['current_structure'] ?? null; break; }
			}
			if ( null === $observed || (string) $observed !== (string) get_option( 'permalink_structure', '' ) ) { return false; }
		}

		return true;
	}

	/**
	 * Run an overdue targeted assurance check on the next healthy request.
	 *
	 * This mirrors the post-update fallback and protects low-traffic sites where
	 * WP-Cron does not start the single scheduled event promptly.
	 *
	 * @return void
	 */
	public function maybe_run_overdue_targeted_assurance() {
		if ( ! SiteAssure_Utils::is_onboarding_complete() ) {
			return;
		}

		$pending = (array) get_option( 'siteassure_pending_targeted_assurance', array() );
		if ( ! $pending || empty( $pending['created_at'] ) || absint( $pending['created_at'] ) > time() - 90 ) {
			return;
		}
		$this->targeted_assurance();
	}


	/**
	 * Establish the first baseline after onboarding and honor local alert settings.
	 *
	 * @return void
	 */
	public function onboarding_initial_scan() {
		if ( ! SiteAssure_Utils::is_onboarding_complete() ) {
			return;
		}
		if ( get_transient( 'siteassure_onboarding_initial_scan_running' ) ) {
			return;
		}

		set_transient( 'siteassure_onboarding_initial_scan_running', 1, 30 * MINUTE_IN_SECONDS );
		update_option( 'siteassure_onboarding_initial_scan_started_at', time(), false );
		try {
			$scan = $this->scanner->run( 'onboarding' );
			update_option( 'siteassure_onboarding_initial_scan_completed_at', time(), false );
			delete_option( 'siteassure_onboarding_initial_scan_queued_at' );

			// Setup is complete at this point. Respect the administrator's local
			// alert choice immediately; an active cloud connection still owns and
			// deduplicates the corresponding independent notification.
			$this->notifier->maybe_send_scan_alert( $scan, true );
		} finally {
			delete_transient( 'siteassure_onboarding_initial_scan_running' );
			wp_clear_scheduled_hook( 'siteassure_onboarding_initial_scan' );
		}
	}

	/**
	 * Run a first baseline that WP-Cron did not start promptly.
	 *
	 * The fallback is limited to an authenticated administrator request so a
	 * public page view never unexpectedly performs the initial full scan.
	 *
	 * @return void
	 */
	public function maybe_run_overdue_initial_scan() {
		if ( ! is_admin() || wp_doing_ajax() || ! current_user_can( 'manage_options' ) || ! SiteAssure_Utils::is_onboarding_complete() ) {
			return;
		}
		if ( absint( get_option( 'siteassure_onboarding_initial_scan_completed_at', 0 ) ) || get_transient( 'siteassure_onboarding_initial_scan_running' ) ) {
			return;
		}

		$queued_at = absint( get_option( 'siteassure_onboarding_initial_scan_queued_at', 0 ) );
		if ( ! $queued_at || $queued_at > time() - 60 ) {
			return;
		}
		$this->onboarding_initial_scan();
	}

	/** Cache counters for one hour so frequent cloud heartbeats do not scan local history. */
	public function weekly_summary_snapshot() {
		$snapshot = (array) get_option( 'siteassure_weekly_metrics', array() );
		if ( empty( $snapshot['observed_at'] ) || strtotime( $snapshot['observed_at'] ) < time() - HOUR_IN_SECONDS ) {
			$this->weekly_summary_metrics();
			$snapshot = (array) get_option( 'siteassure_weekly_metrics', array() );
		}
		$result = array( 'observed_at' => $snapshot['observed_at'], 'period_start' => $snapshot['period_start'], 'period_end' => $snapshot['period_end'] );
		foreach ( array( 'protected_healthy', 'protected_attention', 'tracked_forms', 'form_successes', 'form_failures', 'mail_successes', 'mail_failures', 'changes', 'post_update_passes', 'incidents_opened', 'incidents_resolved', 'open_incidents' ) as $key ) {
			$result[ $key ] = min( 2000000000, absint( isset( $snapshot['metrics'][ $key ] ) ? $snapshot['metrics'][ $key ] : 0 ) );
		}
		return $result;
	}

	private function weekly_summary_metrics() {
		$since      = time() - WEEK_IN_SECONDS;
		$protected  = $this->capabilities->evaluate();
		$healthy    = 0;
		$attention  = 0;
		foreach ( $protected as $result ) {
			if ( 'pass' === $result['status'] ) {
				++$healthy;
			} else {
				++$attention;
			}
		}
		$form_metrics = $this->form_auditor->get_period_metrics( 7 );
		$form_summary = $this->form_auditor->get_operational_summary();
		$changes = $this->logger->count_events_since( array( 'update_completed', 'plugin_activated', 'plugin_deactivated', 'plugin_deleted', 'theme_switched', 'theme_deleted', 'core_settings_changed', 'themes_settings_changed', 'ecommerce_settings_changed', 'plugins_settings_changed' ), $since );
		$metrics = array_merge(
			$form_metrics,
			array(
				'protected_healthy'   => $healthy,
				'protected_attention' => $attention,
				'tracked_forms'        => absint( $form_summary['tracked'] ),
				'changes'              => $changes,
				'post_update_passes'   => $this->logger->count_events_since( array( 'post_update_assurance_passed' ), $since ),
				'incidents_opened'     => $this->logger->count_incidents( '', $since ),
				'open_incidents'       => $this->logger->count_incidents( 'open' ) + $this->logger->count_incidents( 'acknowledged' ),
				'incidents_resolved'   => $this->logger->count_incidents( 'resolved', $since ),
			)
		);
		update_option( 'siteassure_weekly_metrics', array( 'observed_at' => gmdate( 'Y-m-d\TH:i:s\Z' ), 'period_start' => gmdate( 'Y-m-d\TH:i:s\Z', $since ), 'period_end' => gmdate( 'Y-m-d\TH:i:s\Z' ), 'metrics' => $metrics ), false );
		return $metrics;
	}


	/**
	 * Register focused Site Health tests for active assurance problems.
	 *
	 * @param array $tests Site Health tests.
	 * @return array
	 */
	public function site_health_tests( $tests ) {
		$tests['direct']['siteassure_schedule'] = array(
			'label' => __( 'SiteAssure automatic scan schedule', 'site-assurance' ),
			'test'  => array( $this, 'site_health_schedule' ),
		);
		$tests['direct']['siteassure_incidents'] = array(
			'label' => __( 'SiteAssure open incidents', 'site-assurance' ),
			'test'  => array( $this, 'site_health_incidents' ),
		);
		$tests['direct']['siteassure_mail'] = array(
			'label' => __( 'SiteAssure WordPress mail health', 'site-assurance' ),
			'test'  => array( $this, 'site_health_mail' ),
		);
		return $tests;
	}

	/**
	 * Site Health result for automatic assurance freshness.
	 *
	 * @return array
	 */
	public function site_health_schedule() {
		$schedule = SiteAssure_Utils::get_schedule_status();
		$good     = in_array( $schedule['status'], array( 'pass', 'info' ), true );
		return array(
			'label'       => $schedule['title'],
			'status'      => $good ? 'good' : ( 'critical' === $schedule['status'] ? 'critical' : 'recommended' ),
			'badge'       => array( 'label' => __( 'SiteAssure', 'site-assurance' ), 'color' => 'blue' ),
			'description' => '<p>' . esc_html( $schedule['message'] ) . '</p>',
			'actions'     => '<p><a href="' . esc_url( admin_url( 'admin.php?page=site-assurance' ) ) . '">' . esc_html__( 'Open SiteAssure', 'site-assurance' ) . '</a></p>',
			'test'        => 'siteassure_schedule',
		);
	}

	/**
	 * Site Health result for open incidents.
	 *
	 * @return array
	 */
	public function site_health_incidents() {
		$count = $this->logger->count_incidents( 'open' );
		return array(
			'label'       => $count ? __( 'SiteAssure has open incidents', 'site-assurance' ) : __( 'SiteAssure has no open incidents', 'site-assurance' ),
			'status'      => $count ? 'critical' : 'good',
			'badge'       => array( 'label' => __( 'SiteAssure', 'site-assurance' ), 'color' => 'blue' ),
			'description' => '<p>' . esc_html( $count ? sprintf( /* translators: %d: issue or incident count. */ _n( '%d active incident may affect an important website function.', '%d active incidents may affect important website functions.', $count, 'site-assurance' ), $count ) : __( 'No unresolved SiteAssure incidents are recorded.', 'site-assurance' ) ) . '</p>',
			'actions'     => '<p><a href="' . esc_url( admin_url( 'admin.php?page=site-assurance' ) ) . '">' . esc_html__( 'Review incidents', 'site-assurance' ) . '</a></p>',
			'test'        => 'siteassure_incidents',
		);
	}

	/**
	 * Site Health result for WordPress mail processing.
	 *
	 * @return array
	 */
	public function site_health_mail() {
		$mail = $this->form_auditor->get_mail_runtime();
		$bad  = 'critical' === $mail['last_status'];
		return array(
			'label'       => $bad ? __( 'The latest observed WordPress mail attempt failed', 'site-assurance' ) : __( 'No current WordPress mail failure is recorded', 'site-assurance' ),
			'status'      => $bad ? 'critical' : 'good',
			'badge'       => array( 'label' => __( 'SiteAssure', 'site-assurance' ), 'color' => 'blue' ),
			'description' => '<p>' . esc_html( $bad ? sprintf( /* translators: %1$s: preceding WordPress mail health message. */ __( '%1$s Local SiteAssure email alerts may also fail until WordPress mail recovers.', 'site-assurance' ), $mail['last_error'] ) : __( 'SiteAssure has not recorded an unresolved immediate WordPress mail-processing error.', 'site-assurance' ) ) . '</p>',
			'actions'     => '<p><a href="' . esc_url( admin_url( 'admin.php?page=site-assurance-forms' ) ) . '">' . esc_html__( 'Review mail health', 'site-assurance' ) . '</a></p>',
			'test'        => 'siteassure_mail',
		);
	}

	/**
	 * Add plugin row links.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public function action_links( $links ) {
		array_unshift(
			$links,
			'<a href="' . esc_url( admin_url( 'admin.php?page=site-assurance' ) ) . '">' . esc_html__( 'Dashboard', 'site-assurance' ) . '</a>'
		);

		return $links;
	}
}
