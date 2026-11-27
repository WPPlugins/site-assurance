<?php
/**
 * Plugin activation and lifecycle tasks.
 *
 * @package SiteAssure
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SiteAssure_Activator {

	/**
	 * Activate the plugin.
	 *
	 * @return void
	 */
	public static function activate() {
		$previous_version = (string) get_option( 'siteassure_version', '' );
		self::create_tables();
		self::seed_settings();
		if ( class_exists( 'SiteAssure_Daily_Metrics' ) ) SiteAssure_Daily_Metrics::bootstrap();
		self::schedule_scan();
		if ( $previous_version && version_compare( $previous_version, '0.22.13', '<' ) && SiteAssure_Utils::is_onboarding_complete() ) {
			update_option( 'siteassure_form_provider_inventory_retry', array( 'started_at' => time(), 'attempts' => 0 ), false );
			if ( ! wp_next_scheduled( 'siteassure_form_provider_retry' ) ) { wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'siteassure_form_provider_retry' ); }
		}
		// Activation writes the current version before the normal upgrade hook.
		// Also migrate cached URLs when an older installation is reactivated.
		if ( $previous_version && version_compare( $previous_version, '0.21.67', '<' )
			&& ! wp_next_scheduled( 'siteassure_upgrade_form_url_discovery' ) ) {
			wp_schedule_single_event( time() + 30, 'siteassure_upgrade_form_url_discovery' );
		}

		if ( $previous_version && version_compare( $previous_version, '0.21.68', '<' ) && ! wp_next_scheduled( 'siteassure_upgrade_form_presence' ) ) {
			wp_schedule_single_event( time() + 30, 'siteassure_upgrade_form_presence' );
		}

		update_option( 'siteassure_version', SITEASSURE_VERSION, false );
		if ( ! get_option( 'siteassure_activated_at', 0 ) ) {
			update_option( 'siteassure_activated_at', time(), false );
		}
		if ( ! get_option( 'siteassure_weekly_summary_started_at', 0 ) ) {
			update_option( 'siteassure_weekly_summary_started_at', time(), false );
		}
		set_transient( 'siteassure_activation_redirect', 1, 60 );
	}

	/**
	 * Deactivate the plugin.
	 *
	 * @return void
	 */
	public static function deactivate() {
		if ( class_exists( 'SiteAssure_Daily_Metrics' ) ) SiteAssure_Daily_Metrics::deactivate();
		wp_clear_scheduled_hook( 'siteassure_scheduled_scan' );
		wp_clear_scheduled_hook( 'siteassure_mail_recovery_check' );
		wp_clear_scheduled_hook( 'siteassure_form_provider_retry' );
		wp_clear_scheduled_hook( 'siteassure_form_discovery_sweep' );
		wp_clear_scheduled_hook( 'siteassure_form_discovery_baseline' );
		wp_clear_scheduled_hook( 'siteassure_form_discovery_notify' );
		wp_clear_scheduled_hook( 'siteassure_form_discovery_capture_retry' );
		wp_clear_scheduled_hook( 'siteassure_cron_heartbeat' );
		wp_clear_scheduled_hook( 'siteassure_run_form_assurance' );
		wp_unschedule_hook( 'siteassure_retry_form_presence' );
		wp_clear_scheduled_hook( 'siteassure_upgrade_form_presence' );
		wp_clear_scheduled_hook( 'siteassure_form_provider_policy_upgrade' );
		wp_clear_scheduled_hook( 'siteassure_upgrade_elementor_discovery' );
		wp_clear_scheduled_hook( 'siteassure_post_update_assurance' );
		wp_unschedule_hook( 'siteassure_fatal_confirmation' );
		wp_clear_scheduled_hook( 'siteassure_fatal_report' );
		wp_unschedule_hook( 'siteassure_fatal_impact_confirmation' );
		wp_clear_scheduled_hook( 'siteassure_fatal_impact_report' );
		wp_clear_scheduled_hook( 'siteassure_targeted_assurance' );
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
		wp_clear_scheduled_hook( 'siteassure_discover_form_placements_batch' );
		wp_clear_scheduled_hook( 'siteassure_upgrade_form_url_discovery' );
		wp_unschedule_hook( 'siteassure_discover_edited_form_page' );
		wp_clear_scheduled_hook( 'siteassure_onboarding_initial_scan' );
	}

	/**
	 * Create custom database tables.
	 *
	 * @return void
	 */
	public static function create_tables() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();
		$events_table    = SiteAssure_Utils::table( 'events' );
		$scans_table     = SiteAssure_Utils::table( 'scans' );
		$incidents_table = SiteAssure_Utils::table( 'incidents' );

		$daily_table = SiteAssure_Utils::table( 'daily_activity' );
		$daily_sql = "CREATE TABLE {$daily_table} (
			timezone_key char(40) NOT NULL,
			timezone varchar(80) NOT NULL,
			activity_date date NOT NULL,
			metric varchar(24) NOT NULL,
			form_key varchar(100) NOT NULL DEFAULT '',
			metric_value bigint(20) unsigned NOT NULL DEFAULT 0,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (timezone_key,activity_date,metric,form_key),
			KEY activity_date (activity_date)
		) {$charset_collate};";

		$events_sql = "CREATE TABLE {$events_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			event_type varchar(80) NOT NULL,
			severity varchar(20) NOT NULL DEFAULT 'info',
			title varchar(255) NOT NULL,
			message text NULL,
			context longtext NULL,
			fingerprint varchar(64) NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY event_type (event_type),
			KEY severity (severity),
			KEY fingerprint (fingerprint),
			KEY created_at (created_at)
		) {$charset_collate};";

		$scans_sql = "CREATE TABLE {$scans_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			source varchar(30) NOT NULL DEFAULT 'manual',
			status varchar(20) NOT NULL DEFAULT 'pass',
			score smallint(3) unsigned NOT NULL DEFAULT 100,
			summary longtext NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY created_at (created_at)
		) {$charset_collate};";


		$incidents_sql = "CREATE TABLE {$incidents_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			incident_key varchar(64) NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'open',
			severity varchar(20) NOT NULL DEFAULT 'warning',
			area varchar(40) NOT NULL DEFAULT 'monitoring',
			title varchar(255) NOT NULL,
			summary text NULL,
			context longtext NULL,
			opened_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			resolved_at datetime NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY incident_key (incident_key),
			KEY status (status),
			KEY severity (severity),
			KEY updated_at (updated_at)
		) {$charset_collate};";

		dbDelta( $events_sql );
		dbDelta( $scans_sql );
		dbDelta( $incidents_sql );
		dbDelta( $daily_sql );
	}

	/**
	 * Seed default options without overwriting existing settings.
	 *
	 * @return void
	 */
	public static function seed_settings() {
		if ( false === get_option( 'siteassure_settings', false ) ) {
			add_option( 'siteassure_settings', SiteAssure_Utils::default_settings(), '', false );
		}
	}

	/**
	 * Schedule the free local scan.
	 *
	 * @return void
	 */
	public static function schedule_scan() {
		if ( ! wp_next_scheduled( 'siteassure_scheduled_scan' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'siteassure_scheduled_scan' );
		}
		if ( ! wp_next_scheduled( 'siteassure_cron_heartbeat' ) ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'hourly', 'siteassure_cron_heartbeat' );
		}
	}
}
