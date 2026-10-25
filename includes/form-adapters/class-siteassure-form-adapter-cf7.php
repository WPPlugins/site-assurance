<?php
/**
 * Contact Form 7 assurance adapter.
 *
 * The provider-specific implementation remains in the existing auditor during
 * the migration so upgrades retain identical CF7 behaviour. The adapter is the
 * stable boundary used by the scanner, UI, and future providers.
 *
 * @package SiteAssure
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SiteAssure_Form_Adapter_CF7 extends SiteAssure_Form_Adapter_Abstract {

	/** @return string */
	public function get_id() {
		return 'cf7';
	}

	/** @return string */
	public function get_name() {
		return 'Contact Form 7';
	}

	/** @return string */
	public function get_plugin_file() {
		return 'contact-form-7/wp-contact-form-7.php';
	}

	/** @return bool */
	public function is_available() {
		return $this->manager->supports_cf7();
	}

	/** @return array */
	public function get_capabilities() {
		return array(
			'inventory'            => true,
			'configuration_audit'  => true,
			'validation_check'     => true,
			'notification_handoff' => true,
			'frontend_presence'    => true,
			'passive_outcomes'     => true,
			'change_monitoring'    => true,
		);
	}

	/** @return array */
	public function get_forms() {
		return $this->manager->get_cf7_forms();
	}

	/**
	 * @param string $source Scan source.
	 * @param bool   $force Force a fresh check.
	 * @return void
	 */
	public function run_assurance( $source = 'scan', $force = false ) {
		$this->manager->run_cf7_assurance( $source, $force );
	}

	public function run_presence_check( $form ) {
		return $this->manager->run_cf7_presence_check( $form );
	}
}
