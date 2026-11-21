<?php
/**
 * Elementor Pro Forms assurance adapter.
 *
 * @package SiteAssure
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SiteAssure_Form_Adapter_Elementor extends SiteAssure_Form_Adapter_Abstract {

	/** First Elementor Pro release with the request-scoped submit-actions filter. */
	const ACTION_SUPPRESSION_MIN_VERSION = '4.0.3';

	/** First supplied Atomic Forms release with the public action registry contract. */
	const ATOMIC_ACTION_ISOLATION_MIN_VERSION = '4.2.3';

	/** Whether the signed Atomic action registry has already been isolated. */
	private $atomic_action_isolation_installed = false;

	/** Whether Atomic isolation failed during the authorized request. */
	private $atomic_action_isolation_failed = false;

	/** Request-scoped replacement objects keyed by their Atomic action type. */
	private $atomic_isolated_action_objects = array();

	/** Native upload field instance retained only during the signed request. */
	private $cloud_upload_handler = null;

	/** Keep Elementor's native file-to-email mapping without restoring extensions. */
	public function capture_cloud_upload_handler() {
		global $wp_filter;
		$hook = isset( $wp_filter['elementor_pro/forms/process'] ) ? $wp_filter['elementor_pro/forms/process'] : null;
		foreach ( is_object( $hook ) && isset( $hook->callbacks ) ? $hook->callbacks : array() as $callbacks ) {
			foreach ( $callbacks as $entry ) {
				$callback = isset( $entry['function'] ) ? $entry['function'] : null;
				if ( ! is_array( $callback ) || ! is_object( $callback[0] ) || 'set_file_fields_values' !== $callback[1]
					|| 'ElementorPro\\Modules\\Forms\\Fields\\Upload' !== get_class( $callback[0] ) || ! defined( 'ELEMENTOR_PRO_PATH' ) ) continue;
				$method = new ReflectionMethod( $callback[0], 'set_file_fields_values' );
				$source = realpath( $method->getFileName() );
				$native = realpath( ELEMENTOR_PRO_PATH . 'modules/forms/fields/upload.php' );
				if ( $source && $native && $source === $native ) {
					$this->cloud_upload_handler = $callback[0];
				}
			}
		}
	}

	/** Restore only native file mapping, then verify every exercised upload field. */
	public function process_cloud_uploads( $record, $ajax_handler = null ) {
		if ( ! $this->manager->is_cloud_elementor_forms_test_running() || $this->manager->is_cloud_elementor_atomic_test_running() ) return;
		if ( ! is_object( $record ) || ! method_exists( $record, 'get_form_settings' ) || ! $this->manager->is_cloud_elementor_forms_test_running( (string) $record->get_form_settings( 'id' ) ) ) return;
		if ( $this->cloud_upload_handler ) {
			$this->cloud_upload_handler->set_file_fields_values( $record, $ajax_handler );
		}
		if ( ! $this->manager->record_elementor_cloud_uploads( $record, (bool) $this->cloud_upload_handler )
			&& is_object( $ajax_handler ) && method_exists( $ajax_handler, 'add_error' ) ) {
			$ajax_handler->add_error( '_siteassure_upload', __( 'SiteAssure could not confirm processing of every controlled file upload.', 'site-assurance' ) );
		}
	}

	/** Return the adapter identifier. */
	public function get_id() {
		return 'elementor';
	}

	/** Return the provider label. */
	public function get_name() {
		return 'Elementor Forms';
	}

	/** Return the primary provider plugin file. */
	public function get_plugin_file() {
		return 'elementor-pro/elementor-pro.php';
	}

	/** Whether Elementor Pro Forms is available. */
	public function is_available() {
		return defined( 'ELEMENTOR_PRO_VERSION' ) || class_exists( '\\ElementorPro\\Plugin' );
	}

	/** Return the provider capabilities. */
	public function get_capabilities() {
		return array_merge( parent::get_capabilities(), array( 'cloud_transaction' => true ) );
	}

	/** Register passive outcome and cache hooks. */
	public function register() {
		add_action( 'elementor_pro/forms/process', array( $this, 'begin_real_submission' ), 1, 2 );
		add_action( 'elementor_pro/forms/new_record', array( $this, 'record_successful_submission' ), 100, 2 );
		add_action( 'save_post', array( $this, 'clear_cache' ), 30, 3 );
	}

	/**
	 * Register only the callbacks required by one authorized cloud request.
	 *
	 * Standard forms use Elementor's final submit-actions filter. Atomic forms
	 * lock the public action registry and enter Elementor's native controller
	 * directly so no later AJAX callback can restore a suppressed action.
	 */
	public function register_cloud_test_hooks() {
		if ( $this->manager->is_cloud_elementor_atomic_test_running() ) {
			add_action( 'wp_ajax_elementor_pro_atomic_forms_send_form', array( $this, 'process_atomic_cloud_submission' ), PHP_INT_MIN );
			add_action( 'wp_ajax_nopriv_elementor_pro_atomic_forms_send_form', array( $this, 'process_atomic_cloud_submission' ), PHP_INT_MIN );
			if ( did_action( 'init' ) && ! doing_action( 'init' ) ) {
				$this->install_atomic_cloud_action_isolation();
			} else {
				add_action( 'init', array( $this, 'install_atomic_cloud_action_isolation' ), PHP_INT_MAX );
			}
			return;
		}
		add_action( 'elementor_pro/forms/process', array( $this, 'begin_real_submission' ), PHP_INT_MIN, 2 );
		$this->register_cloud_test_post_process_hooks();
	}

	/**
	 * Lock the Atomic registry immediately before invoking Elementor's native
	 * controller. The controller sends the JSON response and terminates the AJAX
	 * request, so no later AJAX callback can restore a suppressed action.
	 */
	public function process_atomic_cloud_submission() {
		if ( ! $this->manager->is_cloud_elementor_atomic_test_running() ) {
			return;
		}

		$this->install_atomic_cloud_action_isolation();
		$controller = '\\ElementorPro\\Modules\\AtomicForm\\Atomic_Form_Controller';
		if ( ! $this->atomic_action_isolation_installed || $this->atomic_action_isolation_failed || ! class_exists( $controller ) || ! method_exists( $controller, 'ajax_send_form' ) ) {
			if ( ! $this->atomic_action_isolation_failed ) {
				$this->atomic_action_isolation_failed = true;
				$this->manager->record_elementor_atomic_action_isolation_failure(
					__( 'Elementor Atomic Forms did not expose the native controller required for a safe controlled test.', 'site-assurance' )
				);
			}
			wp_send_json_error( array( 'message' => __( 'The controlled Elementor Atomic Forms test was stopped before submission because its actions could not be isolated safely.', 'site-assurance' ) ), 409 );
		}

		$native_controller = new $controller();
		$native_controller->ajax_send_form();
	}

	/**
	 * Replace Atomic non-email actions with request-scoped no-ops and wrap the
	 * retained email action so the signed result proves what actually executed.
	 *
	 * Action_Runner exposes this registry as public API. The replacement occurs
	 * only after Elementor and third parties finish registering actions, and only
	 * for the one authorized AJAX request.
	 */
	public function install_atomic_cloud_action_isolation() {
		if ( ! $this->manager->is_cloud_elementor_atomic_test_running() ) {
			return;
		}

		$runner = '\\ElementorPro\\Modules\\AtomicForm\\Actions\\Action_Runner';
		$base   = '\\ElementorPro\\Modules\\AtomicForm\\Actions\\Action_Base';
		if ( ! class_exists( $runner ) || ! class_exists( $base ) || ! method_exists( $runner, 'get_registered_actions' ) || ! method_exists( $runner, 'register_action' ) ) {
			$this->atomic_action_isolation_failed = true;
			$this->manager->record_elementor_atomic_action_isolation_failure(
				__( 'Elementor Atomic Forms did not expose the public action registry required for a safe controlled test.', 'site-assurance' )
			);
			return;
		}

		$registered = call_user_func( array( $runner, 'get_registered_actions' ) );
		$registered = is_array( $registered ) ? $registered : array();
		$email      = isset( $registered['email'] ) ? $registered['email'] : null;
		if ( ! is_object( $email ) || ! is_a( $email, $base ) ) {
			$this->atomic_action_isolation_failed = true;
			$this->manager->record_elementor_atomic_action_isolation_failure(
				__( 'Elementor Atomic Forms did not register its Email action, so the controlled test was stopped.', 'site-assurance' )
			);
			return;
		}

		$manager = $this->manager;
		if ( empty( $this->atomic_isolated_action_objects['email'] ) ) {
			$email_proxy = new class( $email, $manager ) extends \ElementorPro\Modules\AtomicForm\Actions\Action_Base {
				private $original;
				private $manager;

				public function __construct( $original, $manager ) {
					$this->original = $original;
					$this->manager  = $manager;
				}

				public function get_type(): string {
					return 'email';
				}

				public function execute( array $form_data, array $widget_settings, array $context ): array {
					try {
						$result = $this->original->execute( $form_data, $widget_settings, $context );
					} catch ( Throwable $exception ) {
						$result = array(
							'status' => 'failed',
							'error'  => sanitize_text_field( $exception->getMessage() ),
						);
					}
					$this->manager->record_elementor_atomic_email_action_result( $context, $result );
					return is_array( $result ) ? $result : array( 'status' => 'failed', 'error' => 'Invalid Email action result.' );
				}
			};
			call_user_func( array( $runner, 'register_action' ), $email_proxy );
			$this->atomic_isolated_action_objects['email'] = $email_proxy;
		} elseif ( $email !== $this->atomic_isolated_action_objects['email'] ) {
			$this->atomic_action_isolation_failed = true;
			$this->manager->record_elementor_atomic_action_isolation_failure(
				__( 'The Elementor Atomic Email action registry changed after isolation, so the controlled test was stopped safely.', 'site-assurance' )
			);
			call_user_func( array( $runner, 'register_action' ), $this->atomic_isolated_action_objects['email'] );
		}

		$suppressed_types = array();
		foreach ( $registered as $type => $action ) {
			$type = sanitize_key( (string) $type );
			if ( ! $type || $this->is_allowed_atomic_cloud_action( $type ) || ! is_object( $action ) || ! is_a( $action, $base ) ) {
				continue;
			}
			$suppressed_types[] = $type;
			if ( isset( $this->atomic_isolated_action_objects[ $type ] ) && $action === $this->atomic_isolated_action_objects[ $type ] ) {
				continue;
			}
			$noop = new class( $type, $manager ) extends \ElementorPro\Modules\AtomicForm\Actions\Action_Base {
				private $type;
				private $manager;

				public function __construct( $type, $manager ) {
					$this->type    = $type;
					$this->manager = $manager;
				}

				public function get_type(): string {
					return $this->type;
				}

				public function execute( array $form_data, array $widget_settings, array $context ): array {
					unset( $form_data, $widget_settings );
					$this->manager->record_elementor_atomic_action_suppressed( $this->type, $context );
					return array(
						'status'  => 'success',
						'message' => 'Action suppressed by SiteAssure.',
					);
				}
			};
			call_user_func( array( $runner, 'register_action' ), $noop );
			$this->atomic_isolated_action_objects[ $type ] = $noop;
		}

		$this->atomic_action_isolation_installed = true;
		$this->manager->record_elementor_atomic_action_isolation_installed( array_keys( $registered ), $suppressed_types );
	}

	/** Register the allowlist and result hooks used after field processing. */
	private function register_cloud_test_post_process_hooks() {
		add_filter( 'elementor_pro/forms/submit_actions', array( $this, 'filter_cloud_test_submit_actions' ), PHP_INT_MAX, 3 );
		add_action( 'elementor_pro/forms/actions/after_run', array( $this, 'record_cloud_test_action' ), PHP_INT_MAX, 2 );
		add_action( 'elementor_pro/forms/new_record', array( $this, 'record_successful_submission' ), 100, 2 );
	}

	/** Record the beginning of a real or authorized Elementor submission. */
	public function begin_real_submission( $record, $ajax_handler = null ) {
		$id = $this->record_id( $record );
		if ( ! $id ) {
			return;
		}

		if ( $this->manager->is_cloud_elementor_forms_test_running() ) {
			$actions = is_object( $record ) && method_exists( $record, 'get_form_settings' )
				? $this->normalize_actions( $record->get_form_settings( 'submit_actions' ) )
				: array();
			$this->manager->record_elementor_cloud_processing_started( $id, $record, $this->describe_actions( $actions ) );
			$this->lock_cloud_test_post_process_hooks();
			// WP_Hook may not revisit callbacks added while this hook is cleared.
			// Native field processing already ran, so complete its file mapping now.
			$this->process_cloud_uploads( $record, $ajax_handler );
			return;
		}

		$this->manager->begin_real_form_request( $this->get_id(), $id, $this->record_name( $record ) );
	}

	/** Record successful completion of a real or authorized Elementor request. */
	public function record_successful_submission( $record, $ajax_handler = null ) {
		unset( $ajax_handler );
		$id = $this->record_id( $record );
		if ( ! $id ) {
			return;
		}

		if ( $this->manager->is_cloud_elementor_forms_test_running() ) {
			$this->manager->record_elementor_cloud_submission_complete( $record );
			return;
		}

		$this->manager->complete_real_form_request(
			$this->get_id(),
			$id,
			$this->record_name( $record ),
			'completed',
			__( 'Elementor Forms accepted a submission. No WordPress mail outcome was observed during the request.', 'site-assurance' )
		);
	}

	/**
	 * Remove callbacks registered after early authorization, then restore only
	 * SiteAssure's final action allowlist and result observers. This runs from the
	 * first generic process callback, before Elementor evaluates submit actions.
	 */
	private function lock_cloud_test_post_process_hooks() {
		$this->capture_cloud_upload_handler();
		foreach ( array( 'elementor_pro/forms/process', 'elementor_pro/forms/actions/after_run', 'elementor_pro/forms/mail_sent', 'elementor_pro/forms/new_record', 'cfdb_submit' ) as $hook ) {
			remove_all_actions( $hook );
		}
		foreach ( array( 'elementor_pro/forms/record/actions_before', 'elementor_pro/forms/submit_actions' ) as $hook ) {
			remove_all_filters( $hook );
		}
		$this->register_cloud_test_post_process_hooks();
	}

	/**
	 * Retain only the notification and redirect actions for the signed test.
	 *
	 * Elementor Pro 4.0.3 introduced this filter immediately before its action
	 * loop. Because the authorization layer first removes other callbacks on the
	 * same filter, this callback is the final request-scoped action allowlist.
	 *
	 * @param mixed $submit_actions Configured action identifiers.
	 * @param mixed $record Elementor form record.
	 * @param mixed $ajax_handler Elementor AJAX handler.
	 * @return array
	 */
	public function filter_cloud_test_submit_actions( $submit_actions, $record = null, $ajax_handler = null ) {
		unset( $ajax_handler );
		if ( ! $this->manager->is_cloud_elementor_forms_test_running() ) {
			return is_array( $submit_actions ) ? $submit_actions : array();
		}

		$form_id = $this->record_id( $record );
		if ( ! $form_id || ! $this->manager->is_cloud_elementor_forms_test_running( $form_id ) ) {
			return is_array( $submit_actions ) ? $submit_actions : array();
		}

		$configured = $this->normalize_actions( $submit_actions );
		$allowed    = array();
		$suppressed = array();
		foreach ( $configured as $action ) {
			if ( $this->is_allowed_cloud_action( $action ) ) {
				$allowed[] = $action;
			} else {
				$suppressed[] = $action;
			}
		}

		$this->manager->record_elementor_cloud_action_filter(
			$form_id,
			$this->describe_actions( $configured ),
			$this->describe_actions( $allowed ),
			$this->describe_actions( $suppressed )
		);
		return $allowed;
	}

	/** Record each action that Elementor actually ran after filtering. */
	public function record_cloud_test_action( $action, $exception = null ) {
		$this->manager->record_elementor_cloud_action_after_run( $action, $exception );
	}

	/** Clear the per-request inventory cache after Elementor content changes. */
	public function clear_cache( $post_id = 0, $post = null, $update = false ) {
		unset( $post_id, $post, $update );
		$this->forms_cache = null;
	}

	/** Return normalized Elementor form inventory. */
	public function get_forms() {
		if ( is_array( $this->forms_cache ) ) {
			return $this->forms_cache;
		}
		if ( ! $this->is_available() ) {
			return array();
		}

		$posts = get_posts(
			array(
				'post_type'      => array( 'page', 'post', 'elementor_library' ),
				'post_status'    => array( 'publish', 'private', 'draft' ),
				'posts_per_page' => -1,
				'meta_key'       => '_elementor_data',
			)
		);
		$forms = array();
		foreach ( $posts as $post ) {
			$data = json_decode( (string) get_post_meta( $post->ID, '_elementor_data', true ), true );
			if ( ! is_array( $data ) ) {
				continue;
			}
			$this->walk( $data, $post, $forms );
		}

		$migrated = $this->manager->migrate_elementor_form_identities( $forms );
		$this->manager->resolve_tracked_provider_ids( $this->get_id(), array_keys( $forms ) );
		$out = array();
		foreach ( $forms as $form ) {
			$form['placements'] = $this->manager->merge_rendered_form_placements( $this->get_id(), $form['id'], $form['placements'] );
			$out[] = $this->finalize_form( $form );
		}
		$this->forms_cache = $out;
		if ( $migrated ) do_action( 'siteassure_form_settings_changed' );
		return $out;
	}

	/** Refresh runtime readiness for tracked Elementor forms. */
	public function run_assurance( $source = 'scan', $force = false ) {
		unset( $source, $force );
		foreach ( $this->get_forms() as $form ) {
			if ( empty( $form['tracked'] ) ) {
				continue;
			}
			$runtime                        = isset( $form['runtime'] ) ? $form['runtime'] : array();
			$runtime['presence_status']     = empty( $form['placements'] ) ? 'critical' : 'pass';
			$runtime['validation_status']   = 'unknown';
			$runtime['notification_status'] = 'unknown';
			$runtime['last_checked_at']     = current_time( 'mysql', true );
			$this->save_runtime( $form['id'], $runtime );
		}
	}

	/** Build a browser transaction profile for one eligible Elementor form. */
	public function get_transaction_profile( $form_id, $form_url, $run_id, $inbox_address, $scenario = 'standard' ) {
		unset( $run_id, $scenario );
		$id = sanitize_text_field( (string) $form_id );
		if ( ! preg_match( '/^[A-Za-z0-9_-]{1,80}$/', $id ) ) {
			return new WP_Error( 'invalid_form', __( 'The Elementor form identifier is invalid.', 'site-assurance' ) );
		}

		foreach ( $this->get_forms() as $form ) {
			if ( (string) $form['id'] !== $id ) {
				continue;
			}
			if ( ! empty( $form['transaction_reason'] ) || empty( $form['transaction_supported'] ) ) {
				return new WP_Error(
					'unsupported_form',
					$form['transaction_reason'] ? $form['transaction_reason'] : __( 'This Elementor form is not eligible for a controlled transaction.', 'site-assurance' )
				);
			}

			$is_atomic = 'elementor_atomic' === ( isset( $form['implementation'] ) ? sanitize_key( $form['implementation'] ) : '' );
			$fields    = $is_atomic
				? $this->prepare_atomic_transaction_fields( isset( $form['_fields'] ) ? $form['_fields'] : array(), $inbox_address )
				: $this->prepare_standard_transaction_fields( isset( $form['_fields'] ) ? $form['_fields'] : array(), $inbox_address );

			if ( ! $fields ) {
				return new WP_Error( 'no_fields', $is_atomic ? __( 'No testable Elementor Atomic fields were found.', 'site-assurance' ) : __( 'No testable Elementor fields were found.', 'site-assurance' ) );
			}

			$selectors = SiteAssure_Utils::elementor_form_selectors( $id, $is_atomic );
			$selector = $selectors['form'];
			$submit_selector = $selectors['submit'];
			$suppressed_actions = isset( $form['_suppressed_actions'] ) && is_array( $form['_suppressed_actions'] ) ? $form['_suppressed_actions'] : array();
			$configured_actions = isset( $form['_configured_actions'] ) && is_array( $form['_configured_actions'] ) ? $form['_configured_actions'] : array();
			return array(
				'provider'               => 'elementor_forms',
				'form_url'               => esc_url_raw( $form_url ),
				'form_id'                => $id,
				'elementor_version'      => defined( 'ELEMENTOR_PRO_VERSION' ) ? ELEMENTOR_PRO_VERSION : '',
				'form_selector'          => $selector,
				'submit_selector'        => $submit_selector,
				'ajax_enabled'           => true,
				'entry_storage_expected' => false,
				'confirmation_type'      => 'message',
				'confirmation_url'       => null,
				'fields'                 => $fields,
				'workflow'               => array(
					'multi_step'     => false,
					'mode'           => 'single_page',
					'source'         => 'native',
					'implementation' => $is_atomic ? 'elementor_atomic' : 'elementor_forms_standard',
					'page_count'     => 1,
				),
				'compatibility'          => array(
					'multi_page'                       => false,
					'captcha_bypass'                   => true,
					'antispam_bypass'                  => true,
					'external_integrations_suppressed' => true,
					'action_suppression_supported'     => $is_atomic ? $this->supports_atomic_action_isolation() : $this->supports_action_suppression(),
					'action_suppression_required'      => ! empty( $suppressed_actions ),
					'configured_action_types'          => wp_list_pluck( $configured_actions, 'id' ),
					'suppressed_action_count'          => count( $suppressed_actions ),
					'suppressed_action_types'          => wp_list_pluck( $suppressed_actions, 'id' ),
					'suppressed_actions'               => $suppressed_actions,
					'unsafe_actions_detected'          => false,
					'unsafe_action_types'              => array(),
				),
				'antispam'               => $this->manager->get_transaction_antispam_profile( 'elementor_forms', $id, isset( $form['challenge_source'] ) ? $form['challenge_source'] : array() ),
			);
		}

		return new WP_Error( 'not_found', __( 'The Elementor form could not be found.', 'site-assurance' ) );
	}

	/** Prepare standard Elementor Pro fields for the cloud browser. */
	private function prepare_standard_transaction_fields( $configured_fields, $inbox_address ) {
		$fields = array();
		foreach ( (array) $configured_fields as $field ) {
			$custom = sanitize_key( isset( $field['custom_id'] ) ? $field['custom_id'] : ( isset( $field['id'] ) ? $field['id'] : '' ) );
			$type   = sanitize_key( isset( $field['field_type'] ) ? $field['field_type'] : 'text' );
			if ( ! $custom || in_array( $type, array( 'html', 'step', 'recaptcha', 'recaptcha_v3', 'recaptcha3', 'hcaptcha', 'turnstile', 'captcha', 'honeypot' ), true ) ) {
				continue;
			}

			$kind  = in_array( $type, array( 'upload', 'file' ), true ) ? 'file' : ( 'acceptance' === $type ? 'checkbox' : ( in_array( $type, array( 'textarea', 'email', 'tel', 'number', 'url', 'date', 'time', 'select', 'radio', 'checkbox', 'hidden' ), true ) ? $type : 'text' ) );
			$value = 'email' === $kind
				? sanitize_email( $inbox_address )
				: ( 'tel' === $kind ? '4165550142' : ( 'url' === $kind ? 'https://example.com/' : ( 'number' === $kind || 'checkbox' === $kind ? '1' : ( 'date' === $kind ? gmdate( 'Y-m-d' ) : ( 'time' === $kind ? '10:00' : 'SiteAssure Elementor test' ) ) ) ) );
			$profile_field = array(
				'name'     => 'form_fields[' . $custom . ']',
				'selector' => '#form-field-' . $custom . ', [name="form_fields[' . $custom . ']"], [name="form_fields[' . $custom . '][]"]',
				'kind'     => $kind,
				'value'    => $value,
				'values'   => array( $value ),
				'required' => ! empty( $field['required'] ),
			);
			if ( 'file' === $kind ) {
				$raw = isset( $field['allowed_file_types'] ) ? $field['allowed_file_types'] : ( isset( $field['file_types'] ) ? $field['file_types'] : '' );
				$extensions = preg_split( '/[\s,|]+/', strtolower( is_array( $raw ) ? implode( ',', $raw ) : (string) $raw ) );
				$profile_field['value'] = '';
				$profile_field['values'] = array();
				$multiple = ! empty( $field['allow_multiple_upload'] );
				$max_files = $multiple && ! empty( $field['max_files'] ) ? max( 1, min( 3, absint( $field['max_files'] ) ) ) : ( $multiple ? 3 : 1 );
				$max_size = ! empty( $field['file_sizes'] ) && is_numeric( $field['file_sizes'] ) ? (int) floor( (float) $field['file_sizes'] * MB_IN_BYTES ) : wp_max_upload_size();
				$max_size = max( 1, min( 25 * MB_IN_BYTES, wp_max_upload_size(), $max_size ) );
				$profile_field['upload'] = array(
					'allowed_extensions' => array_values( array_slice( array_unique( array_filter( array_map( 'sanitize_key', (array) $extensions ) ) ), 0, 30 ) ),
					'allowed_mime_types' => array(), 'multiple' => $multiple,
					'min_files' => ! empty( $field['required'] ) ? 1 : 0, 'max_files' => $max_files,
					'max_size_bytes' => $max_size,
				);
			}
			$fields[] = $profile_field;
		}
		return $fields;
	}

	/** Prepare Atomic child controls using their rendered name contract. */
	private function prepare_atomic_transaction_fields( $configured_fields, $inbox_address ) {
		$fields = array();
		foreach ( (array) $configured_fields as $field ) {
			$name = isset( $field['name'] ) ? (string) $field['name'] : '';
			$kind = sanitize_key( isset( $field['kind'] ) ? $field['kind'] : 'text' );
			if ( ! preg_match( '/^[A-Za-z0-9_-]{1,190}$/', $name ) || ! in_array( $kind, array( 'text', 'textarea', 'email', 'tel', 'number', 'url', 'date', 'time', 'select', 'radio', 'checkbox', 'hidden', 'file' ), true ) ) {
				continue;
			}
			$value = isset( $field['value'] ) && is_scalar( $field['value'] ) ? sanitize_text_field( (string) $field['value'] ) : '';
			if ( 'email' === $kind ) {
				$value = sanitize_email( $inbox_address );
			} elseif ( ! $value ) {
				$value = 'number' === $kind ? '1' : ( 'tel' === $kind ? '4165550100' : ( 'url' === $kind ? 'https://example.com/' : ( 'date' === $kind ? gmdate( 'Y-m-d' ) : ( 'time' === $kind ? '10:00' : ( in_array( $kind, array( 'checkbox', 'radio' ), true ) ? '1' : 'SiteAssure Elementor Atomic test' ) ) ) ) );
			}
			$profile_field = array(
				'name'     => $name,
				'selector' => ! empty( $field['selector'] ) ? substr( (string) $field['selector'], 0, 500 ) : '[name="' . $name . '"], [name="' . $name . '[]"]',
				'kind'     => $kind,
				'value'    => $value,
				'values'   => array( $value ),
				'required' => ! empty( $field['required'] ),
			);
			if ( 'file' === $kind ) {
				$profile_field['value'] = '';
				$profile_field['values'] = array();
				$profile_field['upload'] = isset( $field['upload'] ) && is_array( $field['upload'] ) ? $field['upload'] : array();
			}
			$fields[] = $profile_field;
		}
		return array_slice( $fields, 0, 100 );
	}

	/** Return a form identifier from an Elementor record. */
	private function record_id( $record ) {
		$id = is_object( $record ) && method_exists( $record, 'get_form_settings' )
			? sanitize_text_field( (string) $record->get_form_settings( 'id' ) ) : '';
		$document = isset( $_POST['post_id'] ) && is_scalar( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Elementor has validated the record's owning document.
		return $this->manager->elementor_event_form_id( $id, $document );
	}

	/** Return a form label from an Elementor record. */
	private function record_name( $record ) {
		return is_object( $record ) && method_exists( $record, 'get_form_settings' )
			? sanitize_text_field( (string) $record->get_form_settings( 'form_name' ) )
			: __( 'Elementor Form', 'site-assurance' );
	}

	/** Walk Elementor document data and collect Form widgets. */
	private function walk( $nodes, $post, &$forms ) {
		foreach ( (array) $nodes as $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}

			if ( isset( $node['widgetType'] ) && 'form' === $node['widgetType'] ) {
				$id       = SiteAssure_Utils::elementor_form_identity( $post->ID, $node['id'] ?? '' );
				$settings = isset( $node['settings'] ) && is_array( $node['settings'] ) ? $node['settings'] : array();
				if ( ! $id ) {
					continue;
				}

				$actions                = $this->normalize_actions( array_key_exists( 'submit_actions', $settings ) ? $settings['submit_actions'] : array( 'email' ) );
				$configured_actions     = $this->describe_actions( $actions );
				$suppressed_actions     = array_values(
					array_filter(
						$configured_actions,
						function ( $action ) {
							return ! $this->is_allowed_cloud_action( isset( $action['id'] ) ? $action['id'] : '' );
						}
					)
				);
				$fields                 = isset( $settings['form_fields'] ) && is_array( $settings['form_fields'] ) ? $settings['form_fields'] : array();
				$email                  = (bool) array_intersect( $actions, array( 'email', 'email_2', 'email2' ) );
				$suppression_supported = $this->supports_action_suppression();
				$transaction_supported = $email && ( empty( $suppressed_actions ) || $suppression_supported );

				$transaction_reason = '';
				if ( ! $email ) {
					$transaction_reason = $actions
						? __( 'An Elementor Email or Email 2 action is required for independent transaction verification. This form can still be monitored for visibility and real activity.', 'site-assurance' )
						: __( 'This Elementor form has no Actions After Submit. It can still be monitored for visibility and real activity, but controlled transaction testing is unavailable.', 'site-assurance' );
				} elseif ( $suppressed_actions && ! $suppression_supported ) {
					$transaction_reason = sprintf(
						/* translators: %s: minimum Elementor Pro version. */
						__( 'Elementor Pro %s or newer is required to suppress external form actions safely.', 'site-assurance' ),
						self::ACTION_SUPPRESSION_MIN_VERSION
					);
				}

				if ( ! isset( $forms[ $id ] ) ) {
					$form_name = isset( $settings['form_name'] ) ? $settings['form_name'] : '';
					$summary   = __( 'Elementor Forms is ready for controlled cloud testing.', 'site-assurance' );
					if ( $transaction_supported && $suppressed_actions ) {
						$summary = sprintf(
							/* translators: %d: number of configured Elementor actions suppressed during a controlled test. */
							_n( 'Elementor Forms is ready; %d configured action will be suppressed during a controlled test.', 'Elementor Forms is ready; %d configured actions will be suppressed during a controlled test.', count( $suppressed_actions ), 'site-assurance' ),
							count( $suppressed_actions )
						);
					} elseif ( ! $transaction_supported ) {
						$summary = __( 'Elementor Forms is available for visibility and real-activity monitoring; controlled transaction testing is unavailable.', 'site-assurance' );
					}

					$forms[ $id ] = array(
						'id'                    => $id,
						'title'                 => sanitize_text_field( $form_name ? $form_name : $post->post_title ),
						'status'                => $post->post_status,
						'placements'            => array(),
						'health'                => 'pass',
						'summary'               => $summary,
						'issues'                => array(),
						'mail_enabled'          => $email,
						'recipient'             => '',
						'last_modified'         => $post->post_modified_gmt,
						'fingerprint'           => SiteAssure_Utils::fingerprint( $node ),
						'edit_url'              => admin_url( 'post.php?post=' . absint( $post->ID ) . '&action=elementor' ),
						'challenge_source'      => array( 'fields' => $fields, 'settings' => $settings ),
						'_fields'               => $fields,
						'_configured_actions'   => $configured_actions,
						'_suppressed_actions'   => $suppressed_actions,
						'transaction_supported' => $transaction_supported,
						'transaction_reason'    => $transaction_reason,
					);
				}

				$forms[ $id ]['placements'][] = array(
					'id'          => absint( $post->ID ),
					'title'       => sanitize_text_field( $post->post_title ),
					'type'        => sanitize_key( $post->post_type ),
					'url'         => 'elementor_library' === $post->post_type || 'publish' !== $post->post_status || ! empty( $post->post_password ) ? '' : SiteAssure_Utils::form_page_permalink( $post->ID ),
					'is_template' => 'elementor_library' === $post->post_type,
				);
			}

			if ( $this->is_atomic_form_node( $node ) ) {
				$this->collect_atomic_form( $node, $post, $forms );
			}

			if ( isset( $node['elements'] ) ) {
				$this->walk( $node['elements'], $post, $forms );
			}
		}
	}

	/** Whether an Elementor document node is a v4 Atomic Form container. */
	private function is_atomic_form_node( $node ) {
		return is_array( $node )
			&& ( 'e-form' === ( isset( $node['elType'] ) ? $node['elType'] : '' )
				|| 'e-form' === ( isset( $node['widgetType'] ) ? $node['widgetType'] : '' ) );
	}

	/** Collect an Atomic Form and its request-safe controlled-test contract. */
	private function collect_atomic_form( $node, $post, &$forms ) {
		$id = SiteAssure_Utils::elementor_form_identity( $post->ID, $node['id'] ?? '' );
		if ( ! $id ) {
			return;
		}

		$settings           = isset( $node['settings'] ) && is_array( $node['settings'] ) ? $node['settings'] : array();
		$raw_actions        = array_key_exists( 'actions-after-submit', $settings )
			? $settings['actions-after-submit']
			: ( array_key_exists( 'email', $settings ) ? array( 'email' ) : array() );
		$actions            = $this->normalize_actions( $this->resolve_atomic_setting( $raw_actions ) );
		$configured_actions = $this->describe_atomic_actions( $actions );
		$suppressed_actions = array_values(
			array_filter(
				$configured_actions,
				function ( $action ) {
					return ! $this->is_allowed_atomic_cloud_action( isset( $action['id'] ) ? $action['id'] : '' );
				}
			)
		);
		$atomic_fields      = $this->collect_atomic_fields( isset( $node['elements'] ) ? $node['elements'] : array() );
		$testable_fields    = $atomic_fields;
		$form_name          = $this->resolve_atomic_setting( array_key_exists( 'form-name', $settings ) ? $settings['form-name'] : 'Form' );
		$form_name          = is_scalar( $form_name ) ? sanitize_text_field( (string) $form_name ) : '';
		$email              = (bool) array_filter( $actions, array( $this, 'is_allowed_atomic_cloud_action' ) );
		$isolation_supported = $this->supports_atomic_action_isolation();
		$transaction_supported = $email && $testable_fields && $isolation_supported;
		$reason = '';
		if ( ! $actions ) {
			$reason = __( 'This Elementor Atomic Form has no Actions After Submit. Visibility monitoring remains available, but a controlled test needs an Email action for independent verification.', 'site-assurance' );
		} elseif ( ! $email ) {
			$reason = __( 'An Elementor Atomic Email action is required for independent transaction verification. Visibility monitoring remains available.', 'site-assurance' );
		} elseif ( ! $testable_fields ) {
			$reason = __( 'No testable Elementor Atomic fields were found. Visibility monitoring remains available.', 'site-assurance' );
		} elseif ( ! $isolation_supported ) {
			$reason = sprintf(
				/* translators: %s: minimum Elementor Pro version. */
				__( 'Elementor Pro %s or newer is required to isolate Atomic form actions safely.', 'site-assurance' ),
				self::ATOMIC_ACTION_ISOLATION_MIN_VERSION
			);
		}

		if ( ! isset( $forms[ $id ] ) ) {
			$summary = $transaction_supported
				? __( 'Elementor Atomic Form is ready for controlled cloud testing.', 'site-assurance' )
				: __( 'Elementor Atomic Form is available for frontend visibility monitoring.', 'site-assurance' );
			if ( $transaction_supported && $suppressed_actions ) {
				$summary = sprintf(
					/* translators: %d: number of Atomic actions suppressed during a controlled test. */
					_n( 'Elementor Atomic Form is ready; %d non-email action will be suppressed during a controlled test.', 'Elementor Atomic Form is ready; %d non-email actions will be suppressed during a controlled test.', count( $suppressed_actions ), 'site-assurance' ),
					count( $suppressed_actions )
				);
			}
			$forms[ $id ] = array(
				'id'                    => $id,
				'title'                 => $form_name ? $form_name : sanitize_text_field( $post->post_title ),
				'status'                => $post->post_status,
				'placements'            => array(),
				'health'                => 'pass',
				'summary'               => $summary,
				'issues'                => array(),
				'mail_enabled'          => $email,
				'recipient'             => '',
				'last_modified'         => $post->post_modified_gmt,
				'fingerprint'           => SiteAssure_Utils::fingerprint( $node ),
				'edit_url'              => admin_url( 'post.php?post=' . absint( $post->ID ) . '&action=elementor' ),
				'challenge_source'      => $node,
				'_fields'               => $testable_fields,
				'_configured_actions'   => $configured_actions,
				'_suppressed_actions'   => $suppressed_actions,
				'implementation'        => 'elementor_atomic',
				'monitoring_scope'       => $transaction_supported ? __( 'Visibility and controlled cloud testing.', 'site-assurance' ) : __( 'Visibility only.', 'site-assurance' ),
				'transaction_supported' => $transaction_supported,
				'transaction_reason'    => $reason,
			);
		}

		$forms[ $id ]['placements'][] = array(
			'id'          => absint( $post->ID ),
			'title'       => sanitize_text_field( $post->post_title ),
			'type'        => sanitize_key( $post->post_type ),
			'url'         => 'elementor_library' === $post->post_type || 'publish' !== $post->post_status || ! empty( $post->post_password ) ? '' : SiteAssure_Utils::form_page_permalink( $post->ID ),
			'is_template' => 'elementor_library' === $post->post_type,
		);
	}

	/** Return privacy-safe field metadata from nested Atomic child widgets. */
	private function collect_atomic_fields( $nodes ) {
		$fields = array();
		foreach ( (array) $nodes as $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}
			$kind_map = array(
				'e-form-input'        => 'text',
				'e-form-textarea'     => 'textarea',
				'e-form-select'       => 'select',
				'e-form-checkbox'     => 'checkbox',
				'e-form-radio-button' => 'radio',
				'e-form-date-picker'  => 'date',
				'e-form-time-picker'  => 'time',
				'e-form-file-upload'  => 'file',
			);
			$element_type = sanitize_key( isset( $node['elType'] ) ? $node['elType'] : '' );
			$widget_type  = sanitize_key( isset( $node['widgetType'] ) ? $node['widgetType'] : '' );
			$type         = isset( $kind_map[ $element_type ] ) ? $element_type : $widget_type;
			if ( isset( $kind_map[ $type ] ) ) {
				$settings = isset( $node['settings'] ) && is_array( $node['settings'] ) ? $this->resolve_atomic_setting( $node['settings'] ) : array();
				$settings = is_array( $settings ) ? $settings : array();
				$element_id = isset( $node['id'] ) && is_scalar( $node['id'] ) ? sanitize_text_field( (string) $node['id'] ) : '';
				$name = isset( $settings['name'] ) && is_scalar( $settings['name'] ) ? (string) $settings['name'] : '';
				if ( ! $name && isset( $settings['_cssid'] ) && is_scalar( $settings['_cssid'] ) ) {
					$name = (string) $settings['_cssid'];
				}
				if ( ! $name && isset( $node['id'] ) && is_scalar( $node['id'] ) ) {
					$name = (string) $node['id'];
				}
				$name = sanitize_text_field( $name );
				if ( preg_match( '/^[A-Za-z0-9_-]{1,190}$/', $name ) && empty( $settings['readonly'] ) ) {
					$selector_parts = array();
					if ( preg_match( '/^[A-Za-z0-9_-]{1,190}$/', $element_id ) ) {
						$interaction_selector = '[data-interaction-id="' . $element_id . '"]';
						foreach ( array( 'input', 'textarea', 'select' ) as $control_tag ) {
							$selector_parts[] = $control_tag . $interaction_selector;
							$selector_parts[] = $interaction_selector . ' ' . $control_tag;
						}
					}
					$css_id = isset( $settings['_cssid'] ) && is_scalar( $settings['_cssid'] ) ? sanitize_text_field( (string) $settings['_cssid'] ) : '';
					if ( preg_match( '/^[A-Za-z0-9_-]{1,190}$/', $css_id ) ) {
						foreach ( array( 'input', 'textarea', 'select' ) as $control_tag ) {
							$selector_parts[] = $control_tag . '#' . $css_id;
							$selector_parts[] = '#' . $css_id . ' ' . $control_tag;
						}
					}
					$selector_parts[] = '[name="' . $name . '"]';
					$selector_parts[] = '[name="' . $name . '[]"]';
					$kind = $kind_map[ $type ];
					if ( 'e-form-input' === $type ) {
						$input_type = sanitize_key( isset( $settings['type'] ) ? $settings['type'] : 'text' );
						$kind = in_array( $input_type, array( 'email', 'tel', 'number', 'url' ), true ) ? $input_type : 'text';
					}
					$value = isset( $settings['value'] ) && is_scalar( $settings['value'] ) ? sanitize_text_field( (string) $settings['value'] ) : '';
					if ( 'select' === $kind && ! $value && ! empty( $settings['options'] ) && is_array( $settings['options'] ) ) {
						foreach ( $settings['options'] as $option ) {
							$option_value = is_array( $option ) && isset( $option['value'] ) && is_scalar( $option['value'] ) ? sanitize_text_field( (string) $option['value'] ) : '';
							if ( $option_value && 'empty' !== $option_value ) {
								$value = $option_value;
								break;
							}
						}
					}
					$key = $kind . ':' . $name;
					if ( ! isset( $fields[ $key ] ) ) {
						$fields[ $key ] = array(
							'name'     => $name,
							'selector' => implode( ', ', array_values( array_unique( $selector_parts ) ) ),
							'kind'     => $kind,
							'value'    => $value,
							'required' => ! empty( $settings['required'] ),
						);
						if ( 'file' === $kind ) {
							$raw = isset( $settings['file-types'] ) ? $settings['file-types'] : ( isset( $settings['allowed-file-types'] ) ? $settings['allowed-file-types'] : ( isset( $settings['allowed_file_types'] ) ? $settings['allowed_file_types'] : '' ) );
							$extensions = preg_split( '/[\s,|]+/', strtolower( is_array( $raw ) ? implode( ',', $raw ) : (string) $raw ) );
							$max_mb = isset( $settings['max-file-size'] ) && is_numeric( $settings['max-file-size'] ) ? (float) $settings['max-file-size'] : 0;
							$max_files = ! empty( $settings['multiple'] ) && isset( $settings['max-files'] ) && is_numeric( $settings['max-files'] ) ? absint( $settings['max-files'] ) : 1;
							$fields[ $key ]['upload'] = array(
								'allowed_extensions' => array_values( array_slice( array_unique( array_filter( array_map( 'sanitize_key', (array) $extensions ) ) ), 0, 30 ) ),
								'allowed_mime_types' => array(), 'multiple' => ! empty( $settings['multiple'] ),
								'min_files' => ! empty( $settings['required'] ) ? 1 : 0, 'max_files' => max( 1, min( 3, $max_files ) ),
								'max_size_bytes' => $max_mb > 0 ? absint( $max_mb * MB_IN_BYTES ) : null,
							);
						}
					} elseif ( ! empty( $settings['required'] ) ) {
						$fields[ $key ]['required'] = true;
					}
				}
			}
			if ( isset( $node['elements'] ) && ! $this->is_atomic_form_node( $node ) ) {
				foreach ( $this->collect_atomic_fields( $node['elements'] ) as $child_field ) {
					$key = $child_field['kind'] . ':' . $child_field['name'];
					if ( ! isset( $fields[ $key ] ) ) {
						$fields[ $key ] = $child_field;
					}
				}
			}
		}
		return array_values( array_slice( $fields, 0, 100, true ) );
	}

	/** Resolve Elementor Atomic prop wrappers without depending on Pro internals. */
	private function resolve_atomic_setting( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		if ( ! empty( $value['$$type'] ) && array_key_exists( 'value', $value ) ) {
			return $this->resolve_atomic_setting( $value['value'] );
		}
		return array_map( array( $this, 'resolve_atomic_setting' ), $value );
	}

	/** Normalize Elementor action settings into unique action IDs. */
	private function normalize_actions( $actions ) {
		$normalized = array();
		foreach ( (array) $actions as $action ) {
			if ( is_array( $action ) ) {
				$action = isset( $action['type'] ) ? $action['type'] : ( isset( $action['id'] ) ? $action['id'] : '' );
			}
			$action = sanitize_key( (string) $action );
			if ( $action && ! in_array( $action, $normalized, true ) ) {
				$normalized[] = $action;
			}
		}
		return array_slice( $normalized, 0, 50 );
	}

	/** Whether an action may run during a controlled cloud transaction. */
	private function is_allowed_cloud_action( $action ) {
		return in_array( sanitize_key( (string) $action ), array( 'email', 'email_2', 'email2', 'redirect' ), true );
	}

	/** Whether an Atomic action is an independently verifiable email action. */
	private function is_allowed_atomic_cloud_action( $action ) {
		return (bool) preg_match( '/^email(?:_\d+)?$/', sanitize_key( (string) $action ) );
	}

	/** Whether the installed Elementor Pro version supports action filtering. */
	private function supports_action_suppression() {
		return defined( 'ELEMENTOR_PRO_VERSION' )
			&& version_compare( (string) ELEMENTOR_PRO_VERSION, self::ACTION_SUPPRESSION_MIN_VERSION, '>=' );
	}

	/** Whether this Elementor Pro release exposes Atomic's public action registry. */
	private function supports_atomic_action_isolation() {
		return defined( 'ELEMENTOR_PRO_VERSION' )
			&& version_compare( (string) ELEMENTOR_PRO_VERSION, self::ATOMIC_ACTION_ISOLATION_MIN_VERSION, '>=' )
			&& class_exists( '\\ElementorPro\\Modules\\AtomicForm\\Actions\\Action_Runner' )
			&& class_exists( '\\ElementorPro\\Modules\\AtomicForm\\Actions\\Action_Base' )
			&& class_exists( '\\ElementorPro\\Modules\\AtomicForm\\Atomic_Form_Controller' )
			&& method_exists( '\\ElementorPro\\Modules\\AtomicForm\\Actions\\Action_Runner', 'get_registered_actions' )
			&& method_exists( '\\ElementorPro\\Modules\\AtomicForm\\Actions\\Action_Runner', 'register_action' )
			&& method_exists( '\\ElementorPro\\Modules\\AtomicForm\\Atomic_Form_Controller', 'ajax_send_form' );
	}

	/** Return stable Atomic action descriptors without reading custom admin labels. */
	private function describe_atomic_actions( $actions ) {
		$labels = array(
			'email'               => 'Email',
			'collect-submissions' => 'Collect Submissions',
			'webhook'             => 'Webhook',
		);
		$described = array();
		foreach ( $this->normalize_actions( $actions ) as $action ) {
			$label = isset( $labels[ $action ] )
				? $labels[ $action ]
				: ( preg_match( '/^email_(\d+)$/', $action, $matches ) ? 'Email ' . absint( $matches[1] ) : ucwords( str_replace( array( '-', '_' ), ' ', $action ) ) );
			$described[] = array(
				'id'       => $action,
				'label'    => wp_html_excerpt( sanitize_text_field( $label ), 100, '…' ),
				'category' => $this->action_category( $action ),
			);
		}
		return $described;
	}

	/** Return privacy-safe descriptors for action identifiers. */
	private function describe_actions( $actions ) {
		$described = array();
		foreach ( $this->normalize_actions( $actions ) as $action ) {
			$described[] = array(
				'id'       => $action,
				'label'    => $this->action_label( $action ),
				'category' => $this->action_category( $action ),
			);
		}
		return $described;
	}

	/** Resolve the provider's own action label when its registrar is available. */
	private function action_label( $action ) {
		$action = sanitize_key( (string) $action );
		if ( class_exists( '\\ElementorPro\\Plugin' ) ) {
			try {
				$plugin = \ElementorPro\Plugin::instance();
				$module = is_object( $plugin ) && isset( $plugin->modules_manager ) ? $plugin->modules_manager->get_modules( 'forms' ) : null;
				$object = is_object( $module ) && isset( $module->actions_registrar ) ? $module->actions_registrar->get( $action ) : null;
				if ( is_object( $object ) && method_exists( $object, 'get_label' ) ) {
					$label = sanitize_text_field( (string) $object->get_label() );
					if ( $label ) {
						return wp_html_excerpt( $label, 100, '…' );
					}
				}
			} catch ( Throwable $exception ) {
				// Fall back to the stable labels below when internals differ.
			}
		}

		$labels = array(
			'email'            => 'Email',
			'email_2'          => 'Email 2',
			'email2'           => 'Email 2',
			'redirect'         => 'Redirect',
			'webhook'          => 'Webhook',
			'mailchimp'        => 'MailChimp',
			'drip'             => 'Drip',
			'activecampaign'   => 'ActiveCampaign',
			'getresponse'      => 'GetResponse',
			'convertkit'       => 'ConvertKit',
			'mailerlite'       => 'MailerLite',
			'mailpoet'         => 'MailPoet',
			'mailpoet3'        => 'MailPoet',
			'slack'            => 'Slack',
			'discord'          => 'Discord',
			'popup'            => 'Popup',
			'save-to-database' => 'Collect Submissions',
			'collect-submissions' => 'Collect Submissions',
		);
		if ( isset( $labels[ $action ] ) ) {
			return $labels[ $action ];
		}

		$humanized = trim( ucwords( str_replace( array( '-', '_' ), ' ', $action ) ) );
		return $humanized ? wp_html_excerpt( sanitize_text_field( $humanized ), 100, '…' ) : __( 'Email opt-in', 'site-assurance' );
	}

	/** Classify actions for privacy-safe cloud evidence and generic fallbacks. */
	private function action_category( $action ) {
		$action = sanitize_key( (string) $action );
		if ( in_array( $action, array( 'mailchimp', 'drip', 'activecampaign', 'getresponse', 'convertkit', 'mailerlite', 'mailpoet', 'mailpoet3' ), true ) ) {
			return 'email_optin';
		}
		if ( in_array( $action, array( 'save-to-database', 'collect-submissions' ), true ) ) {
			return 'entry_storage';
		}
		if ( in_array( $action, array( 'webhook', 'slack', 'discord' ), true ) ) {
			return 'external_delivery';
		}
		if ( 'popup' === $action ) {
			return 'interface';
		}
		if ( in_array( $action, array( 'email', 'email_2', 'email2' ), true ) || preg_match( '/^email_\d+$/', $action ) ) {
			return 'email';
		}
		if ( 'redirect' === $action ) {
			return 'redirect';
		}
		return 'external';
	}
}
