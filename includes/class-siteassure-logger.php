<?php
/**
 * Event and scan persistence.
 *
 * @package SiteAssure
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SiteAssure_Logger {

	/**
	 * Add an activity event.
	 *
	 * @param string $event_type Event key.
	 * @param string $severity Severity.
	 * @param string $title Event title.
	 * @param string $message Event details.
	 * @param array  $context Structured context.
	 * @param string $fingerprint Optional deduplication fingerprint.
	 * @return int|false
	 */
	public function log_event( $event_type, $severity, $title, $message = '', $context = array(), $fingerprint = '' ) {
		global $wpdb;

		$table       = SiteAssure_Utils::table( 'events' );
		$event_type  = sanitize_key( $event_type );
		$severity    = in_array( $severity, array( 'info', 'pass', 'warning', 'critical' ), true ) ? $severity : 'info';
		$fingerprint = sanitize_text_field( $fingerprint );
		$context     = is_array( $context ) ? $context : array();

		if ( empty( $context['actor'] ) || ! is_array( $context['actor'] ) ) {
			$context['actor'] = $this->current_actor();
		}

		// A fatal shutdown is a distinct failed request. Repeated scans are not
		// logged here; retaining every occurrence is necessary for confirmation.
		if ( 'fatal_error' !== $event_type && $fingerprint && $this->recent_fingerprint_exists( $fingerprint, 10 * MINUTE_IN_SECONDS ) ) {
			return false;
		}

		// TEXT columns cannot retain an unbounded fatal stack trace. The durable
		// group excerpt is recorded separately before this activity insertion.
		if ( 'fatal_error' === $event_type ) { $message = wp_html_excerpt( (string) $message, 12000, '…' ); $title = wp_html_excerpt( (string) $title, 250, '…' ); }

		$result = $wpdb->insert(
			$table,
			array(
				'event_type' => $event_type,
				'severity'   => $severity,
				'title'      => sanitize_text_field( $title ),
				'message'    => sanitize_textarea_field( $message ),
				'context'    => SiteAssure_Utils::json_encode( $context ),
				'fingerprint'=> $fingerprint,
				'created_at' => SiteAssure_Utils::now_mysql(),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		// Counter writes use the same connection and may replace insert_id. Keep
		// the event identity before recording any additional daily activity.
		$event_id = false === $result ? false : (int) $wpdb->insert_id;
		if ( false !== $result && class_exists( 'SiteAssure_Daily_Metrics' ) ) SiteAssure_Daily_Metrics::event_recorded( $event_type );
		return $event_id;
	}

	/**
	 * Determine whether a fingerprint was logged recently.
	 *
	 * @param string $fingerprint Fingerprint.
	 * @param int    $window Window in seconds.
	 * @return bool
	 */
	private function recent_fingerprint_exists( $fingerprint, $window ) {
		global $wpdb;

		$table = SiteAssure_Utils::table( 'events' );
		$after = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp', true ) - absint( $window ) );
		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE fingerprint = %s AND created_at >= %s",
				$table,
				$fingerprint,
				$after
			)
		);

		return (int) $count > 0;
	}

	/**
	 * Save a scan result.
	 *
	 * @param array  $scan Scan payload.
	 * @param string $source Scan source.
	 * @return int|false
	 */
	public function save_scan( $scan, $source = 'manual' ) {
		global $wpdb;

		$table  = SiteAssure_Utils::table( 'scans' );
		$row = array(
			'source'     => sanitize_key( $source ),
			'status'     => sanitize_key( $scan['status'] ),
			'score'      => absint( $scan['score'] ),
			'summary'    => SiteAssure_Utils::json_encode( $scan ),
			'created_at' => SiteAssure_Utils::now_mysql(),
		);
		$formats = array( '%s', '%s', '%d', '%s', '%s' );
		$result  = $wpdb->insert( $table, $row, $formats );

		if ( false === $result ) {
			// Repair missing or incomplete tables once, then retry so a newly installed
			// site does not display a successful scan that was never persisted.
			SiteAssure_Activator::create_tables();
			$result = $wpdb->insert( $table, $row, $formats );
		}

		if ( false === $result ) {
			return false;
		}

		$scan_id = (int) $wpdb->insert_id;
		update_option( 'siteassure_last_scan_id', $scan_id, false );

		return $scan_id;
	}

	/**
	 * Read a bounded scan history for migration of legacy comparison values.
	 *
	 * @param int $limit Maximum number of stored scans.
	 * @return array
	 */
	public function get_recent_scans( $limit = 50 ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT summary FROM %i ORDER BY id DESC LIMIT %d', SiteAssure_Utils::table( 'scans' ), max( 1, min( 50, absint( $limit ) ) ) ), ARRAY_A );
		$scans = array();
		foreach ( (array) $rows as $row ) {
			$scan = json_decode( $row['summary'], true );
			if ( is_array( $scan ) ) { $scans[] = $scan; }
		}
		return $scans;
	}

	/**
	 * Get the latest scan.
	 *
	 * @return array|null
	 */
	public function get_latest_scan() {
		global $wpdb;

		$table = SiteAssure_Utils::table( 'scans' );
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT 1', $table ), ARRAY_A );

		if ( ! $row ) {
			return null;
		}

		// Do not keep presenting an authentication failure captured before the
		// staging credentials were changed. The historical scan remains stored, but
		// the dashboard waits for a fresh scan using the current credentials.
		$access_scan_floor = absint( get_option( 'siteassure_site_access_scan_floor', 0 ) );
		if ( $access_scan_floor && absint( $row['id'] ) <= $access_scan_floor ) {
			return null;
		}
		$access_changed_at = absint( get_option( 'siteassure_site_access_changed_at', 0 ) );
		$scan_created_at   = isset( $row['created_at'] ) ? absint( get_gmt_from_date( $row['created_at'], 'U' ) ) : 0;
		if ( ! $access_scan_floor && $access_changed_at && $scan_created_at && $scan_created_at < $access_changed_at ) {
			return null;
		}

		$summary = json_decode( $row['summary'], true );
		if ( ! is_array( $summary ) ) {
			return null;
		}

		$summary['id']         = (int) $row['id'];
		$summary['source']     = $row['source'];
		$summary['created_at'] = $row['created_at'];

		return $summary;
	}

	/**
	 * Get recent activity events.
	 *
	 * @param int    $limit Limit.
	 * @param string $severity Optional severity filter.
	 * @return array
	 */
	public function get_events( $limit = 50, $severity = '' ) {
		global $wpdb;

		$table = SiteAssure_Utils::table( 'events' );
		$limit = max( 1, min( 250, absint( $limit ) ) );

		if ( in_array( $severity, array( 'info', 'pass', 'warning', 'critical' ), true ) ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare( 'SELECT * FROM %i WHERE severity = %s ORDER BY id DESC LIMIT %d', $table, $severity, $limit ),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC LIMIT %d', $table, $limit ), ARRAY_A );
		}

		foreach ( $rows as &$row ) {
			$row['context'] = json_decode( $row['context'], true );
			if ( ! is_array( $row['context'] ) ) {
				$row['context'] = array();
			}

			$actor = isset( $row['context']['actor'] ) && is_array( $row['context']['actor'] )
				? $row['context']['actor']
				: array();

			if ( ! empty( $actor['name'] ) ) {
				$row['actor_name'] = sanitize_text_field( $actor['name'] );
				$row['actor_type'] = ! empty( $actor['type'] ) && 'user' === $actor['type'] ? 'user' : 'system';
				$row['actor_id']   = ! empty( $actor['user_id'] ) ? absint( $actor['user_id'] ) : 0;
			} else {
				$row['actor_name'] = __( 'Not recorded', 'site-assurance' );
				$row['actor_type'] = 'unknown';
				$row['actor_id']   = 0;
			}

			$area              = $this->event_area( $row );
			$row['area']       = $area['key'];
			$row['area_label'] = $area['label'];
		}
		unset( $row );

		// Older releases logged the recent-fatal aggregate in addition to the
		// original fatal_error event. Hide those redundant scan summaries so one
		// underlying fatal appears once in Recent site activity.
		$rows = array_values(
			array_filter(
				$rows,
				static function( $row ) {
					return ! (
						'scan_issue' === ( isset( $row['event_type'] ) ? $row['event_type'] : '' )
						&& 'recent_fatal_errors' === sanitize_key( isset( $row['context']['check']['id'] ) ? $row['context']['check']['id'] : '' )
					);
				}
			)
		);

		return $rows;
	}


	/**
	 * Get recent events for a specific event type.
	 *
	 * @param string $event_type Event type.
	 * @param int    $limit Limit.
	 * @return array
	 */
	public function get_events_by_type( $event_type, $limit = 250 ) {
		global $wpdb;

		$table      = SiteAssure_Utils::table( 'events' );
		$event_type = sanitize_key( $event_type );
		$limit      = max( 1, min( 500, absint( $limit ) ) );
		$rows       = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE event_type = %s ORDER BY id DESC LIMIT %d', $table, $event_type, $limit ),
			ARRAY_A
		);

		foreach ( $rows as &$row ) {
			$row['context'] = json_decode( $row['context'], true );
			if ( ! is_array( $row['context'] ) ) {
				$row['context'] = array();
			}
		}
		unset( $row );

		return $rows;
	}


	/**
	 * Determine the activity area for an event.
	 *
	 * @param array $event Event row.
	 * @return array
	 */
	private function event_area( $event ) {
		$context = isset( $event['context'] ) && is_array( $event['context'] ) ? $event['context'] : array();
		$key     = ! empty( $context['area'] ) ? sanitize_key( $context['area'] ) : '';
		$type    = isset( $event['event_type'] ) ? sanitize_key( $event['event_type'] ) : '';

		if ( ! $key && in_array( $type, array( 'scan_issue', 'issue_resolved' ), true ) && ! empty( $context['check']['category'] ) ) {
			$key = sanitize_key( $context['check']['category'] );
		}

		if ( ! $key && 'update_completed' === $type && ! empty( $context['type'] ) ) {
			$key = 'plugin' === $context['type'] ? 'plugins' : ( 'theme' === $context['type'] ? 'themes' : 'core' );
		}

		if ( ! $key ) {
			if ( 0 === strpos( $type, 'plugin_' ) || 'fatal_error' === $type ) {
				$key = 'plugins';
			} elseif ( 0 === strpos( $type, 'theme_' ) ) {
				$key = 'themes';
			} elseif ( 0 === strpos( $type, 'user_' ) ) {
				$key = 'users';
			} elseif ( 0 === strpos( $type, 'form_' ) || 'mail_handoff_test' === $type ) {
				$key = 'forms';
			} elseif ( 0 === strpos( $type, 'woocommerce_' ) || 0 === strpos( $type, 'gateway_' ) ) {
				$key = 'ecommerce';
			} elseif ( 0 === strpos( $type, 'core_' ) || 0 === strpos( $type, 'site_' ) ) {
				$key = 'core';
			} else {
				$key = 'monitoring';
			}
		}

		$labels = array(
			'core'       => __( 'WordPress', 'site-assurance' ),
			'site'       => __( 'WordPress', 'site-assurance' ),
			'plugins'    => __( 'Plugins', 'site-assurance' ),
			'themes'     => __( 'Themes', 'site-assurance' ),
			'users'      => __( 'Users', 'site-assurance' ),
			'forms'      => __( 'Forms', 'site-assurance' ),
			'ecommerce'  => __( 'WooCommerce', 'site-assurance' ),
			'pages'      => __( 'Pages', 'site-assurance' ),
			'monitoring' => __( 'Monitoring', 'site-assurance' ),
		);

		return array(
			'key'   => isset( $labels[ $key ] ) ? $key : 'monitoring',
			'label' => isset( $labels[ $key ] ) ? $labels[ $key ] : $labels['monitoring'],
		);
	}

	/**
	 * Return the actor responsible for the current request.
	 *
	 * @return array
	 */
	private function current_actor() {
		$user_id = get_current_user_id();

		if ( $user_id > 0 ) {
			$user = wp_get_current_user();
			$name = $user->display_name ? $user->display_name : $user->user_login;

			return array(
				'type'    => 'user',
				'user_id' => $user_id,
				'name'    => sanitize_text_field( $name ),
			);
		}

		return array(
			'type'    => 'system',
			'user_id' => 0,
			'name'    => __( 'System', 'site-assurance' ),
		);
	}


	/**
	 * Return the latest scan from a specific source.
	 *
	 * @param string $source Scan source.
	 * @return array|null
	 */
	public function get_latest_scan_by_source( $source ) {
		global $wpdb;

		$table  = SiteAssure_Utils::table( 'scans' );
		$source = sanitize_key( $source );
		$row    = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE source = %s ORDER BY id DESC LIMIT 1', $table, $source ),
			ARRAY_A
		);
		if ( ! $row ) {
			return null;
		}

		// Do not keep presenting an authentication failure captured before the
		// staging credentials were changed. The historical scan remains stored, but
		// the dashboard waits for a fresh scan using the current credentials.
		$access_scan_floor = absint( get_option( 'siteassure_site_access_scan_floor', 0 ) );
		if ( $access_scan_floor && absint( $row['id'] ) <= $access_scan_floor ) {
			return null;
		}
		$access_changed_at = absint( get_option( 'siteassure_site_access_changed_at', 0 ) );
		$scan_created_at   = isset( $row['created_at'] ) ? absint( get_gmt_from_date( $row['created_at'], 'U' ) ) : 0;
		if ( ! $access_scan_floor && $access_changed_at && $scan_created_at && $scan_created_at < $access_changed_at ) {
			return null;
		}

		$summary = json_decode( $row['summary'], true );
		if ( ! is_array( $summary ) ) {
			return null;
		}
		$summary['id']         = (int) $row['id'];
		$summary['source']     = $row['source'];
		$summary['created_at'] = $row['created_at'];
		return $summary;
	}

	/**
	 * Count selected event types since a timestamp.
	 *
	 * @param array $types Event types.
	 * @param int   $since Unix timestamp.
	 * @return int
	 */
	public function count_events_since( $types, $since ) {
		global $wpdb;

		$types = array_values( array_unique( array_filter( array_map( 'sanitize_key', (array) $types ) ) ) );
		if ( ! $types ) {
			return 0;
		}
		$placeholders = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$params       = array_merge( array( SiteAssure_Utils::table( 'events' ) ), $types );
		$params[]     = wp_date( 'Y-m-d H:i:s', absint( $since ) );
		return absint(
			$wpdb->get_var(
				$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Value placeholder count is generated from $types.
					// Only a generated list of value placeholders is interpolated.
					"SELECT COUNT(*) FROM %i WHERE event_type IN ({$placeholders}) AND created_at >= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Generated value placeholder list.
					$params
				)
			)
		);
	}

	/**
	 * Open or refresh a scan incident.
	 *
	 * @param array  $check Scan check.
	 * @param string $source Trigger source.
	 * @return int
	 */
	public function open_incident( $check, $source = 'scan' ) {
		global $wpdb;

		if ( empty( $check['id'] ) || empty( $check['status'] ) || ! in_array( $check['status'], array( 'warning', 'critical' ), true ) ) {
			return 0;
		}

		$table         = SiteAssure_Utils::table( 'incidents' );
		$identity      = SiteAssure_Utils::incident_identity( $check );
		$incident_key  = SiteAssure_Utils::fingerprint( array( 'incident', $identity ) );
		$existing      = $this->find_incident_for_check( $check );
		$now           = SiteAssure_Utils::now_mysql();
		$area          = ! empty( $check['category'] ) ? sanitize_key( $check['category'] ) : 'monitoring';
		$stored_context = $existing && ! empty( $existing['context'] ) ? json_decode( $existing['context'], true ) : array();
		$stored_context = is_array( $stored_context ) ? $stored_context : array();
		$is_new_cycle   = ! $existing || 'resolved' === $existing['status'];
		$context        = array(
			'check_id'          => sanitize_key( $check['id'] ),
			'incident_identity' => $identity,
			'source'            => sanitize_key( $source ),
			'details'           => ! empty( $check['details'] ) && is_array( $check['details'] ) ? $check['details'] : array(),
			'possible_triggers' => $is_new_cycle ? $this->recent_possible_triggers() : ( isset( $stored_context['possible_triggers'] ) ? (array) $stored_context['possible_triggers'] : array() ),
		);
		$data = array(
			'status'      => 'open',
			'severity'    => sanitize_key( $check['status'] ),
			'area'        => $area,
			'title'       => sanitize_text_field( isset( $check['title'] ) ? $check['title'] : __( 'Site issue', 'site-assurance' ) ),
			'summary'     => sanitize_textarea_field( isset( $check['message'] ) ? $check['message'] : '' ),
			'context'     => SiteAssure_Utils::json_encode( $context ),
			'updated_at'  => $now,
			'resolved_at' => null,
		);

		if ( $existing ) {
			// Migrate position-based critical-page incident keys in place. This keeps
			// the original incident history while allowing page-list reordering.
			if ( ! hash_equals( (string) $existing['incident_key'], $incident_key ) ) {
				$data['incident_key'] = $incident_key;
			}
			if ( $is_new_cycle ) {
				$data['opened_at'] = $now;
			}
			$wpdb->update( $table, $data, array( 'id' => absint( $existing['id'] ) ) );
			return absint( $existing['id'] );
		}

		$data['incident_key'] = $incident_key;
		$data['opened_at']    = $now;
		$wpdb->insert( $table, $data );
		return absint( $wpdb->insert_id );
	}

	/**
	 * Resolve a previously open incident.
	 *
	 * @param array $check Passing or removed check.
	 * @return int
	 */
	public function resolve_incident( $check ) {
		if ( empty( $check['id'] ) ) {
			return 0;
		}
		$existing = $this->find_incident_for_check( $check, true );
		if ( ! $existing ) {
			return 0;
		}

		return $this->resolve_incident_by_id(
			$existing['id'],
			isset( $check['message'] ) ? $check['message'] : __( 'The issue is no longer reported by the current scan.', 'site-assurance' )
		);
	}

	/**
	 * Return all incidents that can still require administrator attention.
	 *
	 * @param int $limit Limit.
	 * @return array
	 */
	public function get_active_incidents( $limit = 250 ) {
		global $wpdb;

		$table = SiteAssure_Utils::table( 'incidents' );
		$limit = max( 1, min( 500, absint( $limit ) ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM %i WHERE status IN ('open','acknowledged') ORDER BY id DESC LIMIT %d", $table, $limit ),
			ARRAY_A
		);
		foreach ( $rows as &$row ) {
			$row['context'] = ! empty( $row['context'] ) ? json_decode( $row['context'], true ) : array();
			if ( ! is_array( $row['context'] ) ) {
				$row['context'] = array();
			}
		}
		unset( $row );

		return $rows;
	}

	/**
	 * Resolve an exact local incident record after a monitoring configuration change.
	 *
	 * @param int    $incident_id Incident row ID.
	 * @param string $summary Resolution summary.
	 * @return int
	 */
	public function resolve_incident_by_id( $incident_id, $summary = '' ) {
		global $wpdb;

		$incident_id = absint( $incident_id );
		if ( ! $incident_id ) {
			return 0;
		}

		$table    = SiteAssure_Utils::table( 'incidents' );
		$existing = $wpdb->get_row(
			$wpdb->prepare( 'SELECT id, status FROM %i WHERE id = %d LIMIT 1', $table, $incident_id ),
			ARRAY_A
		);
		if ( ! $existing || ! in_array( $existing['status'], array( 'open', 'acknowledged' ), true ) ) {
			return 0;
		}

		$now = SiteAssure_Utils::now_mysql();
		$updated = $wpdb->update(
			$table,
			array(
				'status'      => 'resolved',
				'summary'     => sanitize_textarea_field( $summary ? $summary : __( 'The issue is no longer reported by the current scan.', 'site-assurance' ) ),
				'updated_at'  => $now,
				'resolved_at' => $now,
			),
			array( 'id' => $incident_id, 'status' => $existing['status'] )
		);

		// Another request may have resolved the row after the read. Only the
		// request that changes its active state should record a recovery.
		if ( $updated > 0 && class_exists( 'SiteAssure_Daily_Metrics' ) ) SiteAssure_Daily_Metrics::increment( 'incidents_resolved' );
		return $updated > 0 ? $incident_id : 0;
	}

	/**
	 * Find the current or legacy incident row belonging to a scan check.
	 *
	 * @param array $check Scan check.
	 * @param bool  $active_only Restrict to open or acknowledged incidents.
	 * @return array|null
	 */
	private function find_incident_for_check( $check, $active_only = false ) {
		global $wpdb;

		$table        = SiteAssure_Utils::table( 'incidents' );
		$identity     = SiteAssure_Utils::incident_identity( $check );
		$incident_key = SiteAssure_Utils::fingerprint( array( 'incident', $identity ) );
		$existing     = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM %i WHERE incident_key = %s AND (%d = 0 OR status IN ('open','acknowledged')) LIMIT 1", $table, $incident_key, (int) $active_only ),
			ARRAY_A
		);
		if ( $existing ) {
			return $existing;
		}

		// Pre-stable-identity releases keyed critical pages by their array index.
		// Compare stored evidence so only the same page is migrated or resolved.
		$area = ! empty( $check['category'] ) ? sanitize_key( $check['category'] ) : 'monitoring';
		$legacy_key = SiteAssure_Utils::fingerprint( array( 'incident', sanitize_key( isset( $check['id'] ) ? $check['id'] : '' ) ) );
		if ( ! hash_equals( $incident_key, $legacy_key ) ) {
			$legacy = $wpdb->get_row(
				$wpdb->prepare( "SELECT * FROM %i WHERE incident_key = %s AND (%d = 0 OR status IN ('open','acknowledged')) LIMIT 1", $table, $legacy_key, (int) $active_only ),
				ARRAY_A
			);
			if ( $legacy ) {
				$context = ! empty( $legacy['context'] ) ? json_decode( $legacy['context'], true ) : array();
				$context = is_array( $context ) ? $context : array();
				$stored  = array(
					'id'       => isset( $context['check_id'] ) ? $context['check_id'] : '',
					'category' => isset( $legacy['area'] ) ? $legacy['area'] : $area,
					'details'  => isset( $context['details'] ) && is_array( $context['details'] ) ? $context['details'] : array(),
				);
				if ( $identity && hash_equals( $identity, SiteAssure_Utils::incident_identity( $stored ) ) ) {
					return $legacy;
				}
			}
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM %i WHERE area = %s AND (%d = 0 OR status IN ('open','acknowledged')) ORDER BY id DESC LIMIT 250", $table, $area, (int) $active_only ),
			ARRAY_A
		);
		foreach ( (array) $rows as $row ) {
			$context = ! empty( $row['context'] ) ? json_decode( $row['context'], true ) : array();
			$context = is_array( $context ) ? $context : array();
			$stored  = array(
				'id'       => isset( $context['check_id'] ) ? $context['check_id'] : '',
				'category' => isset( $row['area'] ) ? $row['area'] : $area,
				'details'  => isset( $context['details'] ) && is_array( $context['details'] ) ? $context['details'] : array(),
			);
			if ( $identity && hash_equals( $identity, SiteAssure_Utils::incident_identity( $stored ) ) ) {
				return $row;
			}
		}

		return null;
	}

	/**
	 * Return recent incidents for the dashboard.
	 *
	 * @param int $limit Limit.
	 * @return array
	 */
	public function get_recent_incidents( $limit = 8 ) {
		global $wpdb;
		$table = SiteAssure_Utils::table( 'incidents' );
		$limit = max( 1, min( 50, absint( $limit ) ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY updated_at DESC, id DESC LIMIT %d', $table, $limit ), ARRAY_A );
		foreach ( $rows as &$row ) {
			$row['context'] = json_decode( $row['context'], true );
			if ( ! is_array( $row['context'] ) ) {
				$row['context'] = array();
			}
		}
		unset( $row );
		return $rows;
	}

	/**
	 * Count open or recently resolved incidents.
	 *
	 * @param string $status Optional status.
	 * @param int    $since Optional Unix timestamp.
	 * @return int
	 */
	public function count_incidents( $status = '', $since = 0 ) {
		global $wpdb;
		$table  = SiteAssure_Utils::table( 'incidents' );
		$status = in_array( $status, array( 'open', 'acknowledged', 'resolved' ), true ) ? $status : '';
		$since  = absint( $since );
		$date_column = 'resolved' === $status ? 'resolved_at' : 'opened_at';
		return absint(
			$wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i WHERE (%s = '' OR status = %s) AND (%d = 0 OR %i >= %s)",
					$table, $status, $status, $since, $date_column, wp_date( 'Y-m-d H:i:s', $since )
				)
			)
		);
	}

	/**
	 * Return likely change events immediately preceding a new incident.
	 *
	 * @return array
	 */
	private function recent_possible_triggers() {
		global $wpdb;
		$table = SiteAssure_Utils::table( 'events' );
		$after = wp_date( 'Y-m-d H:i:s', time() - ( 20 * MINUTE_IN_SECONDS ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT event_type, title, message, created_at FROM %i WHERE created_at >= %s AND event_type NOT IN ('scan_issue','issue_resolved') ORDER BY id DESC LIMIT 5", $table, $after ),
			ARRAY_A
		);
		return array_map(
			static function( $row ) {
				return array(
					'type'       => sanitize_key( $row['event_type'] ),
					'title'      => sanitize_text_field( $row['title'] ),
					'message'    => sanitize_textarea_field( $row['message'] ),
					'created_at' => sanitize_text_field( $row['created_at'] ),
				);
			},
			(array) $rows
		);
	}


	/**
	 * Clear the activity event table while preserving scan history.
	 *
	 * @return bool
	 */
	public function clear_events() {
		global $wpdb;

		$table  = SiteAssure_Utils::table( 'events' );
		$result = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $table ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return false !== $result;
	}

	/**
	 * Delete old events and scans.
	 *
	 * @return void
	 */
	public function cleanup() {
		global $wpdb;
		if ( class_exists( 'SiteAssure_Fatal_Assurance' ) ) { SiteAssure_Fatal_Assurance::cleanup(); }

		$settings = SiteAssure_Utils::get_settings();
		$days     = max( 7, absint( $settings['event_retention_days'] ) );
		$cutoff   = wp_date( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );

		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', SiteAssure_Utils::table( 'events' ), $cutoff ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', SiteAssure_Utils::table( 'scans' ), $cutoff ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE status = 'resolved' AND updated_at < %s", SiteAssure_Utils::table( 'incidents' ), $cutoff ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}
}
