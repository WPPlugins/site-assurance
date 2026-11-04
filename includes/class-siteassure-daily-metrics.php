<?php
/**
 * Privacy-safe daily activity counters and explicit observation coverage.
 *
 * @package SiteAssure
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SiteAssure_Daily_Metrics {
	const STATE_OPTION = 'siteassure_daily_activity_state';
	const CACHE_OPTION = 'siteassure_daily_activity_snapshot';
	const SCHEMA_OPTION = 'siteassure_daily_activity_schema';
	const RETENTION_DAYS = 90;
	const MAX_PAYLOAD_BYTES = 120000;

	/** Return the WordPress reporting timezone, including fixed UTC offsets. */
	private static function timezone() {
		$zone = wp_timezone_string();
		return in_array( $zone, array( '+00:00', '-00:00', '' ), true ) ? 'UTC' : $zone;
	}

	/** Initialize once and resume coverage only while this plugin is loaded. */
	public static function bootstrap( $at = null ) {
		$now   = null === $at ? time() : (int) $at;
		$zone  = self::timezone();
		$state = get_option( self::STATE_OPTION, false );
		if ( ! is_array( $state ) || empty( $state['coverage_started_at'] ) ) {
			$initial = array( 'version' => 1, 'coverage_started_at' => gmdate( 'Y-m-d\TH:i:s\Z', $now ),
				'epoch_started_at' => $now, 'timezone' => $zone, 'inactive_since' => 0, 'last_observed_at' => $now, 'gaps' => array(), 'invalid_days' => array() );
			add_option( self::STATE_OPTION, $initial, '', false );
			$state = get_option( self::STATE_OPTION, $initial );
			if ( ! is_array( $state ) || empty( $state['coverage_started_at'] ) ) {
				$state = $initial;
				update_option( self::STATE_OPTION, $state, false );
			}
		}
		$before = $state;
		if ( (string) $state['timezone'] !== $zone ) {
			// Date buckets cannot be repartitioned into another timezone. A new
			// epoch leaves prior timezone data intact without claiming new coverage.
			$state['timezone'] = $zone;
			$state['epoch_started_at'] = $now;
			$state['inactive_since'] = 0;
			$state['gaps'] = array();
			$state['invalid_days'] = array();
			$state['last_observed_at'] = $now;
		}
		if ( ! empty( $state['inactive_since'] ) ) {
			$state['gaps'][] = array( (int) $state['inactive_since'], $now );
			$state['inactive_since'] = 0;
		}
		$last = isset( $state['last_observed_at'] ) ? (int) $state['last_observed_at'] : $now;
		if ( $now - $last > 36 * HOUR_IN_SECONDS ) {
			// File removal or a silent disable may bypass the normal lifecycle hook.
			// Long unobserved intervals are unknown, even if no events were saved.
			$state['gaps'][] = array( $last + HOUR_IN_SECONDS, $now );
		}
		if ( $now - $last >= HOUR_IN_SECONDS || ! isset( $state['last_observed_at'] ) ) $state['last_observed_at'] = $now;
		$cutoff = $now - ( self::RETENTION_DAYS + 2 ) * DAY_IN_SECONDS;
		$state['gaps'] = array_values( array_filter( (array) $state['gaps'], static function ( $gap ) use ( $cutoff ) {
			return is_array( $gap ) && isset( $gap[1] ) && $gap[1] >= $cutoff;
		} ) );
		if ( count( $state['gaps'] ) > 180 ) {
			// A conservative merged gap bounds lifecycle metadata even when a site
			// repeatedly toggles the plugin. Unknown dates never become zeroes.
			$state['gaps'] = array( array( min( array_column( $state['gaps'], 0 ) ), max( array_column( $state['gaps'], 1 ) ) ) );
		}
		foreach ( (array) $state['invalid_days'] as $date => $unused ) {
			if ( $date < gmdate( 'Y-m-d', $cutoff ) ) {
				unset( $state['invalid_days'][ $date ] );
			}
		}
		if ( $state !== $before ) {
			update_option( self::STATE_OPTION, $state, false );
			delete_option( self::CACHE_OPTION );
		}
		return $state;
	}

	/** Install this feature independently of historical development-version markers. */
	public static function maybe_install() {
		global $wpdb;
		if ( 1 === (int) get_option( self::SCHEMA_OPTION, 0 ) ) {
			return true;
		}
		SiteAssure_Activator::create_tables();
		$table = SiteAssure_Utils::table( 'daily_activity' );
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		$columns = $exists === $table ? $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), 0 ) : array();
		$required = array( 'timezone_key', 'timezone', 'activity_date', 'metric', 'form_key', 'metric_value', 'updated_at' );
		if ( $exists === $table && is_array( $columns ) && ! array_diff( $required, $columns ) ) {
			// A failed installation interval has no counter coverage. Start a new
			// epoch only after the complete table is proven usable.
			$state = self::bootstrap();
			$state['epoch_started_at'] = time();
			$state['gaps'] = array();
			$state['invalid_days'] = array();
			update_option( self::STATE_OPTION, $state, false );
			delete_option( self::CACHE_OPTION );
			update_option( self::SCHEMA_OPTION, 1, false );
			return true;
		}
		$state = self::bootstrap();
		self::invalidate_day( ( new DateTimeImmutable( 'now', new DateTimeZone( $state['timezone'] ) ) )->format( 'Y-m-d' ) );
		return false;
	}

	/** Close observation coverage when WordPress deactivates the plugin. */
	public static function deactivate( $at = null ) {
		$now = null === $at ? time() : (int) $at;
		$state = self::bootstrap( $now );
		$state['inactive_since'] = $now;
		update_option( self::STATE_OPTION, $state, false );
		delete_option( self::CACHE_OPTION );
	}

	private static function invalidate_day( $date ) {
		$state = get_option( self::STATE_OPTION, array() );
		if ( is_array( $state ) ) {
			$state['invalid_days'][ $date ] = true;
			update_option( self::STATE_OPTION, $state, false );
		}
		delete_option( self::CACHE_OPTION );
	}

	/** Atomically increment one persisted counter, without names or form data. */
	public static function increment( $metric, $form_key = '', $at = null ) {
		global $wpdb;
		$allowed = array( 'form_successes', 'form_failures', 'mail_successes', 'mail_failures', 'changes', 'post_update_passes', 'incidents_resolved' );
		if ( ! in_array( $metric, $allowed, true ) ) {
			return false;
		}
		$now   = null === $at ? time() : (int) $at;
		$state = self::bootstrap( $now );
		$zone  = new DateTimeZone( $state['timezone'] );
		$date  = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $zone )->format( 'Y-m-d' );
		$form_metric = in_array( $metric, array( 'form_successes', 'form_failures' ), true );
		if ( $form_metric && ! preg_match( '/\A[A-Za-z0-9_.:-]{1,100}\z/D', (string) $form_key ) ) {
			self::invalidate_day( $date );
			return false;
		}
		$form_key = $form_metric ? (string) $form_key : '';
		// The unique date/metric/form key makes concurrent submissions additive.
		$result = $wpdb->query( $wpdb->prepare(
			'INSERT INTO %i (timezone_key, timezone, activity_date, metric, form_key, metric_value, updated_at)
			 VALUES (%s,%s,%s,%s,%s,1,%s) ON DUPLICATE KEY UPDATE
			 metric_value=LEAST(metric_value+1,2000000000),updated_at=VALUES(updated_at)',
			SiteAssure_Utils::table( 'daily_activity' ), sha1( $state['timezone'] ), $state['timezone'], $date, $metric, $form_key, gmdate( 'Y-m-d H:i:s', $now )
		) );
		if ( false === $result ) {
			self::invalidate_day( $date );
			return false;
		}
		return true;
	}

	/** Record only successful activity-log writes; deduplicated events stay so. */
	public static function event_recorded( $type ) {
		$changes = array( 'update_completed', 'plugin_activated', 'plugin_deactivated', 'plugin_deleted', 'theme_switched', 'theme_deleted',
			'core_settings_changed', 'themes_settings_changed', 'ecommerce_settings_changed', 'plugins_settings_changed' );
		if ( in_array( $type, $changes, true ) ) {
			self::increment( 'changes' );
		} elseif ( 'post_update_assurance_passed' === $type ) {
			self::increment( 'post_update_passes' );
		}
	}

	/** Build a bounded replayable snapshot, cached for at most one hour. */
	public static function snapshot( $at = null ) {
		global $wpdb;
		$now   = null === $at ? time() : (int) $at;
		$state = self::bootstrap( $now );
		$zone  = new DateTimeZone( $state['timezone'] );
		$today = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $zone )->setTime( 0, 0 );
		$epoch = ( new DateTimeImmutable( '@' . (int) $state['epoch_started_at'] ) )->setTimezone( $zone )->setTime( 0, 0 );
		$cache = get_option( self::CACHE_OPTION, array() );
		if ( is_array( $cache ) && isset( $cache['cached_at'], $cache['day'], $cache['epoch'], $cache['payload'] )
			&& $cache['cached_at'] <= $now && $cache['cached_at'] > $now - HOUR_IN_SECONDS
			&& $cache['day'] === $today->format( 'Y-m-d' ) && $cache['epoch'] === $state['epoch_started_at']
			&& $cache['payload']['timezone'] === $state['timezone'] ) {
			return $cache['payload'];
		}
		$first = $today->modify( '-' . ( self::RETENTION_DAYS - 1 ) . ' days' );
		if ( $epoch > $first ) {
			$first = $epoch;
		}
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT activity_date,metric,form_key,metric_value FROM %i WHERE timezone_key=%s AND activity_date>=%s ORDER BY activity_date,metric,form_key LIMIT 20001',
			SiteAssure_Utils::table( 'daily_activity' ), sha1( $state['timezone'] ), $first->format( 'Y-m-d' )
		), ARRAY_A );
		if ( ! is_array( $rows ) || count( $rows ) > 20000 ) {
			return null;
		}
		$by_date = array();
		foreach ( $rows as $row ) {
			$by_date[ $row['activity_date'] ][] = $row;
		}
		$days = array();
		for ( $day = $first; $day <= $today; $day = $day->modify( '+1 day' ) ) {
			$date   = $day->format( 'Y-m-d' );
			$start  = $day->getTimestamp();
			$finish = $day->modify( '+1 day' )->getTimestamp();
			$complete = $day > $epoch && $finish <= $now && empty( $state['invalid_days'][ $date ] );
			$unobserved = false;
			foreach ( $state['gaps'] as $gap ) {
				if ( $gap[0] < $finish && $gap[1] > $start ) {
					$complete = false;
					if ( $gap[0] <= $start && $gap[1] >= $finish ) {
						$unobserved = true;
					}
				}
			}
			if ( $unobserved && empty( $by_date[ $date ] ) ) {
				continue;
			}
			$item = array( 'date' => $date, 'complete' => (bool) $complete,
				'form_successes' => 0, 'form_failures' => 0, 'mail_successes' => 0, 'mail_failures' => 0,
				'changes' => 0, 'post_update_passes' => 0, 'incidents_resolved' => 0, 'forms' => array() );
			$forms = array();
			foreach ( isset( $by_date[ $date ] ) ? $by_date[ $date ] : array() as $row ) {
				$metric = (string) $row['metric'];
				$value  = max( 0, min( 2000000000, (int) $row['metric_value'] ) );
				if ( in_array( $metric, array( 'form_successes', 'form_failures' ), true ) ) {
					$key = (string) $row['form_key'];
					if ( ! preg_match( '/\A[A-Za-z0-9_.:-]{1,100}\z/D', $key ) ) {
						$item['complete'] = false;
						continue;
					}
					if ( ! isset( $forms[ $key ] ) ) {
						$forms[ $key ] = array( 'form_key' => $key, 'successes' => 0, 'failures' => 0 );
					}
					$forms[ $key ][ 'form_successes' === $metric ? 'successes' : 'failures' ] = $value;
				} elseif ( isset( $item[ $metric ] ) && is_int( $item[ $metric ] ) ) {
					$item[ $metric ] = $value;
				}
			}
			if ( count( $forms ) > 100 ) {
				// A missing date is honest partial coverage; truncating form lists
				// would turn incomplete totals into apparent complete activity.
				continue;
			}
			ksort( $forms );
			$item['forms'] = array_values( $forms );
			foreach ( $forms as $form ) {
				$item['form_successes'] += $form['successes'];
				$item['form_failures'] += $form['failures'];
			}
			if ( $item['form_successes'] > 2000000000 || $item['form_failures'] > 2000000000 ) {
				continue;
			}
			$days[] = $item;
		}
		$payload = array( 'version' => 1, 'timezone' => $state['timezone'], 'generated_at' => gmdate( 'Y-m-d\TH:i:s\Z', $now ),
			'coverage_started_at' => $state['coverage_started_at'], 'days' => $days );
		while ( count( $payload['days'] ) && strlen( wp_json_encode( $payload ) ) > self::MAX_PAYLOAD_BYTES ) {
			array_shift( $payload['days'] );
		}
		update_option( self::CACHE_OPTION, array( 'cached_at' => $now, 'day' => $today->format( 'Y-m-d' ),
			'epoch' => $state['epoch_started_at'], 'payload' => $payload ), false );
		// Counter retention is independent of the shorter activity-log history.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE activity_date<%s', SiteAssure_Utils::table( 'daily_activity' ), $today->modify( '-' . self::RETENTION_DAYS . ' days' )->format( 'Y-m-d' ) ) );
		return $payload;
	}
}
