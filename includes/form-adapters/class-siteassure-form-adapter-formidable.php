<?php
/**
 * Formidable Forms assurance adapter.
 *
 * @package SiteAssure
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/class-siteassure-formidable-registration-test.php';

class SiteAssure_Form_Adapter_Formidable extends SiteAssure_Form_Adapter_Abstract {

	/** @return string */
	public function get_id() {
		return 'formidable';
	}

	/** @return string */
	public function get_name() {
		return 'Formidable Forms';
	}

	/** @return string */
	public function get_plugin_file() {
		return 'formidable/formidable.php';
	}

	/** @return bool */
	public function is_available() {
		global $wpdb;
		return class_exists( 'FrmForm' ) || $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'frm_forms' ) ) === $wpdb->prefix . 'frm_forms';
	}

	/** @return array */
	public function get_capabilities() {
		return array(
			'inventory'            => true,
			'configuration_audit'  => true,
			'validation_check'     => false,
			'notification_handoff' => false,
			'frontend_presence'    => true,
			'passive_outcomes'     => true,
			'change_monitoring'    => true,
			'cloud_transaction'     => true,
		);
	}

	/** @return void */
	public function register() {
		add_filter( 'frm_pre_create_entry', array( $this, 'begin_real_submission' ), 1, 1 );
		add_action( 'frm_after_create_entry', array( $this, 'record_successful_submission' ), 100, 2 );
		add_filter( 'frm_success_filter', array( $this, 'record_confirmation' ), 100, 3 );
		add_action( 'frm_after_create_entry', array( $this, 'schedule_after_form_activity' ), 120, 2 );
		add_action( 'frm_after_update_entry', array( $this, 'schedule_after_form_activity' ), 120, 2 );
	}

	/** Re-register request-scoped hooks after integration callbacks are suppressed. */
	public function register_cloud_test_hooks() {
		add_filter( 'frm_pre_create_entry', array( $this, 'begin_real_submission' ), 1, 1 );
		add_action( 'frm_after_create_entry', array( $this, 'record_successful_submission' ), 100, 2 );
		add_filter( 'frm_success_filter', array( $this, 'record_confirmation' ), 100, 3 );
	}

	/** @param array $values Entry values. @return array */
	public function begin_real_submission( $values ) {
		$form_id = absint( is_array( $values ) && isset( $values['form_id'] ) ? $values['form_id'] : 0 );
		if ( ! $form_id ) {
			return $values;
		}
		if ( $this->manager->is_cloud_formidable_test_running() ) {
			$entry_key = $this->manager->record_formidable_cloud_processing_started( $form_id );
			if ( $entry_key ) {
				$values['item_key'] = $entry_key;
			}
			return $values;
		}
		$this->manager->begin_real_form_request( $this->get_id(), $form_id, $this->form_title( $form_id ) );
		return $values;
	}

	/** @param int $entry_id Entry ID. @param int $form_id Form ID. @return void */
	public function record_successful_submission( $entry_id, $form_id ) {
		$form_id  = absint( $form_id );
		$entry_id = absint( $entry_id );
		if ( ! $form_id ) {
			return;
		}
		if ( $this->manager->is_cloud_formidable_test_running() ) {
			$this->manager->record_formidable_cloud_submission_complete( $entry_id, $form_id );
			return;
		}
		$this->manager->complete_real_form_request(
			$this->get_id(),
			$form_id,
			$this->form_title( $form_id ),
			'completed',
			__( 'Formidable Forms created an entry. No WordPress mail outcome was observed during the request.', 'site-assurance' )
		);
	}

	/** @param mixed $message Confirmation. @param mixed $form Form data. @param mixed $action Action data. @return mixed */
	public function record_confirmation( $message, $form = null, $action = null ) {
		unset( $action );
		$form_id = 0;
		if ( is_object( $form ) && isset( $form->id ) ) {
			$form_id = absint( $form->id );
		} elseif ( is_array( $form ) && isset( $form['id'] ) ) {
			$form_id = absint( $form['id'] );
		}
		if ( $form_id && $this->manager->is_cloud_formidable_test_running() ) {
			$this->manager->record_formidable_cloud_confirmation( $message, $form_id );
		}
		return $message;
	}

	/** @return void */
	public function schedule_after_form_activity() {
		$this->forms_cache = null;
	}

	/** @return array */
	public function get_forms() {
		if ( is_array( $this->forms_cache ) ) {
			return $this->forms_cache;
		}
		global $wpdb;
		$forms_table = $wpdb->prefix . 'frm_forms';
		if ( ! $this->is_available() ) {
			return array();
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT id, form_key, name, status, options, created_at FROM %i WHERE COALESCE(is_template,0) = 0 AND COALESCE(parent_form_id,0) = 0 ORDER BY name ASC", $forms_table ),
			ARRAY_A
		); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( ! is_array( $rows ) ) {
			return array();
		}
		$ids = wp_list_pluck( $rows, 'id' );
		$this->manager->resolve_tracked_provider_ids( $this->get_id(), array_map( 'absint', $ids ) );
		$forms = array();
		foreach ( $rows as $row ) {
			$form_id = absint( $row['id'] );
			if ( ! $form_id ) {
				continue;
			}
			$actions       = $this->get_form_actions( $form_id );
			$email_actions = array_values( array_filter( $actions, function ( $action ) {
				return ! empty( $action['enabled'] ) && $this->is_email_action( $action );
			} ) );
			$placements    = $this->find_formidable_placements( $form_id, isset( $row['form_key'] ) ? $row['form_key'] : '' );
			$fields        = $this->get_form_fields( $form_id );
			$audit         = $this->audit_form( $row, $fields, $email_actions );
			$compatibility = $this->transaction_compatibility( $fields, $actions, $placements, $row );
			$forms[]       = $this->finalize_form(
				array(
					'id'                    => $form_id,
					'title'                 => sanitize_text_field( $row['name'] ? $row['name'] : sprintf( /* translators: %d: record ID. */ __( 'Form #%d', 'site-assurance' ), $form_id ) ),
					'form_key'              => sanitize_text_field( isset( $row['form_key'] ) ? $row['form_key'] : '' ),
					'status'                => 'published' === strtolower( (string) $row['status'] ) ? 'publish' : sanitize_key( $row['status'] ),
					'placements'            => $placements,
					'health'                => $audit['health'],
					'summary'               => $audit['summary'],
					'issues'                => $audit['issues'],
					'mail_enabled'          => ! empty( $email_actions ),
					'recipient'             => $this->email_recipient_summary( $email_actions ),
					'last_modified'         => isset( $row['created_at'] ) ? (string) $row['created_at'] : '',
					'fingerprint'           => SiteAssure_Utils::fingerprint( array( $row, $fields, $actions ) ),
					'edit_url'              => admin_url( 'admin.php?page=formidable&frm_action=edit&id=' . $form_id ),
					'challenge_source'      => array( 'fields' => $fields, 'options' => maybe_unserialize( $row['options'] ) ),
					'transaction_supported' => ! empty( $compatibility['supported'] ),
					'transaction_reason'    => isset( $compatibility['reason'] ) ? $compatibility['reason'] : '',
					'registration_validation' => ! empty( $compatibility['registration_validation'] ),
				)
			);
		}
		$this->forms_cache = $forms;
		return $forms;
	}

	/** @param string $source Source. @param bool $force Force. @return void */
	public function run_assurance( $source = 'scan', $force = false ) {
		unset( $source, $force );
		foreach ( $this->get_forms() as $form ) {
			if ( empty( $form['tracked'] ) ) {
				continue;
			}
			$runtime  = $this->manager->get_form_runtime( $form['key'] );
			$presence = $this->run_presence_check( $form );
			$now      = SiteAssure_Utils::now_mysql();
			$runtime['last_validation_check_at']   = $now;
			$runtime['validation_status']          = 'unknown';
			$runtime['validation_message']         = ! empty( $form['transaction_supported'] ) && empty( $form['registration_validation'] )
				? __( 'A separate local validation-only check is not applicable to Formidable Forms. Controlled cloud tests can submit the public form, verify temporary entry creation, and confirm its notification email.', 'site-assurance' )
				: $form['transaction_reason'];
			$runtime['last_notification_check_at'] = $now;
			$runtime['notification_status']        = ! empty( $form['mail_enabled'] ) ? 'unknown' : 'warning';
			$runtime['notification_message']       = empty( $form['mail_enabled'] )
				? __( 'No enabled Formidable email action was detected for this form.', 'site-assurance' )
				: ( ! empty( $form['transaction_supported'] )
					? __( 'Eligible email actions can be verified through controlled tests in Cloud Monitoring.', 'site-assurance' )
					: __( 'Email actions are checked during real submissions.', 'site-assurance' ) );
			$runtime = $this->manager->merge_presence_result( $form['key'], $runtime, $presence, $now );
			$this->save_runtime( $form['id'], $runtime );
		}
		$this->forms_cache = null;
	}

	/** Build a controlled browser transaction profile. */
	public function get_transaction_profile( $form_id, $form_url, $run_id, $inbox_address, $scenario = 'standard' ) {
		$form_id       = absint( $form_id );
		$form_url      = esc_url_raw( $form_url );
		$run_id        = sanitize_text_field( $run_id );
		$inbox_address = sanitize_email( $inbox_address );
		$scenario      = sanitize_key( $scenario );
		if ( ! $form_id || ! $form_url || ! $run_id || ! is_email( $inbox_address ) ) {
			return new WP_Error( 'formidable_transaction_profile', __( 'The Formidable Forms transaction profile could not be prepared.', 'site-assurance' ) );
		}
		$form = $this->form_row( $form_id );
		if ( ! $form ) {
			return new WP_Error( 'formidable_form_missing', __( 'The Formidable form no longer exists.', 'site-assurance' ) );
		}
		$fields        = $this->get_form_fields( $form_id );
		$actions       = $this->get_form_actions( $form_id );
		$placements    = $this->find_formidable_placements( $form_id, $form['form_key'] );
		$compatibility = $this->transaction_compatibility( $fields, $actions, $placements, $form );
		if ( empty( $compatibility['supported'] ) ) {
			return new WP_Error( 'formidable_transaction_unsupported', $compatibility['reason'] );
		}
		$registration_validation = ! empty( $compatibility['registration_validation'] );
		if ( $registration_validation && ! in_array( $scenario, array( 'standard', 'validation_failure' ), true ) ) {
			return new WP_Error( 'formidable_transaction_unsupported', __( 'Choose a standard controlled test or a field validation test for this registration form.', 'site-assurance' ) );
		}
		$profile_fields = array();
		foreach ( $fields as $field ) {
			$type = sanitize_key( $field['type'] );
			if ( $this->is_honeypot_field( $field ) || in_array( $type, array( 'break', 'divider', 'html', 'end_divider', 'captcha', 'rte', 'submit', 'summary' ), true ) ) {
				continue;
			}
			$field_id  = absint( $field['id'] );
			$base_name = 'item_meta[' . $field_id . ']';
			$name      = $base_name;
			$required  = ! empty( $field['required'] );
			$kind      = $this->field_kind( $type );
			$value     = $this->sample_value( $type, $inbox_address, $field );
			$values    = array();
			if ( 'checkbox' === $kind ) {
				$name   .= '[]';
				$values  = array( $value );
			}
			$selector = '[name="' . $base_name . '"], [name="' . $base_name . '[]"]';
			$fill_all = false;
			$options = isset( $field['field_options'] ) && is_array( $field['field_options'] ) ? $field['field_options'] : ( isset( $field['options'] ) && is_array( $field['options'] ) ? $field['options'] : array() );
			if ( in_array( $type, array( 'file', 'upload' ), true ) ) {
				$raw = isset( $options['ftypes'] ) ? $options['ftypes'] : ( isset( $options['allowed_extensions'] ) ? $options['allowed_extensions'] : '' );
				$extensions = preg_split( '/[\s,|]+/', strtolower( is_array( $raw ) ? implode( ',', $raw ) : (string) $raw ) );
				$raw_max_size = isset( $options['max_file_size'] ) && is_numeric( $options['max_file_size'] ) ? (float) $options['max_file_size'] : 0;
				$kind = 'file';
				$value = '';
				$name = $base_name . '[]';
				$profile_upload = array(
					'allowed_extensions' => array_values( array_slice( array_unique( array_filter( array_map( 'sanitize_key', (array) $extensions ) ) ), 0, 30 ) ),
					'allowed_mime_types' => array(), 'multiple' => ! empty( $options['multiple'] ), 'min_files' => $required ? 1 : 0,
					'max_files' => ! empty( $options['multiple'] ) ? 3 : 1,
					'max_size_bytes' => $raw_max_size > 0 ? absint( $raw_max_size <= 100 ? $raw_max_size * MB_IN_BYTES : $raw_max_size ) : null,
				);
			}
			if ( 'password' === $type || ( $registration_validation && in_array( $type, array( 'email', 'phone' ), true ) ) ) {
				// Formidable renders the confirmation control as item_meta[conf_ID]
				// for the same database field. Fill both visible controls.
				$selector .= ', [name="item_meta[conf_' . $field_id . ']"]';
				$fill_all  = true;
			}
			if ( 'name' === $type ) {
				// A Formidable Name field may render as one input or several child
				// inputs. Fill each visible child while leaving unrelated honeypots
				// and anti-spam controls untouched.
				$selector .= ', [name^="' . $base_name . '["]';
				$fill_all  = true;
			}
			$profile_fields[] = array(
				'name'     => $name,
				'selector' => $selector,
				'kind'     => $kind,
				'value'    => $value,
				'values'   => $values,
				'required' => $required,
				'fill_all' => $fill_all,
			);
			$format = isset( $options['format'] ) && is_string( $options['format'] ) ? trim( $options['format'] ) : '';
			if ( in_array( $kind, array( 'text', 'tel' ), true ) && '' !== $format && strlen( $format ) <= 240
				&& ! in_array( $format, array( 'none', 'international', 'custom' ), true ) ) {
				$format_key = '^' === $format[0] ? 'validation_pattern' : 'input_mask';
				$profile_fields[ count( $profile_fields ) - 1 ][ $format_key ] = $format;
			}
			if ( isset( $profile_upload ) ) {
				$profile_fields[ count( $profile_fields ) - 1 ]['upload'] = $profile_upload;
				unset( $profile_upload );
			}
		}
		if ( ! $profile_fields ) {
			return new WP_Error( 'formidable_transaction_no_fields', __( 'Formidable Forms did not expose any supported fields for a controlled transaction.', 'site-assurance' ) );
		}
		$form_key = sanitize_text_field( $form['form_key'] );
		return array(
			'provider'               => 'formidable_forms',
			'form_url'               => $form_url,
			'form_id'                => (string) $form_id,
			'formidable_version'      => defined( 'FRM_VERSION' ) ? (string) FRM_VERSION : '',
			'form_selector'          => '#frm_form_' . $form_id . '_container form, form#form_' . $form_key . ', form.frm-show-form:has(input[name="form_id"][value="' . $form_id . '"])',
			'submit_selector'        => '#frm_form_' . $form_id . '_container .frm_button_submit, form#form_' . $form_key . ' .frm_button_submit, form.frm-show-form:has(input[name="form_id"][value="' . $form_id . '"]) [type="submit"]',
			'ajax_enabled'           => true,
			'entry_storage_expected' => ! $registration_validation && $this->form_stores_entries( $form ),
			'registration_validation_url' => $registration_validation ? rest_url( 'site-assurance/v1/formidable-registration-validation' ) : null,
			'confirmation_type'      => 'unknown',
			'confirmation_url'       => null,
			'fields'                 => $profile_fields,
			'workflow'               => array(
				'multi_step'     => ! empty( $compatibility['multi_page'] ),
				'mode'           => ! empty( $compatibility['multi_page'] ) ? 'same_page' : 'single_page',
				'source'         => 'native',
				'implementation' => ! empty( $compatibility['multi_page'] ) ? 'formidable_page_breaks' : 'formidable_standard',
				'page_count'     => isset( $compatibility['page_count'] ) ? absint( $compatibility['page_count'] ) : 1,
			),
			'compatibility'          => array(
				'multi_page'                      => ! empty( $compatibility['multi_page'] ),
				'external_integrations_suppressed' => true,
				'add_on_actions_detected'         => false,
				'action_suppression_supported'    => true,
				'action_suppression_required'     => ! empty( $compatibility['suppressed_actions'] ),
				'configured_action_types'         => isset( $compatibility['suppressed_action_types'] ) ? $compatibility['suppressed_action_types'] : array(),
				'suppressed_action_count'         => isset( $compatibility['suppressed_actions'] ) ? count( $compatibility['suppressed_actions'] ) : 0,
				'suppressed_action_types'         => isset( $compatibility['suppressed_action_types'] ) ? $compatibility['suppressed_action_types'] : array(),
				'suppressed_actions'              => isset( $compatibility['suppressed_actions'] ) ? $compatibility['suppressed_actions'] : array(),
				'unsafe_actions_detected'         => false,
				'unsafe_action_types'             => array(),
				'user_registration_action_detected' => $registration_validation,
			),
			'antispam'               => $this->manager->get_transaction_antispam_profile( 'formidable_forms', $form_id, $form ),
		);
	}

	/** @param mixed $action Action object or array. @return bool */
	public function is_email_action( $action ) {
		$action = is_object( $action ) ? get_object_vars( $action ) : (array) $action;
		if ( isset( $action['action'] ) && ( is_array( $action['action'] ) || is_object( $action['action'] ) ) ) {
			$action = is_object( $action['action'] ) ? get_object_vars( $action['action'] ) : $action['action'];
		}
		$type = '';
		foreach ( array( 'post_excerpt', 'action_key', 'action_type', 'type', 'id_base', 'name' ) as $key ) {
			if ( isset( $action[ $key ] ) && '' !== trim( (string) $action[ $key ] ) ) {
				$type = sanitize_key( (string) $action[ $key ] );
				break;
			}
		}
		return in_array( $type, array( 'email', 'email_notification', 'send_email', 'email_confirmation', 'admin_notification', 'user_notification', 'notification_email', 'admin_email', 'user_email' ), true );
	}

	/** Return whether a Formidable action creates or registers a WordPress user. */
	private function is_user_registration_action( $action ) {
		$type       = strtolower( (string) ( isset( $action['type'] ) ? $action['type'] : '' ) );
		$normalized = preg_replace( '/[^a-z0-9]+/i', '_', $type );
		$normalized = trim( (string) $normalized, '_' );
		$known      = array(
			'register',
			'registration',
			'frm_register',
			'frm_registration',
			'frmregaction',
			'user_registration',
			'userregistration',
			'registeruser',
			'register_user',
			'user_register',
			'create_user',
			'createuser',
			'create_account',
			'createaccount',
			'account_registration',
			'register_account',
			'user_create',
			'create_wp_user',
			'wp_user_registration',
			'frm_user_registration',
		);
		if ( in_array( $normalized, $known, true ) ) {
			return true;
		}

		$signals = array( $type );
		if ( isset( $action['settings'] ) ) {
			$this->collect_scalar_signals( $action['settings'], $signals );
		}
		$haystack = strtolower( implode( ' ', array_map( 'strval', $signals ) ) );
		return (bool) preg_match( '/(?:frm[_\s-]*(?:reg|register|registration)|user[_\s-]*(?:register|registration|create)|(?:register|registration)[_\s-]*user|create[_\s-]*(?:user|account)|account[_\s-]*(?:registration|create))/i', $haystack );
	}

	/** Return whether the form itself is identifiable as a user-registration form. */
	private function is_user_registration_form( $form, $actions ) {
		$signals = array();
		foreach ( array( 'form_key', 'name', 'options' ) as $key ) {
			if ( isset( $form[ $key ] ) ) {
				if ( 'options' === $key ) {
					$this->collect_scalar_signals( maybe_unserialize( $form[ $key ] ), $signals );
				} elseif ( is_scalar( $form[ $key ] ) ) {
					$signals[] = (string) $form[ $key ];
				}
			}
		}
		foreach ( (array) $actions as $action ) {
			if ( ! empty( $action['enabled'] ) && $this->is_user_registration_action( $action ) ) {
				return true;
			}
		}
		$haystack = strtolower( implode( ' ', array_map( 'strval', $signals ) ) );
		return (bool) preg_match( '/(?:create[_\s-]*user|create[_\s-]*account|user[_\s-]*(?:register|registration)|(?:register|registration)[_\s-]*user|account[_\s-]*(?:registration|create))/i', $haystack );
	}

	/** Check the current form before allowing a prepared test to reach Formidable. */
	public function allows_cloud_submission( $form_id ) {
		$form    = $this->form_row( $form_id );
		$actions = $form ? $this->get_form_actions( $form_id ) : array();
		return $actions && ! $this->is_user_registration_form( $form, $actions );
	}

	/** @param int $form_id Form ID. @return array */
	private function form_row( $form_id ) {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( "SELECT id, form_key, name, status, options, created_at FROM {$wpdb->prefix}frm_forms WHERE id = %d LIMIT 1", absint( $form_id ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** Read the setting again for the authorized submission request. */
	public function entry_storage_enabled( $form_id ) {
		return $this->form_stores_entries( $this->form_row( $form_id ) );
	}

	private function form_stores_entries( $form ) {
		$options = (array) maybe_unserialize( $form['options'] ?? array() );
		return empty( $options['no_save'] );
	}

	/** @param int $form_id Form ID. @return string */
	private function form_title( $form_id ) {
		$row = $this->form_row( $form_id );
		return ! empty( $row['name'] ) ? sanitize_text_field( $row['name'] ) : sprintf( /* translators: %d: record ID. */ __( 'Form #%d', 'site-assurance' ), absint( $form_id ) );
	}

	/** @param int $form_id Form ID. @return array */
	private function get_form_fields( $form_id ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, field_key, name, type, required, options, field_options FROM {$wpdb->prefix}frm_fields WHERE form_id = %d ORDER BY field_order ASC, id ASC", absint( $form_id ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $rows as &$row ) {
			$row['options']       = maybe_unserialize( $row['options'] );
			$row['field_options'] = maybe_unserialize( $row['field_options'] );
		}
		unset( $row );
		return is_array( $rows ) ? $rows : array();
	}

	/** Return Formidable form actions stored as frm_form_actions posts. */
	private function get_form_actions( $form_id ) {
		$rows = array();
		if ( class_exists( 'FrmFormAction' ) && is_callable( array( 'FrmFormAction', 'get_action_for_form' ) ) ) {
			try {
				$rows = FrmFormAction::get_action_for_form( absint( $form_id ), 'all', array( 'post_status' => 'all' ) );
			} catch ( Throwable $exception ) {
				$rows = array();
			}
		}
		if ( ! is_array( $rows ) ) {
			$rows = array();
		}
		if ( ! $rows ) {
			global $wpdb;
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, post_excerpt, post_status, post_content FROM {$wpdb->posts} WHERE post_type = 'frm_form_actions' AND menu_order = %d AND post_status NOT IN ('trash','auto-draft') ORDER BY ID ASC",
					absint( $form_id )
				)
			);
		}
		$actions = array();
		foreach ( (array) $rows as $row ) {
			$row = is_object( $row ) ? get_object_vars( $row ) : (array) $row;
			$status = sanitize_key( isset( $row['post_status'] ) ? $row['post_status'] : ( isset( $row['status'] ) ? $row['status'] : '' ) );
			if ( in_array( $status, array( 'trash', 'auto-draft' ), true ) ) {
				continue;
			}
			$content = '';
			foreach ( array( 'post_content', 'settings', 'content' ) as $content_key ) {
				if ( isset( $row[ $content_key ] ) && ( is_array( $row[ $content_key ] ) || is_object( $row[ $content_key ] ) || '' !== trim( (string) $row[ $content_key ] ) ) ) {
					$content = $row[ $content_key ];
					break;
				}
			}
			$settings = $this->normalize_action_settings( $content );
			$action_type = '';
			foreach ( array( 'post_excerpt', 'action_key', 'action_type', 'type', 'id_base', 'name' ) as $type_key ) {
				if ( isset( $row[ $type_key ] ) && '' !== trim( (string) $row[ $type_key ] ) ) {
					$action_type = $row[ $type_key ];
					break;
				}
			}
			$explicit_enabled = null;
			foreach ( array( 'enabled', 'is_enabled', 'active' ) as $enabled_key ) {
				if ( array_key_exists( $enabled_key, $row ) ) {
					$explicit_enabled = ! in_array( strtolower( (string) $row[ $enabled_key ] ), array( '', '0', 'false', 'off', 'no' ), true );
					break;
				}
			}
			$enabled = null === $explicit_enabled
				? ( '' === $status || in_array( $status, array( 'publish', 'active', 'enabled', 'on', '1', 'true' ), true ) )
				: $explicit_enabled;
			$actions[] = array(
				'id'       => absint( isset( $row['ID'] ) ? $row['ID'] : 0 ),
				'type'     => sanitize_key( $action_type ),
				'enabled'  => $enabled,
				'settings' => is_array( $settings ) ? $settings : array(),
			);
		}
		return $actions;
	}

	/** @return array */
	private function audit_form( $form, $fields, $email_actions ) {
		$issues = array();
		if ( 'published' !== strtolower( (string) $form['status'] ) ) {
			$issues[] = $this->issue( 'warning', __( 'Form is not published', 'site-assurance' ), __( 'The Formidable form is not currently published.', 'site-assurance' ) );
		}
		if ( ! $email_actions ) {
			$issues[] = $this->issue( 'warning', __( 'No email action detected', 'site-assurance' ), __( 'This form does not have an enabled Formidable email action.', 'site-assurance' ) );
		}
		$health = $issues ? 'warning' : 'pass';
		return array(
			'health'  => $health,
			'summary' => $issues ? __( 'Review this Formidable form configuration.', 'site-assurance' ) : __( 'Formidable Forms configuration appears ready for monitoring.', 'site-assurance' ),
			'issues'  => $issues,
		);
	}

	/** @return array */
	private function transaction_compatibility( $fields, $actions, $placements, $form = array() ) {
		if ( ! $placements ) {
			return array( 'supported' => false, 'reason' => __( 'A public Formidable form placement is required for browser transaction testing.', 'site-assurance' ) );
		}
		if ( $this->is_user_registration_form( $form, $actions ) ) {
			$supported = $this->supports_registration_validation( $fields );
			return array(
				'supported'               => $supported,
				'registration_validation' => $supported,
				'reason'                  => $supported
					? __( 'Controlled tests can validate registration fields, save and remove a temporary entry, and check eligible Formidable notifications. Account creation is skipped.', 'site-assurance' )
					: __( 'This registration form can be monitored for visibility and real activity. Its field types or multi-page workflow are unsupported for controlled tests.', 'site-assurance' ),
			);
		}
		$enabled_email      = false;
		$suppressed_actions = array();
		foreach ( $actions as $action ) {
			if ( empty( $action['enabled'] ) ) {
				continue;
			}
			$action_type = sanitize_key( isset( $action['type'] ) ? $action['type'] : '' );
			if ( ! $action_type || $this->action_uses_automation( $action ) ) {
				return array( 'supported' => false, 'reason' => __( 'Controlled testing is unavailable because this form uses a Formidable automation action that cannot be safely suppressed during a test.', 'site-assurance' ) );
			}
			if ( $this->is_email_action( $action ) ) {
				$enabled_email = true;
				continue;
			}
			$suppressed_actions[] = $this->describe_action( $action );
		}
		$suppressed_actions = $this->unique_action_descriptors( $suppressed_actions );
		if ( ! $enabled_email ) {
			if ( $suppressed_actions ) {
				return array(
					'supported'          => false,
					'reason'             => sprintf(
						/* translators: %s: provider/action names such as Brevo or Mailchimp. */
						__( 'This form uses %s but has no enabled Formidable email action. It can be monitored for visibility and real activity, but controlled transaction testing is unavailable.', 'site-assurance' ),
						$this->action_label_list( wp_list_pluck( $suppressed_actions, 'label' ) )
					),
					'suppressed_actions' => $suppressed_actions,
				);
			}
			return array( 'supported' => false, 'reason' => __( 'An enabled Formidable email action is required for independent transaction verification. This form can still be monitored for visibility and real activity.', 'site-assurance' ) );
		}
		$unsupported      = array( 'signature', 'credit_card', 'payment', 'repeat', 'repeater', 'form', 'user_id', 'post', 'image', 'captcha', 'address', 'embed', 'lookup', 'data' );
		$page_break_count = 0;
		foreach ( $fields as $field ) {
			if ( $this->is_honeypot_field( $field ) ) {
				continue;
			}
			$type = sanitize_key( isset( $field['type'] ) ? $field['type'] : '' );
			if ( 'break' === $type ) {
				$page_break_count++;
				continue;
			}
			if ( in_array( $type, $unsupported, true ) ) {
				return array( 'supported' => false, 'reason' => sprintf( /* translators: %s: unsupported field type. */ __( 'Automated transaction testing is disabled because this Formidable form contains the %s field or workflow.', 'site-assurance' ), $type ?: __( 'unsupported', 'site-assurance' ) ) );
			}
		}
		$multi_page = $page_break_count > 0;
		return array(
			'supported'               => true,
			'multi_page'              => $multi_page,
			'page_count'              => $page_break_count + 1,
			'suppressed_action_types' => wp_list_pluck( $suppressed_actions, 'id' ),
			'suppressed_actions'       => $suppressed_actions,
			'reason'                  => $multi_page
				? __( 'This native multi-step Formidable form is eligible for controlled browser transactions.', 'site-assurance' )
				: __( 'This standard single-page Formidable form is eligible for controlled cloud transactions.', 'site-assurance' ),
		);
	}

	/** Restrict the validation endpoint to single-page forms with supported fields. */
	private function supports_registration_validation( $fields ) {
		if ( ! $fields || ! is_callable( array( 'FrmEntryValidate', 'validate' ) ) ) {
			return false;
		}
		$unsupported = array( 'break', 'file', 'upload', 'image', 'signature', 'credit_card', 'payment', 'repeat', 'repeater', 'form', 'post', 'captcha', 'address', 'embed', 'lookup', 'data' );
		foreach ( $fields as $field ) {
			if ( in_array( sanitize_key( $field['type'] ?? '' ), $unsupported, true ) ) {
				return false;
			}
		}
		return true;
	}

	/** Prepare and validate the assigned form's fields before any test entry write. */
	public function prepare_registration_test( $form_id, $encoded_fields ) {
		$form   = $this->form_row( $form_id );
		$fields = $form ? $this->get_form_fields( $form_id ) : array();
		$actions = $form ? $this->get_form_actions( $form_id ) : array();
		if ( ! $this->supports_registration_validation( $fields )
			|| 'published' !== strtolower( $form['status'] ?? '' )
			|| ! $this->is_user_registration_form( $form, $actions ) ) {
			return new WP_Error( 'formidable_registration_validation_unsupported', __( 'The current form configuration could not be validated without submitting it.', 'site-assurance' ) );
		}
		parse_str( $encoded_fields, $parsed );
		if ( array_keys( $parsed ) !== array( 'item_meta' ) || ! is_array( $parsed['item_meta'] ) ) {
			return new WP_Error( 'formidable_registration_validation_input', __( 'The browser did not supply Formidable field values for validation.', 'site-assurance' ) );
		}
		$field_ids = wp_list_pluck( $fields, 'id' );
		$item_meta = array_intersect_key( $parsed['item_meta'], array_fill_keys( $field_ids, true ) );
		if ( ! $item_meta ) {
			return new WP_Error( 'formidable_registration_validation_input', __( 'The browser did not supply values for the assigned registration form.', 'site-assurance' ) );
		}
		// The confirmation input belongs to the field with the same numeric ID.
		foreach ( $field_ids as $field_id ) {
			$confirmation = 'conf_' . $field_id;
			if ( is_string( $parsed['item_meta'][ $confirmation ] ?? null ) ) {
				$item_meta[ $confirmation ] = $parsed['item_meta'][ $confirmation ];
			}
		}
		$values = array(
			'form_id'    => $form_id,
			'form_key'   => $form['form_key'],
			'frm_action' => 'create',
			'item_meta'  => $item_meta,
		);

		$blocked_by = '';
		$diagnostic = 'unexpected_provider_result';
		$block_write = static function( $operation ) use ( &$blocked_by ) {
			$blocked_by = $blocked_by ?: $operation;
			throw new RuntimeException( 'Formidable validation attempted a write or external action.' );
		};
		$guard_query = static function( $query ) use ( $block_write ) {
			if ( ! preg_match( '/^\s*(SELECT|SHOW|DESCRIBE|EXPLAIN)\b/i', $query ) ) {
				$block_write( 'database_write' );
			}
			return $query;
		};
		$write_hooks = array( 'pre_wp_mail', 'pre_http_request', 'pre_schedule_event', 'pre_user_login', 'frm_pre_create_entry', 'frm_pre_update_entry', 'frm_skip_form_action' );
		$guards = array();
		$original_post = $_POST;
		try {
			add_filter( 'query', $guard_query, PHP_INT_MAX );
			foreach ( $write_hooks as $hook ) {
				$guards[ $hook ] = static function() use ( $block_write, $hook ) { $block_write( $hook ); };
				add_filter( $hook, $guards[ $hook ], PHP_INT_MIN );
			}
			// Formidable extensions may read posted fields directly. These scoped
			// values are exposed only during the call to the native validator.
			$_POST = wp_slash( $values );
			$errors = FrmEntryValidate::validate( $_POST, array( 'file', 'captcha' ) );
			if ( ! $blocked_by && is_array( $errors ) ) {
				$sensitive_fields = array();
				foreach ( $fields as $field ) {
					if ( in_array( sanitize_key( $field['type'] ?? '' ), array( 'password', 'user_id' ), true ) ) {
						$sensitive_fields[] = absint( $field['id'] );
					}
				}
				$automation_actions = array_filter( $actions, array( $this, 'action_uses_automation' ) );
				return array(
					'errors'             => $errors,
					'values'             => $values,
					'sensitive_fields'   => $sensitive_fields,
					'automation_actions' => array_map( 'absint', wp_list_pluck( $automation_actions, 'id' ) ),
				);
			}
		} catch ( Throwable $error ) {
			$diagnostic = 'provider_exception';
		} finally {
			$_POST = $original_post;
			remove_filter( 'query', $guard_query, PHP_INT_MAX );
			foreach ( $guards as $hook => $guard ) {
				remove_filter( $hook, $guard, PHP_INT_MIN );
			}
		}
		return new WP_Error( 'formidable_registration_validation_unavailable', __( 'Formidable could not finish the read-only registration field check.', 'site-assurance' ), array( 'diagnostic' => $blocked_by ?: $diagnostic ) );
	}

	/** Normalize one Formidable action into a privacy-safe runtime descriptor. */
	public function describe_action( $action ) {
		$row = is_object( $action ) ? get_object_vars( $action ) : (array) $action;
		if ( isset( $row['action'] ) && ( is_array( $row['action'] ) || is_object( $row['action'] ) ) ) {
			$row = is_object( $row['action'] ) ? get_object_vars( $row['action'] ) : $row['action'];
		}
		$type = '';
		foreach ( array( 'post_excerpt', 'action_key', 'action_type', 'type', 'id_base', 'name' ) as $key ) {
			if ( isset( $row[ $key ] ) && '' !== trim( (string) $row[ $key ] ) ) {
				$type = sanitize_key( (string) $row[ $key ] );
				break;
			}
		}
		$numeric_id = absint( isset( $row['ID'] ) ? $row['ID'] : ( isset( $row['id'] ) ? $row['id'] : 0 ) );
		$id = $type ? $type : ( $numeric_id ? 'action-' . $numeric_id : 'unknown' );
		$category = $this->action_category( $type );
		$label = 'email_optin' === $category ? $this->optin_provider_label( $type ) : '';
		if ( ! $label ) {
			$label = $this->action_label( $type );
		}
		return array(
			'id'       => $id,
			'label'    => wp_html_excerpt( $label ? $label : __( 'Email opt-in', 'site-assurance' ), 100, '…' ),
			'category' => $category,
		);
	}

	/** Resolve common Formidable add-on action names. */
	private function action_label( $type ) {
		$provider_label = $this->optin_provider_label( $type );
		if ( $provider_label ) {
			return $provider_label;
		}
		$labels = array(
			'email'            => 'Email Notification',
			'email_notification' => 'Email Notification',
			'webhook'          => 'Webhook',
			'zapier'           => 'Zapier',
		);
		$type = sanitize_key( (string) $type );
		if ( isset( $labels[ $type ] ) ) {
			return $labels[ $type ];
		}
		$humanized = trim( ucwords( str_replace( array( '-', '_' ), ' ', $type ) ) );
		return $humanized ? $humanized : __( 'Email opt-in', 'site-assurance' );
	}

	/** Classify known Formidable mailing-list actions for provider-aware results. */
	private function action_category( $type ) {
		$type = sanitize_key( (string) $type );
		if ( $this->is_email_action( array( 'type' => $type ) ) ) {
			return 'email';
		}
		return $this->optin_provider_label( $type ) ? 'email_optin' : 'external';
	}

	/** Resolve common provider IDs even when an add-on prefixes its action key. */
	private function optin_provider_label( $type ) {
		$compact = preg_replace( '/[^a-z0-9]+/', '', strtolower( (string) $type ) );
		$providers = array(
			'activecampaign'  => 'ActiveCampaign',
			'aweber'          => 'AWeber',
			'brevo'           => 'Brevo',
			'sendinblue'      => 'Brevo',
			'campaignmonitor' => 'Campaign Monitor',
			'constantcontact' => 'Constant Contact',
			'convertkit'      => 'Kit',
			'getresponse'     => 'GetResponse',
			'hubspot'         => 'HubSpot',
			'madmimi'         => 'Mad Mimi',
			'mailchimp'       => 'Mailchimp',
			'mailerlite'      => 'MailerLite',
			'mailpoet'        => 'MailPoet',
		);
		foreach ( $providers as $provider_id => $label ) {
			if ( $compact && false !== strpos( $compact, $provider_id ) ) {
				return $label;
			}
		}
		return '';
	}

	/** De-duplicate action descriptors by stable type/ID. */
	private function unique_action_descriptors( $actions ) {
		$unique = array();
		foreach ( (array) $actions as $action ) {
			$id = isset( $action['id'] ) ? sanitize_key( $action['id'] ) : '';
			if ( $id && ! isset( $unique[ $id ] ) ) {
				$unique[ $id ] = $action;
			}
		}
		return array_values( array_slice( $unique, 0, 50, true ) );
	}

	/** Format provider labels for transaction eligibility messaging. */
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

	/** Return whether a Formidable action uses delayed automation processing. */
	private function action_uses_automation( $action ) {
		$type = strtolower( (string) ( isset( $action['type'] ) ? $action['type'] : '' ) );
		if ( false !== strpos( $type, 'automation' ) || false !== strpos( $type, 'autoresponder' ) ) {
			return true;
		}
		return isset( $action['settings'] ) && $this->has_active_automation_setting( $action['settings'] );
	}

	/** Recursively detect a configured automation/autoresponder setting. */
	private function has_active_automation_setting( $value, $parent_key = '' ) {
		$key_is_automation = false !== strpos( strtolower( (string) $parent_key ), 'automation' ) || false !== strpos( strtolower( (string) $parent_key ), 'autoresponder' );
		if ( is_array( $value ) ) {
			if ( $key_is_automation && ! empty( $value ) ) {
				return true;
			}
			foreach ( $value as $nested_key => $nested_value ) {
				if ( $this->has_active_automation_setting( $nested_value, (string) $nested_key ) ) {
					return true;
				}
			}
			return false;
		}
		return $key_is_automation && ! empty( $value ) && '0' !== (string) $value;
	}

	/** Return whether a Formidable field is an empty anti-spam trap. */
	private function is_honeypot_field( $field ) {
		$signals = array(
			isset( $field['field_key'] ) ? $field['field_key'] : '',
			isset( $field['name'] ) ? $field['name'] : '',
		);
		foreach ( array( 'options', 'field_options' ) as $key ) {
			if ( isset( $field[ $key ] ) ) {
				$this->collect_scalar_signals( $field[ $key ], $signals );
			}
		}
		$haystack = strtolower( implode( ' ', array_map( 'strval', $signals ) ) );
		foreach ( array( 'frm_verify', 'honeypot', 'maspik-field', 'leave this field empty', 'leave this field blank' ) as $marker ) {
			if ( false !== strpos( $haystack, $marker ) ) {
				return true;
			}
		}
		return false;
	}

	/** Collect scalar values from nested field options for compatibility checks. */
	private function collect_scalar_signals( $value, &$signals ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $nested_key => $nested_value ) {
				if ( is_scalar( $nested_key ) ) {
					$signals[] = (string) $nested_key;
				}
				$this->collect_scalar_signals( $nested_value, $signals );
			}
			return;
		}
		if ( is_scalar( $value ) ) {
			$signals[] = (string) $value;
		}
	}

	/** @return array */
	private function find_formidable_placements( $form_id, $form_key = '' ) {
		$id  = preg_quote( (string) absint( $form_id ), '/' );
		$key = preg_quote( (string) $form_key, '/' );
		$placements = $this->find_placements(
			array( '[formidable', 'frm_form_' ),
			function ( $content ) use ( $id, $key ) {
				return (bool) preg_match( '/\[formidable[^\]]*\bid=["\']?' . $id . '(?:["\'\s\]]|$)/i', $content )
					|| ( $key && (bool) preg_match( '/\[formidable[^\]]*\bid=["\']?' . $key . '(?:["\'\s\]]|$)/i', $content ) );
			}
		);
		$placements = $this->manager->merge_rendered_form_placements( 'formidable', $form_id, $placements );
		if ( $form_key ) {
			$placements = array_merge( $placements, $this->manager->merge_rendered_form_placements( 'formidable', $form_key, array() ) );
		}
		$unique = array();
		foreach ( $placements as $placement ) {
			$key = ! empty( $placement['id'] ) ? 'id:' . absint( $placement['id'] ) : 'url:' . strtolower( untrailingslashit( (string) $placement['url'] ) );
			$unique[ $key ] = $placement;
		}
		return array_values( $unique );
	}

	/** @return array */
	public function run_presence_check( $form ) {
		$url = '';
		foreach ( (array) $form['placements'] as $placement ) {
			if ( empty( $placement['is_template'] ) && ! empty( $placement['url'] ) ) {
				$url = $placement['url'];
				break;
			}
		}
		if ( ! $url ) {
			return array( 'status' => 'unknown', 'message' => __( 'A public Formidable form placement was not detected.', 'site-assurance' ), 'url' => '' );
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
		$form_id = absint( $form['id'] );
		$present = preg_match( '/(?:id=["\']frm_form_' . $form_id . '_container["\']|name=["\']form_id["\'][^>]*value=["\']' . $form_id . '["\']|value=["\']' . $form_id . '["\'][^>]*name=["\']form_id["\'])/i', $body );
		return $present
			? array( 'status' => 'pass', 'message' => __( 'The expected Formidable form is present in the live page response.', 'site-assurance' ), 'url' => $url )
			: array( 'status' => 'critical', 'message' => __( 'The detected page loaded, but the expected Formidable form was not found.', 'site-assurance' ), 'url' => $url );
	}

	/**
	 * Normalize Formidable action settings from API and direct-database formats.
	 *
	 * FrmFormAction::get_action_for_form() returns post_content as a decoded
	 * array, while the database fallback returns the stored JSON string.
	 *
	 * @param mixed $content Raw action settings.
	 * @return array
	 */
	private function normalize_action_settings( $content ) {
		if ( is_object( $content ) ) {
			$content = get_object_vars( $content );
		}
		if ( is_array( $content ) ) {
			return $content;
		}
		if ( ! is_string( $content ) || '' === trim( $content ) ) {
			return array();
		}

		$settings = json_decode( $content, true );
		if ( is_array( $settings ) ) {
			return $settings;
		}

		$settings = maybe_unserialize( $content );
		if ( is_object( $settings ) ) {
			$settings = get_object_vars( $settings );
		}
		return is_array( $settings ) ? $settings : array();
	}

	/** @return string */
	private function email_recipient_summary( $actions ) {
		$recipients = array();
		foreach ( $actions as $action ) {
			$settings = isset( $action['settings'] ) ? $this->normalize_action_settings( $action['settings'] ) : array();
			foreach ( array( 'email_to', 'to' ) as $key ) {
				if ( ! array_key_exists( $key, $settings ) ) {
					continue;
				}
				$recipients = array_merge( $recipients, $this->normalize_recipient_values( $settings[ $key ] ) );
			}
		}
		return implode( ', ', array_values( array_unique( array_filter( $recipients ) ) ) );
	}

	/**
	 * Flatten one Formidable recipient setting for compact local display.
	 *
	 * Static addresses and Formidable shortcodes are retained. Nested arrays are
	 * supported because add-ons and older releases may store recipient values in
	 * slightly different shapes.
	 *
	 * @param mixed $value Recipient value.
	 * @return array
	 */
	private function normalize_recipient_values( $value ) {
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( is_array( $value ) ) {
			$values = array();
			foreach ( $value as $item ) {
				$values = array_merge( $values, $this->normalize_recipient_values( $item ) );
			}
			return $values;
		}
		if ( ! is_scalar( $value ) ) {
			return array();
		}

		$value = trim( sanitize_text_field( (string) $value ) );
		if ( '' === $value ) {
			return array();
		}

		$parts = preg_split( '/[\r\n;,]+/', $value );
		return array_values(
			array_filter(
				array_map(
					function ( $part ) {
						return trim( sanitize_text_field( $part ) );
					},
					is_array( $parts ) ? $parts : array( $value )
				)
			)
		);
	}

	/** @return string */
	private function field_kind( $type ) {
		if ( in_array( $type, array( 'file', 'upload' ), true ) ) return 'file';
		if ( in_array( $type, array( 'textarea', 'rte' ), true ) ) return 'textarea';
		if ( in_array( $type, array( 'email' ), true ) ) return 'email';
		if ( in_array( $type, array( 'phone' ), true ) ) return 'tel';
		if ( in_array( $type, array( 'number', 'scale', 'range' ), true ) ) return 'number';
		if ( in_array( $type, array( 'url', 'website' ), true ) ) return 'url';
		if ( 'date' === $type ) return 'date';
		if ( 'time' === $type ) return 'time';
		if ( in_array( $type, array( 'select', 'dropdown' ), true ) ) return 'select';
		if ( 'radio' === $type ) return 'radio';
		if ( in_array( $type, array( 'checkbox', 'toggle' ), true ) ) return 'checkbox';
		if ( 'hidden' === $type ) return 'hidden';
		return 'text';
	}

	/** @return string */
	private function sample_value( $type, $inbox, $field ) {
		$options = isset( $field['options'] ) && is_array( $field['options'] ) ? $field['options'] : array();
		if ( in_array( $type, array( 'select', 'dropdown', 'radio', 'checkbox', 'toggle' ), true ) ) {
			foreach ( $options as $option ) {
				if ( is_array( $option ) ) {
					if ( ! empty( $option['placeholder'] ) || ! empty( $option['is_placeholder'] ) || ! empty( $option['disabled'] ) || ! empty( $option['is_disabled'] ) || ! empty( $option['data-placeholder'] ) ) {
						continue;
					}
					$value = array_key_exists( 'value', $option ) ? (string) $option['value'] : ( isset( $option['label'] ) ? (string) $option['label'] : (string) reset( $option ) );
				} elseif ( is_scalar( $option ) ) {
					$value = (string) $option;
				} else {
					continue;
				}
				$value = trim( $value );
				if ( '' !== $value ) return $value;
			}
			return '1';
		}
		switch ( $type ) {
			case 'email': return $inbox;
			case 'phone': return '4165550142';
			case 'number': case 'scale': case 'range': return '1';
			case 'url': case 'website': return home_url( '/' );
			case 'date': return wp_date( 'Y-m-d' );
			case 'time': return '10:00';
			case 'textarea': case 'rte': return __( 'Authorized SiteAssure transaction test.', 'site-assurance' );
			default: return 'SiteAssure';
		}
	}
}
