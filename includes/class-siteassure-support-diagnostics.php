<?php
/** Read-only, bounded support export. Never exports provider settings wholesale. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class SiteAssure_Support_Diagnostics {
	private $logger;
	private $cloud;
	private $errors = array();

	public function __construct( $logger, $cloud ) { $this->logger = $logger; $this->cloud = $cloud; }
	private static function text( $value ) { return SiteAssure_Utils::sanitize_monitoring_diagnostic( $value ); }
	private static function url( $value ) {
		$parts = wp_parse_url( is_scalar( $value ) ? (string) $value : '' );
		if ( empty( $parts['host'] ) || ! in_array( $parts['scheme'] ?? '', array( 'http', 'https' ), true ) ) return '';
		return $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . absint( $parts['port'] ) : '' ) . ( $parts['path'] ?? '/' );
	}
	private static function pick( $source, $keys ) {
		$result = array();
		foreach ( $keys as $key ) if ( isset( $source[ $key ] ) && ( is_scalar( $source[ $key ] ) || null === $source[ $key ] ) ) {
			$is_id = in_array( $key, array( 'id', 'event_id', 'site_id', 'form_id', 'cloud_test_run_id' ), true )
				&& is_string( $source[ $key ] ) && preg_match( '/^[A-Za-z0-9_.:-]{1,100}$/', $source[ $key ] );
			$result[ $key ] = $is_id ? $source[ $key ] : ( is_string( $source[ $key ] ) ? self::text( $source[ $key ] ) : $source[ $key ] );
		}
		return $result;
	}
	private function section( $name, $read ) {
		try { return $read(); } catch ( Throwable $exception ) { $this->errors[ $name ] = 'section_unavailable'; return array(); }
	}

	/** All reads are local. No scan, discovery, provider submission or cloud sync runs. */
	public function build() {
		$settings = (array) get_option( 'siteassure_settings', array() );
		$result = array(
			'schema_version' => 1, 'generated_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'privacy' => array( 'submitted_values' => 'excluded', 'entries' => 'excluded', 'mail_content_and_recipients' => 'excluded', 'credentials' => 'excluded', 'webhook_endpoints' => 'excluded', 'url_queries' => 'excluded' ),
			'site' => array( 'url' => self::url( home_url( '/' ) ), 'plugin_version' => SITEASSURE_VERSION, 'wordpress_version' => get_bloginfo( 'version' ), 'php_version' => PHP_VERSION, 'timezone' => get_option( 'timezone_string', 'UTC' ) ),
			'limits' => array( 'forms' => 200, 'plugins' => 250, 'placements' => 500, 'scans' => 5, 'checks_per_scan' => 100, 'discovery_history' => 20 ),
			'monitoring' => self::pick( $settings, array( 'onboarding_completed', 'onboarding_rerun_active', 'email_alerts', 'recovery_emails' ) ),
		);
		$result['critical_pages'] = array();
		foreach ( array_slice( (array) ( $settings['critical_pages'] ?? array() ), 0, 20 ) as $page ) $result['critical_pages'][] = self::pick( $page, array( 'post_id', 'label', 'enabled' ) ) + array( 'url' => self::url( $page['url'] ?? '' ) );
		$result['plugins'] = $this->section( 'plugins', function () {
			if ( ! function_exists( 'get_plugins' ) ) require_once ABSPATH . 'wp-admin/includes/plugin.php';
			$active = array_merge( (array) get_option( 'active_plugins', array() ), array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
			$plugins = array();
			foreach ( array_slice( get_plugins(), 0, 250, true ) as $file => $plugin ) $plugins[] = array( 'file' => sanitize_text_field( $file ), 'name' => self::text( $plugin['Name'] ?? '' ), 'version' => self::text( $plugin['Version'] ?? '' ), 'active' => in_array( $file, $active, true ) );
			return $plugins;
		} );
		$result['mail'] = $this->section( 'mail', static function() { return class_exists( 'SiteAssure_Mail_Assurance' ) ? SiteAssure_Mail_Assurance::evidence( (array) get_option( 'siteassure_mail_runtime', array() ) ) : array(); } );
		$result['php_errors'] = $this->section( 'php_errors', function() {
			if ( ! class_exists( 'SiteAssure_Fatal_Impact' ) ) { return array(); }
			return array( 'policy' => 'impact-v2', 'groups' => array_values( SiteAssure_Fatal_Impact::groups() ),
				'events' => $this->cloud->fatal_event_evidence( $this->logger->get_events_by_type( 'fatal_error', 100 ) ) );
		} );
		$result['forms'] = $this->section( 'forms', function () use ( $settings ) { return $this->forms( $settings ); } );
		$result['discovery'] = $this->section( 'discovery', function () { return $this->discovery(); } );
		$result['scans'] = $this->section( 'scans', function () {
			$scans = array();
			foreach ( $this->logger->get_recent_scans( 5 ) as $scan ) {
				$row = self::pick( $scan, array( 'id', 'source', 'started_at', 'completed_at', 'created_at', 'duration_ms', 'score', 'status' ) );
				$row['check_count'] = count( (array) ( $scan['checks'] ?? array() ) );
				$row['checks_truncated'] = $row['check_count'] > 100;
				$row['checks'] = array();
				foreach ( array_slice( (array) ( $scan['checks'] ?? array() ), 0, 100 ) as $check ) {
					$item = self::pick( $check, array( 'id', 'category', 'status', 'label', 'message' ) );
					$details = (array) ( $check['details'] ?? array() );
					$item['details'] = self::pick( $details, array( 'scope', 'tracked_form_count', 'failure_kind', 'error_code' ) );
					if ( isset( $details['url'] ) ) $item['details']['url'] = self::url( $details['url'] );
					foreach ( array( 'forms', 'challenge', 'integrations' ) as $key ) {
						$item['details'][ $key ] = array();
						foreach ( array_slice( (array) ( $details[ $key ] ?? array() ), 0, 50 ) as $detail ) {
							if ( ! is_array( $detail ) ) continue;
								$safe = self::pick( $detail, array( 'id', 'key', 'name', 'title', 'provider', 'status', 'scope', 'configured', 'label', 'message', 'error_code', 'failure_kind', 'http_status', 'retry_at', 'retry_exhausted', 'cloud_observed_at' ) );
							if ( isset( $detail['url'] ) ) $safe['url'] = self::url( $detail['url'] );
							$item['details'][ $key ][] = $safe;
						}
					}
					$row['checks'][] = $item;
				}
				$scans[] = $row;
			}
			return $scans;
		} );
		$result['schedule'] = array( 'wp_cron_disabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON, 'next_events' => array() );
		foreach ( array( 'siteassure_scheduled_scan', 'siteassure_onboarding_initial_scan', 'siteassure_form_discovery_sweep', 'siteassure_form_discovery_baseline', 'siteassure_form_discovery_notify', 'siteassure_discover_form_placements_batch', 'siteassure_cloud_heartbeat', 'siteassure_cloud_flush_outbox' ) as $hook ) $result['schedule']['next_events'][ $hook ] = wp_next_scheduled( $hook ) ?: null;
		$result['cloud'] = $this->section( 'cloud', function () {
			$connection = $this->cloud->get_connection();
			$runtime = $this->cloud->get_runtime();
			return array( 'connection' => self::pick( $connection, array( 'site_id', 'status', 'access_status', 'connected_at' ) ),
				'runtime' => self::pick( $runtime, array( 'last_heartbeat_at', 'last_success_at', 'last_error_at', 'last_error_code', 'last_error', 'last_scan_report_at', 'last_form_monitors_at', 'last_remote_monitors_at', 'last_capabilities_at', 'last_commands_at' ) ),
				'outbox_count' => count( (array) get_option( SiteAssure_Cloud::OPTION_OUTBOX, array() ) ) );
		} );
		$result['section_errors'] = $this->errors;
		return $result;
	}

	private function forms( $settings ) {
		$baseline = (array) get_option( 'siteassure_form_baseline', array() );
		$runtime = (array) get_option( 'siteassure_form_runtime', array() );
		$map = (array) get_option( 'siteassure_form_frontend_placements_v5', array() );
		$native = array(); $native_meta = array();
		if ( is_callable( array( 'WPCF7_ContactForm', 'find' ) ) ) foreach ( (array) WPCF7_ContactForm::find( array( 'posts_per_page' => 200 ) ) as $form ) {
			if ( ! is_object( $form ) || ! method_exists( $form, 'id' ) ) continue;
			$fields = array();
			if ( method_exists( $form, 'scan_form_tags' ) ) foreach ( array_slice( (array) $form->scan_form_tags(), 0, 100 ) as $tag ) $fields[] = array( 'type' => sanitize_key( $tag->basetype ?? $tag->type ?? '' ), 'required' => method_exists( $tag, 'is_required' ) && $tag->is_required() );
			$native_meta[ 'cf7:' . absint( $form->id() ) ] = array( 'name' => method_exists( $form, 'title' ) ? self::text( $form->title() ) : '', 'fields' => $fields );
		}

		if ( is_callable( array( 'GFAPI', 'get_forms' ) ) ) foreach ( (array) GFAPI::get_forms() as $form ) if ( is_array( $form ) && ! empty( $form['id'] ) ) $native[ 'gravityforms:' . absint( $form['id'] ) ] = $form;
		if ( function_exists( 'Ninja_Forms' ) ) foreach ( array_slice( (array) Ninja_Forms()->form()->get_forms(), 0, 200 ) as $listed ) {
			$id = absint( $listed->get_id() );
			if ( ! $id ) continue;
			$form = Ninja_Forms()->form( $id ); $model = $form->get(); $fields = array();
			foreach ( array_slice( (array) $form->get_fields(), 0, 100 ) as $field ) $fields[] = array( 'id' => absint( $field->get_id() ), 'type' => sanitize_key( $field->get_setting( 'type' ) ), 'required' => (bool) $field->get_setting( 'required' ) );
			$limit = $model->get_setting( 'sub_limit_number' );
			$native_meta[ 'ninjaforms:' . $id ] = array( 'name' => self::text( $model->get_setting( 'title' ) ), 'fields' => $fields,
				'configuration' => array( 'login_required' => filter_var( $model->get_setting( 'logged_in' ), FILTER_VALIDATE_BOOLEAN ), 'submission_limit' => is_numeric( $limit ) && (float) $limit > 0 ? (float) $limit : null ) );
		}
		$selected = array();
		foreach ( (array) ( $settings['tracked_forms'] ?? array() ) as $key ) if ( is_string( $key ) && preg_match( '/^(cf7|wpforms|gravityforms|formidable|elementor|divi|ninjaforms):[A-Za-z0-9_-]{1,100}$/D', $key ) ) $selected[ $key ] = true;
		if ( ! $selected ) foreach ( (array) ( $settings['tracked_cf7_forms'] ?? array() ) as $id ) if ( absint( $id ) ) $selected[ 'cf7:' . absint( $id ) ] = true;
		$keys = array_unique( array_merge( array_keys( $selected ), array_keys( $baseline ), array_keys( $runtime ), array_keys( $native ), array_keys( $native_meta ) ) );
		foreach ( $map as $provider => $forms ) foreach ( (array) $forms as $id => $unused ) $keys[] = sanitize_key( $provider ) . ':' . strtolower( (string) $id );
		$result = array();
		$placement_budget = 500;
		foreach ( array_slice( array_unique( $keys ), 0, 200 ) as $key ) {
			if ( ! is_string( $key ) || ! preg_match( '/^(cf7|wpforms|gravityforms|formidable|elementor|divi|ninjaforms):([A-Za-z0-9_-]{1,100})$/', $key, $parts ) ) continue;
			$row = array( 'key' => $key, 'provider' => $parts[1], 'form_id' => $parts[2], 'tracked' => isset( $selected[ $key ] ),
				'name' => self::text( $native[ $key ]['title'] ?? $native_meta[ $key ]['name'] ?? $baseline[ $key ]['title'] ?? '' ), 'placements' => array() );
			foreach ( array_slice( (array) ( $map[ $parts[1] ][ $parts[2] ] ?? array() ), 0, min( 50, $placement_budget ) ) as $placement ) { $row['placements'][] = array( 'page_id' => absint( $placement['id'] ?? 0 ), 'url' => self::url( $placement['url'] ?? '' ), 'template' => ! empty( $placement['is_template'] ) ); --$placement_budget; }
			if ( ! empty( $settings['form_monitor_urls'][ $key ] ) ) $row['monitor_url'] = self::url( $settings['form_monitor_urls'][ $key ] );
			$row['runtime'] = self::pick( (array) ( $runtime[ $key ] ?? array() ), array( 'last_validation_check_at', 'validation_status', 'validation_message', 'validation_diagnostic_source', 'last_notification_check_at', 'notification_status', 'notification_message', 'notification_count', 'presence_status', 'presence_error_code', 'presence_error_message', 'presence_checked_at', 'challenge_status', 'challenge_message', 'challenge_frontend_status', 'challenge_frontend_message', 'cloud_test_run_id', 'cloud_test_status', 'cloud_submission_status', 'cloud_mail_handoff_status', 'cloud_inbound_email_status' ) );
			$trace = (array) ( $runtime[ $key ]['validation_diagnostics'] ?? array() );
			$row['local_validation'] = self::pick( $trace, array( 'form_id', 'api', 'completed', 'spam', 'spam_source', 'spam_reason', 'field_validation_passed' ) );
			$row['local_validation']['exemptions'] = self::pick( (array) ( $trace['exemptions'] ?? array() ), array( 'enableHoneypot', 'enableSubmitSpeedCheck', 'maspik' ) );
			$row['local_validation']['validation_errors'] = array();
			foreach ( array_slice( (array) ( $trace['validation_errors'] ?? array() ), 0, 20 ) as $error ) $row['local_validation']['validation_errors'][] = self::pick( (array) $error, array( 'field_id', 'message' ) );
			$row['native_configuration_available'] = isset( $native[ $key ] ) || isset( $native_meta[ $key ] );
			if ( isset( $native_meta[ $key ] ) ) $row['configuration'] = array_merge( $native_meta[ $key ]['configuration'] ?? array(), array( 'fields' => $native_meta[ $key ]['fields'] ) );
			if ( isset( $native[ $key ] ) ) {
				$form = $native[ $key ]; $row['configuration'] = self::pick( $form, array( 'is_active', 'enableHoneypot', 'enableSubmitSpeedCheck', 'honeypotAction' ) );
				$row['configuration']['fields'] = array();
				foreach ( array_slice( (array) ( $form['fields'] ?? array() ), 0, 100 ) as $field ) {
					$input_type = SiteAssure_Gravity_Forms_Safety::field_input_type( $field ); $field = (array) $field;
					$row['configuration']['fields'][] = array( 'id' => absint( $field['id'] ?? 0 ), 'type' => $input_type, 'native_type' => sanitize_key( $field['type'] ?? '' ), 'date_type' => sanitize_key( $field['dateType'] ?? '' ), 'input_count' => count( (array) ( $field['inputs'] ?? array() ) ), 'required' => ! empty( $field['isRequired'] ) );
				}
				$row['configuration']['notifications_enabled'] = count( array_filter( (array) ( $form['notifications'] ?? array() ), static function ( $n ) { return ! isset( $n['isActive'] ) || ! empty( $n['isActive'] ); } ) );
				$inventory = SiteAssure_Gravity_Forms_Safety::feed_inventory( $parts[2] );
				$policy = SiteAssure_Gravity_Forms_Safety::feed_policy( $parts[2], $inventory );
				$row['feed_safety'] = array( 'supported' => $policy['supported'], 'reason' => self::text( $policy['reason'] ), 'lookup_status' => $inventory['status'], 'lookup_code' => $inventory['code'] );
				$row['feeds'] = array();
				foreach ( array_slice( $inventory['feeds'], 0, 50 ) as $feed ) if ( is_array( $feed ) ) $row['feeds'][] = array( 'id' => absint( $feed['id'] ?? 0 ), 'addon' => sanitize_key( $feed['addon_slug'] ?? '' ), 'active' => ! empty( $feed['is_active'] ), 'test_policy' => 'gravityformswebhooks' === ( $feed['addon_slug'] ?? '' ) ? 'suppressed' : 'restricted' );
			}
			$result[] = $row;
		}
		return $result;
	}

	private function discovery() {
		$scan = (array) get_option( 'siteassure_form_frontend_discovery_state_v5', array() );
		$state = (array) get_option( SiteAssure_Form_Discovery::OPTION_STATE, array() );
		$result = array( 'scan' => self::pick( $scan, array( 'mode', 'total', 'offset', 'found', 'failures', 'complete', 'incremental', 'started_at', 'completed_at', 'last_error' ) ),
			'baseline' => self::pick( $state, array( 'baseline_version', 'initialized', 'baseline_requested_at', 'baseline_completed_at' ) ),
			'seen_location_alias_count' => count( (array) ( $state['seen'] ?? array() ) ), 'known_form_count' => count( (array) ( $state['known_forms'] ?? array() ) ), 'verified_page_count' => count( (array) ( $state['pages'] ?? array() ) ),
			'history' => array(), 'last_report' => array(), 'outbox' => array() );
		$targets = $scan['targets'] ?? $scan['completed_url_checks'] ?? null;
		$limit = SiteAssure_Form_Auditor::FRONTEND_FORM_DIAGNOSTIC_URL_LIMIT;
		$result['url_checks_available'] = is_array( $targets );
		$result['url_checks_truncated'] = max( count( (array) $targets ), absint( $scan['total'] ?? 0 ) ) > $limit;
		$result['url_checks'] = array();
		foreach ( array_slice( (array) $targets, 0, $limit ) as $index => $target ) {
			$check = $target['url_check'] ?? array();
			$default_status = $index < absint( $scan['offset'] ?? 0 ) ? 'processed_before_diagnostics' : 'queued';
			$row = array(
				'page_id' => absint( $target['id'] ?? 0 ),
				'requested_url' => self::url( $target['url'] ?? '' ),
				'source' => sanitize_key( $target['reason'] ?? '' ),
				'status' => sanitize_key( $check['status'] ?? $default_status ),
			) + self::pick( $check, array( 'checked_at', 'http_status', 'error_code', 'error_message' ) );
			if ( ! empty( $check['final_url'] ) ) {
				$row['final_url'] = self::url( $check['final_url'] );
			}
			if ( isset( $check['forms'] ) ) {
				$row['forms'] = array_values( array_filter( array_slice( (array) $check['forms'], 0, 100 ), static function ( $key ) {
					return is_string( $key ) && preg_match( '/^[a-z0-9_-]+:[a-z0-9_-]{1,100}$/D', $key );
				} ) );
			}
			foreach ( array_slice( (array) ( $check['redirects'] ?? array() ), 0, 3 ) as $redirect ) {
				$row['redirects'][] = array( 'url' => self::url( $redirect['url'] ?? '' ), 'status' => absint( $redirect['status'] ?? 0 ) );
			}
			$result['url_checks'][] = $row;
		}
		foreach ( array_slice( (array) ( $state['history'] ?? array() ), -20 ) as $h ) $result['history'][] = self::pick( $h, array( 'completed_at', 'baseline', 'failures', 'placements', 'notified', 'quiet_rediscoveries', 'verified_pages' ) );
		$report = (array) ( $state['last_report'] ?? $state['notice'] ?? array() );
		$result['last_report'] = self::pick( $report, array( 'event_id', 'detected_at', 'total_placements', 'plugin_version' ) );
		$result['last_report']['placements'] = array();
		foreach ( array_slice( (array) ( $report['placements'] ?? array() ), 0, 100 ) as $p ) $result['last_report']['placements'][] = self::pick( $p, array( 'provider', 'form_id', 'form_name', 'page_id', 'discovery_kind', 'discovery_reason' ) ) + array( 'page_url' => self::url( $p['page_url'] ?? '' ) );
		foreach ( array_slice( (array) ( $state['outbox'] ?? array() ), 0, 50 ) as $id => $item ) $result['outbox'][] = array( 'event_id' => preg_match( '/^[a-f0-9]{64}$/', (string) $id ) ? $id : '', 'owner' => sanitize_key( $item['owner'] ?? '' ) ) + self::pick( $item, array( 'created_at', 'next_attempt', 'attempts' ) );
		return $result;
	}
}
