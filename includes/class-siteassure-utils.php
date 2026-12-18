<?php
/**
 * Shared utility helpers.
 *
 * @package SiteAssure
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SiteAssure_Utils {

	/** Maximum checkout contexts per website, including the default profile. */
	const CHECKOUT_PROFILE_LIMIT = 3;

	/** Maximum forms that can be selected for monitoring on one website. */
	const FORM_MONITOR_LIMIT = 5;

	/**
	 * Sanitize a flat collection without accepting nested values as strings.
	 *
	 * @param mixed  $values Unslashed input values.
	 * @param string $type   Either text or key.
	 * @return array
	 */
	public static function sanitize_string_list( $values, $type = 'text' ) {
		$clean = array();
		foreach ( is_array( $values ) ? $values : array() as $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}
			$value = 'key' === $type ? sanitize_key( (string) $value ) : sanitize_text_field( (string) $value );
			if ( '' !== $value ) {
				$clean[] = $value;
			}
		}
		return array_values( array_unique( $clean ) );
	}

	/** Sanitize a map whose values must be plain scalar text, not nested arrays. */
	public static function sanitize_text_map( $values ) {
		$clean = array();
		foreach ( is_array( $values ) ? $values : array() as $key => $value ) {
			if ( ! is_scalar( $value ) || ! preg_match( '/^[A-Za-z0-9_.:-]+$/D', (string) $key ) ) {
				continue;
			}
			$clean[ $key ] = sanitize_text_field( (string) $value );
		}
		return $clean;
	}

	/** Sanitize the critical-page row schema before onboarding or settings use. */
	public static function sanitize_critical_page_input( $pages ) {
		$clean = array();
		foreach ( is_array( $pages ) ? $pages : array() as $page ) {
			if ( ! is_array( $page ) ) {
				continue;
			}
			$clean[] = array(
				'enabled' => isset( $page['enabled'] ) && is_scalar( $page['enabled'] ) && '1' === (string) $page['enabled'] ? 1 : 0,
				'label'   => isset( $page['label'] ) && is_scalar( $page['label'] ) ? sanitize_text_field( (string) $page['label'] ) : '',
				'url'     => isset( $page['url'] ) && is_scalar( $page['url'] ) ? self::sanitize_monitor_url( (string) $page['url'] ) : '',
				'post_id' => isset( $page['post_id'] ) && is_scalar( $page['post_id'] ) && ctype_digit( (string) $page['post_id'] ) ? absint( $page['post_id'] ) : 0,
			);
		}
		return $clean;
	}

	/** Validate an HTTP-auth secret without changing valid password characters. */
	public static function sanitize_http_auth_password( $value ) {
		return is_string( $value ) && strlen( $value ) <= 2048 && false === strpos( $value, "\0" ) ? $value : '';
	}

	/** Reject malformed integer request values instead of casting arrays to 1. */
	public static function sanitize_integer_input( $value ) {
		return ( is_string( $value ) || is_int( $value ) ) && ctype_digit( (string) $value ) ? absint( $value ) : 0;
	}

	/** Decode only the expected Cloudflare visitor scheme, not arbitrary JSON. */
	public static function sanitize_cf_visitor_scheme( $value ) {
		if ( ! is_string( $value ) || strlen( $value ) > 1024 ) {
			return '';
		}
		$visitor = json_decode( $value, true, 8 );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $visitor ) || ! isset( $visitor['scheme'] ) || ! is_string( $visitor['scheme'] ) ) {
			return '';
		}
		$scheme = strtolower( $visitor['scheme'] );
		return in_array( $scheme, array( 'http', 'https' ), true ) ? $scheme : '';
	}

	/** Return only supported schemes from a proxy's comma-separated header. */
	public static function sanitize_proxy_schemes( $value ) {
		if ( ! is_string( $value ) || strlen( $value ) > 1024 ) {
			return array();
		}
		$schemes = array_map( 'strtolower', array_map( 'trim', explode( ',', sanitize_text_field( $value ) ) ) );
		return array_values( array_intersect( $schemes, array( 'http', 'https' ) ) );
	}

	/**
	 * Sanitize unslashed form values while retaining checkbox/list structure.
	 * Provider validation remains responsible for required fields and choices.
	 *
	 * @param mixed  $value Form input.
	 * @param string $type  Expected field type.
	 * @param int    $depth Current array nesting depth.
	 * @return string|array
	 */
	public static function sanitize_form_value( $value, $type = 'text', $depth = 0 ) {
		if ( is_array( $value ) ) {
			if ( $depth >= 4 || in_array( $type, array( 'integer', 'email', 'url', 'website', 'number', 'range', 'date' ), true ) ) {
				return '';
			}
			$clean = array();
			foreach ( array_slice( $value, 0, 500, true ) as $key => $item ) {
				if ( ! preg_match( '/^[A-Za-z0-9_.:-]+$/D', (string) $key ) ) {
					continue;
				}
				$clean[ $key ] = self::sanitize_form_value( $item, $type, $depth + 1 );
			}
			return $clean;
		}
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = (string) $value;
		if ( 'integer' === $type ) {
			return ctype_digit( $value ) ? (string) absint( $value ) : '';
		}
		if ( 'email' === $type ) {
			$email = sanitize_email( $value );
			return is_email( $email ) ? $email : '';
		}
		if ( in_array( $type, array( 'url', 'website' ), true ) ) {
			return esc_url_raw( $value, array( 'http', 'https' ) );
		}
		return 'textarea' === $type ? sanitize_textarea_field( $value ) : sanitize_text_field( $value );
	}

	/**
	 * Apply the posted checkout-profile schema before using any profile fields.
	 * Store-specific product, currency, country and state checks follow in admin.
	 *
	 * @param mixed $profiles Unslashed posted profiles.
	 * @return array
	 */
	public static function sanitize_checkout_profile_input( $profiles ) {
		$clean = array();
		foreach ( is_array( $profiles ) ? array_slice( array_values( $profiles ), 0, self::CHECKOUT_PROFILE_LIMIT ) : array() as $profile ) {
			if ( ! is_array( $profile ) ) {
				continue;
			}
			$row = array();
			foreach ( array( 'id', 'name', 'currency', 'billing_country', 'billing_state', 'billing_postcode' ) as $key ) {
				$row[ $key ] = isset( $profile[ $key ] ) && is_scalar( $profile[ $key ] ) ? sanitize_text_field( (string) $profile[ $key ] ) : '';
			}
			$row['id']                = substr( sanitize_key( $row['id'] ), 0, 80 );
			$row['name']              = substr( $row['name'], 0, 200 );
			$row['currency']          = preg_match( '/^[A-Z0-9]{3,8}$/D', strtoupper( $row['currency'] ) ) ? strtoupper( $row['currency'] ) : '';
			$row['billing_country']   = preg_match( '/^[A-Z]{2}$/D', strtoupper( $row['billing_country'] ) ) ? strtoupper( $row['billing_country'] ) : '';
			$row['billing_state']     = substr( $row['billing_state'], 0, 80 );
			$row['billing_postcode']  = substr( $row['billing_postcode'], 0, 30 );
			$row['product_id']        = isset( $profile['product_id'] ) && is_scalar( $profile['product_id'] ) && ctype_digit( (string) $profile['product_id'] ) ? absint( $profile['product_id'] ) : 0;
			$row['expected_gateways'] = self::sanitize_string_list( $profile['expected_gateways'] ?? array(), 'key' );
			$clean[]                  = $row;
		}
		return $clean;
	}

	/**
	 * Retain an opaque restoration snapshot, never input for form processing.
	 * These bytes deliberately stay unchanged: sanitizing the backup would alter
	 * the original caller's request when the synthetic test restores it.
	 *
	 * @return array
	 */
	public static function capture_synthetic_request_state() {
		return array(
			'post'   => $_POST, // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Opaque backup only; never consumed as test input.
			'request' => $_REQUEST, // phpcs:ignore WordPress.Security.NonceVerification -- Opaque backup only; never consumed as test input.
			'files'  => $_FILES, // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Opaque backup only; not uploaded-file processing.
			'server' => array_intersect_key( $_SERVER, array_fill_keys( array( 'HTTP_USER_AGENT', 'REMOTE_ADDR', 'REQUEST_URI' ), true ) ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Exact restoration only; never trusted or processed.
		);
	}

	/** Restore only request state captured internally, including absent/null keys. */
	public static function restore_synthetic_request_state( $state ) {
		$_POST    = $state['post'];
		$_REQUEST = $state['request'];
		$_FILES   = $state['files'];
		foreach ( array( 'HTTP_USER_AGENT', 'REMOTE_ADDR', 'REQUEST_URI' ) as $key ) {
			if ( array_key_exists( $key, $state['server'] ) ) {
				$_SERVER[ $key ] = $state['server'][ $key ];
			} else {
				unset( $_SERVER[ $key ] );
			}
		}
	}

	/** Small SVG vocabulary used by the built-in icon library; no active content. */
	public static function icon_allowed_html() {
		return array(
			'svg' => array_fill_keys( array( 'class', 'width', 'height', 'viewbox', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'aria-hidden' ), true ),
			'path' => array( 'd' => true ),
			'circle' => array_fill_keys( array( 'cx', 'cy', 'r' ), true ),
			'rect' => array_fill_keys( array( 'x', 'y', 'width', 'height', 'rx', 'ry' ), true ),
			'ellipse' => array_fill_keys( array( 'cx', 'cy', 'rx', 'ry' ), true ),
		);
	}

	/**
	 * Return the consistent identity used by server-side public HTTP checks.
	 *
	 * @return string
	 */
	public static function monitoring_user_agent() {
		return 'WP-SiteAssure/' . SITEASSURE_VERSION . ' (+https://wpsiteassure.com/)';
	}

	/**
	 * Result from the most recent SiteAssure-owned mail attempt.
	 *
	 * @var array
	 */
	private static $last_internal_mail_result = array();

	/**
	 * Return merged plugin settings.
	 *
	 * @return array
	 */
	public static function get_settings() {
		$saved = get_option( 'siteassure_settings', array() );
		$settings = wp_parse_args( is_array( $saved ) ? $saved : array(), self::default_settings() );

		// Older activations stored this pair even before checkout scheduling was configured.
		if ( empty( $settings['cloud_woocommerce_schedule_updated_at'] ) && empty( $settings['cloud_woocommerce_enabled'] )
			&& 'daily' === $settings['cloud_woocommerce_schedule'] && ! empty( $settings['cloud_woocommerce_post_update'] ) ) {
			$settings['cloud_woocommerce_schedule']    = 'disabled';
			$settings['cloud_woocommerce_post_update'] = 0;
		}

		return $settings;
	}

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function default_settings() {
		return array(
			'notification_email'       => '',
			'notification_email_customized' => 0,
			'email_alerts'             => 1,
			'weekly_mail_heartbeat'     => 0,
			'weekly_assurance_summary'   => 1,
			'recovery_emails'            => 1,
			'scan_frequency'           => 'daily',
			'critical_pages'           => array(
				array(
					// Defaults can be requested during activation or another plugin's
					// early bootstrap. Keep the stored fallback translation-neutral so
					// WordPress 6.7+ never has to load this textdomain before init.
					'label' => 'Homepage',
					'url'   => home_url( '/' ),
				),
			),
			'expected_gateways'        => array(),
			'gateway_baseline_initialized' => 0,
			'tracked_forms'            => array(),
			'form_tracking_initialized_providers' => array(),
			'tracked_cf7_forms'        => array(),
			'form_tracking_initialized' => 0,
			'form_inactivity_days_global' => 7,
			'form_inactivity_overrides' => array(),
			'form_monitor_urls'       => array(),
			'form_inactivity_resets' => array(),
			'form_inactivity_default_initialized' => 0,
			'protected_plugins'        => array(),
			'protected_plugins_initialized' => 0,
			'protected_capabilities'   => array(),
			'capability_tracking_initialized' => 0,
			'protection_ui_version'     => 0,
			'event_retention_days'     => 90,
			'delete_data_on_uninstall' => 0,
			'cloud_connected'          => 0,
			'cloud_site_id'            => '',
			'cloud_uptime_monitoring'  => 1,
			'cloud_woocommerce_enabled' => 0,
			'cloud_woocommerce_product_id' => 0,
			'cloud_woocommerce_profiles' => array(),
			'cloud_woocommerce_schedule' => 'disabled',
			'cloud_woocommerce_post_update' => 0,
			'cloud_woocommerce_schedule_updated_at' => '',
			'onboarding_completed'      => 0,
			'onboarding_started_at'     => 0,
			'onboarding_rerun_active'   => 0,
			'onboarding_version'        => 1,
		);
	}



	/**
	 * Determine whether the initial configuration wizard has been completed.
	 *
	 * Existing installations are migrated to completed during the 0.16.0
	 * upgrade. Fresh activations begin with the onboarding flag disabled.
	 *
	 * @return bool
	 */
	public static function is_onboarding_complete() {
		$settings = get_option( 'siteassure_settings', array() );
		return is_array( $settings ) && ! empty( $settings['onboarding_completed'] );
	}

	/**
	 * Whether encrypted HTTP Basic Authentication credentials are configured.
	 *
	 * The encrypted value is never read here; option presence is sufficient to
	 * distinguish an intentionally protected staging site from a public site.
	 *
	 * @return bool
	 */
	public static function has_site_access_credentials() {
		return false !== get_option( 'siteassure_site_access_credentials', false );
	}

	/**
	 * Return the effective local-alert recipient.
	 *
	 * Until an administrator explicitly saves a different address, SiteAssure
	 * follows the current WordPress administration email automatically.
	 *
	 * @param array|null $settings Optional settings array.
	 * @return string
	 */
	public static function get_notification_email( $settings = null ) {
		if ( null === $settings ) {
			$settings = self::get_settings();
		}

		if ( ! empty( $settings['notification_email_customized'] ) ) {
			$custom = isset( $settings['notification_email'] ) ? sanitize_email( $settings['notification_email'] ) : '';
			if ( $custom ) {
				return $custom;
			}
		}

		return sanitize_email( get_option( 'admin_email' ) );
	}

	/**
	 * Determine whether the alert recipient is a saved override.
	 *
	 * @param array|null $settings Optional settings array.
	 * @return bool
	 */
	public static function has_custom_notification_email( $settings = null ) {
		if ( null === $settings ) {
			$settings = self::get_settings();
		}

		return ! empty( $settings['notification_email_customized'] ) && ! empty( $settings['notification_email'] );
	}

	/**
	 * Get a table name.
	 *
	 * @param string $suffix Table suffix.
	 * @return string
	 */
	public static function table( $suffix ) {
		global $wpdb;

		return $wpdb->prefix . 'siteassure_' . sanitize_key( $suffix );
	}

	/**
	 * Convert a status to a readable label.
	 *
	 * @param string $status Status key.
	 * @return string
	 */
	public static function status_label( $status ) {
		$labels = array(
			'pass'     => __( 'Healthy', 'site-assurance' ),
			'warning'  => __( 'Warning', 'site-assurance' ),
			'critical' => __( 'Critical', 'site-assurance' ),
			'info'     => __( 'Information', 'site-assurance' ),
			'limited'  => __( 'Limited', 'site-assurance' ),
		);

		return isset( $labels[ $status ] ) ? $labels[ $status ] : ucfirst( (string) $status );
	}

	/**
	 * Return a safe JSON string.
	 *
	 * @param mixed $value Value to encode.
	 * @return string
	 */
	public static function json_encode( $value ) {
		$encoded = wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		return false === $encoded ? '{}' : $encoded;
	}

	/**
	 * Determine whether WooCommerce is active.
	 *
	 * @return bool
	 */
	public static function is_woocommerce_active() {
		return class_exists( 'WooCommerce' ) && function_exists( 'WC' );
	}

	/**
	 * Describe how an anonymous visitor is allowed to reach WooCommerce checkout.
	 *
	 * Guest checkout and required account creation are both safe for the cloud
	 * readiness journey because it never submits an order. A managed customer is
	 * needed only when WooCommerce requires an existing authenticated session.
	 *
	 * @return string guest|account_creation_at_checkout|login_required
	 */
	public static function woocommerce_checkout_access_mode() {
		if ( 'yes' === get_option( 'woocommerce_enable_guest_checkout', 'yes' ) ) {
			$mode = 'guest';
		} elseif ( 'yes' === get_option( 'woocommerce_enable_signup_and_login_from_checkout', 'no' ) ) {
			$mode = 'account_creation_at_checkout';
		} else {
			$mode = 'login_required';
		}

		/**
		 * Filter the checkout-access policy sent to SiteAssure Cloud.
		 *
		 * @param string $mode guest|account_creation_at_checkout|login_required.
		 */
		$mode = apply_filters( 'siteassure_woocommerce_checkout_access_mode', $mode );

		return in_array( $mode, array( 'guest', 'account_creation_at_checkout', 'login_required' ), true )
			? $mode
			: 'login_required';
	}

	/**
	 * Detect the active multi-currency provider and describe how the cloud browser
	 * can request a currency before it verifies the WooCommerce session context.
	 *
	 * @return array
	 */
	public static function checkout_currency_adapter() {
		$active_plugins = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active_plugins = array_merge( $active_plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$active_plugins = array_values( array_unique( array_map( 'strtolower', $active_plugins ) ) );
		$joined         = implode( "\n", $active_plugins );
		$adapter        = array(
			'provider' => 'woocommerce_core',
			'label'    => __( 'WooCommerce default currency', 'site-assurance' ),
			'method'   => 'none',
		);

		if ( false !== strpos( $joined, 'woo-multi-currency/' ) || false !== strpos( $joined, 'woocommerce-multi-currency/' ) ) {
			$adapter = array(
				'provider'  => 'curcy',
				'label'     => 'CURCY - WooCommerce Multi Currency',
				'method'    => 'query',
				'parameter' => 'wmc-currency',
			);
		} elseif ( false !== strpos( $joined, 'yaycurrency/' ) ) {
			$adapter = array(
				'provider'  => 'yaycurrency',
				'label'     => 'YayCurrency',
				'method'    => 'query',
				'parameter' => 'currency',
			);
		} elseif ( false !== strpos( $joined, 'aelia' ) && false !== strpos( $joined, 'currenc' ) ) {
			$adapter = array(
				'provider' => 'aelia',
				'label'    => 'Aelia Currency Switcher',
				'method'   => 'cookie',
				'cookie'   => 'aelia_cs_selected_currency',
			);
		} elseif ( false !== strpos( $joined, 'yith' ) && false !== strpos( $joined, 'multi-currency' ) ) {
			$adapter = array(
				'provider' => 'yith',
				'label'    => 'YITH Multi Currency Switcher',
				'method'   => 'cookie',
				'cookie'   => 'yith_wcmcs_currency',
			);
		} elseif ( false !== strpos( $joined, 'woocommerce-currency-switcher/' ) || false !== strpos( $joined, 'woocs/' ) ) {
			$adapter = array(
				'provider' => 'fox',
				'label'    => 'FOX - Currency Switcher',
				'method'   => 'cookie',
				'cookie'   => 'woocs_current_currency',
			);
		}

		/**
		 * Filter the checkout currency adapter for switchers not bundled with SiteAssure.
		 *
		 * @param array $adapter        Adapter definition.
		 * @param array $active_plugins Active plugin paths.
		 */
		$adapter = apply_filters( 'siteassure_checkout_currency_adapter', $adapter, $active_plugins );
		$adapter = is_array( $adapter ) ? $adapter : array();
		$method  = isset( $adapter['method'] ) && in_array( $adapter['method'], array( 'none', 'query', 'cookie' ), true ) ? $adapter['method'] : 'none';
		$result  = array(
			'provider' => sanitize_key( isset( $adapter['provider'] ) ? $adapter['provider'] : 'woocommerce_core' ),
			'label'    => sanitize_text_field( isset( $adapter['label'] ) ? $adapter['label'] : '' ),
			'method'   => $method,
		);
		if ( 'query' === $method && ! empty( $adapter['parameter'] ) ) {
			$result['parameter'] = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $adapter['parameter'] );
		}
		if ( 'cookie' === $method && ! empty( $adapter['cookie'] ) ) {
			$result['cookie'] = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $adapter['cookie'] );
		}
		if ( ( 'query' === $method && empty( $result['parameter'] ) ) || ( 'cookie' === $method && empty( $result['cookie'] ) ) ) {
			$result['method'] = 'none';
		}

		return $result;
	}

	/**
	 * Return the currencies configured by the active checkout currency provider.
	 *
	 * WooCommerce core exposes every known currency, not the subset configured by
	 * a multi-currency extension. Query each supported provider's public runtime
	 * API and always retain the WooCommerce store currency as a safe fallback.
	 *
	 * @return array Currency code => readable label.
	 */
	public static function checkout_available_currencies() {
		$adapter       = self::checkout_currency_adapter();
		$provider      = isset( $adapter['provider'] ) ? $adapter['provider'] : 'woocommerce_core';
		$store_currency = substr( preg_replace( '/[^A-Z0-9]/', '', strtoupper( (string) get_option( 'woocommerce_currency', '' ) ) ), 0, 8 );
		$source        = array();

		try {
			if ( 'curcy' === $provider ) {
				foreach ( array( 'WOOMULTI_CURRENCY_Data', 'WOOMULTI_CURRENCY_F_Data' ) as $class_name ) {
					if ( ! class_exists( $class_name ) || ! is_callable( array( $class_name, 'get_ins' ) ) ) {
						continue;
					}
					$settings = $class_name::get_ins();
					if ( $settings && is_callable( array( $settings, 'get_list_currencies' ) ) ) {
						$configured = (array) $settings->get_list_currencies();
						foreach ( $configured as $code => $currency ) {
							if ( is_array( $currency ) && ! empty( $currency['hide'] ) ) {
								continue;
							}
							$source[ $code ] = $currency;
						}
						break;
					}
				}
			} elseif ( 'fox' === $provider ) {
				global $WOOCS;
				if ( is_object( $WOOCS ) && is_callable( array( $WOOCS, 'get_currencies' ) ) ) {
					$source = (array) $WOOCS->get_currencies();
				}
			} elseif ( 'yaycurrency' === $provider ) {
				$helper = 'Yay_Currency\\Helpers\\YayCurrencyHelper';
				if ( class_exists( $helper ) && is_callable( array( $helper, 'converted_currency' ) ) ) {
					$source = (array) $helper::converted_currency();
				}
			} elseif ( 'aelia' === $provider ) {
				foreach ( array( 'Aelia\\WC\\CurrencySwitcher\\WC_Aelia_CurrencySwitcher', 'WC_Aelia_CurrencySwitcher' ) as $class_name ) {
					if ( ! class_exists( $class_name ) || ! is_callable( array( $class_name, 'settings' ) ) ) {
						continue;
					}
					$settings = $class_name::settings();
					foreach ( array( 'enabled_currencies', 'get_enabled_currencies', 'currencies', 'get_currencies' ) as $method ) {
						if ( $settings && is_callable( array( $settings, $method ) ) ) {
							$source = (array) $settings->{$method}();
							break 2;
						}
					}
				}
			} elseif ( 'yith' === $provider ) {
				$instance = function_exists( 'YITH_WCMCS' ) ? YITH_WCMCS() : null;
				foreach ( array( 'get_enabled_currencies', 'get_currencies', 'get_currency_list' ) as $method ) {
					if ( is_object( $instance ) && is_callable( array( $instance, $method ) ) ) {
						$source = (array) $instance->{$method}();
						break;
					}
				}
				if ( empty( $source ) && function_exists( 'yith_wcmcs_get_currencies' ) ) {
					$source = (array) yith_wcmcs_get_currencies();
				}
				if ( empty( $source ) ) {
					$source = (array) get_option( 'yith_wcmcs_currencies', array() );
				}
			}
		} catch ( Throwable $error ) {
			// A provider API failure must not break the WooCommerce settings page.
			$source = array();
		}

		$codes = array();
		if ( 'fox' === $provider ) {
			self::collect_fox_checkout_currency_codes( $source, $codes );
		} else {
			self::collect_checkout_currency_codes( $source, $codes );
		}
		$codes = apply_filters( 'siteassure_checkout_available_currencies', array_keys( $codes ), $adapter );
		$codes = is_array( $codes ) ? $codes : array();

		$normalized = array();
		if ( $store_currency ) {
			$normalized[ $store_currency ] = true;
		}
		foreach ( $codes as $code ) {
			$code = substr( preg_replace( '/[^A-Z0-9]/', '', strtoupper( (string) $code ) ), 0, 8 );
			if ( $code ) {
				$normalized[ $code ] = true;
			}
		}

		$woocommerce_currencies = function_exists( 'get_woocommerce_currencies' ) ? (array) get_woocommerce_currencies() : array();
		$result                 = array();
		foreach ( array_keys( $normalized ) as $code ) {
			$result[ $code ] = isset( $woocommerce_currencies[ $code ] )
				? sprintf( '%1$s — %2$s', $code, $woocommerce_currencies[ $code ] )
				: $code;
		}

		return $result;
	}

	/**
	 * Collect FOX currencies from the top-level keys returned by get_currencies().
	 *
	 * Each top-level key is a configured currency code. The nested arrays contain
	 * fields such as name, rate, symbol, position, decimals, and flag; those field
	 * names must never be exposed as currencies in the checkout-profile editor.
	 *
	 * @param mixed $source FOX currency data.
	 * @param array $codes  Collected codes.
	 * @return void
	 */
	private static function collect_fox_checkout_currency_codes( $source, &$codes ) {
		if ( is_object( $source ) ) {
			$source = get_object_vars( $source );
		}
		if ( ! is_array( $source ) ) {
			return;
		}

		foreach ( array_keys( $source ) as $key ) {
			if ( ! is_string( $key ) ) {
				continue;
			}
			$code = strtoupper( trim( $key ) );
			if ( preg_match( '/^[A-Z0-9]{3,8}$/', $code ) ) {
				$codes[ $code ] = true;
			}
		}
	}

	/**
	 * Collect currency codes from the supported providers' list shapes.
	 *
	 * @param mixed $source Provider data.
	 * @param array $codes  Collected codes.
	 * @param int   $depth  Recursion depth.
	 * @return void
	 */
	private static function collect_checkout_currency_codes( $source, &$codes, $depth = 0 ) {
		if ( $depth > 4 ) {
			return;
		}
		if ( is_string( $source ) ) {
			$code = strtoupper( trim( $source ) );
			if ( preg_match( '/^[A-Z0-9]{3,8}$/', $code ) ) {
				$codes[ $code ] = true;
			}
			return;
		}
		if ( is_object( $source ) ) {
			$source = get_object_vars( $source );
		}
		if ( ! is_array( $source ) ) {
			return;
		}

		foreach ( $source as $key => $value ) {
			if ( is_string( $key ) && in_array( strtolower( $key ), array( 'currency', 'code', 'currency_code', 'iso_code' ), true ) ) {
				self::collect_checkout_currency_codes( $value, $codes, $depth + 1 );
				continue;
			}
			// Only the provider's outer list may use arbitrary keys as currency
			// codes. Nested arrays are metadata unless they expose an explicit
			// currency/code field or are a numeric list of code values.
			if ( 0 === $depth && is_string( $key ) && preg_match( '/^[A-Z0-9]{3,8}$/', strtoupper( $key ) ) ) {
				$codes[ strtoupper( $key ) ] = true;
			}
			if ( is_array( $value ) || is_object( $value ) ) {
				self::collect_checkout_currency_codes( $value, $codes, $depth + 1 );
			} elseif ( is_int( $key ) ) {
				self::collect_checkout_currency_codes( $value, $codes, $depth + 1 );
			}
		}
	}

	/**
	 * Return normalized checkout profiles, including a legacy-settings fallback.
	 *
	 * @param array|null $settings Optional settings.
	 * @return array
	 */
	public static function checkout_profiles( $settings = null ) {
		$settings = is_array( $settings ) ? $settings : self::get_settings();
		$profiles = ! empty( $settings['cloud_woocommerce_profiles'] ) && is_array( $settings['cloud_woocommerce_profiles'] )
			? $settings['cloud_woocommerce_profiles']
			: array();
		$base     = function_exists( 'wc_get_base_location' ) ? wc_get_base_location() : array();
		$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : get_option( 'woocommerce_currency', '' );
		$language = get_option( 'WPLANG' );
		$language = $language ? $language : 'en_US';

		if ( empty( $profiles ) ) {
			$profiles[] = array(
				'id'                => 'default',
				'name'              => __( 'Default storefront', 'site-assurance' ),
				'product_id'        => absint( isset( $settings['cloud_woocommerce_product_id'] ) ? $settings['cloud_woocommerce_product_id'] : 0 ),
				'language'          => str_replace( '_', '-', (string) $language ),
				'currency'          => (string) $currency,
				'billing_country'   => isset( $base['country'] ) ? $base['country'] : '',
				'billing_state'     => isset( $base['state'] ) ? $base['state'] : '',
				'billing_postcode'  => '',
				'product_url'       => '',
				'cart_url'          => function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : '',
				'checkout_url'      => function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : '',
				'expected_gateways' => isset( $settings['expected_gateways'] ) ? (array) $settings['expected_gateways'] : array(),
			);
		}

		$out = array();
		foreach ( $profiles as $index => $profile ) {
			if ( ! is_array( $profile ) ) {
				continue;
			}
			$product_id  = absint( isset( $profile['product_id'] ) ? $profile['product_id'] : 0 );
			$product     = $product_id && function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : false;
			$product_url = isset( $profile['product_url'] ) ? esc_url_raw( $profile['product_url'] ) : '';
			if ( ! $product_url && $product ) {
				$product_url = esc_url_raw( $product->get_permalink() );
			}
			$out[] = array(
				'id'                => sanitize_key( isset( $profile['id'] ) ? $profile['id'] : 'profile-' . ( $index + 1 ) ),
				'name'              => sanitize_text_field( isset( $profile['name'] ) ? $profile['name'] : sprintf( /* translators: %d: checkout profile number. */ __( 'Checkout profile %d', 'site-assurance' ), $index + 1 ) ),
				'product_id'        => $product_id,
				'language'          => substr( preg_replace( '/[^A-Za-z0-9_-]/', '', str_replace( '_', '-', (string) $language ) ), 0, 35 ),
				'currency'          => substr( preg_replace( '/[^A-Z0-9]/', '', strtoupper( isset( $profile['currency'] ) ? $profile['currency'] : $currency ) ), 0, 8 ),
				'billing_country'   => substr( preg_replace( '/[^A-Z]/', '', strtoupper( isset( $profile['billing_country'] ) ? $profile['billing_country'] : ( isset( $base['country'] ) ? $base['country'] : '' ) ) ), 0, 2 ),
				'billing_state'     => substr( sanitize_text_field( isset( $profile['billing_state'] ) ? $profile['billing_state'] : ( isset( $base['state'] ) ? $base['state'] : '' ) ), 0, 80 ),
				'billing_postcode'  => substr( sanitize_text_field( isset( $profile['billing_postcode'] ) ? $profile['billing_postcode'] : '' ), 0, 30 ),
				'product_url'       => $product_url,
				'cart_url'          => esc_url_raw( isset( $profile['cart_url'] ) && $profile['cart_url'] ? $profile['cart_url'] : ( function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : '' ) ),
				'checkout_url'      => esc_url_raw( isset( $profile['checkout_url'] ) && $profile['checkout_url'] ? $profile['checkout_url'] : ( function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : '' ) ),
				'expected_gateways' => array_values( array_unique( array_filter( array_map( 'sanitize_key', isset( $profile['expected_gateways'] ) ? (array) $profile['expected_gateways'] : array() ) ) ) ),
			);
		}

		// A checkout configuration always has one permanent default profile.
		// Promote the first legacy profile when necessary and keep the default
		// first so the UI and cloud payload use a stable, non-removable baseline.
		if ( empty( $out ) ) {
			$out[] = array(
				'id'                => 'default',
				'name'              => __( 'Default storefront', 'site-assurance' ),
				'product_id'        => 0,
				'language'          => str_replace( '_', '-', (string) $language ),
				'currency'          => substr( preg_replace( '/[^A-Z0-9]/', '', strtoupper( (string) $currency ) ), 0, 8 ),
				'billing_country'   => isset( $base['country'] ) ? $base['country'] : '',
				'billing_state'     => isset( $base['state'] ) ? $base['state'] : '',
				'billing_postcode'  => '',
				'product_url'       => '',
				'cart_url'          => function_exists( 'wc_get_cart_url' ) ? esc_url_raw( wc_get_cart_url() ) : '',
				'checkout_url'      => function_exists( 'wc_get_checkout_url' ) ? esc_url_raw( wc_get_checkout_url() ) : '',
				'expected_gateways' => isset( $settings['expected_gateways'] ) ? array_values( array_unique( array_filter( array_map( 'sanitize_key', (array) $settings['expected_gateways'] ) ) ) ) : array(),
			);
		}

		$default_index = null;
		foreach ( $out as $index => $profile ) {
			if ( 'default' === $profile['id'] ) {
				$default_index = $index;
				break;
			}
		}
		if ( null === $default_index ) {
			$out[0]['id'] = 'default';
		} elseif ( 0 !== $default_index ) {
			$default = $out[ $default_index ];
			unset( $out[ $default_index ] );
			array_unshift( $out, $default );
			$out = array_values( $out );
		}

		$used_ids = array( 'default' => true );
		foreach ( $out as $index => &$profile ) {
			if ( 0 === $index ) {
				$profile['id'] = 'default';
				continue;
			}
			$profile_id = sanitize_key( isset( $profile['id'] ) ? $profile['id'] : '' );
			if ( ! $profile_id || isset( $used_ids[ $profile_id ] ) ) {
				$profile_id = 'profile-' . ( $index + 1 );
				while ( isset( $used_ids[ $profile_id ] ) ) {
					$profile_id .= '-copy';
				}
			}
			$profile['id']         = $profile_id;
			$used_ids[ $profile_id ] = true;
		}
		unset( $profile );

		return array_slice( $out, 0, self::CHECKOUT_PROFILE_LIMIT );
	}

	/**
	 * Return purchasable checkout candidates for simple and variable products.
	 *
	 * A zero product ID builds the automatic store-wide pool. A non-zero ID is
	 * an optional advanced override and limits candidates to that parent product.
	 * WooCommerce's purchasability and stock APIs are authoritative because a
	 * product can be available without managing a numeric stock quantity.
	 *
	 * @param int $product_id Optional simple or variable parent product ID.
	 * @param int $limit      Maximum candidates returned.
	 * @return array
	 */
	public static function woocommerce_checkout_candidates( $product_id = 0, $limit = 50 ) {
		if ( ! function_exists( 'wc_get_products' ) || ! function_exists( 'wc_get_product' ) ) {
			return array();
		}

		$limit = max( 1, min( 50, absint( $limit ) ) );
		$args  = array(
			'status'  => 'publish',
			'type'    => array( 'simple', 'variable' ),
			'limit'   => $product_id ? 1 : 100,
			'orderby' => 'name',
			'order'   => 'ASC',
			'return'  => 'objects',
		);
		if ( $product_id ) {
			$args['include'] = array( absint( $product_id ) );
		}

		$products   = wc_get_products( $args );
		$candidates = array();
		foreach ( $products as $product ) {
			if ( ! is_object( $product ) || count( $candidates ) >= $limit ) {
				break;
			}
			// A published product can still be hidden from the public catalog.
			if ( ! $product->is_visible() ) {
				continue;
			}
			if ( $product->is_type( 'simple' ) ) {
				if ( ! $product->is_purchasable() || ! $product->is_in_stock() ) {
					continue;
				}
				$candidates[] = array(
					'id'            => 'product-' . absint( $product->get_id() ),
					'product_id'    => absint( $product->get_id() ),
					'variation_id'  => 0,
					'product_type'  => 'simple',
					'product_name'  => sanitize_text_field( $product->get_name() ),
					'product_url'   => esc_url_raw( $product->get_permalink() ),
					'attributes'    => array(),
				);
				continue;
			}

			if ( ! $product->is_type( 'variable' ) || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
				continue;
			}
			foreach ( (array) $product->get_children() as $variation_id ) {
				if ( count( $candidates ) >= $limit ) {
					break 2;
				}
				$variation = wc_get_product( $variation_id );
				if ( ! $variation || ! $variation->is_type( 'variation' ) || ! $variation->variation_is_visible() || ! $variation->is_purchasable() || ! $variation->is_in_stock() ) {
					continue;
				}
				$attributes = array();
				foreach ( (array) $variation->get_variation_attributes() as $attribute => $value ) {
					$key = sanitize_key( $attribute );
					if ( $key ) {
						$attributes[ $key ] = sanitize_text_field( (string) $value );
					}
				}
				$variation_label = function_exists( 'wc_get_formatted_variation' )
					? wp_strip_all_tags( wc_get_formatted_variation( $variation, true, false, true ) )
					: '';
				$candidates[] = array(
					'id'            => 'variation-' . absint( $variation->get_id() ),
					'product_id'    => absint( $product->get_id() ),
					'variation_id'  => absint( $variation->get_id() ),
					'product_type'  => 'variation',
					'product_name'  => sanitize_text_field( $product->get_name() . ( $variation_label ? ' — ' . $variation_label : '' ) ),
					'product_url'   => esc_url_raw( $product->get_permalink() ),
					'attributes'    => $attributes,
				);
			}
		}

		return $candidates;
	}

	/**
	 * Determine whether the site currently has or previously established a WooCommerce assurance baseline.
	 *
	 * This keeps store diagnostics visible after an unexpected WooCommerce deactivation while avoiding
	 * WooCommerce navigation on sites that have never used it.
	 *
	 * @return bool
	 */
	public static function has_woocommerce_context() {
		if ( self::is_woocommerce_active() ) {
			return true;
		}

		$settings = self::get_settings();

		return ! empty( $settings['gateway_baseline_initialized'] );
	}

	/**
	 * Return current site's local timestamp in MySQL format.
	 *
	 * @return string
	 */
	public static function now_mysql() {
		return current_time( 'mysql' );
	}

	/** Preserve newer/concurrent page baselines with an atomic WordPress option write. */
	public static function compare_and_save_content_baselines( $expected, $replacement ) {
		return self::compare_and_save_option( 'siteassure_critical_page_content_baselines', $expected, $replacement );
	}

	private static function compare_and_save_option( $name, $expected, $replacement ) {
		if ( null === $expected ) return add_option( $name, $replacement, '', false );
		global $wpdb;
		if ( ! is_object( $wpdb ) ) return false;
		$changed = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value=%s WHERE option_name=%s AND BINARY option_value=BINARY %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core table name; values are prepared.
			maybe_serialize( $replacement ), $name, maybe_serialize( $expected ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic compare-and-swap; caches are invalidated below.
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return 1 === $changed;
	}

	/**
	 * Human-friendly date.
	 *
	 * @param string $mysql_date MySQL date.
	 * @return string
	 */
	public static function format_date( $mysql_date ) {
		if ( empty( $mysql_date ) ) {
			return __( 'Never', 'site-assurance' );
		}

		$timestamp = mysql2date( 'U', $mysql_date, false );

		if ( ! $timestamp ) {
			return __( 'Never', 'site-assurance' );
		}

		return sprintf(
			/* translators: %s: human time difference. */
			__( '%s ago', 'site-assurance' ),
			human_time_diff( $timestamp, current_time( 'timestamp' ) )
		);
	}


	/** Format an ISO-8601 timestamp using the WordPress site timezone. */
	public static function format_iso_date( $value ) {
		$timestamp = $value ? strtotime( (string) $value ) : 0;
		if ( ! $timestamp ) {
			return __( 'Never', 'site-assurance' );
		}
		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );
	}

	/**
	 * Normalize and validate a URL for a critical-page check.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function sanitize_monitor_url( $url ) {
		if ( ! is_string( $url ) ) {
			return '';
		}
		$url   = esc_url_raw( trim( $url ), array( 'http', 'https' ) );
		$parts = $url ? wp_parse_url( $url ) : array();
		return ! empty( $parts['host'] ) && ! empty( $parts['scheme'] ) && empty( $parts['user'] ) && empty( $parts['pass'] ) ? $url : '';
	}

	/** Elementor widget IDs are unique within their owning document, not a website. */
	public static function elementor_form_identity( $document_id, $widget_id ) {
		$document_id = absint( $document_id );
		$widget_id = is_scalar( $widget_id ) ? (string) $widget_id : '';
		return $document_id && preg_match( '/^[A-Za-z0-9_-]{1,50}$/D', $widget_id )
			? 'p' . $document_id . '_' . $widget_id : '';
	}

	/** Return the native AJAX identity separately from SiteAssure's stable identity. */
	public static function elementor_form_identity_parts( $identity ) {
		$identity = is_scalar( $identity ) ? (string) $identity : '';
		if ( preg_match( '/^p([1-9][0-9]{0,19})_([A-Za-z0-9_-]{1,50})$/D', $identity, $matches ) ) {
			return array( 'document_id' => $matches[1], 'widget_id' => $matches[2] );
		}
		return array( 'document_id' => '', 'widget_id' => preg_match( '/^[A-Za-z0-9_-]{1,80}$/D', $identity ) ? $identity : '' );
	}

	/** Build selectors that cannot match a copied widget in another document. */
	public static function elementor_form_selectors( $identity, $atomic = false ) {
		$parts = self::elementor_form_identity_parts( $identity );
		$id = $parts['widget_id'];
		$owner = $parts['document_id'] ? ':has(input[name="post_id"][value="' . $parts['document_id'] . '"])' : '';
		$forms = $atomic
			? array( 'form[data-e-type="e-form"][data-id="' . $id . '"]' . $owner, 'form[data-element_type="e-form"][data-id="' . $id . '"]' . $owner )
			: array( 'form.elementor-form:has(input[name="form_id"][value="' . $id . '"])' . $owner );
		if ( $atomic && $parts['document_id'] ) {
			// Atomic's native getPostId() reads the nearest Elementor document wrapper.
			$document = '[data-elementor-id="' . $parts['document_id'] . '"]';
			$forms = array( $document . ' form[data-e-type="e-form"][data-id="' . $id . '"]:not(' . $document . ' [data-elementor-id] form)' );
		}
		$submit = array();
		foreach ( $forms as $form ) {
			$submit[] = $form . ' button[type="submit"]';
			if ( $atomic ) $submit[] = $form . ' input[type="submit"]';
		}
		return array( 'form' => implode( ', ', $forms ), 'submit' => implode( ', ', $submit ) );
	}

	/** Count explicit form selections without querying provider inventories. */
	public static function monitored_form_provider_counts( $settings = null ) {
		$settings = null === $settings ? self::get_settings() : $settings;
		$keys = (array) ( $settings['tracked_forms'] ?? array() );
		if ( ! $keys ) foreach ( (array) ( $settings['tracked_cf7_forms'] ?? array() ) as $id ) if ( absint( $id ) ) $keys[] = 'cf7:' . absint( $id );
		$counts = array();
		foreach ( array_unique( $keys ) as $key ) {
			if ( ! is_string( $key ) || ! preg_match( '/^(cf7|wpforms|gravityforms|formidable|elementor|divi|ninjaforms):([A-Za-z0-9_-]{1,100})$/D', $key, $match ) || '0' === $match[2] ) continue;
			$counts[ $match[1] ] = ( $counts[ $match[1] ] ?? 0 ) + 1;
		}
		return $counts;
	}

	/** Canonical plugin ownership used by selection and provider-availability policy. */
	public static function form_provider_for_plugin( $file ) {
		$map = array(
			'contact-form-7/wp-contact-form-7.php' => 'cf7',
			'gravityforms/gravityforms.php' => 'gravityforms',
			'wpforms-lite/wpforms.php' => 'wpforms', 'wpforms/wpforms.php' => 'wpforms',
			'formidable/formidable.php' => 'formidable', 'formidable-pro/formidable-pro.php' => 'formidable',
			'ninja-forms/ninja-forms.php' => 'ninjaforms',
			'elementor-pro/elementor-pro.php' => 'elementor',
			'divi/style.css' => 'divi',
		);
		return $map[ strtolower( (string) $file ) ] ?? '';
	}

	/** Resolve a monitored page or form placement in the content's own language. */
	public static function form_page_permalink( $post_id, $language = '' ) {
		$post_id = absint( $post_id );
		$languages = $language ? self::wpglobus_form_languages() : array();
		if ( $post_id && in_array( $language, $languages, true ) ) {
			$config = WPGlobus::Config();
			$previous_language = $config->language;
			try {
				// Permalink extensions may translate the slug as well as the prefix.
				// Scope the read, then restore the caller's language even on failure.
				$config->language = $language;
				$url = self::sanitize_monitor_url( get_permalink( $post_id ) );
				return $url ? self::sanitize_form_monitor_url( WPGlobus_Utils::localize_url( $url, $language ) ) : '';
			} finally {
				$config->language = $previous_language;
			}
		}
		$url     = $post_id ? self::sanitize_monitor_url( get_permalink( $post_id ) ) : '';
		if ( ! $url || false === has_filter( 'wpml_permalink' ) ) {
			return $url;
		}

		$language = apply_filters( 'wpml_post_language_details', null, $post_id );
		if ( ! is_array( $language ) || empty( $language['language_code'] ) ) {
			return $url;
		}

		// Full resolution uses the translated slug as well as the language URL prefix.
		return self::sanitize_monitor_url( apply_filters( 'wpml_permalink', $url, $language['language_code'], true ) ) ?: $url;
	}

	/** Enabled WPGlobus languages, in a stable order independent of this request. */
	public static function wpglobus_form_languages() {
		if ( ! is_callable( array( 'WPGlobus', 'Config' ) )
			|| ! is_callable( array( 'WPGlobus_Core', 'extract_text' ) )
			|| ! is_callable( array( 'WPGlobus_Utils', 'localize_url' ) ) ) {
			return array();
		}
		$config = WPGlobus::Config();
		$languages = array_values( array_unique( array_filter( (array) ( $config->enabled_languages ?? array() ), static function ( $code ) {
			return is_string( $code ) && (bool) preg_match( '/^[a-z]{2,3}(?:[-_][a-z0-9]{2,8})?$/D', $code );
		} ) ) );
		$default = $config->default_language ?? '';
		if ( in_array( $default, $languages, true ) ) {
			$languages = array_merge( array( $default ), array_values( array_diff( $languages, array( $default ) ) ) );
		}
		return $languages;
	}

	/** Inspect translated content without rendering shortcodes or changing global language. */
	public static function form_content_variants( $content ) {
		$languages = self::wpglobus_form_languages();
		if ( ! $languages ) {
			return array( '' => (string) $content );
		}
		$variants = array();
		foreach ( $languages as $language ) {
			// extract_text retains shared markup and every matching language block.
			// Older qTranslate-style records use WPGlobus's compatible text parser.
			if ( false === strpos( (string) $content, '{:' )
				&& preg_match( '/(?:\[:|<!--:|&lt;!--:)[a-z]{2}/', (string) $content )
				&& is_callable( array( 'WPGlobus_Core', 'text_filter' ) ) ) {
				$variants[ $language ] = (string) WPGlobus_Core::text_filter( $content, $language, WPGlobus::RETURN_EMPTY );
			} else {
				$variants[ $language ] = (string) WPGlobus_Core::extract_text( (string) $content, $language );
			}
		}
		return $variants;
	}

	/** Queue each public language URL once, including secondary-language pages. */
	public static function form_page_language_urls( $post_id, $url = '' ) {
		$languages = self::wpglobus_form_languages();
		if ( ! $languages ) {
			$url = $url ? $url : self::form_page_permalink( $post_id );
			return $url ? array( '' => $url ) : array();
		}
		$urls = array();
		foreach ( $languages as $language ) {
			$localized = $post_id ? self::form_page_permalink( $post_id, $language )
				: self::sanitize_form_monitor_url( WPGlobus_Utils::localize_url( $url, $language ) );
			if ( $localized ) {
				$urls[ $language ] = $localized;
			}
		}
		return $urls;
	}

	/** Identify a WPGlobus URL without relying on the current request language. */
	public static function form_url_language( $url ) {
		$languages = self::wpglobus_form_languages();
		if ( ! $languages || ! is_callable( array( 'WPGlobus_Utils', 'extract_language_from_url' ) ) ) {
			return '';
		}
		$language = WPGlobus_Utils::extract_language_from_url( $url );
		return in_array( $language, $languages, true ) ? $language : $languages[0];
	}

	/** Validate an administrator-selected form page on this website. */
	public static function sanitize_form_monitor_url( $url ) {
		$url = self::sanitize_monitor_url( $url );
		$parts = $url ? wp_parse_url( $url ) : array();
		$home = wp_parse_url( home_url( '/' ) );
		if ( empty( $parts['host'] ) || empty( $home['host'] ) || ! empty( $parts['user'] ) || ! empty( $parts['pass'] )
			|| strtolower( $parts['host'] ) !== strtolower( $home['host'] ) ) {
			return '';
		}
		$port = isset( $parts['port'] ) ? absint( $parts['port'] ) : ( 'http' === strtolower( $parts['scheme'] ?? '' ) ? 80 : 443 );
		$home_port = isset( $home['port'] ) ? absint( $home['port'] ) : ( 'http' === strtolower( $home['scheme'] ?? '' ) ? 80 : 443 );
		return $port === $home_port ? $url : '';
	}

	/** Bind the discovery cache buster to this public path. Never sign a visitor query. */
	public static function form_discovery_url( $url ) {
		$marker = wp_generate_password( 8, false, false );
		$parts = wp_parse_url( $url );
		if ( function_exists( 'wp_salt' ) && self::sanitize_form_monitor_url( $url ) && ! isset( $parts['query'] ) && ! isset( $parts['fragment'] ) ) {
			$marker .= '.' . time();
			$marker .= '.' . self::discovery_signature( $parts['path'] ?? '/', $marker );
		}
		return add_query_arg( '_siteassure_form_discovery', $marker, $url );
	}

	private static function discovery_signature( $path, $marker ) {
		return hash_hmac( 'sha256', implode( "\n", array( 'siteassure-discovery-v1', $path, $marker ) ), wp_salt( 'auth' ) );
	}

	/** A discovery request still records the fatal. Only its signed query can be discarded. */
	public static function is_signed_form_discovery( $uri ) {
		if ( ! function_exists( 'wp_salt' ) || ! is_string( $uri )
			|| ! preg_match( '~^(/[^?#]*)\?_siteassure_form_discovery=([a-zA-Z0-9]{8}\.([0-9]{10}))\.([a-f0-9]{64})$~D', $uri, $parts )
			|| abs( time() - (int) $parts[3] ) > 300 ) { return false; }
		return hash_equals( self::discovery_signature( $parts[1], $parts[2] ), $parts[4] );
	}

	/**
	 * Return a stable identity for one configured critical page.
	 *
	 * Scan check IDs retain their legacy list position for the cloud payload, but
	 * local incidents must follow the page when an administrator reorders that
	 * list. Prefer the WordPress post ID and otherwise use the normalized URL.
	 *
	 * @param array $page Page configuration or critical-page check details.
	 * @return string
	 */
	public static function critical_page_identity( $page ) {
		$page    = is_array( $page ) ? $page : array();
		$post_id = absint( isset( $page['post_id'] ) ? $page['post_id'] : 0 );
		if ( $post_id ) {
			return 'critical_page_post_' . $post_id;
		}

		$url = isset( $page['url'] ) ? self::sanitize_monitor_url( $page['url'] ) : '';
		if ( ! $url ) {
			return '';
		}

		return 'critical_page_url_' . substr( sha1( strtolower( untrailingslashit( $url ) ) ), 0, 20 );
	}

	/**
	 * Return the stable local incident identity for a scan check.
	 *
	 * @param array $check Scan check.
	 * @return string
	 */
	public static function incident_identity( $check ) {
		$check = is_array( $check ) ? $check : array();
		$id    = sanitize_key( isset( $check['id'] ) ? $check['id'] : '' );
		if ( '' === $id || 0 !== strpos( $id, 'critical_page_' ) ) {
			return $id;
		}

		$details  = isset( $check['details'] ) && is_array( $check['details'] ) ? $check['details'] : array();
		$identity = self::critical_page_identity( $details );
		if ( ! $identity ) {
			return $id;
		}

		return false !== strpos( $id, '_security_challenge' )
			? $identity . '_security_challenge'
			: $identity;
	}


	/**
	 * Determine whether two HTTP(S) URLs belong to the same WordPress site host.
	 *
	 * The comparison normalizes common www aliases and default ports but never
	 * treats a subdomain or unrelated host as equivalent.
	 *
	 * @param string $candidate Candidate URL.
	 * @param string $site_url Site URL.
	 * @return bool
	 */
	public static function same_site_url( $candidate, $site_url ) {
		$candidate = esc_url_raw( (string) $candidate, array( 'http', 'https' ) );
		$site_url  = esc_url_raw( (string) $site_url, array( 'http', 'https' ) );
		if ( ! $candidate || ! $site_url ) {
			return false;
		}

		$candidate_parts = wp_parse_url( $candidate );
		$site_parts      = wp_parse_url( $site_url );
		if ( empty( $candidate_parts['host'] ) || empty( $site_parts['host'] ) ) {
			return false;
		}

		$normalize_host = static function ( $host ) {
			$host = strtolower( rtrim( (string) $host, '.' ) );
			return 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : $host;
		};
		if ( $normalize_host( $candidate_parts['host'] ) !== $normalize_host( $site_parts['host'] ) ) {
			return false;
		}

		$port_for = static function ( $parts ) {
			if ( ! empty( $parts['port'] ) ) {
				return absint( $parts['port'] );
			}
			return isset( $parts['scheme'] ) && 'http' === strtolower( $parts['scheme'] ) ? 80 : 443;
		};

		return $port_for( $candidate_parts ) === $port_for( $site_parts );
	}

	/**
	 * Generate a compact identifier for event deduplication.
	 *
	 * @param array $parts Identifier parts.
	 * @return string
	 */
	public static function fingerprint( $parts ) {
		$values = array_map(
			static function ( $part ) {
				if ( is_array( $part ) || is_object( $part ) ) {
					return self::json_encode( $part );
				}
				if ( is_bool( $part ) ) {
					return $part ? '1' : '0';
				}
				if ( null === $part ) {
					return '';
				}
				return is_scalar( $part ) ? (string) $part : '';
			},
			(array) $parts
		);
		return hash( 'sha256', implode( '|', $values ) );
	}

	/**
	 * Sanitize a mail transport error before it is stored or displayed.
	 *
	 * Authentication errors are useful for diagnosis, but recipients, bearer
	 * tokens, passwords, API keys, and URL query credentials are not retained.
	 *
	 * @param string $message Raw error text.
	 * @return string
	 */
	public static function sanitize_mail_error( $message ) {
		return self::sanitize_mail_error_text( $message );
	}

	/** Bounded fatal excerpts shared by durable capture, cloud reporting and diagnostics. */
	public static function fatal_event_evidence( $events ) {
		$result = array();
		foreach ( (array) $events as $event ) {
			$context = (array) ( $event['context'] ?? array() );
			$file = wp_normalize_path( (string) ( $context['file'] ?? '' ) );
			$file = preg_match( '~(?:^|/)((?:wp-content|wp-includes|wp-admin)/[^\s]+)$~i', $file, $matches ) ? $matches[1] : basename( $file );
			$message = preg_split( '/\s+Stack trace\s*:/i', (string) ( $event['message'] ?? '' ), 2 )[0];
			$message = preg_replace( '/\b(?:password|passwd|token|client[_ -]?secret|api[_ -]?key|access[_ -]?token|refresh[_ -]?token|cookie|nonce|authorization|signature)\s*[:=]\s*(?:"[^"]*"|\'[^\']*\'|[^\s,;]+)/i', '[redacted]', $message );
			$message = preg_replace( '~\b(?:https?|ftp|mysql|postgres(?:ql)?|redis|mongodb(?:\+srv)?):\/\/[^\s<>"\']+~i', '[URL removed]', $message );
			$message = preg_replace( '/\b(?:\d{1,3}\.){3}\d{1,3}\b/', '[address removed]', $message );
			$message = preg_replace( '~(?<![\w/])(?:[A-Za-z]:[\\\\/]|/)[^\s<>"\'(),;]+~', '[path removed]', $message );
			$result[] = array(
				'id'          => absint( $event['id'] ?? 0 ),
				'fingerprint' => $event['fingerprint'] ?? '',
				'created_at'  => $event['created_at'] ?? '',
				'occurred_at' => self::fatal_event_utc( $event['created_at'] ?? '' ),
				'title'       => SiteAssure_Utils::sanitize_monitoring_diagnostic( $event['title'] ?? '' ),
				'message'     => SiteAssure_Utils::sanitize_monitoring_diagnostic( $message ),
				'context'     => array(
					'file'            => preg_match( '~^[\w./-]{1,300}$~', $file ) ? $file : '',
					'line'            => absint( $context['line'] ?? 0 ),
					'update_group_id' => sanitize_key( $context['update_group_id'] ?? '' ),
					'fatal_group_id' => sanitize_key( $context['fatal_group_id'] ?? '' ),
					'occurrence_revision' => sanitize_key( $context['occurrence_revision'] ?? '' ),
					'occurrence_count' => absint( $context['occurrence_count'] ?? 0 ),
					'request_kind' => sanitize_key( $context['request_kind'] ?? 'unknown' ),
					'request_method' => sanitize_key( $context['request_method'] ?? 'unknown' ),
				),
			);
		}
		return $result;
	}

	private static function fatal_event_utc( $value ) {
		if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value ) ) { return null; }
		$date = date_create_immutable_from_format( '!Y-m-d H:i:s', $value, wp_timezone() );
		$errors = DateTimeImmutable::getLastErrors();
		return $date && ( ! is_array( $errors ) || ( ! $errors['warning_count'] && ! $errors['error_count'] ) )
			? $date->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' ) : null;
	}

	/** Redact diagnostic text before storing synthetic-check evidence. */
	public static function sanitize_monitoring_diagnostic( $message ) {
		$message = self::sanitize_mail_error_text( is_scalar( $message ) ? (string) $message : '' );
		$message = preg_replace( '#https?://[^\s]+#i', '[URL removed]', $message );
		$message = preg_replace( '/\b(token|nonce|cookie|signature|captcha[_-]?key)\s*[:=]\s*[^\s,;]+/i', '$1=[redacted]', $message );
		$message = preg_replace( '/\b[A-Za-z0-9_\-]{40,}\b/', '[identifier removed]', $message );
		return substr( $message, 0, 500 );
	}

	private static function sanitize_mail_error_text( $message ) {
		$message = sanitize_text_field( wp_strip_all_tags( (string) $message ) );
		$message = preg_replace( '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[email removed]', $message );
		$message = preg_replace( '/\b(Bearer\s+)[A-Z0-9._~+\/=\-]+/i', '$1[redacted]', $message );
		$message = preg_replace( '/\b(client[_\s-]?secret|password|passwd|access[_\s-]?token|refresh[_\s-]?token|api[_\s-]?key|authorization)\s*[:=]\s*[^\s,;]+/i', '$1=[redacted]', $message );
		$message = preg_replace_callback(
			'/https?:\/\/[^\s]+/i',
			static function ( $matches ) {
				$url = esc_url_raw( $matches[0] );
				if ( ! $url ) {
					return '[URL removed]';
				}
				$parts = wp_parse_url( $url );
				if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
					return '[URL removed]';
				}
				$safe = $parts['scheme'] . '://' . $parts['host'];
				if ( ! empty( $parts['port'] ) ) {
					$safe .= ':' . absint( $parts['port'] );
				}
				if ( ! empty( $parts['path'] ) ) {
					$safe .= $parts['path'];
				}
				return $safe;
			},
			$message
		);
		$message = trim( preg_replace( '/\s+/', ' ', $message ) );

		return wp_html_excerpt( $message, 500, '…' );
	}

	/**
	 * Update generic mail health for a SiteAssure-owned real mail attempt.
	 *
	 * These attempts update current health but remain excluded from website mail
	 * counters so the operational metrics still describe normal site traffic.
	 *
	 * @param bool   $sent Whether wp_mail() accepted the message.
	 * @param string $source SiteAssure source identifier.
	 * @param string $error Sanitized failure detail.
	 * @return void
	 */
	private static function update_internal_mail_health( $sent, $source, $error = '' ) {
		if ( class_exists( 'SiteAssure_Mail_Assurance' ) ) {
			$context = SiteAssure_Mail_Assurance::context( array( 'source' => sanitize_key( $source ) ) );
			if ( $sent ) { SiteAssure_Mail_Assurance::success( $context, false ); } else { SiteAssure_Mail_Assurance::failure( $error ?: __( 'WordPress could not hand the message to its configured mail transport.', 'site-assurance' ), $context, false ); }
			return;
		}
		$runtime = get_option( 'siteassure_mail_runtime', array() );
		$runtime = wp_parse_args(
			is_array( $runtime ) ? $runtime : array(),
			array(
				'last_success_at'     => '',
				'last_failure_at'     => '',
				'last_status'         => 'unknown',
				'last_error'          => '',
				'last_success_source' => '',
				'last_failure_source' => '',
				'success_count'       => 0,
				'failure_count'       => 0,
			)
		);
		$was_failing = 'critical' === $runtime['last_status'];

		if ( $sent ) {
			$runtime['last_success_at']     = self::now_mysql();
			$runtime['last_success_source'] = sanitize_key( $source );
			$runtime['last_status']         = 'pass';
			$runtime['last_error']          = '';
			self::clear_local_mail_alert_throttle();
		} else {
			$runtime['last_failure_at']     = self::now_mysql();
			$runtime['last_failure_timestamp'] = time();
			$runtime['last_failure_source'] = sanitize_key( $source );
			$runtime['last_status']         = 'critical';
			$runtime['last_error']          = $error ? self::sanitize_mail_error( $error ) : __( 'WordPress could not hand the message to its configured mail transport.', 'site-assurance' );
		}

		update_option( 'siteassure_mail_runtime', $runtime, false );
		if ( $sent && $was_failing ) {
			self::schedule_mail_recovery_check();
		}
	}

	/** Return the last failure time in UTC, including runtime saved before UTC timestamps were recorded. */
	public static function mail_failure_timestamp( $runtime ) {
		if ( ! is_array( $runtime ) || 'critical' !== ( $runtime['last_status'] ?? '' ) ) {
			return 0;
		}
		return (int) ( $runtime['last_failure_timestamp'] ?? ( empty( $runtime['last_failure_at'] ) ? 0 : get_gmt_from_date( $runtime['last_failure_at'], 'U' ) ) );
	}

	/** Recover only the failure covered by this authenticated, independently received message. */
	public static function recover_mail_from_cloud( $failure_at, $proof ) {
		if ( ! $failure_at || ! is_array( $proof ) || ! is_string( $proof['attempted_at'] ?? null ) || ! is_string( $proof['received_at'] ?? null ) ) {
			return;
		}
		$attempted_at = strtotime( $proof['attempted_at'] );
		$received_at = strtotime( $proof['received_at'] );
		if ( false === $attempted_at || false === $received_at || $attempted_at <= $failure_at || $received_at < $attempted_at || $received_at > time() + 300 ) {
			return;
		}
		$runtime = get_option( 'siteassure_mail_runtime', array() );
		if ( self::mail_failure_timestamp( $runtime ) !== $failure_at ) {
			return;
		}
		if ( class_exists( 'SiteAssure_Mail_Assurance' ) && ! empty( $runtime['active_failures'] ) ) {
			SiteAssure_Mail_Assurance::success( array( 'source' => 'cloud_verified' ), false, $attempted_at ); return;
		}
		$next = $runtime;
		$next['last_success_at'] = wp_date( 'Y-m-d H:i:s', $attempted_at );
		$next['last_success_source'] = 'cloud_verified';
		$next['last_status'] = 'pass';
		$next['last_error'] = '';
		if ( self::compare_and_save_option( 'siteassure_mail_runtime', $runtime, $next ) ) {
			self::clear_local_mail_alert_throttle();
			self::schedule_mail_recovery_check();
		}
	}

	public static function clear_local_mail_alert_throttle() {
		delete_option( 'siteassure_last_local_alert_attempt' );
		delete_option( 'siteassure_last_local_alert_suppressed_at' );
		delete_option( 'siteassure_last_local_alert_source' );
	}

	public static function schedule_mail_recovery_check() {
		if ( self::is_onboarding_complete() && ! wp_next_scheduled( 'siteassure_mail_recovery_check' ) ) {
			wp_schedule_single_event( time() + 5, 'siteassure_mail_recovery_check' );
		}
	}

	/**
	 * Send a SiteAssure-owned email without counting it as observed website mail.
	 *
	 * The current transport result is captured even though the normal website mail
	 * counters ignore SiteAssure-owned messages. This lets heartbeat, manual
	 * test, summary, and alert failures update the generic mail-health status.
	 *
	 * @param string|array $to Recipient or recipients.
	 * @param string       $subject Subject.
	 * @param string       $message Message.
	 * @param string|array $headers Optional headers.
	 * @param string|array $attachments Optional attachments.
	 * @param string       $source SiteAssure source identifier.
	 * @return bool
	 */
	public static function send_internal_mail( $to, $subject, $message, $headers = '', $attachments = array(), $source = 'siteassure' ) {
		$result = array(
			'status' => 'unknown',
			'error'  => '',
			'source' => sanitize_key( $source ),
		);

		if ( in_array( $result['source'], array( 'scan_alert', 'immediate_alert', 'weekly_summary' ), true ) ) {
			update_option( 'siteassure_last_local_alert_attempt', time(), false );
			update_option( 'siteassure_last_local_alert_source', $result['source'], false );
		}

		$on_success = static function () use ( &$result ) {
			$result['status'] = 'pass';
		};
		$on_failure = static function ( $error ) use ( &$result ) {
			$result['status'] = 'critical';
			$result['error']  = SiteAssure_Utils::sanitize_mail_error( is_wp_error( $error ) ? $error->get_error_message() : $error );
		};

		add_action( 'wp_mail_succeeded', $on_success, PHP_INT_MAX, 1 );
		add_action( 'wp_mail_failed', $on_failure, PHP_INT_MAX, 1 );
		$GLOBALS['siteassure_internal_mail_running'] = true;
		try {
			$sent = (bool) wp_mail( $to, $subject, $message, $headers, $attachments );
		} finally {
			unset( $GLOBALS['siteassure_internal_mail_running'] );
			remove_action( 'wp_mail_succeeded', $on_success, PHP_INT_MAX );
			remove_action( 'wp_mail_failed', $on_failure, PHP_INT_MAX );
		}

		if ( $sent && 'critical' !== $result['status'] ) {
			$result['status'] = 'pass';
		} elseif ( ! $sent ) {
			$result['status'] = 'critical';
			if ( ! $result['error'] ) {
				$result['error'] = __( 'WordPress could not hand the message to its configured mail transport.', 'site-assurance' );
			}
		}

		self::$last_internal_mail_result = $result;
		self::update_internal_mail_health( 'pass' === $result['status'], $result['source'], $result['error'] );

		return 'pass' === $result['status'];
	}

	/**
	 * Return the result captured from the most recent SiteAssure-owned email.
	 *
	 * @return array
	 */
	public static function get_last_internal_mail_result() {
		return wp_parse_args(
			self::$last_internal_mail_result,
			array(
				'status' => 'unknown',
				'error'  => '',
				'source' => '',
			)
		);
	}

	/**
	 * Whether the most recent observed or SiteAssure-owned mail attempt failed.
	 *
	 * @return bool
	 */
	public static function is_local_mail_unhealthy() {
		$runtime = get_option( 'siteassure_mail_runtime', array() );

		return is_array( $runtime ) && isset( $runtime['last_status'] ) && 'critical' === $runtime['last_status'];
	}

	/**
	 * Return the observed health of WordPress scheduled task execution.
	 *
	 * DISABLE_WP_CRON only disables page-load spawning. It is not itself a
	 * failure because a server scheduler may still call wp-cron.php. Site
	 * Assurance therefore records real cron requests and a lightweight hourly
	 * callback, then evaluates those observations together with the daily scan.
	 *
	 * @return array
	 */
	public static function get_schedule_status() {
		$now             = time();
		$next_scan       = wp_next_scheduled( 'siteassure_scheduled_scan' );
		$next_heartbeat  = wp_next_scheduled( 'siteassure_cron_heartbeat' );
		$last_started    = absint( get_option( 'siteassure_last_scheduled_scan_started_at', 0 ) );
		$last_completed  = absint( get_option( 'siteassure_last_scheduled_scan_completed_at', 0 ) );
		$last_cron       = absint( get_option( 'siteassure_last_cron_request_at', 0 ) );
		$last_heartbeat  = absint( get_option( 'siteassure_last_cron_heartbeat_at', 0 ) );
		$activated_at    = absint( get_option( 'siteassure_activated_at', 0 ) );
		$running         = (bool) get_transient( 'siteassure_scheduled_scan_running' );
		$wp_cron_off     = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$heartbeat_age   = $last_heartbeat ? max( 0, $now - $last_heartbeat ) : 0;
		$scan_age        = $last_completed ? max( 0, $now - $last_completed ) : 0;
		$overdue_days    = $last_completed ? max( 0, (int) floor( $scan_age / DAY_IN_SECONDS ) - 1 ) : 0;
		$grace_elapsed   = $activated_at && $now - $activated_at > 2 * HOUR_IN_SECONDS;

		$status  = 'pass';
		$title   = $wp_cron_off ? __( 'External cron is working', 'site-assurance' ) : __( 'WordPress cron is healthy', 'site-assurance' );
		$message = $last_heartbeat
			? sprintf( /* translators: %s: human-readable elapsed time. */ __( 'SiteAssure scheduled tasks last ran %s ago.', 'site-assurance' ), human_time_diff( $last_heartbeat, $now ) )
			: __( 'SiteAssure is waiting to observe its first cron-health callback.', 'site-assurance' );

		if ( $running ) {
			$title   = __( 'Automatic assurance is running', 'site-assurance' );
			$message = __( 'A scheduled local assurance scan is currently in progress.', 'site-assurance' );
		} elseif ( ! $next_scan ) {
			$status  = 'critical';
			$title   = __( 'Automatic assurance is not scheduled', 'site-assurance' );
			$message = __( 'The daily SiteAssure event is missing from WP-Cron. SiteAssure will retry automatically, or you can create it now.', 'site-assurance' );
		} elseif ( ! $next_heartbeat ) {
			$status  = 'warning';
			$title   = __( 'Cron health check is not scheduled', 'site-assurance' );
			$message = __( 'The SiteAssure cron-health event is missing and will be recreated automatically.', 'site-assurance' );
		} elseif ( $last_heartbeat && $heartbeat_age > 4 * HOUR_IN_SECONDS ) {
			$status  = 'critical';
			$title   = $wp_cron_off ? __( 'External cron is not running reliably', 'site-assurance' ) : __( 'WordPress cron is not running reliably', 'site-assurance' );
			$message = sprintf( /* translators: %s: human-readable elapsed time. */ __( 'The SiteAssure cron heartbeat has not completed for %s.', 'site-assurance' ), human_time_diff( $last_heartbeat, $now ) );
		} elseif ( $last_heartbeat && $heartbeat_age > 2 * HOUR_IN_SECONDS ) {
			$status  = 'warning';
			$title   = $wp_cron_off ? __( 'External cron appears delayed', 'site-assurance' ) : __( 'WordPress cron appears delayed', 'site-assurance' );
			$message = sprintf( /* translators: %s: human-readable elapsed time. */ __( 'The SiteAssure cron heartbeat last completed %s ago.', 'site-assurance' ), human_time_diff( $last_heartbeat, $now ) );
		} elseif ( ! $last_heartbeat && $grace_elapsed ) {
			$status  = 'warning';
			$title   = $wp_cron_off ? __( 'External cron has not been verified', 'site-assurance' ) : __( 'WordPress cron has not been verified', 'site-assurance' );
			$message = $last_cron
				? sprintf( /* translators: %s: human-readable elapsed time. */ __( 'A cron request was observed %s ago, but the SiteAssure heartbeat has not executed.', 'site-assurance' ), human_time_diff( $last_cron, $now ) )
				: __( 'SiteAssure has not observed a cron request or its scheduled heartbeat. Check the server scheduler if page-load cron is disabled.', 'site-assurance' );
		} elseif ( ! $last_heartbeat ) {
			$status  = 'info';
			$title   = $wp_cron_off ? __( 'External cron verification pending', 'site-assurance' ) : __( 'Cron verification pending', 'site-assurance' );
			$message = __( 'SiteAssure will confirm cron health after its first hourly heartbeat runs.', 'site-assurance' );
		} elseif ( $last_completed && $scan_age > 3 * DAY_IN_SECONDS ) {
			$status  = 'critical';
			$title   = __( 'Automatic assurance has stopped', 'site-assurance' );
			$message = sprintf( /* translators: %s: human-readable elapsed time. */ __( 'Cron is running, but the most recent completed daily assurance scan was %s ago.', 'site-assurance' ), human_time_diff( $last_completed, $now ) );
		} elseif ( $last_completed && $scan_age > 36 * HOUR_IN_SECONDS ) {
			$status  = 'warning';
			$title   = __( 'Automatic assurance is delayed', 'site-assurance' );
			$message = sprintf( /* translators: %s: human-readable elapsed time. */ __( 'Cron is running, but the most recent completed daily assurance scan was %s ago.', 'site-assurance' ), human_time_diff( $last_completed, $now ) );
		} elseif ( ! $last_completed && $grace_elapsed ) {
			$status  = 'warning';
			$title   = __( 'No scheduled assurance scan has completed', 'site-assurance' );
			$message = __( 'Cron activity is being observed, but no completed daily assurance scan is recorded yet.', 'site-assurance' );
		}

		return array(
			'status'              => $status,
			'title'               => $title,
			'message'             => $message,
			'last_started'        => $last_started,
			'last_completed'      => $last_completed,
			'last_cron_request'   => $last_cron,
			'last_cron_heartbeat' => $last_heartbeat,
			'next_scheduled'      => $next_scan ? absint( $next_scan ) : 0,
			'next_heartbeat'      => $next_heartbeat ? absint( $next_heartbeat ) : 0,
			'overdue_days'        => $overdue_days,
			'wp_cron_off'         => $wp_cron_off,
			'running'             => $running,
		);
	}

}

