<?php
/**
 * Ninja Forms discovery and controlled submissions.
 *
 * @package SiteAssure
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SiteAssure_Form_Adapter_Ninja_Forms extends SiteAssure_Form_Adapter_Abstract {

	public function get_id() {
		return 'ninjaforms';
	}

	public function get_name() {
		return 'Ninja Forms';
	}

	public function get_plugin_file() {
		return 'ninja-forms/ninja-forms.php';
	}

	public function is_available() {
		return function_exists( 'Ninja_Forms' );
	}

	public function get_capabilities() {
		return parent::get_capabilities() + array( 'cloud_transaction' => true );
	}

	public function register() {
		add_action( 'ninja_forms_after_submission', array( $this, 'observe_real_submission' ), 100 );
	}

	public static function form_selector( $id ) {
		return '#nf-form-' . $id . '-cont, [id^="nf-form-' . $id . '_"][id$="-cont"]';
	}

	public static function submit_selector() {
		return '.submit-container input, .submit-container button';
	}

	public function get_forms() {
		if ( null !== $this->forms_cache ) {
			return $this->forms_cache;
		}
		$this->forms_cache = array();
		foreach ( Ninja_Forms()->form()->get_forms() as $listed_form ) {
			$id = absint( $listed_form->get_id() );
			if ( ! $id ) {
				continue;
			}
			$form       = Ninja_Forms()->form( $id );
			$model      = $form->get();
			$actions    = $this->actions( $form );
			$placements = $this->find_placements(
				array( '[ninja_form', 'wp:ninja-forms/form' ),
				static function ( $content ) use ( $id ) {
					if ( preg_match( '/\[ninja_form\b[^\]]*\bid\s*=\s*["\']?' . $id . '(?!\d)[^\]]*\]/i', $content ) ) {
						return true;
					}
					foreach ( parse_blocks( $content ) as $block ) {
						if ( self::block_contains_form( $block, $id ) ) {
							return true;
						}
					}
					return false;
				}
			);
			$placements = $this->manager->merge_rendered_form_placements( $this->get_id(), $id, $placements );
			$emails     = array_values( array_filter( $actions, static function ( $action ) {
				return 'email' === $action['type'];
			} ) );
			$reason     = $this->configuration_limitation( $model, $form, $actions );
			$this->forms_cache[] = $this->finalize_form(
				array(
					'id'                    => $id,
					'title'                 => sanitize_text_field( $model->get_setting( 'title' ) ),
					'status'                => 'publish',
					'placements'            => $placements,
					'mail_enabled'          => (bool) $emails,
					'health'                => $emails ? 'pass' : 'warning',
					'summary'               => $emails ? __( 'An enabled Ninja Forms email action was found.', 'site-assurance' ) : __( 'No enabled Ninja Forms email action was found.', 'site-assurance' ),
					'fingerprint'           => SiteAssure_Utils::fingerprint( array( $model->get_settings(), $actions, array_map( static function ( $field ) { return $field->get_settings(); }, $form->get_fields() ) ) ),
					'edit_url'              => admin_url( 'admin.php?page=ninja-forms&form_id=' . $id ),
					'transaction_supported' => ! $reason,
					'transaction_reason'    => $reason,
					'transaction_excluded_actions' => array_values( array_unique( array_column( $this->excluded_actions( $actions ), 'type' ) ) ),
				)
			);
		}
		return $this->forms_cache;
	}

	private static function block_contains_form( $block, $id ) {
		$attributes = $block['attrs'] ?? array();
		if ( 'ninja-forms/form' === ( $block['blockName'] ?? '' ) && $id === absint( $attributes['formID'] ?? $attributes['formId'] ?? $attributes['form_id'] ?? 0 ) ) {
			return true;
		}
		foreach ( $block['innerBlocks'] ?? array() as $child ) {
			if ( self::block_contains_form( $child, $id ) ) {
				return true;
			}
		}
		return false;
	}

	private function actions( $form ) {
		$actions = array();
		foreach ( $form->get_actions() as $action ) {
			if ( $action->get_setting( 'active' ) ) {
				$actions[] = array(
					'id'   => sanitize_key( $action->get_setting( 'type' ) ),
					'label' => wp_html_excerpt( sanitize_text_field( $action->get_setting( 'label' ) ?: $action->get_setting( 'type' ) ), 100, '' ),
					'type' => sanitize_key( $action->get_setting( 'type' ) ),
				);
			}
		}
		return $actions;
	}

	private function excluded_actions( $actions ) {
		$excluded = array();
		foreach ( $actions as $action ) {
			if ( ! in_array( $action['type'], array( 'email', 'successmessage', 'akismet' ), true ) ) {
				$excluded[ $action['id'] ] = $action;
			}
		}
		return array_values( $excluded );
	}

	private function configuration_limitation( $model, $form, $actions ) {
		if ( ! $model->get_id() ) {
			return __( 'This Ninja Forms form could not be loaded.', 'site-assurance' );
		}
		// Use the same fully loaded form model as rendering and transaction preparation.
		$settings = $model->get_settings();
		if ( filter_var( $settings['logged_in'] ?? false, FILTER_VALIDATE_BOOLEAN ) ) {
			return __( 'This Ninja Forms form requires visitors to log in.', 'site-assurance' );
		}
		$limit = $settings['sub_limit_number'] ?? null;
		if ( is_numeric( $limit ) && (float) $limit > 0 ) {
			return __( 'This Ninja Forms form has a submission limit.', 'site-assurance' );
		}
		$types = array_column( $actions, 'type' );
		if ( ! in_array( 'email', $types, true ) ) {
			return __( 'An enabled Ninja Forms email action is required to verify delivery.', 'site-assurance' );
		}
		if ( count( $actions ) > 50 ) {
			return __( 'This Ninja Forms form has too many actions for a controlled test.', 'site-assurance' );
		}
		foreach ( $form->get_fields() as $field ) {
			$type = (string) $field->get_setting( 'type' );
			if ( in_array( $type, array( 'turnstile', 'hcaptcha' ), true ) ) {
				return __( 'This Ninja Forms form uses Turnstile or hCaptcha, which is not supported for controlled submissions yet.', 'site-assurance' );
			}
			if ( in_array( $type, array( 'repeater', 'repeater-fieldset' ), true ) ) {
				return __( 'This Ninja Forms form uses repeating fields, which are not supported for controlled submissions yet.', 'site-assurance' );
			}
			if ( 'file_upload' === $type && ! $this->upload_configuration_supported( $field ) ) {
				return __( 'Controlled Ninja Forms uploads require a compatible File Uploads add-on with standard local storage and no Media Library promotion.', 'site-assurance' );
			}
		}
		return '';
	}

	public function get_transaction_profile( $id, $url, $inbox ) {
		if ( ! $this->is_available() ) {
			return new WP_Error( 'ninja_transaction_unavailable', __( 'Ninja Forms is unavailable.', 'site-assurance' ) );
		}
		$form    = Ninja_Forms()->form( $id );
		$model   = $form->get();
		$actions = $this->actions( $form );
		$reason  = $this->configuration_limitation( $model, $form, $actions );
		if ( $reason ) {
			return new WP_Error( 'ninja_transaction_unavailable', $reason );
		}
		$fields = array_values( array_filter( array_map( function ( $field ) use ( $inbox ) {
			return $this->transaction_field( $field, $inbox );
		}, $form->get_fields() ) ) );
		if ( ! $fields || count( $fields ) > 100 ) {
			return new WP_Error( 'ninja_transaction_unavailable', __( 'No suitable Ninja Forms inputs were found for a controlled test.', 'site-assurance' ) );
		}
		$actions_excluded = $this->excluded_actions( $actions );
		$parts = $model->get_setting( 'formContentData' );
		$page_count = is_array( $parts ) && isset( $parts[0]['formContentData'] ) ? min( 50, max( 1, count( $parts ) ) ) : 1;
		return array(
			'provider'               => 'ninja_forms',
			'form_id'                => (string) $id,
			'form_url'               => $url,
			'ajax_url'               => esc_url_raw( admin_url( 'admin-ajax.php' ) ),
			'form_selector'          => self::form_selector( $id ),
			'submit_selector'        => self::submit_selector(),
			'ajax_enabled'           => true,
			'entry_storage_expected' => false,
			'fields'                 => $fields,
			'workflow'               => array( 'multi_step' => $page_count > 1, 'mode' => $page_count > 1 ? 'same_page' : 'single_page', 'source' => 'native', 'implementation' => 'ninja_forms_standard', 'page_count' => $page_count ),
			'compatibility'          => array(
				'external_integrations_suppressed' => true,
				'action_suppression_supported'    => true,
				'action_suppression_required'     => true,
				'configured_action_types'         => array_values( array_unique( array_column( $actions, 'type' ) ) ),
				'suppressed_actions'               => $actions_excluded,
				'suppressed_action_count'          => count( $actions_excluded ),
				'suppressed_action_types'          => array_values( array_unique( array_column( $actions_excluded, 'type' ) ) ),
			),
			'antispam' => $this->manager->get_transaction_antispam_profile( 'ninja_forms', $id ),
		);
	}

	private function transaction_field( $model, $inbox ) {
		$id    = absint( $model->get_id() );
		$type  = $model->get_setting( 'type' );
		$input = '#nf-field-' . $id . ', [id^="nf-field-' . $id . '_"]';
		$field = array( 'name' => 'nf-field-' . $id, 'selector' => $input, 'kind' => 'text', 'value' => 'SiteAssure test', 'required' => (bool) $model->get_setting( 'required' ) );
		$values = array(
			'textbox' => 'SiteAssure test', 'firstname' => 'SiteAssure', 'lastname' => 'Test', 'city' => 'Ottawa',
			'address' => '100 Main Street', 'zip' => 'K1A 0B1', 'password' => 'SiteAssure-Test$2026',
			'passwordconfirm' => 'SiteAssure-Test$2026',
		);
		$kinds = array(
			'email' => array( 'email', $inbox ), 'emailconfirm' => array( 'email', $inbox ),
			'phone' => array( 'tel', '6135550100' ), 'textarea' => array( 'textarea', 'SiteAssure controlled form test.' ),
			'number' => array( 'number', (string) $model->get_setting( 'num_min', 1 ) ), 'date' => array( 'date', gmdate( 'Y-m-d' ) ),
			'listselect' => array( 'select', '' ), 'listmultiselect' => array( 'select', '' ),
			'listcountry' => array( 'select', '' ), 'liststate' => array( 'select', '' ),
			'listradio' => array( 'radio', '' ), 'listcheckbox' => array( 'checkbox', '' ), 'checkbox' => array( 'checkbox', '' ),
		);
		if ( 'file_upload' === $type ) {
			$field['kind']     = 'file';
			$field['value']    = '';
			$field['selector'] = '#nf-field-' . $id . '-container input[type="file"], [id^="nf-field-' . $id . '_"][id$="-container"] input[type="file"]';
			$extensions = preg_split( '/[\s,|]+/', strtolower( (string) $model->get_setting( 'upload_types', '' ) ), -1, PREG_SPLIT_NO_EMPTY );
			$field['upload'] = array(
				'allowed_extensions' => array_slice( array_values( array_unique( array_map( 'sanitize_key', $extensions ) ) ), 0, 30 ),
				'allowed_mime_types'  => array(),
				'multiple'            => false,
				'min_files'           => $field['required'] ? 1 : 0,
				'max_files'           => 1,
				'max_size_bytes'      => (float) $model->get_setting( 'max_file_size' ) > 0 ? (int) ( (float) $model->get_setting( 'max_file_size' ) * MB_IN_BYTES ) : null,
			);
			return $field;
		}
		if ( isset( $values[ $type ] ) ) {
			$field['value'] = $values[ $type ];
			return $field;
		}
		if ( ! isset( $kinds[ $type ] ) ) {
			return null;
		}
		list( $field['kind'], $field['value'] ) = $kinds[ $type ];
		if ( in_array( $type, array( 'listradio', 'listcheckbox' ), true ) ) {
			$field['selector'] = '#nf-field-' . $id . '-container input[type="' . $field['kind'] . '"], [id^="nf-field-' . $id . '_"][id$="-container"] input[type="' . $field['kind'] . '"]';
		}
		return $field;
	}

	public function run_presence_check( $form ) {
		foreach ( $form['placements'] as $placement ) {
			$url = $placement['url'] ?? '';
			if ( ! $url || ! empty( $placement['is_template'] ) ) {
				continue;
			}
			$response = $this->fetch_presence_response( $url );
			if ( is_wp_error( $response ) ) {
				return $this->manager->presence_request_failure( $url, $response );
			}
			$code = wp_remote_retrieve_response_code( $response );
			if ( $code < 200 || $code >= 300 ) {
				return $this->manager->cloud_authoritative_presence_result( $form['key'], $url, $code )
					?: $this->manager->presence_request_failure( $url, sprintf( /* translators: %d: HTTP status. */ __( 'The detected form page returned HTTP %d.', 'site-assurance' ), $code ), $code );
			}
			$body    = (string) wp_remote_retrieve_body( $response );
			$present = preg_match( '/\bid\s*=\s*["\']nf-form-' . absint( $form['id'] ) . '(?:_\d+)?-cont["\']/i', $body );
			return array(
				'status'  => $present ? 'pass' : 'critical',
				'message' => $present ? __( 'The expected Ninja Forms form is present.', 'site-assurance' ) : __( 'The page loaded but the expected Ninja Forms form was missing.', 'site-assurance' ),
				'url'     => $url,
				'body'    => $body,
			);
		}
		return array( 'status' => 'unknown', 'message' => __( 'A public placement was not detected.', 'site-assurance' ), 'url' => '' );
	}

	public function run_assurance( $source = 'scan', $force = false ) {
		foreach ( $this->get_forms() as $form ) {
			if ( ! $form['tracked'] ) {
				continue;
			}
			$runtime = $this->manager->get_form_runtime( $form['key'] );
			$this->save_runtime( $form['id'], $this->manager->merge_presence_result( $form['key'], $runtime, $this->run_presence_check( $form ) ) );
		}
	}

	public function observe_real_submission( $data ) {
		$id = absint( $data['form_id'] ?? 0 );
		if ( $id && empty( $data['errors'] ) && $this->manager->is_form_tracked( $this->get_id(), $id ) ) {
			$this->manager->complete_real_form_request( $this->get_id(), $id, sanitize_text_field( $data['settings']['title'] ?? '' ), 'submitted', __( 'Ninja Forms processed a real submission.', 'site-assurance' ) );
		}
	}

	private function upload_configuration_supported( $field ) {
		return function_exists( 'NF_File_Uploads' ) && is_callable( array( 'NF_FU_Fields_Upload', 'roll_back_promoted_uploads' ) )
			&& ! NF_File_Uploads()->controllers->settings->custom_upload_dir()
			&& ! in_array( $field->get_setting( 'media_library' ), array( 1, '1', true ), true )
			&& ! $field->get_setting( 'upload_rename' );
	}

	/** Restrict a native upload to a generated fixture and this run's directory. */
	public function authorize_upload( $context, $field_id, $files ) {
		$form  = Ninja_Forms()->form( absint( $context['form_id'] ) );
		$field = $form->get_field( $field_id );
		if ( absint( $field->get_id() ) !== $field_id || ! isset( $form->get_fields()[ $field_id ] ) || 'file_upload' !== $field->get_setting( 'type' ) || ! $this->upload_configuration_supported( $field ) ) {
			return false;
		}
		if ( 1 !== count( $files ) ) {
			return false;
		}
		$file = reset( $files );
		$names = (array) ( $file['name'] ?? array() );
		$sizes = (array) ( $file['size'] ?? array() );
		$tmp   = (array) ( $file['tmp_name'] ?? array() );
		if ( 1 !== count( $names ) || 1 !== count( $sizes ) || 1 !== count( $tmp ) || ! is_string( reset( $names ) )
			|| ! preg_match( '/^siteassure-test[-a-z0-9_]*\.(?:pdf|png|jpe?g|txt|csv|doc)$/iD', reset( $names ) )
			|| absint( reset( $sizes ) ) < 1 || absint( reset( $sizes ) ) > 524288 || ! is_uploaded_file( reset( $tmp ) ) ) {
			return false;
		}
		return (bool) $this->isolate_upload_directory( $context, true );
	}

	private function isolate_upload_directory( $context, $create ) {
		$uploads = wp_get_upload_dir();
		$root = trailingslashit( $uploads['basedir'] ) . 'ninja-forms/tmp/siteassure-' . hash_hmac( 'sha256', $context['run_id'], wp_salt( 'nonce' ) );
		if ( ! empty( $uploads['error'] ) || ! $uploads['basedir'] || ( $create && ! wp_mkdir_p( $root ) ) || is_link( $root ) ) {
			return '';
		}
		add_filter( 'ninja_forms_uploads_tmp_dir', static function () use ( $root ) { return $root; }, PHP_INT_MAX );
		// Scope both the temporary and promotion paths, including cached native paths.
		add_filter( 'ninja_forms_uploads_dir', static function () use ( $root ) { return $root; }, PHP_INT_MAX );
		return $root;
	}

	/** Omit native reCAPTCHA only from an authenticated test page or submission. */
	private function isolate_recaptcha( $id ) {
		$filter = function ( $fields, $form_id ) use ( $id ) {
			if ( $id !== absint( $form_id ) ) {
				return $fields;
			}
			foreach ( $fields as $key => $field ) {
				$type = is_object( $field ) ? $field->get_setting( 'type' ) : ( $field['type'] ?? ( $field['settings']['type'] ?? '' ) );
				if ( in_array( $type, array( 'recaptcha', 'recaptcha_v3' ), true ) ) {
					unset( $fields[ $key ] );
					$this->manager->record_ninja_captcha_bypass( $id );
				}
			}
			return $fields;
		};
		add_filter( 'ninja_forms_get_fields', $filter, PHP_INT_MAX, 2 );
		// reCAPTCHA v3 injects its field after native form fields have been loaded.
		add_filter( 'ninja_forms_display_fields', $filter, PHP_INT_MAX, 2 );
	}

	/** Called only after the cloud client verifies an unconsumed render proof. */
	public function arm_render( $context ) {
		$id = absint( $context['form_id'] ?? 0 );
		$form = Ninja_Forms()->form( $id );
		if ( ! $id || $this->configuration_limitation( $form->get(), $form, $this->actions( $form ) ) ) {
			return false;
		}
		$this->isolate_recaptcha( $id );
		return true;
	}

	/** Install request-local guards before the native AJAX handler starts. */
	public function arm_submission( $context, $request ) {
		$id      = absint( $context['form_id'] );
		$form    = Ninja_Forms()->form( $id );
		$actions = $this->actions( $form );
		if ( $this->configuration_limitation( $form->get(), $form, $actions ) || ! empty( $request['extra']['saveProgress'] ) || ! empty( $request['settings']['is_preview'] ) ) {
			return false;
		}
		$root = $this->isolate_upload_directory( $context, false );
		foreach ( $request['fields'] as $field ) {
			foreach ( $field['files'] ?? array() as $file ) {
				$name = $file['tmp_name'] ?? '';
				if ( ! $root || ! is_string( $name ) || ! preg_match( '/^[a-z0-9_.-]{1,190}$/iD', $name ) || '.' === $name || '..' === $name
					|| ! is_file( $root . '/' . $name ) || is_link( $root . '/' . $name ) ) {
					return false;
				}
			}
		}
		$this->isolate_recaptcha( $id );
		$excluded = $this->excluded_actions( $actions );
		// Only these core actions may reach the dispatcher. Conditional logic still
		// decides whether each remaining action runs.
		add_filter( 'ninja_forms_submission_actions', static function ( $configured ) {
			return array_values( array_filter( $configured, static function ( $action ) {
				return in_array( $action['settings']['type'] ?? '', array( 'email', 'successmessage', 'akismet' ), true );
			} ) );
		}, PHP_INT_MAX );
		add_filter( 'ninja_forms_run_action_settings', static function ( $settings, $form_id ) use ( $id, $context ) {
			if ( $id !== absint( $form_id ) || ! in_array( $settings['type'] ?? '', array( 'email', 'successmessage', 'akismet' ), true ) ) {
				$settings['active'] = false;
			} elseif ( 'successmessage' === $settings['type'] ) {
				$settings['success_msg'] = __( 'Controlled form submission received.', 'site-assurance' );
			} elseif ( 'email' === $settings['type'] ) {
				$settings['to']  = $context['inbox_address'];
				$settings['cc']  = '';
				$settings['bcc'] = '';
				$settings['attach_csv'] = false;
				$settings['email_attach_csv'] = false;
			}
			return $settings;
		}, PHP_INT_MAX, 2 );
		// Keep native promotions eligible for rollback even when the email action succeeds.
		add_filter( 'ninja_forms_uploads_check_only_actions', static function () { return array( 'email', 'successmessage', 'akismet' ); }, PHP_INT_MAX );
		remove_all_filters( 'ninja_forms_action_email_send' );
		remove_all_actions( 'ninja_forms_after_submission' );
		add_action( 'ninja_forms_after_submission', function ( $data ) use ( $id, $excluded, $root ) {
			$promoted = array();
			foreach ( $data['fields'] ?? array() as $field ) {
				foreach ( $field['files'] ?? array() as $file ) {
					$path = $file['data']['file_path'] ?? '';
					if ( $root && is_string( $path ) && 0 === strpos( wp_normalize_path( $path ), wp_normalize_path( $root ) . '/' ) ) {
						$promoted[] = array( $path, absint( $file['data']['upload_id'] ?? 0 ) );
					}
				}
			}
			if ( is_callable( array( 'NF_FU_Fields_Upload', 'roll_back_promoted_uploads' ) ) ) {
				NF_FU_Fields_Upload::roll_back_promoted_uploads();
			}
			$cleanup = $promoted ? 'deleted' : 'not_applicable';
			foreach ( $promoted as $upload ) {
				if ( is_file( $upload[0] ) || ( $upload[1] && NF_File_Uploads()->model->get( $upload[1] ) ) ) {
					$cleanup = 'failed';
					break;
				}
			}
			$this->manager->record_ninja_cloud_completion( $id, $excluded, $data, count( $promoted ), $cleanup );
		}, PHP_INT_MIN );
		if ( $root && is_dir( $root ) ) {
			// The native handler also schedules deletion when a browser abandons an upload.
			add_action( 'shutdown', static function () use ( $root ) {
				foreach ( glob( $root . '/*' ) ?: array() as $file ) {
					if ( is_file( $file ) && ! is_link( $file ) ) {
						wp_delete_file( $file );
					}
				}
				foreach ( array( '.htaccess', 'index.php' ) as $guard ) {
					if ( is_file( $root . '/' . $guard ) ) {
						wp_delete_file( $root . '/' . $guard );
					}
				}
				if ( is_dir( $root ) ) {
					rmdir( $root ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
				}
			}, 1000 );
		}
		return true;
	}
}
