<?php
/**
 * Local form inventory, configuration auditing, and mail handoff testing.
 *
 * @package SiteAssure
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Schema sanitizers are implemented in SiteAssure_Utils and validate input types
// as well as values. Register them so PHPCS can follow these explicit boundaries.
// phpcs:set WordPress.Security.ValidatedSanitizedInput customSanitizingFunctions[] siteassure_sanitize_request

class SiteAssure_Form_Auditor {

	/**
	 * Version of the rendered-HTML identifier extractor used by URL-cache entries.
	 *
	 * Increment this only when supported provider markup or extraction rules change.
	 */
	const FRONTEND_FORM_EXTRACTOR_VERSION = 7;

	/** Final-URL attribution and navigation-priority cache format. */
	const FRONTEND_FORM_DISCOVERY_VERSION = 1;

	const FRONTEND_FORM_DIAGNOSTIC_URL_LIMIT = 1000;

	/**
	 * Logger.
	 *
	 * @var SiteAssure_Logger
	 */
	private $logger;

	/**
	 * Cloud client used only to correlate local form-access failures with the
	 * independent browser visibility monitor.
	 *
	 * @var SiteAssure_Cloud|null
	 */
	private $cloud = null;

	/**
	 * Registered form-provider adapters.
	 *
	 * @var SiteAssure_Form_Adapter_Interface[]
	 */
	private $adapters = array();

	/**
	 * Browser challenge compatibility registry.
	 *
	 * @var SiteAssure_Challenge_Protection
	 */
	private $challenge_protection;

	/**
	 * Per-request Contact Form 7 audit cache.
	 *
	 * @var array|null
	 */
	private $cf7_forms_cache = null;

	/**
	 * Whether the current request is an isolated synthetic form check.
	 *
	 * @var bool
	 */
	private $synthetic_test_running = false;

	/**
	 * Contact Form 7 form ID currently undergoing an authorized synthetic check.
	 *
	 * @var int
	 */
	private $synthetic_test_form_id = 0;

	/**
	 * Request-scoped authorized cloud transaction test context.
	 *
	 * The context contains only a run identifier, form identifier, one-time
	 * authorization, receiving address, and privacy-safe outcome counters.
	 *
	 * @var array
	 */
	private $cloud_form_test_context = array();
	private $gravity_forms_safety;

	/** Scoped to the private, signed Formidable registration test. */
	private $formidable_registration_test = array();

	/** Whether Formidable entry cleanup has been scheduled for shutdown. */
	private $formidable_cleanup_scheduled = false;

	/**
	 * Whether outbound WordPress mail is being intercepted for a notification handoff check.
	 *
	 * @var bool
	 */
	private $mail_intercept_active = false;

	/**
	 * Number of WordPress mail calls observed during the current handoff check.
	 *
	 * @var int
	 */
	private $mail_intercept_count = 0;

	/**
	 * Number of intercepted calls missing a recipient, subject, or message.
	 *
	 * @var int
	 */
	private $mail_intercept_invalid = 0;

	/**
	 * Original pre_wp_mail hook object suspended during a handoff check.
	 *
	 * @var mixed
	 */
	private $mail_intercept_suspended_hook = null;

	/**
	 * Whether pre_wp_mail existed before the handoff check.
	 *
	 * @var bool
	 */
	private $mail_intercept_had_hook = false;

	/**
	 * Provider/form context for one real frontend submission request.
	 *
	 * No submitted values or message content are retained.
	 *
	 * @var array
	 */
	private $real_form_context = array();

	/**
	 * Provider-qualified form context for an individual real notification.
	 *
	 * This is separate from the submission request context so background email
	 * jobs can still be linked to the correct form.
	 *
	 * @var array
	 */
	private $provider_mail_context = array();
	private $mail_action_context = array();

	/**
	 * Per-request frontend response cache keyed by form placement URL.
	 *
	 * @var array
	 */
	private $presence_response_cache = array();

	/** Whether the current request is a presence-only recovery attempt. */
	private $presence_retry_running = false;

	/**
	 * Request-scoped map of supported forms found in rendered frontend pages.
	 *
	 * @var array|null
	 */
	private $frontend_placement_map = null;

	/** Provider form identifiers already resolved during this request. */
	private $discovery_form_ids = array();

	/**
	 * Constructor.
	 *
	 * @param SiteAssure_Logger $logger Logger.
	 */
	public function __construct( SiteAssure_Logger $logger ) {
		$this->logger               = $logger;
		$this->challenge_protection = new SiteAssure_Challenge_Protection();
		$this->gravity_forms_safety = new SiteAssure_Gravity_Forms_Safety( $this );
		$this->adapters = array(
			'cf7'          => new SiteAssure_Form_Adapter_CF7( $this, $logger ),
			'wpforms'      => new SiteAssure_Form_Adapter_WPForms( $this, $logger ),
			'gravityforms' => new SiteAssure_Form_Adapter_Gravity_Forms( $this, $logger ),
			'formidable'   => new SiteAssure_Form_Adapter_Formidable( $this, $logger ),
			'elementor'    => new SiteAssure_Form_Adapter_Elementor( $this, $logger ),
			'divi'         => new SiteAssure_Form_Adapter_Divi( $this, $logger ),
			'ninjaforms'   => new SiteAssure_Form_Adapter_Ninja_Forms( $this, $logger ),
		);
	}

	/** Set the cloud client after both objects have been constructed. */
	public function set_cloud( SiteAssure_Cloud $cloud ) {
		$this->cloud = $cloud;
	}

	/**
	 * Register form-related utilities.
	 *
	 * @return void
	 */
	public function register() {
		$this->gravity_forms_safety->register();
		add_action( 'update_option_siteassure_settings', array( $this, 'clear_form_inventory_cache' ), 10, 0 );
		foreach ( $this->adapters as $adapter ) {
			$adapter->register();
		}

		add_action( 'wp_ajax_siteassure_send_mail_test', array( $this, 'ajax_send_mail_test' ) );
		add_action( 'wp_ajax_siteassure_form_location_discovery_start', array( $this, 'ajax_start_form_location_discovery' ) );
		add_action( 'wp_ajax_siteassure_form_location_discovery_batch', array( $this, 'ajax_run_form_location_discovery_batch' ) );
		add_action( 'wpcf7_before_send_mail', array( $this, 'begin_cf7_real_submission' ), 1, 3 );
		add_filter( 'wpcf7_submission_result', array( $this, 'record_cf7_submission_result' ), 100, 2 );
		add_filter( 'ninja_forms_run_action_settings', array( $this, 'observe_ninja_mail_action' ), PHP_INT_MAX, 2 );
		add_action( 'ninja_forms_after_submission', array( $this, 'clear_mail_action_context' ), PHP_INT_MAX );
		add_action( 'wp_mail_succeeded', array( $this, 'record_mail_success' ), 100, 1 );
		add_action( 'wp_mail_failed', array( $this, 'record_mail_failure' ), 100, 1 );
		add_action( 'siteassure_run_form_assurance', array( $this, 'run_change_triggered_assurance' ) );
		add_action( 'siteassure_retry_form_presence', array( $this, 'retry_form_presence' ), 10, 2 );
		add_action( 'siteassure_upgrade_form_presence', array( $this, 'upgrade_form_presence_retries' ) );
		add_action( 'siteassure_upgrade_elementor_discovery', array( $this, 'upgrade_elementor_discovery' ) );
		add_action( 'init', array( $this, 'ensure_presence_retries' ), 25 );
		add_action( 'siteassure_discover_form_placements_batch', array( $this, 'run_form_location_discovery_cron_batch' ) );
		add_action( 'siteassure_upgrade_form_url_discovery', array( $this, 'upgrade_form_url_discovery' ) );
		add_action( 'siteassure_upgrade_multilingual_form_discovery', array( $this, 'upgrade_multilingual_form_discovery' ) );
		add_action( 'siteassure_discover_edited_form_page', array( $this, 'discover_edited_form_page' ), 10, 1 );
		add_action( 'save_post_wpcf7_contact_form', array( $this, 'schedule_change_triggered_assurance' ), 30, 3 );
		add_action( 'save_post', array( $this, 'schedule_form_discovery_for_post' ), 50, 3 );
		add_action( 'deleted_post', array( $this, 'remove_form_discovery_post' ), 50, 1 );
		add_action( 'upgrader_process_complete', array( $this, 'schedule_after_upgrade' ), 30, 2 );
		add_action( 'activated_plugin', array( $this, 'schedule_change_triggered_assurance' ), 30, 2 );
		add_action( 'deactivated_plugin', array( $this, 'schedule_change_triggered_assurance' ), 30, 2 );
		add_action( 'switch_theme', array( $this, 'schedule_change_triggered_assurance' ), 30, 3 );

		// Maspik 2.5.5+ exposes this documented filter for conditional CF7 exemptions.
		// SiteAssure returns true only during its request-scoped synthetic check.
		add_filter( 'maspik_disable_cf7_spam_check', array( $this, 'disable_maspik_for_authorized_cf7_test' ), PHP_INT_MAX, 2 );
		add_filter( 'maspik_disable_elementor_spam_check', array( $this, 'disable_maspik_for_authorized_elementor_test' ), PHP_INT_MAX, 3 );
		add_filter( 'maspik_disable_gravityforms_spam_check', array( $this, 'disable_maspik_for_authorized_gravity_forms_test' ), PHP_INT_MAX, 3 );
		add_filter( 'maspik_disable_wpforms_spam_check', array( $this, 'disable_maspik_for_authorized_wpforms_test' ), PHP_INT_MAX, 2 );
		add_filter( 'maspik_disable_elementor_atomic_forms_spam_check', array( $this, 'disable_maspik_for_authorized_elementor_atomic_test' ), PHP_INT_MAX, 4 );
		add_filter( 'maspik/skip_check', array( $this, 'skip_maspik_for_authorized_formidable_or_divi_test' ), PHP_INT_MAX, 2 );
		add_action( 'maspik/blocked', array( $this, 'record_maspik_cloud_test_block' ), 10, 2 );
		add_filter( 'elementor_pro/atomic_forms/spam_check', array( $this, 'bypass_authorized_elementor_atomic_spam_check' ), PHP_INT_MAX, 4 );
		foreach ( array( 'recaptcha', 'recaptcha_v3', 'recaptcha3', 'hcaptcha', 'turnstile', 'captcha' ) as $elementor_challenge ) {
			add_action( 'elementor_pro/forms/validation/' . $elementor_challenge, array( $this, 'bypass_elementor_native_challenge_validation' ), 1, 3 );
		}
		add_filter( 'elementor_pro/forms/validation/skip_types', array( $this, 'skip_authorized_elementor_challenge_types' ), PHP_INT_MAX, 1 );
		add_filter( 'wpcf7_skip_spam_check', array( $this, 'skip_spam_for_authorized_cloud_test' ), PHP_INT_MAX, 1 );
		add_filter( 'wpforms_process_bypass_captcha', array( $this, 'bypass_wpforms_captcha_for_authorized_test' ), PHP_INT_MAX, 3 );
		add_filter( 'wpforms_process_anti_spam_honeypot_bypass', array( $this, 'bypass_wpforms_honeypot_for_authorized_test' ), PHP_INT_MAX, 3 );
		add_filter( 'wpforms_frontend_recaptcha_disable', array( $this, 'disable_wpforms_frontend_captcha_for_authorized_test' ), PHP_INT_MAX, 1 );
		add_filter( 'wpforms_frontend_form_data', array( $this, 'disable_wpforms_form_captcha_for_authorized_test' ), PHP_INT_MAX, 1 );
		add_filter( 'wpforms_process_before_form_data', array( $this, 'disable_wpforms_form_captcha_for_authorized_test' ), PHP_INT_MAX, 1 );
		add_filter( 'wpforms_process_before_form_data', array( $this, 'suppress_wpforms_provider_connections' ), PHP_INT_MAX, 2 );
		add_action( 'wpforms_process_anti_spam_entry_marked_as_spam', array( $this, 'record_wpforms_cloud_spam_entry' ), PHP_INT_MAX, 2 );
		add_filter( 'wpforms_process_is_block_submission_by_spam_filtering_enabled', array( $this, 'allow_authorized_wpforms_spam_test' ), PHP_INT_MAX, 1 );
		add_filter( 'wpforms_emails_send_email_data', array( $this, 'reroute_authorized_wpforms_mail_data' ), PHP_INT_MAX, 2 );
		add_filter( 'wpcf7_mail_components', array( $this, 'reroute_authorized_cf7_mail_components' ), PHP_INT_MAX, 3 );
		add_filter( 'wpcf7_additional_mail', array( $this, 'suppress_authorized_cf7_additional_mail' ), PHP_INT_MAX, 2 );
		add_filter( 'et_contact_page_email_to', array( $this, 'reroute_authorized_divi_recipient' ), PHP_INT_MAX, 1 );
		add_filter( 'wp_mail', array( $this, 'reroute_authorized_cloud_test_mail' ), PHP_INT_MAX, 1 );
		add_filter( 'pre_wp_mail', array( $this, 'simulate_authorized_cloud_test_mail_failure' ), PHP_INT_MAX, 2 );
		add_filter( 'wp_handle_upload', array( $this, 'record_authorized_cloud_upload_path' ), PHP_INT_MAX, 2 );
	}

	/**
	 * Bypass Maspik only for the one Contact Form 7 form currently undergoing
	 * SiteAssure's authorized internal processing check.
	 *
	 * This does not disable Maspik globally and never applies to visitor requests.
	 *
	 * @param bool $disable Existing disable decision.
	 * @param int  $form_id Contact Form 7 form ID supplied by Maspik.
	 * @return bool
	 */
	public function disable_maspik_for_authorized_cf7_test( $disable, $form_id = 0 ) {
		if ( $disable ) {
			return true;
		}

		$authorized = $this->synthetic_test_running
			&& $this->synthetic_test_form_id > 0
			&& absint( $form_id ) === $this->synthetic_test_form_id;
		if ( $authorized ) {
			$this->record_cloud_antispam_bypass( 'maspik', 'maspik_disable_cf7_spam_check' );
		}
		return $authorized;
	}

	/** Maspik's documented Elementor exemption, limited to the signed form context. */
	public function disable_maspik_for_authorized_elementor_test( $disable, $form_name = '', $record = null ) {
		if ( $disable || ! $this->is_cloud_elementor_forms_test_running() ) { return (bool) $disable; }
		$id = is_object( $record ) && method_exists( $record, 'get_form_settings' ) ? sanitize_text_field( (string) $record->get_form_settings( 'id' ) ) : '';
		$authorized = $id && $this->is_cloud_elementor_forms_test_running( $id );
		if ( $authorized ) {
			$this->record_cloud_antispam_bypass( 'maspik', 'maspik_disable_elementor_spam_check' );
		}
		return $authorized;
	}

	/** Exempt only the signed Gravity Forms transaction and its exact form ID. */
	public function disable_maspik_for_authorized_gravity_forms_test( $disable, $form_id = 0, $form = array() ) {
		if ( $disable || ! $this->is_cloud_gravity_forms_test_running() ) {
			return (bool) $disable;
		}
		$authorized_form_id = absint( isset( $this->cloud_form_test_context['form_id'] ) ? $this->cloud_form_test_context['form_id'] : 0 );
		$authorized = $authorized_form_id > 0
			&& absint( $form_id ) === $authorized_form_id
			&& is_array( $form )
			&& absint( isset( $form['id'] ) ? $form['id'] : 0 ) === $authorized_form_id;
		if ( $authorized ) {
			$this->record_cloud_antispam_bypass( 'maspik', 'maspik_disable_gravityforms_spam_check' );
		}
		return $authorized;
	}

	/** Maspik's WPForms form-ID hook is scoped to the signed submission. */
	public function disable_maspik_for_authorized_wpforms_test( $disable, $form_id = 0 ) {
		if ( $disable || ! $this->is_cloud_wpforms_test_running() ) { return (bool) $disable; }
		$authorized = absint( $form_id ) > 0 && absint( $form_id ) === absint( $this->cloud_form_test_context['form_id'] );
		if ( $authorized ) { $this->record_cloud_antispam_bypass( 'maspik', 'maspik_disable_wpforms_spam_check' ); }
		return $authorized;
	}

	/** Atomic's dedicated hook avoids running Maspik's remote check for this test. */
	public function disable_maspik_for_authorized_elementor_atomic_test( $disable, $form_fields = array(), $widget_settings = array(), $post_id = 0 ) {
		unset( $form_fields, $widget_settings, $post_id );
		if ( $disable || ! $this->is_cloud_elementor_atomic_test_running() ) { return (bool) $disable; }
		$submitted = isset( $_POST['form_id'] ) && is_scalar( $_POST['form_id'] ) ? sanitize_text_field( wp_unslash( $_POST['form_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$authorized = $submitted && $this->is_cloud_elementor_atomic_test_running( $submitted );
		if ( $authorized ) { $this->record_cloud_antispam_bypass( 'maspik', 'maspik_disable_elementor_atomic_forms_spam_check' ); }
		return (bool) $authorized;
	}

	/** Maspik has no named Formidable/Divi hook; its gate supports a scoped skip. */
	public function skip_maspik_for_authorized_formidable_or_divi_test( $skip, $submission = null ) {
		if ( $skip || ! is_object( $submission ) || ! isset( $submission->source ) ) { return (bool) $skip; }
		$source = (string) $submission->source;
		if ( 'formidable' === $source && ( $this->is_cloud_formidable_test_running() || $this->formidable_registration_test ) ) {
			$posted = isset( $_POST['form_id'] ) && is_scalar( $_POST['form_id'] ) ? siteassure_sanitize_request( wp_unslash( $_POST['form_id'] ), 'integer' ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( $this->formidable_registration_test ) {
				$authorized = $posted > 0 && $posted === $this->formidable_registration_test['form_id'];
				if ( $authorized ) {
					$this->formidable_registration_test['maspik_exempted'] = true;
				}
				return $authorized;
			}
			$authorized = $posted > 0 && $posted === absint( $this->cloud_form_test_context['form_id'] );
		} elseif ( 'divi' === $source && $this->is_cloud_divi_forms_test_running() ) {
			$expected = (string) $this->cloud_form_test_context['form_id'];
			$posted = isset( $_POST['_siteassure_divi_form_id'] ) && is_scalar( $_POST['_siteassure_divi_form_id'] ) ? sanitize_text_field( wp_unslash( $_POST['_siteassure_divi_form_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$authorized = $expected !== '' && $posted === $expected
				&& ( isset( $_POST['et_pb_contactform_submit_' . $expected] ) || isset( $_POST['_wpnonce-et-pb-contact-form-submitted-' . $expected] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		} else {
			return false;
		}
		if ( $authorized ) { $this->record_cloud_antispam_bypass( 'maspik', 'maspik/skip_check' ); }
		return $authorized;
	}

	/** Isolate the native registration check after the REST handler verifies its one-time token. */
	public function run_authorized_formidable_registration_test( $form_id, $operation ) {
		$previous_test = $this->formidable_registration_test;
		$previous_synthetic = $this->synthetic_test_running;
		$this->formidable_registration_test = array( 'form_id' => absint( $form_id ), 'maspik_exempted' => false );
		$this->synthetic_test_running = true;
		try {
			$result = $operation();
			return array( $result, $this->formidable_registration_test['maspik_exempted'] );
		} finally {
			$this->formidable_registration_test = $previous_test;
			$this->synthetic_test_running = $previous_synthetic;
		}
	}

	/** Capture only a bounded rule ID, never Maspik field values, IPs, or content. */
	public function record_maspik_cloud_test_block( $submission, $verdict ) {
		if ( ! $this->is_cloud_form_test_running() || ! is_object( $submission ) || ! is_object( $verdict ) || empty( $verdict->isSpam ) ) { return; }
		$source_map = array( 'cf7' => 'contact_form_7', 'wpforms' => 'wpforms', 'gravityforms' => 'gravity_forms', 'formidable' => 'formidable_forms', 'elementor' => 'elementor_forms', 'elementor_atomic' => 'elementor_forms', 'divi' => 'divi_forms', 'ninjaforms' => 'ninja_forms' );
		$source = isset( $submission->source ) ? sanitize_key( $submission->source ) : '';
		if ( ! isset( $source_map[ $source ] ) || ! $this->is_cloud_form_test_running( $source_map[ $source ] ) ) { return; }
		// A page can submit several forms. Never attribute another form's block to this signed run.
		$expected = (string) $this->cloud_form_test_context['form_id'];
		if ( in_array( $source, array( 'formidable', 'wpforms', 'elementor_atomic' ), true ) ) {
			$posted = isset( $_POST['form_id'] ) && is_scalar( $_POST['form_id'] ) ? sanitize_text_field( wp_unslash( $_POST['form_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( $posted === '' || ( 'elementor_atomic' === $source ? ! $this->is_cloud_elementor_atomic_test_running( $posted ) : ! hash_equals( $expected, $posted ) ) ) { return; }
		}
		if ( 'gravityforms' === $source && ( ! isset( $_POST['gform_submit'] ) || siteassure_sanitize_request( wp_unslash( $_POST['gform_submit'] ), 'integer' ) !== absint( $expected ) ) ) { return; } // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( 'divi' === $source && ( ! isset( $_POST['_siteassure_divi_form_id'] ) || ! hash_equals( $expected, sanitize_text_field( wp_unslash( $_POST['_siteassure_divi_form_id'] ) ) ) ) ) { return; } // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$rule = isset( $verdict->violation->checkId ) ? sanitize_key( (string) $verdict->violation->checkId ) : 'unknown';
		$this->cloud_form_test_context['antispam_block'] = array( 'provider' => 'maspik', 'rule' => substr( $rule, 0, 80 ) );
		$this->cloud_form_test_context['response_code'] = 'antispam_blocked';
		$this->cloud_form_test_context['response_message'] = __( 'Maspik blocked the controlled form test. The public form and notification could not be verified.', 'site-assurance' );
	}

	/** Bypass Atomic's provider spam decision only for the signed target form. */
	public function bypass_authorized_elementor_atomic_spam_check( $is_spam, $form_fields = array(), $widget_settings = array(), $post_id = 0 ) {
		unset( $form_fields, $widget_settings, $post_id );
		if ( ! $this->is_cloud_elementor_atomic_test_running() ) {
			return $is_spam;
		}
		$submitted_id = isset( $_POST['form_id'] ) && is_scalar( $_POST['form_id'] ) ? sanitize_text_field( wp_unslash( $_POST['form_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! $submitted_id || ! $this->is_cloud_elementor_atomic_test_running( $submitted_id ) ) {
			return $is_spam;
		}
		$this->record_cloud_antispam_bypass( 'elementor_atomic_spam', 'elementor_pro/atomic_forms/spam_check' );
		return false;
	}

	/** Remove only Elementor's native challenge validator for the signed test request. */
	public function bypass_elementor_native_challenge_validation( $record, $ajax_handler = null, $field = null ) {
		unset( $ajax_handler, $field );
		if ( ! $this->is_cloud_elementor_forms_test_running() || ! is_object( $record ) || ! method_exists( $record, 'get_form_settings' ) || ! $this->is_cloud_elementor_forms_test_running( (string) $record->get_form_settings( 'id' ) ) || ! class_exists( '\ElementorPro\Plugin' ) ) { return; }
		$forms_module = \ElementorPro\Plugin::instance()->modules_manager->get_modules( 'forms' );
		$type = current_filter();
		$type = str_replace( 'elementor_pro/forms/validation/', '', (string) $type );
		$validator = is_object( $forms_module ) && isset( $forms_module->fields_registrar ) ? $forms_module->fields_registrar->get( $type ) : null;
		if ( is_object( $validator ) && method_exists( $validator, 'validation' ) ) {
			remove_action( 'elementor_pro/forms/validation/' . $type, array( $validator, 'validation' ), 10, 3 );
			$this->record_cloud_antispam_bypass( 'elementor_native_challenge', 'elementor_pro/forms/validation/' . $type );
		}
	}

	/** Use Elementor's native request-scoped validator skip list for signed tests. */
	public function skip_authorized_elementor_challenge_types( $types ) {
		$types = is_array( $types ) ? $types : array();
		if ( ! $this->is_cloud_elementor_forms_test_running() ) {
			return $types;
		}
		$this->record_cloud_antispam_bypass( 'elementor_native_challenge', 'elementor_pro/forms/validation/skip_types' );
		return array_values( array_unique( array_merge( $types, array( 'recaptcha', 'recaptcha_v3', 'recaptcha3', 'hcaptcha', 'turnstile', 'captcha', 'honeypot' ) ) ) );
	}

	/**
	 * Authorize one request-scoped Contact Form 7 cloud transaction test.
	 *
	 * @param array $context Validated cloud context.
	 * @return bool
	 */
	public function authorize_cloud_cf7_test( $context ) {
		if ( ! $this->authorize_cloud_form_test( $context, 'contact_form_7' ) ) {
			return false;
		}
		$this->normalize_authorized_cf7_request_data();
		$this->suppress_cloud_cf7_test_side_effects();
		return true;
	}

	/**
	 * Authorize one request-scoped WPForms cloud transaction test.
	 *
	 * @param array $context Validated cloud context.
	 * @return bool
	 */
	public function authorize_cloud_wpforms_test( $context ) {
		if ( ! $this->authorize_cloud_form_test( $context, 'wpforms' ) ) {
			return false;
		}
		$this->suppress_cloud_wpforms_test_side_effects();
		return true;
	}

	/** Authorize one request-scoped Gravity Forms cloud transaction test. */
	public function authorize_cloud_gravity_forms_test( $context ) {
		if ( empty( SiteAssure_Gravity_Forms_Safety::feed_policy( absint( $context['form_id'] ?? 0 ) )['supported'] ) ) {
			return false;
		}
		if ( ! $this->authorize_cloud_form_test( $context, 'gravity_forms' ) ) {
			return false;
		}
		// Gravity Forms saves its native entry before notifications and retention rules.
		$this->cloud_form_test_context['entry_storage_expected'] = true;
		$this->suppress_cloud_gravity_forms_test_side_effects();
		return true;
	}


	/** Authorize one request-scoped Formidable Forms cloud transaction test. */
	public function authorize_cloud_formidable_test( $context ) {
		if ( ! $this->authorize_cloud_form_test( $context, 'formidable_forms' ) ) {
			return false;
		}
		$adapter = $this->get_adapter( 'formidable' );
		$expected = $adapter ? $adapter->entry_storage_enabled( $this->cloud_form_test_context['form_id'] ) : true;
		$this->cloud_form_test_context['entry_storage_expected'] = $expected;
		if ( ! $expected ) {
			$this->cloud_form_test_context['entry_cleanup_reason'] = 'storage_disabled';
		}
		$this->suppress_cloud_formidable_test_side_effects();
		return true;
	}

	/** Authorize one request-scoped Elementor Forms cloud transaction test. */
	public function authorize_cloud_elementor_forms_test( $context ) {
		if ( ! $this->authorize_cloud_form_test( $context, 'elementor_forms' ) ) { return false; }
		$this->suppress_cloud_elementor_forms_test_side_effects();
		return true;
	}

	/** Authorize one request-scoped Divi Contact Forms cloud transaction test. */
	public function authorize_cloud_divi_forms_test( $context ) {
		if ( ! $this->authorize_cloud_form_test( $context, 'divi_forms' ) ) {
			return false;
		}
		$this->suppress_cloud_divi_forms_test_side_effects();
		return true;
	}

	/**
	 * Initialize the privacy-safe request context shared by supported providers.
	 *
	 * @param array  $context Validated cloud context.
	 * @param string $provider Cloud provider identifier.
	 * @return bool
	 */
	private function authorize_cloud_form_test( $context, $provider ) {
		$context  = is_array( $context ) ? $context : array();
		$form_id  = $this->is_string_form_provider( $provider ) ? sanitize_text_field( isset( $context['form_id'] ) ? $context['form_id'] : '' ) : absint( isset( $context['form_id'] ) ? $context['form_id'] : 0 );
		$run_id   = sanitize_text_field( isset( $context['run_id'] ) ? $context['run_id'] : '' );
		$inbox    = sanitize_email( isset( $context['inbox_address'] ) ? $context['inbox_address'] : '' );
		$scenario = sanitize_key( isset( $context['scenario'] ) ? $context['scenario'] : 'standard' );
		$provider = sanitize_key( $provider );
		if ( ! $form_id || ! $run_id || ! $inbox || ! is_email( $inbox ) || ! in_array( $provider, array( 'contact_form_7', 'wpforms', 'gravity_forms', 'formidable_forms', 'elementor_forms', 'divi_forms', 'ninja_forms' ), true ) ) {
			return false;
		}

		// The caller has authenticated a signed, expiring, one-time cloud test token.
		$upload_evidence = $this->summarize_authorized_cloud_uploads( isset( $_FILES ) && is_array( $_FILES ) ? $_FILES : array() ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$successful_uploads = array_filter( $upload_evidence, static function ( $upload ) { return isset( $upload['upload_error'] ) && UPLOAD_ERR_OK === absint( $upload['upload_error'] ); } );
		$this->synthetic_test_running = true;
		$this->synthetic_test_form_id = $form_id;
		$this->cloud_form_test_context = array(
			'run_id'             => $run_id,
			'provider'           => $provider,
			'form_id'            => $form_id,
			'form_key'           => sanitize_text_field( isset( $context['form_key'] ) ? $context['form_key'] : $this->cloud_provider_adapter_id( $provider ) . ':' . $form_id ),
			'inbox_address'      => $inbox,
			'scenario'           => in_array( $scenario, array( 'standard', 'validation_failure', 'mail_failure', 'inbound_timeout' ), true ) ? $scenario : 'standard',
			'authorized_at'      => time(),
			'request_transport'  => sanitize_key( isset( $context['request_transport'] ) ? $context['request_transport'] : 'unknown' ),
			'form_implementation' => sanitize_key( isset( $context['form_implementation'] ) ? $context['form_implementation'] : '' ),
			'submission_status'  => 'failed',
			'response_code'      => '',
			'response_message'   => '',
			'mail_successes'     => 0,
			'mail_failures'      => 0,
			'last_mail_error'    => '',
			'mail_reroute_attempted' => false,
			'divi_provider_recipient_rerouted' => false,
			'recipient_rerouted' => false,
			'mail_diagnostic_observations' => 0,
			'mail_recipient_mismatch_count' => 0,
			'final_recipient_domain' => '',
			'final_sender_domain' => '',
			'final_envelope_sender_domain' => '',
			'final_reply_to_domain' => '',
			'final_recipient_count' => 0,
			'final_cc_count' => 0,
			'final_bcc_count' => 0,
			'mail_transport' => '',
			'message_id_present' => false,
			'message_id_domain' => '',
			'entry_id'           => 0,
			'entry_created'      => false,
			'entry_cleanup'      => 'not_applicable',
			'entry_cleanup_reason' => 'not_applicable',
			'wpforms_native_entry_save_preserved' => false,
			'wpforms_provider_recipient_rerouted' => false,
			'wpforms_upload_root' => $context['wpforms_upload_root'] ?? '',
			'wpforms_modern_upload_fields' => $context['wpforms_modern_upload_fields'] ?? array(),
			'upload_count'       => count( $upload_evidence ),
			'upload_success_count' => count( $successful_uploads ),
			'upload_evidence'    => $upload_evidence,
			'upload_paths'       => array(),
			'elementor_upload_sources' => 'elementor_forms' === $provider && 'elementor_atomic' !== ( $context['form_implementation'] ?? '' ) ? $this->capture_elementor_cloud_upload_sources( isset( $_FILES['form_fields'] ) ? $_FILES['form_fields'] : array() ) : array(), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Signed test authorization already verified.
			'elementor_upload_paths' => array(),
			'upload_cleanup'     => $upload_evidence ? 'provider_managed' : 'not_applicable',
			'confirmation_type'  => '',
			'provider_result_observed_at' => '',
			'mail_observed_at'   => '',
			'antispam_profile'   => isset( $context['antispam_profile'] ) && is_array( $context['antispam_profile'] ) ? $context['antispam_profile'] : $this->get_transaction_antispam_profile( $provider, $form_id ),
			'antispam_bypasses'  => array(),
			'antispam_block'     => null,
			'suppressed_formidable_actions' => array(),
			'action_suppression_required'    => ! empty( $context['action_suppression_required'] ),
			'expected_configured_action_types' => array_values( array_slice( array_filter( array_map( 'sanitize_key', isset( $context['expected_configured_action_types'] ) ? (array) $context['expected_configured_action_types'] : array() ) ), 0, 50 ) ),
			'expected_suppressed_actions'    => $this->sanitize_elementor_action_descriptors( isset( $context['expected_suppressed_actions'] ) ? $context['expected_suppressed_actions'] : array() ),
			'action_suppression_applied'     => false,
			'suppressed_provider_actions'    => array(),
			'unexpected_provider_actions'    => array(),
			'action_suppression_hooks'        => array(),
			'elementor_action_filter_applied' => false,
			'elementor_atomic_action_isolation_applied' => false,
			'elementor_atomic_action_isolation_failed' => false,
			'elementor_atomic_registered_action_types' => array(),
			'elementor_atomic_observed_action_types' => array(),
			'elementor_atomic_failed_action_types' => array(),
			'configured_elementor_actions'   => array(),
			'allowed_elementor_actions'      => array(),
			'suppressed_elementor_actions'   => array(),
			'executed_elementor_actions'     => array(),
			'unexpected_elementor_actions'   => array(),
		);
		if ( $upload_evidence ) {
			add_action( 'shutdown', array( $this, 'cleanup_authorized_cloud_uploads' ), 950 );
		}
		return true;
	}

	/** Authorize rendering without consuming or arming the submission token. */
	public function authorize_cloud_ninja_render( $context ) {
		$adapter = $this->get_adapter( 'ninjaforms' );
		if ( ! $adapter || ! $adapter->is_available() || ! $adapter->arm_render( $context ) ) {
			return false;
		}
		$context['request_transport'] = 'browser_render';
		return $this->authorize_cloud_form_test( $context, 'ninja_forms' );
	}

	public function record_ninja_captcha_bypass( $form_id ) {
		if ( $this->is_cloud_form_test_running( 'ninja_forms' ) && absint( $form_id ) === absint( $this->cloud_form_test_context['form_id'] ) ) {
			$this->record_cloud_antispam_bypass( 'form_provider', 'ninja_forms_get_fields/recaptcha' );
		}
	}

	public function authorize_cloud_ninja_test( $context, $payload ) {
		$adapter = $this->get_adapter( 'ninjaforms' );
		if ( ! $adapter || ! $adapter->is_available() || ! $adapter->arm_submission( $context, $payload ) ) {
			return false;
		}
		$context['request_transport'] = 'ninja_ajax';
		return $this->authorize_cloud_form_test( $context, 'ninja_forms' );
	}

	public function record_ninja_cloud_completion( $form_id, $excluded, $data, $upload_count, $upload_cleanup ) {
		if ( ! $this->is_cloud_form_test_running( 'ninja_forms' ) || $form_id !== absint( $data['form_id'] ?? 0 ) ) {
			return;
		}
		$this->record_provider_action_suppression( $excluded, 'ninja_forms_submission_actions' );
		$status = empty( $data['errors'] ) ? 'passed' : 'failed';
		$this->cloud_form_test_context['submission_status'] = $status;
		$this->cloud_form_test_context['response_code'] = 'passed' === $status ? 'submitted' : 'validation_failed';
		$this->cloud_form_test_context['response_message'] = 'passed' === $status
			? __( 'Ninja Forms processed the controlled submission.', 'site-assurance' )
			: __( 'Ninja Forms rejected the controlled submission.', 'site-assurance' );
		$this->cloud_form_test_context['entry_storage_expected'] = false;
		$this->cloud_form_test_context['entry_cleanup'] = 'not_applicable';
		$this->cloud_form_test_context['entry_cleanup_reason'] = 'storage_disabled';
		$this->cloud_form_test_context['upload_success_count'] = $upload_count;
		$this->cloud_form_test_context['upload_count'] = $upload_count;
		$this->cloud_form_test_context['upload_cleanup'] = $upload_cleanup;
		$this->cloud_form_test_context['provider_result_observed_at'] = gmdate( 'Y-m-d\TH:i:s.000\Z' );
	}

	/** Whether any supported cloud form test is active for the current request. */
	public function is_cloud_form_test_running( $provider = '' ) {
		if ( empty( $this->cloud_form_test_context['run_id'] ) ) {
			return false;
		}
		$provider = sanitize_key( $provider );
		return ! $provider || $provider === sanitize_key( isset( $this->cloud_form_test_context['provider'] ) ? $this->cloud_form_test_context['provider'] : '' );
	}

	/** Whether a cloud CF7 test is active for the current request. */
	public function is_cloud_cf7_test_running() {
		return $this->is_cloud_form_test_running( 'contact_form_7' );
	}

	/** Whether a cloud WPForms test is active for the current request. */
	public function is_cloud_wpforms_test_running() {
		return $this->is_cloud_form_test_running( 'wpforms' );
	}

	/** Whether a cloud Gravity Forms test is active for the current request. */
	public function is_cloud_gravity_forms_test_running() {
		return $this->is_cloud_form_test_running( 'gravity_forms' );
	}


	/** Whether an authorized Formidable Forms transaction is running. */
	public function is_cloud_formidable_test_running() {
		return $this->is_cloud_form_test_running( 'formidable_forms' );
	}

	/** Whether an authorized Elementor Forms transaction is running for the optional form ID. */
	public function is_cloud_elementor_forms_test_running( $form_id = '' ) {
		if ( ! $this->is_cloud_form_test_running( 'elementor_forms' ) ) {
			return false;
		}
		$form_id = sanitize_text_field( (string) $form_id );
		if ( ! $form_id || hash_equals( (string) $this->cloud_form_test_context['form_id'], $form_id ) ) return true;
		$parts = SiteAssure_Utils::elementor_form_identity_parts( $this->cloud_form_test_context['form_id'] );
		$document = isset( $_POST['post_id'] ) && is_scalar( $_POST['post_id'] ) ? (string) absint( $_POST['post_id'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Signed authorization already checked.
		return $parts['document_id'] && $parts['document_id'] === $document && hash_equals( $parts['widget_id'], $form_id );
	}

	/** Attribute native records to one document, retaining in-flight legacy authorizations. */
	public function elementor_event_form_id( $widget_id, $document_id ) {
		if ( $this->is_cloud_elementor_forms_test_running( $widget_id ) ) return (string) $this->cloud_form_test_context['form_id'];
		return SiteAssure_Utils::elementor_form_identity( $document_id, $widget_id );
	}

	/** Whether the authorized Elementor transaction targets an Atomic Form. */
	public function is_cloud_elementor_atomic_test_running( $form_id = '' ) {
		return $this->is_cloud_elementor_forms_test_running( $form_id )
			&& 'elementor_atomic' === sanitize_key( isset( $this->cloud_form_test_context['form_implementation'] ) ? $this->cloud_form_test_context['form_implementation'] : '' );
	}

	/** Whether an authorized Divi contact-form transaction is running. */
	public function is_cloud_divi_forms_test_running( $form_id = '' ) {
		if ( ! $this->is_cloud_form_test_running( 'divi_forms' ) ) {
			return false;
		}
		$form_id = sanitize_text_field( (string) $form_id );
		return ! $form_id || hash_equals( (string) $this->cloud_form_test_context['form_id'], $form_id );
	}

	/** Return the privacy-safe current cloud test result. */
	public function get_cloud_form_test_result() {
		if ( ! $this->is_cloud_form_test_running() ) {
			return array();
		}
		if ( $this->is_cloud_elementor_atomic_test_running() ) {
			$this->finalize_elementor_atomic_action_result( true );
		}
		if ( $this->is_cloud_wpforms_test_running() ) {
			$this->cleanup_wpforms_saved_entry();
		}
		if ( $this->is_cloud_wpforms_test_running() && in_array( $this->cloud_form_test_context['response_code'], array( '', 'processing' ), true ) && function_exists( 'wpforms' ) ) {
			try {
				$app     = wpforms();
				$process = is_object( $app ) && method_exists( $app, 'get' ) ? $app->get( 'process' ) : null;
				$errors  = is_object( $process ) && isset( $process->errors ) ? (array) $process->errors : array();
				$form_id = absint( $this->cloud_form_test_context['form_id'] );
				if ( $errors && ( isset( $errors[ $form_id ] ) || isset( $errors['header'] ) ) ) {
					$this->cloud_form_test_context['response_code']    = 'validation_failed';
					$this->cloud_form_test_context['response_message'] = __( 'WPForms rejected the controlled submission during validation.', 'site-assurance' );
				}
			} catch ( Throwable $exception ) {
				// Browser evidence remains the source of truth when WPForms internals differ.
			}
		}
		$context = $this->cloud_form_test_context;
		$mail_handoff_status = $context['mail_failures'] > 0 ? 'failed' : ( $context['mail_successes'] > 0 ? 'passed' : 'unknown' );
		$is_elementor                  = 'elementor_forms' === sanitize_key( $context['provider'] );
		$is_elementor_atomic           = $is_elementor && 'elementor_atomic' === sanitize_key( isset( $context['form_implementation'] ) ? $context['form_implementation'] : '' );
		$configured_elementor_actions = $this->sanitize_elementor_action_descriptors( isset( $context['configured_elementor_actions'] ) ? $context['configured_elementor_actions'] : array() );
		$suppressed_elementor_actions = $this->sanitize_elementor_action_descriptors( isset( $context['suppressed_elementor_actions'] ) ? $context['suppressed_elementor_actions'] : array() );
		$elementor_suppression_needed = false;
		foreach ( $configured_elementor_actions as $elementor_action ) {
			$action_id = isset( $elementor_action['id'] ) ? $elementor_action['id'] : '';
			$allowed   = $is_elementor_atomic ? $this->is_allowed_elementor_atomic_cloud_action( $action_id ) : $this->is_allowed_elementor_cloud_action( $action_id );
			if ( ! $allowed ) {
				$elementor_suppression_needed = true;
				break;
			}
		}
		$expected_provider_actions   = $this->sanitize_elementor_action_descriptors( isset( $context['expected_suppressed_actions'] ) ? $context['expected_suppressed_actions'] : array() );
		$suppressed_provider_actions = $this->sanitize_elementor_action_descriptors( isset( $context['suppressed_provider_actions'] ) ? $context['suppressed_provider_actions'] : array() );
		$unexpected_provider_actions = $this->sanitize_elementor_action_descriptors( isset( $context['unexpected_provider_actions'] ) ? $context['unexpected_provider_actions'] : array() );
		$expected_provider_ids       = wp_list_pluck( $expected_provider_actions, 'id' );
		$suppressed_provider_ids     = wp_list_pluck( $suppressed_provider_actions, 'id' );
		$provider_suppression_needed = ! empty( $context['action_suppression_required'] ) || ! empty( $expected_provider_actions );
		$provider_suppression_proven = ! $provider_suppression_needed
			|| ( ! empty( $context['action_suppression_applied'] ) && ! array_diff( $expected_provider_ids, $suppressed_provider_ids ) && ! $unexpected_provider_actions );
		$external_integrations_suppressed = $is_elementor
			? ( $is_elementor_atomic
				? ( ! empty( $context['elementor_atomic_action_isolation_applied'] ) && empty( $context['elementor_atomic_action_isolation_failed'] ) && ( ! $elementor_suppression_needed || ! empty( $suppressed_elementor_actions ) ) && empty( $context['unexpected_elementor_actions'] ) )
				: ( ! $elementor_suppression_needed || ( ! empty( $context['elementor_action_filter_applied'] ) && ! empty( $suppressed_elementor_actions ) && empty( $context['unexpected_elementor_actions'] ) ) ) )
			: $provider_suppression_proven;
		return array(
			'run_id'              => sanitize_text_field( $context['run_id'] ),
			'provider'            => sanitize_key( $context['provider'] ),
			'form_id'             => $this->is_string_form_provider( $context['provider'] ) ? sanitize_text_field( $context['form_id'] ) : absint( $context['form_id'] ),
			'form_key'            => sanitize_text_field( $context['form_key'] ),
			'submission_status'   => 'passed' === $context['submission_status'] ? 'passed' : 'failed',
			'response_code'       => sanitize_key( $context['response_code'] ),
			'response_message'    => wp_html_excerpt( sanitize_text_field( $context['response_message'] ), 1000, '…' ),
			'mail_handoff_status' => $mail_handoff_status,
			'mail_successes'      => absint( $context['mail_successes'] ),
			'mail_failures'       => absint( $context['mail_failures'] ),
			'evidence'            => array(
				'last_mail_error'                  => wp_html_excerpt( sanitize_text_field( $context['last_mail_error'] ), 500, '…' ),
				'external_integrations_suppressed' => $external_integrations_suppressed,
				'scenario'                         => sanitize_key( isset( $context['scenario'] ) ? $context['scenario'] : 'standard' ),
				'entry_storage_expected'           => $context['entry_storage_expected'] ?? null,
				'entry_created'                    => ! empty( $context['entry_created'] ),
				'entry_cleanup'                    => sanitize_key( isset( $context['entry_cleanup'] ) ? $context['entry_cleanup'] : 'not_applicable' ),
				'entry_cleanup_reason'             => sanitize_key( isset( $context['entry_cleanup_reason'] ) ? $context['entry_cleanup_reason'] : 'not_reported' ),
				'wpforms_native_entry_save_preserved' => ! empty( $context['wpforms_native_entry_save_preserved'] ),
				'wpforms_provider_recipient_rerouted' => ! empty( $context['wpforms_provider_recipient_rerouted'] ),
				'upload_received'                  => ! empty( $context['upload_success_count'] ) && ( ! isset( $context['elementor_uploads_verified'] ) || ! empty( $context['elementor_uploads_verified'] ) ),
				'upload_count'                     => absint( isset( $context['upload_count'] ) ? $context['upload_count'] : 0 ),
				'upload_success_count'             => absint( isset( $context['upload_success_count'] ) ? $context['upload_success_count'] : 0 ),
				'uploads'                          => isset( $context['upload_evidence'] ) && is_array( $context['upload_evidence'] ) ? array_values( array_slice( $context['upload_evidence'], 0, 10 ) ) : array(),
				'upload_cleanup'                   => sanitize_key( isset( $context['upload_cleanup'] ) ? $context['upload_cleanup'] : 'not_applicable' ),
				'upload_expected_field_count'      => absint( $context['upload_expected_field_count'] ?? 0 ),
				'upload_processed_field_count'     => absint( $context['upload_processed_field_count'] ?? 0 ),
				'upload_fields'                    => isset( $context['upload_fields'] ) ? $context['upload_fields'] : array(),
				'confirmation_type'                => sanitize_key( isset( $context['confirmation_type'] ) ? $context['confirmation_type'] : '' ),
				'authorized_at'                    => ! empty( $context['authorized_at'] ) ? gmdate( 'Y-m-d\TH:i:s.000\Z', absint( $context['authorized_at'] ) ) : '',
				'request_transport'                => sanitize_key( isset( $context['request_transport'] ) ? $context['request_transport'] : 'unknown' ),
				'form_implementation'               => sanitize_key( isset( $context['form_implementation'] ) ? $context['form_implementation'] : '' ),
				'provider_result_observed'          => ! empty( $context['response_code'] )
					&& ( 'wpforms' !== $context['provider'] || 'processing' !== $context['response_code'] ),
				'wpforms_entry_save_observed'       => ! empty( $context['wpforms_saved_entry'] ),
				'wpforms_completion_source'         => sanitize_key( $context['wpforms_completion_source'] ?? '' ),
				'provider_result_observed_at'       => sanitize_text_field( isset( $context['provider_result_observed_at'] ) ? $context['provider_result_observed_at'] : '' ),
				'mail_observed'                     => ( absint( $context['mail_successes'] ) + absint( $context['mail_failures'] ) ) > 0,
				'mail_observed_at'                  => sanitize_text_field( isset( $context['mail_observed_at'] ) ? $context['mail_observed_at'] : '' ),
				'mail_reroute_attempted'             => ! empty( $context['mail_reroute_attempted'] ),
				'divi_provider_recipient_rerouted'   => ! empty( $context['divi_provider_recipient_rerouted'] ),
				'recipient_rerouted'                 => ! empty( $context['recipient_rerouted'] ),
				'mail_diagnostic_observations'       => absint( isset( $context['mail_diagnostic_observations'] ) ? $context['mail_diagnostic_observations'] : 0 ),
				'mail_recipient_mismatch_count'      => absint( isset( $context['mail_recipient_mismatch_count'] ) ? $context['mail_recipient_mismatch_count'] : 0 ),
				'final_recipient_domain'             => sanitize_text_field( isset( $context['final_recipient_domain'] ) ? $context['final_recipient_domain'] : '' ),
				'final_sender_domain'                => sanitize_text_field( isset( $context['final_sender_domain'] ) ? $context['final_sender_domain'] : '' ),
				'final_envelope_sender_domain'       => sanitize_text_field( isset( $context['final_envelope_sender_domain'] ) ? $context['final_envelope_sender_domain'] : '' ),
				'final_reply_to_domain'              => sanitize_text_field( isset( $context['final_reply_to_domain'] ) ? $context['final_reply_to_domain'] : '' ),
				'final_recipient_count'              => absint( isset( $context['final_recipient_count'] ) ? $context['final_recipient_count'] : 0 ),
				'final_cc_count'                     => absint( isset( $context['final_cc_count'] ) ? $context['final_cc_count'] : 0 ),
				'final_bcc_count'                    => absint( isset( $context['final_bcc_count'] ) ? $context['final_bcc_count'] : 0 ),
				'mail_transport'                     => sanitize_key( isset( $context['mail_transport'] ) ? $context['mail_transport'] : '' ),
				'message_id_present'                 => ! empty( $context['message_id_present'] ),
				'message_id_domain'                  => sanitize_text_field( isset( $context['message_id_domain'] ) ? $context['message_id_domain'] : '' ),
				'antispam_profile'                  => isset( $context['antispam_profile'] ) && is_array( $context['antispam_profile'] ) ? $context['antispam_profile'] : array(),
				'antispam_bypasses'                 => isset( $context['antispam_bypasses'] ) && is_array( $context['antispam_bypasses'] ) ? $context['antispam_bypasses'] : array(),
				'antispam_block'                    => isset( $context['antispam_block'] ) && is_array( $context['antispam_block'] ) ? $context['antispam_block'] : null,
				'suppressed_gravity_forms_feeds'     => array_values( array_slice( $context['suppressed_gravity_forms_feeds'] ?? array(), 0, 50 ) ),
				'suppressed_formidable_actions'      => isset( $context['suppressed_formidable_actions'] ) && is_array( $context['suppressed_formidable_actions'] ) ? array_values( array_slice( $context['suppressed_formidable_actions'], 0, 20 ) ) : array(),
				'action_suppression_applied'           => ! empty( $context['action_suppression_applied'] ),
				'expected_suppressed_actions'           => $expected_provider_actions,
				'suppressed_provider_actions'           => $suppressed_provider_actions,
				'unexpected_provider_actions'           => $unexpected_provider_actions,
				'action_suppression_hooks'               => isset( $context['action_suppression_hooks'] ) && is_array( $context['action_suppression_hooks'] ) ? array_values( array_slice( $context['action_suppression_hooks'], 0, 20 ) ) : array(),
				'elementor_action_filter_applied'      => ! empty( $context['elementor_action_filter_applied'] ),
				'elementor_atomic_action_isolation_applied' => ! empty( $context['elementor_atomic_action_isolation_applied'] ),
				'elementor_atomic_action_isolation_failed' => ! empty( $context['elementor_atomic_action_isolation_failed'] ),
				'elementor_atomic_registered_action_types' => isset( $context['elementor_atomic_registered_action_types'] ) && is_array( $context['elementor_atomic_registered_action_types'] ) ? array_values( array_slice( $context['elementor_atomic_registered_action_types'], 0, 50 ) ) : array(),
				'elementor_atomic_observed_action_types' => isset( $context['elementor_atomic_observed_action_types'] ) && is_array( $context['elementor_atomic_observed_action_types'] ) ? array_values( array_slice( $context['elementor_atomic_observed_action_types'], 0, 50 ) ) : array(),
				'configured_elementor_actions'         => $configured_elementor_actions,
				'allowed_elementor_actions'            => $this->sanitize_elementor_action_descriptors( isset( $context['allowed_elementor_actions'] ) ? $context['allowed_elementor_actions'] : array() ),
				'suppressed_elementor_actions'         => $suppressed_elementor_actions,
				'executed_elementor_actions'           => $this->sanitize_elementor_action_descriptors( isset( $context['executed_elementor_actions'] ) ? $context['executed_elementor_actions'] : array() ),
				'unexpected_elementor_actions'         => $this->sanitize_elementor_action_descriptors( isset( $context['unexpected_elementor_actions'] ) ? $context['unexpected_elementor_actions'] : array() ),
			),
		);
	}

	/** Return bounded, content-free metadata for uploads received by the signed request. */
	private function summarize_authorized_cloud_uploads( $files ) {
		$out = array();
		foreach ( (array) $files as $field => $file ) {
			if ( ! is_array( $file ) || ! array_key_exists( 'name', $file ) ) {
				continue;
			}
			$this->flatten_authorized_cloud_upload( sanitize_text_field( (string) $field ), $file['name'], isset( $file['type'] ) ? $file['type'] : '', isset( $file['size'] ) ? $file['size'] : 0, isset( $file['error'] ) ? $file['error'] : UPLOAD_ERR_OK, $out );
			if ( count( $out ) >= 10 ) break;
		}
		return array_slice( $out, 0, 10 );
	}

	/** Flatten one PHP upload tree without retaining names, paths, or contents. */
	private function flatten_authorized_cloud_upload( $field, $name, $type, $size, $error, &$out ) {
		if ( count( $out ) >= 10 ) return;
		if ( is_array( $name ) ) {
			foreach ( $name as $key => $child ) {
				$this->flatten_authorized_cloud_upload( $field, $child, is_array( $type ) && isset( $type[ $key ] ) ? $type[ $key ] : '', is_array( $size ) && isset( $size[ $key ] ) ? $size[ $key ] : 0, is_array( $error ) && isset( $error[ $key ] ) ? $error[ $key ] : UPLOAD_ERR_NO_FILE, $out );
				if ( count( $out ) >= 10 ) break;
			}
			return;
		}
		if ( '' === (string) $name && UPLOAD_ERR_NO_FILE === absint( $error ) ) return;
		$out[] = array(
			'field' => substr( sanitize_text_field( $field ), 0, 190 ),
			'extension' => substr( sanitize_key( pathinfo( (string) $name, PATHINFO_EXTENSION ) ), 0, 12 ),
			'mime_type' => substr( sanitize_mime_type( (string) $type ), 0, 100 ),
			'size' => min( 25 * MB_IN_BYTES, absint( $size ) ),
			'upload_error' => absint( $error ),
		);
	}

	/** Fingerprint the authorized synthetic files before Elementor renames them. */
	private function capture_elementor_cloud_upload_sources( $files ) {
		$sources = array();
		$captured = 0;
		foreach ( isset( $files['name'] ) && is_array( $files['name'] ) ? $files['name'] : array() as $field => $names ) {
			foreach ( is_array( $names ) ? $names : array( $names ) as $index => $name ) {
				if ( $captured >= 10 ) break 2;
				$tmp = is_array( $files['tmp_name'][ $field ] ?? null ) ? ( $files['tmp_name'][ $field ][ $index ] ?? '' ) : ( $files['tmp_name'][ $field ] ?? '' );
				$error = is_array( $files['error'][ $field ] ?? null ) ? ( $files['error'][ $field ][ $index ] ?? UPLOAD_ERR_NO_FILE ) : ( $files['error'][ $field ] ?? UPLOAD_ERR_NO_FILE );
				if ( UPLOAD_ERR_OK !== (int) $error || ! preg_match( '/^siteassure-test\.(?:pdf|png|jpe?g|txt|csv|doc)$/', (string) $name ) || ! is_string( $tmp ) || ! is_file( $tmp ) ) continue;
				$size = filesize( $tmp );
				$hash = $size > 0 && $size <= 25 * MB_IN_BYTES ? hash_file( 'sha256', $tmp ) : false;
				if ( $hash ) {
					$sources[ (string) $field ][] = array( 'size' => $size, 'hash' => $hash );
					$captured++;
				}
			}
		}
		return $sources;
	}

	/** Resolve a file within WordPress uploads or its temporary directory. */
	private function controlled_upload_realpath( $file ) {
		if ( ! is_string( $file ) || is_link( $file ) ) return '';
		$path = is_string( $file ) ? realpath( $file ) : false;
		if ( ! $path || ! is_file( $path ) ) return '';
		$uploads = wp_get_upload_dir();
		foreach ( array( $uploads['basedir'] ?? '', get_temp_dir() ) as $root ) {
			$root_path = $root ? realpath( $root ) : false;
			if ( $root_path && 0 === strpos( wp_normalize_path( $path ), trailingslashit( wp_normalize_path( $root_path ) ) ) ) return wp_normalize_path( $path );
		}
		return '';
	}

	/** Verify per-field native processing and retain only exact authorized file paths. */
	public function record_elementor_cloud_uploads( $record, $native_mapping ) {
		if ( ! $this->is_cloud_elementor_forms_test_running() || $this->is_cloud_elementor_atomic_test_running()
			|| ! is_object( $record ) || ! method_exists( $record, 'get' ) || ! method_exists( $record, 'get_form_settings' )
			|| ! $this->is_cloud_elementor_forms_test_running( (string) $record->get_form_settings( 'id' ) ) ) return false;
		$fields = $record->get( 'fields' );
		$files = $record->get( 'files' );
		$expected = $processed = $successes = 0;
		$results = array();
		$paths = array();
		foreach ( (array) $fields as $id => $field ) {
			if ( 'upload' !== ( $field['type'] ?? '' ) ) continue;
			$expected++;
			$matched = 0;
			$sources = $this->cloud_form_test_context['elementor_upload_sources'][ (string) $id ] ?? array();
			$expected_files = count( $sources );
			$native_paths = isset( $files[ $id ]['path'] ) ? (array) $files[ $id ]['path'] : array();
			foreach ( array_slice( $native_paths, 0, 3 ) as $file ) {
				$path = $this->controlled_upload_realpath( $file );
				if ( ! $path ) continue;
				$size = filesize( $path );
				$hash = $size > 0 && $size <= 25 * MB_IN_BYTES ? hash_file( 'sha256', $path ) : false;
				foreach ( $sources as $index => $source ) {
					if ( $hash && $source['size'] === $size && hash_equals( $source['hash'], $hash ) ) {
						$paths[ $path ] = array( 'hash' => $hash, 'size' => $size );
						unset( $sources[ $index ] );
						$matched++;
						break;
					}
				}
			}
			$verified = $native_mapping && $matched > 0 && $matched === count( $native_paths ) && $matched === $expected_files;
			if ( $verified ) $processed++;
			$successes += $matched;
			$results[] = array( 'field' => substr( sanitize_text_field( (string) $id ), 0, 190 ), 'received' => $matched > 0, 'processed' => $verified, 'file_count' => $matched );
		}
		if ( ! $expected ) return true;
		$this->cloud_form_test_context['upload_expected_field_count'] = $expected;
		$this->cloud_form_test_context['upload_processed_field_count'] = $processed;
		$this->cloud_form_test_context['upload_fields'] = array_slice( $results, 0, 100 );
		$this->cloud_form_test_context['upload_success_count'] = $successes;
		$this->cloud_form_test_context['elementor_upload_paths'] = $paths;
		$this->cloud_form_test_context['elementor_uploads_verified'] = $expected === $processed;
		$this->cloud_form_test_context['upload_cleanup'] = $paths ? 'scheduled' : ( $successes ? 'unverified' : 'not_applicable' );
		if ( $paths ) add_action( 'shutdown', array( $this, 'cleanup_authorized_cloud_uploads' ), 950 );
		if ( $expected !== $processed ) {
			$this->cloud_form_test_context['submission_status'] = 'failed';
			$this->cloud_form_test_context['response_code'] = 'upload_not_received';
			$this->cloud_form_test_context['response_message'] = __( 'Elementor did not confirm processing of every controlled file upload.', 'site-assurance' );
		}
		return $expected === $processed;
	}

	/** Delete only native Elementor paths matched to this request's original files. */
	private function cleanup_elementor_cloud_uploads() {
		$paths = $this->cloud_form_test_context['elementor_upload_paths'] ?? array();
		if ( ! $paths ) return;
		$failed = false;
		foreach ( $paths as $path => $source ) {
			// Attachment-only notifications may already have removed their files.
			if ( ! file_exists( $path ) && ! is_link( $path ) ) continue;
			$resolved = $this->controlled_upload_realpath( $path );
			if ( $resolved !== $path || filesize( $path ) !== $source['size'] || ! hash_equals( $source['hash'], hash_file( 'sha256', $path ) ?: '' ) ) {
				$failed = true;
				continue;
			}
			wp_delete_file( $path );
			if ( file_exists( $path ) || is_link( $path ) ) $failed = true;
		}
		$this->cloud_form_test_context['upload_cleanup'] = $failed ? 'failed' : 'deleted';
	}

	/** Capture only SiteAssure fixture paths returned by WordPress's upload handler. */
	public function record_authorized_cloud_upload_path( $upload, $context = '' ) {
		unset( $context );
		if ( ! $this->is_cloud_form_test_running() || ! is_array( $upload ) || empty( $upload['file'] ) ) return $upload;
		$file = wp_normalize_path( (string) $upload['file'] );
		if ( preg_match( '/^siteassure-test(?:-[0-9]+)?\.[a-z0-9]{1,12}$/', basename( $file ) ) ) {
			$paths = isset( $this->cloud_form_test_context['upload_paths'] ) ? (array) $this->cloud_form_test_context['upload_paths'] : array();
			$paths[] = $file;
			$this->cloud_form_test_context['upload_paths'] = array_values( array_unique( array_slice( $paths, 0, 10 ) ) );
			$this->cloud_form_test_context['upload_cleanup'] = 'scheduled';
		}
		return $upload;
	}

	/** Remove bounded SiteAssure fixtures after provider mail and entry processing. */
	public function cleanup_authorized_cloud_uploads() {
		if ( ! $this->is_cloud_form_test_running() ) return;
		$this->cleanup_elementor_cloud_uploads();
		$paths = isset( $this->cloud_form_test_context['upload_paths'] ) ? (array) $this->cloud_form_test_context['upload_paths'] : array();
		if ( ! $paths ) return;
		$uploads = wp_get_upload_dir();
		$allowed_roots = array_filter( array( wp_normalize_path( isset( $uploads['basedir'] ) ? $uploads['basedir'] : '' ), wp_normalize_path( get_temp_dir() ) ) );
		$failed = false;
		foreach ( array_slice( $paths, 0, 10 ) as $file ) {
			$file = wp_normalize_path( (string) $file );
			$allowed = false;
			foreach ( $allowed_roots as $root ) {
				if ( 0 === strpos( $file, trailingslashit( $root ) ) ) { $allowed = true; break; }
			}
			if ( ! $allowed || ! preg_match( '/^siteassure-test(?:-[0-9]+)?\.[a-z0-9]{1,12}$/', basename( $file ) ) ) { $failed = true; continue; }
			if ( file_exists( $file ) ) {
				wp_delete_file( $file );
				if ( file_exists( $file ) ) $failed = true;
			}
		}
		$this->cloud_form_test_context['upload_cleanup'] = $failed ? 'failed' : 'deleted';
	}

	/** Record a request-scoped anti-spam exemption used by the authorized test. */
	private function record_cloud_antispam_bypass( $integration, $hook ) {
		if ( ! $this->is_cloud_form_test_running() ) {
			return;
		}
		$integration = sanitize_key( $integration );
		$hook        = sanitize_text_field( $hook );
		if ( ! $integration || ! $hook ) {
			return;
		}
		$current = isset( $this->cloud_form_test_context['antispam_bypasses'] ) && is_array( $this->cloud_form_test_context['antispam_bypasses'] ) ? $this->cloud_form_test_context['antispam_bypasses'] : array();
		foreach ( $current as $entry ) {
			if ( isset( $entry['integration'], $entry['hook'] ) && $integration === $entry['integration'] && $hook === $entry['hook'] ) {
				$this->cloud_form_test_context['antispam_bypasses'] = $current;
				return;
			}
		}
		$current[] = array(
			'integration' => $integration,
			'hook'        => $hook,
			'observed_at' => gmdate( 'Y-m-d\\TH:i:s.000\\Z' ),
		);
		$this->cloud_form_test_context['antispam_bypasses'] = $current;
	}

	/** Backward-compatible CF7 result accessor. */
	public function get_cloud_cf7_test_result() {
		return $this->get_cloud_form_test_result();
	}


	/** Record that WPForms passed initial validation and entered processing. */
	public function record_wpforms_cloud_processing_started( $form_id ) {
		if ( ! $this->is_cloud_wpforms_test_running() || absint( $form_id ) !== absint( $this->cloud_form_test_context['form_id'] ) ) {
			return;
		}
		$this->cloud_form_test_context['response_code']    = 'processing';
		$this->cloud_form_test_context['response_message'] = __( 'WPForms passed initial validation and started processing the controlled submission.', 'site-assurance' );
	}

	/** Re-apply WPForms provider-hook suppression when the authorized form starts processing. */
	public function lock_cloud_wpforms_action_hooks( $form_id ) {
		if ( ! $this->is_cloud_wpforms_test_running() || absint( $form_id ) !== absint( $this->cloud_form_test_context['form_id'] ) ) {
			return;
		}
		$this->suppress_cloud_wpforms_test_side_effects( true );
	}

	/** Keep native entry proof scoped to the authorized submission in this request. */
	public function record_wpforms_cloud_entry_saved( $form_id, $entry_id, $form_data, $fields ) {
		if ( ! $this->is_cloud_wpforms_test_running() || absint( $form_id ) !== absint( $this->cloud_form_test_context['form_id'] ) ) {
			return;
		}
		$this->cloud_form_test_context['wpforms_saved_entry'] = array( 'form_data' => $form_data, 'fields' => $fields );
		$this->remember_wpforms_test_entry( $entry_id );
	}

	/** Recover the provider result when its native AJAX confirmation completes first. */
	public function record_wpforms_cloud_ajax_completion( $form_id, $response ) {
		if ( ! $this->is_cloud_wpforms_test_running() || absint( $form_id ) !== absint( $this->cloud_form_test_context['form_id'] )
			|| 'processing' !== $this->cloud_form_test_context['response_code'] || empty( $this->cloud_form_test_context['wpforms_saved_entry'] )
			|| ! is_array( $response ) || ! empty( $response['errors'] ) || ! empty( $response['action_required'] )
			|| ( empty( $response['confirmation'] ) && empty( $response['redirect_url'] ) ) ) {
			return;
		}
		$saved = $this->cloud_form_test_context['wpforms_saved_entry'];
		$this->record_wpforms_cloud_submission_complete( $form_id, $this->cloud_form_test_context['entry_id'], $saved['form_data'], $saved['fields'], 'ajax_confirmation' );
	}

	/** Record explicit spam disposition while retaining the exact test entry for cleanup. */
	public function record_wpforms_cloud_spam_entry( $entry_id, $form_id ) {
		if ( ! $this->is_cloud_wpforms_test_running() || absint( $form_id ) !== absint( $this->cloud_form_test_context['form_id'] ) ) {
			return;
		}
		$this->remember_wpforms_test_entry( $entry_id );
		$this->cloud_form_test_context['submission_status'] = 'failed';
		$this->cloud_form_test_context['response_code'] = 'antispam_blocked';
		$this->cloud_form_test_context['response_message'] = __( 'WPForms marked the controlled submission as spam.', 'site-assurance' );
	}

	private function remember_wpforms_test_entry( $entry_id ) {
		$entry_id = absint( $entry_id );
		if ( ! $entry_id || ! empty( $this->cloud_form_test_context['entry_id'] ) ) {
			return;
		}
		$this->cloud_form_test_context['entry_id'] = $entry_id;
		$this->cloud_form_test_context['entry_created'] = true;
		$this->cloud_form_test_context['entry_cleanup'] = 'retained';
		$this->cloud_form_test_context['entry_cleanup_reason'] = 'pending';
	}

	/** Record successful WPForms processing, entry creation, and confirmation type. */
	public function record_wpforms_cloud_submission_complete( $form_id, $entry_id, $form_data = array(), $fields = array(), $source = 'process_complete' ) {
		if ( ! $this->is_cloud_wpforms_test_running() || absint( $form_id ) !== absint( $this->cloud_form_test_context['form_id'] )
			|| ! empty( $this->cloud_form_test_context['wpforms_completion_source'] )
			|| 'antispam_blocked' === $this->cloud_form_test_context['response_code'] ) {
			return;
		}
		$settings = isset( $form_data['settings'] ) ? (array) $form_data['settings'] : array();
		$this->cloud_form_test_context['entry_storage_expected'] = SiteAssure_Form_Adapter_WPForms::entry_storage_enabled( $settings );
		if ( $this->cloud_form_test_context['entry_storage_expected'] ) {
			$this->remember_wpforms_test_entry( $entry_id );
		} elseif ( empty( $this->cloud_form_test_context['entry_id'] ) ) {
			$this->cloud_form_test_context['entry_cleanup_reason'] = 'storage_disabled';
		}
		$this->cloud_form_test_context['wpforms_completion_source'] = $source;
		$this->cloud_form_test_context['submission_status'] = 'passed';
		$this->cloud_form_test_context['response_code']      = $this->cloud_form_test_context['mail_failures'] > 0 ? 'mail_failed' : 'submitted';
		$this->cloud_form_test_context['response_message']   = $this->cloud_form_test_context['mail_failures'] > 0
			? __( 'WPForms processed the controlled submission, but WordPress mail reported a failure.', 'site-assurance' )
			: __( 'WPForms completed the controlled submission.', 'site-assurance' );
		$this->cloud_form_test_context['response_message']   = $this->append_provider_suppression_message( $this->cloud_form_test_context['response_message'] );
		$this->cloud_form_test_context['provider_result_observed_at'] = gmdate( 'Y-m-d\TH:i:s.000\Z' );
		$upload_root = $this->cloud_form_test_context['wpforms_upload_root'];
		if ( $upload_root ) {
			$modern_fields = $this->cloud_form_test_context['wpforms_modern_upload_fields'];
			$uploads = SiteAssure_WPForms_Test_Uploads::receipt( $upload_root, $modern_fields, $fields );
			$this->cloud_form_test_context['upload_evidence'] = array_merge( $this->cloud_form_test_context['upload_evidence'], $uploads );
			$this->cloud_form_test_context['upload_count'] += count( $uploads );
			$this->cloud_form_test_context['upload_success_count'] += count( $uploads );
			$this->cloud_form_test_context['upload_expected_field_count'] = count( $modern_fields );
			$this->cloud_form_test_context['upload_processed_field_count'] = count( $uploads );
		}

		$confirmations = isset( $settings['confirmations'] ) && is_array( $settings['confirmations'] ) ? $settings['confirmations'] : array();
		foreach ( $confirmations as $confirmation ) {
			if ( ! is_array( $confirmation ) ) {
				continue;
			}
			$type = sanitize_key( isset( $confirmation['type'] ) ? $confirmation['type'] : 'message' );
			$this->cloud_form_test_context['confirmation_type'] = in_array( $type, array( 'message', 'page', 'redirect' ), true ) ? $type : 'message';
			break;
		}

	}

	/** Run at result collection so native emails and confirmations can still read the entry. */
	private function cleanup_wpforms_saved_entry() {
		if ( 'retained' !== $this->cloud_form_test_context['entry_cleanup'] ) {
			return;
		}
		$entry_id = absint( $this->cloud_form_test_context['entry_id'] );
		$form_id = absint( $this->cloud_form_test_context['form_id'] );
		if ( absint( $entry_id ) > 0 && function_exists( 'wpforms' ) ) {
			try {
				$app = wpforms();
				$entries = null;
				foreach ( array( 'obj', 'get' ) as $accessor ) {
					if ( ! is_object( $app ) || ! method_exists( $app, $accessor ) ) { continue; }
					try { $entries = $app->{$accessor}( 'entry' ); } catch ( Throwable $exception ) { $entries = null; }
					if ( is_object( $entries ) ) { break; }
				}
				if ( ! is_object( $entries ) && is_object( $app ) && isset( $app->entry ) ) { $entries = $app->entry; }
				$this->cleanup_wpforms_controlled_entry( $entries, $entry_id, $form_id );
			} catch ( Throwable $exception ) {
				$this->cloud_form_test_context['entry_cleanup'] = 'failed';
				$this->cloud_form_test_context['entry_cleanup_reason'] = 'native_api_exception';
			}
		}
	}

	/** Remove actual connections from the signed request before add-ons can dispatch. */
	public function suppress_wpforms_provider_connections( $form_data, $entry ) {
		if ( ! $this->is_cloud_wpforms_test_running() || ! is_array( $form_data )
			|| ! in_array( $this->cloud_form_test_context['request_transport'], array( 'wpforms_ajax', 'standard_post' ), true ) ) {
			return $form_data;
		}
		$form_id = absint( $this->cloud_form_test_context['form_id'] );
		if ( $form_id !== absint( $form_data['id'] ?? 0 ) || $form_id !== absint( $entry['id'] ?? 0 ) ) {
			return $form_data;
		}
		// Reapply after WPForms/add-on initialization, before any processing hooks.
		$this->suppress_cloud_wpforms_test_side_effects( true );
		$adapter = $this->get_adapter( 'wpforms' );
		$removed = $adapter ? $adapter->configured_provider_actions( $form_data ) : array();
		unset( $form_data['providers'] );
		if ( $removed ) {
			$this->record_provider_action_suppression( $removed, 'wpforms_process_before_form_data' );
		}
		return $form_data;
	}

	/** Delete only the entry returned by this authorized submission and verify removal. */
	private function cleanup_wpforms_controlled_entry( $entries, $entry_id, $form_id ) {
		$this->cloud_form_test_context['entry_cleanup'] = 'failed';
		$this->cloud_form_test_context['entry_cleanup_reason'] = 'service_unavailable';
		if ( ! $this->is_cloud_wpforms_test_running() || ! $entry_id || $entry_id !== absint( $this->cloud_form_test_context['entry_id'] ) || $form_id !== absint( $this->cloud_form_test_context['form_id'] ) ) { return; }
		if ( ! is_object( $entries ) || ! is_callable( array( $entries, 'get' ) ) || ! is_callable( array( $entries, 'delete' ) ) ) { return; }
		// WPForms defaults to a current-user capability check. The signed,
		// one-time test context is the authority for this exact internal cleanup.
		// No user role, capability filter, or global permission is changed.
		$args = array( 'cap' => false );
		$entry = $entries->get( $entry_id, $args );
		if ( null === $entry && false === ( $this->cloud_form_test_context['entry_storage_expected'] ?? null ) ) {
			$this->cloud_form_test_context['entry_created'] = false;
			$this->cloud_form_test_context['entry_cleanup'] = 'not_applicable';
			$this->cloud_form_test_context['entry_cleanup_reason'] = 'storage_disabled';
			return;
		}
		if ( ! is_object( $entry ) || ! isset( $entry->entry_id, $entry->form_id ) || absint( $entry->entry_id ) !== $entry_id || absint( $entry->form_id ) !== $form_id ) {
			$this->cloud_form_test_context['entry_cleanup_reason'] = 'entry_identity_mismatch';
			return;
		}
		if ( true !== $entries->delete( $entry_id, $args ) ) {
			$this->cloud_form_test_context['entry_cleanup_reason'] = 'native_delete_rejected';
			return;
		}
		if ( null !== $entries->get( $entry_id, $args ) ) {
			$this->cloud_form_test_context['entry_cleanup_reason'] = 'entry_still_present';
			return;
		}
		$this->cloud_form_test_context['entry_cleanup'] = 'deleted';
		$this->cloud_form_test_context['entry_cleanup_reason'] = 'verified_deleted';
	}

	/** Record that Gravity Forms passed validation and entered submission processing. */
	public function record_gravity_forms_cloud_processing_started( $form_id ) {
		if ( ! $this->is_cloud_gravity_forms_test_running() || absint( $form_id ) !== absint( $this->cloud_form_test_context['form_id'] ) ) {
			return;
		}
		$this->cloud_form_test_context['response_code']    = 'processing';
		$this->cloud_form_test_context['response_message'] = __( 'Gravity Forms passed validation and started processing the controlled submission.', 'site-assurance' );
	}

	/** Record Gravity Forms notification processing without retaining message content. */
	public function record_gravity_forms_cloud_notification_result( $form_id, $success ) {
		if ( ! $this->is_cloud_gravity_forms_test_running() || absint( $form_id ) !== absint( $this->cloud_form_test_context['form_id'] ) ) {
			return;
		}
		if ( $success ) {
			++$this->cloud_form_test_context['mail_successes'];
		} else {
			++$this->cloud_form_test_context['mail_failures'];
			$this->cloud_form_test_context['last_mail_error'] = __( 'Gravity Forms reported that a controlled notification failed during processing.', 'site-assurance' );
		}
	}

	/** Record Gravity Forms entry creation and remove the controlled entry. */
	public function record_gravity_forms_cloud_submission_complete( $entry, $form ) {
		$form_id = absint( is_array( $form ) && isset( $form['id'] ) ? $form['id'] : 0 );
		if ( ! $this->is_cloud_gravity_forms_test_running() || $form_id !== absint( $this->cloud_form_test_context['form_id'] ) ) {
			return;
		}
		$entry_id = absint( is_array( $entry ) && isset( $entry['id'] ) ? $entry['id'] : 0 );
		$this->cloud_form_test_context['submission_status'] = 'passed';
		$this->cloud_form_test_context['response_code']      = $this->cloud_form_test_context['mail_failures'] > 0 ? 'mail_failed' : 'submitted';
		$this->cloud_form_test_context['response_message']   = $this->cloud_form_test_context['mail_failures'] > 0
			? __( 'Gravity Forms created the controlled entry, but notification processing reported a failure.', 'site-assurance' )
			: __( 'Gravity Forms created the controlled entry and processed the submission.', 'site-assurance' );
		$this->cloud_form_test_context['entry_id']      = $entry_id;
		$this->cloud_form_test_context['entry_created'] = $entry_id > 0;
		if ( ! $entry_id ) {
			return;
		}
		$this->cloud_form_test_context['entry_cleanup'] = 'failed';
		$this->cloud_form_test_context['entry_cleanup_reason'] = 'service_unavailable';
		if ( ! is_callable( array( 'GFAPI', 'get_entry' ) ) || ! is_callable( array( 'GFAPI', 'delete_entry' ) ) ) {
			return;
		}
		try {
			$saved = GFAPI::get_entry( $entry_id );
			if ( is_wp_error( $saved ) ) {
				if ( 'not_found' === $saved->get_error_code() ) {
					$this->cloud_form_test_context['entry_cleanup'] = 'deleted';
					$this->cloud_form_test_context['entry_cleanup_reason'] = 'already_deleted';
				} else {
					$this->cloud_form_test_context['entry_cleanup_reason'] = 'entry_lookup_failed';
				}
				return;
			}
			if ( absint( $saved['id'] ?? 0 ) !== $entry_id || absint( $saved['form_id'] ?? 0 ) !== $form_id ) {
				$this->cloud_form_test_context['entry_cleanup_reason'] = 'entry_identity_mismatch';
				return;
			}
			$deleted = GFAPI::delete_entry( $entry_id );
			$remaining = GFAPI::get_entry( $entry_id );
			if ( is_wp_error( $remaining ) && 'not_found' === $remaining->get_error_code() ) {
				$this->cloud_form_test_context['entry_cleanup'] = 'deleted';
				$this->cloud_form_test_context['entry_cleanup_reason'] = 'verified_deleted';
			} else {
				$this->cloud_form_test_context['entry_cleanup_reason'] = is_wp_error( $deleted ) || false === $deleted ? 'native_delete_rejected' : 'entry_removal_unverified';
			}
		} catch ( Throwable $exception ) {
			$this->cloud_form_test_context['entry_cleanup_reason'] = 'native_api_exception';
		}
	}

	/** Record the native confirmation type observed during the controlled request. */
	public function record_gravity_forms_cloud_confirmation( $confirmation, $form_id ) {
		if ( ! $this->is_cloud_gravity_forms_test_running() || absint( $form_id ) !== absint( $this->cloud_form_test_context['form_id'] ) ) {
			return;
		}
		$type = 'message';
		if ( is_array( $confirmation ) ) {
			if ( ! empty( $confirmation['redirect'] ) ) {
				$type = 'redirect';
			} elseif ( ! empty( $confirmation['pageId'] ) ) {
				$type = 'page';
			}
		}
		$this->cloud_form_test_context['confirmation_type'] = $type;
	}

	/** Mark Formidable processing for the authorized transaction. */
	public function record_formidable_cloud_processing_started( $form_id ) {
		if ( ! $this->is_cloud_formidable_test_running() || absint( $form_id ) !== absint( $this->cloud_form_test_context['form_id'] ) ) {
			return '';
		}
		$this->cloud_form_test_context['response_code']    = 'processing';
		$this->cloud_form_test_context['response_message'] = __( 'Formidable Forms started processing the controlled submission.', 'site-assurance' );
		// Assign a key in the signed request before Formidable creates a row. A
		// provider callback ID alone can also refer to a transient entry.
		$entry_key = 'siteassure-' . substr( hash( 'sha256', $this->cloud_form_test_context['run_id'] ), 0, 32 );
		$this->cloud_form_test_context['formidable_entry_key'] = $entry_key;
		return $entry_key;
	}

	/** Record and remove the controlled Formidable entry after actions finish. */
	public function record_formidable_cloud_submission_complete( $entry_id, $form_id ) {
		if ( ! $this->is_cloud_formidable_test_running() || absint( $form_id ) !== absint( $this->cloud_form_test_context['form_id'] ) ) {
			return;
		}
		$entry_id = absint( $entry_id );
		$this->cloud_form_test_context['submission_status'] = 'passed';
		$this->cloud_form_test_context['response_code']      = $this->cloud_form_test_context['mail_failures'] > 0 ? 'mail_failed' : 'submitted';
		$this->cloud_form_test_context['response_message']   = $this->cloud_form_test_context['mail_failures'] > 0
			? __( 'Formidable Forms processed the submission, but WordPress reported a notification failure.', 'site-assurance' )
			: __( 'Formidable Forms completed the controlled submission.', 'site-assurance' );
		$this->cloud_form_test_context['entry_id'] = $entry_id;
		$this->cloud_form_test_context['provider_result_observed_at'] = gmdate( 'Y-m-d\TH:i:s.000\Z' );
		$this->cloud_form_test_context['response_message'] = $this->append_provider_suppression_message( $this->cloud_form_test_context['response_message'] );
		if ( ! empty( $this->cloud_form_test_context['formidable_entry_key'] ) && ! $this->formidable_cleanup_scheduled ) {
			$this->formidable_cleanup_scheduled = true;
			add_action( 'shutdown', array( $this, 'cleanup_formidable_cloud_entry' ), 900 );
		}
	}

	/** Remove the controlled Formidable entry after notifications and actions finish. */
	public function cleanup_formidable_cloud_entry() {
		global $wpdb;
		if ( ! $this->is_cloud_formidable_test_running() ) {
			return;
		}
		$context = &$this->cloud_form_test_context;
		$key = $context['formidable_entry_key'] ?? '';
		if ( ! $key || ! is_callable( array( 'FrmEntry', 'getOne' ) ) ) {
			$context['entry_cleanup_reason'] = 'service_unavailable';
			return;
		}
		try {
			$entry = FrmEntry::getOne( $key, true );
			if ( ! empty( $wpdb->last_error ) ) {
				$context['entry_cleanup_reason'] = 'entry_lookup_failed';
				return;
			}
			if ( ! $entry ) {
				$context['entry_cleanup_reason'] = $context['entry_storage_expected'] ? 'entry_not_found' : 'storage_disabled';
				return;
			}
			$context['entry_cleanup'] = 'failed';
			$entry_id = absint( $entry->id ?? 0 );
			if ( ! $entry_id || ( $entry->item_key ?? '' ) !== $key || absint( $entry->form_id ?? 0 ) !== absint( $context['form_id'] ) ) {
				$context['entry_cleanup_reason'] = 'entry_identity_mismatch';
				return;
			}
			$context['entry_created'] = true;
			if ( $entry_id !== $context['entry_id'] || ! is_callable( array( 'FrmEntry', 'destroy' ) ) ) {
				$context['entry_cleanup_reason'] = $entry_id !== $context['entry_id'] ? 'entry_identity_mismatch' : 'service_unavailable';
				return;
			}
			$deleted = FrmEntry::destroy( $entry_id );
			$remaining = FrmEntry::getOne( $entry_id, true );
			if ( ! $remaining && empty( $wpdb->last_error ) ) {
				$context['entry_cleanup'] = 'deleted';
				$context['entry_cleanup_reason'] = 'verified_deleted';
			} else {
				$context['entry_cleanup_reason'] = false === $deleted ? 'native_delete_rejected' : 'entry_removal_unverified';
			}
		} catch ( Throwable $exception ) {
			$context['entry_cleanup_reason'] = 'native_api_exception';
		}
	}

	/** Record the Formidable success response type. */
	public function record_formidable_cloud_confirmation( $message, $form_id ) {
		if ( ! $this->is_cloud_formidable_test_running() || absint( $form_id ) !== absint( $this->cloud_form_test_context['form_id'] ) ) {
			return;
		}
		$type = is_string( $message ) && preg_match( '#https?://#i', $message ) ? 'redirect' : 'message';
		$this->cloud_form_test_context['confirmation_type'] = $type;
	}

	/** Return a provider-prepared Formidable Forms transaction profile. */
	public function get_formidable_transaction_profile( $form_id, $form_url, $run_id, $inbox_address, $scenario = 'standard' ) {
		$adapter = $this->get_adapter( 'formidable' );
		if ( ! is_object( $adapter ) || ! method_exists( $adapter, 'get_transaction_profile' ) ) {
			return new WP_Error( 'formidable_transaction_unavailable', __( 'Formidable Forms transaction testing is not available.', 'site-assurance' ) );
		}
		return $adapter->get_transaction_profile( $form_id, $form_url, $run_id, $inbox_address, $scenario );
	}

	/** Return a provider-prepared Elementor Forms transaction profile. */
	public function get_elementor_forms_transaction_profile( $form_id, $form_url, $run_id, $inbox_address, $scenario = 'standard' ) {
		$adapter = $this->get_adapter( 'elementor' );
		return is_object( $adapter ) ? $adapter->get_transaction_profile( $form_id, $form_url, $run_id, $inbox_address, $scenario ) : new WP_Error( 'elementor_transaction_unavailable', __( 'Elementor Forms transaction testing is not available.', 'site-assurance' ) );
	}

	/** Return a provider-prepared Divi Contact Forms transaction profile. */
	public function get_divi_forms_transaction_profile( $form_id, $form_url, $run_id, $inbox_address, $scenario = 'standard' ) {
		$adapter = $this->get_adapter( 'divi' );
		return is_object( $adapter ) && method_exists( $adapter, 'get_transaction_profile' )
			? $adapter->get_transaction_profile( $form_id, $form_url, $run_id, $inbox_address, $scenario )
			: new WP_Error( 'divi_transaction_unavailable', __( 'Divi Contact Forms transaction testing is not available.', 'site-assurance' ) );
	}

	/** Record callbacks removed from Divi's post-submit extension point. */
	public function record_divi_cloud_action_suppression( $removed = array() ) {
		if ( ! $this->is_cloud_divi_forms_test_running() ) {
			return;
		}
		$expected = isset( $this->cloud_form_test_context['expected_suppressed_actions'] )
			? $this->cloud_form_test_context['expected_suppressed_actions']
			: array();
		$removed = $removed ? $removed : $expected;
		if ( $expected || $removed ) {
			$this->record_provider_action_suppression( $removed, 'et_pb_contact_form_submit' );
		}
	}

	/** Record that Divi's native anti-spam attributes were disabled for this request. */
	public function record_divi_cloud_antispam_bypass( $hook ) {
		if ( $this->is_cloud_divi_forms_test_running() ) {
			$this->record_cloud_antispam_bypass( 'divi_native', $hook );
		}
	}

	/** Record Divi's privacy-safe provider result. */
	public function record_divi_cloud_submission_complete( $form_id, $has_errors ) {
		if ( ! $this->is_cloud_divi_forms_test_running( $form_id ) ) {
			return;
		}
		$this->cloud_form_test_context['provider_result_observed_at'] = gmdate( 'Y-m-d\TH:i:s.000\Z' );
		$this->cloud_form_test_context['confirmation_type'] = 'message';
		if ( $has_errors ) {
			$this->cloud_form_test_context['submission_status'] = 'failed';
			$this->cloud_form_test_context['response_code'] = 'validation_failed';
			$this->cloud_form_test_context['response_message'] = __( 'Divi rejected the controlled submission during validation.', 'site-assurance' );
			return;
		}
		$this->cloud_form_test_context['submission_status'] = 'passed';
		$this->cloud_form_test_context['response_code'] = 'submitted';
		$this->cloud_form_test_context['response_message'] = $this->append_provider_suppression_message( __( 'Divi accepted the controlled contact-form submission.', 'site-assurance' ) );
	}

	/** Elementor process hook records that the signed request reached the provider. */
	public function record_elementor_cloud_processing_started( $form_id, $record = null, $configured_actions = array() ) {
		unset( $record );
		if ( ! $this->is_cloud_elementor_forms_test_running() || (string) $form_id !== (string) $this->cloud_form_test_context['form_id'] ) { return; }
		$this->cloud_form_test_context['response_code'] = 'processing';
		$this->cloud_form_test_context['response_message'] = __( 'Elementor Forms began processing the controlled submission.', 'site-assurance' );
		$this->cloud_form_test_context['configured_elementor_actions'] = $this->sanitize_elementor_action_descriptors( $configured_actions );
	}

	/** Record the request-scoped allowlist produced immediately before Elementor's action loop. */
	public function record_elementor_cloud_action_filter( $form_id, $configured_actions, $allowed_actions, $suppressed_actions ) {
		if ( ! $this->is_cloud_elementor_forms_test_running() || (string) $form_id !== (string) $this->cloud_form_test_context['form_id'] ) {
			return;
		}
		$this->cloud_form_test_context['elementor_action_filter_applied'] = true;
		$this->cloud_form_test_context['configured_elementor_actions']   = $this->sanitize_elementor_action_descriptors( $configured_actions );
		$this->cloud_form_test_context['allowed_elementor_actions']      = $this->sanitize_elementor_action_descriptors( $allowed_actions );
		$this->cloud_form_test_context['suppressed_elementor_actions']   = $this->sanitize_elementor_action_descriptors( $suppressed_actions );
	}

	/** Record the action names that Elementor actually executed after filtering. */
	public function record_elementor_cloud_action_after_run( $action, $exception = null ) {
		unset( $exception );
		if ( ! $this->is_cloud_elementor_forms_test_running() || ! is_object( $action ) || ! method_exists( $action, 'get_name' ) ) {
			return;
		}
		$id = sanitize_key( (string) $action->get_name() );
		if ( ! $id ) {
			return;
		}
		$label = method_exists( $action, 'get_label' ) ? sanitize_text_field( (string) $action->get_label() ) : '';
		$entry = array(
			'id'       => $id,
			'label'    => $label ? $label : ucwords( str_replace( array( '-', '_' ), ' ', $id ) ),
			'category' => $this->is_allowed_elementor_cloud_action( $id ) ? ( 'redirect' === $id ? 'redirect' : 'email' ) : 'external',
		);
		$executed = $this->sanitize_elementor_action_descriptors( isset( $this->cloud_form_test_context['executed_elementor_actions'] ) ? $this->cloud_form_test_context['executed_elementor_actions'] : array() );
		$executed = $this->merge_elementor_action_descriptor( $executed, $entry );
		$this->cloud_form_test_context['executed_elementor_actions'] = $executed;
		if ( ! $this->is_allowed_elementor_cloud_action( $id ) ) {
			$unexpected = $this->sanitize_elementor_action_descriptors( isset( $this->cloud_form_test_context['unexpected_elementor_actions'] ) ? $this->cloud_form_test_context['unexpected_elementor_actions'] : array() );
			$this->cloud_form_test_context['unexpected_elementor_actions'] = $this->merge_elementor_action_descriptor( $unexpected, $entry );
		}
	}

	/** Elementor new_record hook records a successful provider submission. */
	public function record_elementor_cloud_submission_complete( $record = null ) {
		$id = is_object( $record ) && method_exists( $record, 'get_form_settings' ) ? sanitize_text_field( (string) $record->get_form_settings( 'id' ) ) : '';
		// Native records expose the widget ID; scoped monitors also bind its owner.
		if ( ! $id || ! $this->is_cloud_elementor_forms_test_running( $id ) ) { return; }
		if ( isset( $this->cloud_form_test_context['elementor_uploads_verified'] ) && ! $this->cloud_form_test_context['elementor_uploads_verified'] ) return;

		$configured = $this->sanitize_elementor_action_descriptors( isset( $this->cloud_form_test_context['configured_elementor_actions'] ) ? $this->cloud_form_test_context['configured_elementor_actions'] : array() );
		$suppressed = $this->sanitize_elementor_action_descriptors( isset( $this->cloud_form_test_context['suppressed_elementor_actions'] ) ? $this->cloud_form_test_context['suppressed_elementor_actions'] : array() );
		$unexpected = $this->sanitize_elementor_action_descriptors( isset( $this->cloud_form_test_context['unexpected_elementor_actions'] ) ? $this->cloud_form_test_context['unexpected_elementor_actions'] : array() );
		$required_ids = array();
		foreach ( $configured as $configured_action ) {
			$action_id = isset( $configured_action['id'] ) ? sanitize_key( $configured_action['id'] ) : '';
			if ( $action_id && ! $this->is_allowed_elementor_cloud_action( $action_id ) ) {
				$required_ids[] = $action_id;
			}
		}
		$suppressed_ids = wp_list_pluck( $suppressed, 'id' );
		$missing_ids    = array_diff( array_unique( $required_ids ), $suppressed_ids );
		if ( ( $required_ids && ( empty( $this->cloud_form_test_context['elementor_action_filter_applied'] ) || $missing_ids ) ) || $unexpected ) {
			$this->cloud_form_test_context['submission_status'] = 'failed';
			$this->cloud_form_test_context['response_code'] = 'action_suppression_failed';
			$this->cloud_form_test_context['response_message'] = __( 'Elementor Forms did not confirm that every configured external action was safely suppressed.', 'site-assurance' );
			$this->cloud_form_test_context['provider_result_observed_at'] = gmdate( 'c' );
			return;
		}

		$this->cloud_form_test_context['submission_status'] = 'passed';
		$this->cloud_form_test_context['response_code'] = 'submitted';
		$message = __( 'Elementor Forms accepted the controlled submission.', 'site-assurance' );
		if ( ! empty( $this->cloud_form_test_context['elementor_uploads_verified'] ) ) {
			$count = absint( $this->cloud_form_test_context['upload_success_count'] );
			/* translators: %d: controlled upload files received and processed by Elementor. */
			$message .= ' ' . sprintf( _n( '%d test file was uploaded and processed.', '%d test files were uploaded and processed.', $count, 'site-assurance' ), $count );
		}
		if ( $suppressed ) {
			$labels = array_values( array_unique( wp_list_pluck( $suppressed, 'label' ) ) );
			$list   = $this->elementor_action_label_list( $labels );
			$message .= ' ' . sprintf(
				/* translators: 1: action/provider labels, 2: singular or plural action noun, 3: singular or plural verb. */
				__( 'The %1$s %2$s safely suppressed and %3$s not exercised.', 'site-assurance' ),
				$list,
				1 === count( $labels ) ? __( 'action was', 'site-assurance' ) : __( 'actions were', 'site-assurance' ),
				1 === count( $labels ) ? __( 'was', 'site-assurance' ) : __( 'were', 'site-assurance' )
			);
		}
		$this->cloud_form_test_context['response_message'] = $message;
		$this->cloud_form_test_context['provider_result_observed_at'] = gmdate( 'c' );
	}

	/** Record that Atomic's public action registry was isolated for this request. */
	public function record_elementor_atomic_action_isolation_installed( $registered_types, $suppressed_types ) {
		if ( ! $this->is_cloud_elementor_atomic_test_running() ) {
			return;
		}
		$registered = array_values( array_unique( array_filter( array_map( 'sanitize_key', (array) $registered_types ) ) ) );
		$suppressed = array_values( array_unique( array_filter( array_map( 'sanitize_key', (array) $suppressed_types ) ) ) );
		$expected   = isset( $this->cloud_form_test_context['expected_configured_action_types'] ) ? (array) $this->cloud_form_test_context['expected_configured_action_types'] : array();
		$configured = array();
		$allowed    = array();
		foreach ( $expected as $type ) {
			$descriptor = $this->elementor_atomic_action_descriptor( $type );
			if ( ! $descriptor ) {
				continue;
			}
			$configured[] = $descriptor;
			if ( $this->is_allowed_elementor_atomic_cloud_action( $descriptor['id'] ) ) {
				$allowed[] = $descriptor;
			}
		}
		$this->cloud_form_test_context['elementor_atomic_action_isolation_applied'] = true;
		$this->cloud_form_test_context['elementor_atomic_registered_action_types'] = array_slice( $registered, 0, 50 );
		$this->cloud_form_test_context['configured_elementor_actions'] = $this->sanitize_elementor_action_descriptors( $configured );
		$this->cloud_form_test_context['allowed_elementor_actions'] = $this->sanitize_elementor_action_descriptors( $allowed );
		$this->cloud_form_test_context['action_suppression_applied'] = ! empty( $suppressed );
		$this->cloud_form_test_context['response_code'] = 'processing';
		$this->cloud_form_test_context['response_message'] = __( 'Elementor Atomic Forms began processing the controlled submission with request-scoped action isolation.', 'site-assurance' );
	}

	/** Record a fail-closed Atomic registry setup failure. */
	public function record_elementor_atomic_action_isolation_failure( $message ) {
		if ( ! $this->is_cloud_elementor_atomic_test_running() ) {
			return;
		}
		$this->cloud_form_test_context['submission_status'] = 'failed';
		$this->cloud_form_test_context['elementor_atomic_action_isolation_failed'] = true;
		$this->cloud_form_test_context['response_code'] = 'action_suppression_failed';
		$this->cloud_form_test_context['response_message'] = wp_html_excerpt( sanitize_text_field( $message ), 1000, '…' );
		$this->cloud_form_test_context['provider_result_observed_at'] = gmdate( 'c' );
	}

	/** Record one Atomic non-email action that was replaced by a signed no-op. */
	public function record_elementor_atomic_action_suppressed( $registered_type, $action_context = array() ) {
		if ( ! $this->is_cloud_elementor_atomic_test_running() ) {
			return;
		}
		$actual = sanitize_key( isset( $action_context['action_type'] ) ? $action_context['action_type'] : $registered_type );
		$entry  = $this->elementor_atomic_action_descriptor( $actual );
		if ( ! $entry ) {
			return;
		}
		$this->record_elementor_atomic_observed_action( $entry );
		$suppressed = $this->sanitize_elementor_action_descriptors( isset( $this->cloud_form_test_context['suppressed_elementor_actions'] ) ? $this->cloud_form_test_context['suppressed_elementor_actions'] : array() );
		$this->cloud_form_test_context['suppressed_elementor_actions'] = $this->merge_elementor_action_descriptor( $suppressed, $entry );
		$this->record_provider_action_suppression( array( $entry ), 'elementor_atomic_action_registry' );
		$this->finalize_elementor_atomic_action_result();
	}

	/** Record the retained Atomic email action result. */
	public function record_elementor_atomic_email_action_result( $action_context, $result ) {
		if ( ! $this->is_cloud_elementor_atomic_test_running() ) {
			return;
		}
		$actual = sanitize_key( isset( $action_context['action_type'] ) ? $action_context['action_type'] : 'email' );
		$entry  = $this->elementor_atomic_action_descriptor( $actual );
		if ( ! $entry ) {
			return;
		}
		$this->record_elementor_atomic_observed_action( $entry );
		$executed = $this->sanitize_elementor_action_descriptors( isset( $this->cloud_form_test_context['executed_elementor_actions'] ) ? $this->cloud_form_test_context['executed_elementor_actions'] : array() );
		$this->cloud_form_test_context['executed_elementor_actions'] = $this->merge_elementor_action_descriptor( $executed, $entry );
		if ( ! is_array( $result ) || 'success' !== sanitize_key( isset( $result['status'] ) ? $result['status'] : '' ) ) {
			$failed = isset( $this->cloud_form_test_context['elementor_atomic_failed_action_types'] ) ? (array) $this->cloud_form_test_context['elementor_atomic_failed_action_types'] : array();
			$failed[] = $actual;
			$this->cloud_form_test_context['elementor_atomic_failed_action_types'] = array_values( array_unique( array_filter( array_map( 'sanitize_key', $failed ) ) ) );
			if ( empty( $this->cloud_form_test_context['mail_failures'] ) ) {
				$this->cloud_form_test_context['mail_failures'] = 1;
				$this->cloud_form_test_context['last_mail_error'] = __( 'Elementor Atomic Forms reported that its Email action failed.', 'site-assurance' );
				$this->cloud_form_test_context['mail_observed_at'] = gmdate( 'Y-m-d\TH:i:s.000\Z' );
			}
		}
		$this->finalize_elementor_atomic_action_result();
	}

	/** Track an observed Atomic action and flag any action absent from the profile. */
	private function record_elementor_atomic_observed_action( $entry ) {
		$id = sanitize_key( isset( $entry['id'] ) ? $entry['id'] : '' );
		if ( ! $id ) {
			return;
		}
		$observed = isset( $this->cloud_form_test_context['elementor_atomic_observed_action_types'] ) ? (array) $this->cloud_form_test_context['elementor_atomic_observed_action_types'] : array();
		$observed[] = $id;
		$this->cloud_form_test_context['elementor_atomic_observed_action_types'] = array_values( array_unique( array_filter( array_map( 'sanitize_key', $observed ) ) ) );
		$expected = isset( $this->cloud_form_test_context['expected_configured_action_types'] ) ? (array) $this->cloud_form_test_context['expected_configured_action_types'] : array();
		if ( ! in_array( $id, $expected, true ) ) {
			$unexpected = $this->sanitize_elementor_action_descriptors( isset( $this->cloud_form_test_context['unexpected_elementor_actions'] ) ? $this->cloud_form_test_context['unexpected_elementor_actions'] : array() );
			$this->cloud_form_test_context['unexpected_elementor_actions'] = $this->merge_elementor_action_descriptor( $unexpected, $entry );
		}
	}

	/** Finalize Atomic evidence only after every profile-declared action ran. */
	private function finalize_elementor_atomic_action_result( $force = false ) {
		$expected = array_values( array_unique( array_filter( array_map( 'sanitize_key', isset( $this->cloud_form_test_context['expected_configured_action_types'] ) ? (array) $this->cloud_form_test_context['expected_configured_action_types'] : array() ) ) ) );
		$observed = array_values( array_unique( array_filter( array_map( 'sanitize_key', isset( $this->cloud_form_test_context['elementor_atomic_observed_action_types'] ) ? (array) $this->cloud_form_test_context['elementor_atomic_observed_action_types'] : array() ) ) ) );
		if ( ! $expected || array_diff( $expected, $observed ) ) {
			if ( $force && empty( $this->cloud_form_test_context['elementor_atomic_action_isolation_failed'] ) ) {
				$this->cloud_form_test_context['submission_status'] = 'failed';
				$this->cloud_form_test_context['response_code'] = 'action_suppression_failed';
				$this->cloud_form_test_context['response_message'] = __( 'Elementor Atomic Forms did not execute every action declared by the prepared profile, so the controlled result was rejected.', 'site-assurance' );
				$this->cloud_form_test_context['provider_result_observed_at'] = gmdate( 'c' );
			}
			return;
		}

		$suppressed = $this->sanitize_elementor_action_descriptors( isset( $this->cloud_form_test_context['suppressed_elementor_actions'] ) ? $this->cloud_form_test_context['suppressed_elementor_actions'] : array() );
		$suppressed_ids = wp_list_pluck( $suppressed, 'id' );
		$required = array_values(
			array_filter(
				$expected,
				function ( $action ) {
					return ! $this->is_allowed_elementor_atomic_cloud_action( $action );
				}
			)
		);
		$failed     = isset( $this->cloud_form_test_context['elementor_atomic_failed_action_types'] ) ? (array) $this->cloud_form_test_context['elementor_atomic_failed_action_types'] : array();
		$unexpected = $this->sanitize_elementor_action_descriptors( isset( $this->cloud_form_test_context['unexpected_elementor_actions'] ) ? $this->cloud_form_test_context['unexpected_elementor_actions'] : array() );
		if ( empty( $this->cloud_form_test_context['elementor_atomic_action_isolation_applied'] ) || ! empty( $this->cloud_form_test_context['elementor_atomic_action_isolation_failed'] ) || array_diff( $required, $suppressed_ids ) || $unexpected ) {
			$this->cloud_form_test_context['submission_status'] = 'failed';
			$this->cloud_form_test_context['response_code'] = 'action_suppression_failed';
			$this->cloud_form_test_context['response_message'] = __( 'Elementor Atomic Forms did not confirm that every configured non-email action was safely suppressed.', 'site-assurance' );
			$this->cloud_form_test_context['provider_result_observed_at'] = gmdate( 'c' );
			return;
		}
		if ( $failed ) {
			$this->cloud_form_test_context['submission_status'] = 'passed';
			$this->cloud_form_test_context['response_code'] = 'mail_failed';
			$this->cloud_form_test_context['confirmation_type'] = 'message';
			$this->cloud_form_test_context['response_message'] = $this->append_provider_suppression_message( __( 'Elementor Atomic Forms processed the controlled submission, but its Email action failed.', 'site-assurance' ) );
			$this->cloud_form_test_context['provider_result_observed_at'] = gmdate( 'c' );
			return;
		}

		$this->cloud_form_test_context['submission_status'] = 'passed';
		$this->cloud_form_test_context['response_code'] = 'submitted';
		$this->cloud_form_test_context['confirmation_type'] = 'message';
		$this->cloud_form_test_context['response_message'] = $this->append_provider_suppression_message( __( 'Elementor Atomic Forms accepted the controlled submission and completed its Email action.', 'site-assurance' ) );
		$this->cloud_form_test_context['provider_result_observed_at'] = gmdate( 'c' );
	}

	/** Return a bounded action descriptor without using user-defined admin text. */
	private function elementor_atomic_action_descriptor( $action ) {
		$action = sanitize_key( (string) $action );
		if ( ! $action ) {
			return array();
		}
		$labels = array(
			'email'               => 'Email',
			'collect-submissions' => 'Collect Submissions',
			'webhook'             => 'Webhook',
		);
		$label = isset( $labels[ $action ] ) ? $labels[ $action ] : ( preg_match( '/^email_(\d+)$/', $action, $matches ) ? 'Email ' . absint( $matches[1] ) : ucwords( str_replace( array( '-', '_' ), ' ', $action ) ) );
		$category = $this->is_allowed_elementor_atomic_cloud_action( $action )
			? 'email'
			: ( 'collect-submissions' === $action ? 'entry_storage' : ( 'webhook' === $action ? 'external_delivery' : 'external' ) );
		return array(
			'id'       => $action,
			'label'    => wp_html_excerpt( sanitize_text_field( $label ), 100, '…' ),
			'category' => $category,
		);
	}

	/** Normalize and bound Elementor action evidence before it leaves WordPress. */
	private function sanitize_elementor_action_descriptors( $actions ) {
		$sanitized = array();
		foreach ( (array) $actions as $action ) {
			if ( is_string( $action ) ) {
				$action = array( 'id' => $action );
			}
			if ( ! is_array( $action ) ) {
				continue;
			}
			$id = sanitize_key( isset( $action['id'] ) ? $action['id'] : '' );
			if ( ! $id ) {
				continue;
			}
			$label = sanitize_text_field( isset( $action['label'] ) ? $action['label'] : '' );
			if ( ! $label ) {
				$label = ucwords( str_replace( array( '-', '_' ), ' ', $id ) );
			}
			$category = sanitize_key( isset( $action['category'] ) ? $action['category'] : 'external' );
			$sanitized = $this->merge_elementor_action_descriptor(
				$sanitized,
				array(
					'id'       => $id,
					'label'    => wp_html_excerpt( $label ? $label : __( 'Email opt-in', 'site-assurance' ), 100, '…' ),
					'category' => $category ? $category : 'external',
				)
			);
			if ( count( $sanitized ) >= 50 ) {
				break;
			}
		}
		return $sanitized;
	}

	/** Merge one Elementor action descriptor by its stable action ID. */
	private function merge_elementor_action_descriptor( $actions, $candidate ) {
		$candidate_id = isset( $candidate['id'] ) ? sanitize_key( $candidate['id'] ) : '';
		if ( ! $candidate_id ) {
			return array_values( (array) $actions );
		}
		foreach ( (array) $actions as $action ) {
			if ( isset( $action['id'] ) && $candidate_id === sanitize_key( $action['id'] ) ) {
				return array_values( (array) $actions );
			}
		}
		$actions[] = $candidate;
		return array_values( array_slice( $actions, 0, 50 ) );
	}

	/** Whether an Elementor action is intentionally retained during the test. */
	private function is_allowed_elementor_cloud_action( $action ) {
		return in_array( sanitize_key( (string) $action ), array( 'email', 'email_2', 'email2', 'redirect' ), true );
	}

	/** Whether an Atomic action may execute with its mail rerouted to SiteAssure. */
	private function is_allowed_elementor_atomic_cloud_action( $action ) {
		return (bool) preg_match( '/^email(?:_\d+)?$/', sanitize_key( (string) $action ) );
	}

	/** Format a short natural-language action/provider list. */
	private function elementor_action_label_list( $labels ) {
		$labels = array_values(
			array_filter(
				array_map(
					function ( $label ) {
						return wp_html_excerpt( sanitize_text_field( $label ), 100, '…' );
					},
					(array) $labels
				)
			)
		);
		if ( ! $labels ) {
			return __( 'email opt-in', 'site-assurance' );
		}
		if ( 1 === count( $labels ) ) {
			return $labels[0];
		}
		$last = array_pop( $labels );
		return implode( ', ', $labels ) . ' ' . __( 'and', 'site-assurance' ) . ' ' . $last;
	}

	/** Record provider actions removed by a request-scoped suppression mechanism. */
	private function record_provider_action_suppression( $actions, $hook = '' ) {
		if ( ! $this->is_cloud_form_test_running() ) {
			return;
		}
		$actions = $this->sanitize_elementor_action_descriptors( $actions );
		$current = $this->sanitize_elementor_action_descriptors( isset( $this->cloud_form_test_context['suppressed_provider_actions'] ) ? $this->cloud_form_test_context['suppressed_provider_actions'] : array() );
		$expected = $this->sanitize_elementor_action_descriptors( isset( $this->cloud_form_test_context['expected_suppressed_actions'] ) ? $this->cloud_form_test_context['expected_suppressed_actions'] : array() );
		$expected_ids = wp_list_pluck( $expected, 'id' );
		$unexpected = $this->sanitize_elementor_action_descriptors( isset( $this->cloud_form_test_context['unexpected_provider_actions'] ) ? $this->cloud_form_test_context['unexpected_provider_actions'] : array() );
		foreach ( $actions as $action ) {
			$current = $this->merge_elementor_action_descriptor( $current, $action );
			if ( ! in_array( $action['id'], $expected_ids, true ) ) {
				$unexpected = $this->merge_elementor_action_descriptor( $unexpected, $action );
			}
		}
		$this->cloud_form_test_context['action_suppression_applied']  = true;
		$this->cloud_form_test_context['suppressed_provider_actions'] = $current;
		$this->cloud_form_test_context['unexpected_provider_actions'] = $unexpected;
		if ( $hook ) {
			$hooks = isset( $this->cloud_form_test_context['action_suppression_hooks'] ) && is_array( $this->cloud_form_test_context['action_suppression_hooks'] ) ? $this->cloud_form_test_context['action_suppression_hooks'] : array();
			$hook  = sanitize_text_field( $hook );
			if ( $hook && ! in_array( $hook, $hooks, true ) ) {
				$hooks[] = $hook;
			}
			$this->cloud_form_test_context['action_suppression_hooks'] = array_values( array_slice( $hooks, 0, 20 ) );
		}
	}

	/** Append exact provider names to a successful controlled-submission result. */
	private function append_provider_suppression_message( $message ) {
		$actions = $this->sanitize_elementor_action_descriptors( isset( $this->cloud_form_test_context['suppressed_provider_actions'] ) ? $this->cloud_form_test_context['suppressed_provider_actions'] : array() );
		if ( ! $actions ) {
			return $message;
		}
		$labels = array_values( array_unique( wp_list_pluck( $actions, 'label' ) ) );
		$template = 1 === count( $labels )
			? /* translators: %s: suppressed form action name or names. */ __( 'The %s action was safely suppressed and was not exercised.', 'site-assurance' )
			: /* translators: %s: suppressed form action name or names. */ __( 'The %s actions were safely suppressed and were not exercised.', 'site-assurance' );
		return rtrim( (string) $message ) . ' ' . sprintf( $template, $this->elementor_action_label_list( $labels ) );
	}

	/** Return a provider-prepared Gravity Forms transaction profile. */
	public function get_gravity_forms_transaction_profile( $form_id, $form_url, $run_id, $inbox_address, $scenario = 'standard' ) {
		$adapter = $this->get_adapter( 'gravityforms' );
		if ( ! is_object( $adapter ) || ! method_exists( $adapter, 'get_transaction_profile' ) ) {
			return new WP_Error( 'gravity_forms_transaction_unavailable', __( 'Gravity Forms transaction testing is not available.', 'site-assurance' ) );
		}
		return $adapter->get_transaction_profile( $form_id, $form_url, $run_id, $inbox_address, $scenario );
	}

	/** Return a provider-prepared WPForms transaction profile. */
	public function get_wpforms_transaction_profile( $form_id, $form_url, $run_id, $inbox_address, $scenario = 'standard' ) {
		$adapter = $this->get_adapter( 'wpforms' );
		if ( ! is_object( $adapter ) || ! method_exists( $adapter, 'get_transaction_profile' ) ) {
			return new WP_Error( 'wpforms_transaction_unavailable', __( 'WPForms transaction testing is not available.', 'site-assurance' ) );
		}
		return $adapter->get_transaction_profile( $form_id, $form_url, $run_id, $inbox_address, $scenario );
	}

	/**
	 * Suppress common Contact Form 7 downstream integration hooks for this
	 * request so the controlled test cannot create CRM, webhook, SMS, or other
	 * third-party side effects. CF7's own mail processing remains active.
	 */
	private function suppress_cloud_cf7_test_side_effects() {
		$expected = $this->sanitize_elementor_action_descriptors( isset( $this->cloud_form_test_context['expected_suppressed_actions'] ) ? $this->cloud_form_test_context['expected_suppressed_actions'] : array() );
		$removed  = array();
		foreach ( $expected as $action ) {
			$callback = $this->cf7_optin_callback( $action['id'] );
			if ( $callback && function_exists( $callback ) && false !== has_action( 'wpcf7_submit', $callback ) ) {
				$removed[] = $action;
			}
		}
		foreach ( array( 'wpcf7_before_send_mail', 'wpcf7_mail_sent', 'wpcf7_mail_failed', 'wpcf7_submit' ) as $hook ) {
			remove_all_actions( $hook );
		}
		if ( $expected ) {
			$this->cloud_form_test_context['action_suppression_applied'] = true;
			$this->record_provider_action_suppression( $removed, 'wpcf7_submit' );
		}
	}

	/**
	 * Suppress common WPForms integration actions while preserving core entry,
	 * notification, and confirmation processing. The entry-save hook also hosts
	 * WPForms Pro's native storage callback, which must survive the isolation.
	 */
	private function suppress_cloud_wpforms_test_side_effects( $runtime = false ) {
		$form_id = absint( isset( $this->cloud_form_test_context['form_id'] ) ? $this->cloud_form_test_context['form_id'] : 0 );
		$hooks = $runtime
			? array( 'wpforms_process_entry_save', 'wpforms_process_entry_saved', 'wpforms_process_complete', 'wpforms_ajax_submit_completed' )
			: array( 'wpforms_process_before', 'wpforms_process', 'wpforms_process_entry_save', 'wpforms_process_entry_saved', 'wpforms_process_complete', 'wpforms_ajax_submit_completed' );
		foreach ( $hooks as $hook ) {
			if ( 'wpforms_process_entry_save' === $hook ) {
				$this->isolate_wpforms_native_entry_save();
			} else {
				remove_all_actions( $hook );
			}
		}
		if ( $form_id ) {
			$form_hooks = $runtime
				? array( 'wpforms_process_' . $form_id, 'wpforms_process_complete_' . $form_id )
				: array( 'wpforms_process_before_' . $form_id, 'wpforms_process_' . $form_id, 'wpforms_process_complete_' . $form_id );
			foreach ( $form_hooks as $hook ) {
				remove_all_actions( $hook );
			}
		}
		$adapter = $this->get_adapter( 'wpforms' );
		if ( is_object( $adapter ) && method_exists( $adapter, 'register_cloud_test_hooks' ) ) {
			$adapter->register_cloud_test_hooks();
		}
		add_filter( 'wpforms_tasks_entry_emails_trigger_send_same_process', '__return_true', PHP_INT_MAX );
	}

	/** Preserve only the native Pro entry writer, not arbitrary entry-save extensions. */
	private function isolate_wpforms_native_entry_save() {
		global $wp_filter;
		$hook = 'wpforms_process_entry_save';
		$root = defined( 'WPFORMS_PLUGIN_DIR' ) ? WPFORMS_PLUGIN_DIR : ( defined( 'WPFORMS_PLUGIN_FILE' ) ? dirname( WPFORMS_PLUGIN_FILE ) : '' );
		$native_file = $root ? realpath( rtrim( $root, '/\\' ) . '/pro/wpforms-pro.php' ) : false;
		$preserved = array();
		$priorities = isset( $wp_filter[ $hook ] ) && is_object( $wp_filter[ $hook ] ) && isset( $wp_filter[ $hook ]->callbacks ) ? $wp_filter[ $hook ]->callbacks : array();
		foreach ( $priorities as $priority => $callbacks ) {
			foreach ( $callbacks as $registered ) {
				$callback = isset( $registered['function'] ) ? $registered['function'] : null;
				if ( ! $native_file || ! is_array( $callback ) || count( $callback ) !== 2 || ! is_object( $callback[0] ) || 'entry_save' !== $callback[1] || ! is_callable( $callback ) ) { continue; }
				try {
					$method_file = ( new ReflectionMethod( $callback[0], $callback[1] ) )->getFileName();
					if ( ! $method_file || realpath( $method_file ) !== $native_file ) { continue; }
					$preserved[] = array( $callback, (int) $priority, isset( $registered['accepted_args'] ) ? (int) $registered['accepted_args'] : 4 );
				} catch ( Throwable $exception ) { continue; }
			}
		}
		remove_all_actions( $hook );
		foreach ( $preserved as $registration ) { add_action( $hook, $registration[0], $registration[1], $registration[2] ); }
		$this->cloud_form_test_context['wpforms_native_entry_save_preserved'] = ! empty( $preserved );
	}

	/**
	 * Suppress request-scoped Gravity Forms integration callbacks while preserving
	 * entry creation, notification processing, confirmation handling, and Site
	 * Assurance outcome capture. Official Webhooks feeds are suppressed before
	 * processing or background queuing; other active add-on feeds remain excluded.
	 */
	private function suppress_cloud_gravity_forms_test_side_effects() {
		$form_id = absint( isset( $this->cloud_form_test_context['form_id'] ) ? $this->cloud_form_test_context['form_id'] : 0 );
		if ( $form_id ) $this->gravity_forms_safety->arm( $form_id );
		foreach ( array( 'gform_pre_submission', 'gform_after_submission', 'gform_after_email' ) as $hook ) {
			remove_all_actions( $hook );
		}
		foreach ( array( 'gform_confirmation' ) as $hook ) {
			remove_all_filters( $hook );
		}
		if ( $form_id ) {
			foreach ( array( 'gform_pre_submission_' . $form_id, 'gform_after_submission_' . $form_id, 'gform_after_email_' . $form_id ) as $hook ) {
				remove_all_actions( $hook );
			}
			remove_all_filters( 'gform_confirmation_' . $form_id );
			$akismet_available = $this->is_gravity_forms_akismet_active()
				|| ( $this->is_akismet_active() && '' !== $this->get_akismet_api_key() );
			if ( $akismet_available ) {
				$akismet_hook = 'gform_akismet_enabled_' . $form_id;
				add_filter( $akismet_hook, '__return_false', PHP_INT_MAX );
				$this->record_cloud_antispam_bypass( 'akismet', $akismet_hook );
			}
		}
		$adapter = $this->get_adapter( 'gravityforms' );
		if ( is_object( $adapter ) && method_exists( $adapter, 'register_cloud_test_hooks' ) ) {
			$adapter->register_cloud_test_hooks();
		}
		add_filter( 'gform_is_asynchronous_notifications_enabled', '__return_false', PHP_INT_MAX );
	}

	public function is_authorized_gravity_forms_test( $form_id ) {
		return $this->is_cloud_gravity_forms_test_running() && absint( $form_id ) > 0
			&& absint( $form_id ) === absint( $this->cloud_form_test_context['form_id'] ?? 0 );
	}

	public function record_gravity_forms_suppressed_feed( $feed ) {
		if ( ! $this->is_cloud_gravity_forms_test_running() ) return;
		$key = absint( $feed['feed_id'] ?? 0 ) . ':' . sanitize_key( $feed['addon'] ?? '' );
		$this->cloud_form_test_context['suppressed_gravity_forms_feeds'][ $key ] = array(
			'feed_id' => absint( $feed['feed_id'] ?? 0 ), 'addon' => sanitize_key( $feed['addon'] ?? '' ),
			'policy' => 'excluded_from_controlled_test', 'background_processing' => 'prevented',
		);
	}

	public function validate_gravity_forms_locally( $form_id, $inputs ) {
		return $this->gravity_forms_safety->validate_local( $form_id, $inputs );
	}

	public function gravity_forms_validation_trace() { return $this->gravity_forms_safety->trace(); }

	/** Suppress non-email Formidable actions for the authorized controlled entry. */
	private function suppress_cloud_formidable_test_side_effects() {
		$adapter = $this->get_adapter( 'formidable' );
		if ( is_object( $adapter ) && method_exists( $adapter, 'register_cloud_test_hooks' ) ) {
			$adapter->register_cloud_test_hooks();
		}
		add_filter( 'frm_skip_form_action', array( $this, 'skip_non_email_formidable_action' ), PHP_INT_MAX, 4 );
	}

	/**
	 * Suppress Elementor extension points and install the request-scoped action
	 * allowlist after all previously registered callbacks have been removed.
	 *
	 * Elementor's own Email, Email 2, and Redirect action objects still run. All
	 * other configured Actions After Submit are removed immediately before the
	 * action loop. Generic process, after-run, mail-sent, and new-record extension
	 * callbacks are also removed for this request. Contact Form DB's independent
	 * component can still invoke its hook, so its receiving callbacks are cleared.
	 */
	private function suppress_cloud_elementor_forms_test_side_effects() {
		$adapter = $this->get_adapter( 'elementor' );
		if ( is_object( $adapter ) && method_exists( $adapter, 'capture_cloud_upload_handler' ) ) $adapter->capture_cloud_upload_handler();
		foreach ( array( 'elementor_pro/forms/process', 'elementor_pro/forms/actions/after_run', 'elementor_pro/forms/mail_sent', 'elementor_pro/forms/new_record', 'cfdb_submit' ) as $hook ) {
			remove_all_actions( $hook );
		}
		foreach ( array( 'elementor_pro/forms/record/actions_before', 'elementor_pro/forms/submit_actions' ) as $hook ) {
			remove_all_filters( $hook );
		}

		$adapter = $this->get_adapter( 'elementor' );
		if ( is_object( $adapter ) && method_exists( $adapter, 'register_cloud_test_hooks' ) ) {
			$adapter->register_cloud_test_hooks();
		}
	}

	/**
	 * Isolate Divi's generic contact-form extension hook for the signed request.
	 * Native Divi validation, wp_mail(), messages, and redirects do not depend on
	 * this hook and continue to run normally.
	 */
	private function suppress_cloud_divi_forms_test_side_effects() {
		$adapter = $this->get_adapter( 'divi' );
		if ( is_object( $adapter ) && method_exists( $adapter, 'register_cloud_test_hooks' ) ) {
			$adapter->register_cloud_test_hooks();
		}
	}

	/** Whether a cloud provider uses a stable string form identifier. */
	private function is_string_form_provider( $provider ) {
		return in_array( sanitize_key( $provider ), array( 'elementor_forms', 'divi_forms' ), true );
	}

	/** Map cloud provider identifiers back to local adapter keys. */
	private function cloud_provider_adapter_id( $provider ) {
		$map = array(
			'contact_form_7'  => 'cf7',
			'wpforms'         => 'wpforms',
			'gravity_forms'   => 'gravityforms',
			'formidable_forms'=> 'formidable',
			'elementor_forms' => 'elementor',
			'divi_forms'      => 'divi',
			'ninja_forms'     => 'ninjaforms',
		);
		$provider = sanitize_key( $provider );
		return isset( $map[ $provider ] ) ? $map[ $provider ] : $provider;
	}

	/** Skip CRM, payment, registration, post, webhook, and other non-email actions. */
	public function skip_non_email_formidable_action( $skip, $args = null, $entry = null, $form = null ) {
		unset( $entry );
		if ( ! $this->is_cloud_formidable_test_running() ) {
			return $skip;
		}
		$form_id = 0;
		if ( is_object( $form ) && isset( $form->id ) ) {
			$form_id = absint( $form->id );
		} elseif ( is_array( $form ) && isset( $form['id'] ) ) {
			$form_id = absint( $form['id'] );
		} elseif ( is_array( $args ) && isset( $args['form'] ) ) {
			$candidate_form = $args['form'];
			$form_id = is_object( $candidate_form ) && isset( $candidate_form->id ) ? absint( $candidate_form->id ) : ( is_array( $candidate_form ) && isset( $candidate_form['id'] ) ? absint( $candidate_form['id'] ) : 0 );
		}
		if ( $form_id && $form_id !== absint( $this->cloud_form_test_context['form_id'] ) ) {
			return $skip;
		}

		// Current Formidable versions pass an arguments array containing the
		// action object. Retain compatibility with older/direct signatures too.
		$action = is_array( $args ) && isset( $args['action'] ) ? $args['action'] : $args;
		$type   = '';
		if ( is_object( $action ) ) {
			foreach ( array( 'post_excerpt', 'action_key', 'type', 'id_base', 'name' ) as $property ) {
				if ( isset( $action->{$property} ) && $action->{$property} ) {
					$type = sanitize_key( $action->{$property} );
					break;
				}
			}
		} elseif ( is_array( $action ) ) {
			foreach ( array( 'post_excerpt', 'action_key', 'type', 'id_base', 'name' ) as $property ) {
				if ( isset( $action[ $property ] ) && '' !== trim( (string) $action[ $property ] ) ) {
					$type = sanitize_key( $action[ $property ] );
					break;
				}
			}
		}

		$adapter = $this->get_adapter( 'formidable' );
		$is_email = is_object( $adapter ) && method_exists( $adapter, 'is_email_action' )
			? $adapter->is_email_action( $action )
			: in_array( $type, array( 'email', 'email_notification', 'send_email', 'email_confirmation', 'admin_notification', 'user_notification', 'notification_email', 'admin_email', 'user_email' ), true );
		if ( $is_email ) {
			return $skip;
		}

		$descriptor = is_object( $adapter ) && method_exists( $adapter, 'describe_action' )
			? $adapter->describe_action( $action )
			: array( 'id' => $type ? $type : 'unknown', 'label' => $type ? ucwords( str_replace( '_', ' ', $type ) ) : __( 'Email opt-in', 'site-assurance' ), 'category' => 'external' );
		$this->record_provider_action_suppression( array( $descriptor ), 'frm_skip_form_action' );
		$current = isset( $this->cloud_form_test_context['suppressed_formidable_actions'] ) && is_array( $this->cloud_form_test_context['suppressed_formidable_actions'] ) ? $this->cloud_form_test_context['suppressed_formidable_actions'] : array();
		$recorded_type = isset( $descriptor['id'] ) ? sanitize_key( $descriptor['id'] ) : ( $type ? $type : 'unknown' );
		if ( ! in_array( $recorded_type, $current, true ) ) {
			$current[] = $recorded_type;
		}
		$this->cloud_form_test_context['suppressed_formidable_actions'] = array_values( array_slice( $current, 0, 20 ) );
		return true;
	}

	/** Skip CF7 spam/challenge evaluation only for the authorized one-time test. */
	public function skip_spam_for_authorized_cloud_test( $skip ) {
		if ( $skip || ! $this->is_cloud_cf7_test_running() ) {
			return $skip;
		}
		$this->record_cloud_antispam_bypass( 'form_provider', 'wpcf7_skip_spam_check' );
		return true;
	}

	/** Bypass WPForms CAPTCHA verification only for the signed transaction request. */
	public function bypass_wpforms_captcha_for_authorized_test( $bypass, $entry = array(), $form_data = array() ) {
		if ( ! $this->is_cloud_wpforms_test_running() ) {
			return $bypass;
		}
		$form_id = isset( $form_data['id'] ) ? absint( $form_data['id'] ) : ( isset( $entry['id'] ) ? absint( $entry['id'] ) : 0 );
		$authorized = $form_id === absint( $this->cloud_form_test_context['form_id'] );
		if ( $authorized ) {
			$this->record_cloud_antispam_bypass( 'form_provider', 'wpforms_process_bypass_captcha' );
		}
		return $authorized ? true : $bypass;
	}

	/** Exempt only the signed submission from the provider's honeypot. */
	public function bypass_wpforms_honeypot_for_authorized_test( $bypass, $form_data, $entry ) {
		if ( ! $this->is_cloud_wpforms_test_running() || ! in_array( $this->cloud_form_test_context['request_transport'], array( 'wpforms_ajax', 'standard_post' ), true ) ) {
			return $bypass;
		}
		$form_id = absint( $form_data['id'] ?? 0 );
		if ( ! $form_id || $form_id !== absint( $this->cloud_form_test_context['form_id'] ) || $form_id !== absint( $entry['id'] ?? 0 ) ) {
			return $bypass;
		}
		$this->record_cloud_antispam_bypass( 'form_provider', 'wpforms_process_anti_spam_honeypot_bypass' );
		return true;
	}

	/** Disable frontend CAPTCHA initialization on the signed browser page only. */
	public function disable_wpforms_frontend_captcha_for_authorized_test( $disabled ) {
		if ( $disabled || ! $this->is_cloud_wpforms_test_running() ) {
			return $disabled;
		}
		$this->record_cloud_antispam_bypass( 'form_provider', 'wpforms_frontend_recaptcha_disable' );
		return true;
	}

	/**
	 * Disable the saved CAPTCHA flag only inside the authorized WPForms page or
	 * processing request. WPForms recommends this form-data approach for
	 * automated Turnstile testing; real visitor form data is never modified.
	 *
	 * @param array $form_data WPForms form data.
	 * @return array
	 */
	public function disable_wpforms_form_captcha_for_authorized_test( $form_data ) {
		if ( ! $this->is_cloud_wpforms_test_running() || ! is_array( $form_data ) ) {
			return $form_data;
		}
		$form_id = absint( isset( $form_data['id'] ) ? $form_data['id'] : 0 );
		if ( $form_id !== absint( $this->cloud_form_test_context['form_id'] ) ) {
			return $form_data;
		}
		$this->record_cloud_antispam_bypass( 'form_provider', 'wpforms_frontend_form_data' );
		if ( ! isset( $form_data['settings'] ) || ! is_array( $form_data['settings'] ) ) {
			$form_data['settings'] = array();
		}
		$form_data['settings']['recaptcha'] = '0';
		if ( ! empty( $this->cloud_form_test_context['wpforms_upload_root'] ) ) {
			foreach ( $form_data['fields'] ?? array() as $id => $field ) {
				if ( 'file-upload' === ( $field['type'] ?? '' ) ) {
					$form_data['fields'][ $id ]['media_library'] = '0';
				}
			}
		}
		return $form_data;
	}

	/** Avoid hard-blocking a signed test that an optional WPForms spam filter flags. */
	public function allow_authorized_wpforms_spam_test( $enabled ) {
		if ( ! $this->is_cloud_wpforms_test_running() ) {
			return $enabled;
		}
		$this->record_cloud_antispam_bypass( 'form_provider', 'wpforms_process_is_block_submission_by_spam_filtering_enabled' );
		return false;
	}

	/**
	 * Replace Divi's configured recipient before its notification is assembled.
	 *
	 * Divi exposes only the recipient to this filter. The signed request context
	 * already scopes the change to one authorized form test, so normal visitor
	 * submissions and every other form remain untouched.
	 *
	 * @param string|array $recipient Divi notification recipient.
	 * @return string|array
	 */
	public function reroute_authorized_divi_recipient( $recipient ) {
		if ( ! $this->is_cloud_divi_forms_test_running() ) {
			return $recipient;
		}

		$this->cloud_form_test_context['divi_provider_recipient_rerouted'] = true;
		return $this->cloud_form_test_context['inbox_address'];
	}

	/**
	 * Reroute only the authorized test's WordPress mail calls to the independent
	 * SiteAssure receiving address. Normal recipients are never contacted.
	 *
	 * @param array $args wp_mail arguments.
	 * @return array
	 */
	public function reroute_authorized_cloud_test_mail( $args ) {
		if ( ! $this->is_cloud_form_test_running() || ! is_array( $args ) ) {
			return $args;
		}

		$this->cloud_form_test_context['mail_reroute_attempted'] = true;
		$args['to']      = $this->cloud_form_test_context['inbox_address'];
		$args['subject'] = $this->authorized_test_subject( isset( $args['subject'] ) ? $args['subject'] : '' );
		$args['headers'] = $this->sanitize_authorized_test_headers( isset( $args['headers'] ) ? $args['headers'] : array() );
		return $args;
	}

	/** Reroute native WPForms attributes before an SMTP plugin can replace wp_mail(). */
	public function reroute_authorized_wpforms_email_atts( $email, $form_id ) {
		if ( ! $this->is_cloud_wpforms_test_running() || ! is_array( $email ) || absint( $form_id ) !== absint( $this->cloud_form_test_context['form_id'] ) ) { return $email; }
		$email['address'] = array( $this->cloud_form_test_context['inbox_address'] );
		$email['carboncopy'] = array();
		$email['cc'] = array();
		$email['bcc'] = array();
		$email['subject'] = $this->authorized_test_subject( isset( $email['subject'] ) ? $email['subject'] : '' );
		$this->cloud_form_test_context['mail_reroute_attempted'] = true;
		$this->cloud_form_test_context['wpforms_provider_recipient_rerouted'] = true;
		return $email;
	}

	/** Final native WPForms mail boundary, independent of wp_mail filter support. */
	public function reroute_authorized_wpforms_mail_data( $data, $email = null ) {
		if ( ! $this->is_cloud_wpforms_test_running() || ! is_array( $data ) ) { return $data; }
		$form_data = is_object( $email ) && isset( $email->form_data ) ? $email->form_data : array();
		if ( is_array( $form_data ) && ! empty( $form_data['id'] ) && absint( $form_data['id'] ) !== absint( $this->cloud_form_test_context['form_id'] ) ) { return $data; }
		$data = $this->reroute_authorized_cloud_test_mail( $data );
		unset( $data['cc'], $data['bcc'], $data['carboncopy'] );
		$this->cloud_form_test_context['wpforms_provider_recipient_rerouted'] = true;
		return $data;
	}

	/**
	 * Reroute Contact Form 7 before it calls wp_mail(). This provider-level hook
	 * remains effective when an SMTP plugin replaces or short-circuits wp_mail()
	 * and does not honour WordPress's generic wp_mail argument filter.
	 *
	 * @param array $components Contact Form 7 mail components.
	 * @param mixed $contact_form Current Contact Form 7 form.
	 * @param mixed $mail Current Contact Form 7 mail object.
	 * @return array
	 */
	public function reroute_authorized_cf7_mail_components( $components, $contact_form = null, $mail = null ) {
		unset( $mail );
		if ( ! $this->is_cloud_cf7_test_running() || ! is_array( $components ) ) {
			return $components;
		}

		$form_id = 0;
		if ( is_object( $contact_form ) && method_exists( $contact_form, 'id' ) ) {
			$form_id = absint( $contact_form->id() );
		}
		if ( $form_id && $form_id !== absint( $this->cloud_form_test_context['form_id'] ) ) {
			return $components;
		}

		$components['recipient']          = $this->cloud_form_test_context['inbox_address'];
		$components['subject']            = $this->authorized_test_subject( isset( $components['subject'] ) ? $components['subject'] : '' );
		$components['additional_headers'] = $this->sanitize_authorized_test_headers( isset( $components['additional_headers'] ) ? $components['additional_headers'] : '' );
		return $components;
	}

	/** Keep a controlled CF7 transaction to one primary notification. */
	public function suppress_authorized_cf7_additional_mail( $additional_mail, $contact_form = null ) {
		unset( $contact_form );
		return $this->is_cloud_cf7_test_running() ? array() : $additional_mail;
	}

	/** Add a stable run marker without duplicating it across provider filters. */
	private function authorized_test_subject( $subject ) {
		$subject = (string) $subject;
		$prefix  = '[SiteAssure Test ' . $this->cloud_form_test_context['run_id'] . '] ';
		return 0 === strpos( $subject, $prefix ) ? $subject : $prefix . $subject;
	}

	/**
	 * Remove copied recipients and add the run header. Controlled tests must never
	 * contact the form's normal To, Cc, or Bcc recipients.
	 *
	 * @param string|array $headers Mail headers.
	 * @return string|array
	 */
	private function sanitize_authorized_test_headers( $headers ) {
		$run_header = 'X-WP-SiteAssure-Test-Run: ' . $this->cloud_form_test_context['run_id'];

		if ( is_string( $headers ) ) {
			$lines = preg_split( '/\r\n|\r|\n/', $headers );
			$clean = array();
			foreach ( is_array( $lines ) ? $lines : array() as $line ) {
				$line = trim( (string) $line );
				if ( '' === $line || preg_match( '/^(?:cc|bcc|x-wp-siteassure-test-run)\s*:/i', $line ) ) {
					continue;
				}
				$clean[] = $line;
			}
			$clean[] = $run_header;
			return implode( "\n", $clean );
		}

		$clean = array();
		foreach ( is_array( $headers ) ? $headers : array() as $key => $value ) {
			if ( is_string( $key ) && preg_match( '/^(?:cc|bcc|x-wp-siteassure-test-run)$/i', trim( $key ) ) ) {
				continue;
			}
			if ( is_string( $value ) && preg_match( '/^(?:cc|bcc|x-wp-siteassure-test-run)\s*:/i', trim( $value ) ) ) {
				continue;
			}
			$clean[ $key ] = $value;
		}
		$clean[] = $run_header;
		return $clean;
	}

	/**
	 * Capture the final WordPress mail handoff without retaining any address,
	 * subject, body, header value, or message identifier.
	 *
	 * @param array $mail_data WordPress mail event data.
	 * @return void
	 */
	private function capture_authorized_mail_diagnostics( $mail_data = array() ) {
		if ( ! $this->is_cloud_form_test_running() ) {
			return;
		}

		global $phpmailer;
		$mail_data = is_array( $mail_data ) ? $mail_data : array();
		$to_addresses       = array();
		$cc_addresses       = array();
		$bcc_addresses      = array();
		$reply_to_addresses = array();
		$from_address       = '';
		$envelope_sender    = '';
		$mail_transport     = '';
		$message_id         = '';

		// SMTP replacements can emit a success event without updating the global
		// PHPMailer object. Ignore a previous message's object when subjects differ.
		$mailer_matches_event = ! isset( $mail_data['subject'] ) || ( is_object( $phpmailer ) && isset( $phpmailer->Subject ) && (string) $phpmailer->Subject === (string) $mail_data['subject'] );
		if ( is_object( $phpmailer ) && $mailer_matches_event ) {
			try {
				$to_addresses       = method_exists( $phpmailer, 'getToAddresses' ) ? $this->normalize_mail_diagnostic_addresses( $phpmailer->getToAddresses() ) : array();
				$cc_addresses       = method_exists( $phpmailer, 'getCcAddresses' ) ? $this->normalize_mail_diagnostic_addresses( $phpmailer->getCcAddresses() ) : array();
				$bcc_addresses      = method_exists( $phpmailer, 'getBccAddresses' ) ? $this->normalize_mail_diagnostic_addresses( $phpmailer->getBccAddresses() ) : array();
				$reply_to_addresses = method_exists( $phpmailer, 'getReplyToAddresses' ) ? $this->normalize_mail_diagnostic_addresses( $phpmailer->getReplyToAddresses() ) : array();
				$from_address       = isset( $phpmailer->From ) ? $this->first_mail_diagnostic_address( $phpmailer->From ) : '';
				$envelope_sender    = isset( $phpmailer->Sender ) ? $this->first_mail_diagnostic_address( $phpmailer->Sender ) : '';
				$mail_transport     = isset( $phpmailer->Mailer ) ? sanitize_key( (string) $phpmailer->Mailer ) : '';
				$message_id         = method_exists( $phpmailer, 'getLastMessageID' ) ? (string) $phpmailer->getLastMessageID() : '';
			} catch ( Throwable $exception ) {
				// Event data below remains a safe fallback for custom mailer objects.
			}
		}

		$mail_data = is_array( $mail_data ) ? $mail_data : array();
		if ( ! $to_addresses && isset( $mail_data['to'] ) ) {
			$to_addresses = $this->normalize_mail_diagnostic_addresses( $mail_data['to'] );
		}
		$headers = isset( $mail_data['headers'] ) ? $mail_data['headers'] : array();
		if ( ! $cc_addresses ) {
			$cc_addresses = $this->mail_diagnostic_header_addresses( $headers, 'cc' );
		}
		if ( ! $bcc_addresses ) {
			$bcc_addresses = $this->mail_diagnostic_header_addresses( $headers, 'bcc' );
		}
		if ( ! $reply_to_addresses ) {
			$reply_to_addresses = $this->mail_diagnostic_header_addresses( $headers, 'reply-to' );
		}
		if ( ! $from_address ) {
			$from_addresses = $this->mail_diagnostic_header_addresses( $headers, 'from' );
			$from_address   = $from_addresses ? reset( $from_addresses ) : '';
		}

		$expected_recipient = strtolower( sanitize_email( $this->cloud_form_test_context['inbox_address'] ) );
		$recipient_matches  = 1 === count( $to_addresses )
			&& $expected_recipient
			&& hash_equals( $expected_recipient, strtolower( reset( $to_addresses ) ) )
			&& 0 === count( $cc_addresses )
			&& 0 === count( $bcc_addresses );

		++$this->cloud_form_test_context['mail_diagnostic_observations'];
		if ( ! $recipient_matches ) {
			++$this->cloud_form_test_context['mail_recipient_mismatch_count'];
		}
		$this->cloud_form_test_context['recipient_rerouted'] = $this->cloud_form_test_context['mail_diagnostic_observations'] > 0
			&& 0 === $this->cloud_form_test_context['mail_recipient_mismatch_count'];
		$this->cloud_form_test_context['final_recipient_count'] = count( $to_addresses );
		$this->cloud_form_test_context['final_cc_count']        = count( $cc_addresses );
		$this->cloud_form_test_context['final_bcc_count']       = count( $bcc_addresses );
		$this->cloud_form_test_context['final_recipient_domain'] = $this->merge_mail_diagnostic_value(
			$this->cloud_form_test_context['final_recipient_domain'],
			$this->summarize_mail_diagnostic_domains( $to_addresses )
		);
		$this->cloud_form_test_context['final_sender_domain'] = $this->merge_mail_diagnostic_value(
			$this->cloud_form_test_context['final_sender_domain'],
			$this->mail_diagnostic_domain( $from_address )
		);
		$this->cloud_form_test_context['final_envelope_sender_domain'] = $this->merge_mail_diagnostic_value(
			$this->cloud_form_test_context['final_envelope_sender_domain'],
			$this->mail_diagnostic_domain( $envelope_sender )
		);
		$this->cloud_form_test_context['final_reply_to_domain'] = $this->merge_mail_diagnostic_value(
			$this->cloud_form_test_context['final_reply_to_domain'],
			$this->summarize_mail_diagnostic_domains( $reply_to_addresses )
		);
		$this->cloud_form_test_context['mail_transport'] = $this->merge_mail_diagnostic_value(
			$this->cloud_form_test_context['mail_transport'],
			$mail_transport
		);
		if ( '' !== trim( $message_id ) ) {
			$this->cloud_form_test_context['message_id_present'] = true;
			$this->cloud_form_test_context['message_id_domain']  = $this->merge_mail_diagnostic_value(
				$this->cloud_form_test_context['message_id_domain'],
				$this->mail_diagnostic_domain( $message_id )
			);
		}
	}

	/** Normalize mailer recipients for in-memory comparison only. */
	private function normalize_mail_diagnostic_addresses( $recipients ) {
		$addresses = array();
		foreach ( is_array( $recipients ) ? $recipients : array( $recipients ) as $recipient ) {
			if ( is_array( $recipient ) ) {
				if ( isset( $recipient[0] ) && is_scalar( $recipient[0] ) && is_email( sanitize_email( (string) $recipient[0] ) ) ) {
					$addresses[] = strtolower( sanitize_email( (string) $recipient[0] ) );
					continue;
				}
				$addresses = array_merge( $addresses, $this->normalize_mail_diagnostic_addresses( array_values( $recipient ) ) );
				continue;
			}
			if ( ! is_scalar( $recipient ) ) {
				continue;
			}
			$value = trim( (string) $recipient );
			if ( preg_match_all( '/<\s*([^<>]+@[^<>]+)\s*>/', $value, $matches ) && ! empty( $matches[1] ) ) {
				$addresses = array_merge( $addresses, $this->normalize_mail_diagnostic_addresses( $matches[1] ) );
				continue;
			}
			foreach ( preg_split( '/\s*,\s*/', $value ) as $candidate ) {
				$email = sanitize_email( trim( (string) $candidate ) );
				if ( $email && is_email( $email ) ) {
					$addresses[] = strtolower( $email );
				}
			}
		}
		return array_values( array_unique( $addresses ) );
	}

	/** Return the first valid address from a mailer value. */
	private function first_mail_diagnostic_address( $value ) {
		$addresses = $this->normalize_mail_diagnostic_addresses( $value );
		return $addresses ? reset( $addresses ) : '';
	}

	/** Read one address-bearing header without retaining its original value. */
	private function mail_diagnostic_header_addresses( $headers, $header_name ) {
		$values      = array();
		$header_name = strtolower( (string) $header_name );
		$lines       = is_string( $headers ) ? preg_split( '/\r\n|\r|\n/', $headers ) : (array) $headers;
		foreach ( $lines as $key => $line ) {
			if ( is_string( $key ) && $header_name === strtolower( trim( $key ) ) ) {
				$values[] = $line;
				continue;
			}
			if ( ! is_scalar( $line ) || ! preg_match( '/^\s*' . preg_quote( $header_name, '/' ) . '\s*:\s*(.+)$/i', (string) $line, $matches ) ) {
				continue;
			}
			$values[] = $matches[1];
		}
		return $this->normalize_mail_diagnostic_addresses( $values );
	}

	/** Return a domain only; the local part is never persisted. */
	private function mail_diagnostic_domain( $address ) {
		$address = trim( (string) $address, " <>\t\n\r\0\x0B" );
		$at      = strrpos( $address, '@' );
		if ( false === $at ) {
			return '';
		}
		$domain = strtolower( substr( $address, $at + 1 ) );
		$domain = preg_replace( '/[^a-z0-9.-]/', '', $domain );
		return substr( (string) $domain, 0, 253 );
	}

	/** Summarize one or more addresses as a single domain or "multiple". */
	private function summarize_mail_diagnostic_domains( $addresses ) {
		$domains = array();
		foreach ( (array) $addresses as $address ) {
			$domain = $this->mail_diagnostic_domain( $address );
			if ( $domain ) {
				$domains[] = $domain;
			}
		}
		$domains = array_values( array_unique( $domains ) );
		return count( $domains ) > 1 ? 'multiple' : ( $domains ? reset( $domains ) : '' );
	}

	/** Preserve a stable privacy-safe value across multiple notification calls. */
	private function merge_mail_diagnostic_value( $current, $observed ) {
		$current  = sanitize_text_field( (string) $current );
		$observed = sanitize_text_field( (string) $observed );
		if ( ! $observed || $current === $observed ) {
			return $current;
		}
		return $current ? 'multiple' : $observed;
	}

	/**
	 * Simulate a WordPress mail handoff failure only for the signed Ops diagnostic.
	 *
	 * @param null|bool $return Short-circuit value.
	 * @param array     $atts wp_mail arguments.
	 * @return null|bool
	 */
	public function simulate_authorized_cloud_test_mail_failure( $return, $atts ) {
		if ( null !== $return || ! $this->is_cloud_form_test_running() || 'mail_failure' !== $this->cloud_form_test_context['scenario'] || ! is_array( $atts ) ) {
			return $return;
		}
		++$this->cloud_form_test_context['mail_failures'];
		$this->cloud_form_test_context['last_mail_error'] = __( 'SiteAssure intentionally simulated a WordPress mail handoff failure for an internal diagnostic.', 'site-assurance' );
		return false;
	}

	/**
	 * Whether Contact Form 7 is active and available.
	 *
	 * @return bool
	 */
	public function supports_cf7() {
		return class_exists( 'WPCF7_ContactForm' ) || post_type_exists( 'wpcf7_contact_form' );
	}

	/**
	 * Return registered form adapters.
	 *
	 * @param bool $available_only Return only adapters whose provider is active.
	 * @return SiteAssure_Form_Adapter_Interface[]
	 */
	public function get_adapters( $available_only = false ) {
		if ( ! $available_only ) {
			return $this->adapters;
		}

		return array_filter(
			$this->adapters,
			function ( $adapter ) {
				return $adapter->is_available();
			}
		);
	}

	/**
	 * Return one registered adapter.
	 *
	 * @param string $provider Provider identifier.
	 * @return SiteAssure_Form_Adapter_Interface|null
	 */
	public function get_adapter( $provider ) {
		$provider = sanitize_key( $provider );
		return isset( $this->adapters[ $provider ] ) ? $this->adapters[ $provider ] : null;
	}

	/**
	 * Return sitewide browser-challenge integration status.
	 *
	 * @return array
	 */
	public function get_challenge_summary( $forms = null ) {
		if ( null === $forms ) {
			$forms = $this->get_forms();
		}
		return $this->challenge_protection->get_summary( $forms );
	}

	/**
	 * Return the primary challenge integration surfaced in the Forms UI.
	 *
	 * @return array|null
	 */
	public function get_detected_challenge_integration( $forms = null ) {
		if ( null === $forms ) $forms = $this->get_forms();
		$summary = $this->get_challenge_summary( $forms );
		$primary = isset( $summary['primary'] ) && is_array( $summary['primary'] ) ? $summary['primary'] : null;
		$affected = array_filter( (array) $forms, static function ( $form ) { return ! empty( $form['tracked'] ) && ( in_array( $form['challenge']['status'] ?? '', array( 'warning', 'critical' ), true ) || in_array( $form['runtime']['challenge_frontend_status'] ?? '', array( 'warning', 'critical' ), true ) ); } );
		if ( $primary && ! $affected ) $primary['tone'] = 'info';
		return $primary;
	}

	/**
	 * Evaluate challenge protection configured for one form.
	 *
	 * @param string     $provider Provider ID.
	 * @param int|string $form_id Form ID.
	 * @param mixed      $source Provider form configuration.
	 * @return array
	 */
	public function get_form_challenge_status( $provider, $form_id, $source = array() ) {
		return $this->challenge_protection->get_form_status( $provider, $form_id, $source );
	}

	/**
	 * Inspect a public form response for configured challenge markers.
	 *
	 * @param array  $form Normalized form.
	 * @param string $body Public response body.
	 * @return array
	 */
	public function inspect_form_challenge_frontend( $form, $body ) {
		return $this->challenge_protection->inspect_frontend( $form, $body );
	}

	/**
	 * Return anti-spam integrations relevant to the supported form providers.
	 *
	 * The registry retains inactive integrations for internal compatibility checks,
	 * while the administration interface displays only the active integration found
	 * on the current site.
	 *
	 * @return array
	 */
	public function get_antispam_integrations() {
		$akismet_plugin_active  = $this->is_akismet_active();
		$gravity_akismet_active = $this->is_gravity_forms_akismet_active();
		$akismet_active         = $akismet_plugin_active || $gravity_akismet_active;
		$akismet_configured     = $akismet_plugin_active && '' !== $this->get_akismet_api_key();
		$wp_armour_active       = $this->is_wp_armour_active();
		$wp_armour_helper       = $wp_armour_active && function_exists( 'wpa_get_honeypot_field_name' );
		$maspik_active          = $this->is_maspik_active();
		$cleantalk_active       = $this->is_cleantalk_active();

		if ( ! $akismet_active ) {
			$akismet_status  = __( 'Not active', 'site-assurance' );
			$akismet_tone    = 'neutral';
			$akismet_message = __( 'Neither the Akismet plugin nor the Gravity Forms Akismet Add-On was detected.', 'site-assurance' );
		} elseif ( $akismet_configured ) {
			$akismet_status  = __( 'API key detected', 'site-assurance' );
			$akismet_tone    = 'pass';
			$akismet_message = __( 'An Akismet plugin API key is available. Contact Form 7 still requires Akismet field mappings, WPForms requires Akismet to be enabled for each protected form, and Gravity Forms requires its Akismet integration. SiteAssure never disables protection for real visitors.', 'site-assurance' );
		} elseif ( $gravity_akismet_active ) {
			$akismet_status  = __( 'Gravity Forms add-on detected', 'site-assurance' );
			$akismet_tone    = 'info';
			$akismet_message = __( 'The Gravity Forms Akismet Add-On is active. Current add-on versions can use their own API key, so SiteAssure does not infer setup from the standalone Akismet plugin. Review Forms → Settings → Akismet and each form’s Akismet settings to confirm protection.', 'site-assurance' );
		} else {
			$akismet_status  = __( 'Needs setup', 'site-assurance' );
			$akismet_tone    = 'warning';
			$akismet_message = __( 'The Akismet plugin is active, but an API key was not detected. Contact Form 7 and WPForms integrations that rely on Akismet may not provide protection until setup is completed.', 'site-assurance' );
		}

		return array(
			array(
				'id'         => 'maspik',
				'name'       => 'Maspik',
				'active'     => $maspik_active,
				'configured' => $maspik_active,
				'status'     => $maspik_active ? __( 'Compatible', 'site-assurance' ) : __( 'Not active', 'site-assurance' ),
				'tone'       => $maspik_active ? 'pass' : 'neutral',
				'providers'  => __( 'Contact Form 7 request-scoped compatibility', 'site-assurance' ),
				'message'    => $maspik_active
					? __( 'SiteAssure requests Maspik’s authorized Contact Form 7 exemption only while a local validation or notification handoff check is running.', 'site-assurance' )
					: __( 'Maspik is not active.', 'site-assurance' ),
			),
			array(
				'id'         => 'akismet',
				'name'       => 'Akismet',
				'active'     => $akismet_active,
				'configured' => $akismet_configured,
				'status'     => $akismet_status,
				'tone'       => $akismet_tone,
				'providers'  => __( 'Contact Form 7 and Gravity Forms when enabled by the form provider or its add-on', 'site-assurance' ),
				'message'    => $akismet_message,
			),
			array(
				'id'         => 'wp-armour',
				'name'       => 'WP Armour',
				'active'     => $wp_armour_active,
				'configured' => $wp_armour_active,
				'status'     => ! $wp_armour_active ? __( 'Not active', 'site-assurance' ) : ( $wp_armour_helper ? __( 'Compatible', 'site-assurance' ) : __( 'Limited compatibility', 'site-assurance' ) ),
				'tone'       => ! $wp_armour_active ? 'neutral' : ( $wp_armour_helper ? 'pass' : 'warning' ),
				'providers'  => __( 'Contact Form 7, WPForms, and Gravity Forms', 'site-assurance' ),
				'message'    => ! $wp_armour_active
					? __( 'WP Armour is not active.', 'site-assurance' )
					: ( $wp_armour_helper
						? __( 'SiteAssure supplies WP Armour’s browser-added honeypot field during Gravity Forms local validation. Contact Form 7 uses its supported request-scoped spam-check exemption, while WPForms notification handoff does not invoke the form anti-spam pipeline.', 'site-assurance' )
						: __( 'WP Armour is active, but its compatibility helper is unavailable. Real submissions remain protected; Gravity Forms local validation may be reported as limited if WP Armour blocks the authorized check.', 'site-assurance' ) ),
			),
			array(
				'id'         => 'cleantalk',
				'name'       => 'CleanTalk',
				'active'     => $cleantalk_active,
				'configured' => $cleantalk_active,
				'status'     => $cleantalk_active ? __( 'Detected; observation only', 'site-assurance' ) : __( 'Not active', 'site-assurance' ),
				'tone'       => $cleantalk_active ? 'info' : 'neutral',
				'providers'  => __( 'Provider-specific compatibility is not assumed', 'site-assurance' ),
				'message'    => $cleantalk_active
					? __( 'CleanTalk is active. SiteAssure records its presence, but does not disable CleanTalk or manufacture an approval token. A cloud transaction can be classified as limited if CleanTalk blocks the signed test.', 'site-assurance' )
					: __( 'CleanTalk is not active.', 'site-assurance' ),
			),
		);
	}

	/**
	 * Return the one active anti-spam integration that should be surfaced in the UI.
	 *
	 * A healthy compatible integration is preferred when more than one plugin is
	 * active. Warning and informational states remain available when they are the
	 * only detected integration.
	 *
	 * @return array|null
	 */
	public function get_detected_antispam_integration() {
		$active = array_values(
			array_filter(
				$this->get_antispam_integrations(),
				function ( $integration ) {
					return ! empty( $integration['active'] );
				}
			)
		);

		if ( ! $active ) {
			return null;
		}

		$priority = array(
			'pass'     => 0,
			'warning'  => 1,
			'critical' => 1,
			'info'     => 2,
			'neutral'  => 3,
		);
		usort(
			$active,
			function ( $left, $right ) use ( $priority ) {
				$left_tone  = isset( $priority[ $left['tone'] ] ) ? $priority[ $left['tone'] ] : 4;
				$right_tone = isset( $priority[ $right['tone'] ] ) ? $priority[ $right['tone'] ] : 4;
				return $left_tone <=> $right_tone;
			}
		);

		return $active[0];
	}

	/**
	 * Summarize detected anti-spam integrations.
	 *
	 * @return array
	 */
	public function get_antispam_summary() {
		$integrations = $this->get_antispam_integrations();
		$summary = array(
			'active'            => 0,
			'configured'        => 0,
			'form_integrations' => 0,
			'warnings'          => 0,
			'primary'           => $this->get_detected_antispam_integration(),
		);
		foreach ( $integrations as $integration ) {
			if ( empty( $integration['active'] ) ) {
				continue;
			}
			++$summary['active'];
			++$summary['form_integrations'];
			if ( ! empty( $integration['configured'] ) ) {
				++$summary['configured'];
			}
			if ( in_array( $integration['tone'], array( 'warning', 'critical' ), true ) ) {
				++$summary['warnings'];
			}
		}
		return $summary;
	}

	/**
	 * Describe the anti-spam layers that apply to one cloud transaction profile.
	 *
	 * This is capability metadata, not an instruction to weaken protection for
	 * normal visitors. The cloud runner uses the browser_honeypot entry only to
	 * reproduce fields that a protection plugin normally adds in the browser.
	 *
	 * @param string     $provider Cloud form-provider identifier.
	 * @param int|string $form_id Form identifier.
	 * @param mixed      $source  Provider configuration used for challenge detection.
	 * @return array
	 */
	public function get_transaction_antispam_profile( $provider, $form_id, $source = array() ) {
		$provider = sanitize_key( $provider );
		$native_provider = array(
			'contact_form_7' => 'cf7',
			'wpforms'       => 'wpforms',
			'gravity_forms'  => 'gravityforms',
			'formidable_forms' => 'formidable',
			'elementor_forms'  => 'elementor',
			'divi_forms'       => 'divi',
			'ninja_forms'      => 'ninjaforms',
		);
		$native_provider = isset( $native_provider[ $provider ] ) ? $native_provider[ $provider ] : $provider;
		$normalized_form_id = in_array( $native_provider, array( 'elementor', 'divi' ), true ) ? sanitize_text_field( (string) $form_id ) : absint( $form_id );
		$integrations = array();
		$add_integration = static function ( $id, $name, $mode, $support_level, $request_hook = null, $browser_field = null ) use ( &$integrations ) {
			$integrations[] = array(
				'id'             => sanitize_key( $id ),
				'name'           => sanitize_text_field( $name ),
				'detected'       => true,
				'mode'           => sanitize_key( $mode ),
				'support_level'  => sanitize_key( $support_level ),
				'request_hook'   => $request_hook ? sanitize_text_field( $request_hook ) : null,
				'browser_field'  => $browser_field ? sanitize_text_field( $browser_field ) : null,
			);
		};

		if ( 'divi_forms' === $provider ) {
			$settings       = isset( $source['captcha'] ) && is_array( $source['captcha'] ) ? $source['captcha'] : array();
			$spam_enabled   = 'on' === ( isset( $settings['enabled'] ) ? $settings['enabled'] : ( isset( $settings['spam'] ) ? $settings['spam'] : 'off' ) );
			$basic_enabled  = 'on' === ( isset( $settings['useBasicCaptcha'] ) ? $settings['useBasicCaptcha'] : ( isset( $settings['captcha'] ) ? $settings['captcha'] : 'on' ) );
			$request_hook   = array_key_exists( 'enabled', $settings ) ? 'divi_module_library_register_module_attrs' : 'et_pb_module_shortcode_attributes';
			if ( $spam_enabled ) {
				$spam_provider = sanitize_key( isset( $settings['provider'] ) ? $settings['provider'] : 'recaptcha' );
				$labels        = array( 'recaptcha' => 'Google reCAPTCHA', 'turnstile' => 'Cloudflare Turnstile', 'hcaptcha' => 'hCaptcha' );
				$label         = isset( $labels[ $spam_provider ] ) ? $labels[ $spam_provider ] : __( 'Divi spam protection', 'site-assurance' );
				$add_integration( 'divi_' . ( $spam_provider ? $spam_provider : 'spam_service' ), $label, 'request_scoped', 'full', $request_hook );
			} elseif ( $basic_enabled ) {
				$add_integration( 'divi_basic_captcha', __( 'Divi basic CAPTCHA', 'site-assurance' ), 'request_scoped', 'full', $request_hook );
			}
		}

		$akismet_plugin_active  = $this->is_akismet_active();
		$gravity_akismet_active = $this->is_gravity_forms_akismet_active();
		$akismet_configured     = $akismet_plugin_active && '' !== $this->get_akismet_api_key();
		if ( $akismet_plugin_active || $gravity_akismet_active ) {
			$mode          = 'observation_only';
			$support_level = 'limited';
			$request_hook  = null;
			if ( 'contact_form_7' === $provider && $akismet_configured ) {
				$mode          = 'request_scoped';
				$support_level = 'full';
				$request_hook  = 'wpcf7_skip_spam_check';
			} elseif ( 'gravity_forms' === $provider && ( $gravity_akismet_active || $akismet_configured ) ) {
				$mode          = 'request_scoped';
				$support_level = 'full';
				$request_hook  = 'gform_akismet_enabled_' . absint( $normalized_form_id );
			}
			$add_integration( 'akismet', 'Akismet', $mode, $support_level, $request_hook );
		}

		if ( $this->is_wp_armour_active() ) {
			$browser_field = null;
			if ( function_exists( 'wpa_get_honeypot_field_name' ) ) {
				$field_name = sanitize_text_field( (string) wpa_get_honeypot_field_name() );
				if ( '' !== $field_name && preg_match( '/^[A-Za-z0-9_-]{1,190}$/', $field_name ) ) {
					$browser_field = $field_name;
				}
			}
			$add_integration(
				'wp_armour',
				'WP Armour',
				$browser_field ? 'browser_honeypot' : 'observation_only',
				$browser_field ? 'partial' : 'limited',
				null,
				$browser_field
			);
		}

		$maspik_extended_hooks = defined( 'MASPIK_VERSION' ) && version_compare( MASPIK_VERSION, '3.1.2', '>=' );
		if ( $this->is_maspik_active() && ( in_array( $provider, array( 'contact_form_7', 'elementor_forms' ), true ) || ( $maspik_extended_hooks && in_array( $provider, array( 'gravity_forms', 'wpforms', 'formidable_forms', 'divi_forms' ), true ) ) ) ) {
			$maspik_hook = array(
				'contact_form_7' => 'maspik_disable_cf7_spam_check',
				'elementor_forms' => 'maspik_disable_elementor_spam_check',
				'gravity_forms' => 'maspik_disable_gravityforms_spam_check',
				'wpforms' => 'maspik_disable_wpforms_spam_check',
				'formidable_forms' => 'maspik/skip_check',
				'divi_forms' => 'maspik/skip_check',
			);
			$add_integration(
				'maspik',
				'Maspik',
				'request_scoped',
				'full',
				$maspik_hook[ $provider ]
			);
		}

		if ( $this->is_cleantalk_active() ) {
			$add_integration( 'cleantalk', 'CleanTalk', 'observation_only', 'limited' );
		}

		// BestWebSoft exposes verification APIs for custom integrations, but no
		// generic request-scoped bypass. Keep it in observation mode so a real
		// challenge is never replaced with a fabricated token.
		if ( is_object( $this->challenge_protection ) && method_exists( $this->challenge_protection, 'get_form_status' ) ) {
			$challenge = $this->challenge_protection->get_form_status( $native_provider, $normalized_form_id, $source );
			foreach ( ( isset( $challenge['integrations'] ) && is_array( $challenge['integrations'] ) ? $challenge['integrations'] : array() ) as $protection ) {
				$challenge_provider = strtolower( isset( $protection['provider'] ) ? (string) $protection['provider'] : '' );
				if ( false !== strpos( $challenge_provider, 'bestwebsoft' ) ) {
					$add_integration( 'bestwebsoft_recaptcha', 'reCaptcha by BestWebSoft', 'challenge_observation', 'limited' );
					break;
				}
			}
		}

		$names = array_values( array_unique( array_map( static function ( $integration ) { return $integration['name']; }, $integrations ) ) );
		return array(
			'integrations' => $integrations,
			'summary'     => $names
				? sprintf( /* translators: %s: comma-separated anti-spam provider names. */ __( 'Detected anti-spam layers: %s. Request-scoped exemptions are applied only when a provider-specific hook is available; challenge providers remain observation-only.', 'site-assurance' ), implode( ', ', $names ) )
				: __( 'No supported third-party anti-spam layer was detected for this transaction profile.', 'site-assurance' ),
		);
	}

	/**
	 * Add request data normally inserted by WP Armour's frontend JavaScript.
	 *
	 * Gravity Forms' documented validation API runs server-side and therefore
	 * does not execute the browser script that inserts the honeypot field. Adding
	 * the site-specific field keeps the authorized check representative without
	 * disabling WP Armour for real visitors.
	 *
	 * @param array $inputs Gravity Forms validation inputs.
	 * @return array
	 */
	public function prepare_gravity_forms_antispam_inputs( $inputs ) {
		$inputs = is_array( $inputs ) ? $inputs : array();
		if ( ! $this->is_wp_armour_active() ) {
			return $inputs;
		}

		$inputs['wpa_initiator'] = '';
		if ( function_exists( 'wpa_get_honeypot_field_name' ) ) {
			$field_name = (string) wpa_get_honeypot_field_name();
			if ( '' !== $field_name && preg_match( '/^[A-Za-z0-9_-]+$/', $field_name ) ) {
				$inputs[ $field_name ] = '';
			}
		}
		return $inputs;
	}

	/**
	 * Describe an anti-spam classification using the active compatible layers.
	 *
	 * @param string $provider Form-provider identifier.
	 * @return string
	 */
	public function get_antispam_classification_message( $provider ) {
		$provider = sanitize_key( $provider );
		$names = array();
		$akismet_relevant = ( in_array( $provider, array( 'cf7', 'wpforms' ), true ) && $this->is_akismet_active() && '' !== $this->get_akismet_api_key() )
			|| ( 'gravityforms' === $provider && ( $this->is_gravity_forms_akismet_active() || ( $this->is_akismet_active() && '' !== $this->get_akismet_api_key() ) ) );
		if ( $akismet_relevant ) {
			$names[] = 'Akismet';
		}
		if ( $this->is_wp_armour_active() && in_array( $provider, array( 'cf7', 'wpforms', 'gravityforms' ), true ) ) {
			$names[] = 'WP Armour';
		}
		if ( $this->is_maspik_active() && 'cf7' === $provider ) {
			$names[] = 'Maspik';
		}
		if ( $this->is_cleantalk_active() ) {
			$names[] = 'CleanTalk';
		}
		$names = array_values( array_unique( $names ) );
		if ( ! $names ) {
			return __( 'The form provider or another anti-spam layer classified the authorized local validation as spam. Real visitor protection remains active.', 'site-assurance' );
		}

		return sprintf(
			/* translators: %s: comma-separated anti-spam plugin names. */
			__( 'The authorized local validation was classified as spam by the form provider or an active protection layer (%s). Real visitor protection remains active.', 'site-assurance' ),
			implode( ', ', $names )
		);
	}

	/**
	 * Whether at least one local assurance adapter is available.
	 *
	 * @return bool
	 */
	public function supports_any_form_provider() {
		return (bool) $this->get_adapters( true );
	}

	/**
	 * Build a provider-qualified form key.
	 *
	 * @param string     $provider Provider identifier.
	 * @param int|string $form_id Provider form ID.
	 * @return string
	 */
	public function form_key( $provider, $form_id ) {
		$provider = sanitize_key( $provider );
		$form_id  = sanitize_text_field( (string) $form_id );
		return $provider && '' !== $form_id ? $provider . ':' . $form_id : '';
	}

	/**
	 * Parse a provider-qualified form key.
	 *
	 * @param string|int $form_key Form key or legacy numeric CF7 ID.
	 * @return array
	 */
	public function parse_form_key( $form_key ) {
		$form_key = (string) $form_key;
		if ( false === strpos( $form_key, ':' ) ) {
			return array( 'provider' => 'cf7', 'id' => absint( $form_key ), 'key' => $this->form_key( 'cf7', absint( $form_key ) ) );
		}

		list( $provider, $id ) = array_pad( explode( ':', $form_key, 2 ), 2, '' );
		$provider = sanitize_key( $provider );
		$id       = sanitize_text_field( $id );
		return array( 'provider' => $provider, 'id' => $id, 'key' => $this->form_key( $provider, $id ) );
	}

	/**
	 * Return all normalized forms from available adapters.
	 *
	 * @param string $provider Optional provider filter.
	 * @return array
	 */
	public function get_forms( $provider = '' ) {
		$provider = sanitize_key( $provider );
		$forms    = array();
		$adapters = $provider ? array_filter( array( $this->get_adapter( $provider ) ) ) : $this->get_adapters( true );

		foreach ( $adapters as $adapter ) {
			if ( ! $adapter || ! $adapter->is_available() ) {
				continue;
			}
			foreach ( $this->get_provider_monitoring_inventory( $adapter ) as $form ) {
				$forms[] = $form;
			}
		}

		return $forms;
	}

	/**
	 * Return normalized provider groups for the Forms screen.
	 *
	 * @return array
	 */
	public function get_provider_groups() {
		$groups = array();
		foreach ( $this->get_adapters() as $adapter ) {
			$available = $adapter->is_available();
			$forms     = $available ? $this->get_provider_monitoring_inventory( $adapter ) : array();
			$groups[]  = array(
				'id'           => $adapter->get_id(),
				'name'         => $adapter->get_name(),
				'plugin'       => $adapter->get_plugin_file(),
				'available'    => $available,
				'capabilities' => $adapter->get_capabilities(),
				'forms'        => $forms,
				'summary'      => $this->summarize_forms( $forms ),
			);
		}
		return $groups;
	}

	/** Keep selected forms in inventory until monitoring is explicitly removed. */
	private function get_provider_monitoring_inventory( $adapter ) {
		$forms = (array) $adapter->get_forms();
		$provider = $adapter->get_id();
		$seen = array();
		$baseline = (array) get_option( 'siteassure_form_baseline', array() );
		$locations = (array) get_option( 'siteassure_form_monitor_locations', array() );
		$settings = SiteAssure_Utils::get_settings();
		$changed = false;
		foreach ( $forms as &$form ) {
			$key = $form['key'];
			$seen[ $key ] = true;
			$url = ! empty( $settings['form_monitor_urls'][ $key ] ) ? SiteAssure_Utils::sanitize_form_monitor_url( $settings['form_monitor_urls'][ $key ] ) : '';
			foreach ( (array) $form['placements'] as $placement ) {
				if ( ! $url && empty( $placement['is_template'] ) && ! empty( $placement['url'] ) ) { $url = SiteAssure_Utils::sanitize_form_monitor_url( $placement['url'] ); }
			}
			if ( ! $url ) {
				foreach ( (array) $form['placements'] as $placement ) {
					if ( ! empty( $placement['is_template'] ) ) { $url = SiteAssure_Utils::sanitize_form_monitor_url( home_url( '/' ) ); break; }
				}
			}
			$previous = ! empty( $locations[ $key ] ) ? $locations[ $key ] : ( ! empty( $form['runtime']['presence_url'] ) ? $form['runtime']['presence_url'] : ( ! empty( $baseline[ $key ]['last_known_url'] ) ? $baseline[ $key ]['last_known_url'] : '' ) );
			$form['last_known_url'] = $url ? $url : SiteAssure_Utils::sanitize_form_monitor_url( $previous );
			if ( ! empty( $form['tracked'] ) && $form['last_known_url'] && ( ! isset( $locations[ $key ] ) || $locations[ $key ] !== $form['last_known_url'] ) ) { $locations[ $key ] = $form['last_known_url']; $changed = true; }
			$status = isset( $form['status'] ) ? strtolower( $form['status'] ) : 'publish';
			$form['lifecycle_status'] = in_array( $status, array( 'trash', 'trashed', 'deleted' ), true ) ? 'deleted'
				: ( in_array( $status, array( 'draft', 'private', 'pending', 'inactive', 'unpublished' ), true ) ? 'unpublished'
				: ( ! $url && $form['last_known_url'] ? 'unlocated' : 'active' ) );
		}
		unset( $form );
		foreach ( $this->get_selected_form_keys() as $key ) {
			$parsed = $this->parse_form_key( $key );
			if ( $parsed['provider'] !== $provider || isset( $seen[ $key ] ) ) { continue; }
			$old = isset( $baseline[ $key ] ) && is_array( $baseline[ $key ] ) ? $baseline[ $key ] : array();
			$runtime = $this->get_form_runtime( $key );
			$url = ! empty( $locations[ $key ] ) ? $locations[ $key ] : ( ! empty( $runtime['presence_url'] ) ? $runtime['presence_url'] : ( isset( $old['last_known_url'] ) ? $old['last_known_url'] : '' ) );
			$forms[] = array(
				'key' => $key, 'provider' => $provider, 'provider_name' => $adapter->get_name(), 'id' => $parsed['id'],
				'title' => ! empty( $old['title'] ) ? $old['title'] : sprintf( /* translators: %s: form provider ID. */ __( 'Form #%s', 'site-assurance' ), $parsed['id'] ),
				'tracked' => true, 'status' => 'deleted', 'lifecycle_status' => 'deleted', 'last_known_url' => SiteAssure_Utils::sanitize_form_monitor_url( $url ),
				'placements' => array(), 'placement_count' => 0, 'placement_label' => __( 'Previously monitored form is missing', 'site-assurance' ),
				'health' => 'warning', 'operational_health' => 'warning', 'summary' => __( 'The selected form is no longer in the form provider inventory. Review its page and form, or explicitly remove it from monitoring.', 'site-assurance' ),
				'issues' => array( array( 'severity' => 'warning', 'title' => __( 'Monitored form is missing', 'site-assurance' ), 'message' => __( 'This selected form was deleted or is no longer available from its provider.', 'site-assurance' ) ) ),
				'runtime' => $runtime, 'inactivity' => $this->get_inactivity_status( $key, $runtime ), 'capabilities' => $adapter->get_capabilities(),
				'mail_enabled' => false, 'recipient' => '', 'edit_url' => admin_url( 'admin.php?page=site-assurance' ),
				'fingerprint' => isset( $old['fingerprint'] ) ? $old['fingerprint'] : '',
				'challenge' => array( 'protected' => false, 'status' => 'info', 'label' => __( 'Not checked', 'site-assurance' ), 'message' => '' ),
				'transaction_supported' => false, 'transaction_reason' => __( 'Submission testing is paused because the monitored form is missing. Review its page and form.', 'site-assurance' ),
			);
		}
		if ( $changed ) { update_option( 'siteassure_form_monitor_locations', $locations, false ); }
		return $forms;
	}

	/** Group each supported form once, putting verified frontend locations first. */
	public function get_form_discovery_groups( $groups = null ) {
		$buckets = array( 'located' => array(), 'unlocated' => array() );
		$seen = array();
		foreach ( null === $groups ? $this->get_provider_groups() : (array) $groups as $group ) {
			if ( empty( $group['available'] ) ) {
				continue;
			}
			$provider_forms = array( 'located' => array(), 'unlocated' => array() );
			foreach ( (array) $group['forms'] as $form ) {
				$key = (string) ( $form['key'] ?? '' );
				if ( ! $key || isset( $seen[ $key ] ) ) {
					continue;
				}
				$seen[ $key ] = true;
				$locations = array();
				foreach ( (array) ( $form['placements'] ?? array() ) as $placement ) {
					$url = ! empty( $placement['discovered_rendered'] ) && empty( $placement['is_template'] )
						? SiteAssure_Utils::sanitize_form_monitor_url( $placement['url'] ?? '' ) : '';
					if ( $url ) {
						$locations[ strtolower( untrailingslashit( $url ) ) ] = $placement;
					}
				}
				$form['discovered_placements'] = array_values( $locations );
				$provider_forms[ $locations ? 'located' : 'unlocated' ][] = $form;
			}
			foreach ( $provider_forms as $bucket => $forms ) {
				if ( $forms ) {
					$copy = $group;
					$copy['forms'] = $forms;
					$buckets[ $bucket ][] = $copy;
				}
			}
		}
		return $buckets;
	}

	/** Keep one explicitly chosen test page per tracked form; preserve omitted fields. */
	public function form_monitor_preferences( $tracked, $posted, $custom, $previous = array() ) {
		$preferences = array();
		foreach ( (array) $tracked as $key ) {
			$value = array_key_exists( $key, $custom ) && trim( (string) $custom[ $key ] ) !== ''
				? $custom[ $key ] : ( array_key_exists( $key, $posted ) ? $posted[ $key ] : ( $previous[ $key ] ?? '' ) );
			$url = SiteAssure_Utils::sanitize_form_monitor_url( $value );
			if ( $url ) {
				$preferences[ $key ] = $url;
			}
		}
		return $preferences;
	}

	/**
	 * Summarize normalized forms.
	 *
	 * @param array $forms Forms.
	 * @return array
	 */
	public function summarize_forms( $forms ) {
		$summary = array( 'total' => 0, 'tracked' => 0, 'untracked' => 0, 'healthy' => 0, 'warning' => 0, 'critical' => 0 );
		foreach ( (array) $forms as $form ) {
			++$summary['total'];
			if ( empty( $form['tracked'] ) ) {
				++$summary['untracked'];
				continue;
			}
			++$summary['tracked'];
			$key = 'pass' === ( $form['health'] ?? '' ) ? 'healthy' : sanitize_key( $form['health'] ?? '' );
			if ( isset( $summary[ $key ] ) ) {
				++$summary[ $key ];
			}
		}
		return $summary;
	}

	/**
	 * Return the provider-neutral baseline for all tracked forms.
	 *
	 * @return array
	 */
	public function get_form_baseline() {
		$baseline = array();
		foreach ( $this->get_forms() as $form ) {
			if ( empty( $form['tracked'] ) || empty( $form['key'] ) ) {
				continue;
			}
			$baseline[ $form['key'] ] = array(
				'key'         => sanitize_text_field( $form['key'] ),
				'provider'    => sanitize_key( $form['provider'] ),
				'id'          => sanitize_text_field( (string) $form['id'] ),
				'title'       => sanitize_text_field( $form['title'] ),
				'health'      => sanitize_key( $form['health'] ),
				'fingerprint' => sanitize_text_field( $form['fingerprint'] ),
				'last_known_url' => isset( $form['last_known_url'] ) ? $form['last_known_url'] : '',
			);
		}
		return $baseline;
	}

	/**
	 * Return selected provider-qualified form keys, including missing forms.
	 *
	 * @return array
	 */
	public function get_selected_form_keys() {
		$settings = SiteAssure_Utils::get_settings();
		$tracked  = isset( $settings['tracked_forms'] ) && is_array( $settings['tracked_forms'] ) ? $settings['tracked_forms'] : array();
		if ( ! $tracked && ! empty( $settings['tracked_cf7_forms'] ) ) {
			$tracked = array_map( function ( $id ) { return $this->form_key( 'cf7', absint( $id ) ); }, (array) $settings['tracked_cf7_forms'] );
		}
		return array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $tracked ) ) ) );
	}

	/**
	 * Resolve and persist tracking defaults independently for each provider.
	 *
	 * @param string $provider Provider identifier.
	 * @param array  $available_ids Available provider IDs.
	 * @return array Provider IDs selected for monitoring.
	 */
	public function resolve_tracked_provider_ids( $provider, $available_ids ) {
		$provider      = sanitize_key( $provider );
		$available_ids = array_values( array_unique( array_filter( array_map( 'strval', (array) $available_ids ), 'strlen' ) ) );
		$settings      = SiteAssure_Utils::get_settings();
		$tracked_keys  = $this->get_selected_form_keys();
		$initialized   = isset( $settings['form_tracking_initialized_providers'] ) && is_array( $settings['form_tracking_initialized_providers'] ) ? $settings['form_tracking_initialized_providers'] : array();
		$selected      = array();

		foreach ( $tracked_keys as $key ) {
			$parsed = $this->parse_form_key( $key );
			if ( $provider === $parsed['provider'] && '' !== (string) $parsed['id'] ) {
				$selected[] = (string) $parsed['id'];
			}
		}

		$changed = false;
		if ( empty( $initialized[ $provider ] ) ) {
			// Discovery should never silently opt every historical form into monitoring.
			// Preserve any explicit legacy selection, otherwise start with no forms.
			$selected                 = array_values( array_intersect( $selected, $available_ids ) );
			$initialized[ $provider ] = 1;
			$changed                  = true;
		}

		if ( $changed ) {
			$other_keys = array_values( array_filter( $tracked_keys, function ( $key ) use ( $provider ) { return $provider !== $this->parse_form_key( $key )['provider']; } ) );
			$new_keys   = array_map( function ( $id ) use ( $provider ) { return $this->form_key( $provider, $id ); }, $selected );
			$settings['tracked_forms']                       = array_values( array_unique( array_merge( $other_keys, $new_keys ) ) );
			$settings['form_tracking_initialized_providers'] = $initialized;
			$settings['form_tracking_initialized']           = 1;
			if ( 'cf7' === $provider ) {
				$settings['tracked_cf7_forms'] = array_values( array_map( 'absint', $selected ) );
			}
			update_option( 'siteassure_settings', $settings, false );
		}

		return $selected;
	}

	/**
	 * Move saved monitoring state from obsolete provider IDs to canonical IDs.
	 *
	 * Builder templates can leave identity-less snapshots in page content. Once
	 * an adapter proves that a snapshot belongs to a rendered stable form, keep
	 * the administrator's selection and privacy-minimized operational history
	 * under that stable identity.
	 *
	 * @param string $provider Provider identifier.
	 * @param array  $aliases Old provider IDs keyed to canonical provider IDs.
	 * @return bool Whether any stored state changed.
	 */
	public function migrate_form_identity_aliases( $provider, $aliases ) {
		$provider = sanitize_key( $provider );
		$keys     = array();
		foreach ( (array) $aliases as $old_id => $new_id ) {
			$old_key = $this->form_key( $provider, $old_id );
			$new_key = $this->form_key( $provider, $new_id );
			if ( $old_key && $new_key && $old_key !== $new_key ) {
				$keys[ $old_key ] = array( 'key' => $new_key, 'id' => sanitize_text_field( (string) $new_id ) );
			}
		}
		if ( ! $keys ) {
			return false;
		}

		$changed  = false;
		$settings = SiteAssure_Utils::get_settings();
		$tracked  = isset( $settings['tracked_forms'] ) && is_array( $settings['tracked_forms'] ) ? $settings['tracked_forms'] : array();
		$next_tracked = array();
		foreach ( $tracked as $key ) {
			$key = sanitize_text_field( $key );
			if ( isset( $keys[ $key ] ) ) {
				$key     = $keys[ $key ]['key'];
				$changed = true;
			}
			if ( $key ) {
				$next_tracked[] = $key;
			}
		}
		$settings['tracked_forms'] = array_values( array_unique( $next_tracked ) );

		$overrides = isset( $settings['form_inactivity_overrides'] ) && is_array( $settings['form_inactivity_overrides'] ) ? $settings['form_inactivity_overrides'] : array();
		foreach ( $keys as $old_key => $canonical ) {
			if ( ! array_key_exists( $old_key, $overrides ) ) {
				continue;
			}
			if ( ! array_key_exists( $canonical['key'], $overrides ) ) {
				$overrides[ $canonical['key'] ] = $overrides[ $old_key ];
			}
			unset( $overrides[ $old_key ] );
			$changed = true;
		}
		$settings['form_inactivity_overrides'] = $overrides;
		if ( $changed ) {
			update_option( 'siteassure_settings', $settings, false );
		}

		$runtime = get_option( 'siteassure_form_runtime', array() );
		$runtime = is_array( $runtime ) ? $runtime : array();
		$runtime_changed = false;
		foreach ( $keys as $old_key => $canonical ) {
			if ( ! isset( $runtime[ $old_key ] ) || ! is_array( $runtime[ $old_key ] ) ) {
				continue;
			}
			$old_runtime = $runtime[ $old_key ];
			// Presence results belong to the obsolete synthetic selector. The stable
			// form receives a fresh check instead of inheriting a false failure.
			$this->cancel_presence_retry( $old_key, $old_runtime );
			foreach ( array_keys( $old_runtime ) as $field ) {
				if ( 0 === strpos( $field, 'presence_' ) ) { unset( $old_runtime[ $field ] ); }
			}
			unset( $old_runtime['last_presence_check_at'], $old_runtime['presence_status'], $old_runtime['presence_message'], $old_runtime['presence_url'] );
			$runtime[ $canonical['key'] ] = isset( $runtime[ $canonical['key'] ] ) && is_array( $runtime[ $canonical['key'] ] )
				? array_replace( $old_runtime, $runtime[ $canonical['key'] ] )
				: $old_runtime;
			unset( $runtime[ $old_key ] );
			$runtime_changed = true;
		}
		if ( $runtime_changed ) {
			update_option( 'siteassure_form_runtime', $runtime, false );
			$changed = true;
		}

		$baseline = get_option( 'siteassure_form_baseline', array() );
		$baseline = is_array( $baseline ) ? $baseline : array();
		$baseline_changed = false;
		foreach ( $keys as $old_key => $canonical ) {
			if ( ! isset( $baseline[ $old_key ] ) || ! is_array( $baseline[ $old_key ] ) ) {
				continue;
			}
			if ( ! isset( $baseline[ $canonical['key'] ] ) ) {
				$entry             = $baseline[ $old_key ];
				$entry['key']      = $canonical['key'];
				$entry['provider'] = $provider;
				$entry['id']       = $canonical['id'];
				$baseline[ $canonical['key'] ] = $entry;
			}
			unset( $baseline[ $old_key ] );
			$baseline_changed = true;
		}
		if ( $baseline_changed ) {
			update_option( 'siteassure_form_baseline', $baseline, false );
			$changed = true;
		}

		$daily = get_option( 'siteassure_submission_daily_counts', array() );
		$daily = is_array( $daily ) ? $daily : array();
		$daily_changed = false;
		foreach ( $daily as &$buckets ) {
			if ( ! is_array( $buckets ) ) {
				continue;
			}
			foreach ( $buckets as &$counts ) {
				if ( ! is_array( $counts ) ) {
					continue;
				}
				foreach ( $keys as $old_key => $canonical ) {
					if ( ! isset( $counts[ $old_key ] ) ) {
						continue;
					}
					$counts[ $canonical['key'] ] = absint( isset( $counts[ $canonical['key'] ] ) ? $counts[ $canonical['key'] ] : 0 ) + absint( $counts[ $old_key ] );
					unset( $counts[ $old_key ] );
					$daily_changed = true;
				}
			}
			unset( $counts );
		}
		unset( $buckets );
		if ( $daily_changed ) {
			update_option( 'siteassure_submission_daily_counts', $daily, false );
			$changed = true;
		}

		if ( $changed ) {
			do_action( 'siteassure_form_settings_changed' );
		}
		return $changed;
	}

	/** Split old widget-only selections without opting copied forms into monitoring. */
	public function migrate_elementor_form_identities( $forms ) {
		$settings = SiteAssure_Utils::get_settings();
		$baseline = (array) get_option( 'siteassure_form_baseline', array() );
		$tracked = (array) ( $settings['tracked_forms'] ?? array() );
		$old_keys = array_unique( array_merge( $tracked, array_keys( $baseline ) ) );
		$changed = false;
		foreach ( $old_keys as $old_key ) {
			if ( 0 !== strpos( $old_key, 'elementor:' ) ) continue;
			$widget = substr( $old_key, 10 );
			if ( SiteAssure_Utils::elementor_form_identity_parts( $widget )['document_id'] ) continue;
			$candidates = array_filter( (array) $forms, static function ( $form ) use ( $widget ) {
				return SiteAssure_Utils::elementor_form_identity_parts( $form['id'] )['widget_id'] === $widget;
			} );
			$chosen = array();
			$preferred = SiteAssure_Utils::sanitize_form_monitor_url( $settings['form_monitor_urls'][ $old_key ] ?? '' );
			if ( $preferred ) {
				$chosen = array_filter( $candidates, static function ( $form ) use ( $preferred ) {
					foreach ( $form['placements'] as $placement ) if ( ! empty( $placement['url'] ) && untrailingslashit( $placement['url'] ) === untrailingslashit( $preferred ) ) return true;
					return false;
				} );
			}
			$old = (array) ( $baseline[ $old_key ] ?? array() );
			if ( count( $chosen ) !== 1 && ! empty( $old['fingerprint'] ) ) {
				$chosen = array_filter( $candidates, static function ( $form ) use ( $old ) { return ( $form['fingerprint'] ?? '' ) === $old['fingerprint']; } );
			}
			if ( count( $chosen ) !== 1 && ! empty( $old['title'] ) ) {
				$chosen = array_filter( $candidates, static function ( $form ) use ( $old ) { return $form['title'] === $old['title']; } );
			}
			if ( count( $chosen ) !== 1 && count( $candidates ) === 1 ) $chosen = $candidates;
			if ( count( $chosen ) !== 1 ) continue; // Ambiguous intent needs a fresh explicit selection.
			$form = reset( $chosen );
			$new_key = 'elementor:' . $form['id'];
			if ( in_array( $old_key, $tracked, true ) ) $settings['elementor_identity_migrations'][ $new_key ] = $old_key;
			foreach ( $tracked as &$key ) if ( $key === $old_key ) $key = $new_key;
			unset( $key );
			foreach ( array( 'form_inactivity_overrides', 'form_monitor_urls' ) as $option ) {
				if ( ! isset( $settings[ $option ][ $old_key ] ) ) continue;
				$value = $settings[ $option ][ $old_key ];
				unset( $settings[ $option ][ $old_key ] );
				if ( 'form_monitor_urls' === $option ) {
					$valid = false;
					foreach ( $form['placements'] as $placement ) if ( ! empty( $placement['url'] ) && untrailingslashit( $placement['url'] ) === untrailingslashit( $preferred ) ) $valid = true;
					if ( ! $valid ) continue;
				}
				if ( ! isset( $settings[ $option ][ $new_key ] ) ) $settings[ $option ][ $new_key ] = $value;
			}
			if ( $old && ! isset( $baseline[ $new_key ] ) ) $baseline[ $new_key ] = array_replace( $old, array( 'key' => $new_key, 'id' => $form['id'] ) );
			unset( $baseline[ $old_key ] );
			// Mixed legacy outcomes and submission counts cannot prove this document's health.
			// Keep their historical records; the scoped monitor starts with fresh runtime evidence.
			$changed = true;
		}
		if ( $changed ) {
			$settings['tracked_forms'] = array_values( array_unique( $tracked ) );
			update_option( 'siteassure_settings', $settings, false );
			update_option( 'siteassure_form_baseline', $baseline, false );
		}
		return $changed;
	}

	/**
	 * Whether one provider form is selected for monitoring.
	 *
	 * @param string     $provider Provider identifier.
	 * @param int|string $form_id Provider form ID.
	 * @return bool
	 */
	public function is_form_tracked( $provider, $form_id ) {
		$key         = $this->form_key( $provider, $form_id );
		$settings    = SiteAssure_Utils::get_settings();
		$initialized = isset( $settings['form_tracking_initialized_providers'] ) && is_array( $settings['form_tracking_initialized_providers'] ) ? $settings['form_tracking_initialized_providers'] : array();
		if ( empty( $initialized[ sanitize_key( $provider ) ] ) ) {
			return false;
		}
		return in_array( $key, $this->get_selected_form_keys(), true );
	}

	/**
	 * Run every available adapter's safe local assurance checks.
	 *
	 * @param string $source Scan source.
	 * @param bool   $force Force fresh checks.
	 * @return void
	 */
	public function run_local_assurance( $source = 'scan', $force = false ) {
		foreach ( $this->get_adapters( true ) as $adapter ) {
			$adapter->run_assurance( $source, $force );
		}
	}


	/**
	 * Return the Contact Form 7 IDs selected for monitoring.
	 *
	 * Contact Form 7 monitoring follows the administrator's explicit selection.
	 * New or historical forms are not opted in automatically.
	 *
	 * @param array $available_ids Current saved form IDs.
	 * @return array
	 */
	private function resolve_tracked_cf7_ids( $available_ids ) {
		return array_values( array_map( 'absint', $this->resolve_tracked_provider_ids( 'cf7', $available_ids ) ) );
	}

	/**
	 * Determine whether a Contact Form 7 form is currently selected for monitoring.
	 *
	 * @param int $form_id Form ID.
	 * @return bool
	 */
	public function is_cf7_form_tracked( $form_id ) {
		return $this->is_form_tracked( 'cf7', absint( $form_id ) );
	}


	/**
	 * Return the saved Contact Form 7 monitoring selection, including IDs that
	 * may now be missing because a monitored form was deleted.
	 *
	 * @return array
	 */
	public function get_selected_cf7_form_ids() {
		$ids = array();
		foreach ( $this->get_selected_form_keys() as $key ) {
			$parsed = $this->parse_form_key( $key );
			if ( 'cf7' === $parsed['provider'] ) {
				$ids[] = absint( $parsed['id'] );
			}
		}
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/** Keep same-request scans in sync with saved tracking, thresholds and resets. */
	public function clear_form_inventory_cache() {
		$this->cf7_forms_cache = null;
	}

	/**
	 * Return Contact Form 7 forms with compact placement and configuration health.
	 *
	 * @return array
	 */
	public function get_cf7_forms() {
		if ( is_array( $this->cf7_forms_cache ) ) {
			return $this->cf7_forms_cache;
		}

		if ( ! $this->supports_cf7() ) {
			return array();
		}

		$posts = get_posts(
			array(
				'post_type'      => 'wpcf7_contact_form',
				'post_status'    => array( 'publish', 'draft', 'private' ),
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);

		$tracked_ids = $this->resolve_tracked_cf7_ids( wp_list_pluck( $posts, 'ID' ) );
		$forms       = array();

		foreach ( $posts as $post ) {
			$form_id     = absint( $post->ID );
			$identifiers = $this->get_cf7_identifiers( $form_id );
			$placements  = $this->find_cf7_placements( $form_id, $identifiers );
			$audit       = $this->audit_cf7_form( $post );
			$compatibility = $this->cf7_transaction_compatibility( $form_id, $audit );
			$challenge   = $this->get_form_challenge_status( 'cf7', $form_id, (string) $post->post_content );
			$tracked     = in_array( $form_id, $tracked_ids, true );

			$template_count = count(
				array_filter(
					$placements,
					function ( $placement ) {
						return ! empty( $placement['is_template'] );
					}
				)
			);
			$content_count = count( $placements ) - $template_count;

			if ( $template_count > 0 && 0 === $content_count ) {
				$placement_label = __( 'Template placement detected', 'site-assurance' );
			} elseif ( $content_count > 1 ) {
				$placement_label = sprintf(
					/* translators: %d: number of published content placements. */
					_n( 'Used on %d content item', 'Used on %d content items', $content_count, 'site-assurance' ),
					$content_count
				);
			} elseif ( 1 === $content_count ) {
				$placement_label = __( 'Location detected', 'site-assurance' );
				foreach ( $placements as $placement ) {
					if ( empty( $placement['is_template'] ) ) {
						$placement_label = $placement['title'];
						break;
					}
				}
			} elseif ( $template_count > 0 ) {
				$placement_label = __( 'Template placement detected', 'site-assurance' );
			} else {
				$placement_label = __( 'Location not detected', 'site-assurance' );
			}

			$runtime    = $this->get_form_runtime( $form_id );
			$inactivity = $this->get_inactivity_status( $form_id, $runtime );
			$operational_health = $audit['health'];
			if ( $tracked ) {
				foreach ( array( $runtime['validation_status'], $runtime['notification_status'], $runtime['presence_status'] ) as $runtime_status ) {
					if ( 'critical' === $runtime_status ) {
						$operational_health = 'critical';
						break;
					}
					if ( 'warning' === $runtime_status && 'critical' !== $operational_health ) {
						$operational_health = 'warning';
					}
				}
				if ( in_array( $runtime['last_status'], array( 'mail_failed', 'aborted' ), true )
					&& ! ( class_exists( 'SiteAssure_Mail_Assurance' ) && SiteAssure_Mail_Assurance::form_content_rejection( $this->form_key( 'cf7', $form_id ), $runtime ) ) ) {
					$operational_health = 'mail_failed' === $runtime['last_status'] ? 'critical' : 'warning';
				}
				if ( 'warning' === $inactivity['status'] && 'critical' !== $operational_health ) {
					$operational_health = 'warning';
				}
				if ( in_array( $challenge['status'], array( 'warning', 'critical' ), true ) && 'critical' !== $operational_health ) {
					$operational_health = $challenge['status'];
				}
			}

			$forms[] = array(
				'id'                 => $form_id,
				'key'                => $this->form_key( 'cf7', $form_id ),
				'provider'           => 'cf7',
				'provider_name'      => 'Contact Form 7',
				'plugin'             => 'contact-form-7/wp-contact-form-7.php',
				'edit_url'           => admin_url( 'admin.php?page=wpcf7&post=' . $form_id . '&action=edit' ),
				'capabilities'       => $this->get_adapter( 'cf7' )->get_capabilities(),
				'identifiers'        => $identifiers,
				'title'              => get_the_title( $post ) ? get_the_title( $post ) : sprintf( /* translators: %d: record ID. */ __( 'Form #%d', 'site-assurance' ), $form_id ),
				'status'             => $post->post_status,
				'tracked'            => $tracked,
				'placements'         => $placements,
				'placement_count'    => count( $placements ),
				'placement_label'    => $placement_label,
				'health'             => $audit['health'],
				'operational_health' => $operational_health,
				'summary'            => $audit['summary'],
				'issues'             => $audit['issues'],
				'mail_enabled'       => $audit['mail_enabled'],
				'recipient'          => $audit['recipient'],
				'last_modified'      => $post->post_modified,
				'fingerprint'        => $audit['fingerprint'],
				'runtime'            => $runtime,
				'inactivity'         => $inactivity,
				'challenge'          => $challenge,
				'transaction_supported' => ! empty( $compatibility['supported'] ),
				'transaction_reason'    => isset( $compatibility['reason'] ) ? sanitize_text_field( $compatibility['reason'] ) : '',
			);
		}

		$this->cf7_forms_cache = $forms;

		return $forms;
	}

	/**
	 * Return a compact summary of Contact Form 7 health.
	 *
	 * @return array
	 */
	public function get_cf7_summary() {
		$summary = array(
			'total'     => 0,
			'tracked'   => 0,
			'untracked' => 0,
			'healthy'   => 0,
			'warning'   => 0,
			'critical'  => 0,
		);

		foreach ( $this->get_cf7_forms() as $form ) {
			++$summary['total'];
			if ( empty( $form['tracked'] ) ) {
				++$summary['untracked'];
				continue;
			}

			++$summary['tracked'];
			$key = 'pass' === $form['health'] ? 'healthy' : $form['health'];
			if ( isset( $summary[ $key ] ) ) {
				++$summary[ $key ];
			}
		}

		return $summary;
	}

	/**
	 * Return the current CF7 baseline for change detection.
	 *
	 * @return array
	 */
	public function get_cf7_baseline() {
		$baseline = array();

		foreach ( $this->get_cf7_forms() as $form ) {
			if ( empty( $form['tracked'] ) ) {
				continue;
			}

			$baseline[ $form['id'] ] = array(
				'id'          => absint( $form['id'] ),
				'title'       => sanitize_text_field( $form['title'] ),
				'health'      => sanitize_key( $form['health'] ),
				'fingerprint' => sanitize_text_field( $form['fingerprint'] ),
			);
		}

		return $baseline;
	}

	/**
	 * Send a local WordPress mail handoff test.
	 *
	 * This confirms that wp_mail() accepted the message for processing. It does not
	 * prove inbox delivery.
	 *
	 * @return void
	 */
	public function ajax_send_mail_test() {
		check_ajax_referer( 'siteassure_admin', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to run email tests.', 'site-assurance' ) ), 403 );
		}

		$recipient = isset( $_POST['recipient'] ) && is_scalar( $_POST['recipient'] ) ? sanitize_email( wp_unslash( $_POST['recipient'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! $recipient || ! is_email( $recipient ) ) {
			wp_send_json_error( array( 'message' => __( 'Enter a valid email address for the test.', 'site-assurance' ) ), 400 );
		}

		$reference = 'SA-MAIL-' . strtoupper( wp_generate_password( 8, false, false ) );
		$subject   = sprintf(
			/* translators: %s: website name. */
			__( '[SiteAssure] WordPress mail test for %s', 'site-assurance' ),
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
		);
		$message   = sprintf(
			/* translators: 1: website URL, 2: test reference. */
			__( "SiteAssure asked WordPress to send this local mail handoff test.\n\nWebsite: %1\$s\nReference: %2\$s\n\nReceiving this message confirms external delivery for this specific test. A successful result inside WordPress alone only confirms that wp_mail() accepted the message for processing.", 'site-assurance' ),
			home_url( '/' ),
			$reference
		);

		$sent     = SiteAssure_Utils::send_internal_mail( $recipient, $subject, $message, '', array(), 'manual_test' );
		$mail_result = SiteAssure_Utils::get_last_internal_mail_result();
		$severity    = $sent ? 'pass' : 'critical';
		$title       = $sent ? __( 'WordPress mail test accepted', 'site-assurance' ) : __( 'WordPress mail test failed', 'site-assurance' );
		$details     = $sent
			? __( 'WordPress accepted the message for processing. Check the destination inbox to confirm delivery.', 'site-assurance' )
			: sprintf( /* translators: %s: error message. */ __( 'WordPress could not hand the test message to its configured mail transport. Error: %s', 'site-assurance' ), $mail_result['error'] ? $mail_result['error'] : __( 'No additional transport detail was reported.', 'site-assurance' ) );

		$this->logger->log_event(
			'mail_handoff_test',
			$severity,
			$title,
			$details,
			array(
				'area'      => 'forms',
				'recipient' => $recipient,
				'reference' => $reference,
			)
		);

		if ( ! $sent ) {
			wp_send_json_error(
				array(
					'message'   => $details,
					'reference' => $reference,
				),
				500
			);
		}

		wp_send_json_success(
			array(
				'message'   => $details,
				'reference' => $reference,
			)
		);
	}

	/**
	 * Return the latest local mail handoff test event.
	 *
	 * @return array|null
	 */
	public function get_latest_mail_test() {
		$events = $this->logger->get_events_by_type( 'mail_handoff_test', 1 );
		return $events ? $events[0] : null;
	}

	/**
	 * Return operational runtime data for one Contact Form 7 form.
	 *
	 * Only timestamps, statuses, and counters are retained. Submitted names,
	 * addresses, messages, and field values are never stored.
	 *
	 * @param int $form_id Form ID.
	 * @return array
	 */
	public function get_form_runtime( $form_key ) {
		$parsed  = $this->parse_form_key( $form_key );
		$key     = $parsed['key'];
		$runtime = get_option( 'siteassure_form_runtime', array() );
		$runtime = is_array( $runtime ) ? $runtime : array();

		// Migrate legacy numeric CF7 runtime keys lazily without discarding data.
		if ( 'cf7' === $parsed['provider'] && ! isset( $runtime[ $key ] ) && isset( $runtime[ absint( $parsed['id'] ) ] ) ) {
			$runtime[ $key ] = $runtime[ absint( $parsed['id'] ) ];
			unset( $runtime[ absint( $parsed['id'] ) ] );
			update_option( 'siteassure_form_runtime', $runtime, false );
		}

		$data = $key && isset( $runtime[ $key ] ) && is_array( $runtime[ $key ] ) ? $runtime[ $key ] : array();

		return wp_parse_args(
			$data,
			array(
				'last_submission_at'          => '',
				'first_success_at'            => '',
				'last_success_at'             => '',
				'last_failure_at'             => '',
				'last_status'                 => '',
				'last_message'                => '',
				'last_mail_handoff_at'        => '',
				'last_real_mail_status'       => 'unknown',
				'last_real_mail_message'      => __( 'No WordPress mail outcome has been linked to a real submission yet.', 'site-assurance' ),
				'last_validation_check_at'    => isset( $data['last_processing_check_at'] ) ? $data['last_processing_check_at'] : '',
				'validation_status'           => isset( $data['processing_status'] ) ? $data['processing_status'] : 'unknown',
				'validation_message'          => isset( $data['processing_message'] ) ? $data['processing_message'] : __( 'Not checked yet.', 'site-assurance' ),
				'last_notification_check_at'  => '',
				'notification_status'         => 'unknown',
				'notification_message'        => __( 'Notification handoff has not been checked yet.', 'site-assurance' ),
				'notification_reason'         => '',
				'notification_count'          => 0,
				'cloud_test_run_id'           => '',
				'cloud_test_validation_only'  => false,
				'cloud_test_status'           => '',
				'cloud_submission_status'     => '',
				'cloud_mail_handoff_status'   => '',
				'cloud_inbound_email_status'  => '',
				'cloud_confirmation_status'   => '',
				'cloud_test_trigger'          => '',
				'cloud_tested_at'             => '',
				'last_presence_check_at'      => '',
				'presence_status'             => 'unknown',
				'presence_message'            => __( 'No live placement check has run yet.', 'site-assurance' ),
				'presence_url'                => '',
				'presence_local_access_blocked'=> false,
				'presence_cloud_authority'    => false,
				'presence_http_status'        => 0,
				'presence_last_verified_at'   => '',
				'presence_cloud_observed_at'  => '',
				'presence_failure_kind'       => '',
				'presence_error_code'         => '',
				'presence_error_message'      => '',
				'presence_failure_since'      => 0,
				'presence_retry_token'        => '',
				'presence_retry_started_at'   => 0,
				'presence_retry_attempt'      => 0,
				'presence_retry_at'           => 0,
				'presence_retry_exhausted'    => false,
				'last_challenge_check_at'     => '',
				'challenge_status'            => 'unknown',
				'challenge_message'           => __( 'Challenge protection has not been checked yet.', 'site-assurance' ),
				'challenge_frontend_status'   => 'unknown',
				'challenge_frontend_message'  => __( 'Frontend challenge presence has not been checked yet.', 'site-assurance' ),
				'counts'                      => array(),
			)
		);
	}

	/**
	 * Return sitewide WordPress mail health.
	 *
	 * @return array
	 */
	public function get_mail_runtime() {
		$runtime = class_exists( 'SiteAssure_Mail_Assurance' ) ? SiteAssure_Mail_Assurance::runtime() : get_option( 'siteassure_mail_runtime', array() );

		return wp_parse_args(
			is_array( $runtime ) ? $runtime : array(),
			array(
				'last_success_at' => '',
				'last_failure_at' => '',
				'last_status'     => 'unknown',
				'last_error'          => '',
				'last_success_source' => '',
				'last_failure_source' => '',
				'success_count'       => 0,
				'failure_count'   => 0,
			)
		);
	}

	/**
	 * Return aggregate operational form assurance counts.
	 *
	 * @return array
	 */
	public function get_operational_summary() {
		$summary = array(
			'tracked'                 => 0,
			'validation_supported'    => 0,
			'validation_unavailable'  => 0,
			'validation_unknown'      => 0,
			'validation_pass'         => 0,
			'validation_limited'      => 0,
			'validation_attention'    => 0,
			'validation_warning'      => 0,
			'validation_critical'     => 0,
			'validation_attention_forms' => array(),
			'notification_supported'  => 0,
			'notification_unknown'    => 0,
			'notification_pass'       => 0,
			'notification_attention'  => 0,
			'notification_warning'    => 0,
			'notification_critical'   => 0,
			'notification_attention_forms' => array(),
			'presence_supported'      => 0,
			'presence_unknown'        => 0,
			'presence_pass'           => 0,
			'presence_attention'      => 0,
			'presence_warning'        => 0,
			'presence_critical'       => 0,
			'presence_attention_forms' => array(),
			'presence_local_blocked'  => 0,
			'presence_local_blocked_forms' => array(),
			'presence_request_forms' => array(),
			'presence_checked_forms' => array(),
			'presence_connectivity_warning' => 0,
			'recent_failures'         => 0,
			'recent_failure_forms'    => array(),
			'content_rejection_forms' => array(),
			'inactivity_warnings'     => 0,
		);

		foreach ( $this->get_forms() as $form ) {
			if ( empty( $form['tracked'] ) ) {
				continue;
			}
			++$summary['tracked'];
			$form_key     = ! empty( $form['key'] ) ? $form['key'] : $this->form_key( isset( $form['provider'] ) ? $form['provider'] : 'cf7', isset( $form['id'] ) ? $form['id'] : 0 );
			// A focused retry can update runtime after the adapter cached its inventory.
			$runtime      = $this->get_form_runtime( $form_key );
			$capabilities = isset( $form['capabilities'] ) && is_array( $form['capabilities'] ) ? $form['capabilities'] : array();
			$form_reference = array(
				'key'      => sanitize_text_field( $form_key ),
				'provider' => sanitize_key( isset( $form['provider'] ) ? $form['provider'] : '' ),
				'id'       => sanitize_text_field( isset( $form['id'] ) ? (string) $form['id'] : '' ),
				'title'    => sanitize_text_field( isset( $form['title'] ) ? $form['title'] : $form_key ),
				'url'      => $this->get_form_evidence_url( $form ),
			);

			if ( ! empty( $capabilities['validation_check'] ) ) {
				++$summary['validation_supported'];
				$validation_status = isset( $runtime['validation_status'] ) ? sanitize_key( $runtime['validation_status'] ) : 'unknown';
				$this->increment_summary_status( $summary, 'validation', $validation_status );
				if ( in_array( $validation_status, array( 'warning', 'critical' ), true ) ) {
					$summary['validation_attention_forms'][] = $form_reference;
				}
			} else {
				++$summary['validation_unavailable'];
			}

			$notification = $this->get_effective_notification_signal(
				$runtime,
				! empty( $capabilities['notification_handoff'] ),
				! empty( $form['transaction_supported'] )
			);
			if ( ! empty( $notification['available'] ) ) {
				++$summary['notification_supported'];
				$notification_status = $notification['status'];
				$this->increment_summary_status( $summary, 'notification', $notification_status );
				if ( in_array( $notification_status, array( 'warning', 'critical' ), true ) ) {
					$summary['notification_attention_forms'][] = $form_reference;
				}
			}

			if ( ! empty( $capabilities['frontend_presence'] ) ) {
				++$summary['presence_supported'];
				$presence_status = isset( $runtime['presence_status'] ) ? sanitize_key( $runtime['presence_status'] ) : 'unknown';
				$presence_reference = array_merge( $form_reference, array(
					'url' => esc_url_raw( isset( $runtime['presence_url'] ) ? $runtime['presence_url'] : '' ),
					'status' => $presence_status,
					'message' => isset( $runtime['presence_message'] ) ? $runtime['presence_message'] : '',
					'failure_kind' => isset( $runtime['presence_failure_kind'] ) ? $runtime['presence_failure_kind'] : '',
					'failure_since' => absint( isset( $runtime['presence_failure_since'] ) ? $runtime['presence_failure_since'] : 0 ),
					'http_status' => absint( $runtime['presence_http_status'] ?? 0 ),
					'error_code' => isset( $runtime['presence_error_code'] ) ? $runtime['presence_error_code'] : '',
					'error_message' => isset( $runtime['presence_error_message'] ) ? $runtime['presence_error_message'] : '',
					'cloud_visibility_passed' => ! empty( $runtime['presence_cloud_authority'] ),
					'cloud_observed_at' => isset( $runtime['presence_cloud_observed_at'] ) ? $runtime['presence_cloud_observed_at'] : '',
					'retry_at' => absint( isset( $runtime['presence_retry_at'] ) ? $runtime['presence_retry_at'] : 0 ),
					'retry_exhausted' => ! empty( $runtime['presence_retry_exhausted'] ),
				) );
				$summary['presence_checked_forms'][] = $presence_reference;
				if ( ! empty( $runtime['presence_failure_kind'] ) ) {
					$summary['presence_request_forms'][] = $presence_reference;
					if ( 'warning' === $presence_status ) { ++$summary['presence_connectivity_warning']; }
				}
				if ( ! empty( $runtime['presence_local_access_blocked'] ) && ! empty( $runtime['presence_cloud_authority'] ) ) {
					++$summary['presence_local_blocked'];
					$summary['presence_local_blocked_forms'][] = array(
						'key'   => sanitize_text_field( $form_key ),
						'title' => sanitize_text_field( isset( $form['title'] ) ? $form['title'] : $form_key ),
						'url'   => esc_url_raw( isset( $runtime['presence_url'] ) ? $runtime['presence_url'] : '' ),
						'http'  => absint( isset( $runtime['presence_http_status'] ) ? $runtime['presence_http_status'] : 0 ),
					);
				} elseif ( ! empty( $runtime['presence_failure_kind'] ) ) {
					++$summary['presence_unknown'];
				} else {
					$this->increment_summary_status( $summary, 'presence', $presence_status );
					if ( in_array( $presence_status, array( 'warning', 'critical' ), true ) ) {
						$summary['presence_attention_forms'][] = $presence_reference;
					}
				}
			}

			$content_rejection = class_exists( 'SiteAssure_Mail_Assurance' ) && SiteAssure_Mail_Assurance::form_content_rejection( $form_key, $runtime );
			if ( $content_rejection ) { $summary['content_rejection_forms'][] = $form_reference; }
			if ( ( in_array( $runtime['last_status'], array( 'mail_failed', 'aborted', 'failed' ), true ) || 'critical' === $runtime['last_real_mail_status'] ) && ! $content_rejection ) {
				++$summary['recent_failures'];
				$summary['recent_failure_forms'][] = $form_reference;
			}
			$inactivity = isset( $form['inactivity'] ) && is_array( $form['inactivity'] ) ? $form['inactivity'] : $this->get_inactivity_status( $form_key, $runtime );
			if ( 'warning' === $inactivity['status'] ) {
				++$summary['inactivity_warnings'];
			}
		}

		return $summary;
	}

	/** Use an observed public placement in scan findings and notifications. */
	public function get_form_evidence_url( $form ) {
		$runtime = $form['runtime'] ?? array();
		if ( 'pass' === ( $runtime['presence_status'] ?? '' ) && ! empty( $runtime['presence_url'] ) ) {
			return SiteAssure_Utils::sanitize_monitor_url( $runtime['presence_url'] );
		}
		foreach ( (array) ( $form['placements'] ?? array() ) as $placement ) {
			if ( empty( $placement['is_template'] ) && ! empty( $placement['discovered_rendered'] ) && ! empty( $placement['url'] ) ) {
				return SiteAssure_Utils::sanitize_monitor_url( $placement['url'] );
			}
		}
		return '';
	}

	/**
	 * Add one runtime status to an aggregate summary.
	 *
	 * @param array  $summary Aggregate summary passed by reference.
	 * @param string $prefix Summary key prefix.
	 * @param string $status Runtime status.
	 * @return void
	 */
	private function increment_summary_status( &$summary, $prefix, $status ) {
		$status = sanitize_key( $status );
		if ( 'pass' === $status ) {
			++$summary[ $prefix . '_pass' ];
		} elseif ( 'limited' === $status && isset( $summary[ $prefix . '_limited' ] ) ) {
			++$summary[ $prefix . '_limited' ];
		} elseif ( in_array( $status, array( 'warning', 'critical' ), true ) ) {
			++$summary[ $prefix . '_attention' ];
			++$summary[ $prefix . '_' . $status ];
		} else {
			++$summary[ $prefix . '_unknown' ];
		}
	}

	/**
	 * Begin a request-scoped notification handoff test.
	 *
	 * The pre_wp_mail filter returns true so providers can complete their normal
	 * notification-building path while no message leaves the site.
	 *
	 * @param string     $provider Provider identifier.
	 * @param int|string $form_id Provider form ID.
	 * @return bool
	 */
	public function begin_notification_handoff_test( $provider, $form_id ) {
		if ( $this->mail_intercept_active ) {
			return false;
		}

		global $wp_filter;
		$this->mail_intercept_active         = true;
		$this->mail_intercept_count          = 0;
		$this->mail_intercept_invalid        = 0;
		$this->mail_intercept_had_hook       = isset( $wp_filter['pre_wp_mail'] );
		$this->mail_intercept_suspended_hook = $this->mail_intercept_had_hook ? $wp_filter['pre_wp_mail'] : null;
		if ( $this->mail_intercept_had_hook ) {
			unset( $wp_filter['pre_wp_mail'] );
		}
		$this->synthetic_test_running = true;
		$this->synthetic_test_form_id = 'cf7' === sanitize_key( $provider ) ? absint( $form_id ) : 0;
		add_filter( 'pre_wp_mail', array( $this, 'intercept_notification_mail' ), PHP_INT_MAX, 2 );
		return true;
	}

	/**
	 * Intercept one outbound message during a notification handoff check.
	 *
	 * @param null|bool $return Short-circuit value.
	 * @param array     $atts wp_mail arguments.
	 * @return bool
	 */
	public function intercept_notification_mail( $return, $atts ) {
		if ( ! $this->mail_intercept_active ) {
			return $return;
		}

		++$this->mail_intercept_count;
		$to      = isset( $atts['to'] ) ? $atts['to'] : '';
		$subject = isset( $atts['subject'] ) ? trim( (string) $atts['subject'] ) : '';
		$message = isset( $atts['message'] ) ? trim( (string) $atts['message'] ) : '';
		if ( empty( $to ) || '' === $subject || '' === $message ) {
			++$this->mail_intercept_invalid;
		}

		return true;
	}

	/**
	 * End the active notification handoff test and return privacy-safe totals.
	 *
	 * @return array
	 */
	public function end_notification_handoff_test() {
		global $wp_filter;
		remove_filter( 'pre_wp_mail', array( $this, 'intercept_notification_mail' ), PHP_INT_MAX );
		if ( $this->mail_intercept_had_hook && null !== $this->mail_intercept_suspended_hook ) {
			$wp_filter['pre_wp_mail'] = $this->mail_intercept_suspended_hook;
		}
		$result = array(
			'count'   => absint( $this->mail_intercept_count ),
			'invalid' => absint( $this->mail_intercept_invalid ),
		);
		$this->mail_intercept_active         = false;
		$this->mail_intercept_count          = 0;
		$this->mail_intercept_invalid        = 0;
		$this->mail_intercept_suspended_hook = null;
		$this->mail_intercept_had_hook       = false;
		$this->synthetic_test_running        = false;
		$this->synthetic_test_form_id        = 0;
		return $result;
	}

	/**
	 * Start correlating WordPress mail outcomes with one real form request.
	 *
	 * @param string     $provider Provider identifier.
	 * @param int|string $form_id Provider form ID.
	 * @param string     $title Form title.
	 * @return void
	 */
	/**
	 * Link the next WordPress mail result to a provider-qualified real form.
	 *
	 * Form plugins can call this immediately before sending a real notification,
	 * including from a background task where the original submission request is
	 * no longer active.
	 *
	 * @param string     $provider Provider identifier.
	 * @param int|string $form_id Provider form ID.
	 * @param string     $title Form title.
	 * @return void
	 */
	public function begin_provider_mail_request( $provider, $form_id, $title = '' ) {
		if ( $this->synthetic_test_running || ! $this->is_form_tracked( $provider, $form_id ) ) {
			return;
		}
		$this->provider_mail_context = array(
			'provider' => sanitize_key( $provider ),
			'form_id'  => sanitize_text_field( (string) $form_id ),
			'form_key' => $this->form_key( $provider, $form_id ),
			'title'    => sanitize_text_field( $title ),
		);
	}

	/**
	 * Store a provider-reported real notification outcome.
	 *
	 * This supports providers that send through their own service or a background
	 * worker where WordPress core mail hooks may not carry submission context.
	 *
	 * @param string     $provider Provider identifier.
	 * @param int|string $form_id Provider form ID.
	 * @param bool       $success Whether the provider reported success.
	 * @param string     $message Privacy-safe outcome message.
	 * @return void
	 */
	public function record_provider_mail_result( $provider, $form_id, $success, $message = '' ) {
		if ( $this->synthetic_test_running || ! $this->is_form_tracked( $provider, $form_id ) ) {
			return;
		}
		$form_key = $this->form_key( $provider, $form_id );
		$runtime  = $this->get_form_runtime( $form_key );
		$now      = SiteAssure_Utils::now_mysql();
		$previous = isset( $runtime['last_real_mail_status'] ) ? $runtime['last_real_mail_status'] : 'unknown';
		$runtime['last_real_mail_status']  = $success ? 'pass' : 'critical';
		$runtime['last_real_mail_message'] = sanitize_text_field( wp_strip_all_tags( (string) $message ) );
		if ( $success ) {
			$runtime['last_mail_handoff_at'] = $now;
		} else {
			$runtime['last_failure_at'] = $now;
		}
		$this->save_form_runtime( $form_key, $runtime );

		$adapter       = $this->get_adapter( $provider );
		$provider_name = $adapter ? $adapter->get_name() : ucwords( str_replace( '_', ' ', sanitize_key( $provider ) ) );
		if ( ! $success ) {
			$this->logger->log_event(
				'form_notification_failed',
				'critical',
				__( 'Real form notification failed', 'site-assurance' ),
				sprintf( /* translators: %1$s: form provider name, %2$s: form ID. */ __( '%1$s reported a failed notification outcome for form #%2$s.', 'site-assurance' ), $provider_name, sanitize_text_field( (string) $form_id ) ),
				array( 'area' => 'forms', 'provider' => sanitize_key( $provider ), 'form_key' => $form_key, 'form_id' => sanitize_text_field( (string) $form_id ) ),
				SiteAssure_Utils::fingerprint( array( sanitize_key( $provider ), 'notification-failed', $form_id, gmdate( 'Y-m-d-H' ) ) )
			);
		} elseif ( 'critical' === $previous ) {
			$this->logger->log_event(
				'form_notification_recovered',
				'pass',
				__( 'Real form notification recovered', 'site-assurance' ),
				sprintf( /* translators: %1$s: form provider name, %2$s: form ID. */ __( '%1$s subsequently reported a successful notification outcome for form #%2$s.', 'site-assurance' ), $provider_name, sanitize_text_field( (string) $form_id ) ),
				array( 'area' => 'forms', 'provider' => sanitize_key( $provider ), 'form_key' => $form_key, 'form_id' => sanitize_text_field( (string) $form_id ) )
			);
		}
	}

	public function begin_real_form_request( $provider, $form_id, $title = '' ) {
		if ( $this->synthetic_test_running || ! $this->is_form_tracked( $provider, $form_id ) ) {
			return;
		}
		$this->real_form_context = array(
			'provider'       => sanitize_key( $provider ),
			'form_id'        => sanitize_text_field( (string) $form_id ),
			'form_key'       => $this->form_key( $provider, $form_id ),
			'title'          => sanitize_text_field( $title ),
			'mail_successes' => 0,
			'mail_failures'  => 0,
			'last_error'     => '',
		);
	}

	/**
	 * Complete a real form request using any WordPress mail outcomes observed
	 * while that provider was processing the submission.
	 *
	 * @param string     $provider Provider identifier.
	 * @param int|string $form_id Provider form ID.
	 * @param string     $title Form title.
	 * @param string     $fallback_status Provider result when no wp_mail result was observed.
	 * @param string     $fallback_message Privacy-safe provider message.
	 * @return void
	 */
	public function complete_real_form_request( $provider, $form_id, $title, $fallback_status = 'completed', $fallback_message = '' ) {
		$provider = sanitize_key( $provider );
		$form_key = $this->form_key( $provider, $form_id );
		$context  = $this->real_form_context;
		$matches  = $context && isset( $context['form_key'] ) && $form_key === $context['form_key'];
		$status   = sanitize_key( $fallback_status );
		$message  = $fallback_message;

		$provider_failed = in_array( $status, array( 'mail_failed', 'failed', 'aborted' ), true );
		if ( $matches && ! empty( $context['mail_failures'] ) ) {
			$status = absint( $context['content_rejections'] ?? 0 ) === absint( $context['mail_failures'] ) ? 'content_rejected' : 'mail_failed';
			$message = ! empty( $context['last_error'] )
				? sprintf( /* translators: %s: error message. */ __( 'The form completed, but WordPress reported a notification processing error: %s', 'site-assurance' ), $context['last_error'] )
				: __( 'The form completed, but WordPress reported a notification processing error.', 'site-assurance' );
		} elseif ( $matches && ! $provider_failed && ! empty( $context['mail_successes'] ) ) {
			$status  = 'mail_sent';
			$message = sprintf(
				/* translators: %d: number of WordPress mail handoffs observed. */
				_n( 'The real submission completed and WordPress accepted %d notification for processing.', 'The real submission completed and WordPress accepted %d notifications for processing.', absint( $context['mail_successes'] ), 'site-assurance' ),
				absint( $context['mail_successes'] )
			);
		}

		if ( 'content_rejected' === $status ) { $message = __( 'The mail provider declined a notification because of its content. This does not establish a general form or mail outage.', 'site-assurance' ); }
		$this->real_form_context = array();
		$this->record_form_outcome( $provider, $form_id, $title, $status, $message );
	}

	/**
	 * Begin correlation for a real Contact Form 7 submission immediately before
	 * its notification step.
	 *
	 * @param WPCF7_ContactForm $contact_form Form object.
	 * @param bool              $abort Abort flag.
	 * @param object|null       $submission Submission object.
	 * @return void
	 */
	public function begin_cf7_real_submission( $contact_form, &$abort = false, $submission = null ) {
		if ( ! is_object( $contact_form ) || ! method_exists( $contact_form, 'id' ) ) {
			return;
		}
		$form_id = absint( $contact_form->id() );
		if ( $this->is_cloud_cf7_test_running() && $form_id === absint( $this->cloud_form_test_context['form_id'] ) ) {
			return;
		}
		$title = method_exists( $contact_form, 'title' ) ? $contact_form->title() : get_the_title( $form_id );
		$this->begin_real_form_request( 'cf7', $form_id, $title );
	}

	/**
	 * Passively record a provider-neutral real form outcome without field values.
	 *
	 * @param string     $provider Provider identifier.
	 * @param int|string $form_id Provider form ID.
	 * @param string     $title Form title.
	 * @param string     $status Outcome status.
	 * @param string     $message Optional privacy-safe status message.
	 * @return void
	 */
	public function record_form_outcome( $provider, $form_id, $title, $status, $message = '' ) {
		$provider = sanitize_key( $provider );
		$status   = sanitize_key( $status );
		$form_key = $this->form_key( $provider, $form_id );
		if ( ! $form_key || ! $this->is_form_tracked( $provider, $form_id ) || $this->synthetic_test_running ) {
			return;
		}

		$title            = $title ? sanitize_text_field( $title ) : sprintf( /* translators: %s: record ID. */ __( 'Form #%s', 'site-assurance' ), sanitize_text_field( (string) $form_id ) );
		$message          = sanitize_text_field( wp_strip_all_tags( (string) $message ) );
		$runtime          = $this->get_form_runtime( $form_key );
		$previous_status  = $runtime['last_status'];
		$now              = SiteAssure_Utils::now_mysql();
		$runtime['last_submission_at'] = $now;
		$runtime['last_status']        = $status;
		$runtime['last_message']       = $message;
		$runtime['counts']             = is_array( $runtime['counts'] ) ? $runtime['counts'] : array();
		$runtime['counts'][ $status ]  = isset( $runtime['counts'][ $status ] ) ? absint( $runtime['counts'][ $status ] ) + 1 : 1;

		$success_statuses = array( 'mail_sent', 'completed', 'submitted', 'success' );
		$failure_statuses = array( 'mail_failed', 'aborted', 'failed' );
		if ( in_array( $status, $success_statuses, true ) ) {
			if ( empty( $runtime['first_success_at'] ) ) {
				$runtime['first_success_at'] = $now;
			}
			$runtime['last_success_at'] = $now;
			if ( 'mail_sent' === $status ) {
				$runtime['last_mail_handoff_at'] = $now;
			}
			$this->increment_daily_metric( 'siteassure_submission_daily_counts', 'success', $form_key );
		} elseif ( in_array( $status, $failure_statuses, true ) ) {
			$runtime['last_failure_at'] = $now;
			$this->increment_daily_metric( 'siteassure_submission_daily_counts', 'failure', $form_key );
		}

		$this->save_form_runtime( $form_key, $runtime );
		do_action( 'siteassure_form_runtime_changed', $form_key, $runtime );
		$adapter       = $this->get_adapter( $provider );
		$provider_name = $adapter ? $adapter->get_name() : ucwords( str_replace( '_', ' ', $provider ) );
		$context       = array(
			'area'       => 'forms',
			'provider'   => $provider,
			'form_key'   => $form_key,
			'form_id'    => sanitize_text_field( (string) $form_id ),
			'form_title' => $title,
			'status'     => $status,
		);

		if ( in_array( $status, array( 'mail_failed', 'failed' ), true ) ) {
			$this->logger->log_event(
				'form_submission_failed',
				'critical',
				__( 'Contact form notification failed', 'site-assurance' ),
				sprintf( /* translators: %1$s: form provider name, %2$s: form title. */ __( '%1$s reported a failed submission outcome for %2$s.', 'site-assurance' ), $provider_name, $title ),
				$context,
				SiteAssure_Utils::fingerprint( array( $provider, 'submission-failed', $form_id, gmdate( 'Y-m-d-H' ) ) )
			);
		} elseif ( 'aborted' === $status ) {
			$this->logger->log_event(
				'form_submission_aborted',
				'warning',
				__( 'Contact form submission aborted', 'site-assurance' ),
				sprintf( /* translators: %1$s: form provider name, %2$s: form title. */ __( '%1$s stopped a submission before %2$s completed processing.', 'site-assurance' ), $provider_name, $title ),
				$context,
				SiteAssure_Utils::fingerprint( array( $provider, 'submission-aborted', $form_id, gmdate( 'Y-m-d-H' ) ) )
			);
		} elseif ( in_array( $status, $success_statuses, true ) && in_array( $previous_status, $failure_statuses, true ) ) {
			$this->logger->log_event(
				'form_submission_recovered',
				'pass',
				__( 'Contact form processing recovered', 'site-assurance' ),
				sprintf( /* translators: %1$s: form provider name, %2$s: form title. */ __( '%1$s completed a subsequent submission for %2$s.', 'site-assurance' ), $provider_name, $title ),
				$context
			);
		}
	}

	/**
	 * Fetch and cache a public form placement response.
	 *
	 * @param string $url Public URL.
	 * @return array|WP_Error
	 */
	public function get_presence_response( $url ) {
		$url = esc_url_raw( $url );
		if ( ! $url ) {
			return new WP_Error( 'siteassure_presence_url', __( 'No public form location is available.', 'site-assurance' ) );
		}
		if ( isset( $this->presence_response_cache[ $url ] ) ) {
			return $this->presence_response_cache[ $url ];
		}
		// A scan or another form on this page may have already hit the same rate limit.
		$cooldown_key = 'siteassure_form_rate_limit_' . md5( $url );
		$retry_at     = (int) get_transient( $cooldown_key );
		$now          = time();
		$deferred     = $retry_at > $now;
		if ( ! $deferred ) {
			$response = wp_safe_remote_get(
				add_query_arg( '_siteassure_form_presence', wp_generate_password( 8, false, false ), $url ),
				array(
					'timeout'     => 10,
					'redirection' => 5,
					'user-agent'  => SiteAssure_Utils::monitoring_user_agent(),
					'headers'     => array( 'Cache-Control' => 'no-cache, no-store, max-age=0', 'Pragma' => 'no-cache' ),
				)
			);
			if ( 429 !== (int) wp_remote_retrieve_response_code( $response ) ) {
				$this->presence_response_cache[ $url ] = $response;
				return $response;
			}
			$now          = time();
			$retry_after = wp_remote_retrieve_header( $response, 'retry-after' );
			$retry_after = is_string( $retry_after ) ? trim( $retry_after ) : '';
			$server_retry = 0;
			if ( preg_match( '/^\d{1,10}$/D', $retry_after ) ) {
				$server_retry = $now + min( (int) $retry_after, PHP_INT_MAX - $now );
			} elseif ( preg_match( '/^[A-Za-z]{3}, \d{2} [A-Za-z]{3} \d{4} \d{2}:\d{2}:\d{2} GMT$/D', $retry_after ) ) {
				$server_retry = (int) strtotime( $retry_after );
			}
			$retry_at = max( $retry_at, $server_retry > $now ? $server_retry : $now + 15 * MINUTE_IN_SECONDS );
			set_transient( $cooldown_key, $retry_at, $retry_at - $now );
		}
		$response = new WP_Error(
			'siteassure_presence_rate_limited',
			__( 'The detected form page returned HTTP 429.', 'site-assurance' ),
			array( 'retry_after_at' => $retry_at, 'deferred' => $deferred )
		);
		$this->presence_response_cache[ $url ] = $response;
		return $response;
	}

	/** Classify a failed request without claiming that the form was absent. */
	public function presence_request_failure( $url, $error, $http = 0 ) {
		$message = is_wp_error( $error ) ? $error->get_error_message() : (string) $error;
		if ( is_wp_error( $error ) && 'siteassure_presence_rate_limited' === $error->get_error_code() ) {
			$wait = (array) $error->get_error_data();
			return array(
				'status'         => 'info',
				'url'            => esc_url_raw( $url ),
				'http'           => 429,
				'failure_kind'   => 'rate_limit',
				'error_code'     => 'http_response',
				'error_message'  => $message,
				'message'        => __( 'WordPress was rate-limited while checking the form page. SiteAssure will wait before retrying.', 'site-assurance' ),
				'retry_after_at' => absint( $wait['retry_after_at'] ?? 0 ),
				'deferred'       => ! empty( $wait['deferred'] ),
			);
		}
		$kind = preg_match( '/cURL error 6\b|could not resolve|name resolution/i', $message ) ? 'dns'
			: ( preg_match( '/cURL error 28\b|timed? out|timeout/i', $message ) ? 'timeout' : 'request' );
		return array(
			'status' => 'info', 'url' => esc_url_raw( $url ), 'http' => absint( $http ),
			'failure_kind' => $kind,
			'error_code' => is_wp_error( $error ) ? sanitize_key( $error->get_error_code() ) : 'http_response',
			'error_message' => SiteAssure_Utils::sanitize_mail_error( $message ),
			'message' => sprintf( /* translators: %s: request error. */ __( 'Unable to verify frontend presence: %s. SiteAssure will retry automatically.', 'site-assurance' ), SiteAssure_Utils::sanitize_mail_error( $message ) ),
		);
	}

	/** Persist only presence fields and schedule three bounded recovery requests. */
	public function merge_presence_result( $form_key, $runtime, $presence, $checked_at = '' ) {
		$form_key = $this->parse_form_key( $form_key )['key'];
		$old_url = isset( $runtime['presence_url'] ) ? $runtime['presence_url'] : '';
		$url = esc_url_raw( isset( $presence['url'] ) ? $presence['url'] : '' );
		$runtime['last_presence_check_at'] = $checked_at ? $checked_at : SiteAssure_Utils::now_mysql();
		$runtime['presence_status'] = $presence['status'];
		$runtime['presence_message'] = $presence['message'];
		$runtime['presence_url'] = $url;
		$runtime['presence_http_status'] = absint( isset( $presence['http'] ) ? $presence['http'] : 0 );
		$runtime['presence_local_access_blocked'] = ! empty( $presence['local_access_blocked'] );
		$runtime['presence_cloud_authority'] = ! empty( $presence['cloud_public_authority'] );
		$runtime['presence_cloud_observed_at'] = isset( $presence['cloud_observed_at'] ) ? $presence['cloud_observed_at'] : '';
		$runtime['presence_failure_kind'] = isset( $presence['failure_kind'] ) ? sanitize_key( $presence['failure_kind'] ) : '';
		$runtime['presence_error_code'] = isset( $presence['error_code'] ) ? sanitize_key( $presence['error_code'] ) : '';
		$runtime['presence_error_message'] = isset( $presence['error_message'] ) ? $presence['error_message'] : '';
		if ( $runtime['presence_failure_kind'] && $url && $form_key ) {
			if ( empty( $runtime['presence_retry_token'] ) || $old_url !== $url
				|| ( ! $this->presence_retry_running && empty( $presence['deferred'] ) && ! empty( $runtime['presence_retry_exhausted'] ) ) ) {
				$this->cancel_presence_retry( $form_key, $runtime );
				$runtime['presence_retry_token'] = wp_generate_password( 20, false, false );
				$runtime['presence_retry_started_at'] = time();
				$runtime['presence_failure_since'] = time();
				$runtime['presence_retry_attempt'] = 0;
			}
			$attempt = absint( isset( $runtime['presence_retry_attempt'] ) ? $runtime['presence_retry_attempt'] : 0 );
			$runtime['presence_retry_exhausted'] = $attempt >= 3;
			$runtime['presence_retry_at'] = 0;
			$runtime['presence_status'] = $attempt >= 3 ? 'warning' : 'info';
			if ( $attempt >= 3 ) {
				$runtime['presence_message'] = sprintf( /* translators: %s: request error. */ __( 'Frontend presence remains unverified after three recovery attempts: %s. The form has not been confirmed missing.', 'site-assurance' ), $runtime['presence_error_message'] );
			} else {
				$delays = array( 60, 300, 900 );
				$runtime['presence_retry_at'] = max( time() + 1, absint( $runtime['presence_retry_started_at'] ) + $delays[ $attempt ], absint( $presence['retry_after_at'] ?? 0 ) );
				$this->schedule_presence_retry( $form_key, $runtime );
			}
			$component = $this->matching_cloud_presence( $form_key, $runtime );
			if ( $component ) {
				$runtime = $this->apply_cloud_presence( $runtime, $component );
			}
		} else {
			$this->cancel_presence_retry( $form_key, $runtime );
			foreach ( array( 'presence_retry_token', 'presence_retry_started_at', 'presence_retry_attempt', 'presence_retry_at', 'presence_retry_exhausted', 'presence_failure_since' ) as $field ) {
				unset( $runtime[ $field ] );
			}
			if ( 'pass' === $presence['status'] ) {
				$runtime['presence_last_verified_at'] = $runtime['last_presence_check_at'];
			}
		}
		return $runtime;
	}

	private function schedule_presence_retry( $key, $runtime ) {
		if ( empty( $runtime['presence_retry_at'] ) || empty( $runtime['presence_retry_token'] ) || ! empty( $runtime['presence_retry_exhausted'] ) ) { return; }
		$args      = array( $key, $runtime['presence_retry_token'] );
		$retry_at  = absint( $runtime['presence_retry_at'] );
		$scheduled = wp_next_scheduled( 'siteassure_retry_form_presence', $args );
		if ( $scheduled && $scheduled < $retry_at ) {
			wp_clear_scheduled_hook( 'siteassure_retry_form_presence', $args );
			$scheduled = false;
		}
		if ( ! $scheduled ) {
			wp_schedule_single_event( max( time() + 1, $retry_at ), 'siteassure_retry_form_presence', $args );
		}
	}

	private function cancel_presence_retry( $key, $runtime ) {
		if ( ! empty( $runtime['presence_retry_token'] ) ) {
			wp_clear_scheduled_hook( 'siteassure_retry_form_presence', array( $key, $runtime['presence_retry_token'] ) );
		}
	}

	/** Restore a removed cron event; this does not make requests during init. */
	public function ensure_presence_retries() {
		foreach ( (array) get_option( 'siteassure_form_runtime', array() ) as $key => $runtime ) {
			if ( is_array( $runtime ) && $this->parse_form_key( $key )['key'] ) {
				$this->schedule_presence_retry( $this->parse_form_key( $key )['key'], $runtime );
			}
		}
	}

	/** One request for one still-selected form; validation and mail are untouched. */
	public function retry_form_presence( $form_key, $token ) {
		$lock_key = 'siteassure_form_presence_lock_' . md5( $form_key );
		$lock = get_option( $lock_key, array() );
		if ( is_array( $lock ) && ! empty( $lock['at'] ) && $lock['at'] < time() - 120 ) { delete_option( $lock_key ); }
		$owner = array( 'at' => time(), 'owner' => wp_generate_password( 20, false, false ) );
		if ( ! add_option( $lock_key, $owner, '', false ) ) { return; }
		try { $this->process_presence_retry( $form_key, $token ); }
		finally { if ( get_option( $lock_key ) === $owner ) { delete_option( $lock_key ); } }
	}

	private function process_presence_retry( $form_key, $token ) {
		$parsed = $this->parse_form_key( $form_key );
		$runtime = $this->get_form_runtime( $form_key );
		if ( empty( $runtime['presence_retry_token'] ) || ! hash_equals( $runtime['presence_retry_token'], (string) $token )
			|| ! empty( $runtime['presence_retry_exhausted'] ) ) { return; }
		if ( ! empty( $runtime['presence_retry_at'] ) && $runtime['presence_retry_at'] > time() ) { return; }
		if ( ! $this->is_form_tracked( $parsed['provider'], $parsed['id'] ) ) {
			$this->cancel_presence_retry( $form_key, $runtime );
			unset( $runtime['presence_retry_token'], $runtime['presence_retry_at'] );
			$this->save_form_runtime( $form_key, $runtime );
			return;
		}
		$adapter = $this->get_adapter( $parsed['provider'] );
		if ( ! $adapter || ! $adapter->is_available() ) {
			$this->cancel_presence_retry( $form_key, $runtime );
			unset( $runtime['presence_retry_token'], $runtime['presence_retry_at'] );
			$this->save_form_runtime( $form_key, $runtime );
			return;
		}
		foreach ( $adapter->get_forms() as $form ) {
			if ( $form_key !== $form['key'] ) { continue; }
			$this->presence_retry_running = true;
			try {
				$this->presence_response_cache = array();
				$presence = $adapter->run_presence_check( $form );
				$current = $this->get_form_runtime( $form_key );
				// A scan or configuration change may have superseded this request.
				if ( empty( $current['presence_retry_token'] ) || ! hash_equals( $current['presence_retry_token'], (string) $token )
					|| absint( $current['presence_retry_attempt'] ) !== absint( $runtime['presence_retry_attempt'] ) ) { return; }
				if ( $presence['url'] !== $current['presence_url'] ) {
					$this->cancel_presence_retry( $form_key, $current );
					unset( $current['presence_retry_token'], $current['presence_retry_at'] );
					$this->save_form_runtime( $form_key, $current );
					return;
				}
				if ( empty( $presence['deferred'] ) ) {
					$current['presence_retry_attempt'] = absint( $current['presence_retry_attempt'] ) + 1;
				}
				$this->save_form_runtime( $form_key, $this->merge_presence_result( $form_key, $current, $presence ) );
				$this->cf7_forms_cache = null;
				do_action( 'siteassure_form_presence_updated' );
			} finally { $this->presence_retry_running = false; }
			return;
		}
		$this->cancel_presence_retry( $form_key, $runtime );
		unset( $runtime['presence_retry_token'], $runtime['presence_retry_at'] );
		$this->save_form_runtime( $form_key, $runtime );
	}

	/** Use recent evidence for this exact form and page. */
	private function matching_cloud_presence( $key, $runtime, $score = null ) {
		$rate_limited = 429 === absint( $runtime['presence_http_status'] ?? 0 );
		if ( ( $rate_limited || null === $score ) && ( ! $this->cloud || ! $this->cloud->is_reporting_active() ) ) { return null; }
		if ( null === $score ) {
			$score = $this->cloud->get_monitoring_score();
		}
		// A 429 describes the local request. The current cloud result can cover
		// that gap for one visibility interval, even if the cloud checked first.
		$since   = $rate_limited ? 0 : absint( $runtime['presence_failure_since'] ?? 0 );
		$max_age = 4 * HOUR_IN_SECONDS;
		if ( $rate_limited ) {
			$interval = $this->cloud->limit_value( 'form_visibility_interval_minutes', 360 );
			$max_age  = max( 5, $interval ) * MINUTE_IN_SECONDS;
		}
		$monitor_key = 'form-visibility:' . sanitize_key( str_replace( ':', '-', $key ) ) . ':' . substr( sha1( strtolower( $runtime['presence_url'] ) ), 0, 12 );
		foreach ( isset( $score['component_results'] ) ? (array) $score['component_results'] : array() as $component ) {
			$at = ! empty( $component['observed_at'] ) ? strtotime( $component['observed_at'] ) : 0;
			if ( isset( $component['monitor_key'], $component['status'] ) && $monitor_key === $component['monitor_key']
				&& in_array( $component['status'], array( 'passed', 'slow' ), true ) && $at > $since
				&& $at >= time() - $max_age && $at <= time() + 60 ) { return $component; }
		}
		return null;
	}

	private function apply_cloud_presence( $runtime, $component ) {
		$runtime['presence_status'] = 'info';
		$runtime['presence_local_access_blocked'] = true;
		$runtime['presence_cloud_authority'] = true;
		$runtime['presence_cloud_observed_at'] = $component['observed_at'];
		$runtime['presence_message'] = sprintf( /* translators: %s: local request error. */ __( 'Local verification could not complete (%s). A recent cloud check confirmed visibility on this form page.', 'site-assurance' ), rtrim( $runtime['presence_error_message'], '.' ) );
		return $runtime;
	}

	/** Refresh only inconclusive local requests when a signed cloud reply arrives. */
	public function reconcile_cloud_presence( $score ) {
		$changed = false;
		foreach ( (array) get_option( 'siteassure_form_runtime', array() ) as $key => $runtime ) {
			if ( ! is_array( $runtime ) || empty( $runtime['presence_failure_kind'] ) || empty( $runtime['presence_url'] ) ) { continue; }
			$parsed = $this->parse_form_key( $key );
			if ( ! $this->is_form_tracked( $parsed['provider'], $parsed['id'] ) ) { continue; }
			$component = $this->matching_cloud_presence( $parsed['key'], $runtime, $score );
			if ( ! $component ) {
				if ( empty( $runtime['presence_cloud_authority'] ) ) { continue; }
				// A failed or stale cloud observation no longer confirms visibility.
				$runtime['presence_cloud_authority'] = false;
				$runtime['presence_local_access_blocked'] = false;
				$runtime['presence_cloud_observed_at'] = '';
				$runtime['presence_status'] = ! empty( $runtime['presence_retry_exhausted'] ) ? 'warning' : 'info';
				$runtime['presence_message'] = ! empty( $runtime['presence_retry_exhausted'] )
					? sprintf( /* translators: %s: request error. */ __( 'Frontend presence remains unverified after three recovery attempts: %s. The form has not been confirmed missing.', 'site-assurance' ), $runtime['presence_error_message'] )
					: $this->presence_request_failure( $runtime['presence_url'], $runtime['presence_error_message'] )['message'];
			} else {
				if ( ! empty( $runtime['presence_cloud_authority'] ) && ! empty( $runtime['presence_cloud_observed_at'] ) && $runtime['presence_cloud_observed_at'] === $component['observed_at'] ) { continue; }
				$runtime = $this->apply_cloud_presence( $runtime, $component );
			}
			$this->save_form_runtime( $parsed['key'], $runtime );
			$changed = true;
		}
		if ( $changed ) { $this->cf7_forms_cache = null; do_action( 'siteassure_form_presence_updated' ); }
	}

	/**
	 * Import privacy-safe controlled cloud outcomes into each tracked form's
	 * local runtime record. These fields remain separate from local validation
	 * and provider handoff checks so the Forms screen can name its evidence.
	 *
	 * @param array $results Latest result per cloud form monitor.
	 * @return void
	 */
	public function reconcile_cloud_transactions( $results ) {
		$changed = false;
		$count   = 0;
		foreach ( (array) $results as $result ) {
			if ( ++$count > 100 || ! is_array( $result ) || empty( $result['form_key'] ) || empty( $result['run_id'] ) || empty( $result['completed_at'] ) ) {
				continue;
			}
			$parsed = $this->parse_form_key( sanitize_text_field( $result['form_key'] ) );
			if ( empty( $parsed['key'] ) || ! $this->is_form_tracked( $parsed['provider'], $parsed['id'] ) ) {
				continue;
			}
			$completed_at = sanitize_text_field( $result['completed_at'] );
			$completed_ts = strtotime( $completed_at . ( preg_match( '/(?:Z|[+-]\d\d:?\d\d)$/', $completed_at ) ? '' : ' UTC' ) );
			if ( ! $completed_ts || $completed_ts > time() + ( 5 * MINUTE_IN_SECONDS ) ) {
				continue;
			}
			$runtime     = $this->get_form_runtime( $parsed['key'] );
			$existing_ts = ! empty( $runtime['cloud_tested_at'] ) ? absint( get_gmt_from_date( $runtime['cloud_tested_at'], 'U' ) ) : 0;
			if ( $existing_ts > $completed_ts || ( $existing_ts === $completed_ts && isset( $runtime['cloud_test_run_id'] ) && $runtime['cloud_test_run_id'] === sanitize_text_field( $result['run_id'] ) ) ) {
				continue;
			}

			$runtime['cloud_test_run_id']          = substr( sanitize_text_field( $result['run_id'] ), 0, 190 );
			$runtime['cloud_test_validation_only']  = 'formidable' === $parsed['provider'] && ! empty( $result['validation_only'] );
			$runtime['cloud_test_status']          = $this->sanitize_cloud_transaction_value( isset( $result['status'] ) ? $result['status'] : '', array( 'passed', 'failed', 'timed_out' ) );
			$runtime['cloud_submission_status']    = $this->sanitize_cloud_transaction_value( isset( $result['submission_status'] ) ? $result['submission_status'] : '', array( 'pending', 'passed', 'failed' ) );
			$runtime['cloud_mail_handoff_status']  = $this->sanitize_cloud_transaction_value( isset( $result['mail_handoff_status'] ) ? $result['mail_handoff_status'] : '', array( 'pending', 'passed', 'failed', 'unknown' ) );
			$runtime['cloud_inbound_email_status'] = $this->sanitize_cloud_transaction_value( isset( $result['inbound_email_status'] ) ? $result['inbound_email_status'] : '', array( 'pending', 'received', 'missing' ) );
			$runtime['cloud_confirmation_status']  = $this->sanitize_cloud_transaction_value( isset( $result['confirmation_status'] ) ? $result['confirmation_status'] : '', array( 'not_required', 'pending_retry', 'confirmed_failed', 'recovered' ) );
			$runtime['cloud_test_trigger']         = $this->sanitize_cloud_transaction_value( isset( $result['trigger_type'] ) ? $result['trigger_type'] : '', array( 'manual', 'scheduled', 'retry', 'post_update' ) );
			$runtime['cloud_tested_at']            = get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $completed_ts ) );
			$this->save_form_runtime( $parsed['key'], $runtime );
			$changed = true;
		}
		if ( $changed ) {
			$this->cf7_forms_cache = null;
			do_action( 'siteassure_form_cloud_transaction_updated' );
		}
	}

	/**
	 * Convert the latest controlled cloud result into a display-safe health
	 * signal without replacing the provider's independent local result.
	 *
	 * @param array  $runtime Form runtime data.
	 * @param string $signal  submission or handoff.
	 * @return array
	 */
	public function get_cloud_transaction_signal( $runtime, $signal ) {
		$runtime = is_array( $runtime ) ? $runtime : array();
		if ( empty( $runtime['cloud_test_run_id'] ) || empty( $runtime['cloud_tested_at'] ) ) {
			return array( 'available' => false, 'status' => 'info', 'message' => '', 'detail' => '' );
		}
		$test_status  = sanitize_key( isset( $runtime['cloud_test_status'] ) ? $runtime['cloud_test_status'] : '' );
		$confirmation = sanitize_key( isset( $runtime['cloud_confirmation_status'] ) ? $runtime['cloud_confirmation_status'] : '' );
		$tested_at    = sanitize_text_field( $runtime['cloud_tested_at'] );
		$pending_retry = 'pending_retry' === $confirmation;

		if ( ! empty( $runtime['cloud_test_validation_only'] ) ) {
			$passed = 'passed' === $test_status;
			return array(
				'available' => 'submission' === $signal,
				'status'    => 'submission' === $signal ? ( $passed ? 'pass' : 'warning' ) : 'info',
				'message'   => 'submission' === $signal
					? ( $passed ? __( 'Formidable accepted the registration fields during the read-only check.', 'site-assurance' ) : __( 'The read-only registration field check needs attention.', 'site-assurance' ) )
					: __( 'Signup email delivery is checked separately.', 'site-assurance' ),
				'detail'    => sprintf( /* translators: %s: human-readable cloud test time. */ __( 'Registration field check · %s', 'site-assurance' ), SiteAssure_Utils::format_date( $tested_at ) ),
			);
		}

		if ( 'submission' === $signal ) {
			$outcome = sanitize_key( isset( $runtime['cloud_submission_status'] ) ? $runtime['cloud_submission_status'] : '' );
			if ( 'passed' === $outcome ) {
				$status  = 'pass';
				$message = __( 'The controlled cloud submission completed successfully.', 'site-assurance' );
			} elseif ( 'failed' === $outcome ) {
				$status  = $pending_retry ? 'warning' : 'critical';
				$message = $pending_retry ? __( 'The cloud submission needs a confirmation attempt before it is treated as failed.', 'site-assurance' ) : __( 'The controlled cloud submission did not complete successfully.', 'site-assurance' );
			} else {
				$status  = in_array( $test_status, array( 'failed', 'timed_out' ), true ) ? 'warning' : 'info';
				$message = __( 'The latest cloud test did not produce a conclusive submission result.', 'site-assurance' );
			}
		} else {
			$outcome = sanitize_key( isset( $runtime['cloud_mail_handoff_status'] ) ? $runtime['cloud_mail_handoff_status'] : '' );
			$receipt = sanitize_key( isset( $runtime['cloud_inbound_email_status'] ) ? $runtime['cloud_inbound_email_status'] : '' );
			if ( 'passed' === $outcome ) {
				$status = 'pass';
				$message = 'received' === $receipt
					? __( 'The cloud test confirmed the notification handoff and received the verification email.', 'site-assurance' )
					: __( 'The cloud test confirmed the notification handoff.', 'site-assurance' );
			} elseif ( 'failed' === $outcome ) {
				$status  = $pending_retry ? 'warning' : 'critical';
				$message = $pending_retry ? __( 'The notification handoff needs a confirmation attempt before it is treated as failed.', 'site-assurance' ) : __( 'The cloud test did not confirm the notification handoff.', 'site-assurance' );
			} else {
				$status  = in_array( $test_status, array( 'failed', 'timed_out' ), true ) ? 'warning' : 'info';
				$message = __( 'The latest cloud test did not produce a conclusive notification handoff result.', 'site-assurance' );
			}
		}

		return array(
			'available' => true,
			'status'    => $status,
			'message'   => $message,
			'detail'    => sprintf( /* translators: %s: human-readable cloud test time. */ __( 'Cloud test · %s', 'site-assurance' ), SiteAssure_Utils::format_date( $tested_at ) ),
		);
	}

	/**
	 * Prefer a successful controlled cloud handoff when the provider's local
	 * handoff check is unavailable. A cloud failure never replaces independent
	 * local evidence; only the stronger successful result fills a local gap.
	 *
	 * @param array $runtime Form runtime data.
	 * @param bool  $local_supported Whether the provider exposes a local check.
	 * @param bool  $transaction_supported Whether a controlled test is eligible.
	 * @return array
	 */
	private function get_effective_notification_signal( $runtime, $local_supported, $transaction_supported ) {
		$runtime       = is_array( $runtime ) ? $runtime : array();
		$local_status  = isset( $runtime['notification_status'] ) ? sanitize_key( $runtime['notification_status'] ) : 'unknown';
		$local_message = isset( $runtime['notification_message'] ) ? sanitize_text_field( $runtime['notification_message'] ) : '';
		$local_checked = ! empty( $runtime['last_notification_check_at'] ) ? sanitize_text_field( $runtime['last_notification_check_at'] ) : '';
		$cloud         = $this->get_cloud_transaction_signal( $runtime, 'handoff' );

		if ( ! empty( $cloud['available'] ) && 'pass' === $cloud['status']
			&& ( ! $local_supported || in_array( $local_status, array( 'unknown', 'info', 'limited' ), true ) ) ) {
			return array(
				'available'  => true,
				'status'     => 'pass',
				'message'    => $cloud['message'],
				'checked_at' => ! empty( $runtime['cloud_tested_at'] ) ? sanitize_text_field( $runtime['cloud_tested_at'] ) : $local_checked,
				'source'     => 'cloud',
			);
		}

		if ( $local_supported ) {
			return array( 'available' => true, 'status' => $local_status, 'message' => $local_message, 'checked_at' => $local_checked, 'source' => 'local' );
		}
		if ( $transaction_supported && ! empty( $cloud['available'] ) ) {
			return array(
				'available'  => true,
				'status'     => $cloud['status'],
				'message'    => $cloud['message'],
				'checked_at' => ! empty( $runtime['cloud_tested_at'] ) ? sanitize_text_field( $runtime['cloud_tested_at'] ) : '',
				'source'     => 'cloud',
			);
		}

		return array( 'available' => false, 'status' => $local_status, 'message' => $local_message, 'checked_at' => $local_checked, 'source' => 'none' );
	}

	/** Allow only documented cloud transaction status values. */
	private function sanitize_cloud_transaction_value( $value, $allowed ) {
		$value = sanitize_key( $value );
		return in_array( $value, $allowed, true ) ? $value : '';
	}

	/** Reclassify legacy DNS failures and start their recovery without a full scan. */
	public function upgrade_form_presence_retries() {
		$changed = false;
		foreach ( (array) get_option( 'siteassure_form_runtime', array() ) as $key => $runtime ) {
			if ( ! is_array( $runtime ) || empty( $runtime['presence_url'] ) || ! empty( $runtime['presence_retry_token'] )
				|| ! preg_match( '/cURL error\s+\d+|could not resolve|timed? out/i', isset( $runtime['presence_message'] ) ? $runtime['presence_message'] : '' ) ) { continue; }
			$parsed = $this->parse_form_key( $key );
			if ( ! $this->is_form_tracked( $parsed['provider'], $parsed['id'] ) ) { continue; }
			$since = ! empty( $runtime['last_presence_check_at'] ) ? get_gmt_from_date( $runtime['last_presence_check_at'], 'U' ) : time();
			$presence = $this->presence_request_failure( $runtime['presence_url'], new WP_Error( 'http_request_failed', $runtime['presence_message'] ) );
			$runtime = $this->merge_presence_result( $parsed['key'], $runtime, $presence );
			$runtime['presence_failure_since'] = absint( $since );
			$component = $this->matching_cloud_presence( $parsed['key'], $runtime );
			if ( $component ) { $runtime = $this->apply_cloud_presence( $runtime, $component ); }
			$this->save_form_runtime( $parsed['key'], $runtime );
			$changed = true;
		}
		if ( $changed ) { $this->cf7_forms_cache = null; do_action( 'siteassure_form_presence_updated' ); }
	}

	/**
	 * Convert a loopback-only access denial into diagnostic evidence when the
	 * exact independent cloud form monitor recently confirmed visibility.
	 *
	 * @param string $form_key Provider-qualified form key.
	 * @param string $url Public form URL.
	 * @param int    $http_code Local HTTP response code.
	 * @return array|null
	 */
	public function cloud_authoritative_presence_result( $form_key, $url, $http_code ) {
		$http_code = absint( $http_code );
		if ( ! in_array( $http_code, array( 401, 403 ), true ) || ! $this->cloud || ! $this->cloud->is_reporting_active() ) {
			return null;
		}

		$form_key = $this->parse_form_key( $form_key )['key'];
		$url      = SiteAssure_Utils::sanitize_monitor_url( $url );
		if ( ! $form_key || ! $url ) {
			return null;
		}

		$monitor_key = 'form-visibility:' . sanitize_key( str_replace( ':', '-', $form_key ) ) . ':' . substr( sha1( strtolower( $url ) ), 0, 12 );
		$score       = $this->cloud->get_monitoring_score();
		foreach ( isset( $score['component_results'] ) ? (array) $score['component_results'] : array() as $component ) {
			if ( ! is_array( $component ) || $monitor_key !== ( isset( $component['monitor_key'] ) ? $component['monitor_key'] : '' ) ) {
				continue;
			}
			$status      = sanitize_key( isset( $component['status'] ) ? $component['status'] : '' );
			$observed_at = ! empty( $component['observed_at'] ) ? strtotime( $component['observed_at'] ) : 0;
			if ( ! in_array( $status, array( 'passed', 'slow' ), true ) || ! $observed_at || $observed_at < time() - ( 4 * HOUR_IN_SECONDS ) ) {
				return null;
			}

			return array(
				'status'                  => 'info',
				'message'                 => sprintf(
					/* translators: %d: HTTP response code. */
					__( 'The server blocked this local verification with HTTP %d. The matching cloud browser monitor recently confirmed that the form is visible, so this local result does not lower the assurance score.', 'site-assurance' ),
					$http_code
				),
				'url'                     => $url,
				'body'                    => '',
				'http'                    => $http_code,
				'local_access_blocked'    => true,
				'cloud_public_authority'  => true,
				'cloud_visibility_passed' => true,
				'cloud_monitor_key'       => $monitor_key,
				'cloud_observed_at'       => sanitize_text_field( $component['observed_at'] ),
			);
		}

		return null;
	}

	/**
	 * Passively record a real Contact Form 7 submission outcome.
	 *
	 * @param WPCF7_ContactForm $contact_form Contact Form 7 form.
	 * @param array              $result Submission result.
	 * @return void
	 */
	public function record_cf7_submission_result( $result, $submission ) {
		if ( ! is_array( $result ) || ! is_object( $submission ) || ! method_exists( $submission, 'get_contact_form' ) ) {
			return $result;
		}

		$contact_form = $submission->get_contact_form();
		if ( ! is_object( $contact_form ) || ! method_exists( $contact_form, 'id' ) ) {
			return $result;
		}

		$form_id = absint( $contact_form->id() );
		$status  = isset( $result['status'] ) ? sanitize_key( $result['status'] ) : 'unknown';
		$message = isset( $result['message'] ) ? sanitize_text_field( wp_strip_all_tags( $result['message'] ) ) : '';
		if ( $this->is_cloud_cf7_test_running() && $form_id === absint( $this->cloud_form_test_context['form_id'] ) ) {
			$this->cloud_form_test_context['response_code']    = $status;
			$this->cloud_form_test_context['response_message'] = in_array( $status, array( 'mail_sent', 'submitted', 'success' ), true )
				? $this->append_provider_suppression_message( $message ) : $message;
			$this->cloud_form_test_context['submission_status'] = in_array( $status, array( 'mail_sent', 'submitted', 'success' ), true ) ? 'passed' : 'failed';
			$this->cloud_form_test_context['provider_result_observed_at'] = gmdate( 'Y-m-d\TH:i:s.000\Z' );
			return $result;
		}

		if ( $this->synthetic_test_running || ! $form_id || ! $this->is_cf7_form_tracked( $form_id ) ) {
			return $result;
		}

		$title = method_exists( $contact_form, 'title' ) ? $contact_form->title() : get_the_title( $form_id );
		$this->complete_real_form_request( 'cf7', $form_id, $title, $status, $message );
		return $result;
	}

	/**
	 * Record a successful WordPress mail handoff without retaining message data.
	 *
	 * @param array $mail_data WordPress mail data.
	 * @return void
	 */
	/** Observe IDs only; provider settings and recipient values are returned unchanged. */
	public function observe_ninja_mail_action( $settings, $form_id ) {
		$this->mail_action_context = array();
		if ( is_array( $settings ) && 'email' === ( $settings['type'] ?? '' ) ) {
			$this->mail_action_context = array( 'provider' => 'ninjaforms', 'form_id' => (string) absint( $form_id ), 'form_key' => 'ninjaforms:' . absint( $form_id ), 'action_id' => (string) absint( $settings['id'] ?? 0 ) );
		}
		return $settings;
	}
	public function clear_mail_action_context() { $this->mail_action_context = array(); }
	private function observed_mail_context() {
		$hint = array_merge( (array) $this->real_form_context, (array) $this->provider_mail_context, $this->mail_action_context );
		return class_exists( 'SiteAssure_Mail_Assurance' ) ? SiteAssure_Mail_Assurance::context( $hint ) : array();
	}

	public function record_mail_success( $mail_data ) {
		if ( $this->is_cloud_form_test_running() ) {
			$this->capture_authorized_mail_diagnostics( is_array( $mail_data ) ? $mail_data : array() );
			++$this->cloud_form_test_context['mail_successes'];
			$this->cloud_form_test_context['mail_observed_at'] = gmdate( 'Y-m-d\TH:i:s.000\Z' );
			return;
		}
		if ( $this->synthetic_test_running || ! empty( $GLOBALS['siteassure_internal_mail_running'] ) ) {
			return;
		}

		$mail_context = $this->observed_mail_context();
		if ( ! empty( $this->real_form_context ) ) {
			++$this->real_form_context['mail_successes'];
			$form_runtime = $this->get_form_runtime( $this->real_form_context['form_key'] );
			$form_runtime['last_mail_handoff_at']   = SiteAssure_Utils::now_mysql();
			$form_runtime['last_real_mail_status']  = 'pass';
			$form_runtime['last_real_mail_message'] = __( 'WordPress accepted a notification while this real form submission was being processed.', 'site-assurance' );
			$this->save_form_runtime( $this->real_form_context['form_key'], $form_runtime );
		}
		if ( ! empty( $this->provider_mail_context['form_key'] ) ) {
			$provider_runtime = $this->get_form_runtime( $this->provider_mail_context['form_key'] );
			$provider_runtime['last_mail_handoff_at']   = SiteAssure_Utils::now_mysql();
			$provider_runtime['last_real_mail_status']  = 'pass';
			$provider_runtime['last_real_mail_message'] = __( 'WordPress accepted this form notification for processing.', 'site-assurance' );
			$this->save_form_runtime( $this->provider_mail_context['form_key'], $provider_runtime );
			$this->provider_mail_context = array();
		}

		if ( class_exists( 'SiteAssure_Mail_Assurance' ) ) {
			SiteAssure_Mail_Assurance::success( $mail_context );
			$this->increment_daily_metric( 'siteassure_mail_daily_counts', 'success' );
			return;
		}
		$runtime  = $this->get_mail_runtime();
		$previous = $runtime['last_status'];
		$runtime['last_success_at']     = SiteAssure_Utils::now_mysql();
		$runtime['last_success_source'] = 'website';
		$runtime['last_status']         = 'pass';
		$runtime['last_error']          = '';
		SiteAssure_Utils::clear_local_mail_alert_throttle();
		$runtime['success_count']   = absint( $runtime['success_count'] ) + 1;
		$this->increment_daily_metric( 'siteassure_mail_daily_counts', 'success' );
		update_option( 'siteassure_mail_runtime', $runtime, false );

		if ( 'critical' === $previous ) {
			SiteAssure_Utils::schedule_mail_recovery_check();
			$this->logger->log_event(
				'wordpress_mail_recovered',
				'pass',
				__( 'WordPress mail processing recovered', 'site-assurance' ),
				__( 'WordPress successfully processed a message after the most recent recorded mail failure.', 'site-assurance' ),
				array( 'area' => 'forms' )
			);
		}
	}

	/**
	 * Record a WordPress mail failure without retaining recipients or content.
	 *
	 * @param WP_Error $error Mail error.
	 * @return void
	 */
	public function record_mail_failure( $error ) {
		if ( $this->is_cloud_form_test_running() ) {
			$error_data = is_wp_error( $error ) ? $error->get_error_data() : array();
			$this->capture_authorized_mail_diagnostics( is_array( $error_data ) ? $error_data : array() );
			++$this->cloud_form_test_context['mail_failures'];
			$this->cloud_form_test_context['last_mail_error'] = is_wp_error( $error ) ? SiteAssure_Utils::sanitize_mail_error( $error->get_error_message() ) : __( 'WordPress reported an unknown mail-processing error.', 'site-assurance' );
			$this->cloud_form_test_context['mail_observed_at'] = gmdate( 'Y-m-d\TH:i:s.000\Z' );
			return;
		}
		if ( $this->synthetic_test_running || ! empty( $GLOBALS['siteassure_internal_mail_running'] ) ) {
			return;
		}

		$message = is_wp_error( $error ) ? $error->get_error_message() : __( 'WordPress reported an unknown mail-processing error.', 'site-assurance' );
		$message = SiteAssure_Utils::sanitize_mail_error( $message );
		$mail_context = $this->observed_mail_context();
		$failure = class_exists( 'SiteAssure_Mail_Assurance' ) ? SiteAssure_Mail_Assurance::failure( $message, $mail_context ) : null;
		$content_rejected = $failure && 'content_rejected' === $failure['category'];
		if ( ! empty( $this->real_form_context ) ) {
			++$this->real_form_context['mail_failures'];
			$this->real_form_context['last_error'] = $message;
			if ( $content_rejected ) { $this->real_form_context['content_rejections'] = absint( $this->real_form_context['content_rejections'] ?? 0 ) + 1; }
			$form_runtime = $this->get_form_runtime( $this->real_form_context['form_key'] );
			$form_runtime['last_real_mail_status']  = $content_rejected ? $failure['severity'] : 'critical';
			$form_runtime['last_real_mail_failure_revision'] = $failure['revision'] ?? '';
			$form_runtime['last_real_mail_message'] = $message;
			$this->save_form_runtime( $this->real_form_context['form_key'], $form_runtime );
		}
		if ( ! empty( $this->provider_mail_context['form_key'] ) ) {
			$provider_runtime = $this->get_form_runtime( $this->provider_mail_context['form_key'] );
			$provider_runtime['last_real_mail_status']  = $content_rejected ? $failure['severity'] : 'critical';
			$provider_runtime['last_real_mail_failure_revision'] = $failure['revision'] ?? '';
			if ( $content_rejected ) { $provider_runtime['last_status'] = 'content_rejected'; }
			$provider_runtime['last_real_mail_message'] = $message;
			$provider_runtime['last_failure_at']        = SiteAssure_Utils::now_mysql();
			$this->save_form_runtime( $this->provider_mail_context['form_key'], $provider_runtime );
			$this->provider_mail_context = array();
		}
		if ( class_exists( 'SiteAssure_Mail_Assurance' ) ) {
			$this->increment_daily_metric( 'siteassure_mail_daily_counts', $content_rejected ? 'content_rejected' : 'failure' );
			$this->logger->log_event( 'wordpress_mail_failed', $failure['severity'], __( 'WordPress email attempt failed', 'site-assurance' ), $failure['error'],
				array( 'area' => 'forms', 'mail_failure' => SiteAssure_Mail_Assurance::safe_failure( $failure ) ), SiteAssure_Utils::fingerprint( array( 'wp-mail-failed', $failure['id'], gmdate( 'Y-m-d-H' ) ) ) );
			return;
		}
		$runtime = $this->get_mail_runtime();
		$runtime['last_failure_at']     = SiteAssure_Utils::now_mysql();
		$runtime['last_failure_timestamp'] = time();
		$runtime['last_failure_source'] = 'website';
		$runtime['last_status']         = 'critical';
		$runtime['last_error']          = $message;
		$runtime['failure_count']   = absint( $runtime['failure_count'] ) + 1;
		$this->increment_daily_metric( 'siteassure_mail_daily_counts', 'failure' );
		update_option( 'siteassure_mail_runtime', $runtime, false );

		$this->logger->log_event(
			'wordpress_mail_failed',
			'critical',
			__( 'WordPress mail processing failed', 'site-assurance' ),
			$message,
			array( 'area' => 'forms' ),
			SiteAssure_Utils::fingerprint( array( 'wp-mail-failed', $message, gmdate( 'Y-m-d-H' ) ) )
		);
	}


	/**
	 * Return the effective no-submission threshold for one form.
	 *
	 * A form can inherit the sitewide default or use a local override. Returning
	 * zero disables inactivity monitoring for that form without disabling its
	 * other assurance checks.
	 *
	 * @param string $form_key Provider-qualified form key.
	 * @return int
	 */
	public function get_inactivity_days( $form_key ) {
		$settings  = SiteAssure_Utils::get_settings();
		$global    = isset( $settings['form_inactivity_days_global'] ) ? absint( $settings['form_inactivity_days_global'] ) : 7;
		$global    = in_array( $global, array( 0, 3, 7, 14, 30 ), true ) ? $global : 7;
		$overrides = isset( $settings['form_inactivity_overrides'] ) && is_array( $settings['form_inactivity_overrides'] ) ? $settings['form_inactivity_overrides'] : array();
		$key       = $this->parse_form_key( $form_key )['key'];
		if ( $key && array_key_exists( $key, $overrides ) ) {
			$value = $overrides[ $key ];
			if ( 'inherit' !== $value && in_array( absint( $value ), array( 0, 3, 7, 14, 30 ), true ) ) {
				return absint( $value );
			}
		}
		return $global;
	}

	/**
	 * Return a saved per-form threshold override or "inherit".
	 *
	 * @param string $form_key Provider-qualified form key.
	 * @return string
	 */
	public function get_inactivity_override( $form_key ) {
		$settings  = SiteAssure_Utils::get_settings();
		$overrides = isset( $settings['form_inactivity_overrides'] ) && is_array( $settings['form_inactivity_overrides'] ) ? $settings['form_inactivity_overrides'] : array();
		$key       = $this->parse_form_key( $form_key )['key'];
		if ( ! $key || ! array_key_exists( $key, $overrides ) ) {
			return 'inherit';
		}
		$value = $overrides[ $key ];
		return 'inherit' === $value ? 'inherit' : (string) absint( $value );
	}

	/**
	 * Count successful real submissions for one tracked form over a period.
	 *
	 * @param string $form_key Provider-qualified form key.
	 * @param int    $days Number of days.
	 * @return int
	 */
	public function get_form_success_count( $form_key, $days = 30 ) {
		$key    = $this->parse_form_key( $form_key )['key'];
		$days   = max( 1, min( 90, absint( $days ) ) );
		$data   = (array) get_option( 'siteassure_submission_daily_counts', array() );
		$cutoff = strtotime( wp_date( 'Y-m-d', strtotime( '-' . ( $days - 1 ) . ' days', current_time( 'timestamp' ) ) ) . ' 00:00:00' );
		$count  = 0;
		foreach ( $data as $date => $buckets ) {
			if ( strtotime( $date . ' 00:00:00' ) < $cutoff || ! is_array( $buckets ) ) {
				continue;
			}
			$count += isset( $buckets['success'][ $key ] ) ? absint( $buckets['success'][ $key ] ) : 0;
		}
		return $count;
	}

	/**
	 * Return privacy-minimized cloud monitor metadata for tracked forms.
	 *
	 * @return array
	 */
	public function get_cloud_form_monitors() {
		$monitors = array();
		foreach ( $this->get_forms() as $form ) {
			if ( empty( $form['tracked'] ) || empty( $form['key'] ) ) {
				continue;
			}
			$key     = sanitize_text_field( $form['key'] );
			$runtime = isset( $form['runtime'] ) && is_array( $form['runtime'] ) ? $form['runtime'] : $this->get_form_runtime( $key );
			$capabilities = isset( $form['capabilities'] ) && is_array( $form['capabilities'] ) ? $form['capabilities'] : array();
			$notification = $this->get_effective_notification_signal(
				$runtime,
				! empty( $capabilities['notification_handoff'] ),
				! empty( $form['transaction_supported'] )
			);
			$days    = $this->get_inactivity_days( $key );
			$provider_map = array(
				'cf7'          => 'contact_form_7',
				'wpforms'      => 'wpforms',
				'gravityforms' => 'gravity_forms',
				'formidable'    => 'formidable_forms',
				'elementor'     => 'elementor_forms',
				'divi'          => 'divi_forms',
				'ninjaforms'    => 'ninja_forms',
			);
			$provider = isset( $provider_map[ $form['provider'] ] ) ? $provider_map[ $form['provider'] ] : '';
			if ( ! $provider ) {
				continue;
			}
			$monitors[] = array(
				'monitor_key'        => 'form-inactivity:' . $key,
				'form_key'           => $key,
				'provider'           => $provider,
				'form_id'            => sanitize_text_field( (string) $form['id'] ),
				'name'               => sanitize_text_field( $form['title'] ),
				'lifecycle_status'   => isset( $form['lifecycle_status'] ) ? $form['lifecycle_status'] : 'active',
				'last_known_url'     => isset( $form['last_known_url'] ) ? $form['last_known_url'] : '',
				'transaction_eligible' => ! empty( $form['transaction_supported'] ),
				'transaction_reason' => isset( $form['transaction_reason'] ) ? $form['transaction_reason'] : '',
				'monitoring_enabled' => $days > 0,
				'inactivity_days'    => $days,
				'first_success_at'   => ! empty( $runtime['first_success_at'] ) ? $runtime['first_success_at'] : ( ! empty( $runtime['last_success_at'] ) ? $runtime['last_success_at'] : '' ),
				'last_submission_at' => ! empty( $runtime['last_submission_at'] ) ? $runtime['last_submission_at'] : '',
				'last_success_at'            => ! empty( $runtime['last_success_at'] ) ? $runtime['last_success_at'] : '',
				'validation_status'          => isset( $runtime['validation_status'] ) ? sanitize_key( $runtime['validation_status'] ) : 'unknown',
				'validation_message'         => isset( $runtime['validation_message'] ) ? sanitize_text_field( $runtime['validation_message'] ) : '',
				'last_validation_check_at'   => ! empty( $runtime['last_validation_check_at'] ) ? $runtime['last_validation_check_at'] : '',
				'notification_status'        => $notification['status'],
				'notification_message'       => sanitize_text_field( $notification['message'] ),
				'last_notification_check_at' => $notification['checked_at'],
				'submission_count_30d'       => $this->get_form_success_count( $key, 30 ),
			);
		}
		return $monitors;
	}

	/**
	 * Return the configured no-submission status for a tracked form.
	 *
	 * Inactivity monitoring begins only after at least one successful real
	 * submission has been observed. This avoids treating a newly installed or
	 * naturally low-volume form as broken.
	 *
	 * @param string|int $form_id Provider-qualified key or legacy numeric CF7 ID.
	 * @param array|null $runtime Optional runtime.
	 * @return array
	 */
	public function get_inactivity_status( $form_id, $runtime = null ) {
		$key  = $this->parse_form_key( $form_id )['key'];
		$days = $this->get_inactivity_days( $key );
		if ( ! $days ) {
			return array( 'status' => 'info', 'days' => 0, 'message' => __( 'No-submission alerts are disabled.', 'site-assurance' ), 'elapsed_days' => 0 );
		}
		$runtime = is_array( $runtime ) ? $runtime : $this->get_form_runtime( $key );
		if ( empty( $runtime['last_success_at'] ) ) {
			return array( 'status' => 'info', 'days' => $days, 'message' => __( 'Waiting for the first successful real submission before inactivity monitoring begins.', 'site-assurance' ), 'elapsed_days' => 0 );
		}
		$last    = mysql2date( 'U', $runtime['last_success_at'], false );
		$settings = SiteAssure_Utils::get_settings();
		$resets = isset( $settings['form_inactivity_resets'] ) && is_array( $settings['form_inactivity_resets'] ) ? $settings['form_inactivity_resets'] : array();
		$reset_at = isset( $resets[ $key ] ) ? sanitize_text_field( $resets[ $key ] ) : '';
		$reset_timestamp = $reset_at && strtotime( $reset_at ) ? strtotime( $reset_at ) : 0;
		$reset_local = $reset_timestamp ? mysql2date( 'U', get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $reset_timestamp ) ), false ) : 0;
		$reset_active = $reset_local && $reset_local > $last;
		if ( $reset_active ) {
			$last = $reset_local;
		}
		$elapsed = $last ? max( 0, (int) floor( ( current_time( 'timestamp' ) - $last ) / DAY_IN_SECONDS ) ) : 0;
		if ( $elapsed >= $days ) {
			return array(
				'status'       => 'warning',
				'days'         => $days,
				'elapsed_days' => $elapsed,
				'message'      => sprintf( /* translators: %1$d: days since the last successful submission, %2$d: configured threshold in days. */ __( 'No successful real submission has been observed for %1$d days; the configured threshold is %2$d days.', 'site-assurance' ), $elapsed, $days ),
			);
		}
		return array(
			'status'       => 'pass',
			'days'         => $days,
			'elapsed_days' => $elapsed,
			'message'      => $reset_active
				? sprintf( /* translators: %d: number of days. */ __( 'The no-submission reminder was restarted; it will return after %d days without a successful real submission.', 'site-assurance' ), $days )
				: sprintf( /* translators: %d: number of days. */ __( 'The most recent successful real submission is within the configured %d-day period.', 'site-assurance' ), $days ),
		);
	}

	/**
	 * Return privacy-minimized form and WordPress mail metrics for a period.
	 *
	 * @param int $days Number of days.
	 * @return array
	 */
	public function get_period_metrics( $days = 7 ) {
		$days   = max( 1, min( 90, absint( $days ) ) );
		$result = array(
			'form_successes' => 0,
			'form_failures'  => 0,
			'mail_successes' => 0,
			'mail_failures'  => 0,
		);
		$form_data = (array) get_option( 'siteassure_submission_daily_counts', array() );
		$mail_data = (array) get_option( 'siteassure_mail_daily_counts', array() );
		$cutoff_day = wp_date( 'Y-m-d', strtotime( '-' . ( $days - 1 ) . ' days', current_time( 'timestamp' ) ) );
		$cutoff     = strtotime( $cutoff_day . ' 00:00:00' );
		foreach ( $form_data as $date => $buckets ) {
			if ( strtotime( $date . ' 00:00:00' ) < $cutoff || ! is_array( $buckets ) ) {
				continue;
			}
			$result['form_successes'] += isset( $buckets['success'] ) ? array_sum( array_map( 'absint', (array) $buckets['success'] ) ) : 0;
			$result['form_failures']  += isset( $buckets['failure'] ) ? array_sum( array_map( 'absint', (array) $buckets['failure'] ) ) : 0;
		}
		foreach ( $mail_data as $date => $buckets ) {
			if ( strtotime( $date . ' 00:00:00' ) < $cutoff || ! is_array( $buckets ) ) {
				continue;
			}
			$result['mail_successes'] += isset( $buckets['success'] ) ? absint( $buckets['success'] ) : 0;
			$result['mail_failures']  += isset( $buckets['failure'] ) ? absint( $buckets['failure'] ) : 0;
		}
		return $result;
	}

	/**
	 * Increment a privacy-minimized daily operational counter.
	 *
	 * @param string $option Option name.
	 * @param string $bucket Metric bucket.
	 * @param int    $form_id Optional form ID.
	 * @return void
	 */
	public function increment_daily_metric( $option, $bucket, $form_key = '' ) {
		$option = sanitize_key( $option );
		$bucket = sanitize_key( $bucket );
		$date   = current_time( 'Y-m-d' );
		$data   = get_option( $option, array() );
		$data   = is_array( $data ) ? $data : array();
		$data[ $date ] = isset( $data[ $date ] ) && is_array( $data[ $date ] ) ? $data[ $date ] : array();

		if ( '' !== (string) $form_key ) {
			$key = $this->parse_form_key( $form_key )['key'];
			$data[ $date ][ $bucket ] = isset( $data[ $date ][ $bucket ] ) && is_array( $data[ $date ][ $bucket ] ) ? $data[ $date ][ $bucket ] : array();
			$data[ $date ][ $bucket ][ $key ] = isset( $data[ $date ][ $bucket ][ $key ] ) ? absint( $data[ $date ][ $bucket ][ $key ] ) + 1 : 1;
		} else {
			$data[ $date ][ $bucket ] = isset( $data[ $date ][ $bucket ] ) ? absint( $data[ $date ][ $bucket ] ) + 1 : 1;
		}

		$cutoff_day = wp_date( 'Y-m-d', strtotime( '-90 days', current_time( 'timestamp' ) ) );
		$cutoff     = strtotime( $cutoff_day . ' 00:00:00' );
		foreach ( array_keys( $data ) as $stored_date ) {
			if ( strtotime( $stored_date . ' 00:00:00' ) < $cutoff ) {
				unset( $data[ $stored_date ] );
			}
		}
		update_option( $option, $data, false );
		if ( class_exists( 'SiteAssure_Daily_Metrics' ) && in_array( $bucket, array( 'success', 'failure' ), true ) ) {
			$metric = 'siteassure_submission_daily_counts' === $option ? ( 'success' === $bucket ? 'form_successes' : 'form_failures' )
				: ( 'siteassure_mail_daily_counts' === $option ? ( 'success' === $bucket ? 'mail_successes' : 'mail_failures' ) : '' );
			if ( $metric ) SiteAssure_Daily_Metrics::increment( $metric, '' !== (string) $form_key ? $this->parse_form_key( $form_key )['key'] : '' );
		}
	}

	/**
	 * Run automatic local engine and frontend-presence checks for tracked CF7 forms.
	 *
	 * @param string $source Trigger source.
	 * @param bool   $force Reserved for future throttling.
	 * @return array
	 */
	public function run_cf7_assurance( $source = 'scan', $force = false ) {
		$results = array();
		if ( ! $this->supports_cf7() ) {
			return $results;
		}

		foreach ( $this->get_cf7_forms() as $form ) {
			if ( empty( $form['tracked'] ) ) {
				continue;
			}

			$now          = SiteAssure_Utils::now_mysql();
			$validation   = $this->run_cf7_validation_check( $form );
			$notification = $this->run_cf7_notification_handoff_check( $form );
			$presence     = $this->run_cf7_presence_check( $form );
			$challenge    = $this->inspect_form_challenge_frontend( $form, isset( $presence['body'] ) ? $presence['body'] : '' );
			$runtime      = $this->get_form_runtime( $form['id'] );
			$runtime['last_validation_check_at']   = $now;
			$runtime['validation_status']          = $validation['status'];
			$runtime['validation_message']         = $validation['message'];
			$runtime['last_notification_check_at'] = $now;
			$runtime['notification_status']        = $notification['status'];
			$runtime['notification_message']       = $notification['message'];
			$runtime['notification_reason']        = isset( $notification['reason'] ) ? sanitize_key( $notification['reason'] ) : '';
			$runtime['notification_count']         = isset( $notification['count'] ) ? absint( $notification['count'] ) : 0;
			$runtime = $this->merge_presence_result( $form['key'], $runtime, $presence, $now );
			$runtime['last_challenge_check_at']    = $now;
			$runtime['challenge_status']           = isset( $form['challenge']['status'] ) ? sanitize_key( $form['challenge']['status'] ) : 'unknown';
			$runtime['challenge_message']          = isset( $form['challenge']['message'] ) ? sanitize_text_field( $form['challenge']['message'] ) : __( 'Challenge protection configuration could not be determined.', 'site-assurance' );
			$runtime['challenge_frontend_status']  = $challenge['status'];
			$runtime['challenge_frontend_message'] = $challenge['message'];
			$this->save_form_runtime( $form['id'], $runtime );

			$results[ $form['id'] ] = array(
				'title'        => $form['title'],
				'validation'   => $validation,
				'notification' => $notification,
				'presence'     => $presence,
			);
		}

		$this->cf7_forms_cache = null;

		if ( 'change' === $source && $results ) {
			$failed = array_filter(
				$results,
				function ( $result ) {
					return in_array( $result['validation']['status'], array( 'warning', 'critical' ), true )
						|| in_array( $result['notification']['status'], array( 'warning', 'critical' ), true )
						|| in_array( $result['presence']['status'], array( 'warning', 'critical' ), true );
				}
			);
			$this->logger->log_event(
				'post_change_form_assurance',
				$failed ? 'warning' : 'pass',
				$failed ? __( 'Post-change form assurance needs review', 'site-assurance' ) : __( 'Post-change form assurance passed', 'site-assurance' ),
				$failed
					? sprintf( /* translators: %d: form count. */ _n( '%d tracked form needs review after a site change.', '%d tracked forms need review after a site change.', count( $failed ), 'site-assurance' ), count( $failed ) )
					: sprintf( /* translators: %d: form count. */ _n( '%d tracked form passed validation, notification handoff, and presence checks.', '%d tracked forms passed validation, notification handoff, and presence checks.', count( $results ), 'site-assurance' ), count( $results ) ),
				array( 'area' => 'forms', 'source' => $source )
			);
		}

		return $results;
	}

	/**
	 * Schedule one consolidated form check after a form, plugin, or theme change.
	 *
	 * @return void
	 */
	public function schedule_change_triggered_assurance() {
		if ( ! wp_next_scheduled( 'siteassure_run_form_assurance' ) ) {
			wp_schedule_single_event( time() + 75, 'siteassure_run_form_assurance' );
		}
	}

	/**
	 * Schedule form assurance after plugin or theme upgrader operations.
	 *
	 * @param WP_Upgrader $upgrader Upgrader.
	 * @param array       $options Upgrade options.
	 * @return void
	 */
	public function schedule_after_upgrade( $upgrader, $options ) {
		$type = isset( $options['type'] ) ? sanitize_key( $options['type'] ) : '';
		if ( in_array( $type, array( 'plugin', 'theme' ), true ) ) {
			$this->schedule_change_triggered_assurance();
		}
	}

	/**
	 * Execute the scheduled post-change assurance pass.
	 *
	 * @return void
	 */
	public function run_change_triggered_assurance() {
		$this->run_local_assurance( 'change', true );
	}

	/**
	 * Legacy daily-scan hook retained for upgrade compatibility.
	 *
	 * Email-delivery backup checks are now issued adaptively by the connected
	 * cloud service through signed heartbeats. A local message sent to an
	 * administrator cannot prove that a missing message was noticed.
	 *
	 * @return void
	 */
	public function maybe_send_weekly_heartbeat() {
		return;
	}

	/**
	 * Run one isolated Contact Form 7 validation check without sending mail or
	 * executing before-send integrations.
	 *
	 * @param array $form_data Form inventory row.
	 * @return array
	 */
	private function run_cf7_validation_check( $form_data ) {
		if ( ! class_exists( 'WPCF7_ContactForm' ) || ! class_exists( 'WPCF7_Submission' ) ) {
			return array( 'status' => 'warning', 'message' => __( 'Contact Form 7 validation classes are unavailable.', 'site-assurance' ) );
		}

		$form = WPCF7_ContactForm::get_instance( absint( $form_data['id'] ) );
		if ( ! $form ) {
			return array( 'status' => 'critical', 'message' => __( 'Contact Form 7 could not load this form for local validation.', 'site-assurance' ) );
		}

		$synthetic = $this->build_synthetic_cf7_data( $form );
		if ( is_wp_error( $synthetic ) ) {
			return array( 'status' => 'info', 'message' => $synthetic->get_error_message() );
		}

		global $wp_filter;
		$suspended = array();
		foreach ( array( 'wpcf7_before_send_mail', 'wpcf7_mail_sent', 'wpcf7_mail_failed' ) as $hook ) {
			if ( isset( $wp_filter[ $hook ] ) ) {
				$suspended[ $hook ] = $wp_filter[ $hook ];
				unset( $wp_filter[ $hook ] );
			}
		}

		$request_state = SiteAssure_Utils::capture_synthetic_request_state();
		$add_skip_spam = PHP_INT_MAX !== has_filter( 'wpcf7_skip_spam_check', '__return_true' );
		$add_skip_mail = PHP_INT_MAX !== has_filter( 'wpcf7_skip_mail', '__return_true' );
		$status = 'critical';
		$message = __( 'The local validation check did not complete.', 'site-assurance' );

		try {
			$this->reset_cf7_submission_singleton();
			$this->synthetic_test_running = true;
			$this->synthetic_test_form_id = absint( $form_data['id'] );
			$synthetic_post = wp_slash( $this->normalize_synthetic_cf7_post_data( array_merge(
				$synthetic,
				array(
					'_wpcf7'                => absint( $form_data['id'] ),
					'_wpcf7_version'        => defined( 'WPCF7_VERSION' ) ? WPCF7_VERSION : '',
					'_wpcf7_locale'         => method_exists( $form, 'locale' ) ? $form->locale() : get_locale(),
					'_wpcf7_unit_tag'       => 'wpcf7-f' . absint( $form_data['id'] ) . '-o-siteassure',
					'_wpcf7_container_post' => 0,
				)
			), $form ) );
			$_POST    = $synthetic_post;
			$_REQUEST = $synthetic_post;
			$_FILES   = array();
			$_SERVER['HTTP_USER_AGENT'] = $this->get_synthetic_browser_user_agent();
			$_SERVER['REMOTE_ADDR']     = '127.0.0.1';
			$_SERVER['REQUEST_URI']     = '/site-assurance/local-form-check/';
			if ( $add_skip_spam ) { add_filter( 'wpcf7_skip_spam_check', '__return_true', PHP_INT_MAX ); }
			if ( $add_skip_mail ) { add_filter( 'wpcf7_skip_mail', '__return_true', PHP_INT_MAX ); }

			$submission = WPCF7_Submission::get_instance( $form, array( 'skip_mail' => true ) );
			$result     = $submission && method_exists( $submission, 'get_result' ) ? $submission->get_result() : array();
			$result_status = isset( $result['status'] ) ? sanitize_key( $result['status'] ) : '';

			if ( 'mail_sent' === $result_status ) {
				$status  = 'pass';
				$message = __( 'Test values passed Contact Form 7 validation. Email sending was skipped for this validation check.', 'site-assurance' );
			} elseif ( in_array( $result_status, array( 'validation_failed', 'acceptance_missing' ), true ) ) {
				$status  = 'warning';
				$message = __( 'The test values could not satisfy this form’s validation. Review custom validation or use a future browser test profile for specialized fields.', 'site-assurance' );
			} elseif ( 'spam' === $result_status ) {
				$status  = 'warning';
				$message = $this->get_antispam_classification_message( 'cf7' );
			} elseif ( 'aborted' === $result_status ) {
				$status  = 'warning';
				$message = __( 'A form integration aborted the local validation check.', 'site-assurance' );
			} else {
				$message = ! empty( $result['message'] ) ? sanitize_text_field( wp_strip_all_tags( $result['message'] ) ) : $message;
			}
		} catch ( Throwable $error ) {
			$status  = 'critical';
			$message = sprintf( /* translators: %s: error message. */ __( 'The local Contact Form 7 validation encountered an error: %s', 'site-assurance' ), sanitize_text_field( $error->getMessage() ) );
		} finally {
			if ( $add_skip_spam ) { remove_filter( 'wpcf7_skip_spam_check', '__return_true', PHP_INT_MAX ); }
			if ( $add_skip_mail ) { remove_filter( 'wpcf7_skip_mail', '__return_true', PHP_INT_MAX ); }
			SiteAssure_Utils::restore_synthetic_request_state( $request_state );
			foreach ( $suspended as $hook => $hook_object ) {
				$wp_filter[ $hook ] = $hook_object;
			}
			$this->synthetic_test_running = false;
			$this->synthetic_test_form_id = 0;
			$this->reset_cf7_submission_singleton();
		}

		return array( 'status' => $status, 'message' => $message );
	}

	/**
	 * Build Contact Form 7 notification components and intercept their wp_mail
	 * handoff before delivery.
	 *
	 * @param array $form_data Form inventory row.
	 * @return array
	 */
	private function run_cf7_notification_handoff_check( $form_data ) {
		if ( ! class_exists( 'WPCF7_ContactForm' ) || ! class_exists( 'WPCF7_Submission' ) || ! class_exists( 'WPCF7_Mail' ) ) {
			return array( 'status' => 'unknown', 'message' => __( 'Contact Form 7 does not expose the classes required for notification handoff testing.', 'site-assurance' ), 'count' => 0 );
		}

		$form = WPCF7_ContactForm::get_instance( absint( $form_data['id'] ) );
		if ( ! $form ) {
			return array( 'status' => 'critical', 'message' => __( 'Contact Form 7 could not load this form for notification handoff testing.', 'site-assurance' ), 'count' => 0 );
		}
		$test_values = $this->build_synthetic_cf7_data( $form );
		if ( is_wp_error( $test_values ) ) {
			if ( 'siteassure_cf7_quiz' === $test_values->get_error_code() ) {
				return array(
					'status'  => 'unknown',
					'message' => __( 'This form uses a quiz challenge, so its notification handoff cannot be tested reliably inside WordPress. A controlled browser test can verify the live form instead.', 'site-assurance' ),
					'count'   => 0,
					'reason'  => 'quiz_challenge',
				);
			}
			return array( 'status' => 'warning', 'message' => $test_values->get_error_message(), 'count' => 0 );
		}

		global $wp_filter;
		$suspended = array();
		foreach ( array( 'wpcf7_before_send_mail', 'wpcf7_mail_sent', 'wpcf7_mail_failed' ) as $hook ) {
			if ( isset( $wp_filter[ $hook ] ) ) {
				$suspended[ $hook ] = $wp_filter[ $hook ];
				unset( $wp_filter[ $hook ] );
			}
		}

		$request_state = SiteAssure_Utils::capture_synthetic_request_state();
		$add_skip_spam = PHP_INT_MAX !== has_filter( 'wpcf7_skip_spam_check', '__return_true' );
		$add_skip_mail = PHP_INT_MAX !== has_filter( 'wpcf7_skip_mail', '__return_true' );
		$result = array( 'status' => 'critical', 'message' => __( 'Contact Form 7 notification handoff did not complete.', 'site-assurance' ), 'count' => 0 );

		try {
			$this->reset_cf7_submission_singleton();
			$this->synthetic_test_running = true;
			$this->synthetic_test_form_id = absint( $form_data['id'] );
			$synthetic_post = wp_slash( $this->normalize_synthetic_cf7_post_data( array_merge(
				$test_values,
				array(
					'_wpcf7'                => absint( $form_data['id'] ),
					'_wpcf7_version'        => defined( 'WPCF7_VERSION' ) ? WPCF7_VERSION : '',
					'_wpcf7_locale'         => method_exists( $form, 'locale' ) ? $form->locale() : get_locale(),
					'_wpcf7_unit_tag'       => 'wpcf7-f' . absint( $form_data['id'] ) . '-o-siteassure-mail',
					'_wpcf7_container_post' => 0,
				)
			), $form ) );
			$_POST    = $synthetic_post;
			$_REQUEST = $synthetic_post;
			$_FILES   = array();
			$_SERVER['HTTP_USER_AGENT'] = $this->get_synthetic_browser_user_agent();
			$_SERVER['REMOTE_ADDR']     = '127.0.0.1';
			$_SERVER['REQUEST_URI']     = '/site-assurance/notification-handoff-check/';
			if ( $add_skip_spam ) { add_filter( 'wpcf7_skip_spam_check', '__return_true', PHP_INT_MAX ); }
			if ( $add_skip_mail ) { add_filter( 'wpcf7_skip_mail', '__return_true', PHP_INT_MAX ); }

			$submission       = WPCF7_Submission::get_instance( $form, array( 'skip_mail' => true ) );
			$submission_result = $submission && method_exists( $submission, 'get_result' ) ? $submission->get_result() : array();
			$submission_status = isset( $submission_result['status'] ) ? sanitize_key( $submission_result['status'] ) : '';
			if ( 'mail_sent' !== $submission_status ) {
				$result['status']  = in_array( $submission_status, array( 'validation_failed', 'acceptance_missing', 'spam', 'aborted' ), true ) ? 'warning' : 'critical';
				$result['message'] = __( 'Contact Form 7 could not prepare a valid notification from the test values, so no mail handoff was attempted.', 'site-assurance' );
			} elseif ( ! $this->begin_notification_handoff_test( 'cf7', $form_data['id'] ) ) {
				$result['message'] = __( 'Another notification handoff check was already running.', 'site-assurance' );
			} else {
				$mail = (array) $form->prop( 'mail' );
				WPCF7_Mail::send( $mail, 'mail' );
				$mail_2 = (array) $form->prop( 'mail_2' );
				if ( ! empty( $mail_2['active'] ) ) {
					WPCF7_Mail::send( $mail_2, 'mail_2' );
				}
				$intercept = $this->end_notification_handoff_test();
				$result['count'] = $intercept['count'];
				if ( $intercept['count'] > 0 && 0 === $intercept['invalid'] ) {
					$result['status']  = 'pass';
					$result['message'] = sprintf(
						/* translators: %d: number of prepared notifications. */
						_n( 'Contact Form 7 prepared %d notification and handed it to WordPress mail processing. The test message was intercepted before delivery.', 'Contact Form 7 prepared %d notifications and handed them to WordPress mail processing. The test messages were intercepted before delivery.', $intercept['count'], 'site-assurance' ),
						$intercept['count']
					);
				} elseif ( $intercept['count'] > 0 ) {
					$result['status']  = 'warning';
					$result['message'] = __( 'Contact Form 7 attempted a notification handoff, but an intercepted message was missing a recipient, subject, or body.', 'site-assurance' );
				} else {
					$result['status']  = 'warning';
					$result['message'] = __( 'Contact Form 7 did not hand an enabled notification to WordPress mail processing.', 'site-assurance' );
				}
			}
		} catch ( Throwable $error ) {
			if ( $this->mail_intercept_active ) {
				$this->end_notification_handoff_test();
			}
			$result['status']  = 'critical';
			$result['message'] = sprintf( /* translators: %s: error message. */ __( 'Contact Form 7 notification handoff could not complete: %s', 'site-assurance' ), sanitize_text_field( $error->getMessage() ) );
		} finally {
			if ( $add_skip_spam ) { remove_filter( 'wpcf7_skip_spam_check', '__return_true', PHP_INT_MAX ); }
			if ( $add_skip_mail ) { remove_filter( 'wpcf7_skip_mail', '__return_true', PHP_INT_MAX ); }
			SiteAssure_Utils::restore_synthetic_request_state( $request_state );
			foreach ( $suspended as $hook => $hook_object ) {
				$wp_filter[ $hook ] = $hook_object;
			}
			$this->synthetic_test_running = false;
			$this->synthetic_test_form_id = 0;
			$this->reset_cf7_submission_singleton();
		}

		return $result;
	}

	/**
	 * Check whether a tracked form is still present at a detected public location.
	 *
	 * @param array $form Form inventory row.
	 * @return array
	 */
	public function run_cf7_presence_check( $form ) {
		$url = '';
		$template_fallback = false;
		foreach ( (array) $form['placements'] as $placement ) {
			if ( empty( $placement['is_template'] ) && ! empty( $placement['url'] ) ) {
				$url = $placement['url'];
				break;
			}
		}
		if ( ! $url ) {
			foreach ( (array) $form['placements'] as $placement ) {
				if ( ! empty( $placement['is_template'] ) ) {
					$url = home_url( '/' );
					$template_fallback = true;
					break;
				}
			}
		}

		if ( ! $url ) {
			return array(
				'status'  => 'unknown',
				'message' => __( 'A reliable public placement was not detected, so frontend presence could not be checked automatically.', 'site-assurance' ),
				'url'     => '',
			);
		}

		$response = $this->get_presence_response( $url );
		if ( is_wp_error( $response ) ) {
			return $this->presence_request_failure( $url, $response );
		}

		$code = absint( wp_remote_retrieve_response_code( $response ) );
		$body = (string) wp_remote_retrieve_body( $response );
		if ( $code < 200 || $code >= 300 ) {
			$form_key       = ! empty( $form['key'] ) ? $form['key'] : $this->form_key( 'cf7', isset( $form['id'] ) ? $form['id'] : 0 );
			$cloud_authority = $this->cloud_authoritative_presence_result( $form_key, $url, $code );
			if ( $cloud_authority ) {
				return $cloud_authority;
			}
			return $this->presence_request_failure( $url, sprintf( /* translators: %d: HTTP response status code. */ __( 'The detected form page returned HTTP %d.', 'site-assurance' ), $code ), $code );
		}

		$raw_shortcode = preg_match( '/\[contact-form-7[^\]]*(?:id=["\']?' . preg_quote( (string) $form['id'], '/' ) . '|title=["\']?' . preg_quote( (string) $form['title'], '/' ) . ')/i', $body );
		if ( $raw_shortcode ) {
			return array( 'status' => 'critical', 'message' => __( 'The Contact Form 7 shortcode is visible as raw text instead of a rendered form.', 'site-assurance' ), 'url' => $url, 'body' => $body );
		}

		$present = false;
		foreach ( array_values( array_unique( array_merge( array( (string) $form['id'] ), (array) $form['identifiers'] ) ) ) as $identifier ) {
			$quoted = preg_quote( (string) $identifier, '/' );
			if ( preg_match( '/(?:name=["\']_wpcf7["\'][^>]*value=["\']' . $quoted . '["\']|data-wpcf7-id=["\']' . $quoted . '["\']|wpcf7-f' . $quoted . '(?:-|\b))/i', $body ) ) {
				$present = true;
				break;
			}
		}

		if ( $present ) {
			return array( 'status' => 'pass', 'message' => __( 'The expected Contact Form 7 form is present in the live page response.', 'site-assurance' ), 'url' => $url, 'body' => $body );
		}

		return $template_fallback
			? array( 'status' => 'warning', 'message' => __( 'A template placement was detected, but the form was not present in the homepage response. Dynamic popup or conditional templates may require future browser testing.', 'site-assurance' ), 'url' => $url, 'body' => $body )
			: array( 'status' => 'critical', 'message' => __( 'The detected page loaded, but the expected Contact Form 7 form was not found in its response.', 'site-assurance' ), 'url' => $url, 'body' => $body );
	}

	/**
	 * Build a privacy-safe Contact Form 7 transaction profile for one cloud run.
	 *
	 * The returned values are generated from the saved form tags. No visitor
	 * submissions, recipients, or message contents are read or transmitted.
	 *
	 * @param int    $form_id Form ID.
	 * @param string $form_url Public placement URL.
	 * @param string $run_id Cloud test run ID.
	 * @param string $inbox_address Independent test receiving address.
	 * @return array|WP_Error
	 */
	public function get_cf7_transaction_profile( $form_id, $form_url, $run_id, $inbox_address, $scenario = 'standard' ) {
		$form_id       = absint( $form_id );
		$form_url      = esc_url_raw( $form_url );
		$run_id        = sanitize_text_field( $run_id );
		$inbox_address = sanitize_email( $inbox_address );
		$scenario      = sanitize_key( $scenario );
		if ( ! $form_id || ! $form_url || ! $run_id || ! is_email( $inbox_address ) || ! class_exists( 'WPCF7_ContactForm' ) ) {
			return new WP_Error( 'siteassure_cf7_test_profile', __( 'The Contact Form 7 transaction profile could not be prepared.', 'site-assurance' ) );
		}

		$form = WPCF7_ContactForm::get_instance( $form_id );
		if ( ! $form ) {
			return new WP_Error( 'siteassure_cf7_test_missing', __( 'The Contact Form 7 form no longer exists.', 'site-assurance' ) );
		}
		$audit = $this->audit_cf7_form( get_post( $form_id ) );
		$compatibility = $this->cf7_transaction_compatibility( $form_id, $audit, $form );
		if ( empty( $compatibility['supported'] ) ) {
			return new WP_Error( 'siteassure_cf7_test_unsupported', isset( $compatibility['reason'] ) ? $compatibility['reason'] : __( 'This Contact Form 7 form is not eligible for a controlled transaction.', 'site-assurance' ) );
		}
		$data = $this->build_synthetic_cf7_data( $form, true );
		if ( is_wp_error( $data ) ) {
			return $data;
		}

		$types    = array();
		$required = array();
		$uploads  = array();
		if ( method_exists( $form, 'scan_form_tags' ) ) {
			foreach ( (array) $form->scan_form_tags() as $tag ) {
				if ( ! is_object( $tag ) || empty( $tag->name ) ) {
					continue;
				}
				$types[ (string) $tag->name ]    = isset( $tag->type ) ? rtrim( sanitize_key( $tag->type ), '*' ) : 'text';
				$required[ (string) $tag->name ] = method_exists( $tag, 'is_required' ) ? (bool) $tag->is_required() : false;
				if ( 'file' === $types[ (string) $tag->name ] ) {
					$uploads[ (string) $tag->name ] = $this->cf7_upload_metadata( $tag );
				}
			}
		}

		$fields = array();
		foreach ( (array) $data as $name => $value ) {
			$name = substr( sanitize_text_field( (string) $name ), 0, 190 );
			$type = isset( $types[ $name ] ) ? $types[ $name ] : 'text';
			if ( 'email' === $type ) {
				$value = $inbox_address;
			} elseif ( false !== stripos( $name, 'subject' ) ) {
				$value = 'SiteAssure transaction test ' . $run_id;
			} elseif ( in_array( $type, array( 'textarea' ), true ) || false !== stripos( $name, 'message' ) ) {
				$value = 'Automated SiteAssure form transaction test. Run ID: ' . $run_id;
			} elseif ( false !== stripos( $name, 'name' ) && ! is_array( $value ) ) {
				$value = 'SiteAssure Test';
			}
			$values = is_array( $value ) ? $value : array( $value );
			$values = array_map( static function ( $item ) { return substr( (string) $item, 0, 4000 ); }, $values );
			$values = array_values( array_filter( $values, 'strlen' ) );
			if ( ! $values ) {
				continue;
			}
			$field = array(
				'name'     => $name,
				'values'   => array_slice( $values, 0, 20 ),
				'kind'     => $this->normalize_cf7_browser_field_kind( $type ),
				'required' => ! empty( $required[ $name ] ),
			);
			if ( 'file' === $type ) {
				$field['values'] = array( '' );
				$field['upload'] = isset( $uploads[ $name ] ) ? $uploads[ $name ] : array();
			}
			$fields[] = $field;
		}


		if ( 'validation_failure' === $scenario ) {
			$targeted = false;
			foreach ( $fields as &$field ) {
				$name = isset( $field['name'] ) ? (string) $field['name'] : '';
				if ( 'email' === ( isset( $types[ $name ] ) ? $types[ $name ] : '' ) ) {
					$field['values'] = array( 'not-an-email' );
					$targeted        = true;
					break;
				}
			}
			unset( $field );
			if ( ! $targeted ) {
				foreach ( $fields as &$field ) {
					$name = isset( $field['name'] ) ? (string) $field['name'] : '';
					if ( ! empty( $required[ $name ] ) ) {
						$field['values'] = array( '' );
						$targeted        = true;
						break;
					}
				}
				unset( $field );
			}
			if ( ! $targeted ) {
				return new WP_Error( 'siteassure_cf7_test_validation_target', __( 'The form has no supported required or email field for the validation diagnostic.', 'site-assurance' ) );
			}
		}

		if ( ! $fields ) {
			return new WP_Error( 'siteassure_cf7_test_fields', __( 'No supported Contact Form 7 fields were available for the transaction test.', 'site-assurance' ) );
		}

		return array(
			'provider'       => 'contact_form_7',
			'endpoint_url'   => esc_url_raw( rest_url( 'contact-form-7/v1/contact-forms/' . $form_id . '/feedback' ) ),
			'form_url'       => $form_url,
			'form_id'        => (string) $form_id,
			'cf7_version'    => defined( 'WPCF7_VERSION' ) ? (string) WPCF7_VERSION : '',
			'locale'         => method_exists( $form, 'locale' ) ? (string) $form->locale() : get_locale(),
			'unit_tag'       => 'wpcf7-f' . $form_id . '-o-siteassure-cloud',
			'container_post' => '0',
			'form_selector'  => 'div.wpcf7[data-wpcf7-id="' . $form_id . '"] form.wpcf7-form, div[id^="wpcf7-f' . $form_id . '-"] form.wpcf7-form, form.wpcf7-form:has(input[name="_wpcf7"][value="' . $form_id . '"])',
			'submit_selector' => 'input.wpcf7-submit, button.wpcf7-submit, input[type="submit"], button[type="submit"], button:not([type])',
			'workflow'       => $this->detect_cf7_transaction_workflow( $form ),
			'fields'         => $fields,
			'compatibility'  => array(
				'external_integrations_suppressed' => true,
				'action_suppression_supported'     => ! empty( $compatibility['action_suppression_supported'] ),
				'action_suppression_required'      => ! empty( $compatibility['suppressed_actions'] ),
				'configured_action_types'          => wp_list_pluck( $compatibility['suppressed_actions'], 'id' ),
				'suppressed_action_count'          => count( $compatibility['suppressed_actions'] ),
				'suppressed_action_types'          => wp_list_pluck( $compatibility['suppressed_actions'], 'id' ),
				'suppressed_actions'               => $compatibility['suppressed_actions'],
				'unsafe_actions_detected'          => false,
				'unsafe_action_types'              => array(),
			),
			'antispam'       => $this->get_transaction_antispam_profile( 'contact_form_7', $form_id, method_exists( $form, 'prop' ) ? $form->prop( 'form' ) : '' ),
		);
	}

	/** Determine CF7 mail eligibility and inventory native mailing-list actions. */
	private function cf7_transaction_compatibility( $form_id, $audit, $form = null ) {
		if ( ! $form && class_exists( 'WPCF7_ContactForm' ) ) {
			$form = WPCF7_ContactForm::get_instance( absint( $form_id ) );
		}
		$actions = $this->cf7_optin_actions( $form );
		$mail_enabled = is_array( $audit ) && ! empty( $audit['mail_enabled'] );
		if ( ! $mail_enabled ) {
			if ( $actions ) {
				return array(
					'supported'          => false,
					'reason'             => sprintf(
						/* translators: %s: provider names such as Brevo. */
						__( 'This form uses %s but its primary Contact Form 7 email is disabled. It can be monitored for visibility and real activity, but controlled transaction testing is unavailable.', 'site-assurance' ),
						$this->elementor_action_label_list( wp_list_pluck( $actions, 'label' ) )
					),
					'suppressed_actions' => $actions,
				);
			}
			return array( 'supported' => false, 'reason' => __( 'The primary Contact Form 7 email must be enabled for independent transaction verification. This form can still be monitored for visibility and real activity.', 'site-assurance' ), 'suppressed_actions' => array() );
		}

		$suppression_supported = true;
		foreach ( $actions as $action ) {
			$callback = $this->cf7_optin_callback( $action['id'] );
			if ( ! $callback || ! function_exists( $callback ) || false === has_action( 'wpcf7_submit', $callback ) ) {
				$suppression_supported = false;
				break;
			}
		}
		if ( $actions && ! $suppression_supported ) {
			return array(
				'supported'                     => false,
				'reason'                        => __( 'A native Contact Form 7 email opt-in action is configured, but this installed version did not expose the request-scoped suppression hook required for safe testing.', 'site-assurance' ),
				'suppressed_actions'            => $actions,
				'action_suppression_supported' => false,
			);
		}
		return array(
			'supported'                     => true,
			'reason'                        => '',
			'suppressed_actions'            => $actions,
			'action_suppression_supported' => true,
		);
	}

	/** Return configured native CF7 mailing-list actions without connection data. */
	private function cf7_optin_actions( $form ) {
		if ( ! is_object( $form ) || ! method_exists( $form, 'prop' ) ) {
			return array();
		}
		$definitions = array(
			array( 'property' => 'sendinblue', 'id' => 'brevo', 'label' => 'Brevo' ),
		);
		$actions = array();
		foreach ( $definitions as $definition ) {
			$config = $form->prop( $definition['property'] );
			if ( is_object( $config ) ) {
				$config = get_object_vars( $config );
			}
			if ( ! is_array( $config ) || empty( $config['enable_contact_list'] ) ) {
				continue;
			}
			$actions[] = array(
				'id'       => $definition['id'],
				'label'    => $definition['label'],
				'category' => 'email_optin',
			);
		}
		return $actions;
	}

	/** Map a native CF7 opt-in descriptor to its submit callback. */
	private function cf7_optin_callback( $id ) {
		$callbacks = array(
			'brevo' => 'wpcf7_sendinblue_submit',
		);
		$id = sanitize_key( (string) $id );
		return isset( $callbacks[ $id ] ) ? $callbacks[ $id ] : '';
	}

	/** Normalize a Contact Form 7 tag into the browser runner's field kinds. */
	private function normalize_cf7_browser_field_kind( $type ) {
		$type = rtrim( sanitize_key( $type ), '*' );
		if ( in_array( $type, array( 'textarea', 'email', 'tel', 'number', 'url', 'date', 'time', 'hidden', 'select', 'radio', 'checkbox', 'quiz' ), true ) ) {
			return $type;
		}
		if ( in_array( $type, array( 'acceptance' ), true ) ) {
			return 'checkbox';
		}
		if ( 'file' === $type ) {
			return 'file';
		}
		return 'text';
	}

	/** Return privacy-safe Contact Form 7 upload restrictions. */
	private function cf7_upload_metadata( $tag ) {
		$extensions = array();
		$max_bytes  = null;
		foreach ( isset( $tag->options ) && is_array( $tag->options ) ? $tag->options : array() as $option ) {
			$option = strtolower( (string) $option );
			if ( 0 === strpos( $option, 'filetypes:' ) ) {
				$extensions = preg_split( '/[|,\s]+/', substr( $option, 10 ) );
			} elseif ( preg_match( '/^limit:([0-9]+(?:\.[0-9]+)?)(kb|mb|b)?$/', $option, $matches ) ) {
				$multiplier = 'mb' === ( isset( $matches[2] ) ? $matches[2] : '' ) ? MB_IN_BYTES : ( 'kb' === ( isset( $matches[2] ) ? $matches[2] : '' ) ? KB_IN_BYTES : 1 );
				$max_bytes = absint( (float) $matches[1] * $multiplier );
			}
		}
		return array(
			'allowed_extensions' => array_values( array_slice( array_unique( array_filter( array_map( 'sanitize_key', (array) $extensions ) ) ), 0, 30 ) ),
			'allowed_mime_types' => array(), 'multiple' => false, 'min_files' => method_exists( $tag, 'is_required' ) && $tag->is_required() ? 1 : 0,
			'max_files' => 1, 'max_size_bytes' => $max_bytes,
		);
	}

	/**
	 * Detect native, extension-provided, or custom Contact Form 7 workflows.
	 *
	 * Known extensions provide high-confidence hints, while the cloud browser
	 * still performs rendered Next/Continue detection for unknown implementations.
	 */
	private function detect_cf7_transaction_workflow( $form ) {
		$raw = method_exists( $form, 'prop' ) ? (string) $form->prop( 'form' ) : '';
		$active_plugins = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active_plugins = array_merge( $active_plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$active_plugins = array_map( 'strtolower', array_map( 'strval', $active_plugins ) );

		$ninja_active = defined( 'CF7MLS_NTA_VERSION' ) || function_exists( 'cf7mls_plugin_init' );
		foreach ( $active_plugins as $plugin_file ) {
			if ( false !== strpos( $plugin_file, 'cf7-multi-step' ) || false !== strpos( $plugin_file, 'ninjateam-cf7-multi-step' ) ) {
				$ninja_active = true;
				break;
			}
		}
		$ninja_steps = preg_match_all( '/\[cf7mls_step\*?\s+[^\]]+/i', $raw, $matches );
		if ( $ninja_steps > 0 ) {
			return array(
				'detected'       => true,
				'mode'           => 'same_page',
				'source'         => 'extension',
				'implementation' => $ninja_active ? 'ninjateam_cf7_multi_step' : 'cf7mls_compatible',
				'step_count'     => min( 12, max( 2, absint( $ninja_steps ) ) ),
				'max_steps'      => 12,
				'step_validation_url' => $ninja_active ? esc_url_raw( rest_url( 'cf7mls/v1/cf7mls_validation' ) ) : null,
			);
		}

		$module_active = false;
		foreach ( $active_plugins as $plugin_file ) {
			if ( false !== strpos( $plugin_file, 'contact-form-7-multi-step-module' ) ) {
				$module_active = true;
				break;
			}
		}
		$module_tag_detected = preg_match( '/\[multistep(?:\s|\])/i', $raw ) || preg_match( '/\[hidden\s+step\s+["\']?\d+\s*-\s*\d+/i', $raw );
		if ( $module_tag_detected ) {
			$step_count = 0;
			if ( preg_match( '/\[hidden\s+step\s+["\']?\d+\s*-\s*(\d+)/i', $raw, $step_match ) ) {
				$step_count = absint( $step_match[1] );
			}
			return array(
				'detected'       => true,
				'mode'           => 'cross_page',
				'source'         => 'extension',
				'implementation' => $module_active ? 'cf7_multi_step_module' : 'cf7_linked_page_compatible',
				'step_count'     => min( 12, $step_count ),
				'max_steps'      => 12,
			);
		}

		return array(
			'detected'       => false,
			'mode'           => 'auto',
			'source'         => 'rendered',
			'implementation' => 'generic_rendered',
			'step_count'     => 0,
			'max_steps'      => 10,
		);
	}

	/**
	 * Sanitize unslashed CF7 values before exposing them to provider hooks.
	 * Preserve checkbox arrays and textarea newlines; reject malformed field names
	 * and scalar metadata supplied as arrays. CF7 still validates required fields,
	 * formats, constraints and configured choices using its normal validators.
	 *
	 * @param mixed $data Unslashed synthetic or authorized browser input.
	 * @param mixed $form Contact Form 7 form, when available.
	 * @return array
	 */
	private function normalize_synthetic_cf7_post_data( $data, $form = null ) {
		if ( ! is_array( $data ) ) {
			return array();
		}
		$types = array(
			'_wpcf7'                => 'integer',
			'_wpcf7_container_post' => 'integer',
		);
		if ( is_object( $form ) && method_exists( $form, 'scan_form_tags' ) ) {
			foreach ( (array) $form->scan_form_tags() as $tag ) {
				if ( ! is_object( $tag ) || empty( $tag->name ) || ! is_string( $tag->name ) ) {
					continue;
				}
				$type = isset( $tag->basetype ) && is_string( $tag->basetype ) ? $tag->basetype : ( isset( $tag->type ) && is_string( $tag->type ) ? rtrim( $tag->type, '*' ) : 'text' );
				$types[ $tag->name ] = sanitize_key( $type );
			}
		}
		$clean = array();
		foreach ( array_slice( $data, 0, 1000, true ) as $name => $value ) {
			if ( ! is_string( $name ) || ! preg_match( '/^[A-Za-z0-9_.:-]+$/D', $name ) ) {
				continue;
			}
			$type = isset( $types[ $name ] ) ? $types[ $name ] : 'text';
			if ( 0 === strpos( $name, '_wpcf7' ) && is_array( $value ) ) {
				$value = '';
			}
			$clean[ $name ] = SiteAssure_Utils::sanitize_form_value( $value, $type );
		}
		return $clean;
	}

	/**
	 * Normalize the current signed CF7 browser request before CF7 builds its
	 * submission object.
	 *
	 * Older CF7 releases trim every POST value without first guarding against
	 * null. Browser submissions may omit optional/custom controls, and form-field
	 * filters may expect those names to exist. This runs only after the one-time
	 * SiteAssure authorization has been validated and retains no submitted data.
	 *
	 * @return void
	 */
	private function normalize_authorized_cf7_request_data() {
		$form_id = absint( isset( $this->cloud_form_test_context['form_id'] ) ? $this->cloud_form_test_context['form_id'] : 0 );
		$form = $form_id && class_exists( 'WPCF7_ContactForm' ) && is_callable( array( 'WPCF7_ContactForm', 'get_instance' ) ) ? WPCF7_ContactForm::get_instance( $form_id ) : null;
		$_POST = wp_slash( $this->normalize_synthetic_cf7_post_data( wp_unslash( is_array( $_POST ) ? $_POST : array() ), $form ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- One-time signed cloud authorization is verified before this method runs.

		$defaults = array(
			'_wpcf7_version'          => defined( 'WPCF7_VERSION' ) ? (string) WPCF7_VERSION : '',
			'_wpcf7_locale'           => get_locale(),
			'_wpcf7_unit_tag'         => '',
			'_wpcf7_container_post'   => '0',
			'_wpcf7_posted_data_hash' => '',
		);
		foreach ( $defaults as $name => $value ) {
			if ( ! array_key_exists( $name, $_POST ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$_POST[ $name ] = $value; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			}
		}

		if ( ! $form || ! method_exists( $form, 'scan_form_tags' ) ) {
			return;
		}
		foreach ( (array) $form->scan_form_tags() as $tag ) {
			$name = is_object( $tag ) && ! empty( $tag->name ) ? (string) $tag->name : '';
			if ( $name && preg_match( '/^[A-Za-z0-9_.:-]+$/D', $name ) && ! array_key_exists( $name, $_POST ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$_POST[ $name ] = ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
			}
		}
	}

	/**
	 * Build safe synthetic values for Contact Form 7 validation.
	 *
	 * @param WPCF7_ContactForm $form Form object.
	 * @param bool               $allow_browser_profile Allow browser-only fields in a controlled-test profile.
	 * @return array|WP_Error
	 */
	private function build_synthetic_cf7_data( $form, $allow_browser_profile = false ) {
		if ( ! method_exists( $form, 'scan_form_tags' ) ) {
			return new WP_Error( 'siteassure_cf7_tags', __( 'The form fields could not be inspected safely.', 'site-assurance' ) );
		}

		$data = array();
		foreach ( (array) $form->scan_form_tags() as $tag ) {
			if ( ! is_object( $tag ) || empty( $tag->name ) ) {
				continue;
			}
			$type     = isset( $tag->type ) ? rtrim( sanitize_key( $tag->type ), '*' ) : 'text';
			$required = method_exists( $tag, 'is_required' ) ? (bool) $tag->is_required() : false;

			if ( in_array( $type, array( 'cf7mls_step', 'cf7mls_preview_step', 'cf7_recall', 'back', 'form', 'multistep' ), true ) ) {
				// Some CF7/multi-step combinations still include these named controls
				// while building the submission object. Supply an explicit empty string
				// so older CF7 releases never pass null into trim().
				$data[ $tag->name ] = '';
				continue;
			}

			if ( $required && 'file' === $type && ! $allow_browser_profile ) {
				return new WP_Error( 'siteassure_cf7_file', __( 'This form requires a file upload, so the automatic local validation check is skipped to avoid creating files.', 'site-assurance' ) );
			}
			if ( 'file' === $type ) {
				$data[ $tag->name ] = $allow_browser_profile ? 'siteassure-upload' : '';
				continue;
			}

			$values = array();
			if ( isset( $tag->values ) && is_array( $tag->values ) ) {
				$values = array_values( array_filter( array_map( 'strval', $tag->values ), 'strlen' ) );
			} elseif ( isset( $tag->raw_values ) && is_array( $tag->raw_values ) ) {
				$values = array_values( array_filter( array_map( 'strval', $tag->raw_values ), 'strlen' ) );
			}
			$first = $values ? explode( '|', $values[0] )[0] : '';

			switch ( $type ) {
				case 'email':
					$value = $this->get_synthetic_email_address();
					break;
				case 'url':
					$value = home_url( '/' );
					break;
				case 'tel':
					$value = '416-555-0137';
					break;
				case 'date':
					$value = current_time( 'Y-m-d' );
					break;
				case 'number':
				case 'range':
					$value = '1';
					break;
				case 'select':
				case 'radio':
				case 'checkbox':
					$first_is_label = 'select' === $type && (
						( method_exists( $tag, 'has_option' ) && $tag->has_option( 'first_as_label' ) )
						|| ( isset( $tag->options ) && in_array( 'first_as_label', (array) $tag->options, true ) )
					);
					$value = $this->get_synthetic_choice_value( $values, $first_is_label );
					$value = 'checkbox' === $type ? array( $value ) : $value;
					break;
				case 'acceptance':
					$value = '1';
					break;
				case 'quiz':
					if ( ! $allow_browser_profile ) {
						return new WP_Error( 'siteassure_cf7_quiz', __( 'This form uses a quiz challenge, so the automatic local validation check is skipped rather than creating an unreliable result.', 'site-assurance' ) );
					}
					// The cloud browser reads and solves supported arithmetic from the
					// rendered form. This placeholder is never used as the answer.
					$value = '0';
					break;
				case 'hidden':
					$value = $first ? $first : 'siteassure-test';
					break;
				case 'submit':
				case 'captcha':
				case 'captchar':
					// CF7's submission.php trims every registered field. Supplying an
					// explicit empty value prevents PHP 8.1+ from receiving null for
					// optional controls during SiteAssure's synthetic check.
					$data[ $tag->name ] = '';
					continue 2;
				default:
					$value = false !== strpos( $type, 'textarea' ) ? 'I would like more information about your services and availability.' : $this->synthetic_text_value_for_field( $tag->name );
					break;
			}

			$data[ $tag->name ] = $value;
		}

		return $data;
	}

	/**
	 * Return a realistic browser user agent for local processing checks.
	 *
	 * Antispam systems commonly flag short or application-style user agents. The
	 * request is still explicitly authorized through supported plugin adapters;
	 * this value simply prevents unrelated heuristic false positives.
	 *
	 * @return string
	 */
	private function get_synthetic_browser_user_agent() {
		$current = isset( $_SERVER['HTTP_USER_AGENT'] ) && is_scalar( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		if ( strlen( $current ) >= 40 ) {
			return $current;
		}

		return 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36 SiteAssurance/' . SITEASSURE_VERSION;
	}

	/**
	 * Return a natural synthetic text value based on a field's name.
	 *
	 * @param string $field_name Contact Form 7 field name.
	 * @return string
	 */
	private function synthetic_text_value_for_field( $field_name ) {
		$name = strtolower( (string) $field_name );

		if ( false !== strpos( $name, 'company' ) || false !== strpos( $name, 'business' ) || false !== strpos( $name, 'organization' ) ) {
			return 'Northfield Consulting';
		}

		if ( false !== strpos( $name, 'subject' ) || false !== strpos( $name, 'topic' ) ) {
			return 'Service information request';
		}

		if ( false !== strpos( $name, 'first' ) ) {
			return 'Alex';
		}

		if ( false !== strpos( $name, 'last' ) || false !== strpos( $name, 'surname' ) ) {
			return 'Morgan';
		}

		return 'Alex Morgan';
	}

	/**
	 * Return a realistic synthetic address on the website's own hostname.
	 *
	 * @return string
	 */
	private function get_synthetic_email_address() {
		$host = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$host = preg_replace( '/^www\./i', '', strtolower( $host ) );
		if ( ! $host || ! preg_match( '/^[a-z0-9.-]+$/', $host ) ) {
			$host = 'example.com';
		}

		return 'alex.morgan@' . $host;
	}

	/**
	 * Return the first real choice rather than a placeholder such as
	 * "Select a service". The returned value remains one of the form's own
	 * configured choices so Contact Form 7 validation stays representative.
	 *
	 * Contact Form 7 renders the first configured value with an empty submitted
	 * value when first_as_label is enabled. include_blank inserts a separate
	 * empty option and therefore leaves the configured values unchanged.
	 *
	 * @param array $values Contact Form 7 choice values.
	 * @param bool  $first_is_label Whether CF7 uses the first value as a label.
	 * @return string
	 */
	private function get_synthetic_choice_value( $values, $first_is_label = false ) {
		$values = array_values( array_filter( array_map( 'strval', (array) $values ), 'strlen' ) );
		if ( $first_is_label ) {
			array_shift( $values );
		}
		foreach ( $values as $value ) {
			$value = trim( explode( '|', $value )[0] );
			if ( '' !== $value && ! preg_match( '/^(?:select|choose|please select|please choose)(?:\s|$)/i', $value ) ) {
				return $value;
			}
		}

		return $values ? trim( explode( '|', $values[0] )[0] ) : 'General inquiry';
	}

	/**
	 * Determine whether Akismet is active.
	 *
	 * @return bool
	 */
	private function is_akismet_active() {
		return class_exists( 'Akismet' ) || $this->active_plugin_matches( array( 'akismet/akismet.php' ) );
	}

	/**
	 * Return the configured Akismet API key without making a remote request.
	 *
	 * @return string
	 */
	private function get_akismet_api_key() {
		$key = '';
		if ( class_exists( 'Akismet' ) && is_callable( array( 'Akismet', 'get_api_key' ) ) ) {
			try {
				$key = (string) Akismet::get_api_key();
			} catch ( Throwable $error ) {
				$key = '';
			}
		}
		if ( '' === $key && defined( 'WPCOM_API_KEY' ) ) {
			$key = (string) WPCOM_API_KEY;
		}
		if ( '' === $key ) {
			$key = (string) get_option( 'wordpress_api_key', '' );
		}
		return trim( $key );
	}

	/**
	 * Determine whether the Gravity Forms Akismet Add-On is active.
	 *
	 * Version 1.1 and newer can communicate with Akismet without requiring the
	 * standalone Akismet plugin, so it must be detected independently.
	 *
	 * @return bool
	 */
	private function is_gravity_forms_akismet_active() {
		return class_exists( '\Gravity_Forms\Gravity_Forms_Akismet\GF_Akismet' )
			|| $this->active_plugin_matches( array( 'gravityformsakismet' ) );
	}


	/**
	 * Determine whether WP Armour or WP Armour Extended is active.
	 *
	 * @return bool
	 */
	private function is_wp_armour_active() {
		return function_exists( 'wpa_check_is_spam' )
			|| function_exists( 'wpa_get_honeypot_field_name' )
			|| $this->active_plugin_matches( array( 'honeypot/', 'wp-armour/', 'wp-armour-extended/', 'wp_armour/', 'wp_armour_extended/' ), true );
	}

	/** Determine whether the CleanTalk anti-spam plugin is active. */
	private function is_cleantalk_active() {
		return function_exists( 'cleantalk_check_spam' )
			|| function_exists( 'apbct_is_spam' )
			|| $this->active_plugin_matches( array( 'cleantalk-spam-protect', 'cleantalk' ) );
	}

	/**
	 * Match active site or network plugins by basename or basename fragment.
	 *
	 * @param array $needles Plugin basenames or fragments.
	 * @return bool
	 */
	private function active_plugin_matches( $needles, $prefix_only = false ) {
		$plugins = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$plugins = array_merge( $plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		foreach ( $plugins as $plugin ) {
			$plugin = strtolower( (string) $plugin );
			foreach ( (array) $needles as $needle ) {
				$needle = strtolower( (string) $needle );
				if ( '' !== $needle && ( $prefix_only ? 0 === strpos( $plugin, $needle ) : false !== strpos( $plugin, $needle ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Determine whether Maspik is active on this site or network.
	 *
	 * Maspik is distributed from WordPress.org under the historical plugin slug
	 * `contact-forms-anti-spam`, so detection must not depend on "maspik"
	 * appearing in the active plugin basename.
	 *
	 * @return bool
	 */
	private function is_maspik_active() {
		return defined( 'MASPIK_VERSION' )
			|| $this->active_plugin_matches(
				array(
					'contact-forms-anti-spam/contact-forms-anti-spam.php',
					'contact-forms-anti-spam/',
					'maspik',
				)
			);
	}

	/**
	 * Reset Contact Form 7's request-scoped submission singleton between forms.
	 *
	 * @return void
	 */
	private function reset_cf7_submission_singleton() {
		if ( ! class_exists( 'WPCF7_Submission' ) ) {
			return;
		}
		try {
			$reflection = new ReflectionClass( 'WPCF7_Submission' );
			$property   = $reflection->getProperty( 'instance' );
			$property->setAccessible( true );
			$property->setValue( null, null );
		} catch ( Throwable $error ) {
			// A future CF7 version may change the internal singleton. The next check
			// will return a clear failure instead of interrupting WordPress.
		}
	}

	/**
	 * Persist runtime state for one form.
	 *
	 * @param int   $form_id Form ID.
	 * @param array $data Runtime data.
	 * @return void
	 */
	public function save_form_runtime( $form_key, $data ) {
		$parsed = $this->parse_form_key( $form_key );
		if ( empty( $parsed['key'] ) ) {
			return;
		}
		$runtime = get_option( 'siteassure_form_runtime', array() );
		$runtime = is_array( $runtime ) ? $runtime : array();
		$runtime[ $parsed['key'] ] = is_array( $data ) ? $data : array();
		if ( 'cf7' === $parsed['provider'] && isset( $runtime[ absint( $parsed['id'] ) ] ) ) {
			unset( $runtime[ absint( $parsed['id'] ) ] );
		}
		update_option( 'siteassure_form_runtime', $runtime, false );
	}

	/**
	 * Audit one Contact Form 7 form.
	 *
	 * @param WP_Post $post Form post.
	 * @return array
	 */
	private function audit_cf7_form( $post ) {
		$issues     = array();
		$properties = $this->get_cf7_properties( $post->ID );
		$form       = isset( $properties['form'] ) ? (string) $properties['form'] : '';
		$mail       = isset( $properties['mail'] ) && is_array( $properties['mail'] ) ? $properties['mail'] : array();
		$mail_2     = isset( $properties['mail_2'] ) && is_array( $properties['mail_2'] ) ? $properties['mail_2'] : array();
		$additional = isset( $properties['additional_settings'] ) ? (string) $properties['additional_settings'] : '';
		$tags       = $this->extract_form_tags( $form );
		$mail_on    = ( ! array_key_exists( 'active', $mail ) || ! empty( $mail['active'] ) ) && ! preg_match( '/^\s*skip_mail\s*:\s*(?:on|true|1)\s*$/mi', $additional );
		$recipient  = isset( $mail['recipient'] ) ? trim( (string) $mail['recipient'] ) : ( isset( $mail['to'] ) ? trim( (string) $mail['to'] ) : '' );
		$sender     = isset( $mail['sender'] ) ? trim( (string) $mail['sender'] ) : ( isset( $mail['from'] ) ? trim( (string) $mail['from'] ) : '' );
		$subject    = isset( $mail['subject'] ) ? trim( (string) $mail['subject'] ) : '';
		$body       = isset( $mail['body'] ) ? trim( (string) $mail['body'] ) : '';

		if ( 'publish' !== $post->post_status ) {
			$issues[] = $this->issue( 'warning', __( 'Form is not published', 'site-assurance' ), __( 'The form exists but is not currently published.', 'site-assurance' ) );
		}

		if ( '' === trim( $form ) ) {
			$issues[] = $this->issue( 'critical', __( 'Form definition is empty', 'site-assurance' ), __( 'Contact Form 7 does not have a field definition for this form.', 'site-assurance' ) );
		}

		if ( ! $mail_on ) {
			$issues[] = $this->issue( 'critical', __( 'Primary notification is disabled', 'site-assurance' ), __( 'Successful submissions will not send the primary Contact Form 7 notification.', 'site-assurance' ) );
		}

		if ( '' === $recipient ) {
			$issues[] = $this->issue( 'critical', __( 'Notification recipient is empty', 'site-assurance' ), __( 'The primary notification does not have a recipient.', 'site-assurance' ) );
		} else {
			$invalid_tags = $this->invalid_mail_tags( $recipient, $tags );
			if ( $invalid_tags ) {
				$issues[] = $this->issue(
					'critical',
					__( 'Recipient uses an unknown mail tag', 'site-assurance' ),
					sprintf(
						/* translators: %s: comma-separated mail tags. */
						__( 'These recipient tags are not present in the form: %s', 'site-assurance' ),
						implode( ', ', $invalid_tags )
					)
				);
			}

			$static_emails = $this->extract_emails( $recipient );
			if ( ! $static_emails && ! preg_match( '/\[[A-Za-z0-9_-]+\]/', $recipient ) ) {
				$issues[] = $this->issue( 'critical', __( 'Notification recipient is invalid', 'site-assurance' ), __( 'The recipient does not contain a valid email address or supported mail tag.', 'site-assurance' ) );
			}
			foreach ( $static_emails as $email ) {
				if ( ! is_email( $email ) ) {
					$issues[] = $this->issue( 'critical', __( 'Recipient email is invalid', 'site-assurance' ), sprintf( /* translators: %s: configured email address. */ __( '%s is not a valid email address.', 'site-assurance' ), $email ) );
				}
			}
		}

		if ( '' === $sender ) {
			$issues[] = $this->issue( 'warning', __( 'Sender address is empty', 'site-assurance' ), __( 'The notification does not define a From address.', 'site-assurance' ) );
		} else {
			$invalid_tags = $this->invalid_mail_tags( $sender, $tags );
			if ( $invalid_tags ) {
				$issues[] = $this->issue(
					'warning',
					__( 'Sender uses an unknown mail tag', 'site-assurance' ),
					sprintf(
						/* translators: %s: comma-separated mail tags. */
						__( 'These sender tags are not present in the form: %s', 'site-assurance' ),
						implode( ', ', $invalid_tags )
					)
				);
			}

			if ( $this->mail_field_uses_form_tag( $sender, $tags ) && ! $this->extract_emails( $sender ) ) {
				$issues[] = $this->issue( 'warning', __( 'Sender relies entirely on submitted data', 'site-assurance' ), __( 'Using a visitor-provided address as the From address can cause SPF or DMARC delivery problems. A site-domain sender with Reply-To is usually safer.', 'site-assurance' ) );
			}
		}

		if ( '' === $subject ) {
			$issues[] = $this->issue( 'warning', __( 'Notification subject is empty', 'site-assurance' ), __( 'The primary notification does not have a subject line.', 'site-assurance' ) );
		} else {
			$invalid_tags = $this->invalid_mail_tags( $subject, $tags );
			if ( $invalid_tags ) {
				$issues[] = $this->issue( 'warning', __( 'Notification subject uses unknown mail tags', 'site-assurance' ), sprintf( /* translators: %s: comma-separated unknown mail tags. */ __( 'These subject tags are not present in the form: %s', 'site-assurance' ), implode( ', ', $invalid_tags ) ) );
			}
		}

		if ( '' === $body ) {
			$issues[] = $this->issue( 'warning', __( 'Notification body is empty', 'site-assurance' ), __( 'The primary notification does not have a message body.', 'site-assurance' ) );
		} else {
			$invalid_tags = $this->invalid_mail_tags( $body, $tags );
			if ( $invalid_tags ) {
				$issues[] = $this->issue(
					'warning',
					__( 'Notification body uses unknown mail tags', 'site-assurance' ),
					sprintf(
						/* translators: %s: comma-separated mail tags. */
						__( 'These body tags are not present in the form: %s', 'site-assurance' ),
						implode( ', ', $invalid_tags )
					)
				);
			}
		}

		if ( ! empty( $mail_2['active'] ) ) {
			$secondary_recipient = isset( $mail_2['recipient'] ) ? trim( (string) $mail_2['recipient'] ) : ( isset( $mail_2['to'] ) ? trim( (string) $mail_2['to'] ) : '' );
			if ( '' === $secondary_recipient ) {
				$issues[] = $this->issue( 'warning', __( 'Secondary notification has no recipient', 'site-assurance' ), __( 'Mail (2) is enabled but does not have a recipient.', 'site-assurance' ) );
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

		if ( 'pass' === $health ) {
			$summary = __( 'Notification configuration passed the local audit.', 'site-assurance' );
		} else {
			$summary = sprintf(
				/* translators: %d: issue count. */
				_n( '%d configuration issue needs review.', '%d configuration issues need review.', count( $issues ), 'site-assurance' ),
				count( $issues )
			);
		}

		return array(
			'health'       => $health,
			'summary'      => $summary,
			'issues'       => $issues,
			'mail_enabled' => $mail_on,
			'recipient'    => $recipient,
			'fingerprint'  => SiteAssure_Utils::fingerprint(
				array(
					$post->post_status,
					$form,
					SiteAssure_Utils::json_encode( $mail ),
					SiteAssure_Utils::json_encode( $mail_2 ),
					$additional,
				)
			),
		);
	}

	/**
	 * Get CF7 properties through the plugin API or post meta fallback.
	 *
	 * @param int $form_id Form ID.
	 * @return array
	 */
	private function get_cf7_properties( $form_id ) {
		$properties = array();

		if ( class_exists( 'WPCF7_ContactForm' ) && is_callable( array( 'WPCF7_ContactForm', 'get_instance' ) ) ) {
			$contact_form = WPCF7_ContactForm::get_instance( $form_id );
			if ( $contact_form && method_exists( $contact_form, 'prop' ) ) {
				foreach ( array( 'form', 'mail', 'mail_2', 'additional_settings' ) as $property ) {
					$properties[ $property ] = $contact_form->prop( $property );
				}
				return $properties;
			}
		}

		$properties['form']   = get_post_meta( $form_id, '_form', true );
		$properties['mail']   = get_post_meta( $form_id, '_mail', true );
		$properties['mail_2'] = get_post_meta( $form_id, '_mail_2', true );
		$properties['additional_settings'] = get_post_meta( $form_id, '_additional_settings', true );

		return $properties;
	}

	/**
	 * Find published content or template records that reference one CF7 form.
	 *
	 * @param int $form_id Form ID.
	 * @return array
	 */
	private function find_cf7_placements( $form_id, $identifiers = array() ) {
		global $wpdb;

		$form_id = absint( $form_id );
		if ( ! $form_id ) {
			return array();
		}

		// Native shortcode and block content is a fast path. Builder storage is
		// intentionally not inspected; rendered frontend discovery handles every
		// builder through the standard HTML output produced for visitors.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT ID, post_title, post_type, post_content FROM %i
				WHERE post_status IN ('publish', 'private') AND (post_content LIKE %s OR post_content LIKE %s)
				ORDER BY post_type = 'page' DESC, ID ASC LIMIT 500",
				$wpdb->posts,
				'%' . $wpdb->esc_like( 'contact-form-7' ) . '%',
				'%' . $wpdb->esc_like( 'wpcf7' ) . '%'
			),
			ARRAY_A
		);

		$template_types = $this->form_template_post_types();
		$placements     = array();
		foreach ( (array) $rows as $row ) {
			$post_type_object = get_post_type_object( $row['post_type'] );
			$is_template = in_array( $row['post_type'], $template_types, true )
				|| ( $post_type_object && ! is_post_type_viewable( $post_type_object ) );
			foreach ( SiteAssure_Utils::form_content_variants( $row['post_content'] ) as $language => $content ) {
				if ( ! $this->content_references_cf7_form( $content, $form_id, $identifiers ) ) {
					continue;
				}
				$placements[] = array(
					'id'          => absint( $row['ID'] ),
					'title'       => $row['post_title'] ? sanitize_text_field( $row['post_title'] ) : sprintf( /* translators: %d: record ID. */ __( 'Content #%d', 'site-assurance' ), absint( $row['ID'] ) ),
					'type'        => sanitize_key( $row['post_type'] ),
					'url'         => $is_template ? '' : SiteAssure_Utils::form_page_permalink( $row['ID'], $language ),
					'language'    => $language,
					'is_template' => $is_template,
				);
			}
		}

		return $this->merge_rendered_form_placements( 'cf7', $form_id, $placements, $identifiers );
	}



	/**
	 * Invalidate rendered form-location discovery state while preserving the
	 * last known placement baseline.
	 *
	 * Discovery is based on final frontend HTML rather than page-builder storage,
	 * so the same process works with any builder that renders standard form markup.
	 *
	 * @return void
	 */
	public function clear_frontend_form_placement_cache( $post_id = 0, $clear_url_cache = false ) {
		// A deleted post cannot be rediscovered, so remove only its placements.
		if ( 'deleted_post' === current_filter() && $post_id ) {
			$this->remove_frontend_placements_for_post( absint( $post_id ) );
		}

		// Preserve the last known placement map while invalidating discovery state.
		// Plugin updates, content edits, credential changes, and onboarding reruns
		// may require a refresh, but they should never make known form locations
		// disappear while the replacement scan is still running.
		delete_transient( 'siteassure_form_frontend_discovery_lock_v5' );
		delete_option( 'siteassure_form_frontend_discovery_state_v5' );
		delete_option( 'siteassure_form_frontend_discovery_completed_at_v5' );
		if ( $clear_url_cache ) {
			delete_option( 'siteassure_form_frontend_url_cache_v5' );
		}

		// Remove queues and caches generated by the earlier full-crawl implementation.
		delete_transient( 'siteassure_form_frontend_placements_v4' );
		delete_transient( 'siteassure_form_frontend_discovery_lock_v4' );
		delete_option( 'siteassure_form_frontend_discovery_state_v4' );
		delete_option( 'siteassure_form_frontend_discovery_completed_at_v4' );
		wp_clear_scheduled_hook( 'siteassure_discover_form_placements_batch' );

		// Remove state left by the earlier CF7-only implementation.
		delete_transient( 'siteassure_cf7_frontend_placements_v3' );
		delete_transient( 'siteassure_cf7_frontend_discovery_lock_v3' );
		delete_option( 'siteassure_cf7_frontend_discovery_state_v3' );
		wp_clear_scheduled_hook( 'siteassure_discover_cf7_placements_batch' );

		$this->frontend_placement_map = null;
		$this->cf7_forms_cache            = null;
	}

	/** Queue only the changed public page, retaining other cached placements. */
	public function schedule_form_discovery_for_post( $post_id, $post, $update = false ) {
		unset( $update );
		if ( ! is_object( $post ) || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id )
			|| ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
			return;
		}
		if ( get_transient( 'siteassure_form_frontend_discovery_lock_v5' ) ) {
			$args = array( absint( $post_id ) );
			if ( ! wp_next_scheduled( 'siteassure_discover_edited_form_page', $args ) ) {
				wp_schedule_single_event( time() + 30, 'siteassure_discover_edited_form_page', $args );
			}
			return;
		}
		if ( in_array( $post->post_type, $this->form_template_post_types(), true ) ) {
			// A reusable header, footer, or template can affect every public page.
			$this->clear_frontend_form_placement_cache( 0, true );
			$this->initialize_form_location_discovery( 'smart' );
			return;
		}
		if ( ! is_post_type_viewable( $post->post_type ) ) {
			return;
		}
		if ( 'publish' !== $post->post_status || ! empty( $post->post_password ) ) {
			$this->remove_form_discovery_post( absint( $post_id ) );
			return;
		}
		$urls = SiteAssure_Utils::form_page_language_urls( $post_id );
		if ( ! $urls ) {
			return;
		}
		$cache = get_option( 'siteassure_form_frontend_url_cache_v5', array() );
		foreach ( $urls as $url ) {
			unset( $cache[ md5( strtolower( untrailingslashit( $url ) ) ) ] );
		}
		update_option( 'siteassure_form_frontend_url_cache_v5', $cache, false );
		$state = get_option( 'siteassure_form_frontend_discovery_state_v5', array() );
		if ( ! is_array( $state ) || ! empty( $state['complete'] ) || ! isset( $state['targets'] ) ) {
			$state = array( 'targets' => array(), 'offset' => 0, 'map' => $this->get_frontend_form_placement_map(),
				'mode' => 'smart', 'incremental' => true, 'started_at' => time(), 'complete' => false, 'failures' => 0, 'last_error' => '' );
		}
		foreach ( $urls as $language => $url ) {
			$target = array( 'id' => absint( $post_id ), 'title' => sanitize_text_field( $post->post_title ),
				'type' => sanitize_key( $post->post_type ), 'url' => $url, 'reason' => 'content_edit',
				'language' => $language,
				'modified' => (string) get_post_modified_time( 'U', true, $post_id ) );
			$queued = false;
			foreach ( $state['targets'] as $index => $existing ) {
				if ( $index >= absint( $state['offset'] ?? 0 ) && (string) $existing['url'] === $url ) {
					$state['targets'][ $index ] = $target;
					$queued = true;
					break;
				}
			}
			if ( ! $queued ) {
				$state['targets'][] = $target;
			}
		}
		$state['updated_at'] = time();
		update_option( 'siteassure_form_frontend_discovery_state_v5', $state, false );
		delete_option( 'siteassure_form_frontend_discovery_completed_at_v5' );
		if ( ! wp_next_scheduled( 'siteassure_discover_form_placements_batch' ) ) {
			wp_schedule_single_event( time() + 30, 'siteassure_discover_form_placements_batch' );
		}
		$this->cf7_forms_cache = null;
	}

	/** Re-read an edit deferred while a discovery batch held its lock. */
	public function discover_edited_form_page( $post_id ) {
		$post = get_post( $post_id );
		if ( $post ) {
			$this->schedule_form_discovery_for_post( $post_id, $post );
		} else {
			$this->remove_form_discovery_post( $post_id );
		}
	}

	/** Remove an unpublished/deleted placement without cancelling the rest of discovery. */
	public function remove_form_discovery_post( $post_id ) {
		if ( get_transient( 'siteassure_form_frontend_discovery_lock_v5' ) ) {
			$args = array( absint( $post_id ) );
			if ( ! wp_next_scheduled( 'siteassure_discover_edited_form_page', $args ) ) {
				wp_schedule_single_event( time() + 30, 'siteassure_discover_edited_form_page', $args );
			}
			return;
		}
		$this->remove_frontend_placements_for_post( absint( $post_id ) );
		$state = get_option( 'siteassure_form_frontend_discovery_state_v5', array() );
		if ( is_array( $state ) && empty( $state['complete'] ) && isset( $state['map'] ) ) {
			$state['map'] = $this->get_frontend_form_placement_map();
			update_option( 'siteassure_form_frontend_discovery_state_v5', $state, false );
		}
		$this->cf7_forms_cache = null;
	}

	/** Remove durable rendered placements associated with a deleted post. */
	private function remove_frontend_placements_for_post( $post_id ) {
		$map = $this->get_frontend_form_placement_map();
		foreach ( $map as $provider => &$forms ) {
			foreach ( $forms as $identifier => &$placements ) {
				foreach ( $placements as $placement_key => $placement ) {
					if ( absint( $placement['id'] ?? 0 ) === $post_id ) {
						unset( $placements[ $placement_key ] );
					}
				}
				if ( empty( $placements ) ) {
					unset( $forms[ $identifier ] );
				}
			}
			unset( $placements );
			if ( empty( $forms ) ) {
				unset( $map[ $provider ] );
			}
		}
		unset( $forms );
		$map = $this->normalize_frontend_placement_map( $map );
		update_option( 'siteassure_form_frontend_placements_v5', $map, false );
		set_transient( 'siteassure_form_frontend_placements_v5', $map, 12 * HOUR_IN_SECONDS );
		$this->frontend_placement_map = $map;
	}

	/**
	 * Return rendered placements for one supported provider form.
	 *
	 * @param string    $provider Provider key.
	 * @param int|string $form_id Form identifier.
	 * @param array     $identifiers Alternate provider identifiers.
	 * @return array
	 */
	public function get_rendered_form_placements( $provider, $form_id, $identifiers = array() ) {
		$provider = sanitize_key( $provider );
		$map      = $this->get_frontend_form_placement_map();
		$keys     = array_values( array_unique( array_merge( array( (string) $form_id ), (array) $identifiers ) ) );
		$found    = array();

		foreach ( $keys as $identifier ) {
			$key = $this->resolve_discovery_form_id( $provider, $identifier );
			if ( '' === $key || empty( $map[ $provider ][ $key ] ) ) {
				continue;
			}
			foreach ( (array) $map[ $provider ][ $key ] as $placement ) {
				$placement['discovered_rendered'] = true;
				$placement_key = ! empty( $placement['url'] ) ? strtolower( untrailingslashit( $placement['url'] ) ) : 'post:' . absint( $placement['id'] ?? 0 );
				$found[ $placement_key ] = $placement;
			}
		}

		return array_values( $found );
	}

	/**
	 * Return every rendered provider identifier observed at one public URL.
	 *
	 * This lets an adapter distinguish one shared rendered form from two
	 * genuinely independent forms that happen to have similar saved settings.
	 *
	 * @param string $provider Provider key.
	 * @param string $url Public page URL.
	 * @return array
	 */
	public function get_rendered_form_identifiers_for_url( $provider, $url ) {
		$provider   = sanitize_key( $provider );
		$target_url = strtolower( untrailingslashit( esc_url_raw( $url ) ) );
		$map        = $this->get_frontend_form_placement_map();
		$found      = array();
		if ( ! $provider || ! $target_url || empty( $map[ $provider ] ) ) {
			return $found;
		}

		foreach ( (array) $map[ $provider ] as $identifier => $placements ) {
			foreach ( (array) $placements as $placement ) {
				$placement_url = ! empty( $placement['url'] ) ? strtolower( untrailingslashit( esc_url_raw( $placement['url'] ) ) ) : '';
				if ( $target_url === $placement_url ) {
					$found[] = strtolower( trim( (string) $identifier ) );
					break;
				}
			}
		}

		return array_values( array_unique( array_filter( $found, 'strlen' ) ) );
	}

	/**
	 * Merge rendered frontend placements into an existing placement list.
	 *
	 * @param string    $provider Provider key.
	 * @param int|string $form_id Form identifier.
	 * @param array     $placements Existing placements.
	 * @param array     $identifiers Alternate identifiers.
	 * @return array
	 */
	public function merge_rendered_form_placements( $provider, $form_id, $placements, $identifiers = array() ) {
		$merged = array();
		$has_popup_template = false;
		foreach ( array_merge( (array) $placements, $this->get_rendered_form_placements( $provider, $form_id, $identifiers ) ) as $placement ) {
			$key = ! empty( $placement['url'] ) ? strtolower( untrailingslashit( $placement['url'] ) ) : 'post:' . absint( $placement['id'] ?? 0 );
			if ( '' !== $key ) {
				$merged[ $key ] = $placement;
			}
			$has_popup_template = $has_popup_template || ( 'popup' === ( $placement['type'] ?? '' ) && ! empty( $placement['is_template'] ) );
		}
		if ( $has_popup_template ) {
			// A site-wide popup may have hundreds of rendered placements. Use the
			// homepage first when discovery has confirmed this exact form there.
			$home = strtolower( untrailingslashit( home_url( '/' ) ) );
			if ( ! empty( $merged[ $home ]['discovered_rendered'] ) && empty( $merged[ $home ]['is_template'] ) ) {
				$merged = array( $home => $merged[ $home ] ) + $merged;
			}
		}
		// A language-dependent storage candidate must not displace an observed
		// public location merely because it appeared first in the database query.
		$languages = SiteAssure_Utils::wpglobus_form_languages();
		if ( ! $languages ) {
			return array_values( $merged );
		}
		$verified = array_filter( $merged, static function ( $placement ) { return ! empty( $placement['discovered_rendered'] ); } );
		$preferred = array();
		if ( $languages ) {
			$settings = SiteAssure_Utils::get_settings();
			$form_key = $this->form_key( $provider, $form_id );
			$runtime = $this->get_form_runtime( $form_key );
			$preferred_url = $settings['form_monitor_urls'][ $form_key ] ?? '';
			if ( ! $preferred_url && 'pass' === ( $runtime['presence_status'] ?? '' ) ) {
				$preferred_url = $runtime['presence_url'] ?? '';
			}
			$preferred_key = strtolower( untrailingslashit( (string) $preferred_url ) );
			if ( $preferred_key && isset( $merged[ $preferred_key ] ) ) {
				$preferred[ $preferred_key ] = $merged[ $preferred_key ];
			}
			foreach ( $languages as $language ) {
				foreach ( $verified as $key => $placement ) {
					if ( SiteAssure_Utils::form_url_language( $placement['url'] ?? '' ) === $language ) {
						$preferred[ $key ] = $placement;
					}
				}
			}
		}
		return array_values( $preferred + $verified + $merged );
	}

	/**
	 * Read the cached builder-neutral frontend placement map.
	 *
	 * @return array
	 */
	private function get_frontend_form_placement_map() {
		if ( is_array( $this->frontend_placement_map ) ) {
			return $this->frontend_placement_map;
		}
		$cached = get_transient( 'siteassure_form_frontend_placements_v5' );
		if ( is_array( $cached ) ) {
			// Lazily migrate maps created by earlier 0.16.0 builds from the
			// expiring transient into durable last-known placement storage.
			if ( ! is_array( get_option( 'siteassure_form_frontend_placements_v5', null ) ) ) {
				update_option( 'siteassure_form_frontend_placements_v5', $cached, false );
			}
		} else {
			$cached = get_option( 'siteassure_form_frontend_placements_v5', array() );
		}
		$cached     = is_array( $cached ) ? $cached : array();
		$normalized = $this->normalize_frontend_placement_map( $cached );
		if ( $normalized !== $cached ) {
			update_option( 'siteassure_form_frontend_placements_v5', $normalized, false );
			set_transient( 'siteassure_form_frontend_placements_v5', $normalized, 12 * HOUR_IN_SECONDS );
		}
		$this->frontend_placement_map = $normalized;
		return $this->frontend_placement_map;
	}

	/** Read-only public placements used by background discovery notifications. */
	public function get_detected_form_placements() { return $this->get_frontend_form_placement_map(); }

	/** Restart even a partially completed old sweep, without racing its active batch. */
	public function upgrade_elementor_discovery() {
		if ( get_transient( 'siteassure_form_frontend_discovery_lock_v5' ) ) {
			if ( ! wp_next_scheduled( 'siteassure_upgrade_elementor_discovery' ) ) wp_schedule_single_event( time() + 45, 'siteassure_upgrade_elementor_discovery' );
			return;
		}
		$this->clear_frontend_form_placement_cache( 0, true );
		$this->start_background_form_discovery();
	}

	/** Start a fresh bounded sweep without interrupting an active scan. */
	public function start_background_form_discovery() {
		$status = $this->get_form_location_discovery_status();
		if ( 'running' === $status['status'] ) {
			if ( ! wp_next_scheduled( 'siteassure_discover_form_placements_batch' ) ) wp_schedule_single_event( time() + 30, 'siteassure_discover_form_placements_batch' );
			return;
		}
		$this->clear_frontend_form_placement_cache( 0, true );
		$this->initialize_form_location_discovery( 'smart' );
	}

	/**
	 * Return discovery progress for the Forms screen.
	 *
	 * @return array
	 */
	public function get_form_location_discovery_status() {
		$state      = get_option( 'siteassure_form_frontend_discovery_state_v5', array() );
		$cached_map = get_transient( 'siteassure_form_frontend_placements_v5' );
		$has_cache  = is_array( $cached_map );
		if ( ! $has_cache ) {
			$persistent_map = get_option( 'siteassure_form_frontend_placements_v5', null );
			if ( is_array( $persistent_map ) ) {
				$cached_map = $persistent_map;
				$has_cache  = true;
			}
		}
		if ( is_array( $state ) && ! empty( $state['complete'] ) && ! $has_cache ) {
			$state = array();
		}

		$map = $has_cache ? $cached_map : array();
		$count_map = is_array( $state['map'] ?? null ) ? $state['map'] : $map;
		$found = $this->count_frontend_form_placements( $this->normalize_frontend_placement_map( $count_map ) );

		if ( ! is_array( $state ) || empty( $state ) ) {
			$completed_at = $has_cache ? absint( get_option( 'siteassure_form_frontend_discovery_completed_at_v5', 0 ) ) : 0;
			return array(
				'status'       => $has_cache ? 'complete' : 'idle',
				'processed'    => 0,
				'total'        => 0,
				'percent'      => $has_cache ? 100 : 0,
				'found'        => $found,
				'completed_at' => $completed_at,
				'started_at' => 0,
				'incremental' => false,
				'placements_hash' => '',
				'last_error'   => '',
				'mode'         => 'smart',
				'failures'     => 0,
			);
		}

		$total     = absint( $state['total'] ?? count( (array) ( $state['targets'] ?? array() ) ) );
		$processed = min( $total, absint( $state['offset'] ?? 0 ) );
		$status    = ! empty( $state['complete'] ) ? 'complete' : 'running';

		return array(
			'status'       => $status,
			'processed'    => $processed,
			'total'        => $total,
			'percent'      => $total ? min( 100, (int) floor( ( $processed / $total ) * 100 ) ) : ( 'complete' === $status ? 100 : 0 ),
			'found'        => $found,
			'completed_at' => absint( $state['completed_at'] ?? 0 ),
			'started_at' => absint( $state['started_at'] ?? 0 ),
			'incremental' => ! empty( $state['incremental'] ),
			'placements_hash' => (string) ( $state['placements_hash'] ?? '' ),
			'last_error'   => sanitize_text_field( $state['last_error'] ?? '' ),
			'mode'         => isset( $state['mode'] ) && 'full' === $state['mode'] ? 'full' : 'smart',
			'failures'     => absint( $state['failures'] ?? 0 ),
			'observations' => (array) ( $state['observations'] ?? array() ),
		);
	}

	/** AJAX: initialize or refresh form-location discovery. */
	public function ajax_start_form_location_discovery() {
		check_ajax_referer( 'siteassure_admin', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to discover form locations.', 'site-assurance' ) ), 403 );
		}

		$force = ! empty( $_POST['force'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$mode  = isset( $_POST['mode'] ) && 'full' === sanitize_key( wp_unslash( $_POST['mode'] ) ) ? 'full' : 'smart'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( $force ) {
			// A manual refresh must refetch frontend HTML instead of reusing a
			// seven-day result that may predate a provider or markup change.
			$this->clear_frontend_form_placement_cache( 0, true );
		}
		$state = $this->initialize_form_location_discovery( $mode );
		wp_send_json_success( $this->format_form_location_discovery_response( $state ) );
	}

	/** AJAX: process one small frontend discovery batch. */
	public function ajax_run_form_location_discovery_batch() {
		check_ajax_referer( 'siteassure_admin', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to discover form locations.', 'site-assurance' ) ), 403 );
		}
		$state = $this->process_form_location_discovery_batch( 4, 12 );
		wp_send_json_success( $this->format_form_location_discovery_response( $state ) );
	}

	/** Secondary WP-Cron continuation for discovery interrupted by navigation. */
	public function run_form_location_discovery_cron_batch() {
		$state = $this->process_form_location_discovery_batch( 3, 10 );
		if ( empty( $state['complete'] ) && ! wp_next_scheduled( 'siteassure_discover_form_placements_batch' ) ) {
			wp_schedule_single_event( time() + 30, 'siteassure_discover_form_placements_batch' );
		}
	}

	/** Initialize the page-builder-neutral target queue. */
	private function initialize_form_location_discovery( $mode = 'smart' ) {
		$mode  = 'full' === sanitize_key( $mode ) ? 'full' : 'smart';
		$state = get_option( 'siteassure_form_frontend_discovery_state_v5', array() );
		if ( is_array( $state ) && ! empty( $state['targets'] ) && empty( $state['complete'] ) ) {
			return $state;
		}

		$targets      = $this->build_form_location_discovery_targets( $mode );
		$existing_map = $this->get_frontend_form_placement_map();
		$state        = array(
			'targets'    => $targets,
			'initial_form_keys' => $this->located_form_keys( $existing_map ),
			'offset'     => 0,
			'map'        => is_array( $existing_map ) ? $existing_map : array(),
			'mode'       => $mode,
			'started_at' => time(),
			'updated_at' => time(),
			'complete'   => empty( $targets ),
			'last_error' => '',
			'failures'   => 0,
		);
		update_option( 'siteassure_form_frontend_discovery_state_v5', $state, false );
		delete_option( 'siteassure_form_frontend_discovery_completed_at_v5' );
		set_transient( 'siteassure_form_frontend_placements_v5', $state['map'], 12 * HOUR_IN_SECONDS );

		if ( $targets && ! wp_next_scheduled( 'siteassure_discover_form_placements_batch' ) ) {
			wp_schedule_single_event( time() + 60, 'siteassure_discover_form_placements_batch' );
		}
		return $state;
	}

	/**
	 * Build a builder-neutral discovery queue.
	 *
	 * Smart mode scans all pages and business-critical URLs, then samples up to
	 * ten entries from every other public post type. Full mode retains the
	 * comprehensive crawl for unusual websites where a form is embedded in one
	 * isolated product or custom-post entry.
	 *
	 * @param string $mode smart or full.
	 * @return array
	 */
	private function build_form_location_discovery_targets( $mode = 'smart' ) {
		global $wpdb;

		$mode       = 'full' === sanitize_key( $mode ) ? 'full' : 'smart';
		$targets    = array();
		$seen       = array();
		$home_parts    = wp_parse_url( home_url( '/' ) );
		$template_types = $this->form_template_post_types();
		$add_one        = function ( $url, $post_id = 0, $title = '', $type = 'page', $reason = 'content' ) use ( &$targets, &$seen, $home_parts, $template_types ) {
			$type = sanitize_key( $type ) ?: 'page';
			if ( in_array( $type, $template_types, true ) || ( $post_id && in_array( get_post_type( $post_id ), $template_types, true ) ) ) {
				return;
			}
			$url = esc_url_raw( $url );
			if ( ! $url ) {
				return;
			}
			$url_parts = wp_parse_url( $url );
			if ( empty( $url_parts['host'] ) || empty( $home_parts['host'] ) || strtolower( $url_parts['host'] ) !== strtolower( $home_parts['host'] ) ) {
				return;
			}
			$url_port  = isset( $url_parts['port'] ) ? absint( $url_parts['port'] ) : ( isset( $url_parts['scheme'] ) && 'http' === strtolower( $url_parts['scheme'] ) ? 80 : 443 );
			$home_port = isset( $home_parts['port'] ) ? absint( $home_parts['port'] ) : ( isset( $home_parts['scheme'] ) && 'http' === strtolower( $home_parts['scheme'] ) ? 80 : 443 );
			if ( $url_port !== $home_port ) {
				return;
			}
			$key = strtolower( untrailingslashit( $url ) );
			if ( isset( $seen[ $key ] ) ) {
				return;
			}
			$seen[ $key ] = true;
			$targets[]    = array(
				'id'       => absint( $post_id ),
				'title'    => $title ? sanitize_text_field( $title ) : __( 'Homepage', 'site-assurance' ),
				'type'     => $type,
				'url'      => $url,
				'reason'   => sanitize_key( $reason ) ?: 'content',
				'modified' => $post_id ? (string) get_post_modified_time( 'U', true, $post_id ) : '',
			);
		};
		$add = static function ( $url, $post_id = 0, $title = '', $type = 'page', $reason = 'content' ) use ( $add_one ) {
			// Keep the original same-site boundary before resolving a menu/post ID.
			if ( ! SiteAssure_Utils::sanitize_form_monitor_url( $url ) ) {
				return;
			}
			foreach ( SiteAssure_Utils::form_page_language_urls( $post_id, $url ) as $localized_url ) {
				$add_one( $localized_url, $post_id, $title, $type, $reason );
			}
		};

		$front_id = absint( get_option( 'page_on_front' ) );
		$add( home_url( '/' ), $front_id, $front_id ? get_the_title( $front_id ) : __( 'Homepage', 'site-assurance' ), 'page', 'homepage' );
		$posts_page_id = absint( get_option( 'page_for_posts' ) );
		if ( $posts_page_id ) {
			$add( SiteAssure_Utils::form_page_permalink( $posts_page_id ), $posts_page_id, get_the_title( $posts_page_id ), 'page', 'posts_page' );
		}

		$settings = SiteAssure_Utils::get_settings();
		foreach ( (array) ( $settings['critical_pages'] ?? array() ) as $critical_page ) {
			$add( $critical_page['url'] ?? '', absint( $critical_page['post_id'] ?? 0 ), $critical_page['label'] ?? '', 'page', 'critical' );
		}

		if ( SiteAssure_Utils::is_woocommerce_active() ) {
			foreach ( array( 'shop', 'cart', 'checkout', 'myaccount' ) as $page_key ) {
				$page_id = 'shop' === $page_key ? absint( wc_get_page_id( 'shop' ) ) : absint( wc_get_page_id( $page_key ) );
				if ( $page_id > 0 ) {
					$add( SiteAssure_Utils::form_page_permalink( $page_id ), $page_id, get_the_title( $page_id ), 'page', 'woocommerce' );
				}
			}
		}

		// Assigned menus come before ordinary pages. Unused saved menus are lower
		// priority; public rendered header/footer links refine this after the homepage.
		$assigned_menus = array_map( 'absint', array_values( (array) get_nav_menu_locations() ) );
		$other_menu_targets = array();
		foreach ( (array) wp_get_nav_menus() as $menu ) {
			foreach ( (array) wp_get_nav_menu_items( $menu->term_id ) as $item ) {
				$menu_target = $this->frontend_discovery_target( $item->url ?? '', $item->title ?? '', 'menu_assigned' );
				if ( ! $menu_target ) {
					continue;
				}
				if ( in_array( absint( $menu->term_id ), $assigned_menus, true ) ) {
					$add( $menu_target['url'], $menu_target['id'], $menu_target['title'], $menu_target['type'], 'menu_assigned' );
				} else {
					$other_menu_targets[] = $menu_target;
				}
			}
		}

		$post_types = get_post_types( array( 'public' => true ), 'names' );
		unset( $post_types['attachment'], $post_types['wpcf7_contact_form'], $post_types['wpforms'], $post_types['product_variation'] );
		foreach ( $template_types as $template_type ) {
			unset( $post_types[ $template_type ] );
		}
		$post_types = array_values( array_unique( array_merge( array( 'page', 'post' ), array_values( $post_types ) ) ) );

		// Every regular page is scanned because forms are frequently placed on one-off
		// landing, quote, registration, and campaign pages.
		$page_ids = get_posts(
			array(
				'post_type'              => 'page',
				'post_status'            => 'publish',
				'posts_per_page'         => -1,
				'orderby'                => array( 'menu_order' => 'ASC', 'title' => 'ASC' ),
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		foreach ( (array) $page_ids as $post_id ) {
			$add( SiteAssure_Utils::form_page_permalink( $post_id ), $post_id, get_the_title( $post_id ), 'page', 'all_pages' );
		}

		// Stored provider references are cheap targeted candidates and do not require
		// understanding how a particular page builder serializes its modules.
		$search_types = array_values( array_diff( $post_types, array( 'page' ) ) );
		if ( $search_types ) {
			$placeholders = implode( ',', array_fill( 0, count( $search_types ), '%s' ) );
			$needles      = array( 'wpcf7', 'contact-form-7', 'wpforms', 'gravityform', 'gform_', 'formidable', 'frm_form_', 'ninja_form', 'nf-form-', 'elementor-form', 'et_pb_contact_form', 'divi/contact-form' );
			$conditions   = array();
			$args         = array_merge( array( $wpdb->posts ), $search_types );
			foreach ( $needles as $needle ) {
				$conditions[] = 'post_content LIKE %s';
				$args[]       = '%' . $wpdb->esc_like( $needle ) . '%';
			}
			$sql = "SELECT ID FROM %i WHERE post_status = 'publish' AND post_type IN ({$placeholders}) AND (" . implode( ' OR ', $conditions ) . ') ORDER BY post_modified_gmt DESC LIMIT 100';
			// Only generated placeholders are joined; all post types, LIKE patterns, and the table identifier are prepared.
			$candidate_ids = $wpdb->get_col( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
			foreach ( (array) $candidate_ids as $post_id ) {
				$post = get_post( $post_id );
				if ( $post ) {
					$add( SiteAssure_Utils::form_page_permalink( $post_id ), $post_id, get_the_title( $post_id ), $post->post_type, 'provider_reference' );
				}
			}
		}

		foreach ( $post_types as $post_type ) {
			if ( 'page' === $post_type ) {
				continue;
			}
			$post_type_object = get_post_type_object( $post_type );
			if ( $post_type_object && ! empty( $post_type_object->has_archive ) ) {
				$add( get_post_type_archive_link( $post_type ), 0, sprintf( /* translators: %s: post type label. */ __( '%s archive', 'site-assurance' ), $post_type_object->labels->name ), $post_type, 'archive' );
			}

			if ( 'full' === $mode ) {
				$ids = get_posts(
					array(
						'post_type'              => $post_type,
						'post_status'            => 'publish',
						'posts_per_page'         => -1,
						'orderby'                => 'modified',
						'order'                  => 'DESC',
						'fields'                 => 'ids',
						'no_found_rows'          => true,
						'update_post_meta_cache' => false,
						'update_post_term_cache' => false,
					)
				);
			} else {
				$ids = $this->representative_post_type_sample( $post_type, 10 );
			}

			foreach ( (array) $ids as $post_id ) {
				$add( SiteAssure_Utils::form_page_permalink( $post_id ), $post_id, get_the_title( $post_id ), $post_type, 'sample' );
			}
		}

		foreach ( $other_menu_targets as $menu_target ) {
			$add( $menu_target['url'], $menu_target['id'], $menu_target['title'], $menu_target['type'], 'menu_unused' );
		}

		$max_urls = 'full' === $mode
			? max( 500, absint( apply_filters( 'siteassure_form_location_discovery_full_max_urls', 5000 ) ) )
			: max( 100, absint( apply_filters( 'siteassure_form_location_discovery_smart_max_urls', 1000 ) ) );

		return array_slice( $targets, 0, $max_urls );
	}

	/** Revisit all WPGlobus languages once, retaining the last known placement map. */
	public function upgrade_multilingual_form_discovery() {
		if ( ! SiteAssure_Utils::wpglobus_form_languages() ) {
			return;
		}
		if ( get_transient( 'siteassure_form_frontend_discovery_lock_v5' ) ) {
			if ( ! wp_next_scheduled( 'siteassure_upgrade_multilingual_form_discovery' ) ) {
				wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'siteassure_upgrade_multilingual_form_discovery' );
			}
			return;
		}
		$this->clear_frontend_form_placement_cache( 0, true );
		delete_option( 'siteassure_form_frontend_initial_discovery_v1' );
		if ( ! wp_next_scheduled( 'siteassure_discover_form_placements_batch' ) ) {
			wp_schedule_single_event( time() + 30, 'siteassure_discover_form_placements_batch' );
		}
	}

	/** Rebuild unverified legacy placements once when upgrading URL attribution. */
	public function upgrade_form_url_discovery() {
		if ( get_transient( 'siteassure_form_frontend_discovery_lock_v5' ) ) {
			if ( ! wp_next_scheduled( 'siteassure_upgrade_form_url_discovery' ) ) {
				wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'siteassure_upgrade_form_url_discovery' );
			}
			return;
		}
		$this->clear_frontend_form_placement_cache( 0, true );
		delete_option( 'siteassure_form_frontend_placements_v5' );
		delete_transient( 'siteassure_form_frontend_placements_v5' );
		delete_option( 'siteassure_form_frontend_initial_discovery_v1' );
		$this->frontend_placement_map = null;
		// Build the queue in cron (or AJAX) after all post types are registered;
		// the plugin's version-upgrade hook runs early during init.
		if ( ! wp_next_scheduled( 'siteassure_discover_form_placements_batch' ) ) {
			wp_schedule_single_event( time() + 30, 'siteassure_discover_form_placements_batch' );
		}
	}

	/** Resolve relative links and remove transport-only parameters and fragments. */
	private function frontend_discovery_url( $url, $base_url = '' ) {
		$url = trim( (string) $url );
		if ( '' === $url || '#' === substr( $url, 0, 1 ) ) {
			return '';
		}
		if ( ! preg_match( '#^[a-z][a-z0-9+.-]*:#i', $url ) ) {
			$url = WP_Http::make_absolute_url( $url, $base_url ?: home_url( '/' ) );
		}
		$url = SiteAssure_Utils::sanitize_form_monitor_url( $url );
		if ( ! $url ) {
			return '';
		}
		$url = remove_query_arg( '_siteassure_form_discovery', preg_replace( '/#.*$/', '', $url ) );
		return SiteAssure_Utils::sanitize_form_monitor_url( $url );
	}

	/** Resolve destination metadata, never borrowing a redirected source post ID. */
	private function frontend_discovery_target( $url, $title = '', $reason = 'navigation' ) {
		$url = $this->frontend_discovery_url( $url );
		if ( ! $url ) {
			return array();
		}
		$post_id = absint( url_to_postid( $url ) );
		$post = $post_id ? get_post( $post_id ) : null;
		if ( $post_id && ( ! $post || 'publish' !== $post->post_status || ! empty( $post->post_password )
			|| ! is_post_type_viewable( $post->post_type ) || in_array( $post->post_type, $this->form_template_post_types(), true ) ) ) {
			return array();
		}
		return array(
			'id' => $post_id, 'url' => $url, 'type' => $post ? sanitize_key( $post->post_type ) : 'page',
			'title' => $post ? sanitize_text_field( get_the_title( $post_id ) ) : sanitize_text_field( $title ?: wp_parse_url( $url, PHP_URL_PATH ) ),
			'reason' => sanitize_key( $reason ),
			'modified' => $post_id ? (string) get_post_modified_time( 'U', true, $post_id ) : '',
		);
	}

	/** Read the final response URL and ordered HTTP redirect observations. */
	private function frontend_discovery_response_location( $response ) {
		$wrapper = $response['http_response'] ?? null;
		if ( ! is_object( $wrapper ) || ! is_callable( array( $wrapper, 'get_response_object' ) ) ) {
			// A synthetic/cache response without URL metadata cannot prove placement.
			return array( 'url' => '', 'redirects' => array(), 'verified' => false );
		}
		$http = $wrapper->get_response_object();
		if ( ! is_object( $http ) ) {
			return array( 'url' => '', 'redirects' => array(), 'verified' => false );
		}
		$redirects = array();
		foreach ( array_slice( array_reverse( (array) ( $http->history ?? array() ) ), 0, 3 ) as $previous ) {
			if ( is_object( $previous ) ) {
				$source = $this->frontend_discovery_url( $previous->url ?? '' );
				if ( $source ) {
					$redirects[] = array( 'url' => $source, 'status' => absint( $previous->status_code ?? 0 ) );
				}
			}
		}
		$observed_url = SiteAssure_Utils::sanitize_monitor_url( $http->url ?? '' );
		return array( 'url' => $this->frontend_discovery_url( $observed_url ), 'redirects' => $redirects,
			'observed_url' => preg_replace( '/[?#].*$/', '', $observed_url ),
			'verified' => ! empty( $http->url ) );
	}

	/** Extract bounded public navigation without an additional frontend request. */
	private function frontend_discovery_navigation( $body, $base_url ) {
		if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return array();
		}
		$processor = new WP_HTML_Tag_Processor( (string) $body );
		$stack = array();
		$links = array();
		$void_tags = array( 'AREA', 'BASE', 'BR', 'COL', 'EMBED', 'HR', 'IMG', 'INPUT', 'LINK', 'META', 'PARAM', 'SOURCE', 'TRACK', 'WBR' );
		while ( $processor->next_tag( array( 'tag_closers' => 'visit' ) ) && count( $links ) < 200 ) {
			$tag = $processor->get_tag();
			if ( $processor->is_tag_closer() ) {
				for ( $index = count( $stack ) - 1; $index >= 0; $index-- ) {
					if ( $stack[ $index ]['tag'] === $tag ) {
						$stack = array_slice( $stack, 0, $index );
						break;
					}
				}
				continue;
			}
			$parent = $stack ? $stack[ count( $stack ) - 1 ] : array( 'active' => false );
			$role = strtolower( (string) $processor->get_attribute( 'role' ) );
			$id = strtolower( (string) $processor->get_attribute( 'id' ) );
			$classes = strtolower( (string) $processor->get_attribute( 'class' ) );
			$active = $parent['active'] || in_array( $tag, array( 'HEADER', 'FOOTER', 'NAV' ), true )
				|| in_array( $role, array( 'banner', 'contentinfo', 'navigation' ), true )
				|| in_array( $id, array( 'main-header', 'top-header', 'main-footer', 'site-header', 'site-footer', 'masthead', 'colophon' ), true )
				|| preg_match( '/(?:^|\s)(?:elementor-location-header|elementor-location-footer|site-header|site-footer|et-l--header|et-l--footer)(?:\s|$)/', $classes );
			if ( 'A' === $tag && $active ) {
				$href = $processor->get_attribute( 'href' );
				$url = is_string( $href ) ? $this->frontend_discovery_url( $href, $base_url ) : '';
				if ( $url && ! preg_match( '/\.(?:pdf|zip|jpe?g|png|gif|svg|webp|mp4|mp3)$/i', (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) {
					$links[ strtolower( untrailingslashit( $url ) ) ] = $url;
				}
			}
			if ( ! in_array( $tag, $void_tags, true ) ) {
				$stack[] = array( 'tag' => $tag, 'active' => (bool) $active );
			}
		}
		return array_values( $links );
	}

	/** Follow navigation from the homepage and the pages it links to. */
	private function prioritize_frontend_navigation( $targets, $offset, $links, $mode, $follow_linked_navigation ) {
		$completed = array_slice( $targets, 0, $offset );
		$remaining = array_slice( $targets, $offset );
		$seen = array();
		foreach ( $completed as $target ) {
			$seen[ strtolower( untrailingslashit( $target['url'] ) ) ] = true;
		}
		$pending = array();
		foreach ( $remaining as $index => $target ) {
			$pending[ strtolower( untrailingslashit( $target['url'] ) ) ] = $index;
		}
		$navigation = array();
		foreach ( (array) $links as $url ) {
			$key = strtolower( untrailingslashit( $url ) );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			if ( isset( $pending[ $key ] ) ) {
				if ( ! $follow_linked_navigation ) {
					continue;
				}
				$index = $pending[ $key ];
				$remaining[ $index ]['scan_navigation'] = true;
				$target = $remaining[ $index ];
				$target['reason'] = 'navigation';
			} else {
				$target = $this->frontend_discovery_target( $url );
			}
			if ( $target ) {
				$target['scan_navigation'] = $follow_linked_navigation;
				$navigation[] = $target;
			}
		}
		if ( ! $navigation ) {
			return $targets;
		}
		$critical = array();
		$menus = array();
		$others = array();
		foreach ( $remaining as $target ) {
			if ( in_array( $target['reason'] ?? '', array( 'critical', 'woocommerce', 'posts_page' ), true ) ) {
				$critical[] = $target;
			} elseif ( 'menu_assigned' === ( $target['reason'] ?? '' ) ) {
				$menus[] = $target;
			} else {
				$others[] = $target;
			}
		}
		$ordered = $completed;
		foreach ( array_merge( $critical, $navigation, $menus, $others ) as $target ) {
			$key = strtolower( untrailingslashit( $target['url'] ) );
			if ( ! isset( $seen[ $key ] ) ) {
				$seen[ $key ] = true;
				$ordered[] = $target;
			}
		}
		$max_urls = 'full' === $mode
			? max( 500, absint( apply_filters( 'siteassure_form_location_discovery_full_max_urls', 5000 ) ) )
			: max( 100, absint( apply_filters( 'siteassure_form_location_discovery_smart_max_urls', 1000 ) ) );
		return array_slice( $ordered, 0, $max_urls );
	}

	/** Return a varied sample from a public post type. */
	private function representative_post_type_sample( $post_type, $limit = 10 ) {
		$limit = max( 1, absint( $limit ) );
		$ids   = array();
		$queries = array(
			array( 'orderby' => 'date', 'order' => 'DESC', 'posts_per_page' => 3 ),
			array( 'orderby' => 'modified', 'order' => 'DESC', 'posts_per_page' => 3 ),
			array( 'orderby' => 'date', 'order' => 'ASC', 'posts_per_page' => 2 ),
			array( 'orderby' => 'rand', 'order' => 'DESC', 'posts_per_page' => 2 ),
		);
		foreach ( $queries as $query ) {
			$query += array(
				'post_type'              => $post_type,
				'post_status'            => 'publish',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			);
			$ids = array_merge( $ids, (array) get_posts( $query ) );
		}
		return array_slice( array_values( array_unique( array_map( 'absint', $ids ) ) ), 0, $limit );
	}

	/** Process one bounded batch of frontend URLs. */
	private function process_form_location_discovery_batch( $batch_size, $time_limit ) {
		if ( get_transient( 'siteassure_form_frontend_discovery_lock_v5' ) ) {
			return get_option( 'siteassure_form_frontend_discovery_state_v5', array() );
		}
		set_transient( 'siteassure_form_frontend_discovery_lock_v5', 1, MINUTE_IN_SECONDS );

		$state = get_option( 'siteassure_form_frontend_discovery_state_v5', array() );
		if ( ! is_array( $state ) || empty( $state['targets'] ) ) {
			$state = $this->initialize_form_location_discovery( 'smart' );
		}

		$targets   = array_values( (array) ( $state['targets'] ?? array() ) );
		$offset    = max( 0, absint( $state['offset'] ?? 0 ) );
		$map       = isset( $state['map'] ) && is_array( $state['map'] ) ? $state['map'] : array();
		if ( ! isset( $state['initial_form_keys'] ) ) {
			$state['initial_form_keys'] = $this->located_form_keys( $map );
		}
		$url_cache = get_option( 'siteassure_form_frontend_url_cache_v5', array() );
		$url_cache = is_array( $url_cache ) ? $url_cache : array();
		$started   = microtime( true );
		$handled   = 0;
		$merge_found = function ( $found, $target, $url ) use ( &$map ) {
			foreach ( (array) $found as $provider => $identifiers ) {
				foreach ( (array) $identifiers as $identifier ) {
					$key = strtolower( trim( (string) $identifier ) );
					if ( '' === $key ) {
						continue;
					}
					if ( ! isset( $map[ $provider ] ) ) {
						$map[ $provider ] = array();
					}
					if ( ! isset( $map[ $provider ][ $key ] ) ) {
						$map[ $provider ][ $key ] = array();
					}
					$placement = array(
						'id'          => absint( $target['id'] ?? 0 ),
						'title'       => sanitize_text_field( $target['title'] ?? __( 'Frontend page', 'site-assurance' ) ),
						'type'        => sanitize_key( $target['type'] ?? 'page' ),
						'url'         => $url,
						'is_template' => false,
					);
					$language = SiteAssure_Utils::form_url_language( $url );
					$placement_key = ! empty( $placement['id'] ) ? 'post:' . $placement['id'] . ( $language ? ':' . $language : '' ) : md5( strtolower( untrailingslashit( $url ) ) );
					$map[ $provider ][ $key ][ $placement_key ] = $placement;
				}
			}
		};
		$remove_url = function ( $target, $url, $match_post_id = true ) use ( &$map ) {
			$target_id = absint( $target['id'] ?? 0 );
			$url_key   = strtolower( untrailingslashit( (string) $url ) );
			$language = SiteAssure_Utils::form_url_language( $url );
			foreach ( $map as $provider => &$forms ) {
				foreach ( $forms as $identifier => &$placements ) {
					foreach ( $placements as $placement_key => $placement ) {
						$placement_id  = absint( $placement['id'] ?? 0 );
						$placement_url = strtolower( untrailingslashit( (string) ( $placement['url'] ?? '' ) ) );
						$same_language = ! $language || SiteAssure_Utils::form_url_language( $placement['url'] ?? '' ) === $language;
						if ( ( $match_post_id && $target_id && $placement_id === $target_id && $same_language ) || ( $url_key && $placement_url === $url_key ) ) {
							unset( $placements[ $placement_key ] );
						}
					}
					if ( empty( $placements ) ) {
						unset( $forms[ $identifier ] );
					}
				}
				unset( $placements );
				if ( empty( $forms ) ) {
					unset( $map[ $provider ] );
				}
			}
			unset( $forms );
		};

		$observe = function ( $found, $url, $target ) use ( &$state ) {
			$keys = array();
			foreach ( (array) $found as $provider => $identifiers ) foreach ( (array) $identifiers as $identifier ) $keys[] = sanitize_key( $provider ) . ':' . strtolower( (string) $identifier );
			$keys = array_values( array_unique( $keys ) );
			$form_keys = array_values( array_unique( array_filter( array_map( array( $this, 'resolve_discovered_form_key' ), $keys ) ) ) );
			$state['observations'][ SiteAssure_Form_Discovery::page_key( $url ) ] = array( 'forms' => $form_keys, 'checked_at' => time(), 'generation' => self::FRONTEND_FORM_EXTRACTOR_VERSION . ':' . self::FRONTEND_FORM_DISCOVERY_VERSION, 'modified' => (string) ( $target['modified'] ?? '' ) );
			return $keys;
		};
		$record_url_check = static function ( $status, $details = array() ) use ( &$targets, &$offset ) {
			if ( $offset <= self::FRONTEND_FORM_DIAGNOSTIC_URL_LIMIT ) {
				$targets[ $offset - 1 ]['url_check'] = array( 'status' => $status ) + $details + array( 'checked_at' => time() );
			}
		};

		while ( $offset < count( $targets ) && $handled < absint( $batch_size ) && ( microtime( true ) - $started ) < absint( $time_limit ) ) {
			$target = $targets[ $offset ];
			$offset++;
			$handled++;
			$url = isset( $target['url'] ) ? esc_url_raw( $target['url'] ) : '';
			if ( ! $url ) {
				$record_url_check( 'skipped', array( 'error_code' => 'missing_url' ) );
				continue;
			}
			$target_post = ! empty( $target['id'] ) ? get_post( absint( $target['id'] ) ) : null;
			if ( ! empty( $target['id'] ) && ( ! $target_post || 'publish' !== $target_post->post_status || ! empty( $target_post->post_password ) ) ) {
				$remove_url( $target, $url );
				$record_url_check( 'skipped', array( 'error_code' => 'not_public' ) );
				continue;
			}

			$cache_key    = md5( strtolower( untrailingslashit( $url ) ) );
			$cached_entry = isset( $url_cache[ $cache_key ] ) && is_array( $url_cache[ $cache_key ] ) ? $url_cache[ $cache_key ] : array();
			$is_homepage = 'homepage' === ( $target['reason'] ?? '' );
			$scan_navigation = $is_homepage || ! empty( $target['scan_navigation'] );
			$cache_fresh  = 'smart' === ( $state['mode'] ?? 'smart' )
				&& ! empty( $cached_entry['checked_at'] )
				&& absint( $cached_entry['checked_at'] ) > time() - 7 * DAY_IN_SECONDS
				&& (string) ( $cached_entry['modified'] ?? '' ) === (string) ( $target['modified'] ?? '' )
				&& self::FRONTEND_FORM_EXTRACTOR_VERSION === absint( $cached_entry['extractor_version'] ?? 0 )
				&& self::FRONTEND_FORM_DISCOVERY_VERSION === absint( $cached_entry['discovery_version'] ?? 0 )
				&& ( ! $scan_navigation || ! empty( $cached_entry['navigation_scanned'] ) )
				&& ! empty( $cached_entry['final_url'] ) && isset( $cached_entry['final_target'] )
				&& isset( $cached_entry['found'] ) && is_array( $cached_entry['found'] );
			$cached_target = $cache_fresh ? $this->frontend_discovery_target( $cached_entry['final_url'], $cached_entry['final_target']['title'] ?? '' ) : array();
			$cache_fresh = $cache_fresh && ! empty( $cached_target )
				&& (string) $cached_target['modified'] === (string) ( $cached_entry['final_target']['modified'] ?? '' );
			if ( $cache_fresh ) {
				$remove_url( $target, $url, 'content_edit' === ( $target['reason'] ?? '' ) );
				$remove_url( $cached_target, $cached_entry['final_url'], false );
				$merge_found( $cached_entry['found'], $cached_target, $cached_entry['final_url'] );
				$record_url_check( 'cached', array(
					'checked_at' => absint( $cached_entry['checked_at'] ),
					'http_status' => $cached_entry['http_status'] ?? null,
					'final_url' => $cached_entry['final_url'],
					'redirects' => $cached_entry['redirects'] ?? array(),
					'forms' => $observe( $cached_entry['found'], $cached_entry['final_url'], $cached_target ),
				) );
				if ( $scan_navigation && ! empty( $cached_entry['navigation'] ) ) {
					$targets = $this->prioritize_frontend_navigation( $targets, $offset, $cached_entry['navigation'], $state['mode'] ?? 'smart', $is_homepage );
				}
				continue;
			}

			$response = wp_safe_remote_get(
				add_query_arg( '_siteassure_form_discovery', wp_generate_password( 8, false, false ), $url ),
				array(
					'timeout'     => 4,
					'redirection' => 3,
					'user-agent'  => SiteAssure_Utils::monitoring_user_agent(),
					'headers'     => array(
						'Cache-Control' => 'no-cache, no-store, max-age=0',
						'Pragma'        => 'no-cache',
					),
				)
			);

			if ( is_wp_error( $response ) ) {
				$state['failures']   = absint( $state['failures'] ?? 0 ) + 1;
				$state['last_error'] = __( 'Some frontend URLs could not be checked. Discovery continued and they can be retried later.', 'site-assurance' );
				$record_url_check( 'request_error', array(
					'error_code' => sanitize_key( (string) $response->get_error_code() ),
					'error_message' => SiteAssure_Utils::sanitize_monitoring_diagnostic( $response->get_error_message() ),
				) );
				continue;
			}

			$code = absint( wp_remote_retrieve_response_code( $response ) );
			$location = $this->frontend_discovery_response_location( $response );
			$http_details = array(
				'http_status' => $code,
				'final_url' => $location['observed_url'] ?? '',
				'redirects' => $location['redirects'],
			);
			if ( $code < 200 || $code >= 300 ) {
				$state['failures']   = absint( $state['failures'] ?? 0 ) + 1;
				$state['last_error'] = __( 'Some frontend URLs returned an error response. Discovery continued and they can be retried later.', 'site-assurance' );
				$record_url_check( 'http_error', $http_details );
				continue;
			}

			if ( empty( $location['verified'] ) ) {
				$state['failures'] = absint( $state['failures'] ?? 0 ) + 1;
				$state['last_error'] = __( 'Some frontend response URLs could not be verified. Existing locations were kept for a later retry.', 'site-assurance' );
				$record_url_check( 'unverified_response_url', $http_details );
				continue;
			}
			$final_url = $location['url'];
			$final_target = $final_url && strtolower( untrailingslashit( $final_url ) ) === strtolower( untrailingslashit( $url ) )
				? $target : $this->frontend_discovery_target( $final_url );
			$remove_url( $target, $url, 'content_edit' === ( $target['reason'] ?? '' ) );
			if ( ! $final_url || ! $final_target ) {
				$state['failures'] = absint( $state['failures'] ?? 0 ) + 1;
				$state['last_error'] = __( 'Some frontend responses did not have a verified public URL on this website. Their forms were not recorded against the requested page.', 'site-assurance' );
				unset( $url_cache[ $cache_key ] );
				$record_url_check( 'unverified_destination', $http_details );
				continue;
			}
			$body = (string) wp_remote_retrieve_body( $response );
			$found = $this->extract_supported_form_identifiers( $body );
			$remove_url( $final_target, $final_url, false );
			$merge_found( $found, $final_target, $final_url );
			$record_url_check( 'checked', $http_details + array( 'forms' => $observe( $found, $final_url, $final_target ) ) );
			$navigation = $scan_navigation ? $this->frontend_discovery_navigation( $body, $final_url ) : array();
			if ( $navigation ) {
				$targets = $this->prioritize_frontend_navigation( $targets, $offset, $navigation, $state['mode'] ?? 'smart', $is_homepage );
			}
			$url_cache[ $cache_key ] = array(
				'modified'          => (string) ( $target['modified'] ?? '' ),
				'checked_at'         => time(),
				'extractor_version'  => self::FRONTEND_FORM_EXTRACTOR_VERSION,
				'http_status'        => $code,
				'discovery_version'  => self::FRONTEND_FORM_DISCOVERY_VERSION,
				'final_url'          => $final_url,
				'final_target'       => $final_target,
				'redirects'          => $location['redirects'],
				'navigation_scanned' => $scan_navigation,
				'navigation'         => $navigation,
				'found'              => $found,
			);

		}

		$state['targets']    = $targets;
		$state['total']      = count( $targets );
		$state['offset']     = $offset;
		$state['map']        = $map;
		$state['updated_at'] = time();
		$state['complete']   = $offset >= count( $targets );
		$visible_map = $this->normalize_frontend_placement_map( $map );
		$state['placements_hash'] = hash( 'sha256', wp_json_encode( $visible_map ) );
		if ( ! empty( $state['complete'] ) ) {
			$state['completed_at'] = time();
			$initial_keys = array_map( array( $this, 'resolve_discovered_form_key' ), (array) $state['initial_form_keys'] );
			$state['new_form_keys'] = array_values( array_diff( $this->located_form_keys( $visible_map ), $initial_keys ) );
			$state['total']        = count( $targets );
			$state['found']        = $this->count_frontend_form_placements( $visible_map );
			$state['completed_url_checks'] = array_map( static function ( $target ) {
				return array_intersect_key( $target, array_flip( array( 'id', 'url', 'reason', 'url_check' ) ) );
			}, array_slice( $targets, 0, self::FRONTEND_FORM_DIAGNOSTIC_URL_LIMIT ) );
			unset( $state['targets'], $state['map'] );
			update_option( 'siteassure_form_frontend_discovery_completed_at_v5', time(), false );
			if ( empty( $state['incremental'] ) ) {
				update_option( 'siteassure_form_frontend_initial_discovery_v1', 1, false );
			}
			wp_clear_scheduled_hook( 'siteassure_discover_form_placements_batch' );
		}

		if ( count( $url_cache ) > 1000 ) {
			uasort( $url_cache, static function ( $a, $b ) { return absint( $b['checked_at'] ?? 0 ) <=> absint( $a['checked_at'] ?? 0 ); } );
			$url_cache = array_slice( $url_cache, 0, 1000, true );
		}
		update_option( 'siteassure_form_frontend_url_cache_v5', $url_cache, false );
		update_option( 'siteassure_form_frontend_placements_v5', $visible_map, false );
		set_transient( 'siteassure_form_frontend_placements_v5', $visible_map, 12 * HOUR_IN_SECONDS );
		update_option( 'siteassure_form_frontend_discovery_state_v5', $state, false );
		$this->frontend_placement_map = $visible_map;
		delete_transient( 'siteassure_form_frontend_discovery_lock_v5' );
		if ( ! empty( $state['complete'] ) ) {
			do_action( 'siteassure_form_location_discovery_completed', $visible_map, $state );
		}

		return $state;
	}

	/** Convert keyed placement storage to arrays used by form records. */
	private function normalize_frontend_placement_map( $map ) {
		$visible = array();
		$post_urls = array();
		$template_types = $this->form_template_post_types();
		foreach ( (array) $map as $provider => $forms ) {
			$provider = sanitize_key( $provider );
			foreach ( (array) $forms as $identifier => $placements ) {
				$identifier = $this->resolve_discovery_form_id( $provider, $identifier );
				if ( '' === $identifier || ( 'elementor' === $provider && ! SiteAssure_Utils::elementor_form_identity_parts( $identifier )['document_id'] ) ) {
					continue;
				}
				foreach ( (array) $placements as $placement ) {
					if ( ! is_array( $placement ) ) {
						continue;
					}
					$type        = sanitize_key( $placement['type'] ?? '' );
					$post_id     = absint( $placement['id'] ?? 0 );
					$post_type_value = $post_id ? get_post_type( $post_id ) : '';
					$post_type   = is_string( $post_type_value ) ? sanitize_key( $post_type_value ) : '';
					$url         = esc_url_raw( $placement['url'] ?? '' );
					$url_path    = strtolower( (string) wp_parse_url( $url, PHP_URL_PATH ) );
					$is_template = ! empty( $placement['is_template'] )
						|| in_array( $type, $template_types, true )
						|| in_array( $post_type, $template_types, true )
						|| ( $post_type && ! is_post_type_viewable( $post_type ) )
						|| ( $url_path && preg_match( '#/(?:et_pb_layout|et_theme_builder|et_template|et_header_layout|et_body_layout|et_footer_layout|elementor_library|fl-builder-template|fl-theme-layout)/#', trailingslashit( $url_path ) ) );
					$placement['type']        = $post_type ?: $type;
					$placement['url']         = $is_template ? '' : $url;
					$placement['is_template'] = (bool) $is_template;
					// Keep one placement per destination post and WPGlobus language;
					// query variants still retain only the latest verified URL.
					$url_key = $placement['url'] ? strtolower( untrailingslashit( $placement['url'] ) ) : '';
					if ( $url_key ) {
						// A URL-only detection can later acquire a WordPress post ID.
						if ( $post_id ) {
							$post_urls[ $provider ][ $identifier ][ $url_key ] = true;
							unset( $visible[ $provider ][ $identifier ][ $url_key ] );
						} elseif ( isset( $post_urls[ $provider ][ $identifier ][ $url_key ] ) ) {
							continue;
						}
					}
					$language = $url_key ? SiteAssure_Utils::form_url_language( $placement['url'] ) : '';
					$key = $post_id ? 'post:' . $post_id . ( $language ? ':' . $language : '' ) : ( $url_key ?: 'post:0' );
					$visible[ $provider ][ $identifier ][ $key ] = $placement;
				}
			}
		}
		return array_map( static function ( $forms ) {
			return array_map( 'array_values', $forms );
		}, $visible );
	}

	/** Resolve rendered identifiers through the owning provider's saved form definition. */
	private function resolve_discovery_form_id( $provider, $identifier ) {
		$identifier = strtolower( trim( (string) $identifier ) );
		if ( isset( $this->discovery_form_ids[ $provider ][ $identifier ] ) ) {
			return $this->discovery_form_ids[ $provider ][ $identifier ];
		}

		$is_numeric = ctype_digit( $identifier );
		$id = $identifier;
		if ( $is_numeric && in_array( $provider, array( 'cf7', 'wpforms', 'gravityforms', 'formidable', 'ninjaforms' ), true ) ) {
			$id = ltrim( $identifier, '0' ) ?: '0';
		}

		if ( 'cf7' === $provider ) {
			$is_hash = (bool) preg_match( '/^[0-9a-f]{7,64}$/D', $identifier );
			if ( ! $is_numeric && ! $is_hash ) {
				// Earlier scans could save parts of CF7 class names as IDs.
				$id = '';
			} elseif ( $is_hash && function_exists( 'wpcf7_get_contact_form_by_hash' )
				&& ( ! $is_numeric || 'wpcf7_contact_form' !== get_post_type( absint( $id ) ) ) ) {
				// A hash can contain only digits. An existing numeric form ID wins.
				$form = wpcf7_get_contact_form_by_hash( $identifier );
				$resolved = is_object( $form ) && is_callable( array( $form, 'id' ) ) ? absint( $form->id() ) : 0;
				$id = $resolved ? (string) $resolved : $id;
			}
		} elseif ( 'formidable' === $provider && '' !== $identifier && ! $is_numeric && is_callable( array( 'FrmForm', 'get_id_by_key' ) ) ) {
			$resolved = absint( FrmForm::get_id_by_key( $identifier ) );
			$id = $resolved ? (string) $resolved : $id;
		}

		$this->discovery_form_ids[ $provider ][ $identifier ] = $id;
		return $id;
	}

	/** Compare saved and newly seen forms by the same provider-qualified ID. */
	private function resolve_discovered_form_key( $key ) {
		$parts = explode( ':', (string) $key, 2 );
		if ( 2 !== count( $parts ) ) {
			return $key;
		}
		$id = $this->resolve_discovery_form_id( $parts[0], $parts[1] );
		return '' !== $id ? $parts[0] . ':' . $id : '';
	}

	/** Post types that store reusable templates and popups. */
	public function form_template_post_types() {
		return array(
			'wp_template', 'wp_template_part', 'wp_block', 'popup',
			'et_pb_layout', 'et_theme_builder', 'et_template', 'et_header_layout', 'et_body_layout', 'et_footer_layout',
			'elementor_library', 'fl-builder-template', 'fl-theme-layout',
			'ct_template', 'bricks_template', 'breakdance_template', 'fusion_template', 'layouts',
			'kadence_element', 'generatepress_elements', 'astra-advanced-hook',
		);
	}

	/** Distinguish located forms from inventory-only definitions and templates. */
	private function located_form_keys( $map ) {
		$keys = array();
		foreach ( $this->normalize_frontend_placement_map( $map ) as $provider => $forms ) {
			foreach ( $forms as $identifier => $placements ) {
				foreach ( $placements as $placement ) {
					if ( ! empty( $placement['url'] ) && empty( $placement['is_template'] ) && SiteAssure_Utils::same_site_url( $placement['url'], home_url( '/' ) ) ) {
						$keys[] = sanitize_key( $provider ) . ':' . strtolower( (string) $identifier );
						break;
					}
				}
			}
		}
		return array_values( array_unique( $keys ) );
	}

	/** Count unique provider/form/page matches. */
	private function count_frontend_form_placements( $map ) {
		$count = 0;
		foreach ( (array) $map as $forms ) {
			foreach ( (array) $forms as $placements ) {
				$count += count( (array) $placements );
			}
		}
		return $count;
	}

	/** Format discovery state for JavaScript. */
	private function format_form_location_discovery_response( $state ) {
		$status = $this->get_form_location_discovery_status();
		$new_keys = 'complete' === $status['status'] && ! empty( $state['new_form_keys'] )
			? array_intersect( array_unique( array_map( array( $this, 'resolve_discovered_form_key' ), (array) $state['new_form_keys'] ) ), $this->located_form_keys( $this->get_frontend_form_placement_map() ) ) : array();
		$status['new_form_count'] = count( $new_keys );
		/* translators: %d: newly discovered forms that have a detected frontend location. */
		$status['new_forms_message'] = $new_keys ? sprintf( _n( '%d new form found on your website.', '%d new forms found on your website.', count( $new_keys ), 'site-assurance' ), count( $new_keys ) ) : '';
		$status['initial_scan_pending'] = ! get_option( 'siteassure_form_frontend_initial_discovery_v1', 0 );
		$mode_label = 'full' === $status['mode'] ? __( 'Full discovery', 'site-assurance' ) : __( 'Smart discovery', 'site-assurance' );
		$status['message'] = 'complete' === $status['status']
			? sprintf( /* translators: %1$s: discovery mode label, %2$d: checked URL count, %3$d: placement count, %4$d: skipped or timed out request count. */ __( '%1$s finished: %2$d URLs checked, %3$d placements found, %4$d requests skipped or timed out.', 'site-assurance' ), $mode_label, $status['total'], $status['found'], $status['failures'] )
			: sprintf( /* translators: %1$s: discovery mode label, %2$d: processed URL count, %3$d: total URL count. */ __( '%1$s: checking frontend URLs %2$d of %3$d.', 'site-assurance' ), $mode_label, $status['processed'], $status['total'] );
		return apply_filters( 'siteassure_form_discovery_response', $status );
	}

	/** Extract identifiers for all supported form providers from rendered HTML. */
	private function extract_supported_form_identifiers( $body ) {
		$body  = (string) $body;
		$found = array( 'cf7' => array(), 'wpforms' => array(), 'gravityforms' => array(), 'formidable' => array(), 'elementor' => array(), 'divi' => array(), 'ninjaforms' => array() );

		$patterns = array(
			'cf7' => array(
				'/\sid\s*=\s*["\']wpcf7-f([A-Za-z0-9_]+)(?:-p[0-9]+)?(?:-o[0-9]+)?["\']/i',
				'/\bdata-wpcf7-id\s*=\s*["\']([A-Za-z0-9_-]+)["\']/i',
			),
			'wpforms' => array(
				'/\bid\s*=\s*["\']wpforms-form-([0-9]+)["\']/i',
				'/\bid\s*=\s*["\']wpforms-([0-9]+)["\']/i',
			),
			'gravityforms' => array(
				'/\bid\s*=\s*["\']gform_([0-9]+)["\']/i',
				'/\bid\s*=\s*["\']gform_wrapper_([0-9]+)["\']/i',
			),
			'formidable' => array(
				'/\bid\s*=\s*["\']frm_form_([0-9]+)_container["\']/i',
				'/<form\b(?=[^>]*\bclass\s*=\s*["\'][^"\']*\bfrm-show-form\b)(?=[^>]*\bid\s*=\s*["\']form_([A-Za-z0-9_-]+)["\'])[^>]*>/i',
			),
			'ninjaforms' => array(
				'/\bid\s*=\s*["\']nf-form-([0-9]+)(?:_[0-9]+)?-cont["\']/i',
			),
			'divi' => array(
				'/\bdata-form_unique_id\s*=\s*["\']([A-Za-z0-9_-]+)["\']/i',
			),
		);

		foreach ( $patterns as $provider => $provider_patterns ) {
			foreach ( $provider_patterns as $pattern ) {
				if ( preg_match_all( $pattern, $body, $matches ) ) {
					$found[ $provider ] = array_merge( $found[ $provider ], $matches[1] );
				}
			}
		}

		$hidden_patterns = array(
			'cf7'          => '_wpcf7',
			'wpforms'      => 'wpforms\\[id\\]',
			'gravityforms' => 'gform_submit',
		);
		foreach ( $hidden_patterns as $provider => $name_pattern ) {
			foreach ( array(
				'/<input\b[^>]*\bname=["\']' . $name_pattern . '["\'][^>]*\bvalue=["\']([A-Za-z0-9_-]+)["\'][^>]*>/i',
				'/<input\b[^>]*\bvalue=["\']([A-Za-z0-9_-]+)["\'][^>]*\bname=["\']' . $name_pattern . '["\'][^>]*>/i',
			) as $pattern ) {
				if ( preg_match_all( $pattern, $body, $matches ) ) {
					$found[ $provider ] = array_merge( $found[ $provider ], $matches[1] );
				}
			}
		}

		$this->collect_scoped_form_identifiers( $body, $found );

		foreach ( $found as $provider => $identifiers ) {
			$found[ $provider ] = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $identifiers ) ) ) );
		}
		return $found;
	}

	/** Attribute generic IDs to the form or provider-specific wrapper that owns them. */
	private function collect_scoped_form_identifiers( $body, &$found ) {
		if ( ! class_exists( 'WP_HTML_Tag_Processor' ) || ! preg_match( '/frm-show-form|frm_forms|elementor-form|e-form/i', $body ) ) {
			return;
		}

		$this->collect_elementor_document_identities( $body, $found );
		$tags = new WP_HTML_Tag_Processor( $body );
		$provider = '';
		while ( $tags->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$tag = $tags->get_tag();
			if ( 'FORM' === $tag ) {
				$provider = '';
			}
			if ( $tags->is_tag_closer() ) {
				continue;
			}
			if ( 'FORM' === $tag ) {
				$classes = preg_split( '/\s+/', strtolower( (string) $tags->get_attribute( 'class' ) ) );
				if ( in_array( 'frm-show-form', $classes, true ) ) {
					$provider = 'formidable';

				}
			}

			if ( 'INPUT' === $tag && $provider && 'form_id' === $tags->get_attribute( 'name' ) ) {
				$id = $tags->get_attribute( 'value' );
				if ( is_string( $id ) && preg_match( '/^[A-Za-z0-9_-]+$/D', $id ) ) {
					$found[ $provider ][] = $id;
					$provider = '';
				}
			}

			$data_id = $tags->get_attribute( 'data-form-id' ) ?: $tags->get_attribute( 'data-formid' );
			if ( is_string( $data_id ) && ctype_digit( $data_id ) &&
				( ( 'FORM' === $tag && 'formidable' === $provider ) || preg_match( '/(?:^|\s)frm_forms(?:\s|$)/i', (string) $tags->get_attribute( 'class' ) ) ) ) {
				$found['formidable'][] = $data_id;
			}
		}
	}

	/** Native Elementor widget IDs are unique only inside their owning document. */
	private function collect_elementor_document_identities( $body, &$found ) {
		$tags = new WP_HTML_Tag_Processor( $body );
		$active = false; $atomic = false; $widget = ''; $document = ''; $invalid = false; $seen = array(); $stack = array();
		$void = array( 'AREA', 'BASE', 'BR', 'COL', 'EMBED', 'HR', 'IMG', 'INPUT', 'LINK', 'META', 'PARAM', 'SOURCE', 'TRACK', 'WBR' );
		$flush = static function () use ( &$found, &$active, &$atomic, &$widget, &$document, &$invalid, &$seen ) {
			if ( $active && ! $invalid ) {
				$id = SiteAssure_Utils::elementor_form_identity( $document, $widget );
				if ( $id ) $found['elementor'][] = $id;
			}
			$active = false; $atomic = false; $widget = ''; $document = ''; $invalid = false; $seen = array();
		};
		while ( $tags->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$tag = $tags->get_tag();
			if ( $tags->is_tag_closer() ) {
				if ( 'FORM' === $tag ) $flush();
				for ( $i = count( $stack ) - 1; $i >= 0; --$i ) {
					if ( $stack[ $i ]['tag'] === $tag ) { $stack = array_slice( $stack, 0, $i ); break; }
				}
				continue;
			}
			$parent = $stack ? $stack[ count( $stack ) - 1 ]['document'] : '';
			$attribute = $tags->get_attribute( 'data-elementor-id' );
			$owner = null === $attribute ? $parent : ( is_string( $attribute ) && preg_match( '/^[1-9][0-9]{0,19}$/D', $attribute ) ? $attribute : '' );
			if ( ! in_array( $tag, $void, true ) ) $stack[] = array( 'tag' => $tag, 'document' => $owner );
			if ( 'FORM' === $tag ) {
				$flush();
				$classes = preg_split( '/\s+/', strtolower( (string) $tags->get_attribute( 'class' ) ) );
				$atomic = 'e-form' === $tags->get_attribute( 'data-e-type' ) || 'e-form' === $tags->get_attribute( 'data-element_type' );
				$active = $atomic || in_array( 'elementor-form', $classes, true );
				if ( $atomic ) { $widget = (string) $tags->get_attribute( 'data-id' ); $document = $owner; }
				continue;
			}
			// Atomic appends post_id to FormData; any same-named child is ordinary user data.
			if ( ! $active || $atomic || 'INPUT' !== $tag ) continue;
			$name = $tags->get_attribute( 'name' );
			if ( ! in_array( $name, array( 'post_id', 'form_id' ), true ) ) continue;
			$value = $tags->get_attribute( 'value' );
			if ( ! is_string( $value ) || isset( $seen[ $name ] ) ) { $invalid = true; continue; }
			$seen[ $name ] = true;
			if ( 'post_id' === $name ) {
				if ( ! preg_match( '/^[1-9][0-9]{0,19}$/D', $value ) ) $invalid = true;
				$document = $value;
			} else $widget = $value;
		}
		$flush();
	}

	/**
	 * Check content for a specific CF7 shortcode or builder ID.
	 *
	 * @param string $content Content.
	 * @param int    $form_id Form ID.
	 * @return bool
	 */
	private function content_references_cf7_form( $content, $form_id, $identifiers = array() ) {
		$form_id = absint( $form_id );
		if ( ! $form_id ) {
			return false;
		}

		$content = $this->normalize_cf7_reference_content( $content );
		if ( ! preg_match( '/(?:contact[-_\s]?form[-_\s]?7|wpcf7|(?:^|[^a-z0-9])cf7(?:[^a-z0-9]|$))/i', $content ) ) {
			return false;
		}

		$identifiers = array_values(
			array_unique(
				array_filter(
					array_map(
						function ( $identifier ) {
							return strtolower( trim( (string) $identifier ) );
						},
						array_merge( array( $form_id ), (array) $identifiers )
					)
				)
			)
		);
		$candidates  = array();

		// Native CF7 shortcodes, builder-module attributes, JSON builder data,
		// serialized settings, and rendered frontend identifiers.
		$attribute_names         = 'id|form_id|form-id|formid|hash|cf7_id|cf7-id|cf7id|cf7_library|cf7-library|contact_form_id|contact-form-id|contact_form_7_id|contact-form-7-id|contact_form_7_library|contact-form-7-library|selected_form|selected-form|selected_form_id|selected-form-id';
		$builder_attribute_names = 'cf7_id|cf7-id|cf7id|cf7_library|cf7-library|contact_form_id|contact-form-id|contact_form_7_id|contact-form-7-id|contact_form_7_library|contact-form-7-library|selected_form|selected-form|selected_form_id|selected-form-id';
		$patterns                = array(
			'/\[contact-form-7[^\]]*\b(?:' . $attribute_names . ')\s*=\s*["\']?([A-Za-z0-9_-]+)/i',
			'/\[[^\]]*(?:contact_form_7|contact-form-7|cf7)[^\]]*\b(?:' . $attribute_names . ')\s*=\s*["\']?([A-Za-z0-9_-]+)/i',
			'/\b(?:' . $builder_attribute_names . ')\s*=\s*["\']?([A-Za-z0-9_-]+)/i',
			'/["\'](?:' . $attribute_names . ')["\']\s*:\s*["\']?([A-Za-z0-9_-]+)/i',
			'/s:\d+:["\'](?:' . $attribute_names . ')["\'];s:\d+:["\']([A-Za-z0-9_-]+)["\']/i',
			'/\bwpcf7-f([0-9]+)(?:-|\b)/i',
			'/\bdata-wpcf7-id\s*=\s*["\']?([A-Za-z0-9_-]+)/i',
		);

		foreach ( $patterns as $pattern ) {
			if ( preg_match_all( $pattern, $content, $matches ) ) {
				$candidates = array_merge( $candidates, $matches[1] );
			}
		}

		foreach ( $candidates as $candidate ) {
			if ( in_array( strtolower( trim( (string) $candidate ) ), $identifiers, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Normalize builder-encoded shortcode content before matching CF7 IDs.
	 *
	 * Divi and other builders can retain escaped quotes or HTML entities around
	 * shortcode attributes. Normalization keeps matching local and read-only.
	 *
	 * @param string $content Builder or post content.
	 * @return string
	 */
	private function normalize_cf7_reference_content( $content ) {
		$content = (string) $content;
		$charset = get_bloginfo( 'charset' );
		$charset = $charset ? $charset : 'UTF-8';

		for ( $i = 0; $i < 2; $i++ ) {
			$decoded = html_entity_decode( $content, ENT_QUOTES | ENT_HTML5, $charset );
			if ( $decoded === $content ) {
				break;
			}
			$content = $decoded;
		}

		$content = wp_unslash( $content );
		$content = str_replace( array( '“', '”', '„', '«', '»' ), '"', $content );
		$content = str_replace( array( '‘', '’' ), "'", $content );

		return $content;
	}

	/**
	 * Return numeric and hash-based identifiers used by Contact Form 7 embeds.
	 *
	 * @param int $form_id Form ID.
	 * @return array
	 */
	private function get_cf7_identifiers( $form_id ) {
		$identifiers = array( (string) absint( $form_id ) );

		if ( class_exists( 'WPCF7_ContactForm' ) && is_callable( array( 'WPCF7_ContactForm', 'get_instance' ) ) ) {
			$form = WPCF7_ContactForm::get_instance( $form_id );
			if ( $form ) {
				if ( method_exists( $form, 'hash' ) ) {
					$hash = (string) $form->hash();
					if ( $hash ) {
						$identifiers[] = $hash;
					}
				}
				if ( method_exists( $form, 'shortcode' ) ) {
					$shortcode = (string) $form->shortcode();
					if ( preg_match( '/\bid=["\']([^"\']+)["\']/', $shortcode, $match ) ) {
						$identifiers[] = $match[1];
					}
				}
			}
		}

		return array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $identifiers ) ) ) );
	}

	/**
	 * Extract named fields from a CF7 form template.
	 *
	 * @param string $form Form markup.
	 * @return array
	 */
	private function extract_form_tags( $form ) {
		$tags = array();

		if ( preg_match_all( '/\[[A-Za-z0-9_-]+\*?\s+([A-Za-z0-9_-]+)/', (string) $form, $matches ) ) {
			$tags = array_map( 'sanitize_key', $matches[1] );
		}

		return array_values( array_unique( array_filter( $tags ) ) );
	}

	/**
	 * Return mail tags not represented by form fields.
	 *
	 * @param string $value Mail field value.
	 * @param array  $form_tags Form tags.
	 * @return array
	 */
	private function invalid_mail_tags( $value, $form_tags ) {
		$unknown = array();

		if ( preg_match_all( '/\[([A-Za-z0-9_-]+)\]/', (string) $value, $matches ) ) {
			foreach ( $matches[1] as $tag ) {
				$tag = sanitize_key( $tag );
				if ( '' === $tag || '_' === substr( $tag, 0, 1 ) || 0 === strpos( $tag, 'site_' ) ) {
					continue;
				}
				if ( ! in_array( $tag, $form_tags, true ) ) {
					$unknown[] = '[' . $tag . ']';
				}
			}
		}

		return array_values( array_unique( $unknown ) );
	}


	/**
	 * Determine whether a mail field uses one of the form's submitted values.
	 *
	 * @param string $value Mail field value.
	 * @param array  $form_tags Form tags.
	 * @return bool
	 */
	private function mail_field_uses_form_tag( $value, $form_tags ) {
		foreach ( (array) $form_tags as $tag ) {
			if ( false !== strpos( (string) $value, '[' . $tag . ']' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Extract apparent email addresses from a mail field.
	 *
	 * @param string $value Mail field.
	 * @return array
	 */
	private function extract_emails( $value ) {
		$emails = array();

		if ( preg_match_all( '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', (string) $value, $matches ) ) {
			$emails = array_map( 'sanitize_email', $matches[0] );
		}

		return array_values( array_unique( array_filter( $emails ) ) );
	}

	/**
	 * Build a normalized issue.
	 *
	 * @param string $severity Severity.
	 * @param string $title Title.
	 * @param string $message Message.
	 * @return array
	 */
	public function issue( $severity, $title, $message ) {
		return array(
			'severity' => in_array( $severity, array( 'warning', 'critical' ), true ) ? $severity : 'warning',
			'title'    => sanitize_text_field( $title ),
			'message'  => sanitize_text_field( $message ),
		);
	}
}
