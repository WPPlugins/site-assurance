<?php
/**
 * Divi Contact Form assurance adapter (Divi 4 shortcodes and Divi 5 blocks).
 *
 * @package SiteAssure
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SiteAssure_Form_Adapter_Divi extends SiteAssure_Form_Adapter_Abstract {

	/** Pending passive submission completed at shutdown so Divi 5 mail is observed. */
	private $pending_real_submission = array();

	/** Return the adapter identifier. */
	public function get_id() {
		return 'divi';
	}

	/** Return the provider label. */
	public function get_name() {
		return 'Divi Contact Forms';
	}

	/** Return a stable theme identifier for inventory and diagnostics. */
	public function get_plugin_file() {
		return 'Divi/style.css';
	}

	/** Whether the active theme exposes Divi Builder contact forms. */
	public function is_available() {
		if ( defined( 'ET_CORE_VERSION' ) || defined( 'ET_BUILDER_VERSION' ) || class_exists( 'ET_Builder_Module_Contact_Form' ) ) {
			return true;
		}
		$theme = function_exists( 'wp_get_theme' ) ? wp_get_theme() : null;
		if ( ! is_object( $theme ) ) {
			return false;
		}
		$names = array( $theme->get( 'Name' ), $theme->get_template() );
		$parent = $theme->parent();
		if ( $parent ) {
			$names[] = $parent->get( 'Name' );
			$names[] = $parent->get_template();
		}
		foreach ( $names as $name ) {
			if ( 'divi' === strtolower( trim( (string) $name ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** Return provider capabilities. */
	public function get_capabilities() {
		return array_merge( parent::get_capabilities(), array( 'cloud_transaction' => true ) );
	}

	/** Register passive monitoring, request-scoped filters, and cache invalidation. */
	public function register() {
		add_action( 'et_pb_contact_form_submit', array( $this, 'handle_submission' ), PHP_INT_MIN, 3 );
		add_filter( 'et_pb_module_shortcode_attributes', array( $this, 'filter_legacy_test_attributes' ), PHP_INT_MAX, 5 );
		add_filter( 'divi_module_library_register_module_attrs', array( $this, 'filter_block_test_attributes' ), PHP_INT_MAX, 2 );
		add_action( 'save_post', array( $this, 'clear_cache' ), 30, 3 );
	}

	/** Clear the per-request inventory cache after builder content changes. */
	public function clear_cache( $post_id = 0, $post = null, $update = false ) {
		unset( $post_id, $post, $update );
		$this->forms_cache = null;
	}

	/**
	 * Remove every third-party callback from Divi's post-submit extension point.
	 * Divi's own wp_mail() call does not use this hook, so native notification and
	 * confirmation processing remain active for the signed request.
	 */
	public function register_cloud_test_hooks() {
		if ( ! $this->manager->is_cloud_divi_forms_test_running() ) {
			return;
		}
		$removed = $this->extension_action_descriptors();
		remove_all_actions( 'et_pb_contact_form_submit' );
		add_action( 'et_pb_contact_form_submit', array( $this, 'handle_submission' ), PHP_INT_MIN, 3 );
		add_action( 'all', array( $this, 'lock_extension_hook_before_dispatch' ), PHP_INT_MAX, 1 );
		$this->manager->record_divi_cloud_action_suppression( $removed );
	}

	/**
	 * Re-lock the extension point at dispatch time so a callback registered after
	 * request authorization still cannot run during the controlled submission.
	 * WordPress calls the special `all` hook immediately before the named hook.
	 */
	public function lock_extension_hook_before_dispatch( $hook_name = '' ) {
		if ( 'et_pb_contact_form_submit' !== $hook_name || ! $this->manager->is_cloud_divi_forms_test_running() ) {
			return;
		}
		$removed = $this->extension_action_descriptors();
		remove_all_actions( 'et_pb_contact_form_submit' );
		add_action( 'et_pb_contact_form_submit', array( $this, 'handle_submission' ), PHP_INT_MIN, 3 );
		$this->manager->record_divi_cloud_action_suppression( $removed );
	}

	/** Disable Divi 4 CAPTCHA/spam processing only while its signed target renders. */
	public function filter_legacy_test_attributes( $props, $attrs, $render_slug, $address = '', $content = '' ) {
		unset( $attrs, $address, $content );
		if ( 'et_pb_contact_form' !== $render_slug || ! is_array( $props ) ) {
			return $props;
		}
		$unique_id = sanitize_text_field( isset( $props['_unique_id'] ) ? $props['_unique_id'] : '' );
		if ( ! $unique_id || ! $this->manager->is_cloud_divi_forms_test_running( $unique_id ) ) {
			return $props;
		}
		$this->register_cloud_test_hooks();
		$props['captcha']          = 'off';
		$props['use_spam_service'] = 'off';
		$this->manager->record_divi_cloud_antispam_bypass( 'et_pb_module_shortcode_attributes' );
		return $props;
	}

	/** Disable Divi 5 CAPTCHA/spam processing only while its signed target renders. */
	public function filter_block_test_attributes( $attrs, $args = array() ) {
		if ( ! is_array( $attrs ) || 'divi/contact-form' !== ( isset( $args['name'] ) ? $args['name'] : '' ) ) {
			return $attrs;
		}
		$unique_id = sanitize_text_field( $this->value( $attrs, array( 'module', 'advanced', 'uniqueId', 'desktop', 'value' ), '' ) );
		if ( ! $unique_id || ! $this->manager->is_cloud_divi_forms_test_running( $unique_id ) ) {
			return $attrs;
		}
		$this->register_cloud_test_hooks();
		if ( ! isset( $attrs['module'] ) || ! is_array( $attrs['module'] ) ) {
			$attrs['module'] = array();
		}
		if ( ! isset( $attrs['module']['advanced'] ) || ! is_array( $attrs['module']['advanced'] ) ) {
			$attrs['module']['advanced'] = array();
		}
		if ( ! isset( $attrs['module']['advanced']['spamProtection']['desktop']['value'] ) || ! is_array( $attrs['module']['advanced']['spamProtection']['desktop']['value'] ) ) {
			$attrs['module']['advanced']['spamProtection']['desktop']['value'] = array();
		}
		$attrs['module']['advanced']['spamProtection']['desktop']['value']['enabled']         = 'off';
		$attrs['module']['advanced']['spamProtection']['desktop']['value']['useBasicCaptcha'] = 'off';
		$this->manager->record_divi_cloud_antispam_bypass( 'divi_module_library_register_module_attrs' );
		return $attrs;
	}

	/** Observe a real or authorized Divi contact-form submission. */
	public function handle_submission( $processed_fields, $has_errors, $info = array() ) {
		unset( $processed_fields );
		$info      = is_array( $info ) ? $info : array();
		$unique_id = sanitize_text_field( isset( $info['contact_form_unique_id'] ) ? $info['contact_form_unique_id'] : '' );
		if ( ! $unique_id ) {
			return;
		}
		$title = sanitize_text_field( isset( $info['contact_form_id'] ) ? $info['contact_form_id'] : __( 'Divi Contact Form', 'site-assurance' ) );
		if ( $this->manager->is_cloud_divi_forms_test_running() ) {
			if ( $this->manager->is_cloud_divi_forms_test_running( $unique_id ) ) {
				$this->manager->record_divi_cloud_submission_complete( $unique_id, (bool) $has_errors );
			}
			return;
		}
		if ( $has_errors ) {
			return;
		}

		$this->manager->begin_real_form_request( $this->get_id(), $unique_id, $title );
		$this->pending_real_submission = array( 'id' => $unique_id, 'title' => $title );
		add_action( 'shutdown', array( $this, 'complete_pending_real_submission' ), PHP_INT_MAX );
	}

	/** Complete passive outcome capture after Divi 5 has called wp_mail(). */
	public function complete_pending_real_submission() {
		if ( empty( $this->pending_real_submission['id'] ) ) {
			return;
		}
		$pending = $this->pending_real_submission;
		$this->pending_real_submission = array();
		$this->manager->complete_real_form_request(
			$this->get_id(),
			$pending['id'],
			$pending['title'],
			'completed',
			__( 'Divi accepted a contact-form submission. No WordPress mail outcome was observed after the Divi submission hook.', 'site-assurance' )
		);
	}

	/** Return normalized Divi 4 and Divi 5 contact-form inventory. */
	public function get_forms() {
		if ( is_array( $this->forms_cache ) ) {
			return $this->forms_cache;
		}
		if ( ! $this->is_available() ) {
			return array();
		}

		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_title, post_type, post_status, post_content, post_modified_gmt FROM %i
				WHERE post_status IN ('publish','private','draft') AND (post_content LIKE %s OR post_content LIKE %s)
				ORDER BY ID ASC LIMIT 500",
				$wpdb->posts, '%' . $wpdb->esc_like( '[et_pb_contact_form' ) . '%', '%' . $wpdb->esc_like( 'wp:divi/contact-form' ) . '%'
			),
			ARRAY_A
		);

		$forms       = array();
		$block_index = 0;
		foreach ( (array) $rows as $row ) {
			$this->collect_legacy_forms( (string) $row['post_content'], $row, $forms );
			if ( function_exists( 'parse_blocks' ) ) {
				$this->collect_block_forms( parse_blocks( (string) $row['post_content'] ), $row, $forms, $block_index );
			}
		}

		foreach ( $forms as $id => &$form ) {
			$form['_saved_placements']    = $form['placements'];
			$form['_rendered_placements'] = $this->manager->get_rendered_form_placements( $this->get_id(), $id );
			$form['placements']           = $this->manager->merge_rendered_form_placements( $this->get_id(), $id, $form['placements'] );
		}
		unset( $form );

		$aliases = array();
		$forms   = $this->collapse_legacy_snapshots( $forms, $aliases );
		if ( $aliases ) {
			$this->manager->migrate_form_identity_aliases( $this->get_id(), $aliases );
		}

		$this->manager->resolve_tracked_provider_ids( $this->get_id(), array_keys( $forms ) );
		$out = array();
		foreach ( $forms as $id => $form ) {
			unset( $form['_has_stable_id'], $form['_uses_admin_label'], $form['_semantic_fingerprint'], $form['_reference_ids'], $form['_saved_placements'], $form['_rendered_placements'] );
			$out[] = $this->finalize_form( $form );
		}
		$this->forms_cache = $out;
		return $out;
	}

	/** Refresh runtime readiness for tracked Divi contact forms. */
	public function run_assurance( $source = 'scan', $force = false ) {
		unset( $source, $force );
		foreach ( $this->get_forms() as $form ) {
			if ( empty( $form['tracked'] ) ) {
				continue;
			}
			$runtime = isset( $form['runtime'] ) ? $form['runtime'] : array();
			$runtime = $this->manager->merge_presence_result( $form['key'], $runtime, $this->run_presence_check( $form ) );
			$runtime['validation_status']   = 'unknown';
			$runtime['notification_status'] = ! empty( $form['mail_enabled'] ) ? 'unknown' : 'critical';
			$runtime['last_checked_at']     = current_time( 'mysql', true );
			$this->save_runtime( $form['id'], $runtime );
		}
	}

	/** Verify Divi markup only after a successful public-page request. */
	public function run_presence_check( $form ) {
		$public = $this->first_public_placement( isset( $form['placements'] ) ? $form['placements'] : array() );
		if ( ! $public ) { return array( 'status' => 'unknown', 'url' => '', 'message' => __( 'A public Divi form placement was not detected.', 'site-assurance' ) ); }
		$url = $public['url'];
		$response = $this->fetch_presence_response( $url );
		if ( is_wp_error( $response ) ) { return $this->manager->presence_request_failure( $url, $response ); }
		$http = absint( wp_remote_retrieve_response_code( $response ) );
		if ( $http < 200 || $http >= 300 ) {
			$cloud = $this->manager->cloud_authoritative_presence_result( $form['key'], $url, $http );
			return $cloud ? $cloud : $this->manager->presence_request_failure( $url, sprintf( /* translators: %d: HTTP response status code. */ __( 'The detected form page returned HTTP %d.', 'site-assurance' ), $http ), $http );
		}
		$body = (string) wp_remote_retrieve_body( $response );
		$present = preg_match( '/data-form_unique_id=["\']' . preg_quote( (string) $form['id'], '/' ) . '["\']/i', $body );
		return array( 'status' => $present ? 'pass' : 'critical', 'url' => $url, 'http' => $http,
			'message' => $present ? __( 'The expected Divi form is present in the live page response.', 'site-assurance' ) : __( 'The detected page loaded, but the expected Divi form was not found.', 'site-assurance' ) );
	}

	/** Build a controlled browser transaction profile. */
	public function get_transaction_profile( $form_id, $form_url, $run_id, $inbox_address, $scenario = 'standard' ) {
		unset( $run_id, $inbox_address, $scenario );
		$id = sanitize_text_field( (string) $form_id );
		if ( ! preg_match( '/^[A-Za-z0-9_-]{1,80}$/', $id ) ) {
			return new WP_Error( 'invalid_form', __( 'The Divi contact-form identifier is invalid.', 'site-assurance' ) );
		}

		foreach ( $this->get_forms() as $form ) {
			if ( (string) $form['id'] !== $id ) {
				continue;
			}
			if ( empty( $form['transaction_supported'] ) ) {
				return new WP_Error( 'unsupported_form', ! empty( $form['transaction_reason'] ) ? $form['transaction_reason'] : __( 'This Divi contact form is not eligible for a controlled transaction.', 'site-assurance' ) );
			}

			$site_host  = strtolower( (string) wp_parse_url( $form_url, PHP_URL_HOST ) );
			$test_email = sanitize_email( 'siteassure@' . ( $site_host ? $site_host : 'example.com' ) );
			if ( ! is_email( $test_email ) ) {
				$test_email = 'siteassure@example.com';
			}
			$fields = array();
			foreach ( (array) $form['_fields'] as $field ) {
				$field_id = sanitize_text_field( isset( $field['id'] ) ? $field['id'] : '' );
				$type     = sanitize_key( isset( $field['type'] ) ? $field['type'] : 'input' );
				if ( ! preg_match( '/^[A-Za-z0-9_-]{1,80}$/', $field_id ) ) {
					continue;
				}
				$kind = in_array( $type, array( 'file', 'upload' ), true ) ? 'file' : ( in_array( $type, array( 'text', 'textarea' ), true ) ? 'textarea' : ( in_array( $type, array( 'email', 'select', 'radio', 'checkbox', 'booleancheckbox' ), true ) ? $type : 'text' ) );
				if ( 'booleancheckbox' === $kind ) {
					$kind = 'checkbox';
				}
				$values = $this->option_values( isset( $field['options'] ) ? $field['options'] : array() );
				$field_hint = strtolower( $field_id );
				if ( 'text' === $kind && preg_match( '/(?:phone|tel|mobile)/', $field_hint ) ) {
					$kind = 'tel';
				}
				if ( 'email' === $kind ) {
					// Keep the visitor field distinct from the independent receiving
					// address. Divi commonly copies this value into Reply-To, and some
					// relays suppress messages that reply to their own recipient.
					$value = $test_email;
				} elseif ( $values ) {
					$value = $values[0];
				} elseif ( 'checkbox' === $kind ) {
					$value = '1';
				} elseif ( 'tel' === $kind || preg_match( '/(?:phone|tel|mobile)/', $field_hint ) ) {
					$value = '416-555-0134';
				} elseif ( 'textarea' === $kind || preg_match( '/(?:message|comment|details|question|inquiry)/', $field_hint ) ) {
					$value = __( 'This is an automated SiteAssure form test. No response is required.', 'site-assurance' );
				} elseif ( preg_match( '/(?:name|first|last)/', $field_hint ) ) {
					$value = 'SiteAssure Test';
				} elseif ( preg_match( '/subject/', $field_hint ) ) {
					$value = 'Automated SiteAssure form test';
				} else {
					$value = 'SiteAssure Test';
				}
				// Divi normalizes rendered data-original_id values to lowercase on
				// some generations even when the builder saved mixed-case IDs.
				$selector = '[data-original_id="' . $field_id . '" i]';
				if ( 'checkbox' === $kind ) {
					$selector = 'input[type="checkbox"][data-original_id="' . $field_id . '" i], input.et_pb_checkbox_handle[data-original_id="' . $field_id . '" i] + .et_pb_contact_field_options_wrapper input[type="checkbox"]';
				} elseif ( 'radio' === $kind ) {
					$selector = 'input[type="radio"][data-original_id="' . $field_id . '" i]';
				} elseif ( 'select' === $kind ) {
					$selector = 'select[data-original_id="' . $field_id . '" i]';
				}
				$fields[] = array(
					'name'     => 'divi_contact_' . $field_id,
					'selector' => $selector,
					'kind'     => $kind,
					'value'    => $value,
					'values'   => $values ? $values : array( $value ),
					'required' => ! empty( $field['required'] ),
				);
				if ( 'file' === $kind ) {
					$fields[ count( $fields ) - 1 ]['selector'] = 'input[type="file"][data-original_id="' . $field_id . '" i]';
					$fields[ count( $fields ) - 1 ]['value'] = '';
					$fields[ count( $fields ) - 1 ]['values'] = array();
					$fields[ count( $fields ) - 1 ]['upload'] = array( 'allowed_extensions' => array(), 'allowed_mime_types' => array(), 'multiple' => false, 'min_files' => ! empty( $field['required'] ) ? 1 : 0, 'max_files' => 1, 'max_size_bytes' => null );
				}
			}
			if ( ! $fields ) {
				return new WP_Error( 'no_fields', __( 'No testable Divi contact-form fields were found.', 'site-assurance' ) );
			}

			$selector = 'div.et_pb_contact_form_container[data-form_unique_id="' . $id . '"] form.et_pb_contact_form';
			$actions  = isset( $form['_suppressed_actions'] ) ? (array) $form['_suppressed_actions'] : array();
			return array(
				'provider'               => 'divi_forms',
				'form_url'               => esc_url_raw( $form_url ),
				'form_id'                => $id,
				'divi_version'           => $this->divi_version(),
				'divi_generation'        => isset( $form['_generation'] ) ? sanitize_text_field( $form['_generation'] ) : '',
				'form_selector'          => $selector,
				'submit_selector'        => '.et_pb_contact_submit, button[type="submit"]',
				'ajax_enabled'           => true,
				'entry_storage_expected' => false,
				'confirmation_type'      => isset( $form['_confirmation_type'] ) ? $form['_confirmation_type'] : 'message',
				'confirmation_url'       => ! empty( $form['_confirmation_url'] ) ? esc_url_raw( $form['_confirmation_url'] ) : null,
				'fields'                 => $fields,
				'workflow'               => array(
					'multi_step'     => false,
					'mode'           => 'single_page',
					'source'         => 'native',
					'implementation' => 'divi_contact_form',
					'page_count'     => 1,
				),
				'compatibility'          => array(
					'multi_page'                       => false,
					'captcha_bypass'                   => true,
					'antispam_bypass'                  => true,
					'external_integrations_suppressed' => true,
					'action_suppression_supported'     => true,
					'action_suppression_required'      => ! empty( $actions ),
					'configured_action_types'          => wp_list_pluck( $actions, 'id' ),
					'suppressed_action_count'          => count( $actions ),
					'suppressed_action_types'          => wp_list_pluck( $actions, 'id' ),
					'suppressed_actions'               => $actions,
					'unsafe_actions_detected'          => false,
					'unsafe_action_types'              => array(),
				),
				'antispam'               => $this->manager->get_transaction_antispam_profile( 'divi_forms', $id, isset( $form['challenge_source'] ) ? $form['challenge_source'] : array() ),
			);
		}
		return new WP_Error( 'not_found', __( 'The Divi contact form could not be found.', 'site-assurance' ) );
	}

	/** Parse Divi 4 contact-form shortcodes from one post. */
	private function collect_legacy_forms( $content, $row, &$forms ) {
		if ( ! preg_match_all( '/\[et_pb_contact_form\b([^\]]*)\](.*?)\[\/et_pb_contact_form\]/is', $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return;
		}
		$context_references = $this->legacy_contact_reference_map( $content );
		$index = 0;
		foreach ( $matches as $match ) {
			++$index;
			$attrs = shortcode_parse_atts( $match[1][0] );
			$attrs = is_array( $attrs ) ? $attrs : array();
			$stable_id = sanitize_text_field( isset( $attrs['_unique_id'] ) ? $attrs['_unique_id'] : '' );
			$id = $stable_id ? $stable_id : 'legacy-' . absint( $row['ID'] ) . '-' . $index;
			$fields = array();
			if ( preg_match_all( '/\[et_pb_contact_field\b([^\]]*)\/?\]/is', $match[2][0], $field_matches, PREG_SET_ORDER ) ) {
				foreach ( $field_matches as $field_match ) {
					$field_attrs = shortcode_parse_atts( $field_match[1] );
					if ( ! is_array( $field_attrs ) ) {
						continue;
					}
					$type = sanitize_key( isset( $field_attrs['field_type'] ) ? $field_attrs['field_type'] : 'input' );
					$options_key = 'booleancheckbox' === $type ? 'booleancheckbox_options' : $type . '_options';
					$fields[] = array(
						'id'       => sanitize_text_field( isset( $field_attrs['field_id'] ) ? $field_attrs['field_id'] : '' ),
						'type'     => $type,
						'required' => 'off' !== ( isset( $field_attrs['required_mark'] ) ? $field_attrs['required_mark'] : 'on' ),
						'options'  => $this->decode_options( isset( $field_attrs[ $options_key ] ) ? $field_attrs[ $options_key ] : array() ),
					);
				}
			}
			$receiver = isset( $attrs['email'] ) ? $attrs['email'] : '';
			$redirect = 'on' === ( isset( $attrs['use_redirect'] ) ? $attrs['use_redirect'] : 'off' ) ? ( isset( $attrs['redirect_url'] ) ? $attrs['redirect_url'] : '' ) : '';
			$offset     = absint( $match[0][1] );
			$references = isset( $context_references[ $offset ] ) ? $context_references[ $offset ] : array();
			$this->upsert_form( $forms, $id, $stable_id, $attrs, $fields, $receiver, $redirect, '4', $row, $references );
		}
	}

	/** Parse Divi 5 contact-form blocks recursively from one post. */
	private function collect_block_forms( $blocks, $row, &$forms, &$index, $parent_references = array() ) {
		foreach ( (array) $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			$attrs      = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
			$references = array_values( array_unique( array_merge( (array) $parent_references, $this->divi_reference_ids( $attrs ) ) ) );
			if ( 'divi/contact-form' === ( isset( $block['blockName'] ) ? $block['blockName'] : '' ) ) {
				++$index;
				$stable_id = sanitize_text_field( $this->value( $attrs, array( 'module', 'advanced', 'uniqueId', 'desktop', 'value' ), '' ) );
				$id = $stable_id ? $stable_id : 'block-' . absint( $row['ID'] ) . '-' . $index;
				$fields = array();
				$this->collect_block_fields( isset( $block['innerBlocks'] ) ? $block['innerBlocks'] : array(), $fields );
				$receiver = $this->value( $attrs, array( 'email', 'advanced', 'receiver', 'desktop', 'value' ), '' );
				$redirect = 'on' === $this->value( $attrs, array( 'redirect', 'advanced', 'useRedirect', 'desktop', 'value' ), 'off' )
					? $this->value( $attrs, array( 'redirect', 'innerContent', 'desktop', 'value' ), '' )
					: '';
				$this->upsert_form( $forms, $id, $stable_id, $attrs, $fields, $receiver, $redirect, '5', $row, $references );
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$this->collect_block_forms( $block['innerBlocks'], $row, $forms, $index, $references );
			}
		}
	}

	/** Collect Divi 5 contact fields below a contact-form block. */
	private function collect_block_fields( $blocks, &$fields ) {
		foreach ( (array) $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}
			if ( 'divi/contact-field' === ( isset( $block['blockName'] ) ? $block['blockName'] : '' ) ) {
				$attrs = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
				$type  = sanitize_key( $this->value( $attrs, array( 'fieldItem', 'advanced', 'type', 'desktop', 'value' ), 'input' ) );
				$options_key = 'booleancheckbox' === $type ? 'booleanCheckboxOptions' : $type . 'Options';
				$fields[] = array(
					'id'       => sanitize_text_field( $this->value( $attrs, array( 'fieldItem', 'advanced', 'id', 'desktop', 'value' ), '' ) ),
					'type'     => $type,
					'required' => 'off' !== $this->value( $attrs, array( 'fieldItem', 'advanced', 'required', 'desktop', 'value' ), 'on' ),
					'options'  => $this->decode_options( $this->value( $attrs, array( 'fieldItem', 'advanced', $options_key, 'desktop', 'value' ), array() ) ),
				);
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$this->collect_block_fields( $block['innerBlocks'], $fields );
			}
		}
	}

	/** Merge one parsed form and placement into normalized inventory. */
	private function upsert_form( &$forms, $id, $stable_id, $attrs, $fields, $receiver, $redirect, $generation, $row, $context_references = array() ) {
		$id       = sanitize_text_field( (string) $id );
		$receiver = sanitize_text_field( (string) $receiver );
		$recipient = $receiver ? $receiver : sanitize_email( get_option( 'admin_email' ) );
		$invalid_recipient = ! $this->valid_recipients( $recipient );
		$valid_id          = $stable_id && preg_match( '/^[A-Za-z0-9_-]{1,80}$/', $stable_id );
		$valid_fields      = (bool) array_filter( $fields, function ( $field ) { return ! empty( $field['id'] ); } );
		$redirect_url      = $redirect ? esc_url_raw( $redirect ) : '';
		$invalid_redirect  = $redirect && ! wp_http_validate_url( $redirect_url );
		$supported         = $valid_id && $valid_fields && ! $invalid_recipient && ! $invalid_redirect;
		$reason            = '';
		if ( ! $valid_id ) {
			$reason = __( 'This Divi contact form has no stable module identifier. Save the module in Divi Builder before enabling controlled tests.', 'site-assurance' );
		} elseif ( ! $valid_fields ) {
			$reason = __( 'This Divi contact form has no testable fields.', 'site-assurance' );
		} elseif ( $invalid_recipient ) {
			$reason = __( 'The Divi contact form has an invalid notification recipient.', 'site-assurance' );
		} elseif ( $invalid_redirect ) {
			$reason = __( 'The Divi contact form has an invalid redirect URL.', 'site-assurance' );
		}

		$is_template = in_array(
			$row['post_type'],
			array( 'et_pb_layout', 'et_theme_builder', 'et_template', 'et_header_layout', 'et_body_layout', 'et_footer_layout', 'wp_template', 'wp_template_part', 'wp_block' ),
			true
		);
		$placement = array(
			'id'          => absint( $row['ID'] ),
			'title'       => sanitize_text_field( $row['post_title'] ? $row['post_title'] : sprintf( /* translators: %d: record ID. */ __( 'Content #%d', 'site-assurance' ), absint( $row['ID'] ) ) ),
			'type'        => sanitize_key( $row['post_type'] ),
			'url'         => $is_template ? '' : esc_url_raw( get_permalink( absint( $row['ID'] ) ) ),
			'is_template' => $is_template,
		);
		$admin_label = '5' === $generation
			? $this->value( $attrs, array( 'module', 'meta', 'adminLabel', 'desktop', 'value' ), '' )
			: ( isset( $attrs['admin_label'] ) ? $attrs['admin_label'] : '' );
		$semantic_fingerprint = $this->semantic_fingerprint( $generation, $attrs, $fields, $recipient, $redirect_url );
		$reference_ids        = array_merge( $this->divi_reference_ids( $attrs ), (array) $context_references );
		if ( $is_template ) {
			$reference_ids[] = absint( $row['ID'] );
		}
		$reference_ids = array_values( array_unique( array_filter( array_map( 'absint', $reference_ids ) ) ) );
		if ( ! isset( $forms[ $id ] ) ) {
			$issues = array();
			if ( $reason ) {
				$issues[] = $this->issue( 'critical', __( 'Divi contact form is not testable', 'site-assurance' ), $reason );
			}
			$actions = $this->extension_action_descriptors();
			$summary = $supported
				? ( $actions ? __( 'Divi is ready; contact-form extension callbacks will be suppressed during controlled tests.', 'site-assurance' ) : __( 'Divi is ready for controlled contact-form testing.', 'site-assurance' ) )
				: $reason;
			$forms[ $id ] = array(
				'id'                    => $id,
				'title'                 => sanitize_text_field( $admin_label ? $admin_label : ( $row['post_title'] ? $row['post_title'] : __( 'Divi Contact Form', 'site-assurance' ) ) ),
				'status'                => sanitize_key( $row['post_status'] ),
				'placements'            => array(),
				'health'                => $supported ? 'pass' : 'critical',
				'summary'               => $summary,
				'issues'                => $issues,
				'mail_enabled'          => true,
				'recipient'             => $recipient,
				'last_modified'         => $row['post_modified_gmt'],
				'fingerprint'           => SiteAssure_Utils::fingerprint( array( $generation, $attrs, $fields ) ),
				'edit_url'              => admin_url( 'post.php?post=' . absint( $row['ID'] ) . '&action=edit' ),
				'challenge_source'      => array( 'captcha' => '5' === $generation ? $this->value( $attrs, array( 'module', 'advanced', 'spamProtection', 'desktop', 'value' ), array() ) : array( 'captcha' => isset( $attrs['captcha'] ) ? $attrs['captcha'] : 'on', 'spam' => isset( $attrs['use_spam_service'] ) ? $attrs['use_spam_service'] : 'off', 'provider' => isset( $attrs['spam_provider'] ) ? $attrs['spam_provider'] : 'recaptcha' ) ),
				'_fields'               => $fields,
				'_generation'           => $generation,
				'_confirmation_type'    => $redirect_url ? 'redirect' : 'message',
				'_confirmation_url'     => $redirect_url,
				'_suppressed_actions'   => $actions,
				'_has_stable_id'        => (bool) $valid_id,
				'_uses_admin_label'      => '' !== trim( (string) $admin_label ),
				'_semantic_fingerprint' => $semantic_fingerprint,
				'_reference_ids'        => $reference_ids,
				'transaction_supported' => $supported,
				'transaction_reason'    => $reason,
			);
		} elseif ( $forms[ $id ]['_generation'] !== $generation ) {
			$forms[ $id ]['_generation'] = 'mixed';
		}
		$forms[ $id ]['_reference_ids'] = array_values(
			array_unique( array_merge( isset( $forms[ $id ]['_reference_ids'] ) ? (array) $forms[ $id ]['_reference_ids'] : array(), $reference_ids ) )
		);
		$forms[ $id ]['placements'][] = $placement;
	}

	/**
	 * Collapse Divi's saved per-page snapshots into the stable form actually
	 * rendered by a shared Theme Builder template.
	 *
	 * Divi can retain an older copy of a global footer module in every page's
	 * shortcode content. Those copies do not have the module UUID emitted by the
	 * live footer, so SiteAssure previously exposed each copy as a separate form.
	 * On a public page, the rendered identity is authoritative only when exactly
	 * one shared UUID form appears there. Each collapsed page copy contributes its
	 * template references, and reconciliation repeats until template-only source
	 * records can resolve too. Template-only records still require a relationship
	 * or functional match. Independent and ambiguous forms remain separate.
	 *
	 * @param array $forms Parsed Divi forms keyed by identifier.
	 * @param array $aliases Legacy-to-canonical identifier map.
	 * @return array
	 */
	private function collapse_legacy_snapshots( $forms, &$aliases ) {
		$candidates = array();
		foreach ( $forms as $id => $form ) {
			if ( empty( $form['_has_stable_id'] ) || empty( $form['_rendered_placements'] ) || empty( $form['_semantic_fingerprint'] ) ) {
				continue;
			}
			$candidates[ (string) $id ] = array(
				'fingerprint'   => $form['_semantic_fingerprint'],
				'reference_ids' => isset( $form['_reference_ids'] ) ? (array) $form['_reference_ids'] : array(),
				'rendered_urls' => $this->placement_urls( $form['_rendered_placements'] ),
			);
		}

		$remaining = array_values(
			array_filter(
				array_keys( $forms ),
				static function ( $id ) use ( $forms ) {
					return empty( $forms[ $id ]['_has_stable_id'] ) && (bool) preg_match( '/^(?:legacy|block)-\d+-\d+$/', (string) $id );
				}
			)
		);

		do {
			$collapsed = false;
			foreach ( $remaining as $remaining_key => $legacy_id ) {
				if ( ! isset( $forms[ $legacy_id ] ) ) {
					unset( $remaining[ $remaining_key ] );
					continue;
				}
				$legacy            = $forms[ $legacy_id ];
				$fingerprint       = isset( $legacy['_semantic_fingerprint'] ) ? $legacy['_semantic_fingerprint'] : '';
				$legacy_references = isset( $legacy['_reference_ids'] ) ? (array) $legacy['_reference_ids'] : array();
				$saved_placements = isset( $legacy['_saved_placements'] ) ? (array) $legacy['_saved_placements'] : array();
				$public_urls      = $this->placement_urls(
					array_filter(
						$saved_placements,
						static function ( $placement ) {
							return empty( $placement['is_template'] ) && ! empty( $placement['url'] );
						}
					)
				);
				$template_only    = (bool) $saved_placements && count( $saved_placements ) === count(
					array_filter(
						$saved_placements,
						static function ( $placement ) {
							return ! empty( $placement['is_template'] );
						}
					)
				);
				if ( ! $public_urls && ! $template_only ) {
					continue;
				}
				if (
					! $template_only
					&& 'publish' !== sanitize_key( isset( $legacy['status'] ) ? $legacy['status'] : '' )
					&& ! $this->manager->is_form_tracked( $this->get_id(), $legacy_id )
				) {
					// Draft and private page snapshots cannot be monitored on the
					// public frontend. Keep a previously selected identity visible,
					// but do not offer unrelated stale copies as new forms.
					unset( $forms[ $legacy_id ], $remaining[ $remaining_key ] );
					$collapsed = true;
					continue;
				}

				$matches = array();
				foreach ( $candidates as $candidate_id => $candidate ) {
					$rendered_urls  = $candidate['rendered_urls'];
					$reference_match = $legacy_references && ! empty( array_intersect( $legacy_references, $candidate['reference_ids'] ) );
					$behavior_match  = $fingerprint && hash_equals( (string) $fingerprint, (string) $candidate['fingerprint'] );
					if ( count( $rendered_urls ) < 2 ) {
						continue;
					}
					if ( $public_urls ) {
						$overlap = array_values( array_intersect( $public_urls, $rendered_urls ) );
						if ( ! $overlap || ! $this->has_exclusive_rendered_identity( $candidate_id, $overlap, 1 ) ) {
							continue;
						}
						// Exact rendered placement is authoritative for an identity-less
						// saved copy, even when its stale attributes no longer match.
					} elseif ( ( ! $reference_match && ! $behavior_match ) || ! $this->has_exclusive_rendered_identity( $candidate_id, $rendered_urls, 2 ) ) {
						continue;
					}
					$matches[] = $candidate_id;
				}

				if ( 1 !== count( $matches ) ) {
					continue;
				}
				$canonical_id = reset( $matches );
				if ( ! isset( $forms[ $canonical_id ] ) ) {
					continue;
				}

				$forms[ $canonical_id ]['placements'] = $this->merge_placements(
					array_merge( $saved_placements, (array) $forms[ $canonical_id ]['placements'] )
				);
				if ( empty( $forms[ $canonical_id ]['_uses_admin_label'] ) ) {
					foreach ( $saved_placements as $placement ) {
						if ( empty( $placement['is_template'] ) || empty( $placement['title'] ) ) {
							continue;
						}
						$forms[ $canonical_id ]['title']    = sanitize_text_field( $placement['title'] );
						$forms[ $canonical_id ]['edit_url'] = ! empty( $placement['id'] ) ? admin_url( 'post.php?post=' . absint( $placement['id'] ) . '&action=edit' ) : $forms[ $canonical_id ]['edit_url'];
						break;
					}
				}
				if ( ! empty( $legacy['last_modified'] ) && $legacy['last_modified'] > $forms[ $canonical_id ]['last_modified'] ) {
					$forms[ $canonical_id ]['last_modified'] = $legacy['last_modified'];
				}
				$candidates[ $canonical_id ]['reference_ids'] = array_values(
					array_unique( array_merge( $candidates[ $canonical_id ]['reference_ids'], $legacy_references ) )
				);
				$forms[ $canonical_id ]['_reference_ids'] = $candidates[ $canonical_id ]['reference_ids'];
				$aliases[ (string) $legacy_id ] = (string) $canonical_id;
				unset( $forms[ $legacy_id ], $remaining[ $remaining_key ] );
				$collapsed = true;
			}
		} while ( $collapsed && $remaining );

		return $forms;
	}

	/** Return normalized public URLs from placement records. */
	private function placement_urls( $placements ) {
		$urls = array();
		foreach ( (array) $placements as $placement ) {
			$url = ! empty( $placement['url'] ) ? strtolower( untrailingslashit( esc_url_raw( $placement['url'] ) ) ) : '';
			if ( $url ) {
				$urls[] = $url;
			}
		}
		return array_values( array_unique( $urls ) );
	}

	/** Merge placement records without counting saved and rendered copies twice. */
	private function merge_placements( $placements ) {
		$merged = array();
		foreach ( (array) $placements as $placement ) {
			$key = ! empty( $placement['url'] )
				? 'url:' . strtolower( untrailingslashit( $placement['url'] ) )
				: 'post:' . absint( isset( $placement['id'] ) ? $placement['id'] : 0 );
			$merged[ $key ] = $placement;
		}
		return array_values( $merged );
	}

	/** Confirm that one UUID is the only rendered Divi identity on enough URLs. */
	private function has_exclusive_rendered_identity( $candidate_id, $urls, $minimum ) {
		$candidate_id = strtolower( trim( (string) $candidate_id ) );
		$matched      = 0;
		foreach ( array_values( array_unique( (array) $urls ) ) as $url ) {
			$identifiers = $this->manager->get_rendered_form_identifiers_for_url( $this->get_id(), $url );
			if ( 1 === count( $identifiers ) && $candidate_id === reset( $identifiers ) ) {
				++$matched;
				if ( $matched >= max( 1, absint( $minimum ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Extract saved Divi global-module/template relationships from nested attributes. */
	private function divi_reference_ids( $value ) {
		$ids = array();
		if ( ! is_array( $value ) ) {
			return $ids;
		}
		foreach ( $value as $key => $child ) {
			$normalized_key = strtolower( preg_replace( '/[^a-z0-9]/i', '', (string) $key ) );
			if ( in_array( $normalized_key, array( 'globalmodule', 'globalparent', 'globalmoduleparent' ), true ) && is_scalar( $child ) ) {
				$id = absint( $child );
				if ( $id ) {
					$ids[] = $id;
				}
			}
			if ( is_array( $child ) ) {
				$ids = array_merge( $ids, $this->divi_reference_ids( $child ) );
			}
		}
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/** Map each legacy contact form to global-module IDs on itself or an ancestor. */
	private function legacy_contact_reference_map( $content ) {
		$map   = array();
		$stack = array();
		if ( ! preg_match_all( '/\[(\/)?(et_pb_[a-z0-9_]+)\b([^\]]*)\]/i', (string) $content, $tokens, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return $map;
		}

		foreach ( $tokens as $token ) {
			$full    = (string) $token[0][0];
			$offset  = absint( $token[0][1] );
			$closing = ! empty( $token[1][0] );
			$name    = strtolower( (string) $token[2][0] );
			if ( $closing ) {
				for ( $position = count( $stack ) - 1; $position >= 0; --$position ) {
					if ( $name === $stack[ $position ]['name'] ) {
						$stack = array_slice( $stack, 0, $position );
						break;
					}
				}
				continue;
			}

			$attrs      = shortcode_parse_atts( (string) $token[3][0] );
			$references = $this->divi_reference_ids( is_array( $attrs ) ? $attrs : array() );
			foreach ( $stack as $ancestor ) {
				$references = array_merge( $references, $ancestor['references'] );
			}
			$references = array_values( array_unique( array_filter( array_map( 'absint', $references ) ) ) );
			if ( 'et_pb_contact_form' === $name ) {
				$map[ $offset ] = $references;
			}
			if ( '/]' !== substr( rtrim( $full ), -2 ) ) {
				$stack[] = array( 'name' => $name, 'references' => $references );
			}
		}

		return $map;
	}

	/** Build a behavior fingerprint that ignores Divi's per-page presentation data. */
	private function semantic_fingerprint( $generation, $attrs, $fields, $recipient, $redirect_url ) {
		unset( $attrs );
		return SiteAssure_Utils::fingerprint(
			array(
				$generation,
				$this->canonicalize_identity_value( $fields ),
				strtolower( trim( (string) $recipient ) ),
				untrailingslashit( (string) $redirect_url ),
			)
		);
	}

	/** Remove only Divi metadata that identifies a saved module rather than its behavior. */
	private function canonicalize_identity_value( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}

		$clean = array();
		foreach ( $value as $key => $child ) {
			$normalized_key = strtolower( preg_replace( '/[^a-z0-9]/i', '', (string) $key ) );
			if ( in_array( $normalized_key, array( 'uniqueid', 'adminlabel', 'globalmodule', 'globalmoduleparent', 'builderversion', 'diviversion' ), true ) ) {
				continue;
			}
			$clean[ $key ] = $this->canonicalize_identity_value( $child );
		}

		$is_list = array_keys( $clean ) === range( 0, count( $clean ) - 1 );
		if ( ! $is_list ) {
			ksort( $clean, SORT_STRING );
		}
		return $clean;
	}

	/** Return one public placement, if available. */
	private function first_public_placement( $placements ) {
		foreach ( (array) $placements as $placement ) {
			if ( empty( $placement['is_template'] ) && ! empty( $placement['url'] ) ) {
				return $placement;
			}
		}
		return null;
	}

	/** Read a deeply nested Divi 5 value without requiring Divi runtime classes. */
	private function value( $source, $path, $default = '' ) {
		$value = $source;
		foreach ( (array) $path as $key ) {
			if ( ! is_array( $value ) || ! array_key_exists( $key, $value ) ) {
				return $default;
			}
			$value = $value[ $key ];
		}
		return $value;
	}

	/** Normalize legacy JSON and native block option arrays. */
	private function decode_options( $options ) {
		if ( is_string( $options ) ) {
			$options = html_entity_decode( $options, ENT_QUOTES | ENT_HTML5, get_bloginfo( 'charset' ) ? get_bloginfo( 'charset' ) : 'UTF-8' );
			$decoded = json_decode( $options, true );
			$options = is_array( $decoded ) ? $decoded : array();
		}
		return is_array( $options ) ? $options : array();
	}

	/** Return safe option values for browser selection. */
	private function option_values( $options ) {
		$values = array();
		foreach ( $this->decode_options( $options ) as $option ) {
			$value = is_array( $option ) && isset( $option['value'] ) ? $option['value'] : ( is_object( $option ) && isset( $option->value ) ? $option->value : '' );
			$value = sanitize_text_field( wp_strip_all_tags( (string) $value ) );
			if ( '' !== $value && ! in_array( $value, $values, true ) ) {
				$values[] = $value;
			}
		}
		return array_slice( $values, 0, 20 );
	}

	/** Validate Divi's comma-separated notification recipient setting. */
	private function valid_recipients( $recipient ) {
		$recipients = preg_split( '/\s*[,;]\s*/', (string) $recipient );
		if ( ! $recipients ) {
			return false;
		}
		foreach ( $recipients as $email ) {
			if ( ! is_email( trim( $email ) ) ) {
				return false;
			}
		}
		return true;
	}

	/** Return a privacy-safe descriptor if any external submit callback exists. */
	private function extension_action_descriptors() {
		global $wp_filter;
		$hook = isset( $wp_filter['et_pb_contact_form_submit'] ) ? $wp_filter['et_pb_contact_form_submit'] : null;
		$callbacks = is_object( $hook ) && isset( $hook->callbacks ) ? $hook->callbacks : ( is_array( $hook ) ? $hook : array() );
		foreach ( (array) $callbacks as $priority_callbacks ) {
			foreach ( (array) $priority_callbacks as $callback ) {
				$function = is_array( $callback ) && isset( $callback['function'] ) ? $callback['function'] : null;
				if ( is_array( $function ) && isset( $function[0] ) && $function[0] === $this ) {
					continue;
				}
				if ( $function ) {
					return array( array( 'id' => 'divi_contact_form_extensions', 'label' => __( 'Divi contact-form extension', 'site-assurance' ), 'category' => 'external' ) );
				}
			}
		}
		return array();
	}

	/** Return the active Divi theme/builder version when exposed. */
	private function divi_version() {
		if ( defined( 'ET_CORE_VERSION' ) ) {
			return sanitize_text_field( (string) ET_CORE_VERSION );
		}
		if ( defined( 'ET_BUILDER_VERSION' ) ) {
			return sanitize_text_field( (string) ET_BUILDER_VERSION );
		}
		$theme = function_exists( 'wp_get_theme' ) ? wp_get_theme() : null;
		return is_object( $theme ) ? sanitize_text_field( (string) $theme->get( 'Version' ) ) : '';
	}
}
