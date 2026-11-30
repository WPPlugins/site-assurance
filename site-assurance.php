<?php
/**
 * Plugin Name: SiteAssure – Website, Form & Checkout Monitoring
 * Plugin URI:  https://www.wpsiteassure.com/
 * Description: Monitor critical pages, forms, protected functionality, plugin failures, WordPress mail, and WooCommerce payment gateways.
 * Version:     0.22.14
 * Author:      WP Assist
 * Author URI:  https://www.wpassist.ca/
 * Text Domain: site-assurance
 * Requires at least: 6.4
 * Requires PHP: 7.4
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SITEASSURE_VERSION', '0.22.14' );
define( 'SITEASSURE_FILE', __FILE__ );
define( 'SITEASSURE_DIR', plugin_dir_path( __FILE__ ) );
define( 'SITEASSURE_URL', plugin_dir_url( __FILE__ ) );
define( 'SITEASSURE_BASENAME', plugin_basename( __FILE__ ) );

require_once SITEASSURE_DIR . 'includes/class-siteassure-utils.php';
require_once SITEASSURE_DIR . 'includes/class-siteassure-activator.php';
require_once SITEASSURE_DIR . 'includes/class-siteassure-daily-metrics.php';
require_once SITEASSURE_DIR . 'includes/class-siteassure-logger.php';
require_once SITEASSURE_DIR . 'includes/class-siteassure-fatal-assurance.php';
require_once SITEASSURE_DIR . 'includes/class-siteassure-fatal-impact.php';
require_once SITEASSURE_DIR . 'includes/class-siteassure-mail-assurance.php';
require_once SITEASSURE_DIR . 'includes/class-siteassure-capabilities.php';
require_once SITEASSURE_DIR . 'includes/class-siteassure-challenge-protection.php';
require_once SITEASSURE_DIR . 'includes/class-siteassure-gravity-forms-safety.php';
require_once SITEASSURE_DIR . 'includes/class-siteassure-wpforms-test-uploads.php';
require_once SITEASSURE_DIR . 'includes/form-adapters/interface-siteassure-form-adapter.php';
require_once SITEASSURE_DIR . 'includes/form-adapters/abstract-siteassure-form-adapter.php';
require_once SITEASSURE_DIR . 'includes/form-adapters/class-siteassure-form-adapter-cf7.php';
require_once SITEASSURE_DIR . 'includes/form-adapters/class-siteassure-form-adapter-wpforms.php';
require_once SITEASSURE_DIR . 'includes/form-adapters/class-siteassure-form-adapter-gravity-forms.php';
require_once SITEASSURE_DIR . 'includes/form-adapters/class-siteassure-form-adapter-formidable.php';
require_once SITEASSURE_DIR . 'includes/form-adapters/class-siteassure-form-adapter-elementor.php';
require_once SITEASSURE_DIR . 'includes/form-adapters/class-siteassure-form-adapter-divi.php';
require_once SITEASSURE_DIR . 'includes/form-adapters/class-siteassure-form-adapter-ninja-forms.php';
require_once SITEASSURE_DIR . 'includes/class-siteassure-scanner.php';
require_once SITEASSURE_DIR . 'includes/class-siteassure-form-auditor.php';
require_once SITEASSURE_DIR . 'includes/class-siteassure-cloud.php';
require_once SITEASSURE_DIR . 'includes/class-siteassure-notifier.php';
require_once SITEASSURE_DIR . 'includes/class-siteassure-form-discovery.php';
require_once SITEASSURE_DIR . 'includes/class-siteassure-support-diagnostics.php';
require_once SITEASSURE_DIR . 'includes/class-siteassure-events.php';
require_once SITEASSURE_DIR . 'includes/class-siteassure-rest.php';
require_once SITEASSURE_DIR . 'admin/class-siteassure-admin.php';
require_once SITEASSURE_DIR . 'includes/class-siteassure-plugin.php';

register_activation_hook( __FILE__, array( 'SiteAssure_Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'SiteAssure_Activator', 'deactivate' ) );

/**
 * Bootstrap the plugin.
 *
 * @return SiteAssure_Plugin
 */
function siteassure() {
	return SiteAssure_Plugin::instance();
}

siteassure();
