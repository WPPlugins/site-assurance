<?php
/**
 * WPForms assurance adapter.
 *
 * @package SiteAssure
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SiteAssure_Form_Adapter_WPForms extends SiteAssure_Form_Adapter_Abstract {

	/** @return string */
	public function get_id() {
		return 'wpforms';
	}

	/** @return string */
	public function get_name() {
		return 'WPForms';
	}

	/** @return string */
	public function get_plugin_file() {
		return 'wpforms-lite/wpforms.php';
	}

	/** @return bool */
	public function is_available() {
		return function_exists( 'wpforms' ) || post_type_exists( 'wpforms' ) || class_exists( 'WPForms' );
	}

	/** @return array */
	public function get_capabilities() {
		return array(
			'inventory'            => true,
			'configuration_audit'  => true,
			'validation_check'     => false,
			'notification_handoff' => true,
			'frontend_presence'    => true,
			'passive_outcomes'     => true,
			'change_monitoring'    => true,
			'transaction_testing'  => true,
		);
	}

	/** @return void */
	public function register() {
		add_action( 'wpforms_process', array( $this, 'begin_real_submission' ), 1, 3 );
		add_action( 'wpforms_process_complete', array( $this, 'record_successful_submission' ), 100, 4 );
		add_filter( 'wpforms_entry_email_atts', array( $this, 'begin_notification_mail' ), 1, 5 );
		add_action( 'save_post_wpforms', array( $this, 'form_saved' ), 30, 3 );
	}

	/** Re-register only SiteAssure callbacks after cloud-test hook suppression. */
	public function register_cloud_test_hooks() {
		add_action( 'wpforms_process', array( $this, 'begin_real_submission' ), 1, 3 );
		add_action( 'wpforms_process_entry_saved', array( $this, 'record_cloud_entry_saved' ), PHP_INT_MAX, 4 );
		add_action( 'wpforms_process_complete', array( $this, 'record_successful_submission' ), PHP_INT_MAX, 4 );
		add_action( 'wpforms_ajax_submit_completed', array( $this->manager, 'record_wpforms_cloud_ajax_completion' ), PHP_INT_MAX, 2 );
		add_filter( 'wpforms_entry_email_atts', array( $this, 'begin_notification_mail' ), PHP_INT_MAX, 5 );
	}

	/** Capture the entry from WPForms itself, before its notification templates use it. */
	public function record_cloud_entry_saved( $fields, $entry, $form_data, $entry_id ) {
		$this->manager->record_wpforms_cloud_entry_saved( absint( $form_data['id'] ?? 0 ), $entry_id, $form_data, $fields );
	}

	/**
	 * Begin correlating WordPress mail outcomes with a real WPForms request after
	 * WPForms has completed its initial field validation.
	 *
	 * @param array $fields Processed fields.
	 * @param array $entry Raw entry.
	 * @param array $form_data Form data.
	 * @return void
	 */
	public function begin_real_submission( $fields, $entry, $form_data ) {
		$form_id = isset( $form_data['id'] ) ? absint( $form_data['id'] ) : 0;
		if ( ! $form_id ) {
			return;
		}
		if ( $this->manager->is_cloud_wpforms_test_running() ) {
			// Re-apply the request-scoped provider hook lock at the point WPForms
			// enters processing. This catches integrations that registered after the
			// signed request was authorized, while retaining SiteAssure's own
			// completion and notification observers.
			$this->manager->lock_cloud_wpforms_action_hooks( $form_id );
			$this->manager->record_wpforms_cloud_processing_started( $form_id );
			return;
		}
		$title = isset( $form_data['settings']['form_title'] ) ? $form_data['settings']['form_title'] : get_the_title( $form_id );
		$this->manager->begin_real_form_request( $this->get_id(), $form_id, $title );
	}

	/**
	 * Schedule assurance after a WPForms form changes.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post Post object.
	 * @param bool    $update Whether this is an update.
	 * @return void
	 */
	public function form_saved( $post_id, $post, $update ) {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		$this->forms_cache = null;
		$this->manager->schedule_change_triggered_assurance();
	}

	/**
	 * Record successful real WPForms processing.
	 *
	 * WPForms fires this after entry processing and notifications. Field values are
	 * intentionally ignored.
	 *
	 * @param array $fields Processed fields.
	 * @param array $entry Raw entry.
	 * @param array $form_data Form data.
	 * @param int   $entry_id Entry ID.
	 * @return void
	 */
	/**
	 * Link a real WPForms notification to its provider-qualified form before mail.
	 *
	 * This filter also runs inside WPForms background email tasks, allowing the
	 * subsequent WordPress mail result to be attributed after the original request.
	 *
	 * @param array $email Notification attributes.
	 * @param array $fields Processed fields.
	 * @param array $entry Raw entry.
	 * @param array $form_data Form data.
	 * @param mixed $notification_id Notification ID.
	 * @return array
	 */
	public function begin_notification_mail( $email, $fields, $entry, $form_data, $notification_id ) {
		$form_id = isset( $form_data['id'] ) ? absint( $form_data['id'] ) : 0;
		if ( $form_id && $this->manager->is_cloud_wpforms_test_running() ) {
			return $this->manager->reroute_authorized_wpforms_email_atts( $email, $form_id );
		}
		if ( $form_id ) {
			$title = isset( $form_data['settings']['form_title'] ) ? $form_data['settings']['form_title'] : get_the_title( $form_id );
			$this->manager->begin_provider_mail_request( $this->get_id(), $form_id, $title );
		}
		return $email;
	}

	public function record_successful_submission( $fields, $entry, $form_data, $entry_id ) {
		$form_id = isset( $form_data['id'] ) ? absint( $form_data['id'] ) : 0;
		if ( ! $form_id ) {
			return;
		}
		if ( $this->manager->is_cloud_wpforms_test_running() ) {
			$this->manager->record_wpforms_cloud_submission_complete( $form_id, absint( $entry_id ), $form_data, $fields );
			return;
		}
		$title = isset( $form_data['settings']['form_title'] ) ? $form_data['settings']['form_title'] : get_the_title( $form_id );
		$this->manager->complete_real_form_request( $this->get_id(), $form_id, $title, 'completed', __( 'WPForms completed a real submission. No WordPress mail outcome was observed during the request.', 'site-assurance' ) );
	}

	/** @return array */
	public function get_forms() {
		if ( is_array( $this->forms_cache ) ) {
			return $this->forms_cache;
		}
		if ( ! $this->is_available() ) {
			return array();
		}

		$posts = get_posts(
			array(
				'post_type'      => 'wpforms',
				'post_status'    => array( 'publish', 'draft', 'private' ),
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
		$ids = array_map( 'absint', wp_list_pluck( $posts, 'ID' ) );
		$this->manager->resolve_tracked_provider_ids( $this->get_id(), $ids );
		$forms = array();

		foreach ( $posts as $post ) {
			$data       = $this->decode_form_data( $post );
			$form_id    = absint( $post->ID );
			$settings   = isset( $data['settings'] ) && is_array( $data['settings'] ) ? $data['settings'] : array();
			$title      = ! empty( $settings['form_title'] ) ? $settings['form_title'] : ( get_the_title( $post ) ?: sprintf( /* translators: %d: record ID. */ __( 'Form #%d', 'site-assurance' ), $form_id ) );
			$placements = $this->find_wpforms_placements( $form_id );
			$audit      = $this->audit_form( $post, $data );
			$transaction = $this->transaction_compatibility( $data, $placements );
			$forms[]    = $this->finalize_form(
				array(
					'id'            => $form_id,
					'title'         => sanitize_text_field( $title ),
					'status'        => $post->post_status,
					'placements'    => $placements,
					'health'        => $audit['health'],
					'summary'       => $audit['summary'],
					'issues'        => $audit['issues'],
					'mail_enabled'  => $audit['mail_enabled'],
					'recipient'     => $audit['recipient'],
					'last_modified' => $post->post_modified,
					'fingerprint'   => $audit['fingerprint'],
					'edit_url'              => admin_url( 'admin.php?page=wpforms-builder&view=fields&form_id=' . $form_id ),
					'transaction_supported' => ! empty( $transaction['supported'] ),
					'transaction_reason'    => isset( $transaction['reason'] ) ? sanitize_text_field( $transaction['reason'] ) : '',
					'challenge_source'      => $data,
				)
			);
		}

		$this->forms_cache = $forms;
		return $forms;
	}

	/**
	 * Build the browser transaction profile for a supported WPForms form.
	 *
	 * @param int    $form_id Form ID.
	 * @param string $form_url Public placement URL.
	 * @param string $run_id Cloud run ID.
	 * @param string $inbox_address Independent receiving address.
	 * @param string $scenario Test scenario.
	 * @return array|WP_Error
	 */
	public function get_transaction_profile( $form_id, $form_url, $run_id, $inbox_address, $scenario = 'standard' ) {
		$form_id = absint( $form_id );
		$post    = $form_id ? get_post( $form_id ) : null;
		if ( ! $post || 'wpforms' !== $post->post_type ) {
			return new WP_Error( 'wpforms_form_missing', __( 'The requested WPForms form could not be found.', 'site-assurance' ) );
		}
		$form_url = esc_url_raw( $form_url );
		if ( ! $form_url || ! SiteAssure_Utils::same_site_url( $form_url, home_url( '/' ) ) ) {
			return new WP_Error( 'wpforms_form_url_invalid', __( 'The monitored WPForms location is not a valid URL on this website.', 'site-assurance' ) );
		}
		$data       = $this->decode_form_data( $post );
		$placements = $this->find_wpforms_placements( $form_id );
		$compatible = $this->transaction_compatibility( $data, $placements );
		if ( empty( $compatible['supported'] ) ) {
			return new WP_Error( 'wpforms_transaction_unsupported', isset( $compatible['reason'] ) ? $compatible['reason'] : __( 'This WPForms configuration is not safe for automated transaction testing.', 'site-assurance' ) );
		}

		$fields   = array();
		$scenario = sanitize_key( $scenario );
		foreach ( (array) ( isset( $data['fields'] ) ? $data['fields'] : array() ) as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			// WPForms numbers fields from zero; a missing ID is different from ID 0.
			if ( ! isset( $field['id'] ) || ! ( is_int( $field['id'] ) || is_string( $field['id'] ) ) || ! preg_match( '/^[0-9]+$/D', (string) $field['id'] ) ) {
				continue;
			}
			$field_id = absint( $field['id'] );
			$type     = isset( $field['type'] ) ? sanitize_key( $field['type'] ) : 'text';
			if ( in_array( $type, array( 'html', 'content', 'divider', 'layout', 'captcha', 'pagebreak' ), true ) ) {
				continue;
			}
			$required = ! empty( $field['required'] );
			$base     = 'wpforms[fields][' . $field_id . ']';
			if ( 'file-upload' === $type ) {
				$upload = $this->upload_metadata( $field );
				$mode = 'modern' === ( $field['style'] ?? '' ) ? 'modern' : 'classic';
				$fields[] = array( 'name' => $base, 'kind' => 'file', 'value' => '', 'values' => array(), 'required' => $required, 'upload' => $upload, 'upload_mode' => $mode );
				continue;
			}
			if ( 'name' === $type ) {
				$format = isset( $field['format'] ) ? sanitize_key( $field['format'] ) : 'first-last';
				if ( 'simple' === $format ) {
					$fields[] = $this->transaction_field( $base, 'text', 'Alex Morgan', $required );
				} else {
					$fields[] = $this->transaction_field( $base . '[first]', 'text', 'Alex', $required );
					if ( 'first-middle-last' === $format ) {
						$fields[] = $this->transaction_field( $base . '[middle]', 'text', 'T', false );
					}
					$fields[] = $this->transaction_field( $base . '[last]', 'text', 'Morgan', $required );
				}
				continue;
			}
			if ( 'address' === $type ) {
				$fields[] = $this->transaction_field( $base . '[address1]', 'text', '100 Test Street', $required );
				$fields[] = $this->transaction_field( $base . '[city]', 'text', 'Toronto', $required );
				$fields[] = $this->transaction_field( $base . '[state]', 'text', 'ON', $required );
				$fields[] = $this->transaction_field( $base . '[postal]', 'text', 'M5V 2T6', $required );
				$fields[] = $this->transaction_field( $base . '[country]', 'select', 'Canada', false );
				continue;
			}
			if ( 'date-time' === $type ) {
				$format = isset( $field['format'] ) ? sanitize_key( $field['format'] ) : 'date-time';
				if ( 'time' !== $format ) {
					$fields[] = $this->transaction_field( $base . '[date]', 'date', wp_date( 'm/d/Y', time() + DAY_IN_SECONDS ), $required );
				}
				if ( 'date' !== $format ) {
					$fields[] = $this->transaction_field( $base . '[time]', 'time', '10:00 AM', $required );
				}
				continue;
			}
			if ( in_array( $type, array( 'checkbox', 'radio', 'select', 'gdpr-checkbox' ), true ) ) {
				$choice = $this->first_transaction_choice( $field );
				$kind   = 'gdpr-checkbox' === $type || 'checkbox' === $type ? 'checkbox' : $type;
				$name   = 'checkbox' === $kind ? $base . '[]' : $base;
				$fields[] = array(
					'name'     => $name,
					'kind'     => $kind,
					'value'    => $choice,
					'values'   => array( $choice ),
					'required' => $required,
				);
				continue;
			}
			$kind  = $this->transaction_field_kind( $type );
			$value = $this->transaction_sample_value( $type, $inbox_address, $field );
			$prepared = $this->transaction_field( $base, $kind, $value, $required );
			$mask = isset( $field['input_mask'] ) && is_string( $field['input_mask'] ) ? trim( $field['input_mask'] ) : '';
			if ( '' !== $mask && strlen( $mask ) <= 240 ) {
				$prepared['input_mask'] = $mask;
			}
			$fields[] = $prepared;
		}

		if ( ! $fields ) {
			return new WP_Error( 'wpforms_transaction_no_fields', __( 'WPForms did not expose any supported fields for a controlled transaction.', 'site-assurance' ) );
		}

		$settings     = isset( $data['settings'] ) && is_array( $data['settings'] ) ? $data['settings'] : array();
		$confirmation = $this->transaction_confirmation( $settings );
		$workflow     = $this->transaction_workflow( $data );
		$provider_actions = isset( $compatible['suppressed_actions'] ) && is_array( $compatible['suppressed_actions'] ) ? $compatible['suppressed_actions'] : array();
		return array(
			'provider'                  => 'wpforms',
			'form_url'                  => $form_url,
			'form_id'                   => (string) $form_id,
			'wpforms_version'           => defined( 'WPFORMS_VERSION' ) ? sanitize_text_field( WPFORMS_VERSION ) : '',
			'form_selector'             => '#wpforms-form-' . $form_id,
			'submit_selector'           => '#wpforms-submit-' . $form_id,
			'ajax_enabled'              => ! empty( $settings['ajax_submit'] ),
			'ajax_url'                  => esc_url_raw( admin_url( 'admin-ajax.php' ) ),
			'render_proof_supported'    => true,
			'entry_storage_expected'    => self::entry_storage_enabled( $settings ),
			'confirmation_type'         => $confirmation['type'],
			'confirmation_url'          => $confirmation['url'],
			'fields'                     => $fields,
			'workflow'                   => $workflow,
			'compatibility'              => array(
				'multi_page'                       => ! empty( $workflow['multi_step'] ),
				'captcha_bypass'                    => true,
				'antispam_token'                    => true,
				'external_integrations_suppressed' => true,
				'action_suppression_supported'     => true,
				'action_suppression_required'      => ! empty( $provider_actions ),
				'configured_action_types'          => wp_list_pluck( $provider_actions, 'id' ),
				'suppressed_action_count'          => count( $provider_actions ),
				'suppressed_action_types'          => wp_list_pluck( $provider_actions, 'id' ),
				'suppressed_actions'               => $provider_actions,
				'unsafe_actions_detected'          => false,
				'unsafe_action_types'              => array(),
			),
			'antispam'                  => $this->manager->get_transaction_antispam_profile( 'wpforms', $form_id, $data ),
		);
	}

	/** Match the entry setting used by WPForms when processing this form. */
	public static function entry_storage_enabled( $settings ) {
		$plugin_file = defined( 'WPFORMS_PLUGIN_FILE' ) ? plugin_basename( WPFORMS_PLUGIN_FILE ) : '';
		return false === strpos( $plugin_file, 'wpforms-lite/' )
			&& empty( $settings['disable_entries'] ) && empty( $settings['disable_entry_storage'] );
	}

	/** Determine whether a WPForms form can be tested without risky side effects. */
	private function transaction_compatibility( $data, $placements = array() ) {
		if ( ! is_array( $data ) || empty( $data['fields'] ) || ! is_array( $data['fields'] ) ) {
			return array( 'supported' => false, 'reason' => __( 'WPForms has no saved fields for transaction testing.', 'site-assurance' ) );
		}
		$has_public_placement = false;
		$has_template         = false;
		foreach ( (array) $placements as $placement ) {
			if ( ! empty( $placement['is_template'] ) ) {
				$has_template = true;
			} elseif ( ! empty( $placement['url'] ) ) {
				$has_public_placement = true;
			}
		}
		if ( ! $has_public_placement && ! $has_template ) {
			return array( 'supported' => false, 'reason' => __( 'A public WPForms placement is required for browser transaction testing.', 'site-assurance' ) );
		}
		$settings         = isset( $data['settings'] ) && is_array( $data['settings'] ) ? $data['settings'] : array();
		$notifications = isset( $settings['notifications'] ) && is_array( $settings['notifications'] ) ? $settings['notifications'] : array();
		$provider_actions = $this->configured_provider_actions( $data );
		if ( ! $this->has_enabled_notifications( $notifications, $settings ) ) {
			if ( $provider_actions ) {
				return array(
					'supported'          => false,
					'reason'             => sprintf(
						/* translators: %s: provider/action names such as Brevo or Mailchimp. */
						__( 'This form uses %s but has no enabled WPForms email notification. It can be monitored for visibility and real activity, but controlled transaction testing is unavailable.', 'site-assurance' ),
						$this->action_label_list( wp_list_pluck( $provider_actions, 'label' ) )
					),
					'suppressed_actions' => $provider_actions,
				);
			}
			return array( 'supported' => false, 'reason' => __( 'An enabled WPForms email notification is required for independent transaction verification. This form can still be monitored for visibility and real activity.', 'site-assurance' ) );
		}
		$unsafe_types = array( 'payment-checkbox', 'payment-multiple', 'payment-select', 'payment-single', 'payment-total', 'stripe-credit-card', 'authorize_net', 'signature', 'repeater', 'richtext', 'entry-preview' );
		foreach ( $data['fields'] as $field ) {
			$type = is_array( $field ) && isset( $field['type'] ) ? sanitize_key( $field['type'] ) : '';
			if ( in_array( $type, $unsafe_types, true ) || 0 === strpos( $type, 'payment-' ) ) {
				return array( 'supported' => false, 'reason' => sprintf( /* translators: %s: unsupported field type. */ __( 'Automated transaction testing is disabled because this form contains the %s field.', 'site-assurance' ), $type ?: __( 'unsupported', 'site-assurance' ) ) );
			}
		}
		$workflow = $this->transaction_workflow( $data );
		if ( ! empty( $workflow['multi_step'] ) && absint( $workflow['page_count'] ) > 12 ) {
			return array( 'supported' => false, 'reason' => __( 'WPForms controlled transactions currently support up to 12 pages.', 'site-assurance' ) );
		}
		if ( $this->has_advanced_workflow( $data, $settings ) ) {
			return array( 'supported' => false, 'reason' => __( 'This WPForms form uses an advanced workflow that is not yet eligible for automated transaction testing.', 'site-assurance' ) );
		}
		return array(
			'supported'          => true,
			'reason'             => '',
			'suppressed_actions' => $provider_actions,
		);
	}

	/** Identify live add-on workflows from their own configuration. */
	private function has_advanced_workflow( $data, $settings ) {
		$enabled = static function ( $value ) {
			return in_array( $value, array( true, 1, '1', 'true', 'on', 'yes' ), true );
		};
		$template = $data['meta']['template'] ?? '';
		$workflows = array(
			'form-abandonment' => $enabled( $settings['form_abandonment'] ?? false ),
			'save-resume'      => $enabled( $settings['save_resume_enable'] ?? false ),
			'lead-forms'       => $enabled( $data['lead_forms']['enable'] ?? $settings['lead_forms_enable'] ?? false ),
			'user-registration' => in_array( $template, array( 'user_registration', 'user_login', 'user_reset' ), true )
				|| $this->has_action_workflow_settings( $settings, array( 'registration', 'user_registration' ), $enabled ),
			'post-submissions' => 'post_submission' === $template
				|| $this->has_action_workflow_settings( $settings, array( 'post_submissions' ), $enabled ),
		);
		foreach ( array_keys( array_filter( $workflows ) ) as $slug ) {
			if ( function_exists( 'wpforms_is_addon_initialized' ) ) {
				if ( wpforms_is_addon_initialized( $slug ) ) {
					return true;
				}
				continue;
			}
			// Older WPForms versions lack the runtime add-on helper.
			$file = "wpforms-{$slug}/wpforms-{$slug}.php";
			if ( in_array( $file, (array) get_option( 'active_plugins', array() ), true )
				|| ( is_multisite() && isset( get_site_option( 'active_sitewide_plugins', array() )[ $file ] ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** Account and post creation add-ons also have legacy settings without a toggle. */
	private function has_action_workflow_settings( $settings, $prefixes, $enabled ) {
		foreach ( $prefixes as $prefix ) {
			$config = $settings[ $prefix ] ?? null;
			$toggle = $settings[ $prefix . '_enable' ] ?? $settings[ $prefix . '_enabled' ] ?? ( is_array( $config ) ? ( $config['enable'] ?? $config['enabled'] ?? null ) : $config );
			if ( null !== $toggle ) {
				if ( $enabled( $toggle ) ) {
					return true;
				}
				continue;
			}
			if ( ! empty( $config ) ) {
				return true;
			}
			foreach ( $settings as $name => $value ) {
				if ( 0 === strpos( (string) $name, $prefix . '_' ) && ! empty( $value ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Return privacy-safe descriptors for configured WPForms provider connections. */
	public function configured_provider_actions( $data ) {
		$providers = isset( $data['providers'] ) && is_array( $data['providers'] ) ? $data['providers'] : array();
		$registered = function_exists( 'wpforms_get_providers_available' ) ? (array) wpforms_get_providers_available() : array();
		$actions = array();
		foreach ( $providers as $slug => $connections ) {
			$slug = sanitize_key( (string) $slug );
			if ( ! $slug || ! $this->has_provider_connection( $connections ) ) {
				continue;
			}
			$label = isset( $registered[ $slug ] ) && is_scalar( $registered[ $slug ] ) ? sanitize_text_field( (string) $registered[ $slug ] ) : $this->provider_label( $slug );
			$actions[] = array(
				'id'       => $slug,
				'label'    => wp_html_excerpt( $label ? $label : __( 'Email opt-in', 'site-assurance' ), 100, '…' ),
				'category' => $this->provider_category( $slug ),
			);
			if ( count( $actions ) >= 50 ) {
				break;
			}
		}
		return $actions;
	}

	/** Ignore WPForms' internal lock marker when deciding whether a connection exists. */
	private function has_provider_connection( $connections ) {
		if ( is_object( $connections ) ) {
			$connections = get_object_vars( $connections );
		}
		if ( ! is_array( $connections ) ) {
			return ! empty( $connections );
		}
		foreach ( $connections as $key => $connection ) {
			if ( '__lock__' === (string) $key ) {
				continue;
			}
			if ( is_array( $connection ) || is_object( $connection ) ) {
				if ( ! empty( (array) $connection ) ) {
					return true;
				}
			} elseif ( '' !== trim( (string) $connection ) && '0' !== (string) $connection ) {
				return true;
			}
		}
		return false;
	}

	/** Resolve well-known WPForms provider names without leaking connection data. */
	private function provider_label( $slug ) {
		$labels = array(
			'active-campaign' => 'ActiveCampaign',
			'activecampaign'  => 'ActiveCampaign',
			'aweber'          => 'AWeber',
			'brevo'           => 'Brevo',
			'campaign-monitor'=> 'Campaign Monitor',
			'constant-contact'=> 'Constant Contact',
			'convertkit'      => 'Kit',
			'drip'            => 'Drip',
			'getresponse'     => 'GetResponse',
			'hubspot'         => 'HubSpot',
			'mailchimp'       => 'Mailchimp',
			'mailchimp-v3'    => 'Mailchimp',
			'mailerlite'      => 'MailerLite',
			'mailpoet'        => 'MailPoet',
			'sendinblue'      => 'Brevo',
		);
		if ( isset( $labels[ $slug ] ) ) {
			return $labels[ $slug ];
		}
		$humanized = trim( ucwords( str_replace( array( '-', '_' ), ' ', $slug ) ) );
		return $humanized ? $humanized : __( 'Email opt-in', 'site-assurance' );
	}

	/** Classify opt-in providers separately from other external delivery actions. */
	private function provider_category( $slug ) {
		$email_optin = array( 'active-campaign', 'activecampaign', 'aweber', 'brevo', 'campaign-monitor', 'constant-contact', 'convertkit', 'drip', 'getresponse', 'hubspot', 'mailchimp', 'mailchimp-v3', 'mailerlite', 'mailpoet', 'sendinblue' );
		return in_array( sanitize_key( $slug ), $email_optin, true ) ? 'email_optin' : 'external';
	}

	/** Format provider labels for an opt-in-only eligibility explanation. */
	private function action_label_list( $labels ) {
		$labels = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', (array) $labels ) ) ) );
		if ( ! $labels ) {
			return __( 'email opt-in', 'site-assurance' );
		}
		if ( 1 === count( $labels ) ) {
			return $labels[0];
		}
		$last = array_pop( $labels );
		return implode( ', ', $labels ) . ' ' . __( 'and', 'site-assurance' ) . ' ' . $last;
	}


	/** Describe the native WPForms Page Break workflow for the cloud browser. */
	private function transaction_workflow( $data ) {
		$page_breaks = 0;
		foreach ( (array) ( isset( $data['fields'] ) ? $data['fields'] : array() ) as $field ) {
			$type = is_array( $field ) && isset( $field['type'] ) ? sanitize_key( $field['type'] ) : '';
			if ( 'pagebreak' === $type ) {
				$page_breaks++;
			}
		}
		$page_count = max( 1, $page_breaks + 1 );
		return array(
			'multi_step'     => $page_count > 1,
			'mode'           => $page_count > 1 ? 'same_page' : 'single_page',
			'source'         => 'native',
			'implementation' => $page_count > 1 ? 'wpforms_page_break_fields' : 'wpforms_standard',
			'page_count'     => $page_count,
		);
	}

	/** Build one normalized browser field instruction. */
	private function transaction_field( $name, $kind, $value, $required ) {
		return array( 'name' => (string) $name, 'kind' => (string) $kind, 'value' => (string) $value, 'values' => array(), 'required' => (bool) $required );
	}

	/** Return privacy-safe WPForms upload restrictions for fixture selection. */
	private function upload_metadata( $field ) {
		$raw = isset( $field['extensions'] ) ? $field['extensions'] : ( isset( $field['allowed_extensions'] ) ? $field['allowed_extensions'] : '' );
		$extensions = preg_split( '/[\s,|]+/', strtolower( is_array( $raw ) ? implode( ',', $raw ) : (string) $raw ) );
		$extensions = array_values( array_slice( array_unique( array_filter( array_map( 'sanitize_key', (array) $extensions ) ) ), 0, 30 ) );
		$max_mb = isset( $field['max_size'] ) && is_numeric( $field['max_size'] ) ? (float) $field['max_size'] : 0;
		$max_files = isset( $field['max_file_number'] ) ? absint( $field['max_file_number'] ) : 1;
		return array(
			'allowed_extensions' => $extensions,
			'allowed_mime_types' => array(),
			'multiple'           => $max_files > 1,
			'min_files'          => ! empty( $field['required'] ) ? 1 : 0,
			'max_files'          => max( 1, min( 3, $max_files ) ),
			'max_size_bytes'     => $max_mb > 0 ? absint( $max_mb * MB_IN_BYTES ) : null,
		);
	}

	/** Return a safe browser field kind for a WPForms field type. */
	private function transaction_field_kind( $type ) {
		$map = array( 'textarea' => 'textarea', 'email' => 'email', 'phone' => 'tel', 'number' => 'number', 'url' => 'url', 'hidden' => 'hidden' );
		return isset( $map[ $type ] ) ? $map[ $type ] : 'text';
	}

	/** Return a synthetic value that satisfies common WPForms validation. */
	private function transaction_sample_value( $type, $inbox_address, $field = array() ) {
		if ( 'email' === $type ) {
			return sanitize_email( $inbox_address );
		}
		if ( 'phone' === $type ) {
			// Smart Phone detects a country from the browser location. An explicit
			// country code keeps this synthetic number valid on overseas runners.
			if ( isset( $field['format'] ) && 'smart' === $field['format'] ) {
				return '+14165550142';
			}
			return '416-555-0142';
		}
		if ( 'number' === $type ) {
			return '1';
		}
		if ( 'url' === $type ) {
			return home_url( '/' );
		}
		if ( 'hidden' === $type && isset( $field['default_value'] ) ) {
			return (string) $field['default_value'];
		}
		return __( 'Authorized SiteAssure transaction test.', 'site-assurance' );
	}

	/** Return the first configured choice value for choice fields. */
	private function first_transaction_choice( $field ) {
		$value = $this->first_usable_choice_value( isset( $field['choices'] ) ? $field['choices'] : array() );
		return '' !== $value ? $value : '1';
	}

	/** Return the first enabled, non-placeholder WPForms choice. */
	private function first_usable_choice_value( $choices ) {
		foreach ( (array) $choices as $key => $choice ) {
			if ( is_array( $choice ) ) {
				if ( ! empty( $choice['placeholder'] ) || ! empty( $choice['is_placeholder'] ) || ! empty( $choice['disabled'] ) || ! empty( $choice['is_disabled'] ) ) {
					continue;
				}
				if ( isset( $choice['status'] ) && in_array( strtolower( (string) $choice['status'] ), array( 'disabled', 'placeholder' ), true ) ) {
					continue;
				}
				$value = array_key_exists( 'value', $choice ) ? (string) $choice['value'] : ( isset( $choice['label'] ) ? (string) $choice['label'] : '' );
			} elseif ( is_scalar( $choice ) ) {
				$value = (string) $choice;
			} else {
				$value = (string) $key;
			}
			$value = trim( $value );
			if ( '' !== $value ) {
				return $value;
			}
		}
		return '';
	}

	/** Normalize the default WPForms confirmation for browser evidence. */
	private function transaction_confirmation( $settings ) {
		$result = array( 'type' => 'unknown', 'url' => null, 'message' => '' );
		$confirmations = isset( $settings['confirmations'] ) && is_array( $settings['confirmations'] ) ? $settings['confirmations'] : array();
		foreach ( $confirmations as $confirmation ) {
			if ( ! is_array( $confirmation ) ) {
				continue;
			}
			$type = sanitize_key( isset( $confirmation['type'] ) ? $confirmation['type'] : 'message' );
			$result['type'] = in_array( $type, array( 'message', 'page', 'redirect' ), true ) ? $type : 'message';
			if ( 'page' === $result['type'] && ! empty( $confirmation['page'] ) ) {
				$result['url'] = get_permalink( absint( $confirmation['page'] ) ) ?: null;
			} elseif ( 'redirect' === $result['type'] && ! empty( $confirmation['redirect'] ) ) {
				$result['url'] = esc_url_raw( $confirmation['redirect'] );
			}
			if ( ! empty( $confirmation['message'] ) ) {
				$result['message'] = wp_html_excerpt( sanitize_text_field( wp_strip_all_tags( $confirmation['message'] ) ), 500, '…' );
			}
			break;
		}
		return $result;
	}

	/**
	 * Run safe WPForms assurance.
	 *
	 * WPForms local assurance remains side-effect-free. Connected cloud transaction
	 * tests use a separate signed browser path and are not run by this local scan.
	 *
	 * @param string $source Scan source.
	 * @param bool   $force Force a fresh check.
	 * @return void
	 */
	public function run_assurance( $source = 'scan', $force = false ) {
		foreach ( $this->get_forms() as $form ) {
			if ( empty( $form['tracked'] ) ) {
				continue;
			}
			$now          = SiteAssure_Utils::now_mysql();
			$presence     = $this->run_presence_check( $form );
			$notification = $this->run_notification_handoff_check( $form );
			$challenge    = $this->manager->inspect_form_challenge_frontend( $form, isset( $presence['body'] ) ? $presence['body'] : '' );
			$runtime      = $this->manager->get_form_runtime( $form['key'] );
			$runtime['last_validation_check_at']   = $now;
			$runtime['validation_status']          = 'unknown';
			$runtime['validation_message']         = __( 'WPForms does not expose a supported validation-only API. Saved configuration, notification handoff, frontend presence, and real submissions are still checked.', 'site-assurance' );
			$runtime['last_notification_check_at'] = $now;
			$runtime['notification_status']        = $notification['status'];
			$runtime['notification_message']       = $notification['message'];
			$runtime['notification_count']         = isset( $notification['count'] ) ? absint( $notification['count'] ) : 0;
			$runtime = $this->manager->merge_presence_result( $form['key'], $runtime, $presence, $now );
			$runtime['last_challenge_check_at']    = $now;
			$runtime['challenge_status']           = isset( $form['challenge']['status'] ) ? sanitize_key( $form['challenge']['status'] ) : 'unknown';
			$runtime['challenge_message']          = isset( $form['challenge']['message'] ) ? sanitize_text_field( $form['challenge']['message'] ) : __( 'Challenge protection configuration could not be determined.', 'site-assurance' );
			$runtime['challenge_frontend_status']  = $challenge['status'];
			$runtime['challenge_frontend_message'] = $challenge['message'];
			$this->save_runtime( $form['id'], $runtime );
		}
		$this->forms_cache = null;
	}

	/**
	 * Ask WPForms' notification processor to build enabled notifications and
	 * intercept each wp_mail call before delivery.
	 *
	 * WPForms has no public notification-only API, so this compatibility path is
	 * intentionally guarded by runtime class, method, visibility, and error checks.
	 *
	 * @param array $form Normalized form record.
	 * @return array
	 */
	private function run_notification_handoff_check( $form ) {
		$post = get_post( absint( $form['id'] ) );
		if ( ! $post || 'wpforms' !== $post->post_type ) {
			return array( 'status' => 'critical', 'message' => __( 'WPForms could not load this form for notification handoff testing.', 'site-assurance' ), 'count' => 0 );
		}

		$form_data = $this->decode_form_data( $post );
		$settings  = isset( $form_data['settings'] ) && is_array( $form_data['settings'] ) ? $form_data['settings'] : array();
		$notices   = isset( $settings['notifications'] ) && is_array( $settings['notifications'] ) ? $settings['notifications'] : array();
		if ( ! $this->has_enabled_notifications( $notices, $settings ) ) {
			return array( 'status' => 'warning', 'message' => __( 'WPForms has no enabled notification to hand to WordPress mail processing.', 'site-assurance' ), 'count' => 0 );
		}

		$process = $this->get_wpforms_process();
		if ( ! is_object( $process ) || ! method_exists( $process, 'entry_email' ) ) {
			return array( 'status' => 'unknown', 'message' => __( 'Notification handoff testing is not available for this WPForms version. Configuration and real submissions are still monitored.', 'site-assurance' ), 'count' => 0 );
		}

		try {
			$method = new ReflectionMethod( $process, 'entry_email' );
			$parameters = $method->getParameters();
			$accepts_entry_id = isset( $parameters[3] ) && 'entry_id' === $parameters[3]->getName();
			if ( ! $method->isPublic() || count( $parameters ) < 3 || $method->getNumberOfRequiredParameters() > ( $accepts_entry_id ? 4 : 3 ) ) {
				return array( 'status' => 'unknown', 'message' => __( 'Notification handoff testing is not compatible with this WPForms processor version. Configuration and real submissions are still monitored.', 'site-assurance' ), 'count' => 0 );
			}
		} catch ( ReflectionException $exception ) {
			return array( 'status' => 'unknown', 'message' => __( 'WPForms notification compatibility could not be verified safely.', 'site-assurance' ), 'count' => 0 );
		}

		$form_data['id'] = absint( $form['id'] );
		if ( ! isset( $form_data['settings'] ) || ! is_array( $form_data['settings'] ) ) {
			$form_data['settings'] = array();
		}
		if ( ! isset( $form_data['settings']['notification_enable'] ) ) {
			$form_data['settings']['notification_enable'] = '1';
		}
		list( $fields, $entry ) = $this->build_notification_test_data( $form_data );
		$property_state = $this->set_process_test_state( $process, $fields, $form_data );
		$result = array( 'status' => 'unknown', 'message' => __( 'WPForms notification handoff could not be verified.', 'site-assurance' ), 'count' => 0 );

		if ( ! $this->manager->begin_notification_handoff_test( $this->get_id(), $form['id'] ) ) {
			$this->restore_process_test_state( $process, $property_state );
			return array( 'status' => 'unknown', 'message' => __( 'Another notification handoff check was already running.', 'site-assurance' ), 'count' => 0 );
		}

		add_filter( 'wpforms_tasks_entry_emails_trigger_send_same_process', '__return_true', PHP_INT_MAX );
		try {
			$args = array( $fields, $entry, $form_data );
			if ( $accepts_entry_id ) {
				$args[] = 0;
			}
			$method->invokeArgs( $process, $args );
			$intercept       = $this->manager->end_notification_handoff_test();
			$result['count'] = $intercept['count'];
			if ( $intercept['count'] > 0 && 0 === $intercept['invalid'] ) {
				$result['status']  = 'pass';
				$result['message'] = sprintf(
					/* translators: %d: number of prepared notifications. */
					_n( 'WPForms prepared %d notification and handed it to WordPress mail processing. The test message was intercepted before delivery.', 'WPForms prepared %d notifications and handed them to WordPress mail processing. The test messages were intercepted before delivery.', $intercept['count'], 'site-assurance' ),
					$intercept['count']
				);
			} elseif ( $intercept['count'] > 0 ) {
				$result['status']  = 'warning';
				$result['message'] = __( 'WPForms attempted a notification handoff, but an intercepted message was missing a recipient, subject, or body.', 'site-assurance' );
			} else {
				$result['status']  = 'warning';
				$result['message'] = __( 'WPForms did not hand an enabled notification to WordPress mail processing. Conditional notification rules may not match the test values.', 'site-assurance' );
			}
		} catch ( Throwable $exception ) {
			$this->manager->end_notification_handoff_test();
			$result['status']  = 'unknown';
			$result['message'] = sprintf( /* translators: %s: error message. */ __( 'Notification handoff testing is not compatible with this WPForms version: %s', 'site-assurance' ), sanitize_text_field( $exception->getMessage() ) );
		} finally {
			remove_filter( 'wpforms_tasks_entry_emails_trigger_send_same_process', '__return_true', PHP_INT_MAX );
			$this->restore_process_test_state( $process, $property_state );
		}

		return $result;
	}

	/** @return object|null */
	private function get_wpforms_process() {
		if ( ! function_exists( 'wpforms' ) ) {
			return null;
		}
		$app = wpforms();
		if ( is_object( $app ) && method_exists( $app, 'get' ) ) {
			try {
				$process = $app->get( 'process' );
				if ( is_object( $process ) ) {
					return $process;
				}
			} catch ( Throwable $exception ) {
				// Fall through to the legacy public property below.
			}
		}
		if ( is_object( $app ) ) {
			try {
				$process = $app->process;
				return is_object( $process ) ? $process : null;
			} catch ( Throwable $exception ) {
				return null;
			}
		}
		return null;
	}

	/**
	 * Build the privacy-safe field and raw-entry structures expected by WPForms'
	 * notification renderer.
	 *
	 * @param array $form_data Form configuration.
	 * @return array
	 */
	private function build_notification_test_data( $form_data ) {
		$processed = array();
		$raw       = array();
		foreach ( (array) ( isset( $form_data['fields'] ) ? $form_data['fields'] : array() ) as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$id   = isset( $field['id'] ) ? absint( $field['id'] ) : 0;
			$type = isset( $field['type'] ) ? sanitize_key( $field['type'] ) : 'text';
			if ( ! $id || in_array( $type, array( 'html', 'content', 'divider', 'pagebreak', 'layout' ), true ) ) {
				continue;
			}
			$value = $this->sample_wpforms_value( $field );
			$raw[ $id ] = $value;
			$display = is_array( $value ) ? implode( ', ', array_filter( array_map( 'strval', $value ) ) ) : (string) $value;
			$processed[ $id ] = array(
				'name'      => isset( $field['label'] ) ? sanitize_text_field( $field['label'] ) : sprintf( /* translators: %d: field ID. */ __( 'Field %d', 'site-assurance' ), $id ),
				'value'     => $display,
				'value_raw' => $value,
				'id'        => $id,
				'type'      => $type,
			);
		}

		$entry = array(
			'id'      => isset( $form_data['id'] ) ? absint( $form_data['id'] ) : 0,
			'fields'  => $raw,
			'wpforms' => array(
				'id'     => isset( $form_data['id'] ) ? absint( $form_data['id'] ) : 0,
				'fields' => $raw,
			),
		);
		return array( $processed, $entry );
	}

	/** @param array $field WPForms field configuration. @return mixed */
	private function sample_wpforms_value( $field ) {
		$type = isset( $field['type'] ) ? sanitize_key( $field['type'] ) : 'text';
		if ( 'file-upload' === $type ) {
			return array();
		}
		if ( 'email' === $type ) {
			return 'siteassure@example.com';
		}
		if ( 'name' === $type ) {
			return array( 'first' => 'Alex', 'last' => 'Morgan' );
		}
		if ( 'address' === $type ) {
			return array( 'address1' => '100 Test Street', 'city' => 'Toronto', 'state' => 'ON', 'postal' => 'M5V 2T6', 'country' => 'Canada' );
		}
		if ( in_array( $type, array( 'checkbox', 'radio', 'select', 'payment-checkbox', 'payment-multiple', 'payment-select' ), true ) ) {
			$value = $this->first_usable_choice_value( isset( $field['choices'] ) ? $field['choices'] : array() );
			return '' !== $value ? $value : '1';
		}
		if ( in_array( $type, array( 'number', 'rating', 'payment-single', 'payment-total' ), true ) ) {
			return '1';
		}
		if ( 'phone' === $type ) {
			return '416-555-0142';
		}
		if ( 'url' === $type ) {
			return home_url( '/' );
		}
		if ( in_array( $type, array( 'date-time', 'date' ), true ) ) {
			return wp_date( 'm/d/Y' );
		}
		if ( 'time' === $type ) {
			return '10:00 AM';
		}
		if ( 'hidden' === $type && isset( $field['default_value'] ) ) {
			return (string) $field['default_value'];
		}
		return __( 'Authorized SiteAssure notification handoff check.', 'site-assurance' );
	}

	/**
	 * Temporarily provide processor properties used by WPForms smart tags.
	 *
	 * @param object $process Processor object.
	 * @param array  $fields Processed fields.
	 * @param array  $form_data Form data.
	 * @return array
	 */
	private function set_process_test_state( $process, $fields, $form_data ) {
		$state = array();
		try {
			$reflection = new ReflectionObject( $process );
			foreach ( array( 'fields' => $fields, 'entry_id' => 0, 'form_data' => $form_data ) as $name => $value ) {
				if ( ! $reflection->hasProperty( $name ) ) {
					continue;
				}
				$property = $reflection->getProperty( $name );
				$property->setAccessible( true );
				$state[ $name ] = array( 'property' => $property, 'value' => $property->getValue( $process ) );
				$property->setValue( $process, $value );
			}
		} catch ( Throwable $exception ) {
			return $state;
		}
		return $state;
	}

	/** @param object $process Processor object. @param array $state Saved properties. @return void */
	private function restore_process_test_state( $process, $state ) {
		foreach ( (array) $state as $saved ) {
			if ( isset( $saved['property'] ) && $saved['property'] instanceof ReflectionProperty ) {
				try {
					$saved['property']->setValue( $process, $saved['value'] );
				} catch ( Throwable $exception ) {
					// A compatibility failure here must not interrupt the assurance scan.
				}
			}
		}
	}

	/**
	 * Decode saved WPForms JSON data.
	 *
	 * @param WP_Post $post Form post.
	 * @return array
	 */
	private function decode_form_data( $post ) {
		$content = isset( $post->post_content ) ? (string) $post->post_content : '';
		if ( function_exists( 'wpforms_decode' ) ) {
			$data = wpforms_decode( $content );
			if ( is_array( $data ) ) {
				return $data;
			}
		}
		$data = json_decode( $content, true );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Audit saved fields and notification settings.
	 *
	 * @param WP_Post $post Form post.
	 * @param array   $data Form data.
	 * @return array
	 */
	private function audit_form( $post, $data ) {
		$issues        = array();
		$fields        = isset( $data['fields'] ) && is_array( $data['fields'] ) ? $data['fields'] : array();
		$settings      = isset( $data['settings'] ) && is_array( $data['settings'] ) ? $data['settings'] : array();
		$notifications = isset( $settings['notifications'] ) && is_array( $settings['notifications'] ) ? $settings['notifications'] : array();
		$mail_enabled  = $this->has_enabled_notifications( $notifications, $settings );
		$recipients    = array();

		if ( 'publish' !== $post->post_status ) {
			$issues[] = $this->issue( 'warning', __( 'Form is not published', 'site-assurance' ), __( 'The WPForms form exists but is not currently published.', 'site-assurance' ) );
		}
		if ( ! $fields ) {
			$issues[] = $this->issue( 'critical', __( 'Form has no fields', 'site-assurance' ), __( 'WPForms does not contain any saved fields for this form.', 'site-assurance' ) );
		}
		if ( ! $mail_enabled ) {
			$issues[] = $this->issue( 'warning', __( 'Notifications are disabled', 'site-assurance' ), __( 'No enabled WPForms email notification was detected for this form.', 'site-assurance' ) );
		}

		foreach ( $notifications as $notification ) {
			if ( ! is_array( $notification ) || $this->notification_disabled( $notification ) ) {
				continue;
			}
			$to = isset( $notification['email'] ) ? trim( (string) $notification['email'] ) : '';
			if ( '' === $to ) {
				$issues[] = $this->issue( 'critical', __( 'Notification has no recipient', 'site-assurance' ), __( 'An enabled WPForms notification does not have a Send To Email Address.', 'site-assurance' ) );
			} else {
				$recipients[] = $to;
			}
			$subject = isset( $notification['subject'] ) ? trim( (string) $notification['subject'] ) : '';
			$message = isset( $notification['message'] ) ? trim( (string) $notification['message'] ) : '';
			$from    = isset( $notification['sender_address'] ) ? trim( (string) $notification['sender_address'] ) : '';
			if ( '' === $subject ) {
				$issues[] = $this->issue( 'warning', __( 'Notification subject is empty', 'site-assurance' ), __( 'An enabled WPForms notification does not have a subject line.', 'site-assurance' ) );
			}
			if ( '' === $message ) {
				$issues[] = $this->issue( 'warning', __( 'Notification message is empty', 'site-assurance' ), __( 'An enabled WPForms notification does not have a message body.', 'site-assurance' ) );
			}
			if ( $from && false !== strpos( $from, '{field_id=' ) ) {
				$issues[] = $this->issue( 'warning', __( 'From Email uses a submitted address', 'site-assurance' ), __( 'Using a visitor address as the From Email can cause SPF or DMARC delivery problems. Use a site-domain sender and Reply-To instead.', 'site-assurance' ) );
			}
		}

		$health = 'pass';
		foreach ( $issues as $issue ) {
			if ( 'critical' === $issue['severity'] ) {
				$health = 'critical';
				break;
			}
			if ( 'warning' === $issue['severity'] ) {
				$health = 'warning';
			}
		}

		return array(
			'health'       => $health,
			'summary'      => 'pass' === $health ? __( 'WPForms notification configuration passed the local audit.', 'site-assurance' ) : sprintf( /* translators: %d: issue or incident count. */ _n( '%d configuration issue needs review.', '%d configuration issues need review.', count( $issues ), 'site-assurance' ), count( $issues ) ),
			'issues'       => $issues,
			'mail_enabled' => $mail_enabled,
			'recipient'    => implode( ', ', array_values( array_unique( array_filter( $recipients ) ) ) ),
			'fingerprint'  => SiteAssure_Utils::fingerprint( array( $post->post_status, SiteAssure_Utils::json_encode( $fields ), SiteAssure_Utils::json_encode( $notifications ) ) ),
		);
	}

	/** @param array $notifications Notifications. @param array $settings Settings. @return bool */
	private function has_enabled_notifications( $notifications, $settings = array() ) {
		if ( isset( $settings['notification_enable'] ) && in_array( strtolower( (string) $settings['notification_enable'] ), array( '0', 'false', 'off', 'disabled' ), true ) ) {
			return false;
		}
		foreach ( (array) $notifications as $notification ) {
			if ( is_array( $notification ) && ! $this->notification_disabled( $notification ) ) {
				return true;
			}
		}
		return false;
	}

	/** @param array $notification Notification. @return bool */
	private function notification_disabled( $notification ) {
		foreach ( array( 'enable', 'enabled', 'notification_enable' ) as $key ) {
			if ( array_key_exists( $key, $notification ) && in_array( strtolower( (string) $notification[ $key ] ), array( '0', 'false', 'off', 'disabled' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/** @param int $form_id Form ID. @return array */
	private function find_wpforms_placements( $form_id ) {
		$placements = $this->find_placements(
			array( 'wpforms', 'wpforms/form-selector' ),
			function ( $content ) use ( $form_id ) {
				$id = preg_quote( (string) absint( $form_id ), '/' );
				return (bool) preg_match( '/\[wpforms[^\]]*\bid=["\']?' . $id . '(?:["\'\s\]]|$)/i', $content )
					|| (bool) preg_match( '/["\'](?:formId|form_id|wpforms_id)["\']\s*:\s*["\']?' . $id . '(?:["\',}\s]|$)/i', $content );
			}
		);
		return $this->manager->merge_rendered_form_placements( 'wpforms', $form_id, $placements );
	}

	/** @param array $form Form record. @return array */
	public function run_presence_check( $form ) {
		$url = '';
		$template_fallback = false;
		foreach ( (array) $form['placements'] as $placement ) {
			if ( empty( $placement['is_template'] ) && ! empty( $placement['url'] ) ) {
				$url = $placement['url'];
				break;
			}
			if ( ! empty( $placement['is_template'] ) ) {
				$template_fallback = true;
			}
		}
		if ( ! $url && $template_fallback ) {
			$url = home_url( '/' );
		}
		if ( ! $url ) {
			return array( 'status' => 'unknown', 'message' => __( 'A reliable public placement was not detected, so frontend presence could not be checked automatically.', 'site-assurance' ), 'url' => '' );
		}
		$response = $this->fetch_presence_response( $url );
		if ( is_wp_error( $response ) ) {
			return $this->manager->presence_request_failure( $url, $response );
		}
		$code = absint( wp_remote_retrieve_response_code( $response ) );
		$body = (string) wp_remote_retrieve_body( $response );
		if ( $code < 200 || $code >= 300 ) {
			$form_key       = ! empty( $form['key'] ) ? $form['key'] : $this->form_key( isset( $form['id'] ) ? $form['id'] : 0 );
			$cloud_authority = $this->manager->cloud_authoritative_presence_result( $form_key, $url, $code );
			if ( $cloud_authority ) {
				return $cloud_authority;
			}
			return $this->manager->presence_request_failure( $url, sprintf( /* translators: %d: HTTP response status code. */ __( 'The detected form page returned HTTP %d.', 'site-assurance' ), $code ), $code );
		}
		$id = preg_quote( (string) absint( $form['id'] ), '/' );
		if ( preg_match( '/\[wpforms[^\]]*\bid=["\']?' . $id . '/i', $body ) ) {
			return array( 'status' => 'critical', 'message' => __( 'The WPForms shortcode is visible as raw text instead of a rendered form.', 'site-assurance' ), 'url' => $url, 'body' => $body );
		}
		if ( preg_match( '/<form\b[^>]*(?:id=["\']wpforms-form-' . $id . '["\']|data-formid=["\']' . $id . '["\'])/i', $body ) ) {
			return array( 'status' => 'pass', 'message' => __( 'The expected WPForms form is present in the live page response.', 'site-assurance' ), 'url' => $url, 'body' => $body );
		}
		return $template_fallback
			? array( 'status' => 'warning', 'message' => __( 'A template placement was detected, but the form was not present in the homepage response. Dynamic or conditional templates may require browser testing.', 'site-assurance' ), 'url' => $url, 'body' => $body )
			: array( 'status' => 'critical', 'message' => __( 'The detected page loaded, but the expected WPForms form was not found in its response.', 'site-assurance' ), 'url' => $url, 'body' => $body );
	}
}
