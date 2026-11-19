<?php
/**
 * Gravity Forms assurance adapter.
 *
 * @package SiteAssure
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SiteAssure_Form_Adapter_Gravity_Forms extends SiteAssure_Form_Adapter_Abstract {

	/** @return string */
	public function get_id() {
		return 'gravityforms';
	}

	/** @return string */
	public function get_name() {
		return 'Gravity Forms';
	}

	/** @return string */
	public function get_plugin_file() {
		return 'gravityforms/gravityforms.php';
	}

	/** @return bool */
	public function is_available() {
		return class_exists( 'GFAPI' ) || class_exists( 'GFForms' );
	}

	/** @return array */
	public function get_capabilities() {
		return array(
			'inventory'            => true,
			'configuration_audit'  => true,
			'validation_check'     => true,
			'notification_handoff' => true,
			'frontend_presence'    => true,
			'passive_outcomes'     => true,
			'change_monitoring'    => true,
			'cloud_transaction'     => true,
		);
	}

	/** @return void */
	public function register() {
		add_action( 'gform_pre_submission', array( $this, 'begin_real_submission' ), 1, 1 );
		add_action( 'gform_after_submission', array( $this, 'record_successful_submission' ), 100, 2 );
		add_action( 'gform_after_email', array( $this, 'record_notification_result' ), 100, 12 );
		add_filter( 'gform_confirmation', array( $this, 'record_confirmation' ), 100, 4 );
		add_action( 'gform_after_save_form', array( $this, 'form_saved' ), 30, 2 );
	}

	/**
	 * Begin correlating WordPress mail outcomes with a real Gravity Forms request.
	 *
	 * @param array $form Form object.
	 * @return void
	 */
	public function begin_real_submission( $form ) {
		$form_id = absint( $this->array_value( $form, 'id' ) );
		if ( ! $form_id ) {
			return;
		}
		if ( $this->manager->is_cloud_gravity_forms_test_running() ) {
			$this->manager->record_gravity_forms_cloud_processing_started( $form_id );
			return;
		}
		$title = (string) $this->array_value( $form, 'title', get_the_title( $form_id ) );
		$this->manager->begin_real_form_request( $this->get_id(), $form_id, $title );
	}

	/**
	 * Schedule assurance after a Gravity Forms form changes.
	 *
	 * @param array $form Form object.
	 * @param bool  $is_new Whether the form is new.
	 * @return void
	 */
	public function form_saved( $form, $is_new = false ) {
		$this->forms_cache = null;
		$this->manager->schedule_change_triggered_assurance();
	}

	/**
	 * Record a Gravity Forms notification result, including async processing and
	 * notification services that do not use WordPress core mail hooks.
	 *
	 * @param bool  $is_success Whether Gravity Forms reported success.
	 * @param mixed $to Recipient data (ignored).
	 * @param mixed $subject Subject data (ignored).
	 * @param mixed $message Message data (ignored).
	 * @param mixed $headers Headers (ignored).
	 * @param mixed $attachments Attachments (ignored).
	 * @param mixed $message_format Message format (ignored).
	 * @param mixed $from From address (ignored).
	 * @param mixed $from_name From name (ignored).
	 * @param mixed $bcc BCC (ignored).
	 * @param mixed $reply_to Reply-to (ignored).
	 * @param array $entry Entry object.
	 * @return void
	 */
	public function record_notification_result( $is_success, $to, $subject, $message, $headers, $attachments, $message_format, $from, $from_name, $bcc, $reply_to, $entry ) {
		$form_id = absint( $this->array_value( $entry, 'form_id' ) );
		$entry_id = absint( $this->array_value( $entry, 'id' ) );
		if ( ! $form_id ) {
			return;
		}
		if ( $this->manager->is_cloud_gravity_forms_test_running() ) {
			$this->manager->record_gravity_forms_cloud_notification_result( $form_id, (bool) $is_success );
			return;
		}
		if ( ! $entry_id ) {
			return;
		}
		$this->manager->record_provider_mail_result(
			$this->get_id(),
			$form_id,
			(bool) $is_success,
			$is_success
				? __( 'Gravity Forms reported that a real notification was accepted for processing.', 'site-assurance' )
				: __( 'Gravity Forms reported that a real notification failed during processing.', 'site-assurance' )
		);
	}

	public function record_successful_submission( $entry, $form ) {
		$form_id = absint( $this->array_value( $form, 'id' ) );
		if ( ! $form_id ) {
			return;
		}
		if ( $this->manager->is_cloud_gravity_forms_test_running() ) {
			$this->manager->record_gravity_forms_cloud_submission_complete( $entry, $form );
			return;
		}

		$title        = (string) $this->array_value( $form, 'title', get_the_title( $form_id ) );
		$entry_status = sanitize_key( (string) $this->array_value( $entry, 'status', 'active' ) );
		if ( 'spam' === $entry_status ) {
			$this->manager->complete_real_form_request( $this->get_id(), $form_id, $title, 'spam', __( 'Gravity Forms classified a real submission as spam.', 'site-assurance' ) );
			return;
		}

		$this->manager->complete_real_form_request( $this->get_id(), $form_id, $title, 'completed', __( 'Gravity Forms completed a real submission. No WordPress mail outcome was observed during the request.', 'site-assurance' ) );
	}

	/** Re-register only the hooks needed after add-on callbacks are suppressed. */
	public function register_cloud_test_hooks() {
		add_action( 'gform_pre_submission', array( $this, 'begin_real_submission' ), 1, 1 );
		add_action( 'gform_after_submission', array( $this, 'record_successful_submission' ), 100, 2 );
		add_action( 'gform_after_email', array( $this, 'record_notification_result' ), 100, 12 );
		add_filter( 'gform_confirmation', array( $this, 'record_confirmation' ), 100, 4 );
	}

	/** Record which Gravity Forms confirmation completed the controlled request. */
	public function record_confirmation( $confirmation, $form, $entry, $ajax ) {
		$form_id = absint( $this->array_value( $form, 'id' ) );
		if ( $form_id && $this->manager->is_cloud_gravity_forms_test_running() ) {
			$this->manager->record_gravity_forms_cloud_confirmation( $confirmation, $form_id );
		}
		return $confirmation;
	}

	/** Build a privacy-safe browser transaction profile for an eligible form. */
	public function get_transaction_profile( $form_id, $form_url, $run_id, $inbox_address, $scenario = 'standard' ) {
		if ( ! is_callable( array( 'GFAPI', 'get_form' ) ) ) {
			return new WP_Error( 'gravity_forms_transaction_unavailable', __( 'Gravity Forms does not expose the API required for transaction testing.', 'site-assurance' ) );
		}
		$form = GFAPI::get_form( absint( $form_id ) );
		if ( is_wp_error( $form ) || ! is_array( $form ) ) {
			return is_wp_error( $form ) ? $form : new WP_Error( 'gravity_forms_form_unavailable', __( 'Gravity Forms could not load the requested form.', 'site-assurance' ) );
		}
		$placements   = $this->find_gravity_forms_placements( absint( $form_id ) );
		$compatibility = $this->transaction_compatibility( $form, $placements );
		if ( empty( $compatibility['supported'] ) ) {
			return new WP_Error( 'gravity_forms_transaction_unsupported', $compatibility['reason'] );
		}
		$input_build = $this->build_validation_inputs( absint( $form_id ), true );
		if ( is_wp_error( $input_build ) ) {
			return $input_build;
		}
		$prepared_inputs = isset( $input_build['inputs'] ) && is_array( $input_build['inputs'] ) ? $input_build['inputs'] : array();
		$fields          = array();
		foreach ( (array) $this->array_value( $form, 'fields', array() ) as $field ) {
			$field_id   = absint( is_object( $field ) && isset( $field->id ) ? $field->id : $this->array_value( $field, 'id' ) );
			$type       = sanitize_key( (string) ( is_object( $field ) && isset( $field->type ) ? $field->type : $this->array_value( $field, 'type' ) ) );
			$input_type = SiteAssure_Gravity_Forms_Safety::field_input_type( $field );
			$required   = ! empty( is_object( $field ) && isset( $field->isRequired ) ? $field->isRequired : $this->array_value( $field, 'isRequired' ) );
			if ( ! $field_id || in_array( $type, array( 'html', 'section', 'page' ), true ) ) {
				continue;
			}
			if ( SiteAssure_Gravity_Forms_Safety::official_captcha_field( $type ) || SiteAssure_Gravity_Forms_Safety::payment_field( $type ) ) {
				continue;
			}
			$date_parts = $this->date_field_parts( $field, $field_id );
			if ( $date_parts ) {
				foreach ( $date_parts as $part ) $fields[] = array( 'name' => 'input_' . str_replace( '.', '_', $part['id'] ), 'selector' => '#input_' . $form_id . '_' . str_replace( '.', '_', $part['id'] ), 'kind' => $part['kind'], 'value' => $part['value'], 'values' => array(), 'required' => $required );
				continue;
			}
			if ( 'fileupload' === $input_type ) {
				$allowed = is_object( $field ) && isset( $field->allowedExtensions ) ? $field->allowedExtensions : $this->array_value( $field, 'allowedExtensions', '' );
				$extensions = preg_split( '/[\s,|]+/', strtolower( is_array( $allowed ) ? implode( ',', $allowed ) : (string) $allowed ) );
				$multiple = ! empty( is_object( $field ) && isset( $field->multipleFiles ) ? $field->multipleFiles : $this->array_value( $field, 'multipleFiles' ) );
				$max_files = absint( is_object( $field ) && isset( $field->maxFiles ) ? $field->maxFiles : $this->array_value( $field, 'maxFiles', 1 ) );
				$max_mb = is_object( $field ) && isset( $field->maxFileSize ) ? $field->maxFileSize : $this->array_value( $field, 'maxFileSize', 0 );
				$fields[] = array(
					'name' => 'input_' . $field_id, 'selector' => '#input_' . $form_id . '_' . $field_id . ', #field_' . $form_id . '_' . $field_id . ' input[type="file"]',
					'kind' => 'file', 'value' => '', 'values' => array(), 'required' => $required,
					'upload' => array(
						'allowed_extensions' => array_values( array_slice( array_unique( array_filter( array_map( 'sanitize_key', (array) $extensions ) ) ), 0, 30 ) ),
						'allowed_mime_types' => array(), 'multiple' => $multiple, 'min_files' => $required ? 1 : 0,
						'max_files' => max( 1, min( 3, $max_files ? $max_files : ( $multiple ? 3 : 1 ) ) ),
						'max_size_bytes' => is_numeric( $max_mb ) && (float) $max_mb > 0 ? absint( (float) $max_mb * MB_IN_BYTES ) : null,
					),
				);
				continue;
			}
			$input_defs = $this->compound_input_definitions( $field, $input_type );
			if ( 'consent' === $input_type ) {
				$sub_id = $this->input_definition_id( $input_defs ? $input_defs[0] : null, $field_id . '.1' );
				$key    = 'input_' . str_replace( '.', '_', (string) $sub_id );
				$fields[] = array(
					'name'     => $key,
					'selector' => '#input_' . $form_id . '_' . str_replace( '.', '_', (string) $sub_id ),
					'kind'     => 'checkbox',
					'value'    => isset( $prepared_inputs[ $key ] ) ? (string) $prepared_inputs[ $key ] : '1',
					'values'   => array( isset( $prepared_inputs[ $key ] ) ? (string) $prepared_inputs[ $key ] : '1' ),
					'required' => $required,
				);
				continue;
			}
			if ( 'checkbox' === $input_type ) {
				$choice = $this->first_choice( $field );
				if ( '' !== $choice ) {
					$fields[] = array( 'name' => 'input_' . $field_id, 'selector' => '#field_' . $form_id . '_' . $field_id . ' input[type="checkbox"]', 'kind' => 'checkbox', 'value' => $choice, 'values' => array( $choice ), 'required' => $required );
				}
				continue;
			}
			if ( 'radio' === $input_type ) {
				$choice = $this->first_choice( $field );
				$fields[] = array( 'name' => 'input_' . $field_id, 'selector' => '#field_' . $form_id . '_' . $field_id . ' input[type="radio"]', 'kind' => 'radio', 'value' => $choice, 'values' => array_filter( array( $choice ) ), 'required' => $required );
				continue;
			}
			if ( $input_defs ) {
				foreach ( $input_defs as $input_def ) {
					$sub_id = is_object( $input_def ) && isset( $input_def->id ) ? $input_def->id : $this->array_value( $input_def, 'id' );
					$key    = 'input_' . str_replace( '.', '_', (string) $sub_id );
					if ( ! isset( $prepared_inputs[ $key ] ) ) {
						continue;
					}
					$kind = false !== strpos( strtolower( (string) ( is_object( $input_def ) && isset( $input_def->label ) ? $input_def->label : $this->array_value( $input_def, 'label' ) ) ), 'email' ) ? 'email' : 'text';
					if ( 'address' === $input_type && $field_id . '.6' === (string) $sub_id ) $kind = 'select';
					$fields[] = array( 'name' => $key, 'selector' => '#input_' . $form_id . '_' . str_replace( '.', '_', (string) $sub_id ), 'kind' => $kind, 'value' => (string) $prepared_inputs[ $key ], 'values' => array(), 'required' => $required );
				}
				continue;
			}
			$key  = 'input_' . $field_id;
			$kind = 'date' === $type ? 'text' : $this->browser_field_kind( $input_type );
			$prepared = array( 'name' => $key, 'selector' => '#input_' . $form_id . '_' . $field_id, 'kind' => $kind, 'value' => isset( $prepared_inputs[ $key ] ) ? (string) $prepared_inputs[ $key ] : $this->sample_value( $input_type, '', $field ), 'values' => array(), 'required' => $required );
			$mask = $this->field_property( $field, 'inputMask' ) ? trim( (string) $this->field_property( $field, 'inputMaskValue' ) ) : '';
			if ( 'tel' === $kind && '' === $mask && 'standard' === $this->field_property( $field, 'phoneFormat', 'standard' ) ) {
				$mask = '(999) 999-9999';
			}
			if ( '' !== $mask && strlen( $mask ) <= 240 ) {
				$prepared['input_mask'] = $mask;
			}
			$fields[] = $prepared;
		}
		if ( ! $fields ) {
			return new WP_Error( 'gravity_forms_no_testable_fields', __( 'Gravity Forms did not expose any standard fields that SiteAssure can submit safely.', 'site-assurance' ) );
		}
		$confirmation = $this->active_confirmation( $form, $form_url );
		return array(
			'provider'                         => 'gravity_forms',
			'form_url'                         => esc_url_raw( $form_url ),
			'form_id'                          => (string) absint( $form_id ),
			'gravity_forms_version'             => class_exists( 'GFCommon' ) && isset( GFCommon::$version ) ? (string) GFCommon::$version : '',
			'form_selector'                     => '#gform_' . absint( $form_id ),
			'submit_selector'                   => '#gform_submit_button_' . absint( $form_id ),
			'ajax_enabled'                      => false,
			'entry_storage_expected'            => true,
			'confirmation_type'                 => $confirmation['type'],
			'confirmation_url'                  => $confirmation['url'],
			'fields'                            => $fields,
			'workflow'                          => array(
				'multi_step'     => ! empty( $compatibility['multi_page'] ),
				'mode'           => ! empty( $compatibility['multi_page'] ) ? 'same_page' : 'single_page',
				'source'         => 'native',
				'implementation' => ! empty( $compatibility['multi_page'] ) ? 'gravity_forms_page_fields' : 'gravity_forms_standard',
				'page_count'     => isset( $compatibility['page_count'] ) ? max( 1, absint( $compatibility['page_count'] ) ) : 1,
			),
			'compatibility'                     => array(
				'multi_page'                      => ! empty( $compatibility['multi_page'] ),
				'external_integrations_suppressed' => true,
				'add_on_feeds_detected'            => ! empty( $compatibility['suppressed_feeds'] ),
				'feed_suppression_supported'        => true,
				'render_isolation_required'       => SiteAssure_Gravity_Forms_Safety::official_recaptcha_addon_available() || in_array( 'payment', array_column( $compatibility['suppressed_feeds'], 'kind' ), true ),
				'suppressed_add_on_feeds'           => $compatibility['suppressed_feeds'],
			),
			'antispam'                          => $this->manager->get_transaction_antispam_profile( 'gravity_forms', $form_id, $form ),
		);
	}

	/** Return whether this form can be exercised without external side effects. */
	private function transaction_compatibility( $form, $placements = array() ) {
		if ( ! $this->is_form_active( $form ) ) {
			return array( 'supported' => false, 'reason' => __( 'Transaction testing is unavailable because this Gravity Forms form is inactive.', 'site-assurance' ) );
		}
		if ( ! $this->has_enabled_notifications( $this->array_value( $form, 'notifications', array() ) ) ) {
			return array( 'supported' => false, 'reason' => __( 'Transaction testing requires at least one enabled Gravity Forms notification.', 'site-assurance' ) );
		}
		$placement_detected = false;
		foreach ( (array) $placements as $placement ) {
			if ( ! empty( $placement['url'] ) || ! empty( $placement['is_template'] ) ) {
				$placement_detected = true;
				break;
			}
		}
		if ( ! $placement_detected ) {
			return array( 'supported' => false, 'reason' => __( 'Transaction testing requires a detected public or sitewide placement for this Gravity Forms form.', 'site-assurance' ) );
		}
		$unsafe           = array( 'post_image', 'signature', 'list', 'repeater', 'post_title', 'post_content', 'post_excerpt', 'post_category', 'post_tags', 'post_custom_field' );
		$page_break_count = 0;
		foreach ( (array) $this->array_value( $form, 'fields', array() ) as $field ) {
			$type       = sanitize_key( (string) ( is_object( $field ) && isset( $field->type ) ? $field->type : $this->array_value( $field, 'type' ) ) );
			$input_type = SiteAssure_Gravity_Forms_Safety::field_input_type( $field );
			if ( 'page' === $type ) {
				++$page_break_count;
				continue;
			}
			if ( $this->is_challenge_field_type( $type, $input_type ) && ! SiteAssure_Gravity_Forms_Safety::official_captcha_field( $type ) ) {
				return array( 'supported' => false, 'reason' => __( 'This Gravity Forms form uses browser challenge protection that is not yet supported by cloud transactions.', 'site-assurance' ) );
			}
			if ( in_array( $type, $unsafe, true ) || in_array( $input_type, $unsafe, true ) ) {
				return array( 'supported' => false, 'reason' => __( 'This Gravity Forms form contains a post-creation or other complex field that is excluded from controlled transactions.', 'site-assurance' ) );
			}
		}
		if ( $page_break_count + 1 > 12 ) {
			return array( 'supported' => false, 'reason' => __( 'This Gravity Forms workflow contains more than 12 pages. Controlled transactions currently support up to 12 pages to prevent navigation loops and excessively long test runs.', 'site-assurance' ) );
		}
		$feed_policy = SiteAssure_Gravity_Forms_Safety::feed_policy( absint( $this->array_value( $form, 'id' ) ) );
		if ( empty( $feed_policy['supported'] ) ) return $feed_policy;

		return array(
			'supported'  => true,
			'reason'     => '',
			'multi_page' => $page_break_count > 0,
			'page_count' => max( 1, $page_break_count + 1 ),
			'suppressed_feeds' => $feed_policy['feeds'],
		);
	}

	/** Map Gravity Forms field types to browser input kinds. */
	private function browser_field_kind( $type ) {
		$map = array( 'email' => 'email', 'phone' => 'tel', 'website' => 'url', 'number' => 'number', 'date' => 'date', 'time' => 'time', 'textarea' => 'textarea', 'select' => 'select', 'multiselect' => 'select', 'hidden' => 'hidden', 'radio' => 'radio', 'checkbox' => 'checkbox' );
		return isset( $map[ $type ] ) ? $map[ $type ] : 'text';
	}

	/** Resolve the first configured confirmation without exposing message content. */
	private function active_confirmation( $form, $form_url ) {
		$confirmations = $this->array_value( $form, 'confirmations', array() );
		foreach ( (array) $confirmations as $confirmation ) {
			if ( ! is_array( $confirmation ) || ( isset( $confirmation['isActive'] ) && ! $confirmation['isActive'] ) ) {
				continue;
			}
			$type = sanitize_key( isset( $confirmation['type'] ) ? $confirmation['type'] : 'message' );
			$type = in_array( $type, array( 'message', 'page', 'redirect' ), true ) ? $type : 'message';
			$url  = null;
			if ( 'redirect' === $type && ! empty( $confirmation['url'] ) ) {
				$url = esc_url_raw( $confirmation['url'] );
			} elseif ( 'page' === $type && ! empty( $confirmation['pageId'] ) ) {
				$url = get_permalink( absint( $confirmation['pageId'] ) );
			}
			return array( 'type' => $type, 'url' => $url ? esc_url_raw( $url ) : null );
		}
		return array( 'type' => 'message', 'url' => null );
	}

	/** @return array */
	public function get_forms() {
		if ( is_array( $this->forms_cache ) ) {
			return $this->forms_cache;
		}
		if ( ! $this->is_available() || ! is_callable( array( 'GFAPI', 'get_forms' ) ) ) {
			return array();
		}

		$raw_forms = GFAPI::get_forms( null, false, 'title', 'ASC' );
		if ( is_wp_error( $raw_forms ) || ! is_array( $raw_forms ) ) {
			return array();
		}

		$ids = array();
		foreach ( $raw_forms as $raw_form ) {
			$ids[] = absint( $this->array_value( $raw_form, 'id' ) );
		}
		$this->manager->resolve_tracked_provider_ids( $this->get_id(), array_filter( $ids ) );

		$forms = array();
		foreach ( $raw_forms as $raw_form ) {
			$form_id = absint( $this->array_value( $raw_form, 'id' ) );
			if ( ! $form_id ) {
				continue;
			}
			$title      = (string) $this->array_value( $raw_form, 'title', sprintf( /* translators: %d: record ID. */ __( 'Form #%d', 'site-assurance' ), $form_id ) );
			$placements = $this->find_gravity_forms_placements( $form_id );
			$audit         = $this->audit_form( $raw_form );
			$compatibility = $this->transaction_compatibility( $raw_form, $placements );
			$forms[]       = $this->finalize_form(
				array(
					'id'            => $form_id,
					'title'         => sanitize_text_field( $title ),
					'status'        => $this->is_form_active( $raw_form ) ? 'publish' : 'inactive',
					'placements'    => $placements,
					'health'        => $audit['health'],
					'summary'       => $audit['summary'],
					'issues'        => $audit['issues'],
					'mail_enabled'  => $audit['mail_enabled'],
					'recipient'     => $audit['recipient'],
					'last_modified' => (string) $this->array_value( $raw_form, 'date_updated', '' ),
					'fingerprint'   => $audit['fingerprint'],
					'edit_url'         => admin_url( 'admin.php?page=gf_edit_forms&id=' . $form_id ),
					'challenge_source'       => $raw_form,
					'transaction_supported'  => $compatibility['supported'],
					'transaction_reason'     => $compatibility['reason'],
					'transaction_excluded_actions' => array_values( array_unique( wp_list_pluck( $compatibility['suppressed_feeds'] ?? array(), 'addon' ) ) ),
				)
			);
		}

		$this->forms_cache = $forms;
		return $forms;
	}

	/**
	 * Run Gravity Forms validation and public-presence assurance.
	 *
	 * GFAPI::validate_form() performs validation and anti-spam checks without
	 * creating an entry, running add-on feeds, sending notifications, or returning
	 * confirmations. Unsupported required field types are reported as limited.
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

			$runtime       = $this->manager->get_form_runtime( $form['key'] );
			$now           = SiteAssure_Utils::now_mysql();
			$input_build   = $this->build_validation_inputs( $form['id'] );
			$inputs        = array();
			$challenge_limited = ! empty( $form['challenge']['protected'] );
			if ( ! is_wp_error( $input_build ) ) {
				$inputs            = isset( $input_build['inputs'] ) && is_array( $input_build['inputs'] ) ? $input_build['inputs'] : array();
				$challenge_limited = $challenge_limited || ! empty( $input_build['challenge_limited'] );
				$inputs            = $this->manager->prepare_gravity_forms_antispam_inputs( $inputs );
			}
			$validation_attempted = false;
			$validation   = array( 'status' => 'unknown', 'message' => __( 'Gravity Forms validation has not run.', 'site-assurance' ) );
			$notification = array( 'status' => 'unknown', 'message' => __( 'Notification handoff was not attempted because validation could not run.', 'site-assurance' ), 'count' => 0 );
			$can_test_notification = false;

			if ( is_wp_error( $input_build ) ) {
				$validation['status']  = 'warning';
				$validation['message'] = $input_build->get_error_message();
			} elseif ( ! is_callable( array( 'GFAPI', 'validate_form' ) ) ) {
				$validation['status']  = 'unknown';
				$validation['message'] = __( 'The installed Gravity Forms version does not expose the validation API required for a safe local validation check.', 'site-assurance' );
			} else {
				try {
					$request_state = SiteAssure_Utils::capture_synthetic_request_state();
					$form_id      = absint( $form['id'] );
					$akismet_hook = 'gform_akismet_enabled_' . $form_id;
					$add_akismet_filter = PHP_INT_MAX !== has_filter( $akismet_hook, '__return_false' );
					try {
						$synthetic_post = wp_slash( $inputs );
						$_POST    = $synthetic_post;
						$_REQUEST = $synthetic_post;
						$_FILES   = array();
						if ( $add_akismet_filter ) { add_filter( $akismet_hook, '__return_false', PHP_INT_MAX ); }
						$validation_attempted = true;
						// GFAPI merges its input argument into the POST values already set for this check.
						$result = $this->manager->validate_gravity_forms_locally( $form_id, array() );
					} finally {
						if ( $add_akismet_filter ) { remove_filter( $akismet_hook, '__return_false', PHP_INT_MAX ); }
						SiteAssure_Utils::restore_synthetic_request_state( $request_state );
					}

					if ( is_wp_error( $result ) ) {
						$validation['status']  = 'critical';
						$validation['message'] = $result->get_error_message();
					} elseif ( ! is_array( $result ) ) {
						$validation['status']  = 'critical';
						$validation['message'] = __( 'Gravity Forms returned an unexpected validation result.', 'site-assurance' );
					} elseif ( ! empty( $result['is_spam'] ) && $challenge_limited ) {
						$validation['status']  = 'limited';
						$validation['message'] = __( 'Local validation was limited because this form uses browser challenge protection. Standard test values were prepared, but reCAPTCHA or Turnstile verification requires a real browser token and was excluded.', 'site-assurance' );
						$can_test_notification = true;
					} elseif ( ! empty( $result['is_spam'] ) ) {
						$validation['status']  = 'warning';
						$validation['message'] = $this->manager->get_antispam_classification_message( $this->get_id() );
					} elseif ( ! empty( $result['is_valid'] ) ) {
						$validation['status']  = $challenge_limited ? 'limited' : 'pass';
						$validation['message'] = $challenge_limited
							? __( 'Standard Gravity Forms fields passed local validation. Browser challenge verification was excluded because reCAPTCHA or Turnstile requires a real browser token. No entry, add-on feed, confirmation, or real notification was created.', 'site-assurance' )
							: __( 'Test values passed Gravity Forms field validation. Browser-only honeypot and speed checks, Akismet, and supported anti-spam integrations were excluded only for this authorized local check. No entry, add-on feed, confirmation, or real notification was created.', 'site-assurance' );
						$can_test_notification = true;
					} else {
						$failures = $this->summarize_validation_failures( $result, $input_build['challenge_fields'] );
						if ( $challenge_limited && $failures['total'] > 0 && 0 === $failures['other'] ) {
							$validation['status']  = 'limited';
							$validation['message'] = __( 'Standard Gravity Forms fields were checked, but the browser challenge could not be completed locally. reCAPTCHA or Turnstile verification requires a real browser token and was excluded.', 'site-assurance' );
							$can_test_notification = true;
						} else {
							$count = $failures['total'];
							$validation['status']  = 'warning';
							$validation['message'] = $count
								? sprintf( /* translators: %d: field count. */ _n( 'Gravity Forms rejected the test values in %d field. Review required fields or conditional rules.', 'Gravity Forms rejected the test values in %d fields. Review required fields or conditional rules.', $count, 'site-assurance' ), $count )
								: __( 'Gravity Forms rejected the test values. Review required fields, conditional logic, or anti-spam rules.', 'site-assurance' );
							$notification['status']  = 'warning';
							$notification['message'] = __( 'Notification handoff was not attempted because non-challenge field validation did not pass.', 'site-assurance' );
						}
					}
				} catch ( Throwable $exception ) {
					$message = sanitize_text_field( $exception->getMessage() );
					$validation['diagnostic_source'] = $this->validation_exception_source( $exception );
					if ( false !== stripos( $message, 'preg_match()' ) && false !== stripos( $message, 'array given' ) ) {
						// This is an incompatibility in Gravity Forms' validation-only API
						// path, not proof that the rendered public form is broken. Continue
						// with the intercepted notification handoff; the cloud browser test
						// remains the end-to-end operational check.
						$can_test_notification = true;
						$validation['status']  = 'limited';
						$validation['message'] = __( 'The local validation-only check could not evaluate a field because a Gravity Forms validation component received multiple values where it expected one. The cloud browser test can still submit the rendered public form and confirm its notification email.', 'site-assurance' );
					} else {
						$validation['status']  = 'critical';
						$validation['message'] = sprintf( /* translators: %s: error message. */ __( 'Gravity Forms validation could not complete: %s', 'site-assurance' ), $message );
					}
				}
			}

			if ( $can_test_notification ) {
				$notification = $this->run_notification_handoff_check( $form['id'], $inputs );
			}

			$presence  = $this->run_presence_check( $form );
			$challenge = $this->manager->inspect_form_challenge_frontend( $form, isset( $presence['body'] ) ? $presence['body'] : '' );
			$runtime['last_validation_check_at']   = $now;
			$runtime['validation_status']          = $validation['status'];
			$runtime['validation_diagnostics']     = $validation_attempted ? $this->manager->gravity_forms_validation_trace() : array();
			$runtime['validation_message']         = $validation['message'];
			$runtime['validation_diagnostic_source'] = isset( $validation['diagnostic_source'] ) ? sanitize_text_field( $validation['diagnostic_source'] ) : '';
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
			$this->reset_gravity_forms_submission_state();
		}
		$this->forms_cache = null;
	}

	/** Return a privacy-conscious callback source for an API validation exception. */
	private function validation_exception_source( Throwable $exception ) {
		$file = wp_normalize_path( (string) $exception->getFile() );
		$line = absint( $exception->getLine() );
		if ( ! $file ) {
			return '';
		}

		$root = trailingslashit( wp_normalize_path( ABSPATH ) );
		if ( 0 === strpos( $file, $root ) ) {
			$file = ltrim( substr( $file, strlen( $root ) ), '/' );
		} else {
			$file = basename( $file );
		}

		return sanitize_text_field( $file . ( $line ? ':' . $line : '' ) );
	}

	/**
	 * Process Gravity Forms submission notifications with a temporary entry array
	 * while intercepting the resulting wp_mail calls before delivery.
	 *
	 * @param int   $form_id Form ID.
	 * @param array $inputs Validated API input values.
	 * @return array
	 */
	private function run_notification_handoff_check( $form_id, $inputs ) {
		if ( ! is_callable( array( 'GFAPI', 'get_form' ) ) || ! is_callable( array( 'GFAPI', 'send_notifications' ) ) ) {
			return array( 'status' => 'unknown', 'message' => __( 'The installed Gravity Forms version does not expose the notification API required for handoff testing.', 'site-assurance' ), 'count' => 0 );
		}
		$form = GFAPI::get_form( absint( $form_id ) );
		if ( is_wp_error( $form ) || ! is_array( $form ) ) {
			return array( 'status' => 'critical', 'message' => is_wp_error( $form ) ? $form->get_error_message() : __( 'Gravity Forms could not load this form for notification handoff testing.', 'site-assurance' ), 'count' => 0 );
		}
		if ( ! $this->has_enabled_notifications( $this->array_value( $form, 'notifications', array() ) ) ) {
			return array( 'status' => 'warning', 'message' => __( 'Gravity Forms has no enabled submission notification to hand to WordPress mail processing.', 'site-assurance' ), 'count' => 0 );
		}

		$entry = array(
			'id'           => 0,
			'form_id'      => absint( $form_id ),
			'date_created' => current_time( 'mysql', true ),
			'is_starred'   => 0,
			'is_read'      => 0,
			'ip'           => '127.0.0.1',
			'source_url'   => home_url( '/' ),
			'user_agent'   => SiteAssure_Utils::monitoring_user_agent(),
			'status'       => 'active',
			'currency'     => function_exists( 'get_option' ) ? get_option( 'rg_gforms_currency', 'USD' ) : 'USD',
			'created_by'   => 0,
		);
		foreach ( (array) $inputs as $input_name => $value ) {
			if ( 0 !== strpos( (string) $input_name, 'input_' ) ) {
				continue;
			}
			$field_key = str_replace( '_', '.', substr( (string) $input_name, 6 ) );
			if ( '' !== $field_key ) {
				$entry[ $field_key ] = $value;
			}
		}

		if ( ! $this->manager->begin_notification_handoff_test( $this->get_id(), $form_id ) ) {
			return array( 'status' => 'unknown', 'message' => __( 'Another notification handoff check was already running.', 'site-assurance' ), 'count' => 0 );
		}
		add_filter( 'gform_is_asynchronous_notifications_enabled', '__return_false', PHP_INT_MAX );
		$result = array( 'status' => 'unknown', 'message' => __( 'Gravity Forms notification handoff could not be verified.', 'site-assurance' ), 'count' => 0 );
		try {
			$notification_ids = GFAPI::send_notifications( $form, $entry, 'form_submission' );
			$intercept        = $this->manager->end_notification_handoff_test();
			$result['count']  = $intercept['count'];
			if ( is_wp_error( $notification_ids ) ) {
				$result['status']  = 'critical';
				$result['message'] = $notification_ids->get_error_message();
			} elseif ( $intercept['count'] > 0 && 0 === $intercept['invalid'] ) {
				$result['status']  = 'pass';
				$result['message'] = sprintf(
					/* translators: %d: number of prepared notifications. */
					_n( 'Gravity Forms prepared %d notification and handed it to WordPress mail processing. The test message was intercepted before delivery.', 'Gravity Forms prepared %d notifications and handed them to WordPress mail processing. The test messages were intercepted before delivery.', $intercept['count'], 'site-assurance' ),
					$intercept['count']
				);
			} elseif ( $intercept['count'] > 0 ) {
				$result['status']  = 'warning';
				$result['message'] = __( 'Gravity Forms attempted a notification handoff, but an intercepted message was missing a recipient, subject, or body.', 'site-assurance' );
			} elseif ( is_array( $notification_ids ) && $notification_ids ) {
				$result['status']  = 'warning';
				$result['message'] = __( 'Gravity Forms processed an applicable notification, but no WordPress mail handoff was observed.', 'site-assurance' );
			} else {
				$result['status']  = 'warning';
				$result['message'] = __( 'No enabled Gravity Forms submission notification matched the test values. Review notification events and conditional logic.', 'site-assurance' );
			}
		} catch ( Throwable $exception ) {
			$this->manager->end_notification_handoff_test();
			$result['status']  = 'critical';
			$result['message'] = sprintf( /* translators: %s: error message. */ __( 'Gravity Forms notification handoff could not complete: %s', 'site-assurance' ), sanitize_text_field( $exception->getMessage() ) );
		} finally {
			remove_filter( 'gform_is_asynchronous_notifications_enabled', '__return_false', PHP_INT_MAX );
		}
		return $result;
	}

	/**
	 * Audit fields and notification settings.
	 *
	 * @param array $form Gravity Forms form object.
	 * @return array
	 */
	private function audit_form( $form ) {
		$issues        = array();
		$fields        = $this->array_value( $form, 'fields', array() );
		$notifications = $this->array_value( $form, 'notifications', array() );
		$mail_enabled  = $this->has_enabled_notifications( $notifications );
		$recipients    = array();

		if ( ! $this->is_form_active( $form ) ) {
			$issues[] = $this->issue( 'warning', __( 'Form is inactive', 'site-assurance' ), __( 'Gravity Forms will not accept public submissions while this form is inactive.', 'site-assurance' ) );
		}
		if ( ! is_array( $fields ) || ! $fields ) {
			$issues[] = $this->issue( 'critical', __( 'Form has no fields', 'site-assurance' ), __( 'Gravity Forms does not contain any saved fields for this form.', 'site-assurance' ) );
		}
		if ( ! $mail_enabled ) {
			$issues[] = $this->issue( 'warning', __( 'Notifications are disabled', 'site-assurance' ), __( 'No enabled Gravity Forms email notification was detected for this form.', 'site-assurance' ) );
		}

		foreach ( (array) $notifications as $notification ) {
			if ( ! is_array( $notification ) || $this->notification_disabled( $notification ) ) {
				continue;
			}
			$to_type = sanitize_key( (string) $this->array_value( $notification, 'toType', 'email' ) );
			$to      = trim( (string) $this->array_value( $notification, 'to', '' ) );
			$routing = $this->array_value( $notification, 'routing', array() );
			if ( '' === $to && ! in_array( $to_type, array( 'field', 'routing' ), true ) && empty( $routing ) ) {
				$issues[] = $this->issue( 'critical', __( 'Notification has no recipient', 'site-assurance' ), __( 'An enabled Gravity Forms notification does not have a Send To address or routing rule.', 'site-assurance' ) );
			} elseif ( $to ) {
				$recipients[] = $to;
			}

			if ( '' === trim( (string) $this->array_value( $notification, 'subject', '' ) ) ) {
				$issues[] = $this->issue( 'warning', __( 'Notification subject is empty', 'site-assurance' ), __( 'An enabled Gravity Forms notification does not have a subject line.', 'site-assurance' ) );
			}
			if ( '' === trim( (string) $this->array_value( $notification, 'message', '' ) ) ) {
				$issues[] = $this->issue( 'warning', __( 'Notification message is empty', 'site-assurance' ), __( 'An enabled Gravity Forms notification does not have a message body.', 'site-assurance' ) );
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
			'summary'      => 'pass' === $health ? __( 'Gravity Forms notification configuration passed the local audit.', 'site-assurance' ) : sprintf( /* translators: %d: issue or incident count. */ _n( '%d configuration issue needs review.', '%d configuration issues need review.', count( $issues ), 'site-assurance' ), count( $issues ) ),
			'issues'       => $issues,
			'mail_enabled' => $mail_enabled,
			'recipient'    => implode( ', ', array_values( array_unique( array_filter( $recipients ) ) ) ),
			'fingerprint'  => SiteAssure_Utils::fingerprint( array( $this->is_form_active( $form ), maybe_serialize( $fields ), maybe_serialize( $notifications ) ) ),
		);
	}

	/**
	 * Build safe test values for Gravity Forms validation.
	 *
	 * @param int $form_id Form ID.
	 * @param bool $allow_cloud_file Whether native upload fields are handled by the cloud browser profile.
	 * @return array|WP_Error
	 */
	private function build_validation_inputs( $form_id, $allow_cloud_file = false ) {
		if ( ! is_callable( array( 'GFAPI', 'get_form' ) ) ) {
			return new WP_Error( 'siteassure_gf_api', __( 'Gravity Forms did not expose the form API required for validation.', 'site-assurance' ) );
		}
		$form = GFAPI::get_form( absint( $form_id ) );
		if ( is_wp_error( $form ) || ! is_array( $form ) ) {
			return is_wp_error( $form ) ? $form : new WP_Error( 'siteassure_gf_form', __( 'Gravity Forms could not load this form for validation.', 'site-assurance' ) );
		}

		$inputs           = array();
		$input_types      = array();
		$challenge_fields = array();
		foreach ( (array) $this->array_value( $form, 'fields', array() ) as $field ) {
			$field_id   = absint( is_object( $field ) ? $field->id : $this->array_value( $field, 'id' ) );
			$type       = sanitize_key( (string) ( is_object( $field ) ? $field->type : $this->array_value( $field, 'type' ) ) );
			$input_type = SiteAssure_Gravity_Forms_Safety::field_input_type( $field );
			$required   = ! empty( is_object( $field ) ? $field->isRequired : $this->array_value( $field, 'isRequired' ) );
			$input_types[ $field_id ] = $input_type;
			if ( ! $field_id || in_array( $type, array( 'html', 'section', 'page' ), true ) ) {
				continue;
			}
			if ( $allow_cloud_file && SiteAssure_Gravity_Forms_Safety::payment_field( $type ) ) {
				continue;
			}

			if ( $this->is_challenge_field_type( $type, $input_type ) ) {
				$challenge_fields[] = $field_id;
				continue;
			}

			if ( in_array( $input_type, array( 'fileupload', 'post_image', 'signature', 'list', 'repeater' ), true ) ) {
				if ( $allow_cloud_file && 'fileupload' === $input_type ) {
					continue;
				}
				if ( $required ) {
					return new WP_Error( 'siteassure_gf_limited', sprintf( /* translators: %1$d: field ID, %2$s: field type. */ __( 'The Gravity Forms validation check is limited because required field #%1$d uses the %2$s field type. Complex browser, upload, signature, list, and repeater inputs are not reproduced.', 'site-assurance' ), $field_id, $input_type ) );
				}
				continue;
			}

			$date_parts = $this->date_field_parts( $field, $field_id );
			if ( $date_parts ) {
				$inputs[ 'input_' . $field_id ] = array_column( $date_parts, 'value' );
				$input_types[ $field_id ] = 'date_parts';
				continue;
			}
			$input_defs = $this->compound_input_definitions( $field, $input_type );
			if ( 'checkbox' === $input_type ) {
				$choice = $this->first_choice( $field );
				$checkbox_inputs = (array) $this->field_property( $field, 'inputs', array() );
				if ( '' !== $choice ) {
					$sub_id = $this->input_definition_id( $checkbox_inputs ? $checkbox_inputs[0] : null, $field_id . '.1' );
					$inputs[ 'input_' . str_replace( '.', '_', (string) $sub_id ) ] = $choice;
				}
				continue;
			}
			if ( 'consent' === $input_type ) {
				$sub_id = $this->input_definition_id( $input_defs ? $input_defs[0] : null, $field_id . '.1' );
				$inputs[ 'input_' . str_replace( '.', '_', (string) $sub_id ) ] = '1';
				continue;
			}
			if ( $input_defs ) {
				foreach ( $input_defs as $input_def ) {
					$sub_id = is_array( $input_def ) ? $this->array_value( $input_def, 'id' ) : ( is_object( $input_def ) && isset( $input_def->id ) ? $input_def->id : '' );
					if ( '' === (string) $sub_id ) {
						continue;
					}
					$key            = 'input_' . str_replace( '.', '_', (string) $sub_id );
					$label          = is_array( $input_def ) ? $this->array_value( $input_def, 'label', '' ) : ( is_object( $input_def ) && isset( $input_def->label ) ? $input_def->label : '' );
					$inputs[ $key ] = $this->sample_value( $input_type, $label, $field );
				}
				continue;
			}

			$key            = 'input_' . $field_id;
			$inputs[ $key ] = $this->sample_value( $input_type, '', $field );
		}
		foreach ( $inputs as $key => $value ) {
			if ( ! preg_match( '/^input_([1-9][0-9]*)(?:_[0-9]+)*$/D', $key, $matches ) ) {
				unset( $inputs[ $key ] );
				continue;
			}
			$input_type = $input_types[ (int) $matches[1] ] ?? 'text';
			$inputs[ $key ] = 'date_parts' === $input_type && is_array( $value )
				? array_map( static function ( $part ) { return SiteAssure_Utils::sanitize_form_value( $part, 'integer' ); }, $value )
				: SiteAssure_Utils::sanitize_form_value( $value, $input_type );
		}
		return array(
			'inputs'            => $inputs,
			'challenge_limited' => ! empty( $challenge_fields ),
			'challenge_fields'  => array_values( array_unique( array_map( 'absint', $challenge_fields ) ) ),
		);
	}

	/** @param string $type Field type. @param string $label Input label. @param mixed $field Field object. @return string */
	private function sample_value( $type, $label, $field ) {
		$label = strtolower( (string) $label );
		if ( '' === $label && 'text' === $type ) $label = strtolower( (string) $this->field_property( $field, 'label', '' ) );
		if ( false !== strpos( $label, 'email' ) || 'email' === $type ) {
			$host = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
			return 'siteassure@' . ( $host ? $host : 'example.com' );
		}
		if ( false !== strpos( $label, 'first' ) ) {
			return 'Site';
		}
		if ( false !== strpos( $label, 'last' ) ) {
			return 'Assurance';
		}
		if ( 'text' === $type && preg_match( '/phone|mobile|telephone/', $label ) ) return '4165550142';
		if ( false !== strpos( $label, 'month' ) ) {
			return wp_date( 'm' );
		}
		if ( false !== strpos( $label, 'day' ) ) {
			return wp_date( 'd' );
		}
		if ( false !== strpos( $label, 'year' ) ) {
			return wp_date( 'Y' );
		}
		if ( false !== strpos( $label, 'hour' ) ) {
			return wp_date( 'g' );
		}
		if ( false !== strpos( $label, 'minute' ) ) {
			return wp_date( 'i' );
		}
		if ( false !== strpos( $label, 'am/pm' ) || false !== strpos( $label, 'am or pm' ) ) {
			return wp_date( 'a' );
		}
		if ( false !== strpos( $label, 'prefix' ) ) {
			return 'Ms.';
		}
		if ( false !== strpos( $label, 'city' ) ) {
			return 'Toronto';
		}
		if ( false !== strpos( $label, 'state' ) || false !== strpos( $label, 'province' ) ) {
			return 'Ontario';
		}
		if ( false !== strpos( $label, 'zip' ) || false !== strpos( $label, 'postal' ) ) {
			return 'M5V 2T6';
		}
		if ( false !== strpos( $label, 'country' ) ) {
			return 'Canada';
		}
		if ( false !== strpos( $label, 'address' ) || false !== strpos( $label, 'street' ) ) {
			return '100 King Street West';
		}

		switch ( $type ) {
			case 'phone':
				return '4165550142';
			case 'website':
				return home_url( '/' );
			case 'number':
			case 'quantity':
				return '1';
			case 'date':
				$formats = array( 'mdy' => 'm/d/Y', 'dmy' => 'd/m/Y', 'dmy_dash' => 'd-m-Y', 'dmy_dot' => 'd.m.Y', 'ymd_slash' => 'Y/m/d', 'ymd_dash' => 'Y-m-d', 'ymd_dot' => 'Y.m.d' );
				return wp_date( $formats[ $this->field_property( $field, 'dateFormat', 'mdy' ) ] ?? 'm/d/Y' );
			case 'time':
				return wp_date( 'g:i a' );
			case 'consent':
				return '1';
			case 'select':
			case 'radio':
			case 'multiselect':
				return $this->first_choice( $field );
			case 'hidden':
				if ( is_object( $field ) && isset( $field->defaultValue ) && '' !== (string) $field->defaultValue ) {
					return (string) $field->defaultValue;
				}
				return 'siteassure';
			case 'textarea':
				return __( 'Authorized SiteAssure validation check.', 'site-assurance' );
			default:
				return 'SiteAssure';
		}
	}

	/** @param mixed $field Field object. @return string */
	private function first_choice( $field ) {
		$choices = (array) $this->field_property( $field, 'choices', array() );
		$fallback = '';
		foreach ( $choices as $choice ) {
			if ( ! is_array( $choice ) || ! empty( $choice['disabled'] ) || ! empty( $choice['isDisabled'] ) || ! empty( $choice['placeholder'] ) || ! empty( $choice['isPlaceholder'] ) ) {
				continue;
			}
			$value = array_key_exists( 'value', $choice ) ? trim( (string) $choice['value'] ) : trim( (string) ( $choice['text'] ?? '' ) );
			if ( '' === $value ) {
				continue;
			}
			if ( ! empty( $choice['isSelected'] ) ) {
				return $value;
			}
			if ( '' === $fallback ) {
				$fallback = $value;
			}
		}
		return $fallback;
	}

	/** Read the same native metadata from GF_Field instances and API arrays. */
	private function field_property( $field, $key, $default = '' ) {
		return is_object( $field ) ? ( isset( $field->$key ) ? $field->$key : $default ) : $this->array_value( $field, $key, $default );
	}

	/** Scalar fields must never inherit stale multi-input definitions. */
	private function compound_input_definitions( $field, $type ) {
		return in_array( $type, array( 'name', 'address', 'email', 'time', 'consent' ), true ) ? (array) $this->field_property( $field, 'inputs', array() ) : array();
	}

	/** Native date dropdowns/fields post an ordered input_N[] array. */
	private function date_field_parts( $field, $field_id ) {
		if ( 'date' !== sanitize_key( (string) $this->field_property( $field, 'type' ) ) ) return array();
		$date_type = sanitize_key( (string) $this->field_property( $field, 'dateType', 'datepicker' ) );
		if ( ! in_array( $date_type, array( 'datedropdown', 'datefield' ), true ) ) return array();
		$format = substr( (string) $this->field_property( $field, 'dateFormat', 'mdy' ), 0, 3 );
		$order = array( 'm' => 'n', 'd' => 'j', 'y' => 'Y' );
		$definitions = array_values( (array) $this->field_property( $field, 'inputs', array() ) );
		$parts = array();
		for ( $index = 0; $index < 3; ++$index ) {
			$definition = $definitions[ $index ] ?? array();
			$label = strtolower( (string) $this->field_property( $definition, 'label' ) );
			$component = preg_match( '/year|yyyy|^yy$/', $label ) ? 'y' : ( preg_match( '/month|^mm$/', $label ) ? 'm' : ( preg_match( '/day|^dd$/', $label ) ? 'd' : ( $format[ $index ] ?? 'm' ) ) );
			$parts[] = array( 'id' => $this->input_definition_id( $definition, $field_id . '.' . ( $index + 1 ) ), 'kind' => 'datedropdown' === $date_type ? 'select' : 'number', 'value' => wp_date( $order[ $component ] ?? 'n' ) );
		}
		return $parts;
	}

	/** @param array $notifications Notifications. @return bool */
	private function has_enabled_notifications( $notifications ) {
		foreach ( (array) $notifications as $notification ) {
			if ( is_array( $notification ) && ! $this->notification_disabled( $notification ) ) {
				return true;
			}
		}
		return false;
	}

	/** @param array $notification Notification. @return bool */
	private function notification_disabled( $notification ) {
		if ( array_key_exists( 'isActive', $notification ) ) {
			$value = strtolower( (string) $notification['isActive'] );
			return in_array( $value, array( '0', 'false', 'off', 'disabled' ), true );
		}
		return false;
	}

	/** @param array $form Form object. @return bool */
	private function is_form_active( $form ) {
		$value = $this->array_value( $form, 'is_active', $this->array_value( $form, 'isActive', true ) );
		return ! in_array( strtolower( (string) $value ), array( '0', 'false', 'off', 'inactive' ), true );
	}

	/** @param int $form_id Form ID. @return array */
	private function find_gravity_forms_placements( $form_id ) {
		$placements = $this->find_placements(
			array( 'gravityform', 'gravityforms/form' ),
			function ( $content ) use ( $form_id ) {
				$id = preg_quote( (string) absint( $form_id ), '/' );
				return (bool) preg_match( '/\[gravityform(?:s)?[^\]]*\bid=["\']?' . $id . '(?:["\'\s\]]|$)/i', $content )
					|| (bool) preg_match( '/["\'](?:formId|form_id|id)["\']\s*:\s*["\']?' . $id . '(?:["\',}\s]|$)/i', $content );
			}
		);
		return $this->manager->merge_rendered_form_placements( 'gravityforms', $form_id, $placements );
	}

	/** @param array $form Form record. @return array */
	public function run_presence_check( $form ) {
		$url               = '';
		$template_fallback = false;
		foreach ( (array) $form['placements'] as $placement ) {
			if ( ! $url && empty( $placement['is_template'] ) && ! empty( $placement['url'] ) ) {
				$url = $placement['url'];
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
		if ( preg_match( '/\[gravityform(?:s)?[^\]]*\bid=["\']?' . $id . '/i', $body ) ) {
			return array( 'status' => 'critical', 'message' => __( 'The Gravity Forms shortcode is visible as raw text instead of a rendered form.', 'site-assurance' ), 'url' => $url, 'body' => $body );
		}
		if ( preg_match( '/<form\b[^>]*id=["\']gform_' . $id . '["\']/i', $body ) ) {
			return array( 'status' => 'pass', 'message' => __( 'The expected Gravity Forms form is present in the live page response.', 'site-assurance' ), 'url' => $url, 'body' => $body );
		}
		return $template_fallback
			? array( 'status' => 'warning', 'message' => __( 'A template placement was detected, but the form was not present in the homepage response. Dynamic or conditional templates may require browser testing.', 'site-assurance' ), 'url' => $url, 'body' => $body )
			: array( 'status' => 'critical', 'message' => __( 'The detected page loaded, but the expected Gravity Forms form was not found in its response.', 'site-assurance' ), 'url' => $url, 'body' => $body );
	}

	/**
	 * Classify failed fields using Gravity Forms' validation messages and form metadata.
	 *
	 * @param array $result Validation result.
	 * @param int[] $challenge_fields Challenge field IDs from the form configuration.
	 * @return array
	 */
	private function summarize_validation_failures( $result, $challenge_fields ) {
		$failed_fields = array();
		foreach ( array_keys( (array) ( $result['validation_messages'] ?? array() ) ) as $field_id ) {
			$failed_fields[ $field_id ] = in_array( $field_id, $challenge_fields, true );
		}

		$form = isset( $result['form'] ) && is_array( $result['form'] ) ? $result['form'] : array();
		foreach ( (array) $this->array_value( $form, 'fields', array() ) as $index => $field ) {
			if ( ! $this->field_property( $field, 'failed_validation', false ) ) {
				continue;
			}
			$field_id   = $this->field_property( $field, 'id', 0 );
			$key        = is_scalar( $field_id ) && $field_id ? (string) $field_id : 'field:' . $index;
			$type       = sanitize_key( (string) $this->field_property( $field, 'type' ) );
			$input_type = SiteAssure_Gravity_Forms_Safety::field_input_type( $field );
			$failed_fields[ $key ] = ( $failed_fields[ $key ] ?? true ) && $this->is_challenge_field_type( $type, $input_type );
		}

		$total = count( $failed_fields );
		return array( 'total' => $total, 'other' => $total - count( array_filter( $failed_fields ) ) );
	}

	/**
	 * Whether a Gravity Forms field requires browser challenge execution.
	 *
	 * @param string $type Field type.
	 * @param string $input_type Input type.
	 * @return bool
	 */
	private function is_challenge_field_type( $type, $input_type ) {
		$combined = strtolower( sanitize_key( $type ) . ' ' . sanitize_key( $input_type ) );
		foreach ( array( 'captcha', 'recaptcha', 'turnstile', 'hcaptcha' ) as $needle ) {
			if ( false !== strpos( $combined, $needle ) ) {
				return true;
			}
		}
		return false;
	}

	/** @return void */
	private function reset_gravity_forms_submission_state() {
		try {
			if ( class_exists( 'GFFormsModel' ) && is_callable( array( 'GFFormsModel', 'flush_current_lead' ) ) ) {
				GFFormsModel::flush_current_lead();
			}
			if ( class_exists( 'GFFormDisplay' ) && property_exists( 'GFFormDisplay', 'submission' ) ) {
				$reflection = new ReflectionClass( 'GFFormDisplay' );
				$property   = $reflection->getProperty( 'submission' );
				$property->setAccessible( true );
				$property->setValue( null, array() );
			}
		} catch ( Throwable $error ) {
			// Gravity Forms may change request-scoped internals in a future release.
		}
	}

	/** @param mixed $definition Input definition. @param string $fallback Fallback ID. @return string */
	private function input_definition_id( $definition, $fallback ) {
		if ( is_array( $definition ) && isset( $definition['id'] ) ) {
			return (string) $definition['id'];
		}
		if ( is_object( $definition ) && isset( $definition->id ) ) {
			return (string) $definition->id;
		}
		return (string) $fallback;
	}

	/** @param array $array Data. @param string $key Key. @param mixed $default Default. @return mixed */
	private function array_value( $array, $key, $default = '' ) {
		return is_array( $array ) && array_key_exists( $key, $array ) ? $array[ $key ] : $default;
	}
}
