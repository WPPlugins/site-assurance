<?php
/** Fatal request history is distinct from verified public availability. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class SiteAssure_Fatal_Impact {
	const DELAY = 180;
	const MAX_GROUPS = 20;
	private $scanner;
	private $notifier;
	private $cloud;
	private static $cloud_client;

	public function __construct( $scanner, $notifier, $cloud ) { $this->scanner = $scanner; $this->notifier = $notifier; $this->cloud = $cloud; self::$cloud_client = $cloud; }
	public function register() {
		add_action( 'siteassure_fatal_impact_confirmation', array( $this, 'confirm' ), 10, 1 );
		add_action( 'siteassure_fatal_impact_report', array( $this, 'publish' ) );
		add_action( 'wp_loaded', array( $this, 'ensure_followups' ), 99 );
	}
	private static function name( $id ) { return 'siteassure_fatal_impact_' . $id; }
	private static function save( $id, $old, $next ) { return SiteAssure_Fatal_Assurance::save_option( self::name( $id ), $old, $next ); }
	private static function request_context() {
		$kind = defined( 'DOING_CRON' ) && DOING_CRON ? 'cron' : ( defined( 'WP_CLI' ) && WP_CLI ? 'cli' : ( defined( 'DOING_AJAX' ) && DOING_AJAX ? 'ajax' : ( defined( 'REST_REQUEST' ) && REST_REQUEST ? 'rest' : ( is_admin() ? 'admin' : 'public' ) ) ) );
		$method = strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) );
		$path = wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );
		$home = wp_parse_url( home_url( '/' ) );
		$origin = $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
		$url = 'public' === $kind && 'GET' === $method && is_string( $path ) ? SiteAssure_Utils::sanitize_form_monitor_url( $origin . $path ) : '';
		$uri = (string) ( $_SERVER['REQUEST_URI'] ?? '' );
		$logged_in = function_exists( 'is_user_logged_in' ) && is_user_logged_in();
		$discovery = $url && ! $logged_in && SiteAssure_Utils::is_signed_form_discovery( $uri );
		$limited = $url && ( $logged_in || ! SiteAssure_Fatal_Assurance::public_url( $discovery ? $url : $origin . $uri ) );
		return array( 'request_kind' => $kind, 'request_method' => in_array( $method, array( 'GET', 'POST', 'HEAD' ), true ) ? $method : 'unknown',
			'affected_url' => $url, 'requires_request_context' => $limited,
			'request_path' => is_string( $path ) ? substr( sanitize_text_field( $path ), 0, 200 ) : '' );
	}
	private static function targets( $affected ) {
		$urls = array( $affected, home_url( '/' ) ); $settings = SiteAssure_Utils::get_settings();
		foreach ( (array) ( $settings['critical_pages'] ?? array() ) as $page ) { if ( ! empty( $page['url'] ) && ( ! isset( $page['enabled'] ) || $page['enabled'] ) ) { $urls[] = $page['url']; } }
		return array_slice( array_values( array_unique( array_filter( array_map( array( 'SiteAssure_Fatal_Assurance', 'public_url' ), $urls ) ) ) ), 0, 4 );
	}
	/** Capture one actual request. Reporting the same stored event never increments it. */
	public static function capture( $signature, $context = null, $at = null, $event_id = null, $event = null ) {
		SiteAssure_Fatal_Assurance::retain_update_snapshot();
		$at = null === $at ? time() : (int) $at; $id = sha1( 'fatal-impact|' . $signature );
		$context = null === $context ? self::request_context() : $context;
		for ( $retry = 0; $retry < 3; ++$retry ) {
			$old = get_option( self::name( $id ), null );
			if ( null === $event_id && is_array( $old ) && SiteAssure_Fatal_Assurance::is_verification_request( self::$cloud_client ) ) {
				return self::event_context( $old ) + array( 'verification_request' => true );
			}
			$group = is_array( $old ) ? $old : array( 'id' => $id, 'fingerprint' => $signature, 'first_at' => $at, 'last_at' => $at, 'count' => 0, 'state' => 'pending', 'attempts' => 0, 'verification' => array(), 'occurrences' => array(), 'imported_ids' => array() );
			if ( null !== $event_id && in_array( $event_id, $group['imported_ids'], true ) ) { return self::event_context( $group ); }
			if ( null !== $event_id ) { $group['imported_ids'][] = $event_id; }
			$group['count']++; $group['first_at'] = min( $at, $group['first_at'] ); $group['last_at'] = max( $at, $group['last_at'] );
			$group['occurrences'] = array_slice( array_values( array_filter( $group['occurrences'], static function( $t ) { return $t >= time() - DAY_IN_SECONDS; } ) ), -999 );
			$group['occurrences'][] = $at;
			$group['count_24h'] = count( $group['occurrences'] );
			$group['count_1h'] = count( array_filter( $group['occurrences'], static function( $t ) { return $t >= time() - HOUR_IN_SECONDS; } ) );
			$group['counts_capped'] = count( $group['occurrences'] ) >= 1000;
			$group['recurring'] = $group['count_1h'] >= 3;
			$group['revision'] = sha1( wp_generate_uuid4() );
			if ( is_array( $event ) ) {
				$event['context'] = array_merge( (array) ( $event['context'] ?? array() ), $context,
					array( 'fatal_group_id' => $id, 'occurrence_revision' => $group['revision'], 'occurrence_count' => $group['count'] ) );
				$group['latest_occurrence'] = SiteAssure_Utils::fatal_event_evidence( array( $event ) )[0];
				$group['latest_occurrence']['revision'] = $group['revision'];
				$group['latest_occurrence']['occurred_at'] = gmdate( 'Y-m-d\TH:i:s\Z', $at );
			}
			if ( $at >= $group['last_at'] || empty( $group['request_context'] ) ) { $group['request_context'] = $context; }
			$targets = self::targets( empty( $group['request_context']['requires_request_context'] ) ? ( $group['request_context']['affected_url'] ?? '' ) : '' );
			if ( self::only_missing_failures( $group ) ) { $group['state'] = 'pending'; }
			if ( 'confirmed' === $group['state'] ) {
				$failed_urls = array_column( array_filter( $group['verification'], array( 'SiteAssure_Fatal_Assurance', 'failure' ) ), 'url' );
				$targets = array_slice( array_values( array_unique( array_merge( array_filter( array_map( array( 'SiteAssure_Fatal_Assurance', 'public_url' ), $failed_urls ) ), $targets ) ) ), 0, 4 );
			}
			$group['public_urls'] = $targets;
			$group['public_probe_policy'] = SiteAssure_Fatal_Assurance::public_probe_policy();
			$affected = $context['affected_url'] ?? '';
			$group['public_scope_limited'] = ! empty( $context['requires_request_context'] ) || ( $affected && ! SiteAssure_Fatal_Assurance::public_url( $affected ) );
			$group['state'] = 'confirmed' === $group['state'] ? 'confirmed' : 'pending';
			// A real occurrence restarts the cadence. Never reuse a pass or missing-page streak.
			$group['verification'] = array_values( array_filter( $group['verification'], static function( $v ) {
				return 'failed' === $v['outcome'] && SiteAssure_Fatal_Assurance::failure( $v ) && $v['checked_at'] > time() - HOUR_IN_SECONDS;
			} ) );
			$group['confirmed_at'] = 'confirmed' === $group['state'] ? time() : 0;
			$group['attempts'] = 0; $group['reason'] = 'new_fatal_occurrence';
			$group['retry_at'] = time() + ( 'confirmed' === $group['state'] ? 600 : ( $group['recurring'] ? 45 : self::DELAY ) );
			if ( is_array( $old ) && ! empty( $old['retry_at'] ) ) {
				if ( 'confirmed' === $old['state'] && 'confirmed' === $group['state'] ) { $group['retry_at'] = min( $old['retry_at'], $group['retry_at'] ); }
				if ( 'pending' === $old['state'] && $old['attempts'] < 3 ) { $group['retry_at'] = min( $old['retry_at'], $group['retry_at'] ); }
				if ( 'inconclusive' === $old['state'] && $old['retry_at'] > time() && $old['retry_at'] < $old['last_at'] + DAY_IN_SECONDS && $old['attempts'] < 3 ) { $group['retry_at'] = $old['retry_at']; }
			}
			unset( $group['decision_revision'] );
			if ( 'confirmed' !== $group['state'] ) { unset( $group['impact_revision'] ); }
			$group = self::with_update_context( $group );
			if ( ! self::save( $id, $old, $group ) ) { continue; }
			self::index( $id ); self::schedule( $group ); self::queue_report();
			return self::event_context( $group );
		}
		return array();
	}
	private static function event_context( $group ) { return array( 'fatal_group_id' => $group['id'], 'occurrence_revision' => $group['revision'], 'occurrence_count' => $group['count'] ) + $group['request_context']; }
	private static function index( $id ) {
		for ( $try = 0; $try < 3; ++$try ) {
			$old = get_option( 'siteassure_fatal_impact_index', null ); $index = is_array( $old ) ? $old : array();
			$index[ $id ] = time(); arsort( $index ); $remove = array();
			// Expired warnings can leave the active index. Confirmed impact must be verified before clearing.
			foreach ( $index as $key => $when ) {
				$group = get_option( self::name( $key ), array() );
				if ( absint( $group['last_at'] ?? $when ) < time() - 2 * DAY_IN_SECONDS && 'confirmed' !== ( $group['state'] ?? '' ) ) { unset( $index[ $key ] ); $remove[ $key ] = $group; }
			}
			if ( count( $index ) > self::MAX_GROUPS ) {
				// Evict the oldest unconfirmed signature first; raw fatal events remain in history.
				foreach ( array_reverse( array_keys( $index ) ) as $key ) {
					$group = get_option( self::name( $key ), array() );
					if ( 'confirmed' !== ( $group['state'] ?? '' ) ) { unset( $index[ $key ] ); $remove[ $key ] = $group; if ( count( $index ) <= self::MAX_GROUPS ) { break; } }
				}
			}
			if ( count( $index ) > self::MAX_GROUPS ) {
				$evicted = array_slice( $index, self::MAX_GROUPS, null, true ); $index = array_slice( $index, 0, self::MAX_GROUPS, true );
				foreach ( $evicted as $key => $unused ) { $remove[ $key ] = get_option( self::name( $key ), array() ); }
			}
			if ( SiteAssure_Fatal_Assurance::save_option( 'siteassure_fatal_impact_index', $old, $index ) ) {
				foreach ( $remove as $key => $expected ) { self::delete_unchanged( $key, $expected ); }
				break;
			}
		}
	}
	private static function delete_unchanged( $id, $expected ) {
		global $wpdb;
		$name = self::name( $id );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name=%s AND BINARY option_value=BINARY %s", $name, maybe_serialize( $expected ) ) );
		wp_cache_delete( $name, 'options' ); wp_cache_delete( 'alloptions', 'options' ); wp_cache_delete( 'notoptions', 'options' );
	}
	private static function queue_report() { if ( ! wp_next_scheduled( 'siteassure_fatal_impact_report' ) ) { wp_schedule_single_event( time() + 5, 'siteassure_fatal_impact_report' ); } }
	private static function schedule( $group ) {
		if ( self::$cloud_client && self::$cloud_client->is_reporting_active() ) { return; }
		$scheduled = wp_next_scheduled( 'siteassure_fatal_impact_confirmation', array( $group['id'] ) );
		if ( $scheduled && $scheduled > $group['retry_at'] ) { wp_clear_scheduled_hook( 'siteassure_fatal_impact_confirmation', array( $group['id'] ) ); $scheduled = false; }
		if ( ! empty( $group['retry_at'] ) && ! $scheduled ) {
			wp_schedule_single_event( max( time() + 1, $group['retry_at'] ), 'siteassure_fatal_impact_confirmation', array( $group['id'] ) );
		}
	}
	public static function groups() {
		$groups = array();
		foreach ( (array) get_option( 'siteassure_fatal_impact_index', array() ) as $id => $unused ) {
			$group = get_option( self::name( $id ), null );
			if ( ! is_array( $group ) ) { continue; }
			$group = self::refresh_targets( $group );
			if ( $group['last_at'] < time() - DAY_IN_SECONDS && 'confirmed' !== $group['state'] ) { continue; }
			$group['count_1h'] = count( array_filter( (array) $group['occurrences'], static function( $t ) { return $t >= time() - HOUR_IN_SECONDS; } ) );
			$group['count_24h'] = count( array_filter( (array) $group['occurrences'], static function( $t ) { return $t >= time() - DAY_IN_SECONDS; } ) );
			$group['recurring'] = $group['count_1h'] >= 3; $group['counts_observed_at'] = time();
			$group = self::with_update_context( $group );
			unset( $group['occurrences'], $group['imported_ids'], $group['alerted_revision'] );
			$groups[ $id ] = $group;
		}
		return $groups;
	}
	public static function reconcile_events( $events ) {
		foreach ( $events as &$event ) {
			if ( ! empty( $event['context']['verification_request'] ) ) { continue; }
			if ( ! empty( $event['context']['fatal_group_id'] ) ) { continue; }
			$at = SiteAssure_Fatal_Assurance::event_timestamp( $event );
			if ( ! $at || $at < time() - DAY_IN_SECONDS || $at > time() || empty( $event['id'] ) ) { continue; }
			$signature = SiteAssure_Utils::fingerprint( array( $event['context']['file'] ?? '', $event['context']['line'] ?? 0, preg_split( '/\s+Stack trace:/i', $event['message'] ?? '', 2 )[0] ) );
			$context = array( 'request_kind' => 'unknown', 'request_method' => 'unknown', 'request_path' => '', 'affected_url' => '' );
			$event['context'] = array_merge( (array) ( $event['context'] ?? array() ), self::capture( $signature, $context, $at, (int) $event['id'], $event ) );
		}
		unset( $event ); return $events;
	}
	public function reconcile_upgrade( $previous_version ) {
		SiteAssure_Fatal_Assurance::retain_update_snapshot();
		self::reconcile_events( siteassure()->logger->get_events_by_type( 'fatal_error', 250 ) );
		wp_clear_scheduled_hook( 'siteassure_fatal_confirmation' ); wp_clear_scheduled_hook( 'siteassure_fatal_report' );
		self::queue_report(); SiteAssure_Mail_Assurance::runtime(); SiteAssure_Utils::schedule_mail_recovery_check();
	}
	public function ensure_followups() {
		if ( get_transient( 'siteassure_fatal_impact_checked' ) ) { return; }
		set_transient( 'siteassure_fatal_impact_checked', 1, MINUTE_IN_SECONDS );
		foreach ( self::groups() as $group ) { self::schedule( $group ); }
	}
	private static function with_update_context( $group ) {
		if ( self::removed( $group ) ) { return $group; }
		$existing = (array) ( $group['update_context'] ?? array() );
		$context = SiteAssure_Fatal_Assurance::update_context( $existing['first_at'] ?? $group['first_at'], $existing['id'] ?? '' );
		if ( $context ) { $group['update_context'] = $context; }
		$disposition = self::update_disposition( $group );
		if ( 'pending' === $disposition ) {
			$until = ( $context['completed_at'] ?? $existing['completed_at'] ?? 0 ) ?: ( ( $context['started_at'] ?? $existing['started_at'] ?? 0 ) + 900 );
			$until += self::DELAY;
			if ( time() < $until ) { $group['retry_at'] = $until; }
			elseif ( 'resolved' === $group['state'] ) { $group['retry_at'] = time(); }
		}
		return $group;
	}
	public static function update_disposition( $group ) {
		$c = (array) ( $group['update_context'] ?? array() );
		$start = (int) ( $c['started_at'] ?? 0 ); $end = (int) ( $c['completed_at'] ?? 0 ); $first = (int) ( $c['first_at'] ?? 0 );
		if ( ! preg_match( '/^[a-f0-9]{40}$/D', $c['id'] ?? '' ) || $start < 1 || $start > $first || $first > $group['last_at']
			|| ( $end ? $end < $start || $first > $end + self::DELAY : $first > $start + 900 ) ) { return 'none'; }
		$settled = ( $end ?: $start + 900 ) + self::DELAY;
		if ( $group['last_at'] >= $settled ) { return 'recurring'; }
		if ( 'confirmed' === $group['state'] ) { return 'none'; }
		$passed = ! empty( $group['public_urls'] ) && $end && time() >= $settled && 'resolved' === $group['state'];
		foreach ( (array) ( $group['public_urls'] ?? array() ) as $url ) {
			$found = false;
			foreach ( (array) $group['verification'] as $v ) { if ( $v['url'] === $url && 'passed' === $v['outcome'] && $v['checked_at'] >= max( $settled, $group['last_at'] ) ) { $found = true; break; } }
			$passed = $passed && $found;
		}
		return $passed ? 'resolved' : 'pending';
	}
	/** Update-linked one-offs remain informational until a fresh post-settle check. */
	public static function assessment( $events ) {
		$events = array_values( array_filter( $events, static function( $event ) { return empty( $event['context']['verification_request'] ); } ) );
		$events = self::reconcile_events( $events ); $groups = array_values( self::groups() );
		$removed = array();
		foreach ( $groups as $group ) {
			if ( self::removed( $group ) ) { $removed[ $group['id'] ] = true; }
		}
		$events = array_values( array_filter( $events, static function( $e ) use ( $removed ) {
			$when = SiteAssure_Fatal_Assurance::event_timestamp( $e );
			return ! isset( $removed[ $e['context']['fatal_group_id'] ?? '' ] ) && ( ! $when || $when > time() - DAY_IN_SECONDS );
		} ) );
		$critical = false; $actionable = false; $pending = false; $quiet_ids = array(); $recurring = false;
		foreach ( $groups as $group ) {
			if ( self::removed( $group ) ) { continue; }
			$critical = $critical || ( 'confirmed' === $group['state'] && ! self::only_missing_failures( $group ) ); $d = self::update_disposition( $group );
			if ( in_array( $d, array( 'pending', 'resolved' ), true ) ) { $quiet_ids[ $group['id'] ] = true; $pending = $pending || 'pending' === $d; }
			else { $actionable = true; $recurring = $recurring || $group['recurring'] || 'recurring' === $d; }
		}
		foreach ( $events as $event ) { if ( empty( $quiet_ids[ $event['context']['fatal_group_id'] ?? '' ] ) ) { $actionable = true; } }
		$status = $critical ? 'critical' : ( $actionable ? 'warning' : ( $pending ? 'info' : 'pass' ) );
		$title = $critical ? __( 'PHP error with confirmed public impact', 'site-assurance' ) : __( 'Recent PHP error history', 'site-assurance' );
		$message = $critical ? __( 'Fresh public checks confirmed a continuing page failure after a PHP fatal error.', 'site-assurance' )
			: ( $actionable ? ( $recurring ? __( 'Matching PHP errors continue after settling or occurred repeatedly. Public impact is checked independently.', 'site-assurance' ) : __( 'A PHP fatal error was recorded. Its public impact is checked independently.', 'site-assurance' ) )
				: ( $pending ? __( 'An update-related PHP error is awaiting fresh post-update checks. Notifications are held during confirmation.', 'site-assurance' )
					: ( $groups ? __( 'The update-related PHP error did not recur after settling, and fresh public checks passed. The event remains in history.', 'site-assurance' ) : __( 'No recent PHP fatal error or unresolved public impact remains.', 'site-assurance' ) ) ) );
		if ( $removed && 'pass' === $status ) { $message = __( 'The affected page is no longer available. The PHP error remains in history.', 'site-assurance' ); }
		return array( 'status' => $status, 'title' => $title, 'message' => $message, 'details' => array( 'fatal_policy' => 'impact-v2', 'fatal_groups' => $groups, 'events' => $events,
			'notification_suppressed' => ! $critical && ( $actionable || (bool) $groups ),
			'update_fatal_deferred' => ! $critical && ! $actionable && (bool) $quiet_ids,
			'recurrence_threshold' => 3, 'recurrence_window_seconds' => HOUR_IN_SECONDS ) );
	}

	/** A retained critical state during a blocked recheck cannot start a new email. */
	public static function has_public_failure( $details ) {
		if ( 'impact-v2' !== ( $details['fatal_policy'] ?? '' ) || ! empty( $details['notification_suppressed'] ) || ! empty( $details['carried_forward'] ) ) {
			return false;
		}
		foreach ( (array) ( $details['fatal_groups'] ?? array() ) as $group ) {
			if ( 'confirmed' !== ( $group['state'] ?? '' ) || empty( $group['last_at'] ) ) {
				continue;
			}
			foreach ( (array) ( $group['verification'] ?? array() ) as $probe ) {
				if ( SiteAssure_Fatal_Assurance::missing_page( $probe ) ) { continue; }
				$outcome = $probe['outcome'] ?? '';
				$checked = $probe['checked_at'] ?? 0;
				if ( 'fatal' !== $outcome && ! ( 'failed' === $outcome && 'public_failure_confirmed' === ( $group['reason'] ?? '' ) ) ) {
					continue;
				}
				if ( ! is_int( $checked ) || $checked < $group['last_at'] || $checked > time() + 300 || ! is_string( $probe['url'] ?? null ) ) {
					continue;
				}
				$url = SiteAssure_Fatal_Assurance::public_url( $probe['url'] );
				if ( $url && in_array( $url, (array) ( $group['public_urls'] ?? array() ), true )
					&& ( empty( $group['request_context']['requires_request_context'] ) || $url !== ( $group['request_context']['affected_url'] ?? '' ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	private static function removed( $group ) {
		return 'resolved' === $group['state'] && 'public_page_removed' === ( $group['reason'] ?? '' );
	}

	private static function only_missing_failures( $group ) {
		$probes = (array) ( $group['verification'] ?? array() );
		return array_filter( $probes, array( 'SiteAssure_Fatal_Assurance', 'missing_page' ) )
			&& ! array_filter( $probes, array( 'SiteAssure_Fatal_Assurance', 'failure' ) );
	}

	public static function recovery_delay( $age, $blocked ) {
		$seconds = $age < 1800 ? 600 : ( $age < 7200 ? 1800 : ( $age < DAY_IN_SECONDS ? 7200 : 21600 ) );
		return max( $seconds, $blocked ? HOUR_IN_SECONDS : 0 );
	}

	/** Narrow the next round only after the original request's full target set was selected. */
	private static function recovery_targets( $group ) {
		$urls = $group['public_urls'];
		if ( 'confirmed' !== $group['state'] && ( 'pending' !== $group['state'] || ! empty( $group['update_context'] ) ) ) { return $urls; }
		foreach ( $group['verification'] as $probe ) {
			if ( $probe['checked_at'] >= $group['last_at'] && ( 'passed' === $probe['outcome'] || SiteAssure_Fatal_Assurance::retired_page( $probe, $group['last_at'] ) ) ) {
				$urls = array_diff( $urls, array( $probe['url'] ) );
			}
		}
		return $urls ? array_values( $urls ) : $group['public_urls'];
	}

	public function confirm( $id ) {
		$old = get_option( self::name( $id ), null );
		if ( ! is_array( $old ) ) { return; }
		$effective = self::with_update_context( self::refresh_targets( $old ) );
		if ( empty( $effective['retry_at'] ) || $effective['retry_at'] > time() ) { self::schedule( $effective ); return; }
		if ( $this->cloud->is_reporting_active() ) { $this->publish(); return; }
		if ( 'confirmed' !== $old['state'] && $old['last_at'] <= time() - DAY_IN_SECONDS ) { $next = $old; $next['state'] = 'expired'; $next['retry_at'] = 0; if ( self::save( $id, $old, $next ) ) { $this->publish(); } return; }
		$group = $effective; $observations = array(); $started = microtime( true ); $complete = true;
		$group['public_urls'] = self::recovery_targets( $group );
		$removed = false; $blocked = false;
		foreach ( $group['public_urls'] as $url ) {
			if ( microtime( true ) - $started >= 20 ) { $complete = false; break; }
			$response = SiteAssure_Fatal_Assurance::public_response( $url, $started + 20 );
			$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$body = is_wp_error( $response ) ? '' : (string) wp_remote_retrieve_body( $response );
			$headers = is_wp_error( $response ) ? array() : wp_remote_retrieve_headers( $response );
			$item = array( 'url' => $url, 'http_status' => $code, 'checked_at' => time(), 'outcome' => SiteAssure_Fatal_Assurance::response_outcome( $code, $body, $this->scanner->fatal_verification_access_blocked( $code, $headers, $body ) ) );
			$item = SiteAssure_Fatal_Assurance::with_missing_evidence( $item, $group['verification'], $group['last_at'] );
			$removed = $removed || SiteAssure_Fatal_Assurance::retired_page( $item, $group['last_at'] );
			$blocked = $blocked || 'inconclusive' === $item['outcome'];
			$observations[] = $item;
		}
		$proof = self::decision( $observations, $group['verification'], $complete, $group['last_at'] );
		$recovering = 'confirmed' === $effective['state'];
		$state = $recovering && 'resolved' !== $proof ? 'confirmed' : $proof;
		if ( ! empty( $group['public_scope_limited'] ) && 'resolved' === $state ) {
			$state = 'inconclusive'; $group['public_availability'] = $removed ? 'inconclusive' : 'passed';
		}
		$group['state'] = $state; $group['attempts']++; $group['verification'] = $observations;
		$now = time();
		if ( 'confirmed' === $state ) {
			if ( empty( $group['impact_revision'] ) ) { $group['impact_revision'] = $group['revision']; }
			$anchor = (int) ( $group['confirmed_at'] ?? 0 );
			$group['confirmed_at'] = ! $recovering ? $now : ( $anchor >= $group['last_at'] && $anchor <= $now ? $anchor : $group['last_at'] );
			$delay = self::recovery_delay( $now - $group['confirmed_at'], $blocked || ! $complete );
			if ( ! $blocked && $complete && self::only_missing_failures( $group ) ) { $delay = min( $delay, 600 ); }
			$group['retry_at'] = $now + $delay;
			$group['reason'] = 'confirmed' === $proof ? 'public_failure_confirmed' : 'public_recovery_pending';
		} elseif ( 'resolved' === $state ) {
			$group['reason'] = $removed ? 'public_page_removed' : 'public_pages_passed';
			$group['retry_at'] = $removed || $group['last_at'] + DAY_IN_SECONDS <= $now ? 0 : $group['last_at'] + DAY_IN_SECONDS;
		} else {
			$group['reason'] = ! empty( $group['public_scope_limited'] ) && 'inconclusive' === $state ? 'request_context_not_public' : 'public_verification_incomplete';
			$expiry = $group['last_at'] + DAY_IN_SECONDS;
			$group['retry_at'] = 'resolved' === $proof || $group['attempts'] >= 3 ? $expiry : min( $expiry, $now + ( 'pending' === $state ? self::DELAY : HOUR_IN_SECONDS ) );
		}
		if ( self::save( $id, $old, $group ) ) {
			// A removed URL is not proof of restored service. Do not send the
			// site-level recovery email later when unrelated warnings age out.
			if ( self::removed( $group ) && get_option( 'siteassure_local_fatal_recipient', '' ) ) {
				$remaining = array_filter( self::groups(), static function( $other ) { return 'confirmed' === $other['state']; } );
				if ( ! $remaining ) { delete_option( 'siteassure_local_fatal_recipient' ); }
			}
			self::schedule( $group ); $this->publish();
		}
		elseif ( 'confirmed' === $state && $this->confirm_newer_occurrence( $id, $observations, $old['verification'] ) ) { $this->publish(); }
	}

	/** Reassess persisted targets without changing the original occurrence or review identity. */
	private static function refresh_targets( $group ) {
		$before = (array) ( $group['public_urls'] ?? array() );
		$affected = $group['request_context']['affected_url'] ?? '';
		$requires_context = ! empty( $group['request_context']['requires_request_context'] );
		$urls = array_values( array_unique( array_filter( array_map( array( 'SiteAssure_Fatal_Assurance', 'public_url' ), $before ), static function( $url ) use ( $requires_context, $affected ) { return $url && ( ! $requires_context || $url !== $affected ); } ) ) );
		$limited = ! empty( $group['public_scope_limited'] ) || $requires_context || count( $urls ) < count( $before ) || ( $affected && ! SiteAssure_Fatal_Assurance::public_url( $affected ) );
		if ( ! $urls ) { $urls = self::targets( '' ); }
		$verification = array_values( array_filter( (array) $group['verification'], static function( $v ) use ( $urls ) { return in_array( $v['url'] ?? '', $urls, true ); } ) );
		$eligible_failure = array_filter( $verification, array( 'SiteAssure_Fatal_Assurance', 'failure' ) );
		if ( $limited && ( 'resolved' === $group['state'] || ( 'confirmed' === $group['state'] && count( $verification ) < count( $group['verification'] ) && ! $eligible_failure ) ) ) {
			$group['state'] = 'inconclusive'; $group['reason'] = 'request_context_not_public'; $group['retry_at'] = time();
		}
		$group['public_urls'] = array_slice( $urls, 0, 4 ); $group['verification'] = $verification;
		$group['public_scope_limited'] = (bool) $limited;
		$group['public_probe_policy'] = SiteAssure_Fatal_Assurance::public_probe_policy();
		return $group;
	}
	/** A probe may itself trigger another fatal. Fresh failure proof may escalate that occurrence; old success never clears it. */
	private function confirm_newer_occurrence( $id, $observations, $prior = array() ) {
		$old = get_option( self::name( $id ), null );
		if ( ! is_array( $old ) || 'resolved' === $old['state'] || 'expired' === $old['state'] ) { return false; }
		$fresh = array(); $seen = array(); $latest = 0;
		foreach ( $old['verification'] as $v ) { $latest = max( $latest, (int) ( $v['checked_at'] ?? 0 ) ); }
		foreach ( array_slice( (array) $observations, 0, 4 ) as $v ) {
			if ( ! is_array( $v ) || ! in_array( $v['url'] ?? '', $old['public_urls'], true ) || isset( $seen[ $v['url'] ] )
				|| ! in_array( $v['outcome'] ?? '', array( 'passed', 'failed', 'fatal', 'missing', 'inconclusive' ), true )
				|| ! is_int( $v['checked_at'] ?? null ) || $v['checked_at'] < max( $old['last_at'], $latest ) || $v['checked_at'] > time() + 300 ) { continue; }
			$seen[ $v['url'] ] = true; $fresh[] = $v;
		}
		if ( 'confirmed' !== self::decision( $fresh, $prior ) ) { return false; }
		$next = $old; $next['state'] = 'confirmed'; $next['verification'] = $fresh;
		$next['confirmed_at'] = time(); $next['reason'] = 'public_failure_confirmed'; $next['impact_revision'] = $old['revision']; $next['retry_at'] = time() + 600;
		if ( ! self::save( $id, $old, $next ) ) { return false; }
		self::schedule( $next ); self::queue_report(); return true;
	}
	public static function decision( $current, $prior, $complete = true, $last_at = 1 ) {
		$failed = false; $passed = $complete && count( $current ) > 0;
		foreach ( $current as $item ) {
			if ( 'fatal' === $item['outcome'] ) { return 'confirmed'; }
			if ( SiteAssure_Fatal_Assurance::missing_page( $item ) ) {
				$item = SiteAssure_Fatal_Assurance::with_missing_evidence( $item, $prior, $last_at );
				if ( SiteAssure_Fatal_Assurance::retired_page( $item, $last_at ) ) { continue; }
				$failed = true;
			}
			if ( 'passed' !== $item['outcome'] ) { $passed = false; }
			if ( SiteAssure_Fatal_Assurance::failure( $item ) ) {
				$failed = true;
				foreach ( $prior as $previous ) { if ( $previous['url'] === $item['url'] && SiteAssure_Fatal_Assurance::failure( $previous ) && $item['checked_at'] - $previous['checked_at'] >= self::DELAY ) { return 'confirmed'; } }
			}
		}
		return $failed ? 'pending' : ( $passed ? 'resolved' : 'inconclusive' );
	}
	public function apply_cloud_result( $payload ) {
		$ack = array_intersect_key( $payload, array_flip( array( 'operation', 'site_id', 'group_id', 'revision', 'decision_revision', 'update_completed_at' ) ) );
		if ( 'confirm_update_fatal' === ( $payload['operation'] ?? '' ) ) { return $ack + array( 'outcome' => 'superseded' ); }
		if ( 'confirm_fatal_impact' !== ( $payload['operation'] ?? '' ) || ! preg_match( '/^[a-f0-9]{40}$/D', $payload['group_id'] ?? '' ) || ! preg_match( '/^[a-f0-9]{40}$/D', $payload['revision'] ?? '' )
			|| ! preg_match( '/^[a-f0-9-]{36}$/D', $payload['decision_revision'] ?? '' ) || ! in_array( $payload['state'] ?? '', array( 'pending', 'inconclusive', 'confirmed', 'resolved', 'expired' ), true ) ) { return new WP_Error( 'fatal_impact_invalid', 'The fatal verification result is invalid.' ); }
		$id = $payload['group_id']; $old = get_option( self::name( $id ), null );
		if ( ! is_array( $old ) || $old['revision'] !== $payload['revision'] ) {
			if ( is_array( $old ) && 'confirmed' === $payload['state'] ) { $this->confirm_newer_occurrence( $id, $payload['verification'] ?? array(), $old['verification'] ); }
			return $ack + array( 'outcome' => 'superseded' );
		}
		if ( ( $old['decision_revision'] ?? '' ) === $payload['decision_revision'] ) { return $ack + array( 'outcome' => 'already_applied' ); }
		$effective = self::refresh_targets( $old );
		$targets = $effective['public_urls'];
		if ( isset( $payload['public_urls'] ) && is_array( $payload['public_urls'] ) && count( $payload['public_urls'] ) <= 4 ) {
			$public = array_filter( array_map( array( 'SiteAssure_Fatal_Assurance', 'public_url' ), $payload['public_urls'] ) );
			if ( count( $public ) !== count( $payload['public_urls'] ) ) { return new WP_Error( 'fatal_impact_targets_invalid', 'The public verification targets are invalid.' ); }
			$targets = array_values( array_unique( $public ) );
		}
		$verification = array(); $seen = array(); $latest = 0;
		foreach ( (array) $old['verification'] as $prior ) { $latest = max( $latest, (int) ( $prior['checked_at'] ?? 0 ) ); }
		foreach ( array_slice( (array) ( $payload['verification'] ?? array() ), 0, 4 ) as $item ) {
			if ( ! is_array( $item ) || ! in_array( $item['url'] ?? '', $targets, true ) || ! in_array( $item['outcome'] ?? '', array( 'passed', 'failed', 'fatal', 'missing', 'inconclusive' ), true )
				|| (int) ( $item['checked_at'] ?? 0 ) < $old['last_at'] || (int) $item['checked_at'] > time() + 300 ) { return new WP_Error( 'fatal_impact_evidence_invalid', 'The fatal verification evidence is stale or invalid.' ); }
			if ( isset( $seen[ $item['url'] ] ) ) { return new WP_Error( 'fatal_impact_duplicate_evidence', 'Duplicate public verification target.' ); }
			if ( (int) $item['checked_at'] < $latest ) { return $ack + array( 'outcome' => 'superseded' ); }
			$seen[ $item['url'] ] = true;
			$probe = array( 'url' => $item['url'], 'outcome' => $item['outcome'], 'checked_at' => (int) $item['checked_at'], 'http_status' => absint( $item['http_status'] ?? 0 ) );
			if ( isset( $item['prior_missing_at'] ) ) {
				$probe['prior_missing_at'] = $item['prior_missing_at'];
				if ( ! SiteAssure_Fatal_Assurance::retired_page( $probe, $old['last_at'] ) ) { return new WP_Error( 'fatal_impact_evidence_invalid', 'Invalid missing page evidence.' ); }
			}
			$verification[] = $probe;
		}
		$state = $payload['state'];
		if ( 'resolved' === $state && ! empty( $effective['public_scope_limited'] ) ) { return new WP_Error( 'fatal_impact_private_context', 'The original request cannot be verified anonymously.' ); }
		if ( 'resolved' === $state && ( ! $targets || count( $verification ) !== count( $targets ) || 'resolved' !== self::decision( $verification, array(), true, $old['last_at'] ) ) ) { return new WP_Error( 'fatal_impact_recovery_invalid', 'Public recovery is not verified.' ); }
		if ( 'expired' === $state && ( 'confirmed' === $old['state'] || $old['last_at'] > time() - DAY_IN_SECONDS ) ) { return new WP_Error( 'fatal_impact_expiry_invalid', 'The PHP error cannot be cleared yet.' ); }
		if ( 'confirmed' === $effective['state'] && ! in_array( $state, array( 'confirmed', 'resolved' ), true ) ) { return $ack + array( 'outcome' => 'superseded' ); }
		$next = $effective; $next['state'] = $state; $next['verification'] = $verification; $next['public_urls'] = $targets;
		$next['attempts'] = absint( $payload['attempts'] ?? 0 ); $next['retry_at'] = absint( $payload['retry_at'] ?? 0 );
		$next['reason'] = sanitize_key( $payload['reason'] ?? '' );
		if ( 'resolved' === $state && array_filter( $verification, array( 'SiteAssure_Fatal_Assurance', 'missing_page' ) ) ) {
			$next['reason'] = 'public_page_removed'; $next['retry_at'] = 0;
		}
		if ( 'confirmed' === $state ) { $next['confirmed_at'] = absint( $payload['confirmed_at'] ?? $old['confirmed_at'] ?? $old['last_at'] ); }
		if ( preg_match( '/^[a-f0-9]{40}$/D', $payload['impact_revision'] ?? '' ) ) { $next['impact_revision'] = $payload['impact_revision']; } $next['decision_revision'] = $payload['decision_revision'];
		if ( ! self::save( $id, $old, $next ) ) { return new WP_Error( 'fatal_impact_changed', 'A newer PHP error was recorded while verification was applied.' ); }
		self::queue_report(); return $ack + array( 'outcome' => 'applied' );
	}
	public static function filter_queued_alert( $alert ) {
		if ( in_array( $alert['source'] ?? '', array( 'fatal_error', 'protected_fatal_error', 'update_fatal_confirmed' ), true ) ) { return array(); }
		return (array) ( $alert['issues'] ?? array() );
	}
	public function publish() {
		$events = siteassure()->logger->get_events_by_type( 'fatal_error', 250 );
		$assessment = self::assessment( array_values( array_filter( $events, static function( $e ) { return SiteAssure_Fatal_Assurance::event_timestamp( $e ) >= time() - DAY_IN_SECONDS; } ) ) );
		$key = sha1( wp_json_encode( array( $assessment['status'], array_map( static function( $g ) { return array( $g['id'], $g['revision'], $g['state'], $g['reason'] ?? '', $g['update_context'] ?? array(), self::update_disposition( $g ) ); }, $assessment['details']['fatal_groups'] ) ) ) );
		if ( $key === get_option( 'siteassure_fatal_impact_published', '' ) ) { return; }
		$scan = $this->scanner->refresh_fatal_assurance();
		if ( empty( $scan['id'] ) ) { self::queue_report(); return; }
		update_option( 'siteassure_fatal_impact_published', $key, false );
		// Connected sites use normal incident deduplication; local scans use their existing issue-change notifier.
		if ( ! $this->cloud->is_reporting_active() ) {
			$this->notifier->maybe_send_scan_alert( $scan );
			if ( ! empty( $scan['changes']['resolved'] ) ) { $this->notifier->send_recovery_alert( $scan['changes']['resolved'], 'fatal_confirmation' ); }
		}
	}
}
