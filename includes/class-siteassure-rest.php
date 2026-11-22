<?php
/**
 * REST API endpoints reserved for the local UI and future cloud connection.
 *
 * @package SiteAssure
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SiteAssure_REST {

	/**
	 * Logger.
	 *
	 * @var SiteAssure_Logger
	 */
	private $logger;

	/**
	 * Cloud connection service.
	 *
	 * @var SiteAssure_Cloud
	 */
	private $cloud;

	/**
	 * Constructor.
	 *
	 * @param SiteAssure_Logger $logger Logger.
	 * @param SiteAssure_Cloud  $cloud  Cloud service.
	 */
	public function __construct( SiteAssure_Logger $logger, SiteAssure_Cloud $cloud ) {
		$this->logger = $logger;
		$this->cloud  = $cloud;
	}

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		// WooCommerce AJAX keeps the customer's authenticated browser session.
		// REST cookie authentication otherwise downgrades nonce-less reads to guests.
		add_action( 'wc_ajax_siteassure_checkout_context', array( $this, 'checkout_context_ajax' ) );
	}

	/** Absolute same-origin URL, including WordPress sites in a subdirectory. */
	public static function checkout_context_url() {
		return add_query_arg( 'wc-ajax', 'siteassure_checkout_context', home_url( '/' ) );
	}

	/**
	 * Define REST routes.
	 *
	 * @return void
	 */
	public function routes() {
		register_rest_route(
			'site-assurance/v1',
			'/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'status' ),
				'permission_callback' => function() {
					return current_user_can( 'manage_options' );
				},
			)
		);

		register_rest_route(
			'site-assurance/v1',
			'/cloud-wake',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'cloud_wake' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			'site-assurance/v1',
			'/formidable-registration-validation',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this->cloud, 'validate_formidable_registration_test' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			'site-assurance/v1',
			'/checkout-context',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'checkout_context' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Return non-sensitive WooCommerce session context for the cloud checkout browser.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public function checkout_context() {
		// Never initialize a guest session over a logged-in customer's session.
		if ( ! is_user_logged_in() && wp_validate_auth_cookie( '', 'logged_in' ) ) {
			return new WP_Error( 'siteassure_checkout_context_nonce_required', __( 'Use the session-aware checkout context endpoint or a valid REST nonce.', 'site-assurance' ), array( 'status' => 403 ) );
		}
		$response = rest_ensure_response( $this->checkout_context_payload() );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/** Read only the current browser's coarse checkout location and currency. */
	public function checkout_context_ajax() {
		if ( isset( $_SERVER['REQUEST_METHOD'] ) && ! in_array( $_SERVER['REQUEST_METHOD'], array( 'GET', 'HEAD' ), true ) ) {
			wp_send_json_error( array( 'code' => 'method_not_allowed' ), 405 );
			return;
		}
		nocache_headers();
		header( 'Cache-Control: no-store, private' );
		wp_send_json( $this->checkout_context_payload() );
	}

	/** Load the real WooCommerce session; never seed it from requested profile values. */
	private function checkout_context_payload() {
		$payload = array(
			'available'        => false,
			'session_available'=> false,
			'language'         => function_exists( 'determine_locale' ) ? determine_locale() : get_locale(),
			'currency'         => '',
			'billing_country'  => '',
			'billing_state'    => '',
			'shipping_country' => '',
			'shipping_state'   => '',
		);

		if ( SiteAssure_Utils::is_woocommerce_active() ) {
			try {
				if ( ( ! WC()->session || ! WC()->customer ) && function_exists( 'wc_load_cart' ) ) {
					wc_load_cart();
				}
			} catch ( Throwable $error ) {
				$payload['context_error'] = 'customer_session_unavailable';
				return $payload;
			}
			$customer = WC()->customer;
			$payload  = array(
				'available'        => true,
				'session_available'=> (bool) ( WC()->session && $customer ),
				'language'         => function_exists( 'determine_locale' ) ? determine_locale() : get_locale(),
				'currency'         => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
				'billing_country'  => $customer ? $customer->get_billing_country() : '',
				'billing_state'    => $customer ? $customer->get_billing_state() : '',
				'shipping_country' => $customer ? $customer->get_shipping_country() : '',
				'shipping_state'   => $customer ? $customer->get_shipping_state() : '',
			);
		}
		return $payload;
	}

	/**
	 * Accept a signed direct request from SiteAssure Cloud.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function cloud_wake( WP_REST_Request $request ) {
		return $this->cloud->handle_cloud_wake( $request );
	}

	/**
	 * Return the local assurance status.
	 *
	 * @return WP_REST_Response
	 */
	public function status() {
		$latest = $this->logger->get_latest_scan();

		return rest_ensure_response(
			array(
				'plugin_version' => SITEASSURE_VERSION,
				'site_url'       => home_url( '/' ),
				'wordpress'      => get_bloginfo( 'version' ),
				'php'            => PHP_VERSION,
				'latest_scan'    => $latest,
			)
		);
	}
}
