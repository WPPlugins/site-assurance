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
	 * @return WP_REST_Response
	 */
	public function checkout_context() {
		$payload = array(
			'available'        => false,
			'language'         => function_exists( 'determine_locale' ) ? determine_locale() : get_locale(),
			'currency'         => '',
			'billing_country'  => '',
			'shipping_country' => '',
		);

		if ( SiteAssure_Utils::is_woocommerce_active() ) {
			$customer = WC()->customer;
			$payload  = array(
				'available'        => true,
				'language'         => function_exists( 'determine_locale' ) ? determine_locale() : get_locale(),
				'currency'         => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
				'billing_country'  => $customer ? $customer->get_billing_country() : '',
				'shipping_country' => $customer ? $customer->get_shipping_country() : '',
			);
		}

		$response = rest_ensure_response( $payload );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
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
