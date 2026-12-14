<?php
/**
 * SiteAssure uninstall handler.
 *
 * @package SiteAssure
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$siteassure_settings = get_option( 'siteassure_settings', array() );

if ( empty( $siteassure_settings['delete_data_on_uninstall'] ) ) {
	return;
}

global $wpdb;

$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'siteassure_events' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'siteassure_scans' ) );
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'siteassure_daily_activity' ) );
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'siteassure_incidents' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

delete_option( 'siteassure_settings' );
delete_option( 'siteassure_version' );
delete_option( 'siteassure_last_scan_id' );
delete_option( 'siteassure_last_plugin_state' );
delete_option( 'siteassure_last_gateway_state' );
delete_option( 'siteassure_form_baseline' );
delete_option( 'siteassure_form_discovery_alert_state_v1' );
delete_option( 'siteassure_form_discovery_alert_lock' );
delete_metadata( 'user', 0, 'siteassure_form_discovery_seen_v1', '', true );
delete_option( 'siteassure_form_system_baseline' );
delete_option( 'siteassure_form_provider_inventory_retry' );
delete_option( 'siteassure_form_monitor_locations' );
delete_option( 'siteassure_last_alert_fingerprint' );
delete_option( 'siteassure_local_fatal_recipient' );
delete_option( 'siteassure_form_runtime' );
delete_option( 'siteassure_mail_runtime' );
delete_option( 'siteassure_last_mail_heartbeat' );
delete_option( 'siteassure_last_mail_heartbeat_attempt' );
delete_option( 'siteassure_last_mail_heartbeat_failure' );
delete_option( 'siteassure_email_delivery_backup' );
delete_transient( 'siteassure_email_delivery_check_lock' );
delete_option( 'siteassure_last_local_alert_attempt' );
delete_option( 'siteassure_last_local_alert_suppressed_at' );
delete_option( 'siteassure_last_local_alert_source' );
delete_option( 'siteassure_pending_update_snapshot' );
delete_option( 'siteassure_fatal_update_windows' );
delete_option( 'siteassure_fatal_published_revision' );
delete_option( 'siteassure_fatal_monitor_until' );
delete_transient( 'siteassure_fatal_followup_checked' );
delete_transient( 'siteassure_fatal_impact_checked' );
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'siteassure_fatal_impact_' ) . '%' ) );
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'siteassure_update_fatal_' ) . '%' ) );
delete_option( 'siteassure_protected_runtime' );
delete_option( 'siteassure_plugin_inactive_observations' );
delete_option( 'siteassure_intentional_plugin_deactivations' );
delete_option( 'siteassure_pending_content_recoveries' );
delete_option( 'siteassure_immediate_alert_history' );
delete_option( 'siteassure_queued_alerts' );
delete_option( 'siteassure_activated_at' );
delete_option( 'siteassure_weekly_summary_started_at' );
delete_option( 'siteassure_last_weekly_summary' );
delete_option( 'siteassure_notification_sync' );
delete_option( 'siteassure_weekly_metrics' );
delete_option( 'siteassure_daily_activity_state' );
delete_option( 'siteassure_daily_activity_schema' );
delete_option( 'siteassure_daily_activity_snapshot' );
delete_option( 'siteassure_last_scheduled_scan_started_at' );
delete_option( 'siteassure_last_scheduled_scan_completed_at' );
delete_option( 'siteassure_pending_targeted_assurance' );
delete_option( 'siteassure_submission_daily_counts' );
delete_option( 'siteassure_mail_daily_counts' );
delete_option( 'siteassure_cloud_credentials' );
delete_option( 'siteassure_cloud_pairing' );
delete_option( 'siteassure_cloud_runtime' );
delete_option( 'siteassure_cloud_outbox' );
delete_option( 'siteassure_site_access_credentials' );
delete_option( 'siteassure_form_frontend_discovery_state_v4' );
delete_option( 'siteassure_form_frontend_discovery_completed_at_v4' );
delete_option( 'siteassure_form_frontend_discovery_state_v5' );
delete_option( 'siteassure_form_frontend_discovery_completed_at_v5' );
delete_option( 'siteassure_form_frontend_placements_v5' );
delete_option( 'siteassure_form_frontend_url_cache_v5' );
delete_option( 'siteassure_form_frontend_initial_discovery_v1' );
delete_option( 'siteassure_onboarding_initial_scan_completed_at' );
delete_option( 'siteassure_critical_page_content_baselines' );
delete_option( 'siteassure_critical_page_content_refreshes' );
delete_option( 'siteassure_cloud_form_test_results' );
delete_option( 'siteassure_form_system_absence_confirmations' );
delete_option( 'siteassure_last_cron_heartbeat_at' );
delete_option( 'siteassure_last_cron_request_at' );
delete_option( 'siteassure_onboarding_initial_scan_queued_at' );
delete_option( 'siteassure_onboarding_initial_scan_started_at' );
delete_option( 'siteassure_permalink_structure_baseline' );
delete_option( 'siteassure_permalink_expected_structure' );
delete_option( 'siteassure_seen_paused_plugins' );
delete_option( 'siteassure_site_access_changed_at' );
delete_option( 'siteassure_site_access_scan_floor' );
delete_option( 'siteassure_woocommerce_test_user' );
delete_transient( 'siteassure_post_update_running' );
delete_transient( 'siteassure_scheduled_scan_running' );
delete_transient( 'siteassure_activation_redirect' );
delete_transient( 'siteassure_form_frontend_placements_v4' );
delete_transient( 'siteassure_form_frontend_discovery_lock_v4' );
delete_transient( 'siteassure_form_frontend_placements_v5' );
delete_transient( 'siteassure_form_frontend_discovery_lock_v5' );

wp_clear_scheduled_hook( 'siteassure_scheduled_scan' );
wp_clear_scheduled_hook( 'siteassure_mail_recovery_check' );
wp_clear_scheduled_hook( 'siteassure_form_provider_retry' );
wp_clear_scheduled_hook( 'siteassure_cron_heartbeat' );
wp_clear_scheduled_hook( 'siteassure_run_form_assurance' );
wp_unschedule_hook( 'siteassure_retry_form_presence' );
wp_clear_scheduled_hook( 'siteassure_upgrade_form_presence' );
wp_clear_scheduled_hook( 'siteassure_form_provider_policy_upgrade' );
wp_clear_scheduled_hook( 'siteassure_upgrade_elementor_discovery' );
delete_option( 'siteassure_elementor_document_identity_v1' );
wp_clear_scheduled_hook( 'siteassure_post_update_assurance' );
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
wp_clear_scheduled_hook( 'siteassure_onboarding_initial_scan' );

wp_unschedule_hook( 'siteassure_discover_edited_form_page' );
wp_unschedule_hook( 'siteassure_fatal_confirmation' );
wp_clear_scheduled_hook( 'siteassure_fatal_report' );
wp_unschedule_hook( 'siteassure_fatal_impact_confirmation' );
wp_clear_scheduled_hook( 'siteassure_fatal_impact_report' );
