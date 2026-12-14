<?php
/**
 * Local assurance scanner.
 *
 * @package SiteAssure
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Schema sanitizers are implemented in SiteAssure_Utils and validate input types
// as well as values. Register them so PHPCS can follow these explicit boundaries.
// phpcs:set WordPress.Security.ValidatedSanitizedInput customSanitizingFunctions[] siteassure_sanitize_request

class SiteAssure_Scanner {

	/**
	 * Logger.
	 *
	 * @var SiteAssure_Logger
	 */
	private $logger;

	/**
	 * Protected capability monitor.
	 *
	 * @var SiteAssure_Capabilities
	 */
	private $capabilities;

	/**
	 * Form auditor.
	 *
	 * @var SiteAssure_Form_Auditor
	 */
	private $form_auditor;

	/**
	 * Cloud client used only to determine public-monitor ownership.
	 *
	 * @var SiteAssure_Cloud|null
	 */
	private $cloud = null;

	/**
	 * Constructor.
	 *
	 * @param SiteAssure_Logger       $logger Logger.
	 * @param SiteAssure_Form_Auditor $form_auditor Form auditor.
	 * @param SiteAssure_Capabilities $capabilities Protected capability monitor.
	 */
	public function __construct( SiteAssure_Logger $logger, SiteAssure_Form_Auditor $form_auditor, SiteAssure_Capabilities $capabilities ) {
		$this->logger       = $logger;
		$this->form_auditor = $form_auditor;
		$this->capabilities = $capabilities;
	}

	/** Set the cloud client after both scanner and client have been constructed. */
	public function set_cloud( SiteAssure_Cloud $cloud ) {
		$this->cloud = $cloud;
	}

	/**
	 * Run all local checks.
	 *
	 * @param string $source Scan source.
	 * @return array
	 */
	public function run( $source = 'manual' ) {
		$started    = microtime( true );
		$started_at = gmdate( 'Y-m-d\TH:i:s.000\Z' );
		$settings = SiteAssure_Utils::get_settings();
		$checks   = array();

		$checks = array_merge( $checks, $this->check_site_basics() );
		$checks = array_merge( $checks, $this->check_recovery_and_errors() );
		$checks = array_merge( $checks, $this->check_protected_capabilities() );
		$checks = array_merge( $checks, $this->check_critical_pages( $settings['critical_pages'] ) );
		$checks = array_merge( $checks, $this->check_forms( $source ) );
		$checks[] = $this->check_wordpress_mail();
		$checks = array_merge( $checks, $this->check_woocommerce( $settings ) );

		$counts = array(
			'pass'     => 0,
			'warning'  => 0,
			'critical' => 0,
			'info'     => 0,
		);

		foreach ( $checks as $check ) {
			if ( isset( $counts[ $check['status'] ] ) ) {
				++$counts[ $check['status'] ];
			}
		}

		$score  = max( 0, 100 - ( $counts['critical'] * 18 ) - ( $counts['warning'] * 7 ) );
		$status = 'pass';

		if ( $counts['critical'] > 0 ) {
			$status = 'critical';
		} elseif ( $counts['warning'] > 0 ) {
			$status = 'warning';
		}

		$scan = array(
			'scan_version' => SITEASSURE_VERSION,
			'source'       => sanitize_key( $source ),
			'status'       => $status,
			'score'        => $score,
			'counts'      => $counts,
			'checks'      => $checks,
			'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
			'scanned_at'  => SiteAssure_Utils::now_mysql(),
			'started_at'  => $started_at,
			'completed_at'=> gmdate( 'Y-m-d\TH:i:s.000\Z' ),
		);

		$previous = $this->logger->get_latest_scan();
		$scan_id  = $this->logger->save_scan( $scan, $source );
		$scan['id'] = $scan_id;

		$scan['changes'] = $this->record_issue_changes( $previous, $scan );
		$this->store_current_baselines( $scan );
		$this->logger->cleanup();
		do_action( 'siteassure_scan_completed', $scan, sanitize_key( $source ) );

		return $scan;
	}

	/** Compare against the original structure until a change is restored. */
	private function permalink_structure_check() {
		$current = (string) get_option( 'permalink_structure', '' );
		$expected = get_option( 'siteassure_permalink_expected_structure', null );
		$legacy_baseline = null === $expected;
		$previous_scan = $this->logger->get_latest_scan();
		$previous_check = array();
		foreach ( isset( $previous_scan['checks'] ) ? (array) $previous_scan['checks'] : array() as $check ) {
			if ( 'permalinks' === ( $check['id'] ?? '' ) ) { $previous_check = $check; break; }
		}
		$source = 'permalink_baseline';
		if ( null === $expected ) {
			$expected = get_option( 'siteassure_permalink_structure_baseline', null );
			// Older releases advanced the baseline even when reporting a warning.
			// Recover the original comparison from the current warning sequence,
			// including a restoration that was itself incorrectly flagged as drift.
			if ( ! empty( $previous_check['details']['changed'] ) ) {
				foreach ( $this->logger->get_recent_scans( 50 ) as $historical ) {
					foreach ( isset( $historical['checks'] ) ? (array) $historical['checks'] : array() as $check ) {
						if ( 'permalinks' !== ( $check['id'] ?? '' ) ) { continue; }
						if ( empty( $check['details']['changed'] ) ) { break 2; }
						if ( isset( $check['details']['previous_structure'] ) && is_string( $check['details']['previous_structure'] ) ) {
							$expected = $check['details']['previous_structure'];
						}
						break;
					}
				}
			}
			if ( null === $expected ) {
				$snapshot = get_option( 'siteassure_pending_update_snapshot', array() );
				if ( is_array( $snapshot ) && isset( $snapshot['permalink_structure'] ) && is_string( $snapshot['permalink_structure'] ) ) {
					$expected = $snapshot['permalink_structure'];
					$source = 'pending_update_snapshot';
				}
			}
		}
		$initialized = null !== $expected;
		$changed = $initialized && (string) $expected !== $current;
		$restored = $initialized && ! $changed && '' !== $current && ! empty( $previous_check['details']['changed'] )
			&& ( $legacy_baseline || (string) $expected === ( $previous_check['details']['previous_structure'] ?? null ) );
		$label = $this->permalink_structure_label( $current );
		$old_label = $this->permalink_structure_label( (string) $expected );
		$message = $changed
			? sprintf( /* translators: %1$s: original permalink structure, %2$s: current permalink structure. */ __( 'The permalink structure changed from %1$s to %2$s. Existing post URLs may be affected; confirm this change was intentional.', 'site-assurance' ), $old_label, $label )
			: ( $restored ? __( 'The original permalink structure has been restored.', 'site-assurance' )
				: ( '' !== $current ? __( 'A custom permalink structure is enabled.', 'site-assurance' ) : __( 'Plain permalinks are enabled. Some integrations may expect readable URLs.', 'site-assurance' ) ) );
		return $this->check( 'permalinks', 'site', $changed || '' === $current ? 'warning' : 'pass', __( 'Readable permalinks', 'site-assurance' ), $message, array(
			'baseline_initialized' => $initialized, 'changed' => $changed, 'restored' => $restored,
			'previous_structure' => $initialized ? (string) $expected : null, 'current_structure' => $current,
			'change_source' => $source, 'setting_url' => admin_url( 'options-permalink.php' ),
		) );
	}

	/** Display readable names; retain exact templates only in structured evidence. */
	private function permalink_structure_label( $structure ) {
		$structure = trim( (string) $structure );
		$standard = array(
			'' => __( 'Plain', 'site-assurance' ),
			'/%year%/%monthnum%/%day%/%postname%/' => __( 'Day/Name', 'site-assurance' ),
			'/%year%/%monthnum%/%postname%/' => __( 'Month/Name', 'site-assurance' ),
			'/archives/%post_id%' => __( 'Numeric', 'site-assurance' ),
			'/%postname%/' => __( 'Post name', 'site-assurance' ),
		);
		if ( isset( $standard[ $structure ] ) ) {
			return $standard[ $structure ];
		}
		if ( 0 === strpos( $structure, '/index.php/' ) && isset( $standard[ substr( $structure, strlen( '/index.php' ) ) ] ) ) {
			return $standard[ substr( $structure, strlen( '/index.php' ) ) ] . ' (index.php)';
		}
		$tags = array(
			'year' => __( 'Year', 'site-assurance' ), 'monthnum' => __( 'Month', 'site-assurance' ),
			'day' => __( 'Day', 'site-assurance' ), 'hour' => __( 'Hour', 'site-assurance' ),
			'minute' => __( 'Minute', 'site-assurance' ), 'second' => __( 'Second', 'site-assurance' ),
			'post_id' => __( 'Post ID', 'site-assurance' ), 'postname' => __( 'Post name', 'site-assurance' ),
			'category' => __( 'Category', 'site-assurance' ), 'author' => __( 'Author', 'site-assurance' ),
		);
		$readable = preg_replace_callback( '/%([a-z0-9_]+)%/', static function( $match ) use ( $tags ) {
			return $tags[ $match[1] ] ?? str_replace( '_', ' ', $match[1] );
		}, $structure );
		// Text sanitization strips percent-encoded bytes, including the %da in
		// %day%. Readable tag names survive every local and cloud text boundary.
		return sprintf( /* translators: %s: readable custom permalink path. */ __( 'Custom (%s)', 'site-assurance' ), trim( $readable, '/' ) );
	}

	/** Accept an intentional change only when the reviewed structure is still current. */
	public function accept_permalink_structure_baseline( $revision ) {
		$current = (string) get_option( 'permalink_structure', '' );
		if ( '' === $current || ! is_string( $revision ) || ! hash_equals( hash( 'sha256', $current ), $revision ) ) { return false; }
		update_option( 'siteassure_permalink_expected_structure', $current, false );
		update_option( 'siteassure_permalink_structure_baseline', $current, false );
		return true;
	}

	/** Freeze the observed comparison, never a live option that may change mid-scan. */
	private function store_permalink_baseline( $check ) {
		$details = isset( $check['details'] ) && is_array( $check['details'] ) ? $check['details'] : array();
		if ( ! isset( $details['current_structure'] ) || ! is_string( $details['current_structure'] ) ) { return; }
		$expected = ! empty( $details['baseline_initialized'] ) && isset( $details['previous_structure'] ) && is_string( $details['previous_structure'] )
			? $details['previous_structure'] : $details['current_structure'];
		update_option( 'siteassure_permalink_expected_structure', $expected, false );
		update_option( 'siteassure_permalink_structure_baseline', $expected, false );
	}

	/**
	 * Basic site and WordPress checks.
	 *
	 * @return array
	 */
	private function check_site_basics() {
		$checks = array();
		// Configuration health must use the stored settings (or explicit constants),
		// not home_url()/site_url(), which third-party filters can rewrite only for
		// cron, REST, cache-warming, or reverse-proxy requests.
		$home_constant   = defined( 'WP_HOME' ) ? trim( (string) WP_HOME ) : '';
		$site_constant   = defined( 'WP_SITEURL' ) ? trim( (string) WP_SITEURL ) : '';
		$configured_home = '' !== $home_constant ? $home_constant : (string) get_option( 'home', '' );
		$configured_site = '' !== $site_constant ? $site_constant : (string) get_option( 'siteurl', '' );
		$home_scheme     = strtolower( (string) wp_parse_url( trim( $configured_home ), PHP_URL_SCHEME ) );
		$site_scheme     = strtolower( (string) wp_parse_url( trim( $configured_site ), PHP_URL_SCHEME ) );
		$forwarded_proto = isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) && is_string( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) ? siteassure_sanitize_request( wp_unslash( $_SERVER['HTTP_X_FORWARDED_PROTO'] ), 'proxy_schemes' ) : array();
		$cf_scheme       = isset( $_SERVER['HTTP_CF_VISITOR'] ) && is_string( $_SERVER['HTTP_CF_VISITOR'] ) ? siteassure_sanitize_request( wp_unslash( $_SERVER['HTTP_CF_VISITOR'] ), 'cf_visitor_scheme' ) : '';
		$https_configured = 'https' === $home_scheme && 'https' === $site_scheme;
		$https_request    = is_ssl() || in_array( 'https', $forwarded_proto, true ) || 'https' === $cf_scheme;
		$https_healthy    = $https_configured || $https_request;

		$checks[] = $this->check(
			'site_https',
			'site',
			$https_healthy ? 'pass' : 'warning',
			__( 'Secure site connection', 'site-assurance' ),
			$https_configured
				? __( 'The WordPress home and site addresses are configured for HTTPS.', 'site-assurance' )
				: ( $https_request
					? __( 'This request is securely using HTTPS through the web server or reverse proxy.', 'site-assurance' )
					: __( 'WordPress is not configured to use HTTPS for both its home and site addresses.', 'site-assurance' ) ),
			array(
				'url'                    => home_url( '/' ),
				'configured_home_url'    => esc_url_raw( $configured_home ),
				'configured_site_url'    => esc_url_raw( $configured_site ),
				'home_scheme'            => $home_scheme,
				'site_scheme'            => $site_scheme,
				'https_request_detected' => (bool) $https_request,
				'configuration_source'   => ( '' !== $home_constant || '' !== $site_constant ) ? 'constants_and_options' : 'wordpress_options',
			)
		);

		$checks[] = $this->permalink_structure_check();

		$schedule = SiteAssure_Utils::get_schedule_status();
		$checks[] = $this->check(
			'automatic_assurance_schedule',
			'site',
			$schedule['status'],
			$schedule['title'],
			$schedule['message'],
			array(
				'last_started'   => $schedule['last_started'],
				'last_completed' => $schedule['last_completed'],
				'next_scheduled' => $schedule['next_scheduled'],
				'wp_cron_off'    => $schedule['wp_cron_off'],
			)
		);

		$discourage_indexing = '0' === (string) get_option( 'blog_public', '1' );
		$protected_staging  = SiteAssure_Utils::has_site_access_credentials();
		$visibility_status  = $discourage_indexing ? ( $protected_staging ? 'info' : 'warning' ) : 'pass';
		$checks[] = $this->check(
			'sitewide_search_visibility',
			'site',
			$visibility_status,
			__( 'Sitewide search engine visibility', 'site-assurance' ),
			$discourage_indexing
				? ( $protected_staging
					? __( 'WordPress discourages search indexing, which is expected for this HTTP-authenticated staging site.', 'site-assurance' )
					: __( 'WordPress is configured to discourage search engines from indexing the entire site. Confirm this is intentional.', 'site-assurance' ) )
				: __( 'WordPress is configured to allow search engines to index the site.', 'site-assurance' ),
			array(
				'setting_url'       => admin_url( 'options-reading.php' ),
				'blog_public'       => $discourage_indexing ? 0 : 1,
				'protected_staging' => $protected_staging,
			)
		);

		$checks[] = $this->check(
			'plugin_inventory',
			'plugins',
			'info',
			__( 'Active plugin inventory', 'site-assurance' ),
			sprintf(
				/* translators: %d: number of active plugins. */
				_n( '%d plugin is active.', '%d plugins are active.', count( (array) get_option( 'active_plugins', array() ) ), 'site-assurance' ),
				count( (array) get_option( 'active_plugins', array() ) )
			)
		);

		return $checks;
	}

	/**
	 * Recovery mode and fatal error checks.
	 *
	 * @return array
	 */
	private function check_recovery_and_errors() {
		$checks = array();
		$paused = array();

		if ( function_exists( 'wp_is_recovery_mode' ) && wp_is_recovery_mode() && function_exists( 'wp_paused_plugins' ) ) {
			$paused = wp_paused_plugins()->get_all();
		}

		if ( $paused ) {
			$names = array_keys( $paused );
			$checks[] = $this->check(
				'paused_plugins',
				'plugins',
				'critical',
				__( 'Plugins paused by Recovery Mode', 'site-assurance' ),
				sprintf(
					/* translators: %s: comma-separated plugin slugs. */
					__( 'WordPress has paused: %s', 'site-assurance' ),
					implode( ', ', array_map( 'sanitize_text_field', $names ) )
				),
				array( 'plugins' => $paused )
			);
		} else {
			$checks[] = $this->check(
				'paused_plugins',
				'plugins',
				'pass',
				__( 'Recovery Mode plugin status', 'site-assurance' ),
				__( 'No plugin is paused in the current Recovery Mode session.', 'site-assurance' )
			);
		}

		$recent_fatals = $this->get_recent_fatal_events();
		if ( class_exists( 'SiteAssure_Fatal_Impact' ) ) {
			$assessment = SiteAssure_Fatal_Impact::assessment( $recent_fatals );
			$checks[] = $this->check( 'recent_fatal_errors', 'plugins', $assessment['status'], $assessment['title'], $assessment['message'], $assessment['details'] );
			return $checks;
		}
		if ( class_exists( 'SiteAssure_Fatal_Assurance' ) ) { $recent_fatals = SiteAssure_Fatal_Assurance::reconcile_events( $recent_fatals ); }
		$groups = class_exists( 'SiteAssure_Fatal_Assurance' ) ? SiteAssure_Fatal_Assurance::groups( $recent_fatals ) : array();
		$actionable = array(); $evidence_events = array(); $pending = false; $normal = false;
		foreach ( $recent_fatals as $event ) {
			$group_id = isset( $event['context']['update_group_id'] ) ? $event['context']['update_group_id'] : '';
			if ( ! isset( $groups[ $group_id ] ) ) { $actionable[] = $event; $evidence_events[] = $event; $normal = true; continue; }
			$group = $groups[ $group_id ];
			if ( 'resolved' !== $group['state'] ) { $evidence_events[] = $event; }
			if ( 'confirmed' === $group['state'] ) { $actionable[] = $event; }
			if ( in_array( $group['state'], array( 'pending', 'inconclusive' ), true ) ) { $pending = true; }
		}
		$evidence = array( 'events' => $evidence_events, 'update_fatal_policy' => 'update-v1',
			'has_normal_fatal' => $normal, 'update_fatal_groups' => array_values( $groups ) );
		if ( $groups && ! $actionable ) {
			$checks[] = $this->check( 'recent_fatal_errors', 'plugins', $pending ? 'info' : 'pass',
				$pending ? __( 'Update-related fatal error awaiting confirmation', 'site-assurance' ) : __( 'Update-related fatal error did not recur', 'site-assurance' ),
				$pending ? __( 'A fatal error was recorded during an update. Fresh public checks must complete before this is treated as a critical issue. Blocked or incomplete verification remains inconclusive.', 'site-assurance' )
					: __( 'Fresh public checks passed after the update and no further matching fatal was observed during confirmation. The original error is retained in activity history.', 'site-assurance' ), $evidence );
			return $checks;
		}
		$recent_fatals = $actionable;
		if ( $recent_fatals ) {
			$checks[] = $this->check(
				'recent_fatal_errors',
				'plugins',
				'critical',
				$groups && ! $normal ? __( 'Update-related failure confirmed', 'site-assurance' ) : __( 'Recent fatal errors detected', 'site-assurance' ),
				$groups && ! $normal ? __( 'An error was recorded during the update. After the settling period, SiteAssure observed a new matching fatal or confirmed a continuing public-page failure.', 'site-assurance' ) : sprintf(
					/* translators: %d: number of recent fatal errors. */
					_n( '%d fatal error was recorded in the last 24 hours.', '%d fatal errors were recorded in the last 24 hours.', count( $recent_fatals ), 'site-assurance' ),
					count( $recent_fatals )
				),
				$evidence
			);
		} else {
			$checks[] = $this->check(
				'recent_fatal_errors',
				'plugins',
				'pass',
				__( 'Recent fatal errors', 'site-assurance' ),
				__( 'No fatal errors have been captured in the last 24 hours.', 'site-assurance' )
			);
		}

		return $checks;
	}

	/** Reuse the existing challenge detector for focused fatal verification. */
	public function fatal_verification_access_blocked( $code, $headers, $body ) {
		return (bool) $this->detect_access_challenge( $code, $headers, $body );
	}

	/** Replace only the fatal check; do not run forms, checkout or unrelated detectors. */
	public function refresh_fatal_assurance() {
		$previous = $this->logger->get_latest_scan();
		$fresh = array_filter( $this->check_recovery_and_errors(), static function( $check ) { return 'recent_fatal_errors' === $check['id']; } );
		$scan = $this->save_focused_scan( $previous, array( 'recent_fatal_errors' ), $fresh, 'fatal_confirmation' );
		$scan['changes'] = $this->record_issue_changes( $previous, $scan, true );
		do_action( 'siteassure_scan_completed', $scan, 'fatal_confirmation' );
		return $scan;
	}


	/**
	 * Check protected plugins and business capabilities.
	 *
	 * @return array
	 */
	private function check_protected_capabilities() {
		$results = $this->capabilities->evaluate();
		$checks  = array();

		if ( ! $results ) {
			return array(
				$this->check(
					'protected_capabilities_empty',
					'capabilities',
					'info',
					__( 'Protected functionality', 'site-assurance' ),
					__( 'No plugins are currently protected. Select important plugins under Monitoring; related plugin families will be grouped automatically.', 'site-assurance' )
				),
			);
		}

		foreach ( $results as $id => $result ) {
			$details = array( 'result' => $result );
			if ( ! empty( $result['notification_suppressed'] ) ) {
				$details['notification_suppressed'] = true;
				$details['suppression_reason']       = isset( $result['suppression_reason'] ) ? sanitize_key( $result['suppression_reason'] ) : 'intentional_admin_change';
			}
			$checks[] = $this->check(
				'protected_' . sanitize_key( str_replace( ':', '_', $id ) ),
				'capabilities',
				'pass' === $result['status'] ? 'pass' : 'critical',
				$result['title'],
				$result['message'],
				$details
			);
		}

		foreach ( $this->capabilities->get_capabilities() as $id => $capability ) {
			if ( empty( $capability['page_url'] ) ) {
				continue;
			}
			$checks[] = $this->check_capability_page( $id, $capability );
		}

		return $checks;
	}

	/**
	 * Confirm that a representative public page for a protected function remains reachable.
	 *
	 * @param string $id Capability ID.
	 * @param array  $capability Capability definition.
	 * @return array
	 */
	private function check_capability_page( $id, $capability ) {
		$url = SiteAssure_Utils::sanitize_monitor_url( $capability['page_url'] );
		$key = 'capability_page_' . sanitize_key( $id );
		if ( ! $url ) {
			return $this->check( $key, 'capabilities', 'warning', $capability['name'], __( 'The representative public page URL is invalid.', 'site-assurance' ) );
		}

		$response = wp_remote_get(
			add_query_arg( 'siteassure_check', time(), $url ),
			array(
				'timeout'     => 30,
				'redirection' => 5,
				'headers'     => array( 'Cache-Control' => 'no-cache', 'Pragma' => 'no-cache' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $this->check( $key, 'capabilities', 'critical', sprintf( /* translators: %s: form or protected-function name. */ __( '%s public page', 'site-assurance' ), $capability['name'] ), $response->get_error_message(), array( 'url' => $url ) );
		}

		$code = absint( wp_remote_retrieve_response_code( $response ) );
		$body = (string) wp_remote_retrieve_body( $response );
		if ( $code < 200 || $code >= 400 ) {
			return $this->check(
				$key,
				'capabilities',
				'critical',
				sprintf( /* translators: %s: form or protected-function name. */ __( '%s public page', 'site-assurance' ), $capability['name'] ),
				sprintf( /* translators: %d: HTTP status code. */ __( 'The representative page returned HTTP %d.', 'site-assurance' ), $code ),
				array( 'url' => $url, 'http' => $code )
			);
		}

		if ( 'bookly' === $id && preg_match( '/\[bookly(?:-|_)[^\]]*\]/i', wp_strip_all_tags( $body ) ) ) {
			return $this->check(
				$key,
				'capabilities',
				'critical',
				sprintf( /* translators: %s: form or protected-function name. */ __( '%s public page', 'site-assurance' ), $capability['name'] ),
				__( 'The page loads, but visible Bookly shortcode text was detected instead of a rendered booking interface.', 'site-assurance' ),
				array( 'url' => $url, 'http' => $code )
			);
		}

		return $this->check(
			$key,
			'capabilities',
			'pass',
			sprintf( /* translators: %s: form or protected-function name. */ __( '%s public page', 'site-assurance' ), $capability['name'] ),
			__( 'The representative public page is reachable.', 'site-assurance' ),
			array( 'url' => $url, 'http' => $code )
		);
	}

	/**
	 * Check monitored pages.
	 *
	 * @param array $pages Pages.
	 * @return array
	 */
	private function check_critical_pages( $pages ) {
		$checks             = array();
		$sitewide_noindex   = '0' === (string) get_option( 'blog_public', '1' );

		if ( empty( $pages ) || ! is_array( $pages ) ) {
			return array(
				$this->check(
					'critical_pages_empty',
					'pages',
					'warning',
					__( 'Critical pages are not configured', 'site-assurance' ),
					__( 'Add the pages that must remain accessible, such as Contact, Cart, and Checkout.', 'site-assurance' )
				),
			);
		}

		foreach ( $pages as $index => $page ) {
			$label = isset( $page['label'] ) ? sanitize_text_field( $page['label'] ) : __( 'Critical page', 'site-assurance' );
			$url   = isset( $page['url'] ) ? SiteAssure_Utils::sanitize_monitor_url( $page['url'] ) : '';
			$key   = 'critical_page_' . absint( $index );

			if ( ! $url ) {
				$checks[] = $this->check(
					$key,
					'pages',
					'warning',
					$label,
					__( 'The configured URL is invalid.', 'site-assurance' )
				);
				continue;
			}

			$post_id = isset( $page['post_id'] ) ? absint( $page['post_id'] ) : 0;
			if ( ! $post_id && $this->is_local_url( $url ) ) {
				$post_id = absint( url_to_postid( $url ) );
				if ( $post_id ) {
					$this->remember_critical_page_post_id( $index, $post_id );
				}
			}

			if ( $post_id ) {
				$tracked_post = get_post( $post_id );
				if ( ! $tracked_post || 'trash' === $tracked_post->post_status ) {
					$checks[] = $this->check(
						$key,
						'pages',
						'critical',
						$label,
						__( 'The tracked WordPress page was deleted or moved to the Trash.', 'site-assurance' ),
						array( 'url' => $url, 'post_id' => $post_id, 'deleted' => true )
					);
					continue;
				}

				if ( 'publish' !== $tracked_post->post_status ) {
					$checks[] = $this->check(
						$key,
						'pages',
						'critical',
						$label,
						sprintf(
							/* translators: %s: WordPress post status. */
							__( 'The tracked page is no longer published. Its current status is %s.', 'site-assurance' ),
							$tracked_post->post_status
						),
						array( 'url' => $url, 'post_id' => $post_id, 'post_status' => $tracked_post->post_status )
					);
					continue;
				}
			} elseif ( $this->is_local_url( $url ) && $this->find_trashed_post_for_url( $url ) ) {
				$checks[] = $this->check(
					$key,
					'pages',
					'critical',
					$label,
					__( 'A WordPress page matching this monitored URL is in the Trash.', 'site-assurance' ),
					array( 'url' => $url, 'deleted' => true )
				);
				continue;
			}

			// The cloud already performs an independent public HTTP request for every
			// configured critical page. When it is active, keep this scan focused on
			// authoritative WordPress publication state and avoid a second server-side
			// loopback request that local firewalls can block.
			if ( $this->cloud && $this->cloud->is_reporting_active() ) {
				$baseline = $this->get_critical_page_content_baseline( $url );
				$checks[] = $this->check(
					$key,
					'pages',
					'info',
					$label,
					$post_id
						? __( 'The WordPress page is published. Public response and rendered-content analysis are delegated to the connected cloud monitor.', 'site-assurance' )
						: __( 'Public response and rendered-content analysis are delegated to the connected cloud monitor.', 'site-assurance' ),
					array(
						'url'                              => $url,
						'post_id'                          => $post_id,
						'cloud_public_authority'           => true,
						'content_scan_delegated'           => true,
						'content_detector_completed' => false,
						'baseline_word_count'        => isset( $baseline['word_count'] ) ? absint( $baseline['word_count'] ) : null,
					)
				);
				continue;
			}

			$test_url = add_query_arg( '_siteassure_scan', wp_generate_password( 8, false, false ), $url );
			$response = wp_safe_remote_get(
				$test_url,
				array(
					'timeout'     => 30,
					'redirection' => 5,
					'user-agent'  => SiteAssure_Utils::monitoring_user_agent(),
					'headers'     => array(
						'Cache-Control' => 'no-cache, no-store, max-age=0',
						'Pragma'        => 'no-cache',
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				$error_message = $response->get_error_message();
				$timed_out    = false !== stripos( $error_message, 'cURL error 28' ) || false !== stripos( $error_message, 'timed out' );
				$checks[] = $this->check(
					$key,
					'pages',
					'critical',
					$label,
					$timed_out ? __( 'The page did not respond within 30 seconds.', 'site-assurance' ) : $error_message,
					array(
						'url'          => $url,
						'post_id'      => $post_id,
						'error_code'   => $response->get_error_code(),
						'error_message'=> $error_message,
						'timed_out'    => $timed_out,
					'timeout_ms'   => 30000,
					)
				);
				continue;
			}

			$code      = (int) wp_remote_retrieve_response_code( $response );
			$body      = (string) wp_remote_retrieve_body( $response );
			$headers   = wp_remote_retrieve_headers( $response );
			$final_url = $this->response_final_url( $response, $url );
			$access_challenge = $this->detect_access_challenge( $code, $headers, $body );
			if ( $access_challenge ) {
				$protected_page = $this->is_likely_protected_url( $final_url );
				$challenge_label = $this->access_challenge_label( $access_challenge );
				$cloud_authority = $this->cloud_owns_public_availability( $post_id, $url );
				$checks[] = $this->check(
					$key . '_security_challenge',
					'pages',
					$cloud_authority ? 'info' : 'warning',
					$label,
					$cloud_authority
						? sprintf(
							/* translators: %s: challenge provider. */
							__( 'This server-side verification was blocked by a %s. The connected cloud monitor remains responsible for public page availability, so this local result does not lower the assurance score.', 'site-assurance' ),
							$challenge_label
						)
						: sprintf(
							/* translators: 1: challenge provider, 2: optional protected-page note. */
							__( 'The page is protected by a %1$s. SiteAssure could not verify it anonymously%2$s; this is not treated as a page outage.', 'site-assurance' ),
							$challenge_label,
							$protected_page ? __( ' (this may be intentional for a login or account page)', 'site-assurance' ) : ''
						),
					array(
						'url'                    => $url,
						'final_url'              => $final_url,
						'post_id'                => $post_id,
						'http'                   => $code,
						'access_challenge'       => $access_challenge,
						'likely_protected_page'  => $protected_page,
						'content_type'           => $this->response_header_value( $headers, 'content-type' ),
						'local_access_blocked'   => true,
						'cloud_public_authority' => $cloud_authority,
					)
				);
				continue;
			}

			// A connected cloud monitor is the authoritative observer for public HTTP
			// availability. Some WordPress firewalls block a site's own loopback GET
			// while allowing the independent cloud request, so retain the local 401/403
			// as diagnostics without opening an outage or reducing the local score.
			if ( in_array( $code, array( 401, 403 ), true ) && $this->cloud_owns_public_availability( $post_id, $url ) ) {
				$checks[] = $this->check(
					$key,
					'pages',
					'info',
					$label,
					sprintf(
						/* translators: %d: HTTP status code. */
						__( 'The server blocked this local verification with HTTP %d. The connected cloud monitor remains responsible for public page availability, so this local result does not lower the assurance score.', 'site-assurance' ),
						$code
					),
					array(
						'url'                    => $url,
						'final_url'              => $final_url,
						'post_id'                => $post_id,
						'http'                   => $code,
						'local_access_blocked'   => true,
						'cloud_public_authority' => true,
						'content_detector_completed' => false,
					)
				);
				continue;
			}

			if ( $this->is_expected_empty_cart_checkout_redirect( $url, $final_url, $code ) ) {
				$this->clear_critical_page_content_baseline( $url );
				$checks[] = $this->check(
					$key,
					'pages',
					'pass',
					$label,
					__( 'WooCommerce redirected the empty checkout session to the cart page. This is expected until a product is added.', 'site-assurance' ),
					array(
						'url'               => $url,
						'final_url'         => $final_url,
						'post_id'           => $post_id,
						'http'              => $code,
						'expected_redirect' => 'empty_cart_to_cart',
					)
				);
				continue;
			}

			$status  = $code >= 200 && $code < 400 ? 'pass' : 'critical';
			if ( $this->response_looks_like_not_found( $code, $body ) ) {
				$status = 'critical';
			}
			$message = 'critical' === $status && $this->response_looks_like_not_found( $code, $body )
				? __( 'The monitored page could not be found. It may have been deleted, moved, or unpublished.', 'site-assurance' )
				: sprintf(
					/* translators: %d: HTTP status code. */
					__( 'The page returned HTTP %d.', 'site-assurance' ),
					$code
				);

			$analysis      = $this->adjust_woocommerce_page_analysis( $url, $body, $this->analyze_page_content( $body ) );
			$robots_header = isset( $headers['x-robots-tag'] ) ? (string) $headers['x-robots-tag'] : '';
			$has_noindex   = false !== stripos( $robots_header, 'noindex' ) || (bool) preg_match( '/<meta[^>]+name=["\']robots["\'][^>]+content=["\'][^"\']*noindex/i', $body );
			$findings      = array();
			$finding_keys  = array();

			$baseline            = $this->get_critical_page_content_baseline( $url );
			$refresh             = $this->get_critical_page_content_refresh( $url );
			$baseline_word_count = isset( $baseline['word_count'] ) ? absint( $baseline['word_count'] ) : null;
			if ( 'woocommerce-empty-cart' === $analysis['content_source'] && null !== $baseline_word_count && $baseline_word_count > max( 20, absint( $analysis['word_count'] ) * 3 ) ) {
				if ( $this->accept_critical_page_content_baseline( $url, $analysis['word_count'], false ) ) $baseline_word_count = absint( $analysis['word_count'] );
			}
			$content_baseline_warning = false;
			$refresh_pending          = false;
			if ( 'pass' === $status ) {
				$refresh_revision = isset( $refresh['revision'] ) ? sanitize_text_field( $refresh['revision'] ) : '';
				$baseline_revision = isset( $baseline['content_revision'] ) ? sanitize_text_field( $baseline['content_revision'] ) : '';
				$refresh_pending  = $refresh_revision && ! hash_equals( $refresh_revision, $baseline_revision );
				$refresh_age      = ! empty( $refresh['requested_at_unix'] ) ? max( 0, time() - absint( $refresh['requested_at_unix'] ) ) : 0;
				$refresh_ready    = $refresh_pending
					&& empty( $analysis['builder_artifacts'] )
					&& ( null === $baseline_word_count || absint( $analysis['word_count'] ) !== $baseline_word_count || $refresh_age >= 5 * MINUTE_IN_SECONDS );

				if ( $refresh_ready ) {
					if ( $this->accept_critical_page_content_baseline( $url, $analysis['word_count'], false, $refresh_revision ) ) {
						$baseline_word_count = absint( $analysis['word_count'] );
						$refresh_pending     = false;
					}
				} elseif ( null === $baseline_word_count && empty( $analysis['builder_artifacts'] ) ) {
					if ( $this->accept_critical_page_content_baseline( $url, $analysis['word_count'], false ) ) $baseline_word_count = absint( $analysis['word_count'] );
				} elseif ( null !== $baseline_word_count && ! $refresh_pending ) {
					$drop_words = max( 0, $baseline_word_count - absint( $analysis['word_count'] ) );
					$drop_ratio = $baseline_word_count > 0 ? absint( $analysis['word_count'] ) / $baseline_word_count : 1;
					if ( $baseline_word_count >= 20 && $drop_words >= 20 && $drop_ratio < 0.5 ) {
						$content_baseline_warning = true;
						$finding_keys[] = 'critical_page_content_reduced';
						$findings[] = sprintf(
							/* translators: 1: detected word count, 2: accepted page baseline. */
							__( 'Primary page content fell to %1$d words from an accepted baseline of %2$d words.', 'site-assurance' ),
							$analysis['word_count'],
							$baseline_word_count
						);
					}
				}

				if ( ! empty( $analysis['builder_artifacts'] ) ) {
					foreach ( $analysis['builder_artifacts'] as $builder_artifact ) {
						$finding_keys[] = 'visible_builder_shortcode:' . sanitize_key( $builder_artifact );
					}
					$findings[] = sprintf(
						/* translators: %s: comma-separated builder names. */
						__( 'Visible page-builder shortcode markup was detected (%s).', 'site-assurance' ),
						implode( ', ', $analysis['builder_artifacts'] )
					);
				}
				if ( $findings ) {
					$status = 'warning';
					$message = 1 === count( $findings )
						? $findings[0]
						: sprintf(
							/* translators: 1: finding count, 2: semicolon-separated findings. */
							__( 'The page loaded with %1$d findings: %2$s', 'site-assurance' ),
							count( $findings ),
							implode( ' ', $findings )
						);
				}
			}

			$checks[] = $this->check(
				$key,
				'pages',
				$status,
				$label,
				$message,
				array(
					'url'               => $url,
					'final_url'         => $final_url,
					'post_id'           => $post_id,
					'http'              => $code,
					'noindex'            => $has_noindex,
					'noindex_informational'=> $has_noindex,
					'sitewide_noindex'   => $sitewide_noindex,
					'word_count'                       => $analysis['word_count'],
					'baseline_word_count'              => $baseline_word_count,
					'content_baseline_warning'         => $content_baseline_warning,
					'content_baseline_refresh_pending' => ! empty( $refresh_pending ),
					'content_source'                   => $analysis['content_source'],
					'content_detector_completed'       => in_array( $status, array( 'pass', 'warning' ), true ),
					'builder_artifacts'                => $analysis['builder_artifacts'],
					'finding_keys'                     => array_values( array_unique( $finding_keys ) ),
					'findings'                         => $findings,
				)
			);
		}

		return $checks;
	}

	/**
	 * Whether a current cloud connection owns public availability decisions.
	 *
	 * Local WordPress state checks continue to run either way; this only prevents
	 * a loopback-only firewall denial from competing with independent cloud HTTP
	 * monitoring.
	 *
	 * @return bool
	 */
	private function cloud_owns_public_availability( $post_id, $url ) {
		if ( ! $this->cloud || ! $this->cloud->is_reporting_active() ) {
			return false;
		}
		$settings = SiteAssure_Utils::get_settings();
		$home     = strtolower( untrailingslashit( SiteAssure_Utils::sanitize_monitor_url( home_url( '/' ) ) ) );
		$current  = strtolower( untrailingslashit( SiteAssure_Utils::sanitize_monitor_url( $url ) ) );
		$monitor_key = ! empty( $settings['cloud_uptime_monitoring'] ) && $home && $home === $current
			? 'uptime:primary'
			: ( absint( $post_id )
				? 'critical-page:post-' . absint( $post_id )
				: 'critical-page:' . substr( sha1( $current ), 0, 20 ) );
		$score = $this->cloud->get_monitoring_score();
		foreach ( isset( $score['component_results'] ) ? (array) $score['component_results'] : array() as $component ) {
			if ( ! is_array( $component ) || $monitor_key !== ( isset( $component['monitor_key'] ) ? $component['monitor_key'] : '' ) ) {
				continue;
			}
			$observed_at = ! empty( $component['observed_at'] ) ? strtotime( $component['observed_at'] ) : 0;
			return $observed_at && $observed_at >= time() - ( 2 * HOUR_IN_SECONDS );
		}
		return false;
	}



	/** Return the final URL after WordPress HTTP redirects. */
	private function response_final_url( $response, $fallback ) {
		if ( is_array( $response ) && ! empty( $response['http_response'] ) && is_object( $response['http_response'] ) && is_callable( array( $response['http_response'], 'get_response_object' ) ) ) {
			$object = $response['http_response']->get_response_object();
			if ( is_object( $object ) && ! empty( $object->url ) ) {
				return esc_url_raw( (string) $object->url );
			}
		}
		return esc_url_raw( $fallback );
	}

	/** Recognize WooCommerce's intentional empty-cart checkout redirect. */
	private function is_expected_empty_cart_checkout_redirect( $requested_url, $final_url, $code ) {
		if ( absint( $code ) < 200 || absint( $code ) >= 400 || ! SiteAssure_Utils::is_woocommerce_active() || ! function_exists( 'wc_get_checkout_url' ) || ! function_exists( 'wc_get_cart_url' ) ) {
			return false;
		}
		$normalize = static function ( $value ) {
			$value = remove_query_arg( '_siteassure_scan', (string) $value );
			return strtolower( untrailingslashit( esc_url_raw( $value ) ) );
		};
		return $normalize( $requested_url ) === $normalize( wc_get_checkout_url() )
			&& $normalize( $final_url ) === $normalize( wc_get_cart_url() );
	}

	/** Use the rendered empty-cart message instead of hidden WooCommerce template text. */
	private function adjust_woocommerce_page_analysis( $url, $body, $analysis ) {
		if ( ! SiteAssure_Utils::is_woocommerce_active() || ! function_exists( 'wc_get_cart_url' ) ) {
			return $analysis;
		}
		$normalize = static function ( $value ) {
			return strtolower( untrailingslashit( esc_url_raw( remove_query_arg( '_siteassure_scan', (string) $value ) ) ) );
		};
		if ( $normalize( $url ) !== $normalize( wc_get_cart_url() ) ) {
			return $analysis;
		}

		$texts = array();
		$patterns = array(
			'#<([a-z0-9]+)[^>]*class=["\'][^"\']*(?:cart-empty|wc-block-cart__empty-cart__title|wc-block-cart__empty-cart__description)[^"\']*["\'][^>]*>(.*?)</\1>#is',
			'#<([a-z0-9]+)[^>]*data-testid=["\'][^"\']*empty-cart[^"\']*["\'][^>]*>(.*?)</\1>#is',
		);
		foreach ( $patterns as $pattern ) {
			if ( preg_match_all( $pattern, (string) $body, $matches ) ) {
				foreach ( (array) $matches[2] as $match ) {
					$match = $this->normalize_visible_text( wp_strip_all_tags( $match, true ) );
					if ( $match ) {
						$texts[] = $match;
					}
				}
			}
		}
		if ( ! $texts && preg_match( '/>([^<>]{0,160}(?:cart|bag)[^<>]{0,80}empty[^<>]{0,160})</iu', (string) $body, $match ) ) {
			$texts[] = $this->normalize_visible_text( wp_strip_all_tags( $match[1], true ) );
		}
		if ( $texts ) {
			$analysis['word_count']     = $this->count_words( implode( ' ', array_unique( $texts ) ) );
			$analysis['content_source'] = 'woocommerce-empty-cart';
		}
		return $analysis;
	}



	/**
	 * Accept a page-specific content baseline.
	 *
	 * @param string $url Monitored URL.
	 * @param int    $word_count Current primary-content word count.
	 * @param bool   $accepted_by_user Whether this was an explicit acknowledgement.
	 * @param string $content_revision Optional intentional-edit revision now represented by this baseline.
	 * @return bool Whether the baseline was saved without replacing a concurrent decision.
	 */
	public function accept_critical_page_content_baseline( $url, $word_count, $accepted_by_user = true, $content_revision = '' ) {
		$url = SiteAssure_Utils::sanitize_monitor_url( $url );
		if ( ! $url ) {
			return false;
		}
		$stored_baselines = get_option( 'siteassure_critical_page_content_baselines', null );
		$baselines = $stored_baselines;
		$baselines = is_array( $baselines ) ? $baselines : array();
		$key = sha1( strtolower( untrailingslashit( $url ) ) );
		$accepted_at = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$previous_at = ! empty( $baselines[ $key ]['updated_at_utc'] ) ? $baselines[ $key ]['updated_at_utc'] : '';
		if ( $previous_at ) {
			try {
				$previous_date = new DateTimeImmutable( $previous_at );
				if ( $previous_date >= $accepted_at ) $accepted_at = $previous_date->modify( '+1 millisecond' );
			} catch ( Exception $error ) { /* A malformed legacy timestamp does not prevent a new local decision. */ }
		}
		$baselines[ $key ] = array(
			'url'              => esc_url_raw( $url ),
			'word_count'       => absint( $word_count ),
			'accepted_by_user' => $accepted_by_user ? 1 : 0,
			'updated_at'       => SiteAssure_Utils::now_mysql(),
			'updated_at_utc'   => $accepted_at->format( 'Y-m-d\TH:i:s.v\Z' ),
			'source'           => 'local',
			'content_revision' => sanitize_text_field( $content_revision ),
		);
		return SiteAssure_Utils::compare_and_save_content_baselines( $stored_baselines, $baselines );
	}

	/**
	 * Record an authenticated edit to a monitored WordPress page.
	 *
	 * The revision token lets the next clean rendered-content observation become
	 * the new baseline instead of treating the administrator's change as damage.
	 * Autosaves, revisions, imports, and unauthenticated programmatic writes are
	 * intentionally excluded.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post Saved post.
	 * @param bool    $update Whether an existing post was updated.
	 * @return void
	 */
	public function observe_critical_page_update( $post_id, $post, $update ) {
		$post_id = absint( $post_id );
		if ( ! $update || ! $post_id || ! is_object( $post ) || 'publish' !== $post->post_status ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		if ( ! is_user_logged_in() || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$settings = SiteAssure_Utils::get_settings();
		$matched  = array();
		$permalink = SiteAssure_Utils::form_page_permalink( $post_id );
		$permalink = $permalink ? strtolower( untrailingslashit( SiteAssure_Utils::sanitize_monitor_url( $permalink ) ) ) : '';
		foreach ( isset( $settings['critical_pages'] ) ? (array) $settings['critical_pages'] : array() as $page ) {
			$url = ! empty( $page['url'] ) ? SiteAssure_Utils::sanitize_monitor_url( $page['url'] ) : '';
			if ( ! $url ) {
				continue;
			}
			$page_post_id = absint( isset( $page['post_id'] ) ? $page['post_id'] : 0 );
			$page_url     = strtolower( untrailingslashit( $url ) );
			if ( $page_post_id === $post_id || ( ! $page_post_id && $permalink && hash_equals( $page_url, $permalink ) ) ) {
				$matched[ sha1( $page_url ) ] = esc_url_raw( $url );
				$change = $this->critical_page_permalink_change( $page );
				if ( $change ) {
					$observed = (array) get_option( 'siteassure_page_permalink_edits', array() );
					if ( ( $observed[ $post_id ]['revision'] ?? '' ) !== $change['revision'] ) {
						$observed[ $post_id ] = array(
							'revision' => $change['revision'],
							'editor' => sanitize_text_field( wp_get_current_user()->display_name ),
							'edited_at' => gmdate( 'c' ),
						);
						update_option( 'siteassure_page_permalink_edits', $observed, false );
					}
				}
			}
		}
		if ( $this->cloud && $this->cloud->is_reporting_active() && ! empty( $settings['cloud_uptime_monitoring'] ) && absint( get_option( 'page_on_front' ) ) === $post_id ) {
			$homepage_url = SiteAssure_Utils::sanitize_monitor_url( home_url( '/' ) );
			if ( $homepage_url ) {
				$matched[ sha1( strtolower( untrailingslashit( $homepage_url ) ) ) ] = esc_url_raw( $homepage_url );
			}
		}
		if ( ! $matched ) {
			return;
		}

		$refreshes    = get_option( 'siteassure_critical_page_content_refreshes', array() );
		$refreshes    = is_array( $refreshes ) ? $refreshes : array();
		$revision     = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : sha1( uniqid( (string) $post_id, true ) );
		$requested_at = gmdate( 'Y-m-d\TH:i:s.000\Z' );
		foreach ( $matched as $key => $url ) {
			$refreshes[ $key ] = array(
				'url'               => $url,
				'post_id'           => $post_id,
				'revision'          => sanitize_text_field( $revision ),
				'requested_at'      => $requested_at,
				'requested_at_unix' => time(),
			);
		}
		update_option( 'siteassure_critical_page_content_refreshes', $refreshes, false );
		do_action( 'siteassure_critical_page_content_changed', $post_id, array_values( $matched ), $revision );
	}

	/** Determine a changed permalink from the saved WordPress object. */
	public function critical_page_permalink_change( $page ) {
		$id = absint( $page['post_id'] ?? 0 );
		$post = $id ? get_post( $id ) : null;
		if ( ! $post || 'publish' !== $post->post_status || ! empty( $post->post_password ) ) {
			return array();
		}
		$old = SiteAssure_Utils::sanitize_monitor_url( $page['url'] ?? '' );
		$new = SiteAssure_Utils::form_page_permalink( $id );
		if ( ! $old || ! $new || untrailingslashit( $old ) === untrailingslashit( $new )
			|| ! SiteAssure_Utils::same_site_url( $old, home_url( '/' ) ) || ! SiteAssure_Utils::same_site_url( $new, home_url( '/' ) ) ) {
			return array();
		}
		$revision = hash( 'sha256', $id . "\n" . $old . "\n" . $new );
		$record = get_option( 'siteassure_page_permalink_edits', array() )[ $id ] ?? array();
		$editor = ( $record['revision'] ?? '' ) === $revision ? $record : array();
		return array( 'post_id' => $id, 'old_url' => $old, 'new_url' => $new, 'revision' => $revision ) + $editor;
	}

	/** Remove a stale page-specific content baseline. */
	private function clear_critical_page_content_baseline( $url ) {
		$baselines = get_option( 'siteassure_critical_page_content_baselines', array() );
		if ( ! is_array( $baselines ) ) {
			return;
		}
		$key = sha1( strtolower( untrailingslashit( SiteAssure_Utils::sanitize_monitor_url( $url ) ) ) );
		if ( isset( $baselines[ $key ] ) ) {
			unset( $baselines[ $key ] );
			update_option( 'siteassure_critical_page_content_baselines', $baselines, false );
		}
		$refreshes = get_option( 'siteassure_critical_page_content_refreshes', array() );
		if ( is_array( $refreshes ) && isset( $refreshes[ $key ] ) ) {
			unset( $refreshes[ $key ] );
			update_option( 'siteassure_critical_page_content_refreshes', $refreshes, false );
		}
	}

	/**
	 * Return a stored page-specific content baseline.
	 *
	 * @param string $url Monitored URL.
	 * @return array
	 */
	public function get_critical_page_content_baseline( $url ) {
		$baselines = get_option( 'siteassure_critical_page_content_baselines', array() );
		if ( ! is_array( $baselines ) ) {
			return array();
		}
		$key = sha1( strtolower( untrailingslashit( SiteAssure_Utils::sanitize_monitor_url( $url ) ) ) );
		return isset( $baselines[ $key ] ) && is_array( $baselines[ $key ] ) ? $baselines[ $key ] : array();
	}

	/** Return the latest intentional-edit token for a monitored URL. */
	public function get_critical_page_content_refresh( $url ) {
		$refreshes = get_option( 'siteassure_critical_page_content_refreshes', array() );
		if ( ! is_array( $refreshes ) ) {
			return array();
		}
		$key = sha1( strtolower( untrailingslashit( SiteAssure_Utils::sanitize_monitor_url( $url ) ) ) );
		return isset( $refreshes[ $key ] ) && is_array( $refreshes[ $key ] ) ? $refreshes[ $key ] : array();
	}

	/**
	 * Determine whether a monitored URL belongs to the current WordPress site.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private function is_local_url( $url ) {
		$site_host = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$url_host  = wp_parse_url( $url, PHP_URL_HOST );

		return $site_host && $url_host && strtolower( $site_host ) === strtolower( $url_host );
	}

	/**
	 * Persist a resolved WordPress post ID for a monitored page.
	 *
	 * @param int $index Page setting index.
	 * @param int $post_id Post ID.
	 * @return void
	 */
	private function remember_critical_page_post_id( $index, $post_id ) {
		$settings = SiteAssure_Utils::get_settings();
		if ( empty( $settings['critical_pages'][ $index ] ) || ! is_array( $settings['critical_pages'][ $index ] ) ) {
			return;
		}

		if ( absint( $settings['critical_pages'][ $index ]['post_id'] ?? 0 ) === absint( $post_id ) ) {
			return;
		}

		$settings['critical_pages'][ $index ]['post_id'] = absint( $post_id );
		update_option( 'siteassure_settings', $settings, false );
	}

	/**
	 * Find a trashed WordPress page matching the final monitored URL segment.
	 *
	 * This is a fallback for sites upgraded after the page was already deleted and
	 * therefore did not yet have a stored post ID baseline.
	 *
	 * @param string $url URL.
	 * @return int
	 */
	private function find_trashed_post_for_url( $url ) {
		global $wpdb;

		$path = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		if ( '' === $path ) {
			return 0;
		}

		$segments = array_values( array_filter( explode( '/', $path ) ) );
		$slug     = sanitize_title( end( $segments ) );
		if ( ! $slug ) {
			return 0;
		}

		$post_id = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				WHERE post_status = 'trash'
				AND post_type IN ('page', 'post')
				AND (post_name = %s OR post_name LIKE %s)
				ORDER BY ID DESC LIMIT 1",
				$slug,
				$wpdb->esc_like( $slug ) . '\\_\\_trashed%'
			)
		);

		return absint( $post_id );
	}

	/**
	 * Identify a missing-page response even when a theme or cache returns HTTP 200.
	 *
	 * @param int    $code HTTP status.
	 * @param string $body HTML response.
	 * @return bool
	 */
	private function response_looks_like_not_found( $code, $body ) {
		if ( in_array( absint( $code ), array( 404, 410 ), true ) ) {
			return true;
		}

		return (bool) preg_match( '/<body[^>]*class=["\'][^"\']*(?:error404|error-404|page-404|not-found)[^"\']*["\']/i', (string) $body );
	}

	/**
	 * Detect a page-level access challenge without treating every 403 as one.
	 *
	 * @param int    $code HTTP status.
	 * @param mixed  $headers Response headers.
	 * @param string $body Response body.
	 * @return array|null
	 */
	private function detect_access_challenge( $code, $headers, $body ) {
		$status       = absint( $code );
		$title        = '';
		$content_type = $this->response_header_value( $headers, 'content-type' );
		$server       = strtolower( $this->response_header_value( $headers, 'server' ) );
		$cf_ray       = $this->response_header_value( $headers, 'cf-ray' );
		$cf_mitigated = strtolower( $this->response_header_value( $headers, 'cf-mitigated' ) );
		$body         = substr( (string) $body, 0, 50000 );
		$visible      = $title . ' ' . $body;
		$haystack     = strtolower( $visible . ' ' . substr( (string) $body, 0, 200000 ) );
		$signals      = array();
		$challenge_language = (bool) preg_match( '/just a moment|attention required|checking (?:your )?browser|security verification|please wait while your request is being verified|verify (?:that )?you are human|enable javascript and cookies(?: to continue)?|unusual traffic|bot detection|imunify360/iu', $visible );
		// Server: cloudflare, cf-ray, and generic CAPTCHA wording also appear on
		// ordinary pages. Only explicit challenge-page markers are strong enough
		// to classify an anonymous response as a Cloudflare challenge.
		$cloudflare_markup = (bool) preg_match( '/(?:__cf_chl_|cf-chl-|cdn-cgi\/challenge-platform(?:[\/?"\'\s]|$))/iu', $haystack );
		$cloudflare_brand  = false !== stripos( $server . ' ' . $visible, 'cloudflare' ) || (bool) $cf_ray;
		$turnstile_markup  = (bool) preg_match( '/(?:cf-turnstile|cf-turnstile-response|challenges\.cloudflare\.com\/turnstile)/iu', $haystack );
		$recaptcha_markup  = (bool) preg_match( '/(?:g-recaptcha(?:-response)?|google\.com\/recaptcha|grecaptcha\.execute)/iu', $haystack );
		$hcaptcha_markup   = (bool) preg_match( '/(?:h-captcha(?:-response)?|hcaptcha\.com\/(?:1\/api|captcha))/iu', $haystack );
		$http_error        = $status >= 400;
		$has_form_markup   = (bool) preg_match( '/<form\b|wpcf7-form|wpforms-form|gform_wrapper|frm_forms|nf-form-cont/iu', $haystack );
		$full_page_language = $challenge_language && ( $http_error || ( ! $has_form_markup && preg_match( '/just a moment|attention required|checking (?:your )?browser|security verification|please wait while your request is being verified|verify (?:that )?you are human|enable javascript and cookies/iu', $visible ) ) );

		if ( 'challenge' === $cf_mitigated ) {
			$signals[] = 'cf_mitigated';
		}
		if ( $cloudflare_markup ) {
			$signals[] = 'cloudflare_challenge_markup';
		}
		if ( $cloudflare_brand ) {
			$signals[] = 'cloudflare_response_marker';
		}
		if ( $turnstile_markup ) {
			$signals[] = 'turnstile_markup';
		}
		if ( $recaptcha_markup ) {
			$signals[] = 'recaptcha_markup';
		}
		if ( $hcaptcha_markup ) {
			$signals[] = 'hcaptcha_markup';
		}
		if ( preg_match( '/just a moment|attention required|checking (?:your )?browser/iu', $title ) ) {
			$signals[] = 'challenge_title';
		}
		if ( preg_match( '/security verification|please wait while your request is being verified|verify (?:that )?you are human|enable javascript and cookies|imunify360/iu', $body ) ) {
			$signals[] = 'challenge_message';
		}
		if ( false !== stripos( $content_type, 'text/html' ) ) {
			$signals[] = 'html_response';
		}

		if ( 'challenge' === $cf_mitigated ) {
			return array( 'provider' => 'cloudflare', 'type' => 'managed_challenge', 'signals' => array_values( array_unique( $signals ) ) );
		}
		if ( $cloudflare_markup && ( $http_error || $challenge_language || $full_page_language ) ) {
			return array( 'provider' => 'cloudflare', 'type' => 'managed_challenge', 'signals' => array_values( array_unique( $signals ) ) );
		}
		if ( $turnstile_markup && ( $full_page_language || ( $http_error && preg_match( '/captcha|verify (?:that )?you are human|security verification/iu', $visible ) ) ) ) {
			return array( 'provider' => 'turnstile', 'type' => 'captcha', 'signals' => array_values( array_unique( $signals ) ) );
		}
		if ( $recaptcha_markup && ( $full_page_language || ( $http_error && preg_match( '/captcha|verify (?:that )?you are human|security verification/iu', $visible ) ) ) ) {
			return array( 'provider' => 'recaptcha', 'type' => 'captcha', 'signals' => array_values( array_unique( $signals ) ) );
		}
		if ( $hcaptcha_markup && ( $full_page_language || ( $http_error && preg_match( '/captcha|verify (?:that )?you are human|security verification/iu', $visible ) ) ) ) {
			return array( 'provider' => 'hcaptcha', 'type' => 'captcha', 'signals' => array_values( array_unique( $signals ) ) );
		}
		if ( $challenge_language && ( $http_error || preg_match( '/security verification|verify (?:that )?you are human|enable javascript and cookies/iu', $title ) ) ) {
			return array( 'provider' => 'security_verification', 'type' => 'security_verification', 'signals' => array_values( array_unique( $signals ) ) );
		}

		return null;
	}

	/** Return one response header without assuming a particular WordPress HTTP implementation. */
	private function response_header_value( $headers, $name ) {
		if ( is_array( $headers ) ) {
			foreach ( $headers as $key => $value ) {
				if ( strtolower( (string) $key ) !== strtolower( (string) $name ) ) {
					continue;
				}
				return is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;
			}
		}

		if ( is_object( $headers ) && $headers instanceof ArrayAccess && isset( $headers[ $name ] ) ) {
			$value = $headers[ $name ];
			return is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;
		}

		return '';
	}

	/** Return whether an URL is a commonly intentionally protected account/login path. */
	private function is_likely_protected_url( $url ) {
		$path       = strtolower( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		$admin_path = trailingslashit( strtolower( (string) wp_parse_url( admin_url(), PHP_URL_PATH ) ) );
		$ajax_path  = strtolower( (string) wp_parse_url( admin_url( 'admin-ajax.php' ), PHP_URL_PATH ) );
		$is_admin   = untrailingslashit( $path ) === untrailingslashit( $admin_path ) || 0 === strpos( $path, $admin_path );
		return (bool) preg_match( '#(?:^|/)(?:my-account|wp-login\.php)(?:/|$)#', $path )
			|| ( $is_admin && untrailingslashit( $path ) !== untrailingslashit( $ajax_path ) );
	}

	/** Human-readable label for a detected access challenge. */
	private function access_challenge_label( $challenge ) {
		$provider = isset( $challenge['provider'] ) ? sanitize_key( $challenge['provider'] ) : '';
		$labels   = array(
			'cloudflare'            => __( 'Cloudflare managed challenge', 'site-assurance' ),
			'recaptcha'             => __( 'reCAPTCHA challenge', 'site-assurance' ),
			'hcaptcha'              => __( 'hCaptcha challenge', 'site-assurance' ),
			'turnstile'             => __( 'Cloudflare Turnstile challenge', 'site-assurance' ),
			'security_verification' => __( 'security verification challenge', 'site-assurance' ),
		);
		return isset( $labels[ $provider ] ) ? $labels[ $provider ] : $labels['security_verification'];
	}

	/**
	 * Extract the primary visible content and look for leaked builder markup.
	 *
	 * Navigation, footer, forms, scripts, and other global chrome are excluded so
	 * a content-light page cannot appear substantial merely because the theme has
	 * a large menu or footer.
	 *
	 * @param string $html Response HTML.
	 * @return array
	 */
	private function analyze_page_content( $html ) {
		$result = array(
			'word_count'        => 0,
			'content_source'    => 'body',
			'builder_artifacts' => array(),
		);

		if ( ! is_string( $html ) || '' === trim( $html ) ) {
			return $result;
		}

		$text   = '';
		$source = 'body';

		if ( class_exists( 'DOMDocument' ) && class_exists( 'DOMXPath' ) ) {
			$previous = libxml_use_internal_errors( true );
			$dom      = new DOMDocument();
			$loaded   = $dom->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );

			if ( $loaded ) {
				$xpath = new DOMXPath( $dom );

				foreach ( array( '//script', '//style', '//noscript', '//template', '//svg', '//canvas', '//header', '//footer', '//nav', '//aside', '//form' ) as $remove_query ) {
					$nodes = $xpath->query( $remove_query );
					if ( ! $nodes ) {
						continue;
					}

					for ( $i = $nodes->length - 1; $i >= 0; --$i ) {
						$node = $nodes->item( $i );
						if ( $node && $node->parentNode ) {
							$node->parentNode->removeChild( $node );
						}
					}
				}

				$candidates = array(
					'main'             => '//main',
					'main-content'     => '//*[@id="main-content"]',
					'content'          => '//*[@id="content"]',
					'article'          => '//article',
					'entry-content'    => '//*[contains(concat(" ", normalize-space(@class), " "), " entry-content ")]',
					'et-builder-body'  => '//*[contains(concat(" ", normalize-space(@class), " "), " et-l--body ")]',
					'builder-content'  => '//*[contains(concat(" ", normalize-space(@class), " "), " et_builder_inner_content ")]',
					'body'             => '//body',
				);

				foreach ( $candidates as $candidate_source => $query ) {
					$nodes = $xpath->query( $query );
					if ( ! $nodes || 0 === $nodes->length ) {
						continue;
					}

					$parts = array();
					foreach ( $nodes as $node ) {
						$part = $this->normalize_visible_text( $node->textContent );
						if ( '' !== $part ) {
							$parts[] = $part;
						}
					}

					$candidate_text = $this->normalize_visible_text( implode( ' ', $parts ) );
					if ( '' !== $candidate_text ) {
						$text   = $candidate_text;
						$source = $candidate_source;
						break;
					}
				}
			}

			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}

		if ( '' === $text ) {
			$fallback = $this->extract_primary_html_fallback( $html );
			$text     = $this->normalize_visible_text( wp_strip_all_tags( $fallback['html'], true ) );
			$source   = $fallback['source'];
		}

		$builder_patterns = array(
			'Divi'       => '/\[(?:\/)?et_pb_[a-z0-9_]+(?:\s|\]|$)/iu',
			'WPBakery'   => '/\[(?:\/)?(?:vc_|wpb_)[a-z0-9_]+(?:\s|\]|$)/iu',
			'Avada'      => '/\[(?:\/)?fusion_[a-z0-9_]+(?:\s|\]|$)/iu',
			'Beaver Builder' => '/\[(?:\/)?fl_builder_[a-z0-9_]+(?:\s|\]|$)/iu',
			'Elementor'  => '/\[elementor-template\b/iu',
		);

		foreach ( $builder_patterns as $builder => $pattern ) {
			if ( preg_match( $pattern, $text ) ) {
				$result['builder_artifacts'][] = $builder;
			}
		}

		$content_text = preg_replace(
			'/\[(?:\/)?(?:et_pb_|vc_|wpb_|fusion_|fl_builder_)[a-z0-9_]+[^\]]*\]|\[elementor-template[^\]]*\]/iu',
			' ',
			$text
		);
		$content_text = $this->normalize_visible_text( is_string( $content_text ) ? $content_text : $text );

		$result['word_count']        = $this->count_words( $content_text );
		$result['content_source']    = $source;
		$result['builder_artifacts'] = array_values( array_unique( $result['builder_artifacts'] ) );

		return $result;
	}


	/**
	 * Extract a likely primary-content region when the PHP DOM extension is not available.
	 *
	 * @param string $html Response HTML.
	 * @return array
	 */
	private function extract_primary_html_fallback( $html ) {
		$clean = preg_replace( '#<!--.*?-->#s', ' ', (string) $html );
		$clean = preg_replace( '#<(script|style|noscript|template|svg|canvas|header|footer|nav|aside|form)\b[^>]*>.*?</\1>#is', ' ', is_string( $clean ) ? $clean : (string) $html );
		$clean = is_string( $clean ) ? $clean : (string) $html;

		if ( preg_match( '#<main\b[^>]*>(.*?)</main>#is', $clean, $match ) ) {
			return array( 'html' => $match[1], 'source' => 'main' );
		}

		if ( preg_match( '#<article\b[^>]*>(.*?)</article>#is', $clean, $match ) ) {
			return array( 'html' => $match[1], 'source' => 'article' );
		}

		$start_patterns = array(
			'main-content'    => '#<[^>]+\bid=["\']main-content["\'][^>]*>#i',
			'content'         => '#<[^>]+\bid=["\']content["\'][^>]*>#i',
			'entry-content'   => '#<[^>]+\bclass=["\'][^"\']*\bentry-content\b[^"\']*["\'][^>]*>#i',
			'et-builder-body' => '#<[^>]+\bclass=["\'][^"\']*\bet-l--body\b[^"\']*["\'][^>]*>#i',
		);

		foreach ( $start_patterns as $source => $pattern ) {
			if ( preg_match( $pattern, $clean, $match, PREG_OFFSET_CAPTURE ) ) {
				$offset = $match[0][1] + strlen( $match[0][0] );
				$region = substr( $clean, $offset );
				if ( is_string( $region ) && '' !== trim( $region ) ) {
					return array( 'html' => $region, 'source' => $source );
				}
			}
		}

		if ( preg_match( '#<body\b[^>]*>(.*?)</body>#is', $clean, $match ) ) {
			return array( 'html' => $match[1], 'source' => 'body' );
		}

		return array( 'html' => $clean, 'source' => 'response' );
	}

	/**
	 * Normalize visible text extracted from a page.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private function normalize_visible_text( $text ) {
		$text = html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, get_bloginfo( 'charset' ) ?: 'UTF-8' );
		$text = preg_replace( '/\s+/u', ' ', $text );

		return trim( is_string( $text ) ? $text : '' );
	}

	/**
	 * Count readable words in visible content.
	 *
	 * @param string $text Text.
	 * @return int
	 */
	private function count_words( $text ) {
		$count = preg_match_all( "/[\\p{L}\\p{N}][\\p{L}\\p{N}’'_-]*/u", (string) $text, $matches );

		return false === $count ? 0 : (int) $count;
	}

	/** Build presence findings separately from failures to retrieve the page. */
	private function form_presence_checks( $operational ) {
		$checks = array();
		$cloud_authoritative_presence = empty( $operational['presence_critical'] )
			&& empty( $operational['presence_warning'] )
			&& ! empty( $operational['presence_local_blocked'] )
			&& $operational['presence_pass'] + $operational['presence_local_blocked'] === $operational['presence_supported'];
		$presence_status  = $operational['presence_critical'] ? 'critical' : ( $operational['presence_warning'] ? 'warning' : ( $cloud_authoritative_presence ? 'info' : ( $operational['presence_supported'] && $operational['presence_pass'] === $operational['presence_supported'] ? 'pass' : 'info' ) ) );
		$presence_message = $operational['presence_attention']
			? sprintf( /* translators: %d: form count. */ _n( '%d tracked form is missing from a detected live location.', '%d tracked forms are missing from their detected live locations.', $operational['presence_attention'], 'site-assurance' ), $operational['presence_attention'] )
			: ( $cloud_authoritative_presence
				? sprintf( /* translators: %d: form count. */ _n( '%d tracked form was blocked from local verification, but its matching cloud browser monitor recently confirmed that it is visible.', '%d tracked forms were blocked from local verification, but their matching cloud browser monitors recently confirmed that they are visible.', $operational['presence_local_blocked'], 'site-assurance' ), $operational['presence_local_blocked'] )
			: ( $operational['presence_pass']
				? sprintf( /* translators: %d: form count. */ _n( '%d tracked form was found in its live page response.', '%d tracked forms were found in their live page responses.', $operational['presence_pass'], 'site-assurance' ), $operational['presence_pass'] )
				: __( 'No reliable public form location was available for an automatic frontend-presence check.', 'site-assurance' ) ) );
		$presence_details = $cloud_authoritative_presence
			? array(
				'local_access_blocked'    => true,
				'cloud_public_authority'  => true,
				'cloud_visibility_passed' => true,
				'forms'                   => array_slice( (array) $operational['presence_checked_forms'], 0, 20 ),
				'notification_suppressed' => true,
				'suppression_reason'      => 'cloud_monitor_owns_form_visibility',
			)
			: array( 'forms' => array_slice( (array) ( $operational['presence_attention_forms'] ? $operational['presence_attention_forms'] : $operational['presence_checked_forms'] ), 0, 20 ) );
		$checks[] = $this->check( 'form_frontend_presence', 'forms', $presence_status, __( 'Tracked form frontend presence', 'site-assurance' ), $presence_message, $presence_details );

		$requests             = (array) $operational['presence_request_forms'];
		$connectivity_warning = ! empty( $operational['presence_connectivity_warning'] );
		$connectivity_message = __( 'No local form-page request failures are outstanding.', 'site-assurance' );
		if ( $requests && ! $operational['presence_attention'] && ! $cloud_authoritative_presence ) {
			$checks[0]['message'] = __( 'Frontend presence could not be verified because a local page request failed. A missing form has not been established.', 'site-assurance' );
		}
		if ( $connectivity_warning ) {
			$connectivity_message = __( 'Local form-page verification still cannot complete after the automatic recovery attempts.', 'site-assurance' );
		} elseif ( $requests ) {
			$connectivity_message = $cloud_authoritative_presence
				? __( 'Cloud monitoring confirmed form visibility while the local page request was blocked.', 'site-assurance' )
				: __( 'Local form-page verification could not complete. Recovery requests are scheduled automatically.', 'site-assurance' );
		}
		$checks[] = $this->check( 'form_frontend_connectivity', 'forms', $connectivity_warning ? 'warning' : ( $requests ? 'info' : 'pass' ),
			__( 'Tracked form page connectivity', 'site-assurance' ), $connectivity_message,
			array( 'forms' => array_slice( $requests ? $requests : (array) $operational['presence_checked_forms'], 0, 20 ), 'request_failure' => (bool) $requests, 'cloud_visibility_passed' => $cloud_authoritative_presence, 'cloud_public_authority' => $cloud_authoritative_presence, 'local_access_blocked' => $cloud_authoritative_presence ) );
		return $checks;
	}

	/** Refresh presence findings using saved runtime; no validation or mail runs. */
	public function refresh_form_presence_scan() {
		$previous = $this->logger->get_latest_scan();
		if ( ! is_array( $previous ) || empty( $previous['checks'] ) ) { return null; }
		$ids = array( 'form_frontend_presence', 'form_frontend_connectivity' );
		$fresh = $this->form_presence_checks( $this->form_auditor->get_operational_summary() );
		$old = array_values( array_filter( $previous['checks'], function( $check ) use ( $ids ) { return in_array( $check['id'], $ids, true ); } ) );
		// A previous inconclusive scan can hide a still-open historical finding.
		foreach ( $this->logger->get_active_incidents( 100 ) as $incident ) {
			$id = isset( $incident['context']['check_id'] ) ? $incident['context']['check_id'] : '';
			if ( ! in_array( $id, $ids, true ) ) { continue; }
			$old = array_values( array_filter( $old, function( $check ) use ( $id ) { return $check['id'] !== $id; } ) );
			$old[] = array( 'id' => $id, 'category' => 'forms', 'status' => $incident['severity'], 'title' => $incident['title'], 'message' => $incident['summary'], 'details' => isset( $incident['context']['details'] ) ? $incident['context']['details'] : array() );
		}
		$scan = $this->save_focused_scan( $previous, $ids, $fresh, 'form_presence_retry' );
		$scan['changes'] = $this->record_issue_changes( array( 'checks' => $old ), array( 'checks' => $fresh, 'source' => 'form_presence_retry' ), true );
		$this->logger->cleanup();
		do_action( 'siteassure_scan_completed', $scan, 'form_presence_retry' );
		return $scan;
	}

	/** Publish mail recovery without re-running other monitors. */
	public function refresh_wordpress_mail_assurance() {
		$previous = $this->logger->get_latest_scan();
		$fresh = $this->check_wordpress_mail();
		if ( empty( $previous['checks'] ) ) {
			return null;
		}
		$old = array_values( array_filter( $previous['checks'], static function( $check ) { return 'wordpress_mail_health' === $check['id']; } ) );
		if ( ! $old || ( $old[0]['status'] === $fresh['status'] && ( $old[0]['details'] ?? array() ) === ( $fresh['details'] ?? array() ) ) ) {
			return null;
		}
		$source = 'wordpress_mail_recovery';
		$scan = $this->save_focused_scan( $previous, array( 'wordpress_mail_health' ), array( $fresh ), $source );
		if ( empty( $scan['id'] ) ) {
			SiteAssure_Utils::schedule_mail_recovery_check();
			return null;
		}
		$scan['changes'] = $this->record_issue_changes( array( 'checks' => $old ), array( 'checks' => array( $fresh ), 'source' => $source ), true );
		do_action( 'siteassure_scan_completed', $scan, $source );
		return $scan;
	}

	/** Quietly retire old empty-provider findings without validation or mail tests. */
	public function refresh_form_inventory_policy() {
		$previous = $this->logger->get_latest_scan();
		if ( empty( $previous['checks'] ) ) return null;
		$baseline = (array) get_option( 'siteassure_form_system_baseline', array() );
		$required = $this->monitored_form_systems( $baseline );
		if ( $required !== $baseline ) update_option( 'siteassure_form_system_baseline', $required, false );
		$absence = (array) get_option( 'siteassure_form_system_absence_confirmations', array() );
		$scoped_absence = array_intersect_key( $absence, $required );
		if ( $scoped_absence !== $absence ) update_option( 'siteassure_form_system_absence_confirmations', $scoped_absence, false );
		$candidates = array();
		foreach ( $previous['checks'] as $check ) $candidates[ $check['id'] ] = $check;
		foreach ( $this->logger->get_active_incidents( 100 ) as $incident ) {
			$id = $incident['context']['check_id'] ?? '';
			if ( ! $id || ( ! $this->is_retired_empty_form_inventory_check( array( 'id' => $id ) ) && ! in_array( $id, array( 'form_systems', 'form_systems_removed' ), true ) ) ) continue;
			$candidates[ $id ] = array( 'id' => $id, 'category' => 'forms', 'status' => $incident['severity'], 'title' => $incident['title'], 'message' => $incident['summary'], 'details' => $incident['context']['details'] ?? array() );
		}
		$old = array(); $fresh = array();
		foreach ( $candidates as $check ) {
			if ( ! in_array( $check['status'], array( 'warning', 'critical' ), true ) ) continue;
			$inventory = $this->is_retired_empty_form_inventory_check( $check );
			$unused_systems = 'form_systems_removed' === $check['id'] && ! empty( $check['details']['systems'] ) && ! $this->monitored_form_systems( $check['details']['systems'] );
			$unused_all = 'form_systems' === $check['id'] && ! SiteAssure_Utils::monitored_form_provider_counts();
			if ( ! $inventory && ! $unused_systems && ! $unused_all ) continue;
			$old[] = $check;
			$fresh[] = $this->check( $check['id'], 'forms', 'info', $check['title'],
				__( 'Unused form providers and empty inventories do not indicate a form failure. Forms selected for monitoring continue to be checked separately.', 'site-assurance' ),
				array( 'notification_suppressed' => true, 'suppression_reason' => 'unused_form_provider', 'inventory_policy' => 'selected_forms_v1' ) );
		}
		if ( ! $fresh ) return null;
		$ids = wp_list_pluck( $fresh, 'id' );
		$source = 'form_provider_policy_upgrade';
		$scan = $this->save_focused_scan( $previous, $ids, $fresh, $source );
		if ( empty( $scan['id'] ) ) {
			if ( ! wp_next_scheduled( 'siteassure_form_provider_policy_upgrade' ) ) wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'siteassure_form_provider_policy_upgrade' );
			return null;
		}
		$scan['changes'] = $this->record_issue_changes( array( 'checks' => $old ), array( 'checks' => $fresh, 'source' => $source ), true );
		do_action( 'siteassure_scan_completed', $scan, $source );
		return $scan;
	}

	/** Keep prior observations in a focused report for score and incident continuity. */
	private function save_focused_scan( $previous, $ids, $fresh, $source ) {
		$scan = is_array( $previous ) ? $previous : array();
		$scan['checks'] = array();
		foreach ( (array) ( $previous['checks'] ?? array() ) as $check ) {
			if ( in_array( $check['id'], $ids, true ) ) { continue; }
			$check['details']['carried_forward'] = true;
			if ( empty( $check['details']['original_observed_at'] ) ) { $check['details']['original_observed_at'] = $previous['completed_at'] ?? null; }
			$scan['checks'][] = $check;
		}
		$scan['checks'] = array_merge( $scan['checks'], $fresh );
		$scan['counts'] = array( 'pass' => 0, 'warning' => 0, 'critical' => 0, 'info' => 0 );
		foreach ( $scan['checks'] as $check ) { ++$scan['counts'][ $check['status'] ]; }
		$scan['score'] = max( 0, 100 - $scan['counts']['critical'] * 18 - $scan['counts']['warning'] * 7 );
		$scan['status'] = $scan['counts']['critical'] ? 'critical' : ( $scan['counts']['warning'] ? 'warning' : 'pass' );
		$scan['source'] = $source;
		$scan['scan_version'] = SITEASSURE_VERSION;
		$scan['duration_ms'] = 0;
		$scan['scanned_at'] = SiteAssure_Utils::now_mysql();
		$scan['started_at'] = gmdate( 'Y-m-d\TH:i:s.000\Z' );
		$scan['completed_at'] = $scan['started_at'];
		$scan['id'] = $this->logger->save_scan( $scan, $source );
		return $scan;
	}

	/** WordPress mail health is sitewide, including sites without a tracked form. */
	private function check_wordpress_mail() {
		$runtime = $this->form_auditor->get_mail_runtime();
		$title = __( 'WordPress mail processing', 'site-assurance' );
		if ( class_exists( 'SiteAssure_Mail_Assurance' ) ) {
			$details = SiteAssure_Mail_Assurance::evidence( $runtime );
			$failure = $runtime['current_failure'] ?? null;
			if ( $failure ) {
				if ( 'content_rejected' === $failure['category'] ) {
					$details['content_rejection_only'] = true;
					$details['notification_suppressed'] = 'info' === $failure['severity'];
					return $this->check( 'wordpress_mail_health', 'forms', $failure['severity'], __( 'Email content rejected', 'site-assurance' ),
						__( 'The mail provider declined a form notification because of its content. This does not establish a general mail outage. Repeated rejections need review.', 'site-assurance' ), $details );
				}
				$config = 'recipient_configuration' === $failure['category'];
				$message = $failure['error'];
				$source = $failure['form_key'] ?? ( $failure['component'] ?? 'unknown' );
				if ( 'unknown' !== $source ) { $message .= ' ' . sprintf( __( 'Source: %s.', 'site-assurance' ), $source ); }
				if ( ! empty( $failure['action_id'] ) ) { $message .= ' ' . sprintf( __( 'Notification action: %s.', 'site-assurance' ), $failure['action_id'] ); }
				if ( ! empty( $failure['failed_at'] ) ) { $message .= ' ' . sprintf( __( 'Failed at: %s UTC.', 'site-assurance' ), gmdate( 'Y-m-d H:i:s', $failure['failed_at'] ) ); }
				if ( isset( $failure['count_24h'] ) ) { $message .= ' ' . sprintf( __( 'Occurrences in 24 hours: %d.', 'site-assurance' ), $failure['count_24h'] ); }
				$message .= ' ' . ( $config ? __( 'Review this notification’s recipient configuration. Other WordPress emails may still work.', 'site-assurance' ) : __( 'The configured mail transport rejected an email. Local alerts may also be affected.', 'site-assurance' ) );
				return $this->check( 'wordpress_mail_health', 'forms', $failure['severity'], $config ? __( 'Email notification configuration needs attention', 'site-assurance' ) : __( 'WordPress mail processing failure', 'site-assurance' ), $message, $details );
			}
			if ( $runtime['last_success_at'] && ! in_array( $runtime['last_status'], array( 'warning', 'critical' ), true ) ) { return $this->check( 'wordpress_mail_health', 'forms', 'pass', $title, __( 'WordPress accepted a recent email. No unresolved observed mail failure remains.', 'site-assurance' ), $details ); }
		}

		if ( 'critical' === $runtime['last_status'] ) {
			$error = $runtime['last_error'] ?: __( 'The latest recorded WordPress mail attempt failed.', 'site-assurance' );
			return $this->check( 'wordpress_mail_health', 'forms', 'critical', __( 'WordPress mail processing failure', 'site-assurance' ), sprintf( /* translators: %s: WordPress mail error. */ __( '%s Local SiteAssure email alerts may also fail until WordPress mail recovers.', 'site-assurance' ), $error ) );
		}
		if ( $runtime['last_success_at'] ) {
			$message = 'cloud_verified' === $runtime['last_success_source']
				? __( 'A WordPress email sent after the last recorded failure reached SiteAssure’s verification mailbox.', 'site-assurance' )
				: __( 'The latest observed WordPress mail attempt was processed without an immediate PHPMailer error.', 'site-assurance' );
			return $this->check( 'wordpress_mail_health', 'forms', 'pass', $title, $message );
		}
		return $this->check( 'wordpress_mail_health', 'forms', 'info', $title, __( 'No WordPress mail handoff has been observed since local mail monitoring began.', 'site-assurance' ) );
	}

	/**
	 * Detect supported form systems and embedded forms.
	 *
	 * @return array
	 */
	private function check_forms( $source = 'manual' ) {
		if ( $this->form_auditor->supports_any_form_provider() ) {
			$this->form_auditor->run_local_assurance( $source, 'manual' === $source );
		}
		$provider_groups = $this->form_auditor->get_provider_groups();
		$unavailable_providers = array();
		$selected_keys = $this->form_auditor->get_selected_form_keys();
		foreach ( $provider_groups as $group ) {
			if ( ! empty( $group['available'] ) ) { continue; }
			foreach ( $selected_keys as $key ) {
				$parsed = $this->form_auditor->parse_form_key( $key );
				if ( $parsed['provider'] === $group['id'] ) { $unavailable_providers[ $group['id'] ] = true; }
			}
		}
		$this->schedule_form_provider_retry( array_keys( $unavailable_providers ), $source );

		$systems = $this->detect_form_systems();
		$checks  = array();

		if ( ! $systems ) {
			$previous_baseline = $this->monitored_form_systems( (array) get_option( 'siteassure_form_system_baseline', array() ) );
			if ( ! $previous_baseline && SiteAssure_Utils::monitored_form_provider_counts() && get_option( 'siteassure_form_baseline', array() ) ) {
				$previous_baseline = array(
					'legacy' => array(
						'name'   => __( 'Previously monitored form system', 'site-assurance' ),
						'plugin' => 'legacy',
					),
				);
			}
			$absence = $this->confirm_form_system_absence( $previous_baseline, array() );
			if ( ! empty( $previous_baseline ) && count( $absence['confirmed'] ) === count( $previous_baseline ) ) {
				return array(
					$this->check(
						'form_systems',
						'forms',
						'critical',
						__( 'Previously monitored form system unavailable', 'site-assurance' ),
						__( 'A supported form system was previously monitored but is no longer active. Public forms may be unavailable.', 'site-assurance' )
					),
				);
			}
			if ( ! empty( $previous_baseline ) ) {
				return array(
					$this->check(
						'form_systems',
						'forms',
						'info',
						__( 'Confirming form system availability', 'site-assurance' ),
						__( 'One scan could not load the previously monitored form provider. SiteAssure will confirm the result on the next scan before opening an incident or sending an alert.', 'site-assurance' )
					),
				);
			}

			return array(
				$this->check(
					'form_systems',
					'forms',
					'info',
					__( 'Form systems', 'site-assurance' ),
					__( 'No supported form plugin was detected.', 'site-assurance' ),
					array( 'notification_suppressed' => ! SiteAssure_Utils::monitored_form_provider_counts(), 'suppression_reason' => 'unused_form_provider' )
				),
			);
		}

		$total_forms      = 0;
		$total_references = 0;
		$known_totals     = 0;
		foreach ( $systems as $system ) {
			if ( null !== $system['configured_forms'] ) {
				$total_forms += absint( $system['configured_forms'] );
				++$known_totals;
			}
			$total_references += absint( $system['content_references'] );
		}

		$message_parts = array(
			sprintf(
				/* translators: %d: form system count. */ _n( '%d supported form system was detected.', '%d supported form systems were detected.', count( $systems ), 'site-assurance' ),
				count( $systems )
			),
		);
		if ( $known_totals > 0 ) {
			$message_parts[] = sprintf( /* translators: %d: form count. */ _n( '%d form is configured.', '%d forms are configured.', $total_forms, 'site-assurance' ), $total_forms );
		}
		$message_parts[] = sprintf(
			/* translators: %d: form count. */ _n( '%d published content item references a supported form.', '%d published content items reference supported forms.', $total_references, 'site-assurance' ),
			$total_references
		);
		$checks[] = $this->check( 'form_systems', 'forms', 'pass', __( 'Form systems detected', 'site-assurance' ), implode( ' ', $message_parts ), array( 'systems' => $systems, 'notification_suppressed' => ! SiteAssure_Utils::monitored_form_provider_counts() ) );

		$detected_antispam = $this->form_auditor->get_detected_antispam_integration();
		if ( ! $detected_antispam ) {
			$checks[] = $this->check(
				'form_antispam_compatibility',
				'forms',
				'info',
				__( 'Form anti-spam compatibility', 'site-assurance' ),
				__( 'No supported form anti-spam plugin was detected. SiteAssure will continue form validation, notification, presence, and real-outcome monitoring.', 'site-assurance' )
			);
		} else {
			$antispam_status = in_array( $detected_antispam['tone'], array( 'pass', 'warning', 'critical', 'info' ), true ) ? $detected_antispam['tone'] : 'info';
			$antispam_message = sprintf(
				/* translators: 1: anti-spam plugin name, 2: compatibility explanation. */
				__( '%1$s was detected. %2$s', 'site-assurance' ),
				sanitize_text_field( $detected_antispam['name'] ),
				sanitize_text_field( $detected_antispam['message'] )
			);
			$checks[] = $this->check(
				'form_antispam_compatibility',
				'forms',
				$antispam_status,
				__( 'Form anti-spam compatibility', 'site-assurance' ),
				$antispam_message,
				array(
					'antispam' => array(
						array(
							'name'    => sanitize_text_field( $detected_antispam['name'] ),
							'status'  => sanitize_text_field( $detected_antispam['status'] ),
							'tone'    => sanitize_key( $detected_antispam['tone'] ),
							'scope'   => sanitize_text_field( $detected_antispam['providers'] ),
							'message' => sanitize_text_field( $detected_antispam['message'] ),
						),
					),
				)
			);
		}


		$challenge_inventory = $this->form_auditor->get_forms();
		$challenge_summary   = $this->form_auditor->get_challenge_summary( $challenge_inventory );
		$detected_challenge = isset( $challenge_summary['primary'] ) && is_array( $challenge_summary['primary'] ) ? $challenge_summary['primary'] : null;
		$assessment = SiteAssure_Challenge_Protection::monitoring_assessment( $challenge_inventory, $challenge_summary );
		$checks[] = $this->check( 'form_challenge_protection', 'forms', $assessment['tone'], __( 'Form challenge protection', 'site-assurance' ), $assessment['message'], $assessment['details'] );

		$previous_systems = $this->monitored_form_systems( (array) get_option( 'siteassure_form_system_baseline', array() ) );
		$current_systems  = array();
		foreach ( $systems as $system ) {
			$current_systems[ $system['plugin'] ] = array(
				'name'   => sanitize_text_field( $system['name'] ),
				'plugin' => sanitize_text_field( $system['plugin'] ),
			);
		}
		$current_systems = $this->monitored_form_systems( $current_systems );
		$unavailable_systems = array_diff_key( $previous_systems, $current_systems );
		if ( is_array( $previous_systems ) && $previous_systems ) {
			$missing_systems = array_diff_key( $previous_systems, $current_systems );
			$absence        = $this->confirm_form_system_absence( $previous_systems, $current_systems );
			$missing_systems = array_intersect_key( $missing_systems, $absence['confirmed'] );
			if ( $missing_systems ) {
				$checks[] = $this->check(
					'form_systems_removed',
					'forms',
					'critical',
					__( 'Previously monitored form plugin unavailable', 'site-assurance' ),
					sprintf( /* translators: %s: form provider name or names. */ __( 'These form systems are no longer active: %s', 'site-assurance' ), implode( ', ', array_map( 'sanitize_text_field', wp_list_pluck( $missing_systems, 'name' ) ) ) ),
					array( 'systems' => $missing_systems )
				);
			}
		} else {
			$this->confirm_form_system_absence( array(), $current_systems );
		}

		if ( ! $unavailable_systems ) {
			$checks[] = $this->check( 'form_systems_removed', 'forms', 'info', __( 'Monitored form providers', 'site-assurance' ),
				__( 'No selected form provider is currently missing.', 'site-assurance' ),
				array( 'notification_suppressed' => ! SiteAssure_Utils::monitored_form_provider_counts(), 'suppression_reason' => 'unused_form_provider' ) );
		}

		$all_forms     = array();
		$tracked_forms = array();
		foreach ( $provider_groups as $group ) {
			if ( empty( $group['available'] ) ) {
				continue;
			}
			$provider_forms = isset( $group['forms'] ) && is_array( $group['forms'] ) ? $group['forms'] : array();
			$all_forms      = array_merge( $all_forms, $provider_forms );
			$provider_tracked = array_values( array_filter( $provider_forms, function ( $form ) { return ! empty( $form['tracked'] ); } ) );
			foreach ( $provider_tracked as $form ) {
				$state = isset( $form['lifecycle_status'] ) ? $form['lifecycle_status'] : 'active';
				$slot = 'form_lifecycle_' . sanitize_key( str_replace( ':', '_', $form['key'] ) );
				$description = 'deleted' === $state ? __( 'was deleted or is no longer in its provider inventory', 'site-assurance' )
					: ( 'unpublished' === $state ? __( 'is no longer published', 'site-assurance' )
					: ( 'unlocated' === $state ? __( 'no longer has a discovered public placement', 'site-assurance' ) : __( 'is available for monitoring', 'site-assurance' ) ) );
				$checks[] = $this->check( $slot, 'forms', 'active' === $state ? 'pass' : 'warning', __( 'Monitored form availability', 'site-assurance' ),
					sprintf( /* translators: %1$s: form name, %2$s: translated form availability description. */ __( '"%1$s" %2$s. Review the page and form, or explicitly remove it from monitoring if this change was intentional.', 'site-assurance' ), $form['title'], $description ),
					array( 'lifecycle_status' => $state, 'form_key' => $form['key'], 'form_name' => $form['title'],
						'url' => isset( $form['last_known_url'] ) ? $form['last_known_url'] : '', 'forms' => array( array( 'key' => $form['key'], 'title' => $form['title'] ) ) ) );
			}
			$tracked_forms    = array_merge( $tracked_forms, $provider_tracked );
			$provider_id      = sanitize_key( $group['id'] );
			$provider_name    = sanitize_text_field( $group['name'] );

			if ( ! $provider_forms ) {
				// Divi and Elementor expose optional native form modules as part of
				// their broader builder runtime. A website can legitimately use the
				// builder with another form provider, so an empty native inventory is
				// not an assurance failure. Selected forms that later disappear remain
				// covered by form_removed_forms below.
				if ( $this->is_optional_builder_form_provider( $provider_id ) ) {
					continue;
				}
				$checks[] = $this->empty_form_inventory_check( $provider_id, $provider_name );
				continue;
			}

			if ( ! $provider_tracked ) {
				$checks[] = $this->check(
					'form_configuration_health_' . $provider_id,
					'forms',
					'info',
					sprintf( /* translators: %s: form provider name or names. */ __( 'No %s forms selected', 'site-assurance' ), $provider_name ),
					sprintf( /* translators: %s: form provider name or names. */ __( '%s is active, but no forms are selected for local assurance.', 'site-assurance' ), $provider_name )
				);
				continue;
			}

			$critical_forms = array_values( array_filter( $provider_tracked, function ( $form ) { return 'critical' === $form['health']; } ) );
			$warning_forms  = array_values( array_filter( $provider_tracked, function ( $form ) { return 'warning' === $form['health']; } ) );
			$health_status  = $critical_forms ? 'critical' : ( $warning_forms ? 'warning' : 'pass' );
			$attention_forms = array_merge( $critical_forms, $warning_forms );
			$health_message = 'pass' === $health_status
				? sprintf( /* translators: %d: form count. */ _n( '%d monitored form configuration passed the local audit.', '%d monitored form configurations passed the local audit.', count( $provider_tracked ), 'site-assurance' ), count( $provider_tracked ) )
				: sprintf( /* translators: %d: form count. */ _n( '%d form configuration needs review.', '%d form configurations need review.', count( $attention_forms ), 'site-assurance' ), count( $attention_forms ) );

			$checks[] = $this->check(
				'form_configuration_health_' . $provider_id,
				'forms',
				$health_status,
				sprintf( /* translators: %s: form provider name or names. */ __( '%s notification health', 'site-assurance' ), $provider_name ),
				$health_message,
				array(
					'provider' => $provider_id,
					'forms'    => array_map(
						function ( $form ) {
							return array(
								'key'      => sanitize_text_field( $form['key'] ),
								'provider' => sanitize_key( $form['provider'] ),
								'id'       => sanitize_text_field( (string) $form['id'] ),
								'title'    => sanitize_text_field( $form['title'] ),
								'url'      => $this->form_auditor->get_form_evidence_url( $form ),
								'health'   => sanitize_key( $form['health'] ),
								'summary'  => sanitize_text_field( $form['summary'] ),
								'issues'   => $form['issues'],
							);
						},
						$attention_forms ? $attention_forms : $provider_tracked
					),
				)
			);
		}

		if ( $this->form_auditor->supports_any_form_provider() ) {
			$operational = $this->form_auditor->get_operational_summary();
			if ( $operational['validation_supported'] ) {
				$validation_complete = $operational['validation_pass'] + $operational['validation_limited'];
				$validation_status   = $operational['validation_critical'] ? 'critical' : ( $operational['validation_warning'] ? 'warning' : ( $validation_complete === $operational['validation_supported'] ? 'pass' : 'info' ) );
				$validation_message  = $operational['validation_attention']
					? sprintf( /* translators: %d: form count. */ _n( '%d tracked form failed or could not complete its local validation check.', '%d tracked forms failed or could not complete their local validation checks.', $operational['validation_attention'], 'site-assurance' ), $operational['validation_attention'] )
					: ( $operational['validation_limited'] && $validation_complete === $operational['validation_supported']
						? ( $operational['validation_pass']
							? sprintf( /* translators: %1$d: fully validated form count, %2$d: partially checked form count. */ __( '%1$d tracked forms passed local validation; %2$d completed a partial local API check. Browser-based and passive assurance remain available.', 'site-assurance' ), $operational['validation_pass'], $operational['validation_limited'] )
							: sprintf( /* translators: %d: form count. */ _n( '%d tracked form completed a partial local API check. Browser-based and passive assurance remain available.', '%d tracked forms completed a partial local API check. Browser-based and passive assurance remain available.', $operational['validation_limited'], 'site-assurance' ), $operational['validation_limited'] ) )
						: ( $operational['validation_pass'] === $operational['validation_supported']
							? sprintf( /* translators: %d: form count. */ _n( '%d tracked form passed its available local validation check.', '%d tracked forms passed their available local validation checks.', $operational['validation_pass'], 'site-assurance' ), $operational['validation_pass'] )
							: __( 'Some validation-capable forms have not completed a local check yet.', 'site-assurance' ) ) );
				$checks[] = $this->check(
					'form_validation_health',
					'forms',
					$validation_status,
					__( 'Tracked form local validation', 'site-assurance' ),
					$validation_message,
					array( 'forms' => array_slice( (array) $operational['validation_attention_forms'], 0, 20 ) )
				);
			}

			if ( $operational['validation_unavailable'] ) {
				$unavailable = $operational['validation_unavailable'];
				$checks[] = $this->check(
					$operational['validation_supported'] ? 'form_validation_unavailable' : 'form_validation_health',
					'forms',
					'info',
					__( 'Tracked form local validation', 'site-assurance' ),
					sprintf( /* translators: %d: form count. */ _n( 'Local validation is unavailable for %d tracked form.', 'Local validation is unavailable for %d tracked forms.', $unavailable, 'site-assurance' ), $unavailable ),
					array( 'local_validation_unavailable' => true )
				);
			}

			if ( $operational['notification_supported'] ) {
				$notification_status = $operational['notification_critical'] ? 'critical' : ( $operational['notification_warning'] ? 'warning' : ( $operational['notification_pass'] === $operational['notification_supported'] ? 'pass' : 'info' ) );
				$notification_message = $operational['notification_attention']
					? sprintf( /* translators: %d: form count. */ _n( '%d tracked form could not complete its notification handoff check.', '%d tracked forms could not complete their notification handoff checks.', $operational['notification_attention'], 'site-assurance' ), $operational['notification_attention'] )
					: ( $operational['notification_pass'] === $operational['notification_supported']
						? sprintf( /* translators: %d: form count. */ _n( '%d tracked form prepared a notification and handed it to WordPress mail processing.', '%d tracked forms prepared notifications and handed them to WordPress mail processing.', $operational['notification_pass'], 'site-assurance' ), $operational['notification_pass'] )
						: __( 'Some notification-capable forms have not completed a handoff check yet.', 'site-assurance' ) );
				$checks[] = $this->check(
					'form_notification_handoff',
					'forms',
					$notification_status,
					__( 'Tracked form notification handoff', 'site-assurance' ),
					$notification_message,
					array( 'forms' => array_slice( (array) $operational['notification_attention_forms'], 0, 20 ) )
				);
			}

			$checks = array_merge( $checks, $this->form_presence_checks( $operational ) );

			if ( $operational['recent_failures'] ) {
				$checks[] = $this->check(
					'form_recent_real_failures',
					'forms',
					'critical',
					__( 'Latest real form outcome needs attention', 'site-assurance' ),
					sprintf( /* translators: %d: form count. */ _n( '%d tracked form most recently reported a failed or aborted real submission.', '%d tracked forms most recently reported failed or aborted real submissions.', $operational['recent_failures'], 'site-assurance' ), $operational['recent_failures'] ),
					array( 'forms' => array_slice( (array) $operational['recent_failure_forms'], 0, 20 ) )
				);
			}

			if ( ! $operational['recent_failures'] && ! empty( $operational['content_rejection_forms'] ) ) {
				$checks[] = $this->check( 'form_recent_real_failures', 'forms', 'pass', __( 'Real form outcome classification', 'site-assurance' ),
					__( 'The recorded notification refusal is a content rejection. No separate unclassified form-processing failure is currently reported.', 'site-assurance' ),
					array( 'forms' => $operational['content_rejection_forms'], 'notification_suppressed' => true, 'suppression_reason' => 'mail_content_rejection' ) );
			}

			$inactive_forms = array();
			foreach ( $tracked_forms as $tracked_form ) {
				$inactivity = isset( $tracked_form['inactivity'] ) && is_array( $tracked_form['inactivity'] )
					? $tracked_form['inactivity']
					: $this->form_auditor->get_inactivity_status( $tracked_form['key'], isset( $tracked_form['runtime'] ) ? $tracked_form['runtime'] : null );
				if ( 'warning' === $inactivity['status'] ) {
					$inactive_forms[] = array(
						'key'      => sanitize_text_field( $tracked_form['key'] ),
						'provider' => sanitize_key( $tracked_form['provider'] ),
						'id'       => sanitize_text_field( (string) $tracked_form['id'] ),
						'title'    => sanitize_text_field( $tracked_form['title'] ),
						'days'     => absint( $inactivity['days'] ),
						'message'  => sanitize_text_field( $inactivity['message'] ),
					);
				}
			}
			if ( $inactive_forms ) {
				$inactive_names = array_map( function( $form ) { return '“' . $form['title'] . '”'; }, array_slice( $inactive_forms, 0, 3 ) );
				$inactive_message = 1 === count( $inactive_forms )
					? sprintf( /* translators: %s: form title. */ __( '%s has exceeded its configured no-submission period.', 'site-assurance' ), $inactive_names[0] )
					: sprintf( /* translators: %1$d: affected form count, %2$s: comma-separated form titles, %3$s: ellipsis when further forms are omitted. */ __( '%1$d tracked forms have exceeded their configured no-submission periods: %2$s%3$s.', 'site-assurance' ), count( $inactive_forms ), implode( ', ', $inactive_names ), count( $inactive_forms ) > 3 ? __( ' and others', 'site-assurance' ) : '' );
				$checks[] = $this->check(
					'form_submission_inactivity',
					'forms',
					'warning',
					__( 'Tracked form submission inactivity', 'site-assurance' ),
					$inactive_message,
					array( 'forms' => $inactive_forms )
				);
			}

			$previous = get_option( 'siteassure_form_baseline', array() );
			$previous = is_array( $previous ) ? $previous : array();
			$normalized_previous = array();
			foreach ( $previous as $previous_key => $entry ) {
				$key = false !== strpos( (string) $previous_key, ':' ) ? sanitize_text_field( $previous_key ) : 'cf7:' . absint( $previous_key );
				if ( 'cf7:0' !== $key ) {
					$normalized_previous[ $key ] = is_array( $entry ) ? $entry : array();
				}
			}
			$current_keys  = array_values( array_filter( wp_list_pluck( $all_forms, 'key' ) ) );
			$selected_keys = $this->form_auditor->get_selected_form_keys();
			// An unloaded provider is an incomplete observation, not evidence of deletion.
			$observable_keys = array_values( array_filter( $selected_keys, function ( $key ) use ( $unavailable_providers ) {
				$parsed = $this->form_auditor->parse_form_key( $key );
				return ! isset( $unavailable_providers[ $parsed['provider'] ] );
			} ) );
			$missing_keys = array_values( array_diff( $observable_keys, $current_keys ) );
			if ( $missing_keys ) {
				$removed = array();
				foreach ( $missing_keys as $missing_key ) {
					$parsed = $this->form_auditor->parse_form_key( $missing_key );
					$removed[ $missing_key ] = isset( $normalized_previous[ $missing_key ] )
						? $normalized_previous[ $missing_key ]
						: array(
							'key'      => $missing_key,
							'provider' => $parsed['provider'],
							'id'       => $parsed['id'],
							'title'    => sprintf( /* translators: %s: record ID. */ __( 'Form #%s', 'site-assurance' ), $parsed['id'] ),
						);
				}
				$checks[] = $this->check(
					'form_removed_forms',
					'forms',
					'critical',
					__( 'Monitored forms were removed', 'site-assurance' ),
					sprintf( /* translators: %s: comma-separated form titles. */ __( 'These monitored forms are no longer present: %s', 'site-assurance' ), implode( ', ', array_map( 'sanitize_text_field', wp_list_pluck( $removed, 'title' ) ) ) ),
					array( 'forms' => $removed )
				);
			}
		}

		if ( $unavailable_providers ) {
			$checks[] = $this->check( 'form_provider_inventory_pending', 'forms', 'info', __( 'Confirming form inventory', 'site-assurance' ),
				__( 'A monitored form provider was not loaded in this request. Its forms have not been classified as removed. A fresh request will retry the inventory.', 'site-assurance' ),
				array( 'providers' => array_keys( $unavailable_providers ), 'notification_suppressed' => true ) );
			$previous_scan = $this->logger->get_latest_scan();
			foreach ( (array) ( $previous_scan['checks'] ?? array() ) as $prior ) {
				if ( 'forms' !== ( $prior['category'] ?? '' ) || ! in_array( $prior['status'] ?? '', array( 'warning', 'critical' ), true )
					|| in_array( $prior['id'], array( 'form_removed_forms', 'form_systems', 'form_systems_removed', 'wordpress_mail_health' ), true ) ) { continue; }
				$references = (array) ( $prior['details']['forms'] ?? array() );
				$references[] = array( 'key' => $prior['details']['form_key'] ?? '' );
				$affected = false;
				foreach ( $references as $reference ) {
					$key = $reference['key'] ?? ( $reference['form_key'] ?? '' );
					$parsed = $this->form_auditor->parse_form_key( $key );
					if ( isset( $unavailable_providers[ $parsed['provider'] ] ) ) { $affected = true; }
				}
				if ( ! $affected ) { continue; }
				$prior['details']['carried_forward'] = true;
				$prior['details']['notification_suppressed'] = true;
				$checks = array_values( array_filter( $checks, static function ( $check ) use ( $prior ) { return $check['id'] !== $prior['id']; } ) );
				$checks[] = $prior;
			}
		}

		return $checks;
	}


	/**
	 * WooCommerce and payment gateway checks.
	 *
	 * @param array $settings Settings.
	 * @return array
	 */
	private function check_woocommerce( $settings ) {
		if ( ! SiteAssure_Utils::is_woocommerce_active() ) {
			if ( ! empty( $settings['gateway_baseline_initialized'] ) ) {
				return array(
					$this->check(
						'woocommerce_status',
						'ecommerce',
						'critical',
						__( 'WooCommerce unavailable', 'site-assurance' ),
						__( 'WooCommerce was previously monitored but is no longer active. Checkout and payment gateways may be unavailable.', 'site-assurance' )
					),
				);
			}

			return array();
		}

		$checks = array();
		$checks[] = $this->check(
			'woocommerce_status',
			'ecommerce',
			'pass',
			__( 'WooCommerce', 'site-assurance' ),
			__( 'WooCommerce is active and its core classes loaded successfully.', 'site-assurance' ),
			array( 'version' => defined( 'WC_VERSION' ) ? WC_VERSION : '' )
		);

		$checkout_id = wc_get_page_id( 'checkout' );
		$checkout    = $checkout_id > 0 ? get_post( $checkout_id ) : null;
		if ( ! $checkout || 'publish' !== $checkout->post_status ) {
			$checks[] = $this->check(
				'checkout_page',
				'ecommerce',
				'critical',
				__( 'Checkout page', 'site-assurance' ),
				__( 'WooCommerce does not have a published checkout page assigned.', 'site-assurance' )
			);
		} else {
			$checks[] = $this->check(
				'checkout_page',
				'ecommerce',
				'pass',
				__( 'Checkout page', 'site-assurance' ),
				__( 'The assigned checkout page is published.', 'site-assurance' ),
				array( 'url' => get_permalink( $checkout_id ) )
			);
		}

		$gateway_data = $this->get_gateway_data();
		$expected     = isset( $settings['expected_gateways'] ) && is_array( $settings['expected_gateways'] ) ? $settings['expected_gateways'] : array();

		if ( empty( $settings['gateway_baseline_initialized'] ) ) {
			$expected = wp_list_pluck( array_filter( $gateway_data, function( $gateway ) {
				return ! empty( $gateway['enabled'] );
			} ), 'id' );

			$settings['expected_gateways']            = array_values( $expected );
			$settings['gateway_baseline_initialized'] = 1;
			update_option( 'siteassure_settings', $settings, false );
		}

		if ( empty( $gateway_data ) ) {
			$checks[] = $this->check(
				'payment_gateways',
				'ecommerce',
				'critical',
				__( 'Payment gateways', 'site-assurance' ),
				__( 'WooCommerce did not register any payment gateways.', 'site-assurance' )
			);
			return $checks;
		}

		$registered_ids = wp_list_pluck( $gateway_data, 'id' );
		$enabled_ids    = wp_list_pluck( array_filter( $gateway_data, function( $gateway ) {
			return ! empty( $gateway['enabled'] );
		} ), 'id' );
		$missing        = array_values( array_diff( $expected, $registered_ids ) );
		$disabled       = array_values( array_intersect( $expected, array_diff( $registered_ids, $enabled_ids ) ) );

		if ( $missing ) {
			$checks[] = $this->check(
				'payment_gateways',
				'ecommerce',
				'critical',
				__( 'Expected payment gateway missing', 'site-assurance' ),
				sprintf(
					/* translators: %s: payment gateway IDs. */
					__( 'WooCommerce did not register the following expected gateway(s): %s', 'site-assurance' ),
					implode( ', ', $missing )
				),
				array( 'gateways' => $gateway_data, 'missing' => $missing )
			);
		} elseif ( $disabled ) {
			$checks[] = $this->check(
				'payment_gateways',
				'ecommerce',
				'critical',
				__( 'Expected payment gateway disabled', 'site-assurance' ),
				sprintf(
					/* translators: %s: payment gateway IDs. */
					__( 'The following expected gateway(s) are registered but disabled: %s', 'site-assurance' ),
					implode( ', ', $disabled )
				),
				array( 'gateways' => $gateway_data, 'disabled' => $disabled )
			);
		} else {
			$checks[] = $this->check(
				'payment_gateways',
				'ecommerce',
				'pass',
				__( 'Expected payment gateways', 'site-assurance' ),
				sprintf(
					/* translators: %d: expected payment gateways. */
					_n( '%d expected gateway is registered and enabled.', '%d expected gateways are registered and enabled.', count( $expected ), 'site-assurance' ),
					count( $expected )
				),
				array( 'gateways' => $gateway_data, 'expected' => $expected )
			);
		}

		$checkout_access_mode = SiteAssure_Utils::woocommerce_checkout_access_mode();
		$guest_enabled = 'guest' === $checkout_access_mode;
		$checks[] = $this->check(
			'checkout_access_policy',
			'ecommerce',
			'info',
			__( 'Checkout access policy', 'site-assurance' ),
			'guest' === $checkout_access_mode
				? __( 'Guest checkout is enabled. This is an informational policy check, not a skipped or failed checkout step.', 'site-assurance' )
				: ( 'account_creation_at_checkout' === $checkout_access_mode
					? __( 'Checkout can create the customer account while the order is completed. Login is not required for the read-only checkout journey.', 'site-assurance' )
					: __( 'An existing customer login is required before checkout. The managed Assurance Test User is used for the independent journey.', 'site-assurance' ) ),
			array(
				'guest_checkout'       => $guest_enabled,
				'checkout_access_mode' => $checkout_access_mode,
			)
		);

		return $checks;
	}

	/**
	 * Build a normalized check record.
	 *
	 * @param string $id Check ID.
	 * @param string $category Category.
	 * @param string $status Status.
	 * @param string $title Title.
	 * @param string $message Message.
	 * @param array  $details Details.
	 * @return array
	 */
	private function check( $id, $category, $status, $title, $message, $details = array() ) {
		return array(
			'id'       => sanitize_key( $id ),
			'category' => sanitize_key( $category ),
			'status'   => in_array( $status, array( 'pass', 'warning', 'critical', 'info' ), true ) ? $status : 'info',
			'title'    => sanitize_text_field( $title ),
			'message'  => sanitize_text_field( $message ),
			'details'  => is_array( $details ) ? $details : array(),
		);
	}

	/**
	 * Return fatal events recorded in the last day.
	 *
	 * @return array
	 */
	private function get_recent_fatal_events() {
		$events = method_exists( $this->logger, 'get_events_by_type' ) ? $this->logger->get_events_by_type( 'fatal_error', 250 ) : $this->logger->get_events( 100, 'critical' );
		$cutoff = time() - DAY_IN_SECONDS;
		$confirmed = array();
		if ( class_exists( 'SiteAssure_Fatal_Impact' ) ) { foreach ( SiteAssure_Fatal_Impact::groups() as $group ) { if ( 'confirmed' === $group['state'] ) { $confirmed[ $group['id'] ] = true; } } }

		return array_values( array_filter( $events, function( $event ) use ( $cutoff, $confirmed ) {
			$at = class_exists( 'SiteAssure_Fatal_Assurance' ) ? SiteAssure_Fatal_Assurance::event_timestamp( $event ) : mysql2date( 'U', $event['created_at'], false );
			return 'fatal_error' === $event['event_type'] && $at <= time() && ( $at >= $cutoff || isset( $confirmed[ $event['context']['fatal_group_id'] ?? '' ] ) );
		} ) );
	}

	/**
	 * Return normalized supported form-system data for admin screens.
	 *
	 * @return array
	 */
	public function get_form_system_data() {
		return $this->detect_form_systems();
	}

	/**
	 * Detect supported form systems.
	 *
	 * @return array
	 */
	private function detect_form_systems() {
		$systems = array();
		$fresh_active_plugins = $this->fresh_active_plugin_files();
		$map     = array(
			'contact-form-7/wp-contact-form-7.php' => array(
				'name'       => 'Contact Form 7',
				'shortcode'  => '[contact-form-7',
				'post_type'  => 'wpcf7_contact_form',
			),
			'gravityforms/gravityforms.php' => array(
				'name'       => 'Gravity Forms',
				'shortcode'  => '[gravityform',
				'count_type' => 'gravity_forms',
			),
			'wpforms-lite/wpforms.php' => array(
				'name'      => 'WPForms Lite',
				'shortcode' => '[wpforms',
				'post_type' => 'wpforms',
			),
			'wpforms/wpforms.php' => array(
				'name'      => 'WPForms',
				'shortcode' => '[wpforms',
				'post_type' => 'wpforms',
			),
			'fluentform/fluentform.php' => array(
				'name'       => 'Fluent Forms',
				'shortcode'  => '[fluentform',
				'count_type' => 'fluent_forms',
			),
			'elementor-pro/elementor-pro.php' => array(
				'name'       => 'Elementor Forms',
				'shortcode'  => '"widgetType":"form"',
				'count_type' => 'references',
			),
			'ninja-forms/ninja-forms.php' => array(
				'name'       => 'Ninja Forms',
				'shortcode'  => '[ninja_form',
				'count_type' => 'ninja_forms',
			),
			'formidable/formidable.php' => array(
				'name'       => 'Formidable Forms',
				'shortcode'  => '[formidable',
				'count_type' => 'formidable_forms',
			),
		);

		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		foreach ( $map as $plugin_file => $definition ) {
			$active = in_array( $plugin_file, $fresh_active_plugins, true )
				|| is_plugin_active( $plugin_file )
				|| ( is_multisite() && is_plugin_active_for_network( $plugin_file ) )
				|| $this->form_system_runtime_is_available( $plugin_file );
			if ( ! $active ) {
				continue;
			}

			$references = $this->count_form_references( $definition['shortcode'] );
			$configured = $this->count_configured_forms( $definition, $references );

			$systems[] = array(
				'name'               => $definition['name'],
				'plugin'             => $plugin_file,
				'configured_forms'   => $configured,
				'content_references' => $references,
			);
		}

		// A provider loaded from a renamed or non-standard plugin directory can
		// expose its runtime API without matching the canonical plugin basename.
		// Treat the active adapter as authoritative so a working public form does
		// not become a false "form system unavailable" result.
		$detected_plugins = array_values( wp_list_pluck( $systems, 'plugin' ) );
		foreach ( $this->form_auditor->get_adapters( true ) as $adapter ) {
			$plugin_file = sanitize_text_field( $adapter->get_plugin_file() );
			if ( ! $plugin_file || in_array( $plugin_file, $detected_plugins, true ) ) {
				continue;
			}
			$forms = $adapter->get_forms();
			$systems[] = array(
				'name'               => sanitize_text_field( $adapter->get_name() ),
				'plugin'             => $plugin_file,
				'configured_forms'   => is_array( $forms ) ? count( $forms ) : 0,
				'content_references' => 0,
			);
			$detected_plugins[] = $plugin_file;
		}

		return $systems;
	}

	/** Limit provider availability to explicit selected forms, never installed inventory. */
	private function monitored_form_systems( $systems ) {
		$counts = SiteAssure_Utils::monitored_form_provider_counts();
		$owners = array();
		foreach ( $this->form_auditor->get_adapters() as $adapter ) $owners[ $adapter->get_plugin_file() ] = $adapter->get_id();
		return array_filter( (array) $systems, static function ( $system ) use ( $counts, $owners ) {
			$file = $system['plugin'] ?? '';
			if ( 'legacy' === $file ) return (bool) $counts;
			$provider = SiteAssure_Utils::form_provider_for_plugin( $file ) ?: ( $owners[ $file ] ?? '' );
			return $provider && ! empty( $counts[ $provider ] );
		} );
	}

	/** An empty provider is inventory information, not evidence of a broken form. */
	private function empty_form_inventory_check( $provider_id, $provider_name ) {
		return $this->check( 'form_inventory_' . $provider_id, 'forms', 'info',
			sprintf( __( '%s form inventory', 'site-assurance' ), $provider_name ),
			sprintf( __( '%s is installed; no forms have been configured.', 'site-assurance' ), $provider_name ),
			array( 'provider' => $provider_id, 'notification_suppressed' => true, 'suppression_reason' => 'unused_form_provider' ) );
	}

	/**
	 * Read active plugin state directly from persistent storage.
	 *
	 * WordPress' active-plugin helpers normally read through the object cache.
	 * During and immediately after an update, that cached list can briefly lag
	 * behind the database even though the provider remains active. Runtime API
	 * checks below remain authoritative, while this uncached read provides a
	 * second independent source for requests where the provider has not loaded.
	 *
	 * @return array
	 */
	private function fresh_active_plugin_files() {
		global $wpdb;

		$active = array();
		$raw    = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'active_plugins'
			)
		);
		$site_active = maybe_unserialize( $raw );
		if ( is_array( $site_active ) ) {
			$active = array_merge( $active, array_values( $site_active ) );
		}

		if ( is_multisite() ) {
			$network_id = function_exists( 'get_current_network_id' ) ? get_current_network_id() : 1;
			$raw_network = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->prepare(
					"SELECT meta_value FROM {$wpdb->sitemeta} WHERE site_id = %d AND meta_key = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$network_id,
					'active_sitewide_plugins'
				)
			);
			$network_active = maybe_unserialize( $raw_network );
			if ( is_array( $network_active ) ) {
				$active = array_merge( $active, array_keys( $network_active ) );
			}
		}

		return array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $active ) ) ) );
	}

	/**
	 * Use the provider API loaded in the current request as authoritative evidence
	 * when the active-plugin option is temporarily stale.
	 *
	 * @param string $plugin_file Plugin basename.
	 * @return bool
	 */
	private function form_system_runtime_is_available( $plugin_file ) {
		$runtime = array(
			'contact-form-7/wp-contact-form-7.php' => $this->form_auditor->supports_cf7(),
			'gravityforms/gravityforms.php'        => class_exists( 'GFAPI' ) || class_exists( 'GFForms' ),
			'wpforms-lite/wpforms.php'             => function_exists( 'wpforms' ) || post_type_exists( 'wpforms' ),
			'wpforms/wpforms.php'                  => function_exists( 'wpforms' ) || post_type_exists( 'wpforms' ),
			'fluentform/fluentform.php'            => defined( 'FLUENTFORM' ) || function_exists( 'wpFluent' ),
			'elementor-pro/elementor-pro.php'      => defined( 'ELEMENTOR_PRO_VERSION' ) || class_exists( '\\ElementorPro\\Plugin' ),
			'ninja-forms/ninja-forms.php'          => function_exists( 'Ninja_Forms' ) || class_exists( 'Ninja_Forms' ),
			'formidable/formidable.php'            => class_exists( 'FrmForm' ) || class_exists( 'FrmAppHelper' ),
		);

		return ! empty( $runtime[ $plugin_file ] );
	}

	/**
	 * Require two observations at least ten minutes apart before treating a
	 * provider disappearance as real. Rapid scans during a plugin update cannot
	 * therefore confirm a temporary unload as a public-form outage.
	 *
	 * @param array $previous Previously accepted provider baseline.
	 * @param array $current Current provider map.
	 * @return array{confirmed:array,pending:array}
	 */
	/** Retry an incomplete provider inventory in a fresh, fully bootstrapped request. */
	private function schedule_form_provider_retry( $providers, $source ) {
		$key = 'siteassure_form_provider_inventory_retry';
		if ( ! $providers ) { delete_option( $key ); return; }
		$state = (array) get_option( $key, array() );
		if ( empty( $state['started_at'] ) || time() - absint( $state['started_at'] ) > DAY_IN_SECONDS ) {
			$state = array( 'started_at' => time(), 'attempts' => 0 );
		}
		if ( 'provider_inventory_retry' === $source ) { ++$state['attempts']; }
		$state['providers'] = $providers;
		update_option( $key, $state, false );
		if ( $state['attempts'] < 3 && ! wp_next_scheduled( 'siteassure_form_provider_retry' ) ) {
			wp_schedule_single_event( time() + 5 * MINUTE_IN_SECONDS, 'siteassure_form_provider_retry' );
		}
	}

	private function confirm_form_system_absence( $previous, $current ) {
		$stored    = get_option( 'siteassure_form_system_absence_confirmations', array() );
		$stored    = is_array( $stored ) ? $stored : array();
		$now       = time();
		$minimum_confirmation_gap = 10 * MINUTE_IN_SECONDS;
		$next      = array();
		$confirmed = array();
		$pending   = array();

		foreach ( (array) $previous as $plugin => $definition ) {
			$plugin = sanitize_text_field( (string) $plugin );
			if ( '' === $plugin ) {
				continue;
			}
			$stored_confirmation = isset( $stored[ $plugin ] ) ? $stored[ $plugin ] : array();
			if ( is_array( $stored_confirmation ) ) {
				$count            = absint( isset( $stored_confirmation['count'] ) ? $stored_confirmation['count'] : 0 );
				$last_observed_at = absint( isset( $stored_confirmation['last_observed_at'] ) ? $stored_confirmation['last_observed_at'] : 0 );
			} else {
				// Reset legacy consecutive counters to one observation so an older
				// rapid double-scan cannot immediately survive this stronger check.
				$count            = absint( $stored_confirmation ) ? 1 : 0;
				$last_observed_at = $now;
			}
			if ( isset( $current[ $plugin ] ) ) {
				$count = 0;
			} elseif ( ! $count ) {
				$count            = 1;
				$last_observed_at = $now;
			} elseif ( $now - $last_observed_at >= $minimum_confirmation_gap ) {
				$count            = min( 2, $count + 1 );
				$last_observed_at = $now;
			}
			if ( $count ) {
				$next[ $plugin ] = array(
					'count'            => $count,
					'last_observed_at' => $last_observed_at,
				);
				if ( $count >= 2 ) {
					$confirmed[ $plugin ] = $definition;
				} else {
					$pending[ $plugin ] = $definition;
				}
			}
		}

		update_option( 'siteassure_form_system_absence_confirmations', $next, false );
		return array( 'confirmed' => $confirmed, 'pending' => $pending );
	}

	/**
	 * Count saved forms for a supported form system when a reliable local source exists.
	 *
	 * @param array $definition Form-system definition.
	 * @param int   $references Number of published content references.
	 * @return int|null
	 */
	private function count_configured_forms( $definition, $references ) {
		global $wpdb;

		if ( ! empty( $definition['post_type'] ) ) {
			return (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(ID) FROM {$wpdb->posts} WHERE post_type = %s AND post_status NOT IN ('trash', 'auto-draft', 'inherit')",
					$definition['post_type']
				)
			);
		}

		$count_type = isset( $definition['count_type'] ) ? $definition['count_type'] : '';

		if ( 'gravity_forms' === $count_type && class_exists( 'GFAPI' ) && is_callable( array( 'GFAPI', 'get_forms' ) ) ) {
			$forms = GFAPI::get_forms();
			return is_array( $forms ) ? count( $forms ) : null;
		}

		if ( 'references' === $count_type ) {
			return null;
		}

		$table_suffixes = array(
			'fluent_forms'     => 'fluentform_forms',
			'ninja_forms'      => 'nf3_forms',
			'formidable_forms' => 'frm_forms',
		);

		if ( isset( $table_suffixes[ $count_type ] ) ) {
			$table = $wpdb->prefix . $table_suffixes[ $count_type ];
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );

			if ( $found === $table ) {
				return (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
		}

		return null;
	}

	/**
	 * Count published posts or pages that contain a supported form reference.
	 *
	 * @param string $needle Shortcode or builder-data marker.
	 * @return int
	 */
	private function count_form_references( $needle ) {
		global $wpdb;

		if ( ! $needle ) {
			return 0;
		}

		$like = '%' . $wpdb->esc_like( $needle ) . '%';

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT p.ID)
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} pm
					ON p.ID = pm.post_id AND pm.meta_key = '_elementor_data'
				WHERE p.post_status = 'publish'
				AND (p.post_content LIKE %s OR pm.meta_value LIKE %s)",
				$like,
				$like
			)
		);
	}

	/**
	 * Return registered WooCommerce gateways.
	 *
	 * @return array
	 */
	public function get_gateway_data() {
		if ( ! SiteAssure_Utils::is_woocommerce_active() ) {
			return array();
		}

		try {
			$gateway_objects = WC()->payment_gateways()->payment_gateways();
		} catch ( Throwable $throwable ) {
			return array();
		}

		$data = array();
		foreach ( $gateway_objects as $id => $gateway ) {
			$plugin_file = '';

			try {
				$reflection = new ReflectionClass( $gateway );
				$class_file = wp_normalize_path( (string) $reflection->getFileName() );
				$plugin_dir = trailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) );

				if ( 0 === strpos( $class_file, $plugin_dir ) ) {
					$plugin_file = $this->plugin_main_file_from_path( $class_file );
				}
			} catch ( ReflectionException $exception ) {
				$plugin_file = '';
			}

			$data[] = array(
				'id'           => sanitize_key( $id ),
				'title'        => wp_strip_all_tags( isset( $gateway->title ) ? $gateway->title : $gateway->get_method_title() ),
				'method_title' => wp_strip_all_tags( method_exists( $gateway, 'get_method_title' ) ? $gateway->get_method_title() : $id ),
				'enabled'      => isset( $gateway->enabled ) && 'yes' === $gateway->enabled,
				'class'        => get_class( $gateway ),
				'plugin'       => $plugin_file,
			);
		}

		return $data;
	}

	/**
	 * Resolve a plugin-owned class file to the plugin's main file.
	 *
	 * @param string $file Absolute plugin file path.
	 * @return string
	 */
	private function plugin_main_file_from_path( $file ) {
		$plugins_dir = trailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) );
		$file        = wp_normalize_path( $file );

		if ( 0 !== strpos( $file, $plugins_dir ) ) {
			return '';
		}

		$relative = ltrim( substr( $file, strlen( $plugins_dir ) ), '/' );
		$parts    = explode( '/', $relative );

		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		if ( count( $parts ) > 1 ) {
			$directory = $parts[0];
			$plugins   = get_plugins( '/' . $directory );

			if ( $plugins ) {
				$main_file = array_key_first( $plugins );
				return $directory . '/' . $main_file;
			}
		}

		return plugin_basename( $file );
	}

	/**
	 * Close local incidents whose monitored page or form was explicitly removed.
	 *
	 * Configuration changes are authoritative and do not represent a real-site
	 * recovery, so this reconciliation is local, immediate, and notification-free.
	 *
	 * @param array $previous_settings Settings before the administrator change.
	 * @param array $current_settings Settings after the administrator change.
	 * @return array Reconciliation counts.
	 */
	public function reconcile_monitoring_configuration( $previous_settings, $current_settings ) {
		$previous_settings = is_array( $previous_settings ) ? $previous_settings : array();
		$current_settings  = is_array( $current_settings ) ? $current_settings : array();
		$previous_pages    = isset( $previous_settings['critical_pages'] ) ? (array) $previous_settings['critical_pages'] : array();
		$current_pages     = isset( $current_settings['critical_pages'] ) ? (array) $current_settings['critical_pages'] : array();
		$current_page_ids  = array_values( array_filter( array_map( array( 'SiteAssure_Utils', 'critical_page_identity' ), $current_pages ) ) );
		$current_page_urls = array_values(
			array_filter(
				array_map(
					static function ( $page ) {
						$url = isset( $page['url'] ) ? SiteAssure_Utils::sanitize_monitor_url( $page['url'] ) : '';
						return $url ? strtolower( untrailingslashit( $url ) ) : '';
					},
					$current_pages
				)
			)
		);
		foreach ( $previous_pages as $page ) {
			$identity = SiteAssure_Utils::critical_page_identity( $page );
			$page_url = ! empty( $page['url'] ) ? SiteAssure_Utils::sanitize_monitor_url( $page['url'] ) : '';
			$page_url = $page_url ? strtolower( untrailingslashit( $page_url ) ) : '';
			if ( ! $identity || in_array( $identity, $current_page_ids, true ) || ( $page_url && in_array( $page_url, $current_page_urls, true ) ) ) {
				continue;
			}
			if ( ! empty( $page['url'] ) ) {
				$this->clear_critical_page_content_baseline( $page['url'] );
			}
		}
		return $this->reconcile_active_incidents_with_current_configuration( $current_settings );
	}

	/**
	 * Reconcile active target-scoped incidents against the settings now in force.
	 *
	 * This also runs once during upgrade so monitors removed by an older release
	 * do not leave permanent open incidents behind.
	 *
	 * @param array|null $settings Current settings, or null to load them.
	 * @return array Reconciliation counts.
	 */
	public function reconcile_active_incidents_with_current_configuration( $settings = null ) {
		$settings          = is_array( $settings ) ? $settings : SiteAssure_Utils::get_settings();
		$current_pages     = isset( $settings['critical_pages'] ) ? (array) $settings['critical_pages'] : array();
		$current_page_ids  = array_values( array_filter( array_map( array( 'SiteAssure_Utils', 'critical_page_identity' ), $current_pages ) ) );
		$current_page_urls = array_values(
			array_filter(
				array_map(
					static function ( $page ) {
						$url = isset( $page['url'] ) ? SiteAssure_Utils::sanitize_monitor_url( $page['url'] ) : '';
						return $url ? strtolower( untrailingslashit( $url ) ) : '';
					},
					$current_pages
				)
			)
		);
		$current_form_keys = $this->tracked_form_keys_from_settings( $settings );
		$counts            = array( 'resolved' => 0, 'pages' => 0, 'forms' => 0 );
		$counts['resolved'] += count( $this->capabilities->reconcile_healthy_incidents( $this->capabilities->evaluate( $settings ), true, true ) );

		foreach ( $this->logger->get_active_incidents( 500 ) as $incident ) {
			$context = isset( $incident['context'] ) && is_array( $incident['context'] ) ? $incident['context'] : array();
			$details = isset( $context['details'] ) && is_array( $context['details'] ) ? $context['details'] : array();
			$check   = array(
				'id'       => isset( $context['check_id'] ) ? sanitize_key( $context['check_id'] ) : '',
				'category' => isset( $incident['area'] ) ? sanitize_key( $incident['area'] ) : 'monitoring',
				'details'  => $details,
			);
			$target = '';

			if ( 'pages' === $check['category'] ) {
				$page_identity = SiteAssure_Utils::critical_page_identity( $details );
				$page_url      = ! empty( $details['url'] ) ? SiteAssure_Utils::sanitize_monitor_url( $details['url'] ) : '';
				$page_url      = $page_url ? strtolower( untrailingslashit( $page_url ) ) : '';
				$is_configured = ( $page_identity && in_array( $page_identity, $current_page_ids, true ) )
					|| ( $page_url && in_array( $page_url, $current_page_urls, true ) );
				if ( $page_identity && ! $is_configured ) {
					$target = 'page';
				}
			} elseif ( 'forms' === $check['category'] && $this->is_form_selection_incident( $check['id'] ) ) {
				$incident_form_keys = $this->incident_form_keys( $details );
				if ( ( $incident_form_keys && ! array_intersect( $incident_form_keys, $current_form_keys ) )
					|| ( ! $incident_form_keys && ! $current_form_keys ) ) {
					$target = 'form';
				}
			}

			if ( ! $target || ! $this->resolve_removed_monitor_incident( $incident, $check, $details, $target ) ) {
				continue;
			}
			++$counts['resolved'];
			++$counts[ 'page' === $target ? 'pages' : 'forms' ];
		}

		// A removed page cannot produce either of the clean detector results that
		// content findings normally require. Drop only pending entries whose stored
		// page evidence no longer matches the configured set.
		$pending = get_option( 'siteassure_pending_content_recoveries', array() );
		if ( is_array( $pending ) && $pending ) {
			foreach ( $pending as $pending_id => $entry ) {
				$pending_check   = isset( $entry['check'] ) && is_array( $entry['check'] ) ? $entry['check'] : array();
				$pending_details = isset( $pending_check['details'] ) && is_array( $pending_check['details'] ) ? $pending_check['details'] : array();
				$page_identity   = SiteAssure_Utils::critical_page_identity( $pending_details );
				$page_url        = ! empty( $pending_details['url'] ) ? SiteAssure_Utils::sanitize_monitor_url( $pending_details['url'] ) : '';
				$page_url        = $page_url ? strtolower( untrailingslashit( $page_url ) ) : '';
				$is_configured   = ( $page_identity && in_array( $page_identity, $current_page_ids, true ) )
					|| ( $page_url && in_array( $page_url, $current_page_urls, true ) );
				if ( $page_identity && ! $is_configured ) {
					unset( $pending[ $pending_id ] );
				}
			}
			if ( $pending ) {
				update_option( 'siteassure_pending_content_recoveries', $pending, false );
			} else {
				delete_option( 'siteassure_pending_content_recoveries' );
			}
		}

		return $counts;
	}

	/** Resolve and audit one incident that no longer has a configured target. */
	private function resolve_removed_monitor_incident( $incident, $check, $details, $target ) {
		$summary = 'page' === $target
			? __( 'Monitoring for this page was removed by an administrator, so its open incident was closed.', 'site-assurance' )
			: __( 'Monitoring for the affected form was removed by an administrator, so its open incident was closed.', 'site-assurance' );
		$incident_id = $this->logger->resolve_incident_by_id( $incident['id'], $summary );
		if ( ! $incident_id ) {
			return false;
		}

		$resolved_check = array(
			'id'       => $check['id'],
			'category' => $check['category'],
			'status'   => 'pass',
			'title'    => isset( $incident['title'] ) ? sanitize_text_field( $incident['title'] ) : __( 'Site issue', 'site-assurance' ),
			'message'  => $summary,
			'details'  => array_merge(
				$details,
				array(
					'monitor_removed'         => true,
					'notification_suppressed' => true,
					'suppression_reason'      => 'monitor_removed_by_administrator',
				)
			),
		);
		$this->logger->log_event(
			'issue_resolved',
			'pass',
			sprintf( /* translators: %s: affected component or check title. */ __( '%s resolved', 'site-assurance' ), $resolved_check['title'] ),
			$summary,
			array( 'check' => $resolved_check, 'incident_id' => $incident_id ),
			SiteAssure_Utils::fingerprint( array( 'monitor_removed', $incident_id ) )
		);

		return true;
	}

	/** Return normalized selected form keys, including legacy CF7 settings. */
	private function tracked_form_keys_from_settings( $settings ) {
		$keys = isset( $settings['tracked_forms'] ) ? (array) $settings['tracked_forms'] : array();
		foreach ( isset( $settings['tracked_cf7_forms'] ) ? (array) $settings['tracked_cf7_forms'] : array() as $form_id ) {
			if ( absint( $form_id ) ) {
				$keys[] = 'cf7:' . absint( $form_id );
			}
		}

		return array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $keys ) ) ) );
	}

	/** Return form keys explicitly represented in an incident's stored evidence. */
	private function incident_form_keys( $details ) {
		$keys = array();
		foreach ( array( 'form_key', 'key' ) as $field ) {
			if ( ! empty( $details[ $field ] ) && false !== strpos( (string) $details[ $field ], ':' ) ) {
				$keys[] = sanitize_text_field( $details[ $field ] );
			}
		}
		foreach ( isset( $details['forms'] ) ? (array) $details['forms'] : array() as $form_key => $form ) {
			$form_has_active_finding = ! is_array( $form )
				|| empty( $form['health'] )
				|| in_array( sanitize_key( $form['health'] ), array( 'warning', 'critical' ), true );
			if ( $form_has_active_finding && is_string( $form_key ) && false !== strpos( $form_key, ':' ) ) {
				$keys[] = sanitize_text_field( $form_key );
			}
			if ( $form_has_active_finding && is_array( $form ) ) {
				foreach ( array( 'form_key', 'key' ) as $field ) {
					if ( ! empty( $form[ $field ] ) && false !== strpos( (string) $form[ $field ], ':' ) ) {
						$keys[] = sanitize_text_field( $form[ $field ] );
					}
				}
			}
		}

		return array_values( array_unique( array_filter( $keys ) ) );
	}

	/** Whether an incident is derived from the administrator's tracked-form set. */
	private function is_form_selection_incident( $check_id ) {
		$check_id = sanitize_key( $check_id );
		return 0 === strpos( $check_id, 'form_configuration_health_' ) || 0 === strpos( $check_id, 'form_lifecycle_' )
			|| in_array(
				$check_id,
				array(
					'form_validation_health',
					'form_notification_handoff',
					'form_frontend_presence',
					'form_frontend_connectivity',
					'form_recent_real_failures',
					'form_submission_inactivity',
					'form_removed_forms',
				),
				true
			);
	}

	/** Whether a provider is an optional form module within a page builder. */
	private function is_optional_builder_form_provider( $provider_id ) {
		return in_array( sanitize_key( $provider_id ), array( 'divi', 'elementor' ), true );
	}

	/** Empty provider inventories are informational, including old stored warnings. */
	private function is_retired_empty_form_inventory_check( $check ) {
		$id = isset( $check['id'] ) ? sanitize_key( $check['id'] ) : '';

		return in_array( $id, array( 'form_inventory_cf7', 'form_inventory_wpforms', 'form_inventory_gravityforms', 'form_inventory_formidable', 'form_inventory_ninjaforms', 'form_inventory_divi', 'form_inventory_elementor' ), true );
	}

	/**
	 * Record newly appearing and resolved issues.
	 *
	 * @param array|null $previous Previous scan.
	 * @param array      $current Current scan.
	 * @return array
	 */
	private function record_issue_changes( $previous, $current, $presence_only = false ) {
		$previous_map               = array();
		$current_map                = array();
		$pending_content_recoveries = $presence_only ? array() : (array) get_option( 'siteassure_pending_content_recoveries', array() );
		$next_content_recoveries    = array();
		$resolved_ids               = array();
		$changes                    = array(
			'new'      => array(),
			'resolved' => array(),
			'ongoing'  => array(),
		);

		if ( is_array( $previous ) && ! empty( $previous['checks'] ) ) {
			foreach ( $previous['checks'] as $check ) {
				if ( ! empty( $check['id'] ) ) {
					$previous_map[ SiteAssure_Utils::incident_identity( $check ) ] = $check;
				}
			}
		}

		foreach ( $current['checks'] as $check ) {
			$identity                = SiteAssure_Utils::incident_identity( $check );
			$current_map[ $identity ] = $check;
			$old_status    = isset( $previous_map[ $identity ]['status'] ) ? $previous_map[ $identity ]['status'] : '';
			$old_message   = isset( $previous_map[ $identity ]['message'] ) ? (string) $previous_map[ $identity ]['message'] : '';
			$old_details   = isset( $previous_map[ $identity ]['details'] ) ? SiteAssure_Utils::json_encode( $previous_map[ $identity ]['details'] ) : '{}';
			$check_details = isset( $check['details'] ) ? SiteAssure_Utils::json_encode( $check['details'] ) : '{}';

			if ( in_array( $check['status'], array( 'warning', 'critical' ), true ) ) {
				$incident_id = $this->logger->open_incident( $check, isset( $current['source'] ) ? $current['source'] : 'scan' );
				$check['incident_id'] = $incident_id;
				if ( $old_status !== $check['status'] || $old_message !== (string) $check['message'] || $old_details !== $check_details ) {
					$changes['new'][] = $check;
					$fingerprint = SiteAssure_Utils::fingerprint( array( 'scan_issue', $identity, $check['status'], $check['message'] ) );
					// The underlying fatal_error event already contains the component and
					// error details. Logging this aggregate check as a second activity item
					// made one fatal error appear multiple times after adjacent scans.
					if ( 'recent_fatal_errors' !== sanitize_key( $check['id'] ) ) {
						$this->logger->log_event(
							'scan_issue',
							$check['status'],
							$check['title'],
							$check['message'],
							array( 'check' => $check, 'incident_id' => $incident_id ),
							$fingerprint
						);
					}
				} else {
					$changes['ongoing'][] = $check;
				}
			}
		}

		if ( ! $presence_only ) {
			$protected_results = array();
			foreach ( $current['checks'] as $check ) {
				if ( 'capabilities' === $check['category'] && ! empty( $check['details']['result']['id'] ) ) {
					$result = $check['details']['result'];
					$protected_results[ $result['id'] ] = $result;
				}
			}
			foreach ( $this->capabilities->reconcile_healthy_incidents( $protected_results ) as $resolution ) {
				$changes['resolved'][] = $resolution;
				$resolved_ids[ SiteAssure_Utils::incident_identity( $resolution ) ] = true;
			}
		}

		// Content-integrity findings require two explicit clean detector runs. A
		// missing, skipped, or incomplete check resets the clean count without
		// resolving the incident.
		foreach ( $pending_content_recoveries as $id => $pending ) {
			$old_check = isset( $pending['check'] ) && is_array( $pending['check'] ) ? $pending['check'] : array();
			if ( ! $this->requires_confirmed_content_recovery( $old_check ) ) {
				continue;
			}
			$identity = SiteAssure_Utils::incident_identity( $old_check );

			$current_check = isset( $current_map[ $identity ] ) ? $current_map[ $identity ] : array();
			if ( ! empty( $current_check ) && in_array( $current_check['status'], array( 'warning', 'critical' ), true ) ) {
				continue;
			}
			if ( empty( $current_check ) && ! $this->is_critical_page_check_still_monitored( $old_check ) ) {
				$this->record_resolved_issue( $changes, $old_check, $this->removed_monitor_resolution_check( $old_check, 'page' ) );
				$resolved_ids[ $identity ] = true;
				continue;
			}

			$clean_count = $this->is_confirmed_content_clean_scan( $current_check )
				? absint( isset( $pending['clean_count'] ) ? $pending['clean_count'] : 0 ) + 1
				: 0;
			if ( $clean_count >= 2 ) {
				$this->record_resolved_issue( $changes, $old_check, $current_check );
				$resolved_ids[ $identity ] = true;
				continue;
			}

			$next_content_recoveries[ $identity ] = array(
				'check'       => $old_check,
				'clean_count' => $clean_count,
			);
		}

		foreach ( $previous_map as $id => $old_check ) {
			if ( ! in_array( $old_check['status'], array( 'warning', 'critical' ), true ) ) {
				continue;
			}
			if ( isset( $current_map[ $id ] ) && in_array( $current_map[ $id ]['status'], array( 'warning', 'critical' ), true ) ) {
				continue;
			}
			if ( in_array( $old_check['id'], array( 'form_frontend_presence', 'form_frontend_connectivity' ), true )
				&& isset( $current_map[ $id ] ) && 'info' === $current_map[ $id ]['status']
				&& empty( $current_map[ $id ]['details']['cloud_visibility_passed'] ) ) { continue; }
			if ( isset( $resolved_ids[ $id ] ) ) {
				continue;
			}
			if ( 'capabilities' === $old_check['category'] && 0 === strpos( $old_check['id'], 'protected_' ) ) {
				// Protected components are reconciled above against the current selection and runtime state.
				continue;
			}
			if ( $this->is_retired_empty_form_inventory_check( $old_check ) ) {
				$details = isset( $old_check['details'] ) && is_array( $old_check['details'] ) ? $old_check['details'] : array();
				$details['notification_suppressed'] = true;
				$details['suppression_reason']      = 'unused_form_provider';
				$this->record_resolved_issue(
					$changes,
					$old_check,
					array(
						'id'       => isset( $old_check['id'] ) ? $old_check['id'] : $id,
						'category' => 'forms',
						'status'   => 'pass',
						'title'    => isset( $old_check['title'] ) ? $old_check['title'] : __( 'Form provider inventory', 'site-assurance' ),
						'message'  => __( 'An unused form provider is optional. The former inventory warning was closed; selected forms remain monitored separately.', 'site-assurance' ),
						'details'  => $details,
					)
				);
				continue;
			}
			if ( $this->requires_confirmed_content_recovery( $old_check ) ) {
				$current_check = isset( $current_map[ $id ] ) ? $current_map[ $id ] : array();
				if ( empty( $current_check ) && ! $this->is_critical_page_check_still_monitored( $old_check ) ) {
					$this->record_resolved_issue( $changes, $old_check, $this->removed_monitor_resolution_check( $old_check, 'page' ) );
					$resolved_ids[ $id ] = true;
					continue;
				}
				$next_content_recoveries[ $id ] = array(
					'check'       => $old_check,
					'clean_count' => $this->is_confirmed_content_clean_scan( $current_check ) ? 1 : 0,
				);
				continue;
			}

			$resolved_check = isset( $current_map[ $id ] ) ? $current_map[ $id ] : array(
				'id'       => isset( $old_check['id'] ) ? $old_check['id'] : $id,
				'category' => isset( $old_check['category'] ) ? $old_check['category'] : 'monitoring',
				'status'   => 'pass',
				'title'    => isset( $old_check['title'] ) ? $old_check['title'] : __( 'Site issue', 'site-assurance' ),
				'message'  => __( 'The issue is no longer reported by the current scan.', 'site-assurance' ),
			);
			$this->record_resolved_issue( $changes, $old_check, $resolved_check );
		}

		if ( $presence_only ) { return $changes; }
		if ( $next_content_recoveries ) {
			update_option( 'siteassure_pending_content_recoveries', $next_content_recoveries, false );
		} else {
			delete_option( 'siteassure_pending_content_recoveries' );
		}

		return $changes;
	}

	/**
	 * Whether this finding must be cleared by two complete content scans.
	 *
	 * @param array $check Previously failing check.
	 * @return bool
	 */
	private function requires_confirmed_content_recovery( $check ) {
		$id      = isset( $check['id'] ) ? sanitize_key( $check['id'] ) : '';
		$details = isset( $check['details'] ) && is_array( $check['details'] ) ? $check['details'] : array();

		return 0 === strpos( $id, 'critical_page_' )
			&& ( ! empty( $details['builder_artifacts'] ) || ! empty( $details['content_baseline_warning'] ) );
	}

	/** Whether the critical page represented by an old check remains configured. */
	private function is_critical_page_check_still_monitored( $check ) {
		$details  = isset( $check['details'] ) && is_array( $check['details'] ) ? $check['details'] : array();
		$identity = SiteAssure_Utils::critical_page_identity( $details );
		if ( ! $identity ) {
			// Without page evidence, do not infer removal from a missing scan result.
			return true;
		}

		$settings = SiteAssure_Utils::get_settings();
		foreach ( isset( $settings['critical_pages'] ) ? (array) $settings['critical_pages'] : array() as $page ) {
			$old_url     = ! empty( $details['url'] ) ? SiteAssure_Utils::sanitize_monitor_url( $details['url'] ) : '';
			$current_url = ! empty( $page['url'] ) ? SiteAssure_Utils::sanitize_monitor_url( $page['url'] ) : '';
			if ( hash_equals( $identity, SiteAssure_Utils::critical_page_identity( $page ) )
				|| ( $old_url && $current_url && hash_equals( strtolower( untrailingslashit( $old_url ) ), strtolower( untrailingslashit( $current_url ) ) ) ) ) {
				return true;
			}
		}

		return false;
	}

	/** Build the passing check used when an administrator removes a monitor. */
	private function removed_monitor_resolution_check( $old_check, $target ) {
		$target  = 'form' === $target ? 'form' : 'page';
		$details = isset( $old_check['details'] ) && is_array( $old_check['details'] ) ? $old_check['details'] : array();
		$details['monitor_removed']         = true;
		$details['notification_suppressed'] = true;
		$details['suppression_reason']      = 'monitor_removed_by_administrator';

		return array(
			'id'       => isset( $old_check['id'] ) ? $old_check['id'] : '',
			'category' => isset( $old_check['category'] ) ? $old_check['category'] : ( 'form' === $target ? 'forms' : 'pages' ),
			'status'   => 'pass',
			'title'    => isset( $old_check['title'] ) ? $old_check['title'] : __( 'Site issue', 'site-assurance' ),
			'message'  => 'form' === $target
				? __( 'Monitoring for the affected form was removed by an administrator, so its open incident was closed.', 'site-assurance' )
				: __( 'Monitoring for this page was removed by an administrator, so its open incident was closed.', 'site-assurance' ),
			'details'  => $details,
		);
	}

	/**
	 * Confirm that the page content detector completed and found no content issue.
	 *
	 * @param array $check Current check.
	 * @return bool
	 */
	private function is_confirmed_content_clean_scan( $check ) {
		$details = isset( $check['details'] ) && is_array( $check['details'] ) ? $check['details'] : array();

		return ! empty( $check )
			&& 'pass' === ( isset( $check['status'] ) ? $check['status'] : '' )
			&& ! empty( $details['content_detector_completed'] )
			&& empty( $details['builder_artifacts'] )
			&& empty( $details['content_baseline_warning'] );
	}

	/**
	 * Resolve one stored incident and append its recovery change.
	 *
	 * @param array $changes Changes collected for the scan.
	 * @param array $old_check Previously failing check.
	 * @param array $resolved_check Current clean check.
	 * @return void
	 */
	private function record_resolved_issue( &$changes, $old_check, $resolved_check ) {
		if ( empty( $resolved_check ) ) {
			$resolved_check = array(
				'id'       => isset( $old_check['id'] ) ? $old_check['id'] : '',
				'category' => isset( $old_check['category'] ) ? $old_check['category'] : 'monitoring',
				'status'   => 'pass',
				'title'    => isset( $old_check['title'] ) ? $old_check['title'] : __( 'Site issue', 'site-assurance' ),
				'message'  => __( 'The issue is no longer reported by the current scan.', 'site-assurance' ),
			);
		}
		$old_details = isset( $old_check['details'] ) && is_array( $old_check['details'] ) ? $old_check['details'] : array();
		if ( 'recent_fatal_errors' === ( $old_check['id'] ?? '' ) ) {
			// The final day of a real incident can be a quiet history warning.
			// Only the local recipient previously alerted should get its recovery.
			$receipt = get_option( 'siteassure_local_fatal_recipient', '' );
			$sent = $receipt && 'pass' === ( $resolved_check['status'] ?? '' )
				&& hash_equals( (string) $receipt, wp_hash( strtolower( (string) SiteAssure_Utils::get_notification_email() ) ) );
			if ( $receipt ) {
				delete_option( 'siteassure_local_fatal_recipient' );
			}
			$resolved_check['details']['public_failure_alert_sent'] = $sent;
			$resolved_check['details']['notification_suppressed'] = ! $sent;
		} elseif ( ! empty( $old_details['notification_suppressed'] ) ) {
			$resolved_check['details'] = isset( $resolved_check['details'] ) && is_array( $resolved_check['details'] ) ? $resolved_check['details'] : array();
			$resolved_check['details']['notification_suppressed'] = true;
			$resolved_check['details']['suppression_reason'] = isset( $old_details['suppression_reason'] ) ? sanitize_key( $old_details['suppression_reason'] ) : 'intentional_admin_change';
		}

		$resolved_check['message'] = $this->recovery_message_for_check( $old_check, $resolved_check );
		$incident_id = $this->logger->resolve_incident( $resolved_check );
		$resolved_check['incident_id'] = $incident_id;
		$changes['resolved'][] = $resolved_check;
		$this->logger->log_event(
			'issue_resolved',
			'pass',
			sprintf( /* translators: %s: affected component or check title. */ __( '%s resolved', 'site-assurance' ), $resolved_check['title'] ),
			$resolved_check['message'],
			array( 'check' => $resolved_check, 'incident_id' => $incident_id )
		);
	}

	/**
	 * Describe the finding that a clean scan actually cleared.
	 *
	 * @param array $old_check Previously failing check.
	 * @param array $clean_check Current clean check.
	 * @return string
	 */
	private function recovery_message_for_check( $old_check, $clean_check ) {
		$old_details = isset( $old_check['details'] ) && is_array( $old_check['details'] ) ? $old_check['details'] : array();
		$clean_details = isset( $clean_check['details'] ) && is_array( $clean_check['details'] ) ? $clean_check['details'] : array();
		if ( ! empty( $clean_details['monitor_removed'] ) || 'monitor_removed_by_administrator' === ( isset( $clean_details['suppression_reason'] ) ? $clean_details['suppression_reason'] : '' ) ) {
			return ! empty( $clean_check['message'] )
				? sanitize_textarea_field( $clean_check['message'] )
				: __( 'Monitoring was removed by an administrator, so the open incident was closed.', 'site-assurance' );
		}
		$builders    = ! empty( $old_details['builder_artifacts'] ) && is_array( $old_details['builder_artifacts'] )
			? array_values( array_filter( array_map( 'sanitize_text_field', $old_details['builder_artifacts'] ) ) )
			: array();

		if ( $builders ) {
			return sprintf(
				/* translators: %s: comma-separated builder names. */
				__( 'Visible page-builder shortcode markup is no longer detected (%s).', 'site-assurance' ),
				implode( ', ', $builders )
			);
		}

		if ( ! empty( $old_details['content_baseline_warning'] ) ) {
			return __( 'The primary page content is back within its accepted baseline range.', 'site-assurance' );
		}

		return ! empty( $clean_check['message'] )
			? sanitize_textarea_field( $clean_check['message'] )
			: __( 'The issue is no longer reported by the current scan.', 'site-assurance' );
	}

	/**
	 * Store baselines used for future comparison.
	 *
	 * @param array $scan Scan.
	 * @return void
	 */
	private function store_current_baselines( $scan ) {
		foreach ( $scan['checks'] as $check ) {
			if ( 'permalinks' === ( $check['id'] ?? '' ) ) { $this->store_permalink_baseline( $check ); break; }
		}

		update_option(
			'siteassure_last_plugin_state',
			array_values( (array) get_option( 'active_plugins', array() ) ),
			false
		);

		foreach ( $scan['checks'] as $check ) {
			if ( 'payment_gateways' === $check['id'] && ! empty( $check['details']['gateways'] ) ) {
				update_option( 'siteassure_last_gateway_state', $check['details']['gateways'], false );
				break;
			}
		}

		$previous_system_baseline = (array) get_option( 'siteassure_form_system_baseline', array() );
		$system_baseline = $this->monitored_form_systems( $previous_system_baseline );
		foreach ( $this->monitored_form_systems( $this->detect_form_systems() ) as $system ) {
			$system_baseline[ $system['plugin'] ] = array( 'name' => sanitize_text_field( $system['name'] ), 'plugin' => sanitize_text_field( $system['plugin'] ) );
		}
		if ( $system_baseline !== $previous_system_baseline ) update_option( 'siteassure_form_system_baseline', $system_baseline, false );

		if ( $this->form_auditor->supports_any_form_provider() ) {
			$current_baseline  = $this->form_auditor->get_form_baseline();
			$previous_baseline = (array) get_option( 'siteassure_form_baseline', array() );
			$selected_keys     = $this->form_auditor->get_selected_form_keys();
			$normalized_previous = array();

			foreach ( $previous_baseline as $previous_key => $entry ) {
				$key = false !== strpos( (string) $previous_key, ':' ) ? sanitize_text_field( $previous_key ) : 'cf7:' . absint( $previous_key );
				if ( 'cf7:0' !== $key ) {
					$normalized_previous[ $key ] = is_array( $entry ) ? $entry : array();
				}
			}

			// Preserve the last known name and fingerprint for a selected form that
			// has disappeared. This keeps deletion findings readable on later scans
			// until the administrator updates the tracked-form selection.
			foreach ( $selected_keys as $selected_key ) {
				if ( ! isset( $current_baseline[ $selected_key ] ) && isset( $normalized_previous[ $selected_key ] ) ) {
					$current_baseline[ $selected_key ] = $normalized_previous[ $selected_key ];
				}
			}

			update_option( 'siteassure_form_baseline', $current_baseline, false );
		}
	}
}
