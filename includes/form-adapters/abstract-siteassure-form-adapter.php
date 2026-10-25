<?php
/**
 * Shared helpers for form-provider assurance adapters.
 *
 * @package SiteAssure
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class SiteAssure_Form_Adapter_Abstract implements SiteAssure_Form_Adapter_Interface {

	/**
	 * Form assurance orchestrator.
	 *
	 * @var SiteAssure_Form_Auditor
	 */
	protected $manager;

	/**
	 * Logger.
	 *
	 * @var SiteAssure_Logger
	 */
	protected $logger;

	/**
	 * Per-request form cache.
	 *
	 * @var array|null
	 */
	protected $forms_cache = null;

	/**
	 * Constructor.
	 *
	 * @param SiteAssure_Form_Auditor $manager Form assurance orchestrator.
	 * @param SiteAssure_Logger       $logger Logger.
	 */
	public function __construct( SiteAssure_Form_Auditor $manager, SiteAssure_Logger $logger ) {
		$this->manager = $manager;
		$this->logger  = $logger;
	}

	/**
	 * Default hook registration.
	 *
	 * @return void
	 */
	public function register() {}

	/**
	 * Default capabilities shared by normalized adapters.
	 *
	 * @return array
	 */
	public function get_capabilities() {
		return array(
			'inventory'             => true,
			'configuration_audit'   => true,
			'validation_check'      => false,
			'notification_handoff'  => false,
			'frontend_presence'     => true,
			'passive_outcomes'      => true,
			'change_monitoring'     => true,
		);
	}

	/**
	 * Build the stable provider-qualified form key.
	 *
	 * @param int|string $form_id Provider form ID.
	 * @return string
	 */
	protected function form_key( $form_id ) {
		return $this->manager->form_key( $this->get_id(), $form_id );
	}

	/**
	 * Complete a provider-specific form record with shared assurance state.
	 *
	 * @param array $form Provider-specific normalized data.
	 * @return array
	 */
	protected function finalize_form( $form ) {
		$form_id            = isset( $form['id'] ) ? $form['id'] : 0;
		$form_key           = $this->form_key( $form_id );
		$runtime            = $this->manager->get_form_runtime( $form_key );
		$tracked            = $this->manager->is_form_tracked( $this->get_id(), $form_id );
		$capabilities       = $this->get_capabilities();
		$inactivity         = $this->manager->get_inactivity_status( $form_key, $runtime );
		$health             = isset( $form['health'] ) ? sanitize_key( $form['health'] ) : 'pass';
		$operational_health = $health;

		if ( $tracked ) {
			$runtime_statuses = array();
			if ( ! empty( $capabilities['validation_check'] ) ) {
				$runtime_statuses[] = isset( $runtime['validation_status'] ) ? $runtime['validation_status'] : 'unknown';
			}
			if ( ! empty( $capabilities['notification_handoff'] ) ) {
				$runtime_statuses[] = isset( $runtime['notification_status'] ) ? $runtime['notification_status'] : 'unknown';
			}
			if ( ! empty( $capabilities['frontend_presence'] ) ) {
				$runtime_statuses[] = isset( $runtime['presence_status'] ) ? $runtime['presence_status'] : 'unknown';
			}
			foreach ( $runtime_statuses as $status ) {
				if ( 'critical' === $status ) {
					$operational_health = 'critical';
					break;
				}
				if ( 'warning' === $status && 'critical' !== $operational_health ) {
					$operational_health = 'warning';
				}
			}
			if ( in_array( $runtime['last_status'], array( 'mail_failed', 'aborted', 'failed' ), true ) ) {
				$operational_health = 'mail_failed' === $runtime['last_status'] || 'failed' === $runtime['last_status'] ? 'critical' : 'warning';
			}
			if ( 'critical' === $runtime['last_real_mail_status'] ) {
				$operational_health = 'critical';
			}
			if ( 'warning' === $inactivity['status'] && 'critical' !== $operational_health ) {
				$operational_health = 'warning';
			}
		}

		$form['provider']           = $this->get_id();
		$form['provider_name']      = $this->get_name();
		$form['plugin']             = $this->get_plugin_file();
		$form['key']                = $form_key;
		$form['tracked']            = $tracked;
		$form['runtime']            = $runtime;
		$form['inactivity']         = $inactivity;
		$form['operational_health'] = $operational_health;
		$form['capabilities']       = $capabilities;
		$form['placements']         = isset( $form['placements'] ) && is_array( $form['placements'] ) ? $form['placements'] : array();
		$form['placement_count']    = count( $form['placements'] );
		$form['placement_label']    = $this->placement_label( $form['placements'] );
		$form['mail_enabled']       = ! empty( $form['mail_enabled'] );
		$form['recipient']          = isset( $form['recipient'] ) ? sanitize_text_field( $form['recipient'] ) : '';
		$form['issues']             = $this->normalize_issues( isset( $form['issues'] ) ? $form['issues'] : array() );
		$form['summary']            = isset( $form['summary'] ) ? sanitize_text_field( $form['summary'] ) : '';
		$form['edit_url']           = isset( $form['edit_url'] ) ? esc_url_raw( $form['edit_url'] ) : '';
		$challenge_source          = array_key_exists( 'challenge_source', $form ) ? $form['challenge_source'] : array();
		$form['challenge']         = $this->manager->get_form_challenge_status( $this->get_id(), $form_id, $challenge_source );
		unset( $form['challenge_source'] );

		if ( $tracked && in_array( $form['challenge']['status'], array( 'warning', 'critical' ), true ) && 'critical' !== $form['operational_health'] ) {
			$form['operational_health'] = $form['challenge']['status'];
		}

		return $form;
	}

	/**
	 * Normalize provider issues so malformed adapter data cannot break wp-admin.
	 *
	 * @param mixed $issues Provider issue records.
	 * @return array
	 */
	private function normalize_issues( $issues ) {
		$normalized = array();
		foreach ( (array) $issues as $issue ) {
			if ( is_array( $issue ) ) {
				$title   = isset( $issue['title'] ) ? $issue['title'] : __( 'Configuration review', 'site-assurance' );
				$message = isset( $issue['message'] ) ? $issue['message'] : $title;
				$normalized[] = $this->issue( isset( $issue['severity'] ) ? $issue['severity'] : 'warning', $title, $message );
				continue;
			}
			if ( is_scalar( $issue ) && '' !== trim( (string) $issue ) ) {
				$normalized[] = $this->issue( 'warning', __( 'Configuration review', 'site-assurance' ), (string) $issue );
			}
		}
		return $normalized;
	}

	/**
	 * Return a compact placement label.
	 *
	 * @param array $placements Placement records.
	 * @return string
	 */
	protected function placement_label( $placements ) {
		$template_count = count(
			array_filter(
				(array) $placements,
				function ( $placement ) {
					return ! empty( $placement['is_template'] );
				}
			)
		);
		$content_count = count( (array) $placements ) - $template_count;

		if ( $template_count > 0 && 0 === $content_count ) {
			return __( 'Template placement detected', 'site-assurance' );
		}
		if ( $content_count > 1 ) {
			return sprintf(
				/* translators: %d: number of published content placements. */
				_n( 'Used on %d content item', 'Used on %d content items', $content_count, 'site-assurance' ),
				$content_count
			);
		}
		if ( 1 === $content_count ) {
			foreach ( (array) $placements as $placement ) {
				if ( empty( $placement['is_template'] ) ) {
					return isset( $placement['title'] ) ? sanitize_text_field( $placement['title'] ) : __( 'Location detected', 'site-assurance' );
				}
			}
		}
		if ( $template_count > 0 ) {
			return __( 'Template placement detected', 'site-assurance' );
		}

		return __( 'Location not detected', 'site-assurance' );
	}

	/**
	 * Query native published content for provider-specific references.
	 *
	 * @param array    $needles Text fragments used to narrow the database query.
	 * @param callable $matches Callback receiving combined content.
	 * @return array
	 */
	protected function find_placements( $needles, $matches ) {
		global $wpdb;

		$needles = array_values( array_filter( array_map( 'strval', (array) $needles ) ) );
		if ( ! $needles ) {
			return array();
		}

		$where = array();
		$args  = array( $wpdb->posts );
		foreach ( $needles as $needle ) {
			$where[] = 'p.post_content LIKE %s';
			$args[]  = '%' . $wpdb->esc_like( $needle ) . '%';
		}

		$sql = "SELECT DISTINCT p.ID, p.post_title, p.post_type, p.post_content
			FROM %i p
			WHERE p.post_status IN ('publish', 'private')
			AND (" . implode( ' OR ', $where ) . ")
			ORDER BY p.post_type = 'page' DESC, p.ID ASC
			LIMIT 250";

		// The query joins only constant LIKE placeholders; every needle and the table identifier is prepared.
		$rows           = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$template_types = array(
			'wp_template', 'wp_template_part', 'wp_block',
			'et_pb_layout', 'et_theme_builder', 'et_template', 'et_header_layout', 'et_body_layout', 'et_footer_layout',
			'elementor_library', 'fl-builder-template', 'fl-theme-layout',
			'ct_template', 'bricks_template', 'breakdance_template', 'fusion_template',
			'kadence_element', 'generatepress_elements', 'astra-advanced-hook',
		);
		$placements     = array();

		foreach ( (array) $rows as $row ) {
			$content = (string) $row['post_content'];
			if ( ! call_user_func( $matches, $content ) ) {
				continue;
			}

			$is_template  = in_array( $row['post_type'], $template_types, true );
			$placements[] = array(
				'id'          => absint( $row['ID'] ),
				'title'       => $row['post_title'] ? sanitize_text_field( $row['post_title'] ) : sprintf( /* translators: %d: record ID. */ __( 'Content #%d', 'site-assurance' ), absint( $row['ID'] ) ),
				'type'        => sanitize_key( $row['post_type'] ),
				'url'         => $is_template ? '' : esc_url_raw( get_permalink( absint( $row['ID'] ) ) ),
				'is_template' => $is_template,
			);
		}

		return $placements;
	}

	/**
	 * Fetch and cache one public placement response.
	 *
	 * @param string $url Public URL.
	 * @return array|WP_Error
	 */
	protected function fetch_presence_response( $url ) {
		return $this->manager->get_presence_response( $url );
	}

	/** Presence-only recovery is available to adapters with an HTTP detector. */
	public function run_presence_check( $form ) {
		return array( 'status' => 'unknown', 'message' => __( 'This provider does not perform a local HTTP presence check.', 'site-assurance' ), 'url' => '' );
	}

	/**
	 * Persist runtime data for this provider.
	 *
	 * @param int|string $form_id Provider form ID.
	 * @param array      $runtime Runtime data.
	 * @return void
	 */
	protected function save_runtime( $form_id, $runtime ) {
		$this->manager->save_form_runtime( $this->form_key( $form_id ), $runtime );
	}

	/**
	 * Build a normalized issue.
	 *
	 * @param string $severity Severity.
	 * @param string $title Issue title.
	 * @param string $message Issue message.
	 * @return array
	 */
	protected function issue( $severity, $title, $message ) {
		return $this->manager->issue( $severity, $title, $message );
	}
}
