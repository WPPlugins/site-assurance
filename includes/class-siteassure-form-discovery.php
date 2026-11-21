<?php
/** Background discovery notices for newly confirmed public form placements. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class SiteAssure_Form_Discovery {
	const BASELINE_VERSION = 3;
	const OPTION_STATE = 'siteassure_form_discovery_alert_state_v1';
	const OPTION_LOCK = 'siteassure_form_discovery_alert_lock';
	const USER_SEEN = 'siteassure_form_discovery_seen_v1';
	private $auditor;
	private $notifier;
	private $cloud;
	private $inventory = array();

	public function __construct( SiteAssure_Form_Auditor $auditor, SiteAssure_Notifier $notifier, SiteAssure_Cloud $cloud ) {
		$this->auditor = $auditor;
		$this->notifier = $notifier;
		$this->cloud = $cloud;
	}

	public function register() {
		add_filter( 'cron_schedules', array( $this, 'cron_schedules' ) );
		add_action( 'wp_loaded', array( $this, 'ensure_schedule' ), 30 );
		add_action( 'siteassure_form_discovery_sweep', array( $this, 'run_sweep' ) );
		add_action( 'siteassure_form_discovery_baseline', array( $this, 'run_sweep' ) );
		add_action( 'siteassure_form_discovery_notify', array( $this, 'flush_notifications' ) );
		add_action( 'siteassure_form_discovery_capture_retry', array( $this, 'capture_latest' ) );
		add_action( 'siteassure_form_location_discovery_completed', array( $this, 'capture' ), 20, 2 );
		add_filter( 'siteassure_form_discovery_response', array( $this, 'discovery_response' ) );
		add_action( 'wp_ajax_siteassure_acknowledge_form_discovery', array( $this, 'acknowledge' ) );
	}

	public function cron_schedules( $schedules ) {
		$schedules['siteassure_six_hours'] = array( 'interval' => 6 * HOUR_IN_SECONDS, 'display' => __( 'Every six hours', 'site-assurance' ) );
		return $schedules;
	}

	private function state() {
		$state = get_option( self::OPTION_STATE, array() );
		$state = wp_parse_args( is_array( $state ) ? $state : array(), array( 'baseline_version' => 0, 'baseline_requested_at' => 0, 'initialized' => false, 'seen' => array(), 'outbox' => array(), 'notice' => array(), 'known_forms' => array(), 'pages' => array(), 'baseline_completed_at' => 0, 'history' => array() ) );
		if ( self::BASELINE_VERSION !== (int) $state['baseline_version'] ) {
			// Earlier builds could initialize from a partial or empty cache. Keep
			// their history, but silently rebaseline before trusting more notices.
			$state['baseline_version'] = self::BASELINE_VERSION;
			$state['baseline_requested_at'] = 0;
			$state['initialized'] = false;
			$state['baseline_completed_at'] = 0;
			$state['outbox'] = array();
			$state['notice'] = array();
		}
		return $state;
	}

	private function lock() {
		$old = absint( get_option( self::OPTION_LOCK, 0 ) );
		if ( $old && $old < time() - 2 * MINUTE_IN_SECONDS ) delete_option( self::OPTION_LOCK );
		return add_option( self::OPTION_LOCK, time(), '', false );
	}

	public function ensure_schedule() {
		if ( ! SiteAssure_Utils::is_onboarding_complete() ) return;
		if ( ! wp_next_scheduled( 'siteassure_form_discovery_sweep' ) ) wp_schedule_event( time() + 6 * HOUR_IN_SECONDS, 'siteassure_six_hours', 'siteassure_form_discovery_sweep' );
		$state = $this->state();
		if ( ! $state['initialized'] ) {
			$this->capture_latest();
			if ( $this->lock() ) {
				try {
					$state = $this->state();
					if ( ! $state['initialized'] && ! $state['baseline_requested_at'] ) {
						$this->schedule_baseline();
						$state['baseline_requested_at'] = time();
					}
					update_option( self::OPTION_STATE, $state, false );
				} finally { delete_option( self::OPTION_LOCK ); }
			}
		}
		if ( $state['outbox'] ) $this->schedule_delivery();
	}

	/** Identity repairs must not announce existing copied forms as new discoveries. */
	public function rebaseline_after_identity_upgrade() {
		$state = $this->state();
		$state['initialized'] = false;
		$state['baseline_requested_at'] = 0;
		$state['baseline_completed_at'] = 0;
		$state['outbox'] = array();
		$state['notice'] = array();
		$state['required_generation'] = SiteAssure_Form_Auditor::FRONTEND_FORM_EXTRACTOR_VERSION . ':' . SiteAssure_Form_Auditor::FRONTEND_FORM_DISCOVERY_VERSION;
		update_option( self::OPTION_STATE, $state, false );
	}

	private function schedule_baseline() {
		if ( ! wp_next_scheduled( 'siteassure_form_discovery_baseline' ) ) wp_schedule_single_event( time() + 30, 'siteassure_form_discovery_baseline' );
	}

	/** A cached map alone is not proof that a discovery scan finished. */
	private function scan_completed( $discovery ) {
		return ( ! empty( $discovery['complete'] ) || 'complete' === ( $discovery['status'] ?? '' ) )
			&& ! empty( $discovery['observations'] )
			&& ! empty( $discovery['started_at'] ) && ! empty( $discovery['completed_at'] )
			&& ! empty( $discovery['placements_hash'] )
			&& isset( $discovery['total'] )
			&& absint( $discovery['offset'] ?? $discovery['processed'] ?? 0 ) >= absint( $discovery['total'] );
	}

	public function run_sweep() {
		if ( ! SiteAssure_Utils::is_onboarding_complete() ) return;
		$this->auditor->start_background_form_discovery();
	}

	/** Use provider identities and verified frontend locations, including untracked forms. */
	private function placements( $map ) {
		$names = array();
		$this->inventory = array();
		foreach ( $this->auditor->get_provider_groups() as $group ) {
			if ( empty( $group['available'] ) ) continue;
			foreach ( (array) $group['forms'] as $form ) {
				if ( ! empty( $form['lifecycle_status'] ) && in_array( $form['lifecycle_status'], array( 'deleted', 'unpublished' ), true ) ) continue;
				$identity = $group['id'] . ':' . strtolower( (string) $form['id'] );
				$shared = false;
				foreach ( (array) ( $form['placements'] ?? array() ) as $placement ) if ( ! empty( $placement['is_template'] ) ) $shared = true;
				$names[ $identity ] = array( 'name' => (string) $form['title'], 'provider_name' => (string) $group['name'], 'shared' => $shared );
				$this->inventory[ $identity ] = true;
			}
		}
		$result = array();
		foreach ( (array) $map as $provider => $forms ) {
			foreach ( (array) $forms as $id => $locations ) {
				$form_key = sanitize_key( $provider ) . ':' . strtolower( (string) $id );
				if ( ! isset( $names[ $form_key ] ) ) continue;
				foreach ( (array) $locations as $location ) {
					$url = SiteAssure_Utils::sanitize_form_monitor_url( $location['url'] ?? '' );
					if ( ! $url || ! empty( $location['is_template'] ) || ! SiteAssure_Utils::same_site_url( $url, home_url( '/' ) ) ) continue;
					$page_id = absint( $location['id'] ?? 0 );
					$post = $page_id ? get_post( $page_id ) : null;
					if ( $page_id && ( ! $post || 'publish' !== $post->post_status || ! empty( $post->post_password ) ) ) continue;
					$key = hash( 'sha256', $form_key . '|' . ( $page_id ? 'post:' . $page_id : untrailingslashit( $url ) ) );
					$result[ $key ] = array( 'placement_key' => $key, 'provider' => sanitize_key( $provider ), 'provider_name' => wp_html_excerpt( sanitize_text_field( $names[ $form_key ]['provider_name'] ), 40 ),
						'form_id' => substr( sanitize_text_field( (string) $id ), 0, 100 ), 'form_name' => wp_html_excerpt( sanitize_text_field( $names[ $form_key ]['name'] ), 120 ),
						'_shared' => $names[ $form_key ]['shared'], 'page_id' => $page_id, 'page_title' => wp_html_excerpt( sanitize_text_field( $location['title'] ?? '' ), 120 ), 'page_url' => $url );
				}
			}
		}
		return $result;
	}

	/** Stable public URL identity used only for successful discovery observations. */
	public static function page_key( $url ) {
		$url = preg_replace( '/#.*$/', '', (string) $url );
		return hash( 'sha256', untrailingslashit( remove_query_arg( '_siteassure_form_discovery', $url ) ) );
	}

	public function capture_latest() {
		$this->capture( $this->auditor->get_detected_form_placements(), $this->auditor->get_form_location_discovery_status() );
	}

	/** Remember both identities so resolving a post ID or changing its URL is quiet. */
	private function placement_keys( $placement ) {
		$form_key = $placement['provider'] . ':' . strtolower( $placement['form_id'] );
		$keys = array( hash( 'sha256', $form_key . '|' . untrailingslashit( $placement['page_url'] ) ) );
		if ( $placement['page_id'] ) $keys[] = hash( 'sha256', $form_key . '|post:' . $placement['page_id'] );
		return $keys;
	}

	public function capture( $map, $discovery = array() ) {
		if ( ! SiteAssure_Utils::is_onboarding_complete() ) return;
		if ( ! $this->scan_completed( $discovery ) ) return;
		// A concurrent batch can complete after this request cached an older map.
		if ( ! hash_equals( $discovery['placements_hash'], hash( 'sha256', wp_json_encode( $map ) ) ) ) return;
		if ( ! $this->lock() ) {
			if ( ! wp_next_scheduled( 'siteassure_form_discovery_capture_retry' ) ) wp_schedule_single_event( time() + 30, 'siteassure_form_discovery_capture_retry' );
			return;
		}
		try {
			$state = $this->state();
			if ( ! empty( $state['required_generation'] ) ) {
				foreach ( (array) $discovery['observations'] as $observation ) {
					if ( ( $observation['generation'] ?? '' ) !== $state['required_generation'] ) return;
				}
				unset( $state['required_generation'] );
			}
			$placements = $this->placements( $map );
			$baseline = ! $state['initialized'];
			$observations = (array) ( $discovery['observations'] ?? array() );
			$quiet = 0;
			$announced_forms = array();
			if ( $baseline ) foreach ( $this->inventory as $identity => $unused ) $state['known_forms'][ $identity ] = true;
			$new = array();
			$current_keys = array();
			$now = time();
			foreach ( $placements as $key => $placement ) {
				$aliases = $this->placement_keys( $placement );
				if ( ! array_intersect_key( array_fill_keys( $aliases, true ), (array) $state['seen'] ) ) {
					$form_key = $placement['provider'] . ':' . strtolower( $placement['form_id'] );
					$page_key = self::page_key( $placement['page_url'] );
					$current = $observations[ $page_key ] ?? array();
					$previous = $state['pages'][ $page_key ] ?? array();
					$verified = in_array( $form_key, (array) ( $current['forms'] ?? array() ), true );
					$new_form = ! isset( $state['known_forms'][ $form_key ] );
					$post = ! empty( $placement['page_id'] ) ? get_post( $placement['page_id'] ) : null;
					$published_at = $post && ! empty( $post->post_date_gmt ) ? strtotime( $post->post_date_gmt . ' UTC' ) : 0;
					$new_page = $state['baseline_completed_at'] && $published_at > $state['baseline_completed_at'];
					$page_changed = ! empty( $previous['modified'] ) && ! empty( $current['modified'] ) && (float) $current['modified'] > (float) $previous['modified'];
					$new_location = $new_page || ( $page_changed && ! empty( $previous ) && isset( $previous['forms'] ) && ! in_array( $form_key, (array) $previous['forms'], true )
						&& ( $previous['generation'] ?? '' ) === ( $current['generation'] ?? '' )
						&& absint( $previous['checked_at'] ?? 0 ) >= absint( $state['baseline_completed_at'] ) );
					if ( ! $baseline && $verified && ( $new_form || ( $new_location && empty( $placement['_shared'] ) ) ) && empty( $announced_forms[ $form_key ] ) ) {
						$placement['discovery_kind'] = $new_form ? 'new_form' : 'additional_location';
						$placement['discovery_reason'] = $new_form ? 'new_provider_form' : ( $new_page ? 'new_published_page' : 'page_content_changed' );
						unset( $placement['_shared'] );
						$new[ $key ] = $placement;
						if ( $new_form ) $announced_forms[ $form_key ] = true;
					} else { ++$quiet; }
				}
				$state['known_forms'][ $placement['provider'] . ':' . strtolower( $placement['form_id'] ) ] = true;
				foreach ( $aliases as $alias ) {
					$state['seen'][ $alias ] = $now;
					$current_keys[ $alias ] = $now;
				}
			}
			if ( count( $state['seen'] ) > 10000 ) {
				$history = array_diff_key( $state['seen'], $current_keys ); asort( $history );
				$keep = max( 0, 10000 - count( $current_keys ) );
				$state['seen'] = $current_keys + ( $keep ? array_slice( $history, -$keep, null, true ) : array() );
			}
			// Incremental edits and scans with failed URLs cannot establish the
			// initial inventory: old placements may still be missing from them.
			if ( empty( $discovery['incremental'] ) && empty( $discovery['failures'] ) ) {
				$state['initialized'] = true;
				if ( ! $state['baseline_completed_at'] ) $state['baseline_completed_at'] = absint( $discovery['started_at'] );
			}
			foreach ( $observations as $page_key => $observation ) $state['pages'][ $page_key ] = $observation;
			if ( count( $state['pages'] ) > 2000 ) {
				uasort( $state['pages'], static function ( $a, $b ) { return ( $b['checked_at'] ?? 0 ) <=> ( $a['checked_at'] ?? 0 ); } );
				$state['pages'] = array_slice( $state['pages'], 0, 2000, true );
			}
			$state['history'][] = array( 'completed_at' => absint( $discovery['completed_at'] ), 'baseline' => $baseline, 'failures' => absint( $discovery['failures'] ?? 0 ),
				'placements' => count( $placements ), 'notified' => count( $new ), 'quiet_rediscoveries' => $quiet, 'verified_pages' => count( $observations ) );
			$state['history'] = array_slice( $state['history'], -20 );
			if ( ! $baseline && $new ) {
				$keys = array_keys( $new ); sort( $keys );
				$id = hash( 'sha256', implode( '|', $keys ) );
				$report = array( 'event_id' => $id, 'plugin_version' => SITEASSURE_VERSION, 'detected_at' => gmdate( 'Y-m-d\TH:i:s\Z', $now ),
					'review_url' => admin_url( 'admin.php?page=site-assurance-forms' ), 'total_placements' => count( $new ), 'placements' => array_slice( array_values( $new ), 0, 100 ) );
				$state['notice'] = $report;
				$state['last_report'] = $report;
				$settings = SiteAssure_Utils::get_settings();
				if ( ! empty( $settings['email_alerts'] ) ) {
					$state['outbox'][ $id ] = array( 'report' => $report, 'owner' => $this->cloud->is_reporting_active() ? 'cloud' : 'local', 'created_at' => $now, 'next_attempt' => $now, 'attempts' => 0 );
					$state['outbox'] = array_slice( $state['outbox'], -50, null, true );
				}
			}
			// Baseline, popup and delivery queue commit together; a replay cannot lose an alert.
			update_option( self::OPTION_STATE, $state, false );
			if ( ! $state['initialized'] && ! empty( $discovery['incremental'] ) ) $this->schedule_baseline();
			if ( $state['outbox'] ) $this->schedule_delivery();
		} finally { delete_option( self::OPTION_LOCK ); }
	}

	private function schedule_delivery( $delay = 10 ) {
		if ( ! wp_next_scheduled( 'siteassure_form_discovery_notify' ) ) wp_schedule_single_event( time() + max( 5, absint( $delay ) ), 'siteassure_form_discovery_notify' );
	}

	public function flush_notifications() {
		if ( ! $this->lock() ) { $this->schedule_delivery( 60 ); return; }
		try {
			$state = $this->state();
			$now = time();
			foreach ( $state['outbox'] as $id => $item ) {
				if ( $item['created_at'] < $now - 7 * DAY_IN_SECONDS || empty( SiteAssure_Utils::get_settings()['email_alerts'] ) ) { unset( $state['outbox'][ $id ] ); continue; }
				if ( $item['next_attempt'] > $now ) continue;
				$sent = 'cloud' === $item['owner'] ? $this->cloud->report_form_discovery( $item['report'] ) : $this->notifier->send_form_discovery_alert( $item['report'] );
				if ( ! is_wp_error( $sent ) && $sent ) unset( $state['outbox'][ $id ] );
				else {
					$state['outbox'][ $id ]['attempts']++;
					$state['outbox'][ $id ]['next_attempt'] = $now + min( 6 * HOUR_IN_SECONDS, 120 * ( 2 ** min( 8, $state['outbox'][ $id ]['attempts'] ) ) );
				}
				break; // Keep each WordPress cron callback bounded to one report.
			}
			update_option( self::OPTION_STATE, $state, false );
			if ( $state['outbox'] ) $this->schedule_delivery( max( 10, min( array_column( $state['outbox'], 'next_attempt' ) ) - $now ) );
		} finally { delete_option( self::OPTION_LOCK ); }
	}

	public function notice() {
		$notice = $this->state()['notice'];
		if ( ! $notice || ! get_current_user_id() || get_user_meta( get_current_user_id(), self::USER_SEEN, true ) === $notice['event_id'] ) return array();
		return array( 'id' => $notice['event_id'], 'count' => $notice['total_placements'] );
	}

	public function discovery_response( $response ) {
		$response['discovery_notice'] = $this->notice();
		return $response;
	}

	public function acknowledge() {
		check_ajax_referer( 'siteassure_admin', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( array( 'message' => __( 'You are not allowed to review form discovery.', 'site-assurance' ) ), 403 );
		$id = isset( $_POST['notice_id'] ) && is_scalar( $_POST['notice_id'] ) ? sanitize_text_field( wp_unslash( $_POST['notice_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $id ) ) wp_send_json_error( array( 'message' => __( 'Invalid discovery notice.', 'site-assurance' ) ), 400 );
		update_user_meta( get_current_user_id(), self::USER_SEEN, $id );
		wp_send_json_success( array( 'acknowledged' => true ) );
	}
}
