<?php
/** Privacy-safe attribution and recovery for actual WordPress mail attempts. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class SiteAssure_Mail_Assurance {
	/** Only caller metadata is retained. Stack arguments and message data are never stored. */
	public static function context( $hint = array() ) {
		$component = 'unknown';
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 30 ) as $frame ) {
			$file = str_replace( '\\', '/', $frame['file'] ?? '' );
			if ( 'wp_mail' !== ( $frame['function'] ?? '' ) ) { continue; }
			if ( preg_match( '~/(?:mu-plugins|plugins)/([^/]+)/~', $file, $m ) ) { $component = 'plugin:' . sanitize_key( $m[1] ); }
			elseif ( preg_match( '~/themes/([^/]+)/~', $file, $m ) ) { $component = 'theme:' . sanitize_key( $m[1] ); }
			elseif ( false !== strpos( $file, '/wp-includes/' ) || false !== strpos( $file, '/wp-admin/' ) ) { $component = 'wordpress'; }
			break;
		}
		$kind = defined( 'DOING_CRON' ) && DOING_CRON ? 'cron' : ( defined( 'WP_CLI' ) && WP_CLI ? 'cli' : ( defined( 'DOING_AJAX' ) && DOING_AJAX ? 'ajax' : ( defined( 'REST_REQUEST' ) && REST_REQUEST ? 'rest' : ( is_admin() ? 'admin' : 'public' ) ) ) );
		$path = wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );
		$result = array( 'source' => 'website', 'component' => $component, 'request_kind' => $kind,
			'request_path' => is_string( $path ) ? substr( sanitize_text_field( $path ), 0, 200 ) : '' );
		foreach ( array( 'source', 'provider', 'form_id', 'form_key', 'action_id' ) as $key ) {
			if ( isset( $hint[ $key ] ) && preg_match( '/^[a-zA-Z0-9_:.-]{1,100}$/D', (string) $hint[ $key ] ) ) { $result[ $key ] = (string) $hint[ $key ]; }
		}
		if ( 'website' !== $result['source'] ) { $result['component'] = 'plugin:site-assurance'; }
		return $result;
	}

	public static function classify( $message, $context = array() ) {
		if ( preg_match( '/at least one recipient|no recipients? (?:provided|specified)|recipient.*(?:missing|empty)|invalid (?:address|recipient|sender)|(?:recipient|sender) address.*invalid/i', $message ) ) {
			return array( 'category' => 'recipient_configuration', 'severity' => 'warning' );
		}
		// Match explicit content rejection text, never the generic 5.7.1 code.
		if ( ! preg_match( '/authentication|credentials|password|\b(?:SPF|DKIM|DMARC)\b|relay|blacklist|blocklist|reputation/i', $message )
			&& preg_match( '/spam content|(?:message|mail|email).{0,60}(?:rejected|blocked).{0,30}(?:as spam|for spam|due to spam)/i', $message ) ) {
			$public_form = 'website' === ( $context['source'] ?? '' ) && preg_match( '/^[a-z][a-z0-9_]*:[a-zA-Z0-9_.-]+$/D', (string) ( $context['form_key'] ?? '' ) );
			return array( 'category' => 'content_rejected', 'severity' => $public_form ? 'info' : 'warning' );
		}
		return array( 'category' => 'mail_transport', 'severity' => 'critical' );
	}

	private static function scope( $context ) {
		if ( ! empty( $context['form_key'] ) || 'website' !== ( $context['source'] ?? 'website' ) ) { unset( $context['request_kind'], $context['request_path'] ); }
		return implode( '|', array_map( static function( $key ) use ( $context ) { return (string) ( $context[ $key ] ?? '' ); }, array( 'source', 'component', 'provider', 'form_key', 'action_id', 'request_kind', 'request_path' ) ) );
	}

	/** One call per actual failure; scans only read the resulting counters. */
	public static function failure( $message, $context, $website = true ) {
		$message = self::error_message( $message ); $classification = self::classify( $message, $context );
		$at = time(); $id = sha1( self::scope( $context ) . '|' . $classification['category'] );
		$revision = sha1( wp_generate_uuid4() );
		for ( $retry = 0; $retry < 3; ++$retry ) {
			$old = get_option( 'siteassure_mail_runtime', null ); $runtime = is_array( $old ) ? $old : array();
			$active = (array) ( $runtime['active_failures'] ?? array() );
			$history = (array) ( $runtime['failure_history'] ?? array() ); $previous = $history[ $id ] ?? ( $active[ $id ] ?? array() );
			$times = array_values( array_filter( (array) ( $previous['occurrences'] ?? array() ), static function( $t ) use ( $at ) { return $t >= $at - DAY_IN_SECONDS; } ) );
			$times[] = $at;
			$failure = array_merge( $context, $classification, array( 'id' => $id, 'revision' => $revision, 'error' => $message,
				'first_failed_at' => $previous['first_failed_at'] ?? $at, 'failed_at' => $at,
				'episode_started_at' => $active[ $id ]['episode_started_at'] ?? ( $active[ $id ]['first_failed_at'] ?? $at ),
				'count' => absint( $previous['count'] ?? 0 ) + 1, 'occurrences' => array_slice( $times, -100 ),
				'count_24h' => count( $times ), 'count_1h' => count( array_filter( $times, static function( $t ) use ( $at ) { return $t >= $at - HOUR_IN_SECONDS; } ) ),
				'counts_capped' => count( $times ) >= 100 ) );
			if ( 'content_rejected' === $failure['category'] && $failure['count_1h'] >= 3 ) { $failure['severity'] = 'warning'; }
			$active[ $id ] = $failure;
			$history[ $id ] = $failure;
			uasort( $history, static function( $a, $b ) { return $b['failed_at'] <=> $a['failed_at']; } );
			$runtime['failure_history'] = array_slice( $history, 0, 20, true );
			// Keep the strongest unresolved failures when the bounded store fills.
			$runtime['active_failures'] = self::bounded( $active );
			$runtime['last_failure'] = $failure; $runtime['last_failure_at'] = SiteAssure_Utils::now_mysql();
			$runtime['last_failure_timestamp'] = $at; $runtime['last_failure_source'] = $context['source'];
			if ( $website ) { $runtime['failure_count'] = absint( $runtime['failure_count'] ?? 0 ) + 1; }
			self::current( $runtime );
			if ( SiteAssure_Fatal_Assurance::save_option( 'siteassure_mail_runtime', $old, $runtime ) ) { SiteAssure_Utils::schedule_mail_recovery_check(); return $failure; }
		}
		return $failure;
	}
	public static function error_message( $message ) {
		$message = preg_split( '/\s+Stack trace\s*:/i', (string) $message, 2 )[0];
		$message = preg_replace( '~(?<![\w/])(?:[A-Za-z]:[\\\\/]|/)[^\s<>"\'(),;]+~', '[path removed]', $message );
		return SiteAssure_Utils::sanitize_monitoring_diagnostic( $message );
	}

	private static function bounded( $active ) {
		uasort( $active, static function( $a, $b ) { $rank = array( 'info' => 0, 'warning' => 1, 'critical' => 2 ); return ( ( $rank[ $b['severity'] ] ?? 0 ) <=> ( $rank[ $a['severity'] ] ?? 0 ) ) ?: ( $b['failed_at'] <=> $a['failed_at'] ); } );
		return array_slice( $active, 0, 20, true );
	}

	private static function current( &$runtime ) {
		$active = self::bounded( (array) ( $runtime['active_failures'] ?? array() ) );
		$failure = $active ? reset( $active ) : null;
		$runtime['current_failure'] = $failure; $runtime['last_status'] = $failure ? $failure['severity'] : 'pass';
		$runtime['last_error'] = $failure ? $failure['error'] : '';
	}

	/** A redirected controlled-test receipt cannot prove original recipients are valid. */
	public static function success( $context, $website = true, $cloud_after = 0 ) {
		$eligible = null;
		for ( $retry = 0; $retry < 3; ++$retry ) {
			$old = get_option( 'siteassure_mail_runtime', null ); $runtime = is_array( $old ) ? $old : array();
			if ( null === $eligible ) {
				$eligible = array();
				foreach ( (array) ( $runtime['active_failures'] ?? array() ) as $id => $failure ) { $eligible[ $id ] = $failure['revision'] ?? ( $failure['count'] ?? 'legacy' ); }
			}
			$was_failing = in_array( $runtime['last_status'] ?? '', array( 'warning', 'critical' ), true );
			foreach ( (array) ( $runtime['active_failures'] ?? array() ) as $id => $failure ) {
				$covered = isset( $eligible[ $id ] ) && $eligible[ $id ] === ( $failure['revision'] ?? ( $failure['count'] ?? 'legacy' ) )
					&& ( ! $cloud_after || $failure['failed_at'] < $cloud_after );
				$same = ( 'unknown' !== ( $failure['component'] ?? 'unknown' ) || ! empty( $failure['form_key'] ) ) && self::scope( $failure ) === self::scope( $context );
				if ( $covered && ( 'mail_transport' === $failure['category'] || ( 'content_rejected' === $failure['category'] && ( $same || $cloud_after && ( $context['form_key'] ?? '' ) === ( $failure['form_key'] ?? '' ) ) ) || ( ! $cloud_after && $same ) ) ) {
					unset( $runtime['active_failures'][ $id ] );
					if ( isset( $runtime['failure_history'][ $id ] ) ) { $runtime['failure_history'][ $id ]['recovered_at'] = time(); }
				}
			}
			$runtime['last_success_at'] = SiteAssure_Utils::now_mysql(); $runtime['last_success_source'] = $context['source'];
			$runtime['last_success_timestamp'] = time();
			if ( $website ) { $runtime['success_count'] = absint( $runtime['success_count'] ?? 0 ) + 1; }
			self::current( $runtime );
			if ( $was_failing && 'pass' === $runtime['last_status'] ) { $runtime['recovered_at'] = time(); }
			if ( SiteAssure_Fatal_Assurance::save_option( 'siteassure_mail_runtime', $old, $runtime ) ) {
				if ( $was_failing ) { SiteAssure_Utils::schedule_mail_recovery_check(); }
				SiteAssure_Utils::clear_local_mail_alert_throttle(); return;
			}
		}
	}

	/** Upgrade old runtime without inventing an origin or occurrence time. */
	public static function runtime( $attempt = 0 ) {
		$runtime = (array) get_option( 'siteassure_mail_runtime', array() );
		if ( in_array( $runtime['last_status'] ?? '', array( 'warning', 'critical' ), true ) && empty( $runtime['active_failures'] ) && ! empty( $runtime['last_error'] ) ) {
			$stored = $runtime;
			$classification = self::classify( $runtime['last_error'] );
			$failure = $classification + array( 'id' => sha1( 'legacy-mail' ), 'source' => $runtime['last_failure_source'] ?? 'unknown', 'component' => 'unknown', 'error' => self::error_message( $runtime['last_error'] ),
				'failed_at' => (int) ( $runtime['last_failure_timestamp'] ?? 0 ), 'count' => null, 'legacy' => true, 'imported_at' => time() );
			$runtime['active_failures'] = array( $failure['id'] => $failure ); $runtime['current_failure'] = $failure;
			$runtime['last_failure'] = $failure; $runtime['failure_history'] = array( $failure['id'] => $failure );
			$runtime['last_status'] = $classification['severity'];
			if ( ! SiteAssure_Fatal_Assurance::save_option( 'siteassure_mail_runtime', $stored, $runtime ) ) {
				return $attempt < 2 ? self::runtime( $attempt + 1 ) : (array) get_option( 'siteassure_mail_runtime', array() );
			}
		}
		$before = $runtime;
		foreach ( (array) ( $runtime['active_failures'] ?? array() ) as $id => $failure ) {
			$classification = self::classify( $failure['error'] ?? '', $failure );
			if ( 'content_rejected' === $classification['category'] ) {
				$times = array_filter( (array) ( $failure['occurrences'] ?? array() ), static function ( $at ) { return $at >= time() - HOUR_IN_SECONDS; } );
				if ( count( $times ) >= 3 ) { $classification['severity'] = 'warning'; }
				if ( ( $failure['category'] ?? '' ) === $classification['category'] && ( $failure['severity'] ?? '' ) === $classification['severity'] ) { continue; }
				$failure = array_merge( $failure, $classification );
				if ( count( $times ) >= 3 ) { $failure['severity'] = 'warning'; }
				$new_id = sha1( self::scope( $failure ) . '|content_rejected' );
				$failure['id'] = $new_id;
				unset( $runtime['active_failures'][ $id ], $runtime['failure_history'][ $id ] );
				// Prefer a newer concurrent/native content record if one already exists.
				$existing = $runtime['active_failures'][ $new_id ] ?? null;
				if ( ! $existing || ( $existing['failed_at'] ?? 0 ) < ( $failure['failed_at'] ?? 0 ) ) {
					$runtime['active_failures'][ $new_id ] = $failure; $runtime['failure_history'][ $new_id ] = $failure;
				}
				if ( ( $runtime['last_failure']['revision'] ?? null ) === ( $failure['revision'] ?? null ) ) { $runtime['last_failure'] = $failure; }
			}

			if ( ! empty( $failure['legacy'] ) && 'recipient_configuration' === $failure['category'] && ( $failure['failed_at'] ?: ( $failure['imported_at'] ?? time() ) ) < time() - DAY_IN_SECONDS ) { unset( $runtime['active_failures'][ $id ] ); }
		}
		if ( $before !== $runtime ) { self::current( $runtime ); if ( ! SiteAssure_Fatal_Assurance::save_option( 'siteassure_mail_runtime', $before, $runtime ) ) { return $attempt < 2 ? self::runtime( $attempt + 1 ) : (array) get_option( 'siteassure_mail_runtime', array() ); } }
		return $runtime;
	}

	public static function evidence( $runtime = null ) {
		$runtime = null === $runtime ? self::runtime() : $runtime;
		$result = array( 'mail_policy' => 'source-v2', 'status' => $runtime['last_status'] ?? 'unknown',
			'last_success_at' => $runtime['last_success_timestamp'] ?? null, 'recovered_at' => $runtime['recovered_at'] ?? null );
		foreach ( array( 'last_failure', 'current_failure' ) as $key ) {
			$result[ $key ] = isset( $runtime[ $key ] ) ? self::safe_failure( $runtime[ $key ] ) : null;
		}
		$result['active_failures'] = array_map( array( __CLASS__, 'safe_failure' ), array_values( (array) ( $runtime['active_failures'] ?? array() ) ) );
		$result['failure_history'] = array_map( array( __CLASS__, 'safe_failure' ), array_values( (array) ( $runtime['failure_history'] ?? array() ) ) );
		return $result;
	}

	/** Suppress the duplicate form failure only when it matches the exact mail refusal. */
	public static function form_content_rejection( $form_key, $form_runtime ) {
		foreach ( (array) ( self::runtime()['active_failures'] ?? array() ) as $failure ) {
			if ( 'content_rejected' !== ( $failure['category'] ?? '' ) || $form_key !== ( $failure['form_key'] ?? '' ) ) { continue; }
			if ( ! empty( $form_runtime['last_real_mail_failure_revision'] ) ) {
				if ( $form_runtime['last_real_mail_failure_revision'] === ( $failure['revision'] ?? '' ) && 'content_rejected' === ( $form_runtime['last_status'] ?? '' ) ) { return true; }
				continue;
			}
			$at = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d H:i:s', $failure['failed_at'] ) : gmdate( 'Y-m-d H:i:s', $failure['failed_at'] );
			if ( 'mail_failed' === ( $form_runtime['last_status'] ?? '' ) && $at === ( $form_runtime['last_failure_at'] ?? '' )
				&& self::error_message( $form_runtime['last_real_mail_message'] ?? '' ) === $failure['error'] ) { return true; }
		}
		return false;
	}

	public static function safe_failure( $failure ) { unset( $failure['occurrences'] ); return $failure; }
}
