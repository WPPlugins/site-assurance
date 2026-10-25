<?php
/**
 * Contract for form-provider assurance adapters.
 *
 * @package SiteAssure
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface SiteAssure_Form_Adapter_Interface {

	/**
	 * Provider identifier used in settings, runtime state, and fingerprints.
	 *
	 * @return string
	 */
	public function get_id();

	/**
	 * Human-readable provider name.
	 *
	 * @return string
	 */
	public function get_name();

	/**
	 * Primary plugin basename used by inventory and diagnostics.
	 *
	 * @return string
	 */
	public function get_plugin_file();

	/**
	 * Whether the provider is currently available.
	 *
	 * @return bool
	 */
	public function is_available();

	/**
	 * Register passive monitoring and change hooks.
	 *
	 * @return void
	 */
	public function register();

	/**
	 * Return adapter capability flags.
	 *
	 * @return array
	 */
	public function get_capabilities();

	/**
	 * Return normalized forms for this provider.
	 *
	 * @return array
	 */
	public function get_forms();

	/**
	 * Run safe local assurance for tracked forms.
	 *
	 * @param string $source Scan source.
	 * @param bool   $force Whether to bypass the recent-check throttle.
	 * @return void
	 */
	public function run_assurance( $source = 'scan', $force = false );
}
