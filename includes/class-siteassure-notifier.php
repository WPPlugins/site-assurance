<?php
/**
 * Local notification service.
 *
 * @package SiteAssure
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SiteAssure_Notifier {

	/**
	 * Cloud connection client.
	 *
	 * @var SiteAssure_Cloud|null
	 */
	private $cloud;

	/**
	 * Attach the cloud client after all monitoring services are constructed.
	 *
	 * @param SiteAssure_Cloud $cloud Cloud connection client.
	 * @return void
	 */
	public function set_cloud( SiteAssure_Cloud $cloud ) {
		$this->cloud = $cloud;
	}

	/**
	 * Register queued-alert delivery.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'wp_loaded', array( $this, 'flush_queued_alerts' ), 95 );
	}


	/**
	 * Local notifications remain disabled until onboarding establishes the
	 * website baseline and the administrator explicitly chooses alert settings.
	 *
	 * @return bool
	 */
	private function notifications_enabled() {
		return SiteAssure_Utils::is_onboarding_complete();
	}

	/**
	 * Determine whether the active cloud connection owns this notification.
	 *
	 * Cloud owns monitoring notifications so the same finding is not sent once
	 * through WordPress and again through the independent service. If cloud
	 * reporting is paused, revoked, or disconnected, the saved local notification
	 * settings resume automatically. Automatic email-delivery backup checks are
	 * coordinated independently by the cloud heartbeat.
	 *
	 * @param string $type   Notification type.
	 * @param string $source Notification source.
	 * @return bool
	 */
	private function cloud_owns_notification( $type, $source = '' ) {
		if ( ! $this->cloud || ! $this->cloud->is_reporting_active() ) {
			return false;
		}

		unset( $source );
		$type = sanitize_key( $type );
		return in_array( $type, array( 'scan', 'immediate', 'recovery', 'weekly_summary' ), true );
	}

	/** Standalone discovery delivery; connected reports are routed by the cloud. */
	public function send_form_discovery_alert( $report ) {
		$settings = SiteAssure_Utils::get_settings();
		$recipient = SiteAssure_Utils::get_notification_email( $settings );
		if ( ! $this->notifications_enabled() || empty( $settings['email_alerts'] ) || ! $recipient || ! $this->local_alert_attempt_allowed( 'form_discovery' ) ) return false;
		$lines = array( __( 'A form or additional public form location was discovered', 'site-assurance' ), home_url( '/' ), '' );
		foreach ( array_slice( (array) $report['placements'], 0, 100 ) as $placement ) {
			$lines[] = 'additional_location' === ( $placement['discovery_kind'] ?? '' ) ? __( 'Additional location for an existing form', 'site-assurance' ) : __( 'Newly discovered form', 'site-assurance' );
			$lines[] = sprintf( __( 'Form: %s', 'site-assurance' ), $placement['form_name'] );
			$lines[] = sprintf( __( 'Provider: %s', 'site-assurance' ), $placement['provider_name'] );
			$lines[] = sprintf( __( 'Page: %s', 'site-assurance' ), $placement['page_title'] );
			$lines[] = $placement['page_url']; $lines[] = '';
		}
		if ( $report['total_placements'] > count( $report['placements'] ) ) $lines[] = __( 'Additional placements are available in the form list.', 'site-assurance' );
		$lines[] = __( 'Review forms:', 'site-assurance' ) . ' ' . $report['review_url'];
		$lines[] = __( 'Review the form before choosing whether to add it to monitoring.', 'site-assurance' );
		return SiteAssure_Utils::send_internal_mail( $recipient, sprintf( __( '[SiteAssure] Form discovery update on %s', 'site-assurance' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ), implode( "\n", $lines ), '', array(), 'form_discovery' );
	}

	/** Show the complete locally calculated score in local notifications. */
	private function display_score( $scan ) {
		$score = max( 0, min( 100, absint( isset( $scan['score'] ) ? $scan['score'] : 0 ) ) );
		return $score;
	}

	/**
	 * Limit SiteAssure email alerts while WordPress mail is known to be failing.
	 *
	 * One normal alert attempt per local calendar day is allowed so a repaired
	 * transport can recover automatically without producing repeated failures.
	 * Queued fatal-error alerts remain queued until mail health recovers.
	 *
	 * @param string $source Alert source.
	 * @return bool
	 */
	private function local_alert_attempt_allowed( $source ) {
		if ( ! SiteAssure_Utils::is_local_mail_unhealthy() ) {
			return true;
		}

		$now          = time();
		$last_attempt = absint( get_option( 'siteassure_last_local_alert_attempt', 0 ) );
		if ( $last_attempt && wp_date( 'Y-m-d', $last_attempt ) === wp_date( 'Y-m-d', $now ) ) {
			update_option( 'siteassure_last_local_alert_suppressed_at', $now, false );
			return false;
		}

		update_option( 'siteassure_last_local_alert_attempt', $now, false );
		update_option( 'siteassure_last_local_alert_source', sanitize_key( $source ), false );
		return true;
	}

	/** One rule for scheduled, forced, post-update and queued local messages. */
	private static function allows_fatal_notice( $check ) {
		if ( 'recent_fatal_errors' !== ( $check['id'] ?? '' ) ) {
			return true;
		}
		if ( 'pass' === ( $check['status'] ?? '' ) ) {
			return ! empty( $check['details']['public_failure_alert_sent'] );
		}
		return 'critical' === ( $check['status'] ?? '' ) && class_exists( 'SiteAssure_Fatal_Impact' )
			&& SiteAssure_Fatal_Impact::has_public_failure( $check['details'] ?? array() );
	}

	/** Remember a successful local handoff without storing another email address. */
	private static function remember_fatal_recipient( $issues, $recipient ) {
		foreach ( $issues as $issue ) {
			if ( 'recent_fatal_errors' === ( $issue['id'] ?? '' ) && 'critical' === ( $issue['status'] ?? '' ) ) {
				update_option( 'siteassure_local_fatal_recipient', wp_hash( strtolower( $recipient ) ), false );
				return;
			}
		}
	}

	/**
	 * Send an email when a scan detects issues.
	 *
	 * Scheduled scans deduplicate unchanged reports. Post-update scans may force
	 * an immediate attempt because the administrator has just changed the site.
	 *
	 * @param array $scan Scan result.
	 * @param bool  $force Whether to bypass the scheduled-scan fingerprint.
	 * @return bool
	 */
	public function maybe_send_scan_alert( $scan, $force = false ) {
		if ( ! $this->notifications_enabled() ) {
			return false;
		}

		$settings  = SiteAssure_Utils::get_settings();
		$recipient = SiteAssure_Utils::get_notification_email( $settings );

		if ( empty( $settings['email_alerts'] ) || empty( $recipient ) ) {
			return false;
		}

		$issues = array_values(
			array_filter(
				isset( $scan['checks'] ) ? (array) $scan['checks'] : array(),
				static function( $check ) {
					$details = isset( $check['details'] ) && is_array( $check['details'] ) ? $check['details'] : array();
					return empty( $details['notification_suppressed'] ) && self::allows_fatal_notice( $check )
						&& isset( $check['status'] )
						&& in_array( $check['status'], array( 'critical', 'warning' ), true );
				}
			)
		);

		if ( ! $issues ) {
			delete_option( 'siteassure_last_alert_fingerprint' );
			return false;
		}

		if ( $this->cloud_owns_notification( 'scan' ) ) {
			delete_option( 'siteassure_last_alert_fingerprint' );
			return false;
		}

		$last_fingerprint = get_option( 'siteassure_last_alert_fingerprint', '' );
		$fingerprint      = SiteAssure_Utils::fingerprint(
			array_map(
				static function( $issue ) {
					return $issue['id'] . ':' . $issue['status'] . ':' . $issue['message'];
				},
				$issues
			)
		);

		if ( ! $force && $last_fingerprint && hash_equals( (string) $last_fingerprint, (string) $fingerprint ) ) {
			return false;
		}

		if ( ! $this->local_alert_attempt_allowed( 'scan_alert' ) ) {
			return false;
		}

		$subject = sprintf(
			/* translators: %s: site name. */
			__( '[SiteAssure] Attention needed on %s', 'site-assurance' ),
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
		);

		$lines   = array();
		$lines[] = sprintf(
			/* translators: %d: assurance score. */
			__( 'Assurance score: %d/100', 'site-assurance' ),
			$this->display_score( $scan )
		);
		$lines[] = '';

		foreach ( $issues as $issue ) {
			$lines[] = sprintf( '[%s] %s', strtoupper( $issue['status'] ), $issue['title'] );
			$lines[] = $issue['message'];
			$lines = array_merge( $lines, $this->form_location_lines( $issue ) );
			$lines[] = '';
		}

		$lines[] = sprintf(
			/* translators: %s: admin dashboard URL. */
			__( 'Review the full report: %s', 'site-assurance' ),
			admin_url( 'admin.php?page=site-assurance' )
		);

		$sent = SiteAssure_Utils::send_internal_mail( $recipient, $subject, implode( "\n", $lines ), '', array(), 'scan_alert' );

		if ( $sent ) {
			self::remember_fatal_recipient( $issues, $recipient );
			update_option( 'siteassure_last_alert_fingerprint', $fingerprint, false );
		}

		return (bool) $sent;
	}

	/**
	 * Send a focused immediate alert for update, fatal-error, or protected-state
	 * events. Recent identical messages are suppressed.
	 *
	 * @param string $heading Alert heading.
	 * @param array  $issues Issues.
	 * @param string $source Source identifier.
	 * @return bool
	 */
	public function send_immediate_alert( $heading, $issues, $source = 'event' ) {
		if ( ! $this->notifications_enabled() ) {
			return false;
		}
		if ( $this->cloud_owns_notification( 'immediate', $source ) ) {
			return false;
		}

		$settings  = SiteAssure_Utils::get_settings();
		$recipient = SiteAssure_Utils::get_notification_email( $settings );
		$issues    = array_values( array_filter( (array) $issues, static function( $issue ) {
			return ! empty( $issue ) && self::allows_fatal_notice( $issue );
		} ) );

		if ( empty( $settings['email_alerts'] ) || ! $recipient || ! $issues ) {
			return false;
		}

		$fingerprint = SiteAssure_Utils::fingerprint(
			array(
				'immediate',
				$source,
				$heading,
				wp_json_encode( $issues ),
			)
		);

		$history = (array) get_option( 'siteassure_immediate_alert_history', array() );
		$cutoff  = time() - DAY_IN_SECONDS;
		foreach ( $history as $key => $timestamp ) {
			if ( absint( $timestamp ) < $cutoff ) {
				unset( $history[ $key ] );
			}
		}
		if ( isset( $history[ $fingerprint ] ) ) {
			return false;
		}

		if ( ! $this->local_alert_attempt_allowed( 'immediate_' . sanitize_key( $source ) ) ) {
			return false;
		}

		$subject = sprintf(
			/* translators: 1: alert heading, 2: site name. */
			__( '[SiteAssure] %1$s — %2$s', 'site-assurance' ),
			wp_strip_all_tags( $heading ),
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
		);
		$lines   = array(
			wp_strip_all_tags( $heading ),
			'',
		);

		foreach ( $issues as $issue ) {
			$status  = ! empty( $issue['status'] ) ? strtoupper( sanitize_key( $issue['status'] ) ) : 'ATTENTION';
			$title   = ! empty( $issue['title'] ) ? sanitize_text_field( $issue['title'] ) : __( 'Site issue', 'site-assurance' );
			$message = ! empty( $issue['message'] ) ? sanitize_textarea_field( $issue['message'] ) : '';
			$lines[] = sprintf( '[%s] %s', $status, $title );
			if ( $message ) {
				$lines[] = $message;
			}
			$lines = array_merge( $lines, $this->form_location_lines( $issue ) );
			$lines[] = '';
		}

		$lines[] = sprintf(
			/* translators: %s: dashboard URL. */
			__( 'Review SiteAssure: %s', 'site-assurance' ),
			admin_url( 'admin.php?page=site-assurance' )
		);

		$sent = SiteAssure_Utils::send_internal_mail( $recipient, $subject, implode( "\n", $lines ), '', array(), 'immediate_alert' );
		if ( $sent ) {
			self::remember_fatal_recipient( $issues, $recipient );
			$history[ $fingerprint ] = time();
			update_option( 'siteassure_immediate_alert_history', $history, false );
		}

		return (bool) $sent;
	}

	/** Add the affected form and page to local presence notifications. */
	private function form_location_lines( $issue ) {
		if ( empty( $issue['id'] ) || ! in_array( $issue['id'], array( 'form_frontend_presence', 'form_frontend_connectivity' ), true ) ) { return array(); }
		$lines = array();
		$forms = isset( $issue['details']['forms'] ) ? (array) $issue['details']['forms'] : array();
		foreach ( array_slice( $forms, 0, 20 ) as $form ) {
			if ( ! is_array( $form ) ) { continue; }
			if ( ! empty( $form['title'] ) ) {
				$lines[] = sprintf( /* translators: %s: form name. */ __( 'Form: %s', 'site-assurance' ), sanitize_text_field( $form['title'] ) );
			}
			if ( ! empty( $form['url'] ) ) {
				$lines[] = sprintf( /* translators: %s: form page URL. */ __( 'Page: %s', 'site-assurance' ), esc_url_raw( $form['url'] ) );
			}
			if ( ! empty( $form['error_message'] ) ) {
				$lines[] = sprintf( /* translators: %s: local page request error. */ __( 'Local request: %s', 'site-assurance' ), SiteAssure_Utils::sanitize_mail_error( $form['error_message'] ) );
			}
		}
		return $lines;
	}


	/**
	 * Send an optional recovery confirmation when previously reported issues pass.
	 *
	 * @param array  $resolved Resolved checks.
	 * @param string $source Source.
	 * @return bool
	 */
	public function send_recovery_alert( $resolved, $source = 'scan' ) {
		if ( ! $this->notifications_enabled() ) {
			return false;
		}
		if ( $this->cloud_owns_notification( 'recovery', $source ) ) {
			return false;
		}

		$settings  = SiteAssure_Utils::get_settings();
		$recipient = SiteAssure_Utils::get_notification_email( $settings );
		$resolved  = array_values(
			array_filter(
				(array) $resolved,
				static function( $check ) {
					$details = isset( $check['details'] ) && is_array( $check['details'] ) ? $check['details'] : array();
					return empty( $details['notification_suppressed'] ) && self::allows_fatal_notice( $check );
				}
			)
		);
		if ( empty( $settings['email_alerts'] ) || empty( $settings['recovery_emails'] ) || ! $recipient || ! $resolved ) {
			return false;
		}
		$issues = array();
		foreach ( $resolved as $check ) {
			$issues[] = array(
				'id' => isset( $check['id'] ) ? $check['id'] : '',
				'details' => isset( $check['details'] ) ? $check['details'] : array(),
				'status'  => 'pass',
				'title'   => sprintf( /* translators: %s: affected component or check title. */ __( '%s recovered', 'site-assurance' ), isset( $check['title'] ) ? $check['title'] : __( 'Site issue', 'site-assurance' ) ),
				'message' => isset( $check['message'] ) ? $check['message'] : __( 'The issue is no longer reported by the current scan.', 'site-assurance' ),
			);
		}
		return $this->send_immediate_alert( __( 'Website functionality recovered', 'site-assurance' ), $issues, 'recovery_' . sanitize_key( $source ) );
	}

	/**
	 * Send the optional weekly assurance summary.
	 *
	 * @param array $scan Latest scan.
	 * @param array $metrics Weekly metrics.
	 * @return bool
	 */
	public function maybe_send_weekly_summary( $scan, $metrics ) {
		if ( ! $this->notifications_enabled() ) {
			return false;
		}
		if ( $this->cloud_owns_notification( 'weekly_summary' ) ) {
			return false;
		}

		$settings  = SiteAssure_Utils::get_settings();
		$recipient = SiteAssure_Utils::get_notification_email( $settings );
		if ( empty( $settings['weekly_assurance_summary'] ) || ! $recipient ) {
			return false;
		}
		$last    = absint( get_option( 'siteassure_last_weekly_summary', 0 ) );
		$started = absint( get_option( 'siteassure_weekly_summary_started_at', 0 ) );
		if ( $last && $last > time() - WEEK_IN_SECONDS ) {
			return false;
		}
		if ( ! $last && $started && $started > time() - WEEK_IN_SECONDS ) {
			return false;
		}

		if ( ! $this->local_alert_attempt_allowed( 'weekly_summary' ) ) {
			return false;
		}

		$subject = sprintf( /* translators: %s: website name. */ __( '[SiteAssure] Weekly summary for %s', 'site-assurance' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
		$period = wp_date( 'M j', time() - WEEK_IN_SECONDS ) . ' – ' . wp_date( 'M j, Y' );
		$open = absint( isset( $metrics['open_incidents'] ) ? $metrics['open_incidents'] : 0 );
		$lines   = array(
			__( 'SiteAssure weekly summary', 'site-assurance' ),
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) . ' · ' . $period,
			$open ? sprintf( /* translators: %d: issue or incident count. */ __( '%d open issues need attention.', 'site-assurance' ), $open ) : __( 'No open issues are recorded.', 'site-assurance' ),
			'',
			 sprintf( /* translators: %d: assurance score. */ __( 'Current assurance score: %d/100', 'site-assurance' ), $this->display_score( $scan ) ),
			sprintf( /* translators: %1$d: healthy component count, %2$d: component count needing attention. */ __( 'Protected functionality: %1$d healthy, %2$d needing attention', 'site-assurance' ), absint( isset( $metrics['protected_healthy'] ) ? $metrics['protected_healthy'] : 0 ), absint( isset( $metrics['protected_attention'] ) ? $metrics['protected_attention'] : 0 ) ),
			sprintf( /* translators: %1$d: tracked form count, %2$d: successful submission count, %3$d: failed submission count. */ __( 'Tracked forms: %1$d; successful submissions observed: %2$d; failed submissions observed: %3$d', 'site-assurance' ), absint( isset( $metrics['tracked_forms'] ) ? $metrics['tracked_forms'] : 0 ), absint( isset( $metrics['form_successes'] ) ? $metrics['form_successes'] : 0 ), absint( isset( $metrics['form_failures'] ) ? $metrics['form_failures'] : 0 ) ),
			sprintf( /* translators: %1$d: accepted mail handoff count, %2$d: immediate mail failure count. */ __( 'WordPress mail: %1$d accepted; %2$d immediate failures', 'site-assurance' ), absint( isset( $metrics['mail_successes'] ) ? $metrics['mail_successes'] : 0 ), absint( isset( $metrics['mail_failures'] ) ? $metrics['mail_failures'] : 0 ) ),
			sprintf( /* translators: %d: recorded website change event count. */ __( 'Website change events recorded: %d', 'site-assurance' ), absint( isset( $metrics['changes'] ) ? $metrics['changes'] : 0 ) ),
			sprintf( /* translators: %d: successful post-update check count. */ __( 'Post-update assurance checks passed: %d', 'site-assurance' ), absint( isset( $metrics['post_update_passes'] ) ? $metrics['post_update_passes'] : 0 ) ),
			sprintf( /* translators: %1$d: opened incident count, %2$d: resolved incident count. */ __( 'Incidents opened: %1$d; incidents resolved: %2$d', 'site-assurance' ), absint( isset( $metrics['incidents_opened'] ) ? $metrics['incidents_opened'] : 0 ), absint( isset( $metrics['incidents_resolved'] ) ? $metrics['incidents_resolved'] : 0 ) ),
			'',
			__( 'WordPress mail accepted confirms a handoff to the mail service; delivery has not been independently confirmed.', 'site-assurance' ),
			'',
			sprintf( /* translators: %s: SiteAssure dashboard URL. */ __( 'Review SiteAssure: %s', 'site-assurance' ), admin_url( 'admin.php?page=site-assurance' ) ),
		);
		$plain = implode( "\n", $lines );
		$metric = static function ( $key ) use ( $metrics ) { return absint( isset( $metrics[ $key ] ) ? $metrics[ $key ] : 0 ); };
		$activity = array(
			array( __( 'Protected functionality', 'site-assurance' ), sprintf( /* translators: %1$d: healthy component count, %2$d: component count needing attention. */ __( '%1$d healthy · %2$d need attention', 'site-assurance' ), $metric( 'protected_healthy' ), $metric( 'protected_attention' ) ) ),
			array( __( 'Tracked forms', 'site-assurance' ), $metric( 'tracked_forms' ) ),
			array( __( 'Observed form submissions', 'site-assurance' ), sprintf( /* translators: %1$d: successful submission count, %2$d: failed submission count. */ __( '%1$d successful · %2$d failed', 'site-assurance' ), $metric( 'form_successes' ), $metric( 'form_failures' ) ) ),
			array( __( 'WordPress mail', 'site-assurance' ), sprintf( /* translators: %1$d: accepted mail handoff count, %2$d: mail failure count. */ __( '%1$d accepted · %2$d immediate failures', 'site-assurance' ), $metric( 'mail_successes' ), $metric( 'mail_failures' ) ) ),
			array( __( 'Website change events', 'site-assurance' ), $metric( 'changes' ) ),
			array( __( 'Post-update checks passed', 'site-assurance' ), $metric( 'post_update_passes' ) ),
			array( __( 'Incident activity', 'site-assurance' ), sprintf( /* translators: %1$d: opened incident count, %2$d: resolved incident count. */ __( '%1$d opened · %2$d resolved', 'site-assurance' ), $metric( 'incidents_opened' ), $metric( 'incidents_resolved' ) ) ),
		);
		$rows = '';
		foreach ( $activity as $row ) {
			$rows .= '<tr><td style="padding:12px 0;border-bottom:1px solid #e8e8ef;color:#596174;">' . esc_html( $row[0] ) . '</td><td style="padding:12px 0 12px 16px;border-bottom:1px solid #e8e8ef;text-align:right;font-weight:600;">' . esc_html( $row[1] ) . '</td></tr>';
		}
		$issues = '';
		foreach ( SiteAssure_Plugin::instance()->logger->get_active_incidents( 5 ) as $incident ) {
			$issues .= '<li style="margin:0 0 8px;">' . esc_html( isset( $incident['summary'] ) ? $incident['summary'] : ( isset( $incident['message'] ) ? $incident['message'] : $incident['title'] ) ) . '</li>';
		}
		$html = '<!doctype html><html><body style="margin:0;background:#f4f4f9;font-family:Arial,sans-serif;color:#202436;"><table role="presentation" width="100%"><tr><td style="padding:28px 14px;"><table role="presentation" width="100%" style="max-width:600px;margin:auto;background:#fff;border:1px solid #e8e8ef;border-radius:12px;"><tr><td style="padding:28px;">'
			. '<p style="margin:0 0 8px;color:#7a35ff;font-weight:bold;">SITEASSURE · WEEKLY SUMMARY</p><h1 style="font-size:24px;margin:0 0 8px;">' . esc_html( get_bloginfo( 'name' ) ) . '</h1><p style="color:#596174;margin:0 0 24px;">' . esc_html( $period ) . '</p>'
			. '<div style="background:#f5f0ff;padding:20px;border-radius:8px;"><span style="font-size:36px;font-weight:bold;color:#7a35ff;">' . absint( $this->display_score( $scan ) ) . '<span style="font-size:18px;">/100</span></span><p style="margin:8px 0 0;">' . esc_html( $lines[2] ) . '</p></div>'
			. ( $issues ? '<h2 style="font-size:18px;margin:24px 0 12px;">Needs attention</h2><ul style="padding-left:20px;">' . $issues . '</ul>' : '' )
			. '<h2 style="font-size:18px;margin:24px 0 8px;">This week</h2><table role="presentation" width="100%" style="font-size:14px;">' . $rows . '</table><p style="font-size:12px;color:#596174;line-height:1.6;">WordPress mail accepted means WordPress handed the message to its mail service; delivery has not been independently confirmed.</p>'
			. '<p style="margin:24px 0;"><a href="' . esc_url( admin_url( 'admin.php?page=site-assurance' ) ) . '" style="display:inline-block;background:#7a35ff;padding:12px 18px;color:#fff;text-decoration:none;border-radius:6px;">Review website</a></p><p style="font-size:12px;color:#596174;">Manage weekly summaries in SiteAssure notification settings.</p></td></tr></table></td></tr></table></body></html>';
		$alternative = static function ( $mailer ) use ( $plain ) { $mailer->AltBody = $plain; };
		add_action( 'phpmailer_init', $alternative );
		try {
			$sent = SiteAssure_Utils::send_internal_mail( $recipient, $subject, $html, 'Content-Type: text/html; charset=UTF-8', array(), 'weekly_summary' );
		} finally {
			remove_action( 'phpmailer_init', $alternative );
		}

		if ( $sent ) {
			update_option( 'siteassure_last_weekly_summary', time(), false );
		}
		return (bool) $sent;
	}

	/**
	 * Queue an alert for the next healthy request. This is safer than attempting
	 * to send mail from a fatal-error shutdown handler.
	 *
	 * @param string $heading Heading.
	 * @param array  $issues Issues.
	 * @param string $source Source.
	 * @return void
	 */
	public function queue_immediate_alert( $heading, $issues, $source = 'event' ) {
		if ( ! $this->notifications_enabled() ) {
			return;
		}
		if ( $this->cloud_owns_notification( 'immediate', $source ) ) {
			return;
		}

		$queue   = (array) get_option( 'siteassure_queued_alerts', array() );
		$queue[] = array(
			'heading'    => sanitize_text_field( $heading ),
			'issues'     => (array) $issues,
			'source'     => sanitize_key( $source ),
			'created_at' => time(),
		);
		$queue = array_slice( $queue, -10 );
		update_option( 'siteassure_queued_alerts', $queue, false );
	}

	/**
	 * Deliver queued alerts.
	 *
	 * @return void
	 */
	public function flush_queued_alerts() {
		if ( ! $this->notifications_enabled() ) {
			delete_option( 'siteassure_queued_alerts' );
			return;
		}

		$queue = (array) get_option( 'siteassure_queued_alerts', array() );
		if ( ! $queue ) {
			return;
		}
		if ( SiteAssure_Utils::is_local_mail_unhealthy() ) {
			update_option( 'siteassure_last_local_alert_suppressed_at', time(), false );
			return;
		}

		delete_option( 'siteassure_queued_alerts' );
		foreach ( $queue as $alert ) {
			if ( class_exists( 'SiteAssure_Fatal_Impact' ) ) { $alert['issues'] = SiteAssure_Fatal_Impact::filter_queued_alert( $alert ); }
			elseif ( class_exists( 'SiteAssure_Fatal_Assurance' ) ) { $alert['issues'] = SiteAssure_Fatal_Assurance::filter_queued_alert( $alert ); }
			if ( empty( $alert['heading'] ) || empty( $alert['issues'] ) ) {
				continue;
			}
			$this->send_immediate_alert(
				$alert['heading'],
				(array) $alert['issues'],
				! empty( $alert['source'] ) ? $alert['source'] : 'queued'
			);
		}
	}
}
