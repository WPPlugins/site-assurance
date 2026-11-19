<?php
/** Isolated Gravity Forms validation and controlled feed suppression. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class SiteAssure_Gravity_Forms_Safety {
	const ENTRY_MARKER = 'siteassure_controlled_test_v1';
	private const RECAPTCHA_ADDON_CLASS = \Gravity_Forms\Gravity_Forms_RECAPTCHA\GF_RECAPTCHA::class;
	private $manager;
	private $local_form_id = 0;
	private $trace = array();

	public function __construct( $manager ) { $this->manager = $manager; }

	public function register() {
		add_filter( 'gform_entry_post_save', array( $this, 'mark_entry' ), 1, 2 );
		add_filter( 'gform_addon_pre_process_feeds', array( $this, 'suppress_feeds' ), PHP_INT_MAX, 3 );
		add_filter( 'gform_gravityformswebhooks_pre_process_feeds', array( $this, 'suppress_feeds' ), PHP_INT_MAX, 3 );
		add_filter( 'gform_is_feed_asynchronous', array( $this, 'disable_async' ), PHP_INT_MAX, 4 );
		add_filter( 'maspik_disable_gravityforms_spam_check', array( $this, 'local_maspik_exemption' ), PHP_INT_MAX, 3 );
	}

	/** A no-match result is distinct from an unavailable or failed feed lookup. */
	public static function feed_inventory( $form_id ) {
		$result = array( 'status' => 'unavailable', 'code' => 'api_unavailable', 'feeds' => array() );
		if ( ! absint( $form_id ) || ! is_callable( array( 'GFAPI', 'get_feeds' ) ) ) return $result;
		try {
			$feeds = GFAPI::get_feeds( null, absint( $form_id ), null, true );
			if ( is_wp_error( $feeds ) ) {
				$codes = $feeds->get_error_codes();
				$result['status'] = 'error';
				$result['code'] = sanitize_key( $feeds->get_error_code() );
				if ( array( 'missing_table' ) === $codes && is_callable( array( 'GFAddOn', 'get_registered_addons' ) ) ) {
					$addons = GFAddOn::get_registered_addons( true, true );
					if ( is_array( $addons ) && ! array_filter( $addons, static function ( $addon ) { return ! is_object( $addon ) || is_a( $addon, 'GFFeedAddOn' ); } ) ) {
						return array( 'status' => 'empty', 'code' => 'no_feed_addons', 'feeds' => array() );
					}
				}
				// GFAPI uses not_found for a query with no matching feeds. Confirm
				// that the requested form exists; every other error stays restricted.
				if ( array( 'not_found' ) !== $codes || ! is_callable( array( 'GFAPI', 'get_form' ) ) ) return $result;
				$form = GFAPI::get_form( absint( $form_id ) );
				if ( ! is_array( $form ) || absint( $form['id'] ?? 0 ) !== absint( $form_id ) ) return $result;
				return array( 'status' => 'empty', 'code' => 'not_found', 'feeds' => array() );
			}
			if ( ! is_array( $feeds ) || count( $feeds ) > 50 ) return array( 'status' => 'error', 'code' => 'invalid_feed_result', 'feeds' => array() );
			return array( 'status' => $feeds ? 'ok' : 'empty', 'code' => '', 'feeds' => $feeds );
		} catch ( Throwable $exception ) {
			return array( 'status' => 'error', 'code' => 'feed_lookup_exception', 'feeds' => array() );
		}
	}

	/** Resolve native GF field types without allowing an empty override to erase type. */
	public static function field_input_type( $field ) {
		if ( is_object( $field ) && is_callable( array( $field, 'get_input_type' ) ) ) {
			$type = sanitize_key( (string) $field->get_input_type() );
			if ( '' !== $type ) return $type;
		}
		$properties = (array) $field;
		$override = sanitize_key( (string) ( $properties['inputType'] ?? '' ) );
		return '' !== $override ? $override : sanitize_key( (string) ( $properties['type'] ?? '' ) );
	}

	/** Match feeds to native implementations that can be isolated for this request. */
	public static function feed_policy( $form_id, $inventory = null ) {
		$inventory = is_array( $inventory ) ? $inventory : self::feed_inventory( $form_id );
		$failure = array( 'supported' => false, 'reason' => __( 'Gravity Forms add-on feed safety could not be verified for this form.', 'site-assurance' ), 'feeds' => array(), 'lookup_status' => $inventory['status'], 'lookup_code' => $inventory['code'] );
		if ( ! in_array( $inventory['status'], array( 'ok', 'empty' ), true ) ) return $failure;
		$feeds = $inventory['feeds'];
		$suppressed = array();
		$addons = is_callable( array( 'GFAddOn', 'get_registered_addons' ) ) ? GFAddOn::get_registered_addons( true, true ) : array();
		foreach ( $feeds as $feed ) {
			if ( ! is_array( $feed ) ) return $failure;
			$active = $feed['is_active'] ?? $feed['isActive'] ?? true;
			if ( in_array( strtolower( (string) $active ), array( '', '0', 'false', 'off', 'inactive' ), true ) ) continue;
			if ( isset( $feed['form_id'] ) && absint( $feed['form_id'] ) !== absint( $form_id ) ) return $failure;
			$slug = (string) ( $feed['addon_slug'] ?? '' );
			$payment = is_a( $addons[ $slug ] ?? null, 'GFPaymentAddOn' );
			$webhook = 'gravityformswebhooks' === $slug && is_subclass_of( 'GF_Webhooks', 'GFFeedAddOn' );
			$registration = 'gravityformsuserregistration' === $slug && is_subclass_of( 'GF_User_Registration', 'GFFeedAddOn' );
			if ( ! $webhook && ! $registration && ! $payment ) {
				return array( 'supported' => false, 'reason' => __( 'This Gravity Forms form has an active add-on feed that SiteAssure cannot safely isolate.', 'site-assurance' ), 'feeds' => array() );
			}
			if ( ! function_exists( 'gform_update_meta' ) || ! function_exists( 'gform_get_meta' ) || empty( $feed['id'] ) || ! preg_match( '/^[a-z0-9_-]{1,80}$/D', $slug ) ) return $failure;
			$suppressed[] = array( 'feed_id' => absint( $feed['id'] ), 'addon' => $slug ) + ( $payment ? array( 'kind' => 'payment' ) : array() );
		}
		return array( 'supported' => true, 'reason' => '', 'feeds' => $suppressed, 'lookup_status' => $inventory['status'], 'lookup_code' => $inventory['code'] );
	}

	/** Install final form/feed-specific guards after third-party registrations. */
	public function arm( $form_id ) {
		$form_id = absint( $form_id );
		$this->remove_controlled_addon_callbacks();
		// The add-on framework registers its front-end hooks at init priority 15.
		add_action( 'wp_loaded', array( $this, 'remove_controlled_addon_callbacks' ), PHP_INT_MAX );
		add_action( 'admin_init', array( $this, 'remove_controlled_addon_callbacks' ), 8 );
		add_filter( 'gform_disable_registration', array( $this, 'disable_registration' ), PHP_INT_MAX, 2 );
		foreach ( array( 'gform_pre_render', 'gform_pre_validation', 'gform_pre_submission_filter' ) as $hook ) {
			add_filter( $hook . '_' . $form_id, array( $this, 'exclude_controlled_fields' ), PHP_INT_MAX );
		}
		foreach ( array( 'gform_addon_pre_process_feeds_' . $form_id, 'gform_gravityformswebhooks_pre_process_feeds', 'gform_gravityformswebhooks_pre_process_feeds_' . $form_id ) as $hook ) {
			remove_all_filters( $hook );
			add_filter( $hook, array( $this, 'suppress_feeds' ), PHP_INT_MAX, 3 );
		}
		$policy = self::feed_policy( $form_id );
		foreach ( $policy['feeds'] as $feed ) {
			$hook = 'gform_is_feed_asynchronous_' . $form_id . '_' . $feed['feed_id'];
			remove_all_filters( $hook );
			add_filter( $hook, array( $this, 'disable_async' ), PHP_INT_MAX, 4 );
			$this->manager->record_gravity_forms_suppressed_feed( $feed );
		}
	}

	/** Ordinary form submissions retain the native add-on hooks. */
	public function remove_controlled_addon_callbacks() {
		global $wp_filter;
		foreach ( (array) $wp_filter as $hook => $filter ) {
			if ( ( 0 !== strpos( $hook, 'gform_' ) && 'wp_enqueue_scripts' !== $hook ) || ! isset( $filter->callbacks ) ) continue;
			foreach ( $filter->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $entry ) {
					$callback = $entry['function'] ?? null;
					$class = is_array( $callback ) ? ( $callback[0] ?? null ) : ( is_string( $callback ) && false !== strpos( $callback, '::' ) ? explode( '::', $callback, 2 )[0] : null );
					if ( $callback instanceof Closure ) {
						$class = ( new ReflectionFunction( $callback ) )->getClosureThis();
					}
					if ( is_a( $class, 'GFPaymentAddOn', true ) || is_a( $class, 'GF_User_Registration', true )
						|| is_a( $class, 'GF_RECAPTCHA', true ) || is_a( $class, self::RECAPTCHA_ADDON_CLASS, true ) ) {
						remove_filter( $hook, $callback, $priority );
					}
				}
			}
		}
	}

	public function disable_registration( $disabled, $form ) {
		return $disabled || $this->manager->is_authorized_gravity_forms_test( $form['id'] ?? 0 );
	}

	/** Gravity Forms reCAPTCHA exposes a namespaced class in current releases. */
	public static function official_recaptcha_addon_available() {
		return class_exists( self::RECAPTCHA_ADDON_CLASS ) || class_exists( 'GF_RECAPTCHA' );
	}

	public static function official_captcha_field( $type ) {
		return self::official_recaptcha_addon_available() && in_array( $type, array( 'captcha', 'recaptcha_checkbox' ), true );
	}

	/** Input fields that collect payment credentials are excluded from a test. */
	public static function payment_field( $type ) {
		return (bool) preg_match( '/(?:^creditcard$|^payment$|^(?:stripe|paypal|square|authorize[_-]?net|braintree|mollie|checkout)[_-])/', $type );
	}

	public function exclude_controlled_fields( $form ) {
		if ( $this->manager->is_authorized_gravity_forms_test( $form['id'] ?? 0 ) ) {
			$form['fields'] = array_values( array_filter( (array) ( $form['fields'] ?? array() ), static function ( $field ) {
				$raw = (array) $field;
				$type = sanitize_key( $raw['type'] ?? '' );
				return ! self::official_captcha_field( $type ) && ! self::payment_field( $type );
			} ) );
		}
		return $form;
	}

	public function mark_entry( $entry, $form ) {
		$form_id = absint( $form['id'] ?? 0 );
		if ( $form_id && $this->manager->is_authorized_gravity_forms_test( $form_id ) && absint( $entry['form_id'] ?? 0 ) === $form_id && ! empty( $entry['id'] ) && function_exists( 'gform_update_meta' ) ) {
			gform_update_meta( absint( $entry['id'] ), self::ENTRY_MARKER, array( 'form_id' => $form_id, 'owner' => 'siteassure' ) );
		}
		return $entry;
	}

	/** A native entry marker also protects delayed processing in another request. */
	private function owns_entry( $entry, $form ) {
		$form_id = absint( $form['id'] ?? 0 );
		if ( ! $form_id || absint( $entry['form_id'] ?? 0 ) !== $form_id ) return false;
		if ( $this->manager->is_authorized_gravity_forms_test( $form_id ) ) return true;
		if ( empty( $entry['id'] ) || ! function_exists( 'gform_get_meta' ) ) return false;
		$marker = gform_get_meta( absint( $entry['id'] ), self::ENTRY_MARKER );
		return is_array( $marker ) && 'siteassure' === ( $marker['owner'] ?? '' ) && absint( $marker['form_id'] ?? 0 ) === $form_id;
	}

	public function suppress_feeds( $feeds, $entry = array(), $form = array() ) {
		if ( ! $this->owns_entry( $entry, $form ) ) return $feeds;
		foreach ( (array) $feeds as $feed ) {
			if ( is_array( $feed ) ) $this->manager->record_gravity_forms_suppressed_feed( array( 'feed_id' => absint( $feed['id'] ?? 0 ), 'addon' => sanitize_key( $feed['addon_slug'] ?? '' ) ) );
		}
		return array();
	}

	public function disable_async( $async, $feed = array(), $entry = array(), $form = array() ) {
		return $this->owns_entry( $entry, $form ) ? false : $async;
	}

	public function local_maspik_exemption( $disable, $form_id = 0, $form = array() ) {
		if ( $disable ) return $disable;
		if ( ! $this->local_form_id || absint( $form_id ) !== $this->local_form_id || absint( $form['id'] ?? 0 ) !== $this->local_form_id ) return $disable;
		$this->trace['exemptions']['maspik'] = 'maspik_disable_gravityforms_spam_check';
		return true;
	}

	/** Change the validation copy only; saved form settings and fields are untouched. */
	public function local_form( $form ) {
		if ( ! $this->local_form_id || absint( $form['id'] ?? 0 ) !== $this->local_form_id ) return $form;
		foreach ( array( 'enableHoneypot', 'enableSubmitSpeedCheck' ) as $setting ) {
			if ( ! empty( $form[ $setting ] ) ) {
				$this->trace['exemptions'][ $setting ] = 'local_validation_copy';
				$form[ $setting ] = false;
			}
		}
		return $form;
	}

	public function validate_local( $form_id, $inputs ) {
		if ( $this->local_form_id ) return new WP_Error( 'siteassure_nested_validation', __( 'Another local Gravity Forms validation is already running.', 'site-assurance' ) );
		$this->local_form_id = absint( $form_id );
		$this->trace = array( 'form_id' => $this->local_form_id, 'api' => 'GFAPI::validate_form', 'exemptions' => array(), 'completed' => false, 'spam' => false, 'spam_source' => 'not_reported' );
		$hook = 'gform_pre_validation_' . $this->local_form_id;
		add_filter( $hook, array( $this, 'local_form' ), PHP_INT_MAX, 1 );
		$meta_hook = 'gform_form_post_get_meta_' . $this->local_form_id;
		add_filter( $meta_hook, array( $this, 'local_form' ), PHP_INT_MAX, 1 );
		try {
			$result = GFAPI::validate_form( $this->local_form_id, $inputs );
			$this->trace['completed'] = true;
			$this->trace['spam'] = is_array( $result ) && ! empty( $result['is_spam'] );
			$this->trace['field_validation_passed'] = is_array( $result ) && ! empty( $result['is_valid'] );
			$this->trace['validation_errors'] = array();
			foreach ( array_slice( is_array( $result ) ? (array) ( $result['validation_messages'] ?? array() ) : array(), 0, 20, true ) as $field_id => $message ) {
				if ( ! preg_match( '/^[1-9][0-9]*(?:\.[0-9]+)?$/D', (string) $field_id ) || ! is_scalar( $message ) ) continue;
				$this->trace['validation_errors'][] = array( 'field_id' => (string) $field_id, 'message' => SiteAssure_Utils::sanitize_monitoring_diagnostic( $message ) );
			}
			if ( $this->trace['spam'] && is_callable( array( 'GFCommon', 'get_spam_filter' ) ) ) {
				try { $reason = GFCommon::get_spam_filter( $this->local_form_id ); } catch ( Throwable $exception ) { $reason = null; }
				if ( is_array( $reason ) ) {
					$this->trace['spam_source'] = SiteAssure_Utils::sanitize_monitoring_diagnostic( $reason['filter'] ?? $reason['name'] ?? 'not_reported' );
					$this->trace['spam_reason'] = SiteAssure_Utils::sanitize_monitoring_diagnostic( $reason['reason'] ?? '' );
				}
			}
			return $result;
		} finally {
			remove_filter( $hook, array( $this, 'local_form' ), PHP_INT_MAX );
			remove_filter( $meta_hook, array( $this, 'local_form' ), PHP_INT_MAX );
			$this->local_form_id = 0;
		}
	}

	public function trace() { return $this->trace; }
}