/**
 * Sanitize an unslashed request value against one explicit, fixed schema.
 * Keeping the boundary as a named function also lets WordPressCS recognize
 * the custom sanitizer without suppressing its input-security checks.
 *
 * @param mixed  $value  Unslashed request input.
 * @param string $schema Schema selected by plugin code, never by the request.
 * @return string|int|array
 */
function siteassure_sanitize_request( $value, $schema ) {
	if ( ! is_string( $schema ) ) {
		return '';
	}
	switch ( $schema ) {
		case 'text_list':
			return SiteAssure_Utils::sanitize_string_list( $value );
		case 'key_list':
			return SiteAssure_Utils::sanitize_string_list( $value, 'key' );
		case 'text_map':
			return SiteAssure_Utils::sanitize_text_map( $value );
		case 'critical_pages':
			return SiteAssure_Utils::sanitize_critical_page_input( $value );
		case 'checkout_profiles':
			return SiteAssure_Utils::sanitize_checkout_profile_input( $value );
		case 'http_auth_password':
			return SiteAssure_Utils::sanitize_http_auth_password( $value );
		case 'integer':
			return SiteAssure_Utils::sanitize_integer_input( $value );
		case 'proxy_schemes':
			return SiteAssure_Utils::sanitize_proxy_schemes( $value );
		case 'cf_visitor_scheme':
			return SiteAssure_Utils::sanitize_cf_visitor_scheme( $value );
		default:
			return '';
	}
}
