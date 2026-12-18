<?php
/** Confirmation of fatal errors observed during a known WordPress update. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class SiteAssure_Fatal_Assurance {
	const DELAY = 180;
	const WINDOW = 900;
	const MAX_ATTEMPTS = 3;
	private $scanner;
	private $notifier;
	private $cloud;
	private static $cloud_client;

	public function __construct( $scanner, $notifier, $cloud ) {
		$this->scanner = $scanner;
		$this->notifier = $notifier;
		$this->cloud = $cloud;
		self::$cloud_client = $cloud;
	}

	public function register() {
		add_action( 'siteassure_fatal_confirmation', array( $this, 'confirm' ), 10, 1 );
		add_action( 'siteassure_fatal_report', array( $this, 'publish' ) );
		add_action( 'wp_loaded', array( $this, 'ensure_followups' ), 99 );
	}

	/** Keep a bounded update history after the existing post-update snapshot is consumed. */
	public static function observe_update( $snapshot ) {
		if ( empty( $snapshot['fatal_update_id'] ) ) {
			$snapshot['fatal_update_id'] = sha1( wp_generate_uuid4() );
		}
		for ( $retry = 0; $retry < 3; ++$retry ) {
			$old = get_option( 'siteassure_fatal_update_windows', null ); $windows = is_array( $old ) ? $old : array();
			$start = absint( $snapshot['created_at'] );
			$previous_start = absint( $windows[ $snapshot['fatal_update_id'] ]['started_at'] ?? 0 );
			if ( $previous_start ) { $start = min( $start, $previous_start ); }
			$windows[ $snapshot['fatal_update_id'] ] = array(
				'id' => $snapshot['fatal_update_id'], 'started_at' => $start,
				'completed_at' => absint( isset( $snapshot['completed_at'] ) ? $snapshot['completed_at'] : 0 ),
			);
			$windows = array_filter( $windows, function( $window ) { return ! empty( $window['started_at'] ) && $window['started_at'] >= time() - DAY_IN_SECONDS; } );
			if ( self::save_option( 'siteassure_fatal_update_windows', $old, array_slice( $windows, -5, null, true ) ) ) { break; }
		}
		delete_transient( 'siteassure_fatal_followup_checked' );
		return $snapshot;
	}

	/** Adopt an actual upgrader snapshot left by the previous plugin version. */
	public static function retain_update_snapshot( $previous_version = null ) {
		$old = get_option( 'siteassure_pending_update_snapshot', null );
		if ( ! is_array( $old ) ) { return; }
		$start = absint( $old['created_at'] ?? 0 );
		$end = absint( $old['completed_at'] ?? 0 );
		if ( ! $start || $start > time() || $start < time() - DAY_IN_SECONDS || ( $end && ( $end < $start || $end > time() ) ) ) { return; }
		$previous_version = null === $previous_version ? (string) get_option( 'siteassure_version', '0.0.0' ) : $previous_version;
		$self_replacement = '0.0.0' !== $previous_version && version_compare( $previous_version, SITEASSURE_VERSION, '<' )
			&& $start >= time() - self::WINDOW
			&& defined( 'SITEASSURE_BASENAME' ) && in_array( SITEASSURE_BASENAME, (array) ( $old['active_plugins'] ?? array() ), true );
		$reliable = ! empty( $old['fatal_update_confirmable'] );
		foreach ( (array) ( $old['operations'] ?? array() ) as $operation ) {
			if ( ! is_array( $operation ) || ! in_array( $operation['type'] ?? '', array( 'plugin', 'theme', 'core' ), true ) ) { continue; }
			$plugins = (array) ( $operation['plugins'] ?? array() );
			if ( ! empty( $operation['plugin'] ) ) { $plugins[] = $operation['plugin']; }
			$own_install = $self_replacement && 'plugin' === $operation['type'] && 'install' === ( $operation['action'] ?? '' )
				&& ( ! $plugins || in_array( SITEASSURE_BASENAME, $plugins, true ) );
			if ( 'update' === ( $operation['action'] ?? '' ) || $own_install ) { $reliable = true; }
		}
		if ( ! $reliable ) { return; }
		$snapshot = $old;
		$snapshot['fatal_update_confirmable'] = true;
		if ( empty( $snapshot['fatal_update_id'] ) ) { $snapshot['fatal_update_id'] = sha1( 'legacy-upgrader|' . $start ); }
		if ( $snapshot !== $old && ! self::save_option( 'siteassure_pending_update_snapshot', $old, $snapshot ) ) { return; }
		$windows = (array) get_option( 'siteassure_fatal_update_windows', array() );
		$known = $windows[ $snapshot['fatal_update_id'] ] ?? null;
		// Importing old evidence must not reset an already recorded completion.
		if ( ! is_array( $known ) || $end > absint( $known['completed_at'] ?? 0 ) ) { self::observe_update( $snapshot ); }
		update_option( 'siteassure_fatal_monitor_until', max( absint( get_option( 'siteassure_fatal_monitor_until', 0 ) ), $start + DAY_IN_SECONDS ), false );
	}

	/** Runtime change identity is retained independently of the post-update scan. */
	public static function update_context( $at, $known_id = '' ) {
		$windows = (array) get_option( 'siteassure_fatal_update_windows', array() );
		foreach ( array_reverse( $windows, true ) as $window ) {
			$start = absint( $window['started_at'] ?? 0 ); $end = absint( $window['completed_at'] ?? 0 );
			if ( ! preg_match( '/^[a-f0-9]{40}$/D', $window['id'] ?? '' ) || ! $start || $start > $at || $start < time() - DAY_IN_SECONDS
				|| ( $end && ( $end < $start || $end > time() ) ) ) { continue; }
			if ( $known_id ? $window['id'] !== $known_id : $at > ( $end ? $end + self::DELAY : $start + self::WINDOW ) ) { continue; }
			return array( 'id' => $window['id'], 'started_at' => $start, 'completed_at' => $end, 'first_at' => (int) $at );
		}
		return array();
	}

	/** Event rows use the WordPress timezone; upgrader windows use UTC epochs. */
	public static function event_timestamp( $event ) {
		$value = $event['created_at'] ?? '';
		if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value ) ) { return 0; }
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, wp_timezone() );
		return $date && $date->format( 'Y-m-d H:i:s' ) === $value ? $date->getTimestamp() : 0;
	}

	/** Attach confirmation in memory, retaining the original historical event. */
	public static function reconcile_events( $events ) {
		self::retain_update_snapshot();
		$windows = (array) get_option( 'siteassure_fatal_update_windows', array() );
		$ordered = $events;
		usort( $ordered, function( $a, $b ) { return self::event_timestamp( $a ) <=> self::event_timestamp( $b ); } );
		$contexts = array();
		foreach ( $ordered as $event ) {
			$event_id = absint( $event['id'] ?? 0 );
			$at = self::event_timestamp( $event );
			if ( ! $event_id || 'fatal_error' !== ( $event['event_type'] ?? '' ) || ! empty( $event['context']['update_group_id'] )
				|| ! $at || $at < time() - DAY_IN_SECONDS || $at > time() ) { continue; }
			$file = $event['context']['file'] ?? '';
			$message = $event['message'] ?? '';
			if ( ! is_string( $file ) || ! $file || ! is_string( $message ) || ! $message ) { continue; }
			$signature = SiteAssure_Utils::fingerprint( array( $file, absint( $event['context']['line'] ?? 0 ), preg_split( '/\s+Stack trace:/i', $message, 2 )[0] ) );
			foreach ( array_reverse( $windows, true ) as $window ) {
				$start = absint( $window['started_at'] ?? 0 ); $end = absint( $window['completed_at'] ?? 0 );
				if ( ! $start || $start > $at || $start < time() - DAY_IN_SECONDS ) { continue; }
				$id = sha1( $window['id'] . '|' . $signature );
				$initial = get_option( self::option_name( $id ), null );
				if ( $at > ( $end ? $end + self::DELAY : $start + self::WINDOW ) && ! is_array( $initial ) ) { continue; }
				for ( $retry = 0; $retry < 3; ++$retry ) {
					$old = get_option( self::option_name( $id ), null );
					$group = is_array( $old ) ? $old : array(
						'id' => $id, 'update_id' => $window['id'], 'fingerprint' => $signature,
						'update_started_at' => $start, 'update_completed_at' => $end,
						'first_at' => $at, 'last_at' => $at, 'count' => 0, 'state' => 'pending', 'attempts' => 0,
						'public_urls' => self::targets( '' ), 'verification' => array(),
					);
					$seen = (array) ( $group['reconciled_event_ids'] ?? array() );
					if ( ! in_array( $event_id, $seen, true ) ) {
						$group['reconciled_event_ids'] = array_merge( $seen, array( $event_id ) );
						$group['count'] = absint( $group['count'] ) + 1;
						$group['first_at'] = min( $at, $group['first_at'] ); $group['last_at'] = max( $at, $group['last_at'] );
						$group['revision'] = sha1( wp_generate_uuid4() );
						$group['update_completed_at'] = $end; $group['confirm_after'] = $end ? $end + self::DELAY : 0;
						if ( $group['count'] > 1 && $end && $group['last_at'] >= $group['confirm_after'] ) {
							$group['state'] = 'confirmed'; $group['reason'] = 'fatal_recurred_after_update';
						} elseif ( 'confirmed' !== $group['state'] ) { $group['state'] = 'pending'; }
						$group['retry_at'] = $group['confirm_after'] ? $group['confirm_after'] : $start + self::WINDOW + self::DELAY;
						if ( ! self::save( $id, $old, $group ) ) { continue; }
						update_option( 'siteassure_fatal_monitor_until', time() + DAY_IN_SECONDS, false );
						self::schedule( $group );
						if ( ! wp_next_scheduled( 'siteassure_fatal_report' ) ) { wp_schedule_single_event( time() + 1, 'siteassure_fatal_report' ); }
					}
					$contexts[ $event_id ] = array( 'update_group_id' => $id, 'occurrence_revision' => $group['revision'], 'occurrence_count' => $group['count'], 'confirmation_state' => $group['state'], 'reconciled_from_update_record' => true );
					break;
				}
				if ( isset( $contexts[ $event_id ] ) ) { break; }
			}
		}
		foreach ( $events as &$event ) {
			if ( isset( $contexts[ absint( $event['id'] ?? 0 ) ] ) ) { $event['context'] = array_merge( (array) ( $event['context'] ?? array() ), $contexts[ absint( $event['id'] ) ] ); }
		}
		unset( $event );
		return $events;
	}

	/** Run before the version marker advances on the first replacement request. */
	public function reconcile_upgrade( $previous_version ) {
		self::retain_update_snapshot( $previous_version );
		self::reconcile_events( siteassure()->logger->get_events( 100, 'critical' ) );
	}

	/** Replace an exact old queued alert with the group's confirmation policy. */
	public static function filter_queued_alert( $alert ) {
		$issues = (array) ( $alert['issues'] ?? array() );
		if ( ! in_array( $alert['source'] ?? '', array( 'fatal_error', 'protected_fatal_error' ), true ) || empty( $alert['created_at'] ) ) { return $issues; }
		$events = self::reconcile_events( siteassure()->logger->get_events( 100, 'critical' ) );
		$groups = self::groups( $events );
		return array_values( array_filter( $issues, function( $issue ) use ( $alert, $events, $groups ) {
			if ( ! is_array( $issue ) ) { return true; }
			$matched = false;
			foreach ( $events as $event ) {
				if ( 'fatal_error' !== ( $event['event_type'] ?? '' ) || ( $issue['message'] ?? '' ) !== ( $event['message'] ?? '' ) || abs( self::event_timestamp( $event ) - absint( $alert['created_at'] ) ) > 2 ) { continue; }
				$group_id = $event['context']['update_group_id'] ?? '';
				if ( ! isset( $groups[ $group_id ] ) ) { return true; }
				// A confirmed group queues its own alert once; keeping the old raw
				// occurrence here would send a second email for the same failure.
				$matched = true;
			}
			return ! $matched;
		} ) );
	}

	private static function option_name( $id ) { return 'siteassure_update_fatal_' . $id; }

	/** Atomic group writes prevent a clean check from overwriting a concurrent fatal. */
	private static function save( $id, $expected, $replacement ) {
		return self::save_option( self::option_name( $id ), $expected, $replacement );
	}

	public static function save_option( $name, $expected, $replacement ) {
		global $wpdb;
		if ( null === $expected ) { return add_option( $name, $replacement, '', false ); }
		$changed = $wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND BINARY option_value=BINARY %s",
			maybe_serialize( $replacement ), $name, maybe_serialize( $expected )
		) );
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return 1 === (int) $changed;
	}

	/** Only side-effect-free public GET paths can become verification targets. */
	public static function public_url( $url ) {
		$url = SiteAssure_Utils::sanitize_form_monitor_url( $url );
		$parts = $url ? wp_parse_url( $url ) : array();
		$path = isset( $parts['path'] ) ? $parts['path'] : '/';
		$path = strtolower( rawurldecode( rawurldecode( $path ) ) );
		if ( ! $url || ! empty( $parts['query'] ) || preg_match( '~/(?:wp-admin|wp-json)(?:/|$)|/(?:wp-login|wp-cron|xmlrpc)\.php|\.php(?:/|$)|\\\\~i', $path ) ) { return ''; }
		$policy = self::public_probe_policy();
		$framed = '/' . trim( $path, '/' ) . '/';
		foreach ( array_merge( $policy['private_endpoints'], $policy['private_page_paths'] ) as $private ) {
			if ( false !== strpos( $framed, '/' . strtolower( trim( rawurldecode( $private ), '/' ) ) . '/' ) ) { return ''; }
		}
		return preg_replace( '/#.*$/', '', $url );
	}

	/** Carry native WooCommerce settings to the cloud, including custom endpoints. */
	public static function public_probe_policy() {
		$keys = array( 'order-received', 'order-pay', 'view-order', 'edit-account', 'edit-address', 'payment-methods', 'add-payment-method', 'delete-payment-method', 'set-default-payment-method', 'customer-logout', 'lost-password' );
		$endpoints = array_merge( $keys, array( 'pay-for-order', 'my-account', 'myaccount', 'reset-password' ) );
		$options = array( 'woocommerce_checkout_pay_endpoint', 'woocommerce_checkout_order_received_endpoint', 'woocommerce_logout_endpoint' );
		foreach ( $keys as $key ) { $options[] = 'woocommerce_myaccount_' . str_replace( '-', '_', $key ) . '_endpoint'; }
		foreach ( $options as $option ) {
			$value = get_option( $option, '' );
			if ( is_string( $value ) && $value ) { $endpoints[] = $value; }
		}
		try { if ( function_exists( 'WC' ) ) {
			$wc = WC();
			if ( is_object( $wc ) && isset( $wc->query ) && is_callable( array( $wc->query, 'get_query_vars' ) ) ) {
				foreach ( (array) $wc->query->get_query_vars() as $key => $value ) { if ( in_array( $key, $keys, true ) && is_string( $value ) && $value ) { $endpoints[] = $value; } }
			}
		} } catch ( Throwable $error ) { /* WooCommerce may be partially loaded during an update fatal. */ }
		$paths = array();
		try { if ( function_exists( 'wc_get_page_permalink' ) ) {
			$account = wc_get_page_permalink( 'myaccount' );
			$path = is_string( $account ) ? wp_parse_url( $account, PHP_URL_PATH ) : '';
			if ( is_string( $path ) && trim( $path, '/' ) ) { $paths[] = trim( $path, '/' ); }
		} } catch ( Throwable $error ) { /* Retain default and option-based endpoint guards. */ }
		$clean = static function( $values ) {
			return array_slice( array_values( array_unique( array_filter( $values, static function( $v ) { return is_string( $v ) && strlen( $v ) <= 200 && ! preg_match( '/[?#\\\\\x00-\x20]/', $v ); } ) ) ), 0, 40 );
		};
		return array( 'private_endpoints' => $clean( $endpoints ), 'private_page_paths' => $clean( $paths ) );
	}

	/** Verify a short-lived probe signature; public query markers alone grant no exemption. */
	public static function is_verification_request( $cloud = null ) {
		$nonce = $_GET['_siteassure_fatal'] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- HMAC verified below.
		$site = $_SERVER['HTTP_X_SITEASSURE_FATAL_SITE'] ?? '';
		$stamp = $_SERVER['HTTP_X_SITEASSURE_FATAL_TIME'] ?? '';
		$signature = $_SERVER['HTTP_X_SITEASSURE_FATAL_SIGNATURE'] ?? '';
		$uri = $_SERVER['REQUEST_URI'] ?? '';
		if ( 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! is_string( $nonce ) || ! preg_match( '/^[a-zA-Z0-9-]{12,64}$/D', $nonce )
			|| ! is_string( $site ) || ! is_string( $stamp ) || ! preg_match( '/^[0-9]{1,12}$/D', $stamp ) || abs( time() - (int) $stamp ) > 300
			|| ! is_string( $signature ) || ! preg_match( '/^[a-f0-9]{64}$/D', $signature ) || ! is_string( $uri ) ) { return false; }
		if ( 'local' === $site && function_exists( 'wp_salt' ) ) { $secret = wp_salt( 'auth' ); }
		else {
			$connection = $cloud && is_callable( array( $cloud, 'get_connection' ) ) ? $cloud->get_connection() : array();
			if ( empty( $connection['site_id'] ) || $site !== $connection['site_id'] || empty( $connection['site_secret'] ) ) { return false; }
			$secret = $connection['site_secret'];
		}
		return hash_equals( hash_hmac( 'sha256', implode( "\n", array( 'fatal-probe-v1', $site, $stamp, $nonce, $uri ) ), $secret ), $signature );
	}

	private static function targets( $affected ) {
		$urls = array( $affected, home_url( '/' ) );
		$settings = SiteAssure_Utils::get_settings();
		foreach ( (array) $settings['critical_pages'] as $page ) { if ( is_array( $page ) && ! empty( $page['url'] ) ) { $urls[] = $page['url']; } }
		return array_slice( array_values( array_unique( array_filter( array_map( array( __CLASS__, 'public_url' ), $urls ) ) ) ), 0, 12 );
	}

	/** Return confirmation context, or an empty array for ordinary fatal handling. */
	public static function capture( $signature ) {
		self::retain_update_snapshot();
		$now = time();
		$windows = (array) get_option( 'siteassure_fatal_update_windows', array() );
		foreach ( array_reverse( $windows, true ) as $window ) {
			$start = absint( $window['started_at'] ); $end = absint( $window['completed_at'] );
			if ( $start > $now || $start < $now - DAY_IN_SECONDS ) { continue; }
			$id = sha1( $window['id'] . '|' . $signature );
			$initial = get_option( self::option_name( $id ), null );
			$in_window = $end ? $now <= $end + self::DELAY : $now <= $start + self::WINDOW;
			if ( ! $in_window && ! is_array( $initial ) ) { continue; }
			for ( $retry = 0; $retry < 3; ++$retry ) {
				$old = get_option( self::option_name( $id ), null );
				$affected = '';
				$request_method = isset( $_SERVER['REQUEST_METHOD'] ) && is_scalar( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
				$request_uri = isset( $_SERVER['REQUEST_URI'] ) && is_scalar( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
				if ( 'GET' === $request_method && $request_uri && '/' === substr( $request_uri, 0, 1 ) ) {
					$origin = wp_parse_url( home_url( '/' ) );
					$origin_url = $origin['scheme'] . '://' . $origin['host'] . ( isset( $origin['port'] ) ? ':' . $origin['port'] : '' );
					$affected = self::public_url( $origin_url . $request_uri );
				}
				$group = is_array( $old ) ? $old : array(
					'id' => $id, 'update_id' => $window['id'], 'fingerprint' => $signature,
					'update_started_at' => $start, 'update_completed_at' => $end,
					'first_at' => $now, 'count' => 0, 'state' => 'pending', 'attempts' => 0,
					'public_urls' => self::targets( $affected ), 'verification' => array(),
				);
				$group['count'] = absint( $group['count'] ) + 1;
				$group['last_at'] = $now;
				$group['revision'] = sha1( wp_generate_uuid4() );
				$group['update_completed_at'] = $end;
				$group['confirm_after'] = $end ? $end + self::DELAY : 0;
				if ( $affected ) { $group['public_urls'] = array_slice( array_values( array_unique( array_merge( array( $affected ), $group['public_urls'] ) ) ), 0, 12 ); }
				if ( $group['count'] > 1 && $end && $now >= $group['confirm_after'] ) {
					$group['state'] = 'confirmed'; $group['reason'] = 'fatal_recurred_after_update';
				} elseif ( 'confirmed' !== $group['state'] ) { $group['state'] = 'pending'; }
				$group['retry_at'] = $group['confirm_after'] ? $group['confirm_after'] : $start + self::WINDOW + self::DELAY;
				if ( ! self::save( $id, $old, $group ) ) { continue; }
				update_option( 'siteassure_fatal_monitor_until', $now + DAY_IN_SECONDS, false );
				delete_transient( 'siteassure_fatal_followup_checked' );
				self::schedule( $group );
				if ( ! wp_next_scheduled( 'siteassure_fatal_report' ) ) { wp_schedule_single_event( $now + 5, 'siteassure_fatal_report' ); }
				return array( 'update_group_id' => $id, 'occurrence_revision' => $group['revision'], 'occurrence_count' => $group['count'], 'confirmation_state' => $group['state'] );
			}
			// Failure to persist the confirmation evidence must retain ordinary alerts.
			return array();
		}
		return array();
	}

	private static function schedule( $group ) {
		if ( self::$cloud_client && self::$cloud_client->is_reporting_active() ) { return; }
		if ( in_array( $group['state'], array( 'resolved', 'confirmed' ), true ) || $group['attempts'] >= self::MAX_ATTEMPTS ) { return; }
		$args = array( $group['id'] );
		$when = max( time() + 1, absint( $group['retry_at'] ) );
		$scheduled = wp_next_scheduled( 'siteassure_fatal_confirmation', $args );
		if ( $scheduled && $scheduled > $when ) { wp_clear_scheduled_hook( 'siteassure_fatal_confirmation', $args ); $scheduled = false; }
		if ( ! $scheduled ) { wp_schedule_single_event( $when, 'siteassure_fatal_confirmation', $args ); }
	}

	public static function groups( $events ) {
		$events = self::reconcile_events( $events );
		$groups = array();
		foreach ( $events as $event ) {
			$id = isset( $event['context']['update_group_id'] ) ? $event['context']['update_group_id'] : '';
			if ( ! preg_match( '/^[a-f0-9]{40}$/', $id ) ) { continue; }
			$group = get_option( self::option_name( $id ), null );
			if ( is_array( $group ) ) {
				$windows = (array) get_option( 'siteassure_fatal_update_windows', array() );
				if ( isset( $windows[ $group['update_id'] ] ) ) {
					$group['update_completed_at'] = absint( $windows[ $group['update_id'] ]['completed_at'] );
					$group['confirm_after'] = $group['update_completed_at'] ? $group['update_completed_at'] + self::DELAY : 0;
					if ( $group['confirm_after'] && ! $group['attempts'] ) { $group['retry_at'] = $group['confirm_after']; }
				}
				$groups[ $id ] = $group;
			}
		}
		return $groups;
	}

	public function ensure_followups() {
		self::retain_update_snapshot();
		if ( absint( get_option( 'siteassure_fatal_monitor_until', 0 ) ) < time() || get_transient( 'siteassure_fatal_followup_checked' ) ) { return; }
		set_transient( 'siteassure_fatal_followup_checked', 1, MINUTE_IN_SECONDS );
		$events = self::reconcile_events( siteassure()->logger->get_events( 100, 'critical' ) );
		$groups = self::groups( $events );
		foreach ( $groups as $group ) { self::schedule( $group ); }
		// Publish metadata only. Public probes never block a visitor's request.
		if ( $groups && sha1( wp_json_encode( $groups ) ) !== get_option( 'siteassure_fatal_published_revision', '' ) ) {
			if ( ! wp_next_scheduled( 'siteassure_fatal_report' ) ) { wp_schedule_single_event( time() + 1, 'siteassure_fatal_report' ); }
		}
	}

	/** Expired groups are historical activity, not permanent WordPress options. */
	public static function cleanup() {
		global $wpdb;
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id LIMIT 50", $wpdb->esc_like( 'siteassure_update_fatal_' ) . '%' ) );
		foreach ( (array) $names as $name ) {
			$group = get_option( $name, array() );
			if ( empty( $group['last_at'] ) || $group['last_at'] < time() - 2 * DAY_IN_SECONDS ) { delete_option( $name ); }
		}
	}

	/** Follow only public same-site redirects, with a fresh cache bypass each time. */
	public static function public_response( $url, $deadline ) {
		for ( $redirect = 0; $redirect <= 5; ++$redirect ) {
			$url = self::public_url( $url );
			if ( ! $url ) { return new WP_Error( 'fatal_target_private', 'This request cannot be verified anonymously.' ); }
			$remaining = $deadline - microtime( true );
			if ( $remaining < 1 ) { return new WP_Error( 'fatal_verification_timeout', 'The public verification time budget was exhausted.' ); }
			$nonce = wp_generate_password( 24, false, false ); $stamp = (string) time();
			$target = add_query_arg( '_siteassure_fatal', $nonce, $url ); $parts = wp_parse_url( $target );
			$headers = array( 'Cache-Control' => 'no-cache, no-store, max-age=0', 'Pragma' => 'no-cache' );
			if ( function_exists( 'wp_salt' ) ) {
				$headers['X-SiteAssure-Fatal-Site'] = 'local'; $headers['X-SiteAssure-Fatal-Time'] = $stamp;
				$headers['X-SiteAssure-Fatal-Signature'] = hash_hmac( 'sha256', implode( "\n", array( 'fatal-probe-v1', 'local', $stamp, $nonce, ( $parts['path'] ?? '/' ) . '?' . $parts['query'] ) ), wp_salt( 'auth' ) );
			}
			$response = wp_safe_remote_get( $target, array(
				'timeout' => min( 8, $remaining ), 'redirection' => 0, 'limit_response_size' => 200000,
				'user-agent' => SiteAssure_Utils::monitoring_user_agent(),
				'headers' => $headers,
			) );
			if ( is_wp_error( $response ) || ! in_array( (int) wp_remote_retrieve_response_code( $response ), array( 301, 302, 303, 307, 308 ), true ) ) { return $response; }
			$location = wp_remote_retrieve_header( $response, 'location' );
			if ( ! $location || $redirect === 5 ) { return new WP_Error( 'fatal_redirect_inconclusive', 'The page redirect could not be verified.' ); }
			$next = WP_Http::make_absolute_url( $location, $url );
			$next = remove_query_arg( '_siteassure_fatal', $next );
			$parts = wp_parse_url( $next );
			if ( isset( $parts['query'] ) ) { return new WP_Error( 'fatal_redirect_inconclusive', 'The page redirected to a protected or unverified location.' ); }
			$url = self::public_url( $next );
			if ( ! $url ) { return new WP_Error( 'fatal_redirect_inconclusive', 'The page redirected away from its public website.' ); }
		}
		return new WP_Error( 'fatal_redirect_inconclusive', 'The page redirect could not be verified.' );
	}

	/** Old releases labelled missing pages as failed. Explicit fatal evidence takes precedence. */
	public static function missing_page( $probe ) {
		return in_array( $probe['outcome'] ?? '', array( 'missing', 'failed' ), true )
			&& in_array( (int) ( $probe['http_status'] ?? 0 ), array( 404, 410 ), true );
	}

	public static function failure( $probe ) {
		return in_array( $probe['outcome'] ?? '', array( 'fatal', 'failed' ), true ) && ! self::missing_page( $probe );
	}

	public static function with_missing_evidence( $item, $prior, $last_at ) {
		if ( self::missing_page( $item ) ) {
			$item['outcome'] = 'missing';
			foreach ( $prior as $old ) {
				if ( $old['url'] === $item['url'] && self::missing_page( $old ) && $old['checked_at'] >= $last_at && $item['checked_at'] - $old['checked_at'] >= self::DELAY ) {
					$item['prior_missing_at'] = $old['checked_at'];
					break;
				}
			}
		}
		return $item;
	}

	public static function retired_page( $item, $last_at ) {
		return self::missing_page( $item ) && is_int( $item['prior_missing_at'] ?? null )
			&& $item['prior_missing_at'] >= $last_at && $item['checked_at'] - $item['prior_missing_at'] >= self::DELAY;
	}

	/** Shared response policy: challenges are inconclusive, explicit fatal pages fail. */
	public static function response_outcome( $code, $body, $blocked = false ) {
		if ( $blocked || in_array( $code, array( 0, 401, 403, 429, 503 ), true ) && ( 503 !== $code || preg_match( '/maintenance|briefly unavailable for scheduled maintenance/i', $body ) ) ) { return 'inconclusive'; }
		$visible = wp_strip_all_tags( preg_replace( '~<(?:script|style)\b[^>]*>.*?</(?:script|style)>~is', '', $body ) );
		$error_page = preg_match( '/\bid=["\']error-page["\']|\bclass=["\'][^"\']*\bwp-die-message\b/i', $body );
		$fatal_text = preg_match( '/(?:Fatal error\s*:|Uncaught (?:Error|TypeError|Exception)\s*:|There has been a critical error on this website)/i', $visible );
		$raw_fatal = preg_match( '/^\s*(?:PHP\s+)?(?:Fatal error\s*:\s*Uncaught|Uncaught (?:Error|TypeError|Exception)\s*:)/i', substr( $visible, 0, 1000 ) );
		if ( $fatal_text && ( $code >= 500 || $error_page || $raw_fatal || preg_match( '/^\s*There has been a critical error on this website\b/i', $visible ) ) ) { return 'fatal'; }
		if ( 404 === $code || 410 === $code ) { return 'missing'; }
		if ( $error_page || $code >= 500 ) { return 'failed'; }
		return $code >= 200 && $code < 300 && trim( $body ) ? 'passed' : 'inconclusive';
	}

	public function confirm( $id ) {
		$old = get_option( self::option_name( $id ), null );
		if ( ! is_array( $old ) || in_array( $old['state'], array( 'resolved', 'confirmed' ), true ) || $old['attempts'] >= self::MAX_ATTEMPTS ) { return; }
		$groups = self::groups( array( array( 'context' => array( 'update_group_id' => $id ) ) ) );
		$group = $groups[ $id ];
		$due = $group['confirm_after'];
		if ( ! $due || time() < $due || time() < absint( $group['retry_at'] ) ) {
			$group['retry_at'] = $due ? $due : time() + HOUR_IN_SECONDS;
			if ( ! $due ) { $group['state'] = 'inconclusive'; ++$group['attempts']; $group['reason'] = 'update_completion_unverified'; }
			if ( self::save( $id, $old, $group ) ) { self::schedule( $group ); }
			$this->publish(); return;
		}
		if ( $this->cloud->is_reporting_active() ) { $this->publish(); return; }
		$verification = array(); $failed = false; $removed = false; $blocked = false; $confirmed = false; $started = microtime( true );
		foreach ( $group['public_urls'] as $url ) {
			if ( microtime( true ) - $started > 20 ) { $blocked = true; break; }
			$url = self::public_url( $url );
			if ( ! $url ) { $blocked = true; continue; }
			$response = self::public_response( $url, $started + 20 );
			$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$body = is_wp_error( $response ) ? '' : (string) wp_remote_retrieve_body( $response );
			$headers = is_wp_error( $response ) ? array() : wp_remote_retrieve_headers( $response );
			$challenge = $this->scanner->fatal_verification_access_blocked( $code, $headers, $body );
			$outcome = self::response_outcome( $code, $body, $challenge );
			$item = array( 'url' => $url, 'http_status' => $code, 'outcome' => $outcome, 'checked_at' => time() );
			$item = self::with_missing_evidence( $item, $group['verification'], $group['last_at'] );
			$verification[] = $item;
			if ( self::missing_page( $item ) ) {
				if ( self::retired_page( $item, $group['last_at'] ) ) { $removed = true; }
				else { $failed = true; }
			}
			if ( 'fatal' === $outcome ) { $confirmed = true; }
			if ( 'failed' === $outcome ) {
				$failed = true;
				foreach ( $group['verification'] as $prior ) {
					if ( $prior['url'] === $url && self::failure( $prior ) && time() - $prior['checked_at'] >= self::DELAY ) { $confirmed = true; }
				}
			}
			if ( 'inconclusive' === $outcome ) { $blocked = true; }
		}
		++$group['attempts']; $group['verification'] = $verification;
		$group['state'] = $confirmed ? 'confirmed' : ( $failed ? 'pending' : ( $blocked || ! $verification ? 'inconclusive' : 'resolved' ) );
		$group['reason'] = $confirmed ? 'public_failure_confirmed' : ( 'resolved' === $group['state'] ? ( $removed ? 'public_page_removed' : 'public_pages_passed' ) : 'public_verification_incomplete' );
		$group['retry_at'] = time() + ( $failed ? self::DELAY : HOUR_IN_SECONDS );
		$windows = (array) get_option( 'siteassure_fatal_update_windows', array() );
		$current_end = absint( $windows[ $group['update_id'] ]['completed_at'] ?? 0 );
		if ( $current_end !== $group['update_completed_at'] ) {
			$group['state'] = 'pending'; $group['attempts'] = 0; $group['verification'] = array();
			$group['update_completed_at'] = $current_end; $group['confirm_after'] = $current_end ? $current_end + self::DELAY : 0;
			$group['retry_at'] = $group['confirm_after'] ? $group['confirm_after'] : time() + HOUR_IN_SECONDS;
			$group['reason'] = 'update_settling_period_extended';
		}
		if ( self::save( $id, $old, $group ) ) { self::schedule( $group ); }
		$this->publish();
	}

	/** Authenticated cloud results are revision-specific and cannot erase a newer fatal. */
	public function apply_cloud_result( $payload ) {
		$id = isset( $payload['group_id'] ) ? $payload['group_id'] : '';
		if ( 'confirm_update_fatal' !== ( $payload['operation'] ?? '' ) || ! preg_match( '/^[a-f0-9]{40}$/', $id )
			|| ! preg_match( '/^[a-f0-9]{40}$/', $payload['revision'] ?? '' )
			|| ! preg_match( '/^[a-f0-9-]{36}$/', $payload['decision_revision'] ?? '' )
			|| ! is_int( $payload['attempts'] ?? null ) || $payload['attempts'] < 1 || $payload['attempts'] > self::MAX_ATTEMPTS
			|| ! in_array( $payload['state'] ?? '', array( 'resolved', 'confirmed', 'inconclusive', 'pending' ), true ) ) { return new WP_Error( 'fatal_confirmation_invalid', __( 'The fatal confirmation result is invalid.', 'site-assurance' ) ); }
		$result = array_intersect_key( $payload, array_flip( array( 'operation', 'site_id', 'group_id', 'revision', 'decision_revision', 'update_completed_at' ) ) );
		$old = get_option( self::option_name( $id ), null );
		if ( ! is_array( $old ) ) { $result['outcome'] = 'not_pending'; return $result; }
		$windows = (array) get_option( 'siteassure_fatal_update_windows', array() );
		$current_end = absint( $windows[ $old['update_id'] ]['completed_at'] ?? ( $old['update_completed_at'] ?? 0 ) );
		if ( $current_end !== ( $payload['update_completed_at'] ?? null ) ) { $result['outcome'] = 'superseded'; return $result; }
		if ( in_array( $payload['state'], array( 'resolved', 'confirmed' ), true ) ) {
			$verification = $payload['verification'] ?? array();
			$due = absint( $old['confirm_after'] ?? 0 );
			$windows = (array) get_option( 'siteassure_fatal_update_windows', array() );
			if ( isset( $windows[ $old['update_id'] ]['completed_at'] ) ) { $due = absint( $windows[ $old['update_id'] ]['completed_at'] ) + self::DELAY; }
			if ( ! $due || ! is_array( $verification ) || ! $verification ) { return new WP_Error( 'fatal_confirmation_unverified', 'The public confirmation evidence is incomplete.' ); }
			foreach ( $verification as $item ) {
				if ( ! is_array( $item ) || empty( $item['checked_at'] ) || $item['checked_at'] < $due || $item['checked_at'] > time() + 300 ) { return new WP_Error( 'fatal_confirmation_unverified', 'The public checks did not run after the update settling period.' ); }
			}
		}
		if ( $old['revision'] !== ( $payload['revision'] ?? '' ) || 'confirmed' === $old['state'] && 'confirmed' !== $payload['state'] ) { $result['outcome'] = 'superseded'; return $result; }
		if ( ( $old['decision_revision'] ?? '' ) === ( $payload['decision_revision'] ?? '' ) ) { $result['outcome'] = 'already_applied'; return $result; }
		$next = $old; $next['state'] = $payload['state'];
		$next['decision_revision'] = $payload['decision_revision']; $next['reason'] = $payload['reason'] ?? '';
		$next['attempts'] = min( self::MAX_ATTEMPTS, absint( $payload['attempts'] ?? 0 ) );
		$next['retry_at'] = absint( $payload['retry_at'] ?? 0 );
		$next['verification'] = is_array( $payload['verification'] ?? null ) ? array_slice( $payload['verification'], 0, 12 ) : array();
		if ( ! self::save( $id, $old, $next ) ) { return new WP_Error( 'fatal_confirmation_conflict', __( 'A new fatal occurrence arrived during confirmation. Retry this result.', 'site-assurance' ) ); }
		delete_transient( 'siteassure_fatal_followup_checked' );
		$result['outcome'] = 'applied';
		if ( ! wp_next_scheduled( 'siteassure_fatal_report' ) ) { wp_schedule_single_event( time() + 1, 'siteassure_fatal_report' ); }
		return $result;
	}

	public function publish() {
		$groups = self::groups( siteassure()->logger->get_events( 100, 'critical' ) );
		if ( sha1( wp_json_encode( $groups ) ) === get_option( 'siteassure_fatal_published_revision', '' ) ) { return; }
		$scan = $this->scanner->refresh_fatal_assurance();
		$needs_alert = false;
		foreach ( $groups as $group ) {
			if ( 'confirmed' === $group['state'] && empty( $group['alert_queued'] ) ) {
				$old = get_option( self::option_name( $group['id'] ), null );
				if ( is_array( $old ) && $old['revision'] === $group['revision'] ) {
					$next = $old; $next['alert_queued'] = true;
					if ( self::save( $group['id'], $old, $next ) ) { $needs_alert = true; }
				}
			}
		}
		foreach ( (array) ( $scan['changes']['new'] ?? array() ) as $check ) {
			if ( $needs_alert && 'recent_fatal_errors' === $check['id'] && 'critical' === $check['status'] ) { $this->notifier->queue_immediate_alert( __( 'Fatal PHP error confirmed', 'site-assurance' ), array( $check ), 'fatal_error' ); }
		}
		update_option( 'siteassure_fatal_published_revision', sha1( wp_json_encode( self::groups( self::reconcile_events( siteassure()->logger->get_events( 100, 'critical' ) ) ) ) ), false );
	}
}
