<?php
/**
 * Business-critical plugin and capability assurance.
 *
 * @package SiteAssure
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SiteAssure_Capabilities {

	/**
	 * Logger.
	 *
	 * @var SiteAssure_Logger
	 */
	private $logger;

	/**
	 * Notifier.
	 *
	 * @var SiteAssure_Notifier
	 */
	private $notifier;

	/**
	 * Active WooCommerce gateway plugin basenames, resolved lazily.
	 *
	 * @var array|null
	 */
	private $enabled_gateway_plugins = null;


	/** Active SMTP or transactional-mail plugin basenames, resolved lazily. */
	private $mail_transport_plugins = null;

	/** Inferred inactive state must persist this long before it becomes an alert. */
	const INACTIVE_CONFIRMATION_SECONDS = 300;

	/** Option containing short-lived inactive-plugin observations. */
	const INACTIVE_CONFIRMATION_OPTION = 'siteassure_plugin_inactive_observations';

	/** Option containing administrator-confirmed intentional deactivations. */
	const INTENTIONAL_DEACTIVATIONS_OPTION = 'siteassure_intentional_plugin_deactivations';

	/**
	 * Constructor.
	 *
	 * @param SiteAssure_Logger   $logger Logger.
	 * @param SiteAssure_Notifier $notifier Notifier.
	 */
	public function __construct( SiteAssure_Logger $logger, SiteAssure_Notifier $notifier ) {
		$this->logger   = $logger;
		$this->notifier = $notifier;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'upgrader_package_options', array( $this, 'capture_update_snapshot' ), 5 );
		add_action( 'upgrader_process_complete', array( $this, 'mark_update_complete' ), 35, 2 );
		add_action( 'siteassure_post_update_assurance', array( $this, 'run_post_update_assurance' ) );
		add_action( 'wp_loaded', array( $this, 'maybe_run_overdue_post_update_assurance' ), 80 );
		add_action( 'wp_loaded', array( $this, 'monitor_recovery_mode_pauses' ), 85 );
		add_action( 'wp_loaded', array( $this, 'monitor_protected_state' ), 90 );
		add_action( 'activated_plugin', array( $this, 'plugin_state_changed' ), 40, 2 );
		add_action( 'deactivated_plugin', array( $this, 'plugin_state_changed' ), 40, 2 );
	}

	/**
	 * Seed sensible protected components on an existing site.
	 *
	 * The first baseline includes known lead/revenue systems that are already in
	 * use. Administrators can change the selection later.
	 *
	 * @return void
	 */
	public function maybe_seed_defaults() {
		$settings = SiteAssure_Utils::get_settings();
		$changed  = false;

		if ( empty( $settings['protected_plugins_initialized'] ) ) {
			$settings['protected_plugins']             = $this->recommended_protected_plugins( $settings );
			$settings['protected_plugins_initialized'] = 1;
			$changed                                   = true;
		}

		$selected  = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', (array) $settings['protected_plugins'] ) ) ) );
		$automatic = $this->get_automatically_protected_plugins();
		$merged    = array_values( array_unique( array_merge( $selected, $automatic ) ) );
		if ( $merged !== $selected ) {
			$selected = $merged;
			$changed  = true;
		}

		// Migrate plugins protected only through the older manual capability UI.
		if ( empty( $settings['protection_ui_version'] ) || absint( $settings['protection_ui_version'] ) < 2 ) {
			foreach ( (array) $settings['protected_capabilities'] as $capability ) {
				foreach ( (array) ( isset( $capability['required_plugins'] ) ? $capability['required_plugins'] : array() ) as $plugin => $name ) {
					$selected[] = is_int( $plugin ) ? sanitize_text_field( $name ) : sanitize_text_field( $plugin );
				}
			}
			$settings['protection_ui_version'] = 2;
			$changed                           = true;
		}

		$expanded = $this->expand_protected_selection( $selected );
		if ( $expanded !== array_values( array_unique( $selected ) ) ) {
			$changed = true;
		}
		$settings['protected_plugins'] = $expanded;

		$capabilities = $this->build_capabilities_from_selection(
			$expanded,
			isset( $settings['protected_capabilities'] ) ? (array) $settings['protected_capabilities'] : array()
		);
		if ( $capabilities !== (array) $settings['protected_capabilities'] ) {
			$settings['protected_capabilities'] = $capabilities;
			$changed                            = true;
		}

		if ( empty( $settings['capability_tracking_initialized'] ) ) {
			$settings['capability_tracking_initialized'] = 1;
			$changed                                     = true;
		}

		if ( $changed ) {
			update_option( 'siteassure_settings', $settings, false );
		}
	}

	/**
	 * Return installed plugin inventory with assurance metadata.
	 *
	 * @return array
	 */
	public function get_plugin_inventory() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugins  = get_plugins();
		$settings = SiteAssure_Utils::get_settings();
		$selected = array_values( array_filter( array_map( 'sanitize_text_field', (array) $settings['protected_plugins'] ) ) );
		$rows     = array();

		foreach ( $plugins as $file => $data ) {
			if ( SITEASSURE_BASENAME === $file ) {
				continue;
			}

			$family         = $this->classify_plugin_family( $file, $data );
			$is_selected    = in_array( $file, $selected, true );
			$provider       = SiteAssure_Utils::form_provider_for_plugin( $file );
			$tracked_count  = $provider ? ( SiteAssure_Utils::monitored_form_provider_counts( $settings )[ $provider ] ?? 0 ) : 0;
			$auto_protected = $this->is_automatic_protection_type( $file, $data ) && ( $this->is_plugin_active( $file ) || $is_selected || $tracked_count );
			$rows[] = array(
				'file'            => $file,
				'name'            => ! empty( $data['Name'] ) ? sanitize_text_field( $data['Name'] ) : $this->plugin_name( $file ),
				'version'         => ! empty( $data['Version'] ) ? sanitize_text_field( $data['Version'] ) : '',
				'active'          => $this->is_plugin_active( $file ),
				'protected'       => $is_selected || $auto_protected,
				'auto_protected'  => $auto_protected,
				'required'        => $tracked_count > 0,
				'monitored_form_count' => $tracked_count,
				'recommended'     => $this->is_recommended_plugin( $file, $settings ),
				'family_id'       => $family ? $family['id'] : '',
				'family_name'     => $family ? $family['name'] : '',
				'family_category' => $family ? $family['category'] : 'other',
			);
		}

		usort(
			$rows,
			static function( $a, $b ) {
				if ( $a['protected'] !== $b['protected'] ) {
					return $a['protected'] ? -1 : 1;
				}
				if ( $a['active'] !== $b['active'] ) {
					return $a['active'] ? -1 : 1;
				}
				return strcasecmp( $a['name'], $b['name'] );
			}
		);

		return $rows;
	}


	/**
	 * Return supported active plugins that SiteAssure protects automatically.
	 *
	 * When inventory is supplied, plugins already retained in the protection
	 * baseline remain automatic even if they are currently inactive. This keeps
	 * an unexpected deactivation visible instead of silently removing protection.
	 *
	 * @param array|null $inventory Optional plugin inventory.
	 * @return array
	 */
	public function get_automatically_protected_plugins( $inventory = null ) {
		if ( null !== $inventory ) {
			$files = array();
			foreach ( (array) $inventory as $plugin ) {
				if ( ! empty( $plugin['auto_protected'] ) && ! empty( $plugin['file'] ) ) {
					$files[] = sanitize_text_field( $plugin['file'] );
				}
			}
			return array_values( array_unique( $files ) );
		}

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$files = array();
		foreach ( get_plugins() as $file => $data ) {
			$provider = SiteAssure_Utils::form_provider_for_plugin( $file );
			$required = $provider && ! empty( SiteAssure_Utils::monitored_form_provider_counts()[ $provider ] );
			if ( SITEASSURE_BASENAME === $file || ( ! $required && ! $this->is_plugin_active( $file ) ) ) {
				continue;
			}
			if ( $this->is_automatic_protection_type( $file, $data ) ) {
				$files[] = $file;
			}
		}

		sort( $files );
		return array_values( array_unique( $files ) );
	}


	/**
	 * Expand a selection to include installed companion plugins in a recognized
	 * family and dependencies declared through the Requires Plugins header.
	 *
	 * @param array $selected Selected plugin basenames.
	 * @return array
	 */
	public function expand_protected_selection( $selected ) {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugins             = get_plugins();
		$selected            = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', (array) $selected ) ) ) );
		$unavailable_selected = array_values( array_diff( $selected, array_keys( $plugins ) ) );
		$selected            = array_values( array_intersect( $selected, array_keys( $plugins ) ) );
		$families = array();
		$slug_map = array();

		foreach ( $plugins as $file => $data ) {
			$family = $this->classify_plugin_family( $file, $data );
			if ( $family ) {
				$families[ $family['id'] ][] = $file;
			}
			$directory = dirname( $file );
			if ( '.' !== $directory ) {
				$slug_map[ sanitize_key( $directory ) ] = $file;
			}
			if ( ! empty( $data['TextDomain'] ) ) {
				$slug_map[ sanitize_key( $data['TextDomain'] ) ] = $file;
			}
		}

		$changed = true;
		while ( $changed ) {
			$changed = false;
			foreach ( $families as $members ) {
				if ( array_intersect( $members, $selected ) ) {
					$eligible_members = array_values(
						array_filter(
							$members,
							function ( $member ) use ( $selected ) {
								return in_array( $member, $selected, true ) || $this->is_plugin_active( $member );
							}
						)
					);
					$expanded = array_values( array_unique( array_merge( $selected, $eligible_members ) ) );
					if ( $expanded !== $selected ) {
						$selected = $expanded;
						$changed  = true;
					}
				}
			}
			foreach ( $selected as $file ) {
				if ( empty( $plugins[ $file ]['RequiresPlugins'] ) ) {
					continue;
				}
				$requires = is_array( $plugins[ $file ]['RequiresPlugins'] ) ? $plugins[ $file ]['RequiresPlugins'] : preg_split( '/\s*,\s*/', (string) $plugins[ $file ]['RequiresPlugins'] );
				foreach ( array_filter( array_map( 'sanitize_key', (array) $requires ) ) as $slug ) {
					if ( isset( $slug_map[ $slug ] ) && $this->is_plugin_active( $slug_map[ $slug ] ) && ! in_array( $slug_map[ $slug ], $selected, true ) ) {
						$selected[] = $slug_map[ $slug ];
						$changed    = true;
					}
				}
			}
		}

		$selected = array_values( array_unique( array_merge( $selected, $unavailable_selected ) ) );
		sort( $selected );
		return $selected;
	}

	/**
	 * Build internal business capabilities from the protected plugin selection.
	 *
	 * @param array $selected Protected plugins.
	 * @param array $saved Existing capabilities.
	 * @return array
	 */
	public function build_capabilities_from_selection( $selected, $saved = array() ) {
		return $this->detect_known_capabilities( $selected, $saved );
	}

	/**
	 * Group plugin inventory for the simplified Monitoring interface.
	 *
	 * @param array|null $inventory Optional inventory.
	 * @return array
	 */
	public function get_grouped_plugin_inventory( $inventory = null ) {
		$inventory     = null === $inventory ? $this->get_plugin_inventory() : (array) $inventory;
		$groups        = array();
		$family_counts = array();

		foreach ( $inventory as $plugin ) {
			if ( ! empty( $plugin['family_id'] ) ) {
				$family_id = sanitize_key( $plugin['family_id'] );
				$family_counts[ $family_id ] = isset( $family_counts[ $family_id ] ) ? $family_counts[ $family_id ] + 1 : 1;
			}
		}

		foreach ( $inventory as $plugin ) {
			$family_id = ! empty( $plugin['family_id'] ) ? sanitize_key( $plugin['family_id'] ) : '';
			$id        = $family_id && ! empty( $family_counts[ $family_id ] ) && $family_counts[ $family_id ] > 1 ? $family_id : 'other';
			if ( ! isset( $groups[ $id ] ) ) {
				$definition = 'other' === $id ? null : $this->get_family_definition( $id );
				$groups[ $id ] = array(
					'id'        => $id,
					'name'      => $definition ? $definition['name'] : __( 'Other plugins', 'site-assurance' ),
					'category'  => $definition ? $definition['category'] : 'other',
					'automatic' => (bool) $definition,
					'plugins'   => array(),
				);
			}
			$groups[ $id ]['plugins'][] = $plugin;
		}

		$category_order = array(
			'forms'        => 10,
			'page_builder' => 20,
			'antispam'     => 30,
			'email'        => 40,
			'booking'      => 50,
			'events'       => 60,
			'tickets'      => 70,
			'membership'   => 80,
			'donations'    => 90,
			'learning'     => 100,
			'other'        => 1000,
		);
		$family_order = array( 'formidable', 'elementor', 'divi', 'beaver-builder', 'brizy', 'bookly', 'events-calendar', 'event-tickets', 'other' );
		uksort( $groups, static function( $a, $b ) use ( $groups, $category_order, $family_order ) {
			$a_category = isset( $groups[ $a ]['category'] ) ? $groups[ $a ]['category'] : 'other';
			$b_category = isset( $groups[ $b ]['category'] ) ? $groups[ $b ]['category'] : 'other';
			$ai         = isset( $category_order[ $a_category ] ) ? $category_order[ $a_category ] : 900;
			$bi         = isset( $category_order[ $b_category ] ) ? $category_order[ $b_category ] : 900;

			if ( $ai !== $bi ) {
				return $ai - $bi;
			}

			$a_family = array_search( $a, $family_order, true );
			$b_family = array_search( $b, $family_order, true );
			$a_family = false === $a_family ? 999 : $a_family;
			$b_family = false === $b_family ? 999 : $b_family;
			return $a_family === $b_family ? strcmp( $a, $b ) : $a_family - $b_family;
		} );

		return $groups;
	}

	/**
	 * Classify an installed plugin into a known companion family.
	 *
	 * @param string $file Plugin basename.
	 * @param array  $data Plugin headers.
	 * @return array|null
	 */
	public function classify_plugin_family( $file, $data = array() ) {
		$directory = strtolower( dirname( $file ) );
		$name      = strtolower( isset( $data['Name'] ) ? (string) $data['Name'] : $this->plugin_name( $file ) );
		$haystack  = $directory . ' ' . strtolower( $file ) . ' ' . $name;

		if ( 0 === strpos( $directory, 'bookly-' ) || 'bookly-responsive-appointment-booking-tool' === $directory ) {
			return $this->get_family_definition( 'bookly' );
		}
		if ( false !== strpos( $haystack, 'event tickets' ) || preg_match( '/(^|[-_])event-tickets($|[-_])/', $directory ) || false !== strpos( $directory, 'community-tickets' ) ) {
			return $this->get_family_definition( 'event-tickets' );
		}
		if ( false !== strpos( $name, 'events calendar' ) || false !== strpos( $name, 'the events calendar' ) || preg_match( '/(^|[-_])(the-)?events-calendar($|[-_])/', $directory ) || false !== strpos( $directory, 'events-virtual' ) ) {
			return $this->get_family_definition( 'events-calendar' );
		}
		if ( false !== strpos( $haystack, 'elementor' ) ) {
			return $this->get_family_definition( 'elementor' );
		}
		if ( preg_match( '/(^|[-_\s])divi($|[-_\s])/', $haystack ) ) {
			return $this->get_family_definition( 'divi' );
		}
		if ( false !== strpos( $haystack, 'beaver builder' ) || false !== strpos( $directory, 'bb-plugin' ) || false !== strpos( $haystack, 'beaver themer' ) ) {
			return $this->get_family_definition( 'beaver-builder' );
		}
		if ( false !== strpos( $haystack, 'brizy' ) ) {
			return $this->get_family_definition( 'brizy' );
		}
		if ( false !== strpos( $haystack, 'formidable' ) ) {
			return $this->get_family_definition( 'formidable' );
		}
		return null;
	}

	/**
	 * Return a family catalogue definition.
	 *
	 * @param string $id Family ID.
	 * @return array|null
	 */
	private function get_family_definition( $id ) {
		$catalog = array(
			'bookly' => array( 'id' => 'bookly', 'name' => __( 'Bookly online booking', 'site-assurance' ), 'category' => 'booking' ),
			'events-calendar' => array( 'id' => 'events-calendar', 'name' => __( 'Events calendar', 'site-assurance' ), 'category' => 'events' ),
			'event-tickets' => array( 'id' => 'event-tickets', 'name' => __( 'Event ticketing', 'site-assurance' ), 'category' => 'tickets' ),
			'elementor' => array( 'id' => 'elementor', 'name' => __( 'Elementor page builder', 'site-assurance' ), 'category' => 'page_builder' ),
			'divi' => array( 'id' => 'divi', 'name' => __( 'Divi page builder', 'site-assurance' ), 'category' => 'page_builder' ),
			'beaver-builder' => array( 'id' => 'beaver-builder', 'name' => __( 'Beaver Builder', 'site-assurance' ), 'category' => 'page_builder' ),
			'brizy' => array( 'id' => 'brizy', 'name' => __( 'Brizy page builder', 'site-assurance' ), 'category' => 'page_builder' ),
			'formidable' => array( 'id' => 'formidable', 'name' => __( 'Formidable Forms', 'site-assurance' ), 'category' => 'forms' ),
		);
		return isset( $catalog[ $id ] ) ? $catalog[ $id ] : null;
	}

	/**
	 * Detect known plugin-family capabilities.
	 *
	 * @return array
	 */
	public function detect_known_capabilities( $selected = null, $saved = null ) {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		if ( null === $selected ) {
			$settings = SiteAssure_Utils::get_settings();
			$selected = (array) $settings['protected_plugins'];
			$saved    = (array) $settings['protected_capabilities'];
		}

		$selected = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', (array) $selected ) ) ) );
		$saved    = is_array( $saved ) ? $saved : array();
		$members  = array();

		foreach ( get_plugins() as $file => $data ) {
			$family = $this->classify_plugin_family( $file, $data );
			if ( ! $family ) {
				continue;
			}
			$members[ $family['id'] ][ $file ] = ! empty( $data['Name'] ) ? sanitize_text_field( $data['Name'] ) : $this->plugin_name( $file );
		}

		$capabilities = array();
		foreach ( $members as $id => $plugins ) {
			$required = array_intersect_key( $plugins, array_fill_keys( $selected, true ) );
			if ( ! $required ) {
				continue;
			}
			$definition = $this->get_family_definition( $id );
			if ( ! $definition ) {
				continue;
			}
			$page_url = ! empty( $saved[ $id ]['page_url'] ) ? SiteAssure_Utils::sanitize_monitor_url( $saved[ $id ]['page_url'] ) : '';
			$capabilities[ $id ] = $this->sanitize_capability(
				array(
					'id'               => $id,
					'name'             => $definition['name'],
					'category'         => $definition['category'],
					'source'           => 'automatic',
					'enabled'          => 1,
					'required_plugins' => $required,
					'optional_plugins' => array(),
					'page_url'         => $page_url,
				),
				$id
			);
		}

		// Retain saved required components that remain explicitly selected even
		// after their files disappear. This keeps an unexpected deletion visible
		// until an administrator deliberately stops monitoring that component.
		foreach ( $saved as $id => $saved_capability ) {
			$saved_required = isset( $saved_capability['required_plugins'] ) && is_array( $saved_capability['required_plugins'] )
				? $saved_capability['required_plugins']
				: array();
			$retained_required = array_intersect_key( $saved_required, array_fill_keys( $selected, true ) );
			if ( ! $retained_required ) {
				continue;
			}
			if ( isset( $capabilities[ $id ] ) ) {
				$capabilities[ $id ]['required_plugins'] = array_merge( $capabilities[ $id ]['required_plugins'], $retained_required );
				$capabilities[ $id ] = $this->sanitize_capability( $capabilities[ $id ], $id );
				continue;
			}
			$saved_capability['required_plugins'] = $retained_required;
			$saved_capability['enabled']          = 1;
			$capabilities[ $id ] = $this->sanitize_capability( $saved_capability, $id );
		}

		return $capabilities;
	}

	/**
	 * Return protected capabilities merged with known installed definitions.
	 *
	 * Known definitions keep their saved required plugin baselines so a removed
	 * or inactive premium component remains detectable.
	 *
	 * @param array|null $settings Optional settings.
	 * @return array
	 */
	public function get_capabilities( $settings = null ) {
		return array_filter(
			$this->get_configured_capabilities( $settings ),
			static function( $capability ) {
				return ! empty( $capability['enabled'] ) && ! empty( $capability['required_plugins'] );
			}
		);
	}

	/**
	 * Return all configured capabilities, including disabled entries for settings UI.
	 *
	 * @param array|null $settings Optional settings.
	 * @return array
	 */
	public function get_configured_capabilities( $settings = null ) {
		if ( null === $settings ) {
			$settings = SiteAssure_Utils::get_settings();
		}

		$saved = isset( $settings['protected_capabilities'] ) && is_array( $settings['protected_capabilities'] )
			? $settings['protected_capabilities']
			: array();

		foreach ( $saved as $id => &$capability ) {
			$capability = $this->sanitize_capability( $capability, $id );
		}
		unset( $capability );

		return $saved;
	}

	/**
	 * Evaluate protected plugins and capabilities.
	 *
	 * @param array|null $settings Optional settings.
	 * @return array
	 */
	public function evaluate( $settings = null ) {
		if ( null === $settings ) {
			$settings = SiteAssure_Utils::get_settings();
		}

		$results          = array();
		$protected        = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', (array) $settings['protected_plugins'] ) ) ) );
		$capabilities     = $this->get_capabilities( $settings );
		$capability_files = $this->get_required_plugin_files( $settings );
		$paused           = $this->get_paused_plugins();
		$intentional      = $this->get_intentional_plugin_deactivations();

		foreach ( $protected as $plugin ) {
			if ( SITEASSURE_BASENAME === $plugin ) {
				continue;
			}

			$status  = $this->plugin_status( $plugin, $paused );
			$result = array(
				'id'       => 'plugin:' . $plugin,
				'type'     => 'plugin',
				'status'   => $status['status'],
				'title'    => $this->plugin_name( $plugin ),
				'message'  => $status['message'],
				'plugin'   => $plugin,
				'critical' => true,
				'recovery_confirmed' => 'active' === $status['reason'],
			);
			if ( 'inactive' === $status['reason'] && isset( $intentional[ $plugin ] ) ) {
				$result['notification_suppressed'] = true;
				$result['suppression_reason']       = 'intentional_admin_deactivation';
			}
			$results[ 'plugin:' . $plugin ] = $result;
		}

		foreach ( $capabilities as $id => $capability ) {
			$failures = array();
			$recovery_confirmed = true;
			$paused_components = array();
			$intentional_components = array();
			foreach ( $capability['required_plugins'] as $plugin => $name ) {
				$status = $this->plugin_status( $plugin, $paused );
				if ( 'active' !== $status['reason'] ) {
					$recovery_confirmed = false;
				}
				if ( 'pass' !== $status['status'] ) {
					$failures[] = $name;
					if ( 'paused' === $status['reason'] ) {
						$paused_components[] = $name;
					}
					if ( 'inactive' === $status['reason'] && isset( $intentional[ $plugin ] ) ) {
						$intentional_components[] = $name;
					}
				}
			}

			if ( $failures ) {
				$message = $paused_components
					? sprintf(
						/* translators: %s: plugin names. */
						__( 'Required components paused after a fatal error: %s', 'site-assurance' ),
						implode( ', ', $paused_components )
					)
					: sprintf(
						/* translators: %s: plugin names. */
						__( 'Required components are inactive or unavailable: %s', 'site-assurance' ),
						implode( ', ', $failures )
					);
				$status = 'critical';
			} else {
				$message = __( 'All required components are installed and active.', 'site-assurance' );
				$status  = 'pass';
			}

			$result = array(
				'id'         => 'capability:' . $id,
				'type'       => 'capability',
				'status'     => $status,
				'title'      => $capability['name'],
				'message'    => $message,
				'capability' => $capability,
				'critical'   => true,
				'recovery_confirmed' => $recovery_confirmed,
			);
			if ( $failures && count( $intentional_components ) === count( $failures ) ) {
				$result['notification_suppressed'] = true;
				$result['suppression_reason']       = 'intentional_admin_deactivation';
			}
			$results[ 'capability:' . $id ] = $result;
		}

		// Do not duplicate a protected-plugin result when it is already represented
		// by a protected capability. The capability gives the administrator more
		// useful business context.
		foreach ( array_keys( $capability_files ) as $plugin ) {
			unset( $results[ 'plugin:' . $plugin ] );
		}

		return $results;
	}

	/**
	 * Close persisted protected-component incidents after confirmed recovery.
	 *
	 * The runtime or last scan may already be healthy, so neither is sufficient
	 * evidence that the incident table has also been reconciled. A provisional
	 * pass during the inactive-state confirmation window is not a recovery.
	 *
	 * @param array|null $results Current protected results; null evaluates them.
	 * @param bool       $suppress_notifications Suppress administrative repairs.
	 * @param bool       $retired_only Only close incidents removed from protection.
	 * @return array Resolved checks, retaining the incident's notification policy.
	 */
	public function reconcile_healthy_incidents( $results = null, $suppress_notifications = false, $retired_only = false ) {
		$settings = SiteAssure_Utils::get_settings();
		$results  = null === $results ? $this->evaluate( $settings ) : $results;
		$healthy  = array();
		$resolved = array();
		$paused   = $this->get_paused_plugins();
		$current  = array();
		$protected = array_fill_keys( (array) $settings['protected_plugins'], true );

		foreach ( (array) $results as $id => $result ) {
			$check_id = 'protected_' . sanitize_key( str_replace( ':', '_', $id ) );
			$current[ $check_id ] = $result;
			if ( 'pass' === $result['status'] && ! empty( $result['recovery_confirmed'] ) ) {
				$healthy[ $check_id ] = $result;
			}
			// A component may have an older standalone incident from before it was
			// grouped into a capability. Confirm that component independently.
			if ( 'capability' !== $result['type'] || empty( $result['capability']['required_plugins'] ) ) {
				continue;
			}
			foreach ( $result['capability']['required_plugins'] as $plugin => $name ) {
				$protected[ $plugin ] = true;
				$state = $this->plugin_status( $plugin, $paused );
				if ( 'active' !== $state['reason'] ) {
					continue;
				}
				$healthy[ 'protected_' . sanitize_key( 'plugin_' . $plugin ) ] = array(
					'id' => 'plugin:' . $plugin, 'type' => 'plugin', 'plugin' => $plugin,
					'status' => 'pass', 'title' => $name, 'message' => $state['message'],
					'recovery_confirmed' => true,
				);
			}
		}
		foreach ( $this->logger->get_active_incidents( 500 ) as $incident ) {
			$context = isset( $incident['context'] ) && is_array( $incident['context'] ) ? $incident['context'] : array();
			$id      = isset( $context['check_id'] ) ? sanitize_key( $context['check_id'] ) : '';
			if ( 'capabilities' !== $incident['area'] || 0 !== strpos( $id, 'protected_' ) ) {
				continue;
			}
			$old     = isset( $context['details'] ) && is_array( $context['details'] ) ? $context['details'] : array();
			$prior   = isset( $old['result'] ) && is_array( $old['result'] ) ? $old['result'] : array();
			$original = ! empty( $prior['plugin'] ) ? array( $prior['plugin'] => true )
				: (array) ( $prior['capability']['required_plugins'] ?? array() );
			$retired = ! empty( $settings['protected_plugins_initialized'] ) && array_diff_key( $original, $protected )
				&& ( isset( $current[ $id ] ) ? isset( $healthy[ $id ] ) : ! array_intersect_key( $original, $protected ) );
			if ( ! $retired && ( $retired_only || ! isset( $healthy[ $id ] ) ) ) {
				continue;
			}
			$result  = $healthy[ $id ] ?? $prior;
			$message = $retired
				? __( 'Monitoring for the affected protected component was stopped by an administrator.', 'site-assurance' )
				: $result['message'];
			$details = array( 'result' => $result );
			if ( $retired ) {
				$details['monitor_removed'] = true;
				$details['notification_suppressed'] = true;
				$details['suppression_reason'] = 'monitor_removed_by_administrator';
			} elseif ( $suppress_notifications || ! empty( $old['notification_suppressed'] ) || ! empty( $prior['notification_suppressed'] ) ) {
				$details['notification_suppressed'] = true;
				$details['suppression_reason'] = $suppress_notifications ? 'administrative_incident_reconciliation' : 'intentional_admin_deactivation';
			}
			$incident_id = $this->logger->resolve_incident_by_id( $incident['id'], $message );
			if ( ! $incident_id ) {
				continue;
			}
			$check = array(
				'id' => $id, 'category' => 'capabilities', 'status' => 'pass',
				'title' => $incident['title'], 'message' => $message,
				'details' => $details, 'incident_id' => $incident_id,
			);
			$resolved[] = $check;
			$this->logger->log_event(
				$retired ? 'protected_component_monitoring_stopped' : 'protected_component_recovered', 'pass',
				$retired ? __( 'Protected component monitoring stopped', 'site-assurance' ) : sprintf(
					/* translators: %s: component name. */
					__( '%s recovered', 'site-assurance' ), $check['title']
				),
				$message, array( 'area' => 'capabilities', 'check' => $check, 'incident_id' => $incident_id )
			);
		}
		return $resolved;
	}

	/**
	 * Return all plugins required by protected capabilities.
	 *
	 * @param array|null $settings Optional settings.
	 * @return array Plugin basename => name.
	 */
	public function get_required_plugin_files( $settings = null ) {
		$files = array();
		foreach ( $this->get_capabilities( $settings ) as $capability ) {
			foreach ( $capability['required_plugins'] as $plugin => $name ) {
				$files[ $plugin ] = $name;
			}
		}
		return $files;
	}

	/**
	 * Determine whether a plugin is protected directly or through a capability.
	 *
	 * @param string     $plugin Plugin basename.
	 * @param array|null $settings Optional settings.
	 * @return bool
	 */
	public function is_protected_plugin( $plugin, $settings = null ) {
		if ( null === $settings ) {
			$settings = SiteAssure_Utils::get_settings();
		}

		if ( in_array( $plugin, (array) $settings['protected_plugins'], true ) ) {
			return true;
		}

		$required = $this->get_required_plugin_files( $settings );
		return isset( $required[ $plugin ] );
	}

	/**
	 * Capture the active-plugin and capability baseline before an update begins.
	 *
	 * @param array $options Upgrader package options.
	 * @return array
	 */
	public function capture_update_snapshot( $options ) {
		$extra  = isset( $options['hook_extra'] ) && is_array( $options['hook_extra'] ) ? $options['hook_extra'] : array();
		$type   = isset( $extra['type'] ) ? sanitize_key( $extra['type'] ) : '';
		$action = isset( $extra['action'] ) ? sanitize_key( $extra['action'] ) : '';

		if ( ! in_array( $type, array( 'plugin', 'theme', 'core' ), true ) || ! in_array( $action, array( 'install', 'update' ), true ) ) {
			return $options;
		}

		$snapshot = (array) get_option( 'siteassure_pending_update_snapshot', array() );
		if ( ! empty( $snapshot['next_check_at'] ) ) {
			$snapshot['active_plugins'] = array_values( array_unique( array_merge( (array) $snapshot['active_plugins'], $this->get_active_plugins() ) ) );
			$snapshot['created_at'] = time();
			unset( $snapshot['next_check_at'] );
			wp_clear_scheduled_hook( 'siteassure_post_update_assurance' );
		}
		if ( empty( $snapshot['created_at'] ) || absint( $snapshot['created_at'] ) < time() - 15 * MINUTE_IN_SECONDS ) {
			$snapshot = array(
				'created_at'     => time(),
				'completed_at'   => 0,
				'active_plugins' => $this->get_active_plugins(),
				'protected'      => $this->evaluate(),
				'scan_issues'    => $this->scan_issue_signatures( $this->logger->get_latest_scan() ),
				'permalink_structure' => (string) get_option( 'permalink_structure', '' ),
				'operations'     => array(),
			);
		}
		if ( ! array_key_exists( 'permalink_structure', $snapshot ) ) {
			$snapshot['permalink_structure'] = (string) get_option( 'permalink_structure', '' );
		}

		$snapshot['operations'][] = $this->sanitize_upgrade_options( $extra );
		$snapshot['completed_at'] = 0;
		// Recorded installs and ZIP replacements can change runtime code too.
		// Settling requires this actual operation, not a scan trigger or timing guess.
		if ( in_array( $action, array( 'update', 'install' ), true ) ) {
			$snapshot['fatal_update_confirmable'] = true;
		}
		if ( ! empty( $snapshot['fatal_update_confirmable'] ) && class_exists( 'SiteAssure_Fatal_Assurance' ) ) { $snapshot = SiteAssure_Fatal_Assurance::observe_update( $snapshot ); }
		update_option( 'siteassure_pending_update_snapshot', $snapshot, false );

		return $options;
	}

	/**
	 * Mark an update complete and schedule a focused post-update audit.
	 *
	 * @param WP_Upgrader $upgrader Upgrader.
	 * @param array       $options Upgrade options.
	 * @return void
	 */
	public function mark_update_complete( $upgrader, $options ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$type = isset( $options['type'] ) ? sanitize_key( $options['type'] ) : '';
		if ( ! in_array( $type, array( 'plugin', 'theme', 'core' ), true ) ) {
			return;
		}

		$snapshot = (array) get_option( 'siteassure_pending_update_snapshot', array() );
		if ( ! empty( $snapshot['next_check_at'] ) ) {
			$snapshot['active_plugins'] = array_values( array_unique( array_merge( (array) $snapshot['active_plugins'], $this->get_active_plugins() ) ) );
			unset( $snapshot['next_check_at'] );
			wp_clear_scheduled_hook( 'siteassure_post_update_assurance' );
		}
		if ( empty( $snapshot ) ) {
			$snapshot = array(
				'created_at'     => time(),
				'active_plugins' => $this->get_active_plugins(),
				'protected'      => $this->evaluate(),
				'scan_issues'    => $this->scan_issue_signatures( $this->logger->get_latest_scan() ),
				'permalink_structure' => (string) get_option( 'permalink_structure', '' ),
				'operations'     => array(),
			);
		}
		if ( ! array_key_exists( 'permalink_structure', $snapshot ) ) {
			$snapshot['permalink_structure'] = (string) get_option( 'permalink_structure', '' );
		}

		$snapshot['completed_at'] = time();
		$snapshot['operations'][] = $this->sanitize_upgrade_options( $options );
		if ( in_array( $options['action'] ?? '', array( 'update', 'install' ), true ) ) { $snapshot['fatal_update_confirmable'] = true; }
		if ( ! empty( $snapshot['fatal_update_confirmable'] ) && class_exists( 'SiteAssure_Fatal_Assurance' ) ) { $snapshot = SiteAssure_Fatal_Assurance::observe_update( $snapshot ); }
		update_option( 'siteassure_pending_update_snapshot', $snapshot, false );

		// An earlier, unconfirmed provider miss must not combine with a transient
		// active-plugin snapshot during this update to create a critical result.
		// Keep already-confirmed disappearances intact; successful provider
		// detection in the scanner will clear those normally.
		$form_confirmations = get_option( 'siteassure_form_system_absence_confirmations', array() );
		if ( is_array( $form_confirmations ) && $form_confirmations ) {
			foreach ( $form_confirmations as $plugin => $confirmation ) {
				$count = is_array( $confirmation )
					? absint( isset( $confirmation['count'] ) ? $confirmation['count'] : 0 )
					: absint( $confirmation );
				if ( $count < 2 ) {
					unset( $form_confirmations[ $plugin ] );
				}
			}
			update_option( 'siteassure_form_system_absence_confirmations', $form_confirmations, false );
		}

		if ( ! wp_next_scheduled( 'siteassure_post_update_assurance' ) ) {
			wp_schedule_single_event( time() + 60, 'siteassure_post_update_assurance' );
		}
	}

	/**
	 * Run an overdue post-update audit on the next normal request if WP-Cron has
	 * not yet triggered it.
	 *
	 * @return void
	 */
	public function maybe_run_overdue_post_update_assurance() {
		$snapshot = (array) get_option( 'siteassure_pending_update_snapshot', array() );
		if ( ! empty( $snapshot['next_check_at'] ) && absint( $snapshot['next_check_at'] ) > time() ) {
			return;
		}
		if ( empty( $snapshot['completed_at'] ) || absint( $snapshot['completed_at'] ) > time() - 75 ) {
			return;
		}

		$this->run_post_update_assurance();
	}

	/**
	 * Run a focused protected-component check after updates and then run the full
	 * local scanner. Alerts are sent immediately when the focused or full check
	 * finds a new problem.
	 *
	 * @return void
	 */
	public function run_post_update_assurance() {
		if ( get_transient( 'siteassure_post_update_running' ) ) {
			return;
		}
		set_transient( 'siteassure_post_update_running', 1, 3 * MINUTE_IN_SECONDS );

		try {
			$snapshot = (array) get_option( 'siteassure_pending_update_snapshot', array() );
			if ( empty( $snapshot ) ) {
				return;
			}
			if ( ! empty( $snapshot['next_check_at'] ) && absint( $snapshot['next_check_at'] ) > time() ) {
				return;
			}

			$current_active  = $this->get_active_plugins();
			$before_active   = isset( $snapshot['active_plugins'] ) ? (array) $snapshot['active_plugins'] : array();
			$before_protected= isset( $snapshot['protected'] ) && is_array( $snapshot['protected'] ) ? $snapshot['protected'] : array();
			$lost            = array_values( array_diff( $before_active, $current_active ) );
			$issues          = array();
			$pending_lost    = array();
			foreach ( array_intersect( $before_active, $current_active ) as $plugin ) {
				$this->clear_plugin_inactive_observation( $plugin );
			}

			foreach ( $lost as $plugin ) {
				if ( SITEASSURE_BASENAME === $plugin ) {
					continue;
				}
				$critical = $this->is_protected_plugin( $plugin );
				// An update/cache/filter may briefly omit an active plugin. A loaded
				// main file or the activation API overrides that inventory miss. License
				// status is deliberately unrelated to WordPress activation status.
				if ( $this->is_plugin_active( $plugin ) || $this->plugin_file_is_loaded( $plugin ) ) {
					$this->clear_plugin_inactive_observation( $plugin );
					continue;
				}
				// Confirm ALL inferred losses in a later request, including plugins
				// outside the protected list (for example ARPrice Lite/Premium).
				if ( ! $this->plugin_inactive_is_confirmed( $plugin ) ) {
					$pending_lost[] = $plugin;
					continue;
				}
				$issues[] = array(
					'status'  => $critical ? 'critical' : 'warning',
					'title'   => $critical ? __( 'Protected plugin inactive after update', 'site-assurance' ) : __( 'Plugin inactive after update', 'site-assurance' ),
					'message' => sprintf(
						/* translators: %s: plugin name. */
						__( '%s was active before the update operation but is no longer active. This can happen when an update fails, WordPress silently deactivates a plugin, or a fatal error prevents reactivation.', 'site-assurance' ),
						$this->plugin_name( $plugin )
					),
					'plugin'  => $plugin,
				);
			}

			foreach ( $this->evaluate() as $id => $result ) {
				if ( 'pass' === $result['status'] ) {
					continue;
				}
				$before = isset( $before_protected[ $id ] ) && is_array( $before_protected[ $id ] ) ? $before_protected[ $id ] : array();
				if ( ! empty( $before['status'] ) && $before['status'] === $result['status'] && isset( $before['message'] ) && $before['message'] === $result['message'] ) {
					continue;
				}
				$issues[] = array(
					'status'  => $result['status'],
					'title'   => $result['title'],
					'message' => $result['message'],
				);
			}

			$scan = null;
			if ( function_exists( 'siteassure' ) && isset( siteassure()->scanner ) ) {
				$scan        = siteassure()->scanner->run( 'post_update' );
				$before_scan = isset( $snapshot['scan_issues'] ) && is_array( $snapshot['scan_issues'] ) ? $snapshot['scan_issues'] : array();
				foreach ( isset( $scan['checks'] ) ? (array) $scan['checks'] : array() as $check ) {
					if ( empty( $check['id'] ) || empty( $check['status'] ) || ! in_array( $check['status'], array( 'warning', 'critical' ), true ) ) {
						continue;
					}
					$signature = SiteAssure_Utils::fingerprint( array( $check['status'], isset( $check['message'] ) ? $check['message'] : '' ) );
					if ( isset( $before_scan[ $check['id'] ] ) && hash_equals( (string) $before_scan[ $check['id'] ], (string) $signature ) ) {
						continue;
					}
					// Keep the verification evidence until the local notifier filters PHP alerts.
					if ( 'recent_fatal_errors' === ( $check['id'] ?? '' ) ) {
						$issues[] = $check;
						continue;
					}
					$issues[] = array(
						'status'  => $check['status'],
						'title'   => isset( $check['title'] ) ? $check['title'] : __( 'Post-update issue', 'site-assurance' ),
						'message' => isset( $check['message'] ) ? $check['message'] : '',
					);
				}
			}

			$issues = $this->unique_issues( $issues );
			if ( $issues ) {
				foreach ( $issues as $issue ) {
					$this->logger->log_event(
						'post_update_issue',
						$issue['status'],
						$issue['title'],
						$issue['message'],
						array(
							'area'       => 'capabilities',
							'source'     => 'post_update',
							'operations' => isset( $snapshot['operations'] ) ? $snapshot['operations'] : array(),
							'plugin'     => isset( $issue['plugin'] ) ? $issue['plugin'] : '',
						),
						SiteAssure_Utils::fingerprint( array( 'post_update_issue', $issue['title'], $issue['message'] ) )
					);
				}

				$this->notifier->send_immediate_alert(
					__( 'Post-update assurance needs attention', 'site-assurance' ),
					$issues,
					'post_update'
				);
			} elseif ( ! $pending_lost ) {
				$this->logger->log_event(
					'post_update_assurance_passed',
					'pass',
					__( 'Post-update assurance passed', 'site-assurance' ),
					__( 'Previously active plugins remained active, protected functionality retained its required components, and the local assurance scan found no new issues.', 'site-assurance' ),
					array(
						'area'       => 'capabilities',
						'operations' => isset( $snapshot['operations'] ) ? $snapshot['operations'] : array(),
					),
					SiteAssure_Utils::fingerprint( array( 'post_update_assurance_passed', wp_json_encode( isset( $snapshot['operations'] ) ? $snapshot['operations'] : array() ) ) )
				);
			}

			if ( is_array( $scan ) && ! empty( $scan['changes']['resolved'] ) ) {
				$this->notifier->send_recovery_alert( $scan['changes']['resolved'], 'post_update' );
			}

			$this->store_protected_runtime( $this->evaluate() );
			wp_clear_scheduled_hook( 'siteassure_post_update_assurance' );
			if ( $pending_lost ) {
				// Retain only unconfirmed losses, so the follow-up cannot repeat
				// alerts already sent for other update or scan findings.
				$snapshot['active_plugins'] = $pending_lost;
				$snapshot['protected']      = $this->evaluate();
				$snapshot['scan_issues']    = $this->scan_issue_signatures( $scan );
				$snapshot['next_check_at']  = time() + self::INACTIVE_CONFIRMATION_SECONDS;
				update_option( 'siteassure_pending_update_snapshot', $snapshot, false );
				wp_schedule_single_event( $snapshot['next_check_at'], 'siteassure_post_update_assurance' );
			} else {
				delete_option( 'siteassure_pending_update_snapshot' );
			}
		} finally {
			delete_transient( 'siteassure_post_update_running' );
		}
	}

	/**
	 * Report newly paused unprotected plugins. Protected plugins are handled by
	 * the normal protected-state monitor at critical severity.
	 */
	public function monitor_recovery_mode_pauses() {
		if ( wp_installing() || ( defined( 'WP_CLI' ) && WP_CLI ) || ! SiteAssure_Utils::is_onboarding_complete() ) {
			return;
		}
		$paused = $this->get_paused_plugins();
		$seen   = (array) get_option( 'siteassure_seen_paused_plugins', array() );
		$current = array();
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = get_plugins();
		foreach ( $paused as $paused_key => $error ) {
			$paused_key = sanitize_text_field( (string) $paused_key );
			$plugin = '';
			foreach ( array_keys( $plugins ) as $candidate ) {
				if ( $candidate === $paused_key || dirname( $candidate ) === $paused_key ) {
					$plugin = $candidate;
					break;
				}
			}
			if ( ! $plugin ) {
				continue;
			}
			$current[ $plugin ] = time();
			if ( isset( $seen[ $plugin ] ) || $this->is_protected_plugin( $plugin ) ) {
				continue;
			}
			$message = __( 'WordPress automatically paused this active plugin after a fatal error. The public website may still be available, but the plugin should be reviewed.', 'site-assurance' );
			$this->logger->log_event(
				'plugin_paused_by_wordpress',
				'warning',
				$this->plugin_name( $plugin ),
				$message,
				array( 'area' => 'capabilities', 'plugin' => $plugin, 'recovery_error' => is_array( $error ) ? array_keys( $error ) : array() ),
				SiteAssure_Utils::fingerprint( array( 'plugin_paused_by_wordpress', $plugin ) )
			);
			$this->notifier->send_immediate_alert(
				__( 'WordPress paused an active plugin', 'site-assurance' ),
				array( array( 'status' => 'warning', 'title' => $this->plugin_name( $plugin ), 'message' => $message ) ),
				'plugin_recovery_mode'
			);
		}
		update_option( 'siteassure_seen_paused_plugins', $current, false );
	}

	/**
	 * Monitor protected state on ordinary requests so silent deactivations and
	 * Recovery Mode pauses are noticed even when no lifecycle hook fired.
	 *
	 * @return void
	 */
	public function monitor_protected_state() {
		if ( wp_installing() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}

		$current  = $this->evaluate();
		$previous = (array) get_option( 'siteassure_protected_runtime', array() );
		$issues     = array();
		$recoveries = array();

		foreach ( $current as $id => $result ) {
			$old_status = isset( $previous[ $id ]['status'] ) ? sanitize_key( $previous[ $id ]['status'] ) : '';
			if ( 'pass' !== $result['status'] && $old_status !== $result['status'] ) {
				$incident_id = $this->logger->open_incident(
					array(
						'id'       => 'protected_' . sanitize_key( str_replace( ':', '_', $id ) ),
						'category' => 'capabilities',
						'status'   => 'critical',
						'title'    => $result['title'],
						'message'  => $result['message'],
						'details'  => array(
							'result' => $result,
							'notification_suppressed' => ! empty( $result['notification_suppressed'] ),
							'suppression_reason' => isset( $result['suppression_reason'] ) ? $result['suppression_reason'] : '',
						),
					),
					'protected_state'
				);
				$this->logger->log_event(
					'protected_component_failed',
					'critical',
					$result['title'],
					$result['message'],
					array(
						'area'        => 'capabilities',
						'result'      => $result,
						'incident_id' => $incident_id,
					),
					SiteAssure_Utils::fingerprint( array( 'protected_component_failed', $id, $result['message'] ) )
				);
				if ( empty( $result['notification_suppressed'] ) ) {
					$issues[] = array(
					'status'  => 'critical',
					'title'   => $result['title'],
					'message' => $result['message'],
					);
				}
			}
		}
		$recoveries = $this->reconcile_healthy_incidents( $current );

		if ( $issues ) {
			$this->notifier->send_immediate_alert(
				__( 'A protected website function is unavailable', 'site-assurance' ),
				$issues,
				'protected_state'
			);
		}
		if ( $recoveries ) {
			$this->notifier->send_recovery_alert( $recoveries, 'protected_state' );
		}

		$this->store_protected_runtime( $current );
	}

	/**
	 * Handle protected plugin activation and deactivation state changes.
	 *
	 * An administrator already knows about a deactivation they intentionally
	 * performed, so that action is retained in history without sending an email.
	 * Recovery Mode pauses, failed updates, and non-administrative deactivations
	 * continue through their normal unexpected-failure alert paths.
	 *
	 * @param string $plugin Plugin basename.
	 * @param bool   $network_wide Network flag.
	 * @return void
	 */
	public function plugin_state_changed( $plugin, $network_wide = false ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( ! $this->is_protected_plugin( $plugin ) ) {
			return;
		}

		$deactivation_event = 'deactivated_plugin' === current_filter();
		if ( ! $deactivation_event && ( $this->is_plugin_active( $plugin ) || $this->plugin_runtime_is_available( $plugin ) ) ) {
			$intentional = $this->get_intentional_plugin_deactivations();
			$was_intentional = isset( $intentional[ $plugin ] );
			$this->clear_plugin_inactive_observation( $plugin );
			$this->clear_intentional_plugin_deactivation( $plugin );
			if ( $was_intentional ) {
				// The matching deactivation did not notify, so its administrator-led
				// reactivation must not generate a misleading recovery email either.
				$current = $this->evaluate();
				$related = array_filter(
					$current,
					static function ( $result ) use ( $plugin ) {
						return ( isset( $result['plugin'] ) && $plugin === $result['plugin'] )
							|| isset( $result['capability']['required_plugins'][ $plugin ] );
					}
				);
				$this->reconcile_healthy_incidents( $related, true );
				$this->store_protected_runtime( $current );
			}
			return;
		}
		// The lifecycle hook is direct evidence that the state is no longer stale,
		// so it must not wait for the inference-only confirmation window.
		$this->confirm_plugin_inactive_immediately( $plugin );

		if ( $this->is_intentional_admin_deactivation() ) {
			$this->remember_intentional_plugin_deactivation( $plugin );
			// Store the new baseline now so the ordinary protected-state monitor does
			// not reinterpret the same known administrator action as a fresh failure.
			$this->store_protected_runtime( $this->evaluate() );
			return;
		}

		$this->clear_intentional_plugin_deactivation( $plugin );

		// Updates are assessed as a complete operation after WordPress finishes.
		// Avoid a premature email while a plugin may only be inactive temporarily.
		if ( $this->update_assurance_is_pending() ) {
			return;
		}

		$this->notifier->send_immediate_alert(
			__( 'Protected plugin deactivated', 'site-assurance' ),
			array(
				array(
					'status'  => 'critical',
					'title'   => $this->plugin_name( $plugin ),
					'message' => __( 'This plugin is protected because it supports a business-critical website function, but it is no longer active.', 'site-assurance' ),
				),
			),
			'plugin_deactivation'
		);

		$this->store_protected_runtime( $this->evaluate() );
	}

	/** Whether this lifecycle event is an intentional wp-admin deactivation. */
	private function is_intentional_admin_deactivation() {
		return 'deactivated_plugin' === current_filter()
			&& is_admin()
			&& current_user_can( 'activate_plugins' )
			&& ! $this->update_assurance_is_pending();
	}

	/** Whether a plugin update is waiting for its consolidated assurance pass. */
	private function update_assurance_is_pending() {
		return ! empty( get_option( 'siteassure_pending_update_snapshot', array() ) );
	}

	/** Return the current intentional-deactivation map. */
	private function get_intentional_plugin_deactivations() {
		$stored = get_option( self::INTENTIONAL_DEACTIVATIONS_OPTION, array() );
		return is_array( $stored ) ? $stored : array();
	}

	/** Remember that an administrator intentionally deactivated one plugin. */
	private function remember_intentional_plugin_deactivation( $plugin ) {
		$stored = $this->get_intentional_plugin_deactivations();
		$stored[ sanitize_text_field( $plugin ) ] = array(
			'deactivated_at' => time(),
			'user_id'        => get_current_user_id(),
		);
		update_option( self::INTENTIONAL_DEACTIVATIONS_OPTION, $stored, false );
	}

	/** Clear a previous intentional-deactivation marker after activation. */
	private function clear_intentional_plugin_deactivation( $plugin ) {
		$stored = $this->get_intentional_plugin_deactivations();
		$plugin = sanitize_text_field( $plugin );
		if ( ! isset( $stored[ $plugin ] ) ) {
			return;
		}
		unset( $stored[ $plugin ] );
		if ( $stored ) {
			update_option( self::INTENTIONAL_DEACTIVATIONS_OPTION, $stored, false );
		} else {
			delete_option( self::INTENTIONAL_DEACTIVATIONS_OPTION );
		}
	}

	/**
	 * Stop monitoring one inactive or unavailable protected plugin.
	 *
	 * @param string $plugin Exact saved plugin basename.
	 * @return array|WP_Error Updated settings and installation state, or error.
	 */
	public function stop_monitoring_plugin( $plugin ) {
		$plugin = sanitize_text_field( $plugin );
		if ( ! $plugin || SITEASSURE_BASENAME === $plugin || ! preg_match( '~^[a-zA-Z0-9_.-]+(?:/[a-zA-Z0-9_.-]+)?$~', $plugin ) ) {
			return new WP_Error( 'protected_plugin_invalid', __( 'The protected plugin identifier is invalid.', 'site-assurance' ) );
		}
		$settings = SiteAssure_Utils::get_settings();
		if ( ! in_array( $plugin, (array) $settings['protected_plugins'], true ) ) {
			return new WP_Error( 'protected_plugin_not_monitored', __( 'This plugin is no longer selected for monitoring.', 'site-assurance' ) );
		}
		$provider = SiteAssure_Utils::form_provider_for_plugin( $plugin );
		if ( $provider && ! empty( SiteAssure_Utils::monitored_form_provider_counts( $settings )[ $provider ] ) ) {
			return new WP_Error( 'protected_plugin_required_by_forms', __( 'This provider is required by forms selected for monitoring. Stop monitoring those forms before removing provider protection.', 'site-assurance' ) );
		}
		$installed = false;
		foreach ( $this->get_plugin_inventory() as $item ) {
			if ( empty( $item['file'] ) || $item['file'] !== $plugin ) {
				continue;
			}
			$installed = true;
			if ( ! empty( $item['active'] ) ) {
				return new WP_Error( 'protected_plugin_active', __( 'An active protected plugin cannot be removed from monitoring.', 'site-assurance' ) );
			}
			break;
		}
		$settings['protected_plugins'] = array_values( array_diff( (array) $settings['protected_plugins'], array( $plugin ) ) );
		$settings['protected_capabilities'] = $this->build_capabilities_from_selection( $settings['protected_plugins'], (array) $settings['protected_capabilities'] );
		update_option( 'siteassure_settings', $settings, false );
		$this->clear_intentional_plugin_deactivation( $plugin );
		delete_option( 'siteassure_protected_runtime' );
		return array( 'settings' => $settings, 'installed' => $installed );
	}


	/**
	 * Determine whether a plugin belongs to a core assurance integration that
	 * should remain protected without requiring an administrator selection.
	 *
	 * @param string $file Plugin basename.
	 * @param array  $data Plugin headers.
	 * @return bool
	 */
	private function is_automatic_protection_type( $file, $data = array() ) {
		$file      = strtolower( (string) $file );
		$directory = strtolower( dirname( $file ) );
		$name      = strtolower( isset( $data['Name'] ) ? (string) $data['Name'] : '' );
		$haystack  = $file . ' ' . $directory . ' ' . $name;
		$provider = SiteAssure_Utils::form_provider_for_plugin( $file );
		if ( in_array( $provider, array( 'cf7', 'gravityforms', 'wpforms', 'formidable', 'ninjaforms' ), true ) ) {
			return ! empty( SiteAssure_Utils::monitored_form_provider_counts()[ $provider ] );
		}

		if ( in_array(
			$file,
			array(
				'woocommerce/woocommerce.php',
				'akismet/akismet.php',
			),
			true
		) ) {
			return true;
		}

		if ( false !== strpos( $haystack, 'contact-forms-anti-spam' ) || false !== strpos( $haystack, 'maspik' ) ) {
			return true;
		}

		if ( 'honeypot' === $directory || false !== strpos( $haystack, 'wp-armour' ) || false !== strpos( $haystack, 'wp_armour' ) || false !== strpos( $name, 'wp armour' ) ) {
			return true;
		}

		if ( in_array( $file, $this->get_mail_transport_plugin_files(), true ) ) {
			return true;
		}

		if ( in_array( $file, $this->get_enabled_gateway_plugin_files(), true ) ) {
			return true;
		}

		$family = $this->classify_plugin_family( $file, $data );
		if ( $family && isset( $family['category'] ) && 'page_builder' === $family['category'] ) {
			return true;
		}

		return false;
	}


	/** Resolve active SMTP and transactional-mail plugins. */
	private function get_mail_transport_plugin_files() {
		if ( null !== $this->mail_transport_plugins ) {
			return $this->mail_transport_plugins;
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$detected = array();
		$name_patterns = array(
			'wp-mail-smtp', 'wp mail smtp', 'post-smtp', 'post smtp', 'easy-wp-smtp', 'easy wp smtp',
			'fluent-smtp', 'fluentsmtp', 'smtp mailer', 'mailgun', 'sendgrid', 'brevo', 'sendinblue',
			'postmark', 'mailjet', 'sparkpost', 'amazon-ses', 'amazon ses', 'wp-offload-ses', 'offload ses',
		);
		$description_patterns = array( 'wordpress smtp', 'smtp mail delivery', 'transactional email delivery', 'replace wp_mail', 'replaces wp_mail' );
		foreach ( get_plugins() as $file => $data ) {
			if ( ! $this->is_plugin_active( $file ) ) {
				continue;
			}
			$name_haystack = strtolower( $file . ' ' . ( isset( $data['Name'] ) ? $data['Name'] : '' ) );
			$description   = strtolower( isset( $data['Description'] ) ? (string) $data['Description'] : '' );
			foreach ( $name_patterns as $pattern ) {
				if ( false !== strpos( $name_haystack, $pattern ) ) {
					$detected[] = $file;
					continue 2;
				}
			}
			foreach ( $description_patterns as $pattern ) {
				if ( false !== strpos( $description, $pattern ) ) {
					$detected[] = $file;
					break;
				}
			}
		}

		global $wp_filter;
		foreach ( array( 'phpmailer_init', 'pre_wp_mail' ) as $hook_name ) {
			if ( empty( $wp_filter[ $hook_name ] ) || ! is_object( $wp_filter[ $hook_name ] ) || empty( $wp_filter[ $hook_name ]->callbacks ) ) {
				continue;
			}
			foreach ( (array) $wp_filter[ $hook_name ]->callbacks as $callbacks ) {
				foreach ( (array) $callbacks as $callback ) {
					$callable = isset( $callback['function'] ) ? $callback['function'] : null;
					try {
						if ( is_array( $callable ) && 2 === count( $callable ) ) {
							$reflection = new ReflectionMethod( $callable[0], $callable[1] );
						} elseif ( $callable instanceof Closure || is_string( $callable ) ) {
							$reflection = new ReflectionFunction( $callable );
						} else {
							continue;
						}
						$plugin = $this->plugin_main_file_from_class_path( (string) $reflection->getFileName() );
						if ( $plugin && $this->is_plugin_active( $plugin ) ) {
							$detected[] = $plugin;
						}
					} catch ( ReflectionException $exception ) {
						continue;
					}
				}
			}
		}
		$this->mail_transport_plugins = array_values( array_unique( array_filter( $detected ) ) );
		return $this->mail_transport_plugins;
	}

	/**
	 * Resolve active WooCommerce payment gateways to their owning plugin files.
	 *
	 * Reflection is more dependable than gateway IDs or plugin-name heuristics and
	 * supports third-party gateways without maintaining a vendor catalogue.
	 *
	 * @return array
	 */
	private function get_enabled_gateway_plugin_files() {
		if ( null !== $this->enabled_gateway_plugins ) {
			return $this->enabled_gateway_plugins;
		}

		$this->enabled_gateway_plugins = array();
		if ( ! SiteAssure_Utils::is_woocommerce_active() || ! function_exists( 'WC' ) || ! WC() || ! method_exists( WC(), 'payment_gateways' ) ) {
			return $this->enabled_gateway_plugins;
		}

		try {
			$gateways = WC()->payment_gateways()->payment_gateways();
		} catch ( Throwable $throwable ) {
			return $this->enabled_gateway_plugins;
		}

		foreach ( (array) $gateways as $gateway ) {
			if ( ! is_object( $gateway ) || ! isset( $gateway->enabled ) || 'yes' !== $gateway->enabled ) {
				continue;
			}
			try {
				$reflection = new ReflectionClass( $gateway );
				$plugin     = $this->plugin_main_file_from_class_path( (string) $reflection->getFileName() );
				if ( $plugin && 'woocommerce/woocommerce.php' !== $plugin ) {
					$this->enabled_gateway_plugins[] = $plugin;
				}
			} catch ( ReflectionException $exception ) {
				continue;
			}
		}

		$this->enabled_gateway_plugins = array_values( array_unique( array_filter( $this->enabled_gateway_plugins ) ) );
		return $this->enabled_gateway_plugins;
	}

	/**
	 * Resolve a gateway class file to the owning plugin's main file.
	 *
	 * @param string $file Absolute class filename.
	 * @return string
	 */
	private function plugin_main_file_from_class_path( $file ) {
		$plugins_dir = trailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) );
		$file        = wp_normalize_path( $file );
		if ( ! $file || 0 !== strpos( $file, $plugins_dir ) ) {
			return '';
		}

		$relative = ltrim( substr( $file, strlen( $plugins_dir ) ), '/' );
		$parts    = explode( '/', $relative );
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		if ( count( $parts ) > 1 ) {
			$directory = $parts[0];
			$plugins   = get_plugins( '/' . $directory );
			if ( $plugins ) {
				foreach ( array_keys( $plugins ) as $candidate ) {
					$basename = $directory . '/' . $candidate;
					if ( $this->is_plugin_active( $basename ) ) {
						return $basename;
					}
				}
				$main_file = array_key_first( $plugins );
				return $directory . '/' . $main_file;
			}
		}

		return plugin_basename( $file );
	}

	/**
	 * Return plugins recommended for protection.
	 *
	 * @param array $settings Settings.
	 * @return array
	 */
	private function recommended_protected_plugins( $settings ) {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$recommended = array();
		$active      = $this->get_active_plugins();

		foreach ( $active as $plugin ) {
			if ( $this->is_recommended_plugin( $plugin, $settings ) ) {
				$recommended[] = $plugin;
			}
		}

		return array_values( array_unique( $recommended ) );
	}

	/**
	 * Determine whether a plugin is a sensible protection suggestion.
	 *
	 * @param string $plugin Plugin basename.
	 * @param array  $settings Settings.
	 * @return bool
	 */
	private function is_recommended_plugin( $plugin, $settings ) {
		$directory = dirname( $plugin );
		$plugins   = get_plugins();
		$data      = isset( $plugins[ $plugin ] ) ? $plugins[ $plugin ] : array();
		if ( $this->is_automatic_protection_type( $plugin, $data ) ) {
			return true;
		}
		if ( in_array( $directory, array( 'bookly-responsive-appointment-booking-tool', 'bookly-addon-pro' ), true ) ) {
			return true;
		}

		$gateway_state = (array) get_option( 'siteassure_last_gateway_state', array() );
		$expected      = isset( $settings['expected_gateways'] ) ? (array) $settings['expected_gateways'] : array();
		foreach ( $gateway_state as $gateway ) {
			if ( ! empty( $gateway['plugin'] ) && $plugin === $gateway['plugin'] && in_array( $gateway['id'], $expected, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Save the latest protected-state baseline.
	 *
	 * @param array $results Evaluated results.
	 * @return void
	 */
	private function store_protected_runtime( $results ) {
		$runtime = array();
		foreach ( (array) $results as $id => $result ) {
			$runtime[ $id ] = array(
				'status'     => isset( $result['status'] ) ? sanitize_key( $result['status'] ) : 'info',
				'message'    => isset( $result['message'] ) ? sanitize_text_field( $result['message'] ) : '',
				'checked_at' => SiteAssure_Utils::now_mysql(),
			);
		}
		update_option( 'siteassure_protected_runtime', $runtime, false );
	}

	/**
	 * Return current active plugin basenames, including network-active plugins.
	 *
	 * @return array
	 */
	private function get_active_plugins() {
		$plugins = array_values( (array) get_option( 'active_plugins', array() ) );
		if ( is_multisite() ) {
			$plugins = array_merge( $plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$plugins = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', $plugins ) ) ) );
		sort( $plugins );
		return $plugins;
	}

	/** Loaded main-file evidence prevents request-filtered inventories causing false alerts. */
	private function plugin_file_is_loaded( $plugin ) {
		$path = WP_PLUGIN_DIR . '/' . ltrim( (string) $plugin, '/' );
		$path = wp_normalize_path( realpath( $path ) ?: $path );
		foreach ( get_included_files() as $included ) {
			if ( $path === wp_normalize_path( realpath( $included ) ?: $included ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Determine whether a plugin is active locally or network-wide.
	 *
	 * @param string $plugin Plugin basename.
	 * @return bool
	 */
	private function is_plugin_active( $plugin ) {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return is_plugin_active( $plugin ) || ( is_multisite() && is_plugin_active_for_network( $plugin ) );
	}

	/**
	 * Return current Recovery Mode paused plugins when the current request is in
	 * an active Recovery Mode session.
	 *
	 * @return array
	 */
	private function get_paused_plugins() {
		if ( function_exists( 'wp_paused_plugins' ) ) {
			return (array) wp_paused_plugins()->get_all();
		}
		return array();
	}

	/**
	 * Return one plugin's state.
	 *
	 * @param string $plugin Plugin basename.
	 * @param array  $paused Paused plugin storage.
	 * @return array
	 */
	private function plugin_status( $plugin, $paused ) {
		$directory = dirname( $plugin );
		if ( isset( $paused[ $directory ] ) || isset( $paused[ $plugin ] ) ) {
			return array(
				'status'  => 'critical',
				'reason'  => 'paused',
				'message' => __( 'WordPress paused this plugin during Recovery Mode after a fatal error.', 'site-assurance' ),
			);
		}

		$file = WP_PLUGIN_DIR . '/' . ltrim( $plugin, '/' );
		if ( ! file_exists( $file ) ) {
			return array(
				'status'  => 'critical',
				'reason'  => 'missing',
				'message' => __( 'The plugin files are no longer present.', 'site-assurance' ),
			);
		}

		$intentional = $this->get_intentional_plugin_deactivations();
		if ( ! $this->is_plugin_active( $plugin ) && isset( $intentional[ $plugin ] ) ) {
			return array(
				'status'  => 'critical',
				'reason'  => 'inactive',
				'message' => __( 'The plugin was intentionally deactivated by an administrator.', 'site-assurance' ),
			);
		}

		if ( ! $this->is_plugin_active( $plugin ) && ! $this->plugin_runtime_is_available( $plugin ) ) {
			if ( ! $this->plugin_inactive_is_confirmed( $plugin ) ) {
				return array(
					'status'  => 'pass',
					'reason'  => 'inactive_confirmation_pending',
					'message' => __( 'WordPress briefly did not report this plugin as active. SiteAssure will confirm the state again before creating an alert.', 'site-assurance' ),
				);
			}
			return array(
				'status'  => 'critical',
				'reason'  => 'inactive',
				'message' => __( 'The plugin is installed but inactive.', 'site-assurance' ),
			);
		}

		$this->clear_plugin_inactive_observation( $plugin );

		return array(
			'status'  => 'pass',
			'reason'  => 'active',
			'message' => __( 'The plugin is installed and active.', 'site-assurance' ),
		);
	}

	/**
	 * Confirm a supported provider through the API it registered for this request.
	 *
	 * WordPress's active-plugin option is normally authoritative, but it can be
	 * read while a network activation, Recovery Mode transition, or cache layer is
	 * settling. A loaded provider API is stronger evidence than that transient
	 * inventory snapshot and prevents false deactivation/recovery notifications.
	 *
	 * @param string $plugin Plugin basename.
	 * @return bool
	 */
	private function plugin_runtime_is_available( $plugin ) {
		$checks = array(
			'contact-form-7/wp-contact-form-7.php' => class_exists( 'WPCF7_ContactForm' ) || post_type_exists( 'wpcf7_contact_form' ),
			'gravityforms/gravityforms.php'        => class_exists( 'GFAPI' ) || class_exists( 'GFForms' ),
			'wpforms-lite/wpforms.php'             => function_exists( 'wpforms' ) || post_type_exists( 'wpforms' ),
			'wpforms/wpforms.php'                  => function_exists( 'wpforms' ) || post_type_exists( 'wpforms' ),
			'formidable/formidable.php'            => class_exists( 'FrmForm' ) || class_exists( 'FrmAppHelper' ),
			'fluentform/fluentform.php'            => defined( 'FLUENTFORM' ) || function_exists( 'wpFluent' ),
			'ninja-forms/ninja-forms.php'          => function_exists( 'Ninja_Forms' ) || class_exists( 'Ninja_Forms' ),
		);

		return ! empty( $checks[ $plugin ] );
	}

	/**
	 * Confirm an inferred inactive state only after it survives a settling window.
	 *
	 * @param string $plugin Plugin basename.
	 * @return bool
	 */
	private function plugin_inactive_is_confirmed( $plugin ) {
		$plugin       = sanitize_text_field( (string) $plugin );
		$observations = (array) get_option( self::INACTIVE_CONFIRMATION_OPTION, array() );
		$now          = time();
		$entry        = isset( $observations[ $plugin ] ) && is_array( $observations[ $plugin ] ) ? $observations[ $plugin ] : array();
		$first_seen   = isset( $entry['first_seen'] ) ? absint( $entry['first_seen'] ) : 0;

		if ( ! $first_seen ) {
			$observations[ $plugin ] = array(
				'first_seen' => $now,
				'last_seen'  => $now,
				'count'      => 1,
				'confirmed'  => 0,
			);
			update_option( self::INACTIVE_CONFIRMATION_OPTION, $observations, false );
			return false;
		}

		$observations[ $plugin ] = array(
			'first_seen' => $first_seen,
			'last_seen'  => $now,
			'count'      => isset( $entry['count'] ) ? absint( $entry['count'] ) + 1 : 2,
			'confirmed'  => ( ! empty( $entry['confirmed'] ) || $now - $first_seen >= self::INACTIVE_CONFIRMATION_SECONDS ) ? 1 : 0,
		);
		update_option( self::INACTIVE_CONFIRMATION_OPTION, $observations, false );

		return ! empty( $observations[ $plugin ]['confirmed'] );
	}

	/**
	 * Preserve immediate handling for WordPress's explicit deactivation hook.
	 *
	 * @param string $plugin Plugin basename.
	 * @return void
	 */
	private function confirm_plugin_inactive_immediately( $plugin ) {
		$plugin       = sanitize_text_field( (string) $plugin );
		$observations = (array) get_option( self::INACTIVE_CONFIRMATION_OPTION, array() );
		$observations[ $plugin ] = array(
			'first_seen' => time() - self::INACTIVE_CONFIRMATION_SECONDS,
			'last_seen'  => time(),
			'count'      => 2,
			'confirmed'  => 1,
		);
		update_option( self::INACTIVE_CONFIRMATION_OPTION, $observations, false );
	}

	/**
	 * Clear stale inference state as soon as either WordPress or the provider API
	 * confirms that the plugin is active.
	 *
	 * @param string $plugin Plugin basename.
	 * @return void
	 */
	private function clear_plugin_inactive_observation( $plugin ) {
		$plugin       = sanitize_text_field( (string) $plugin );
		$observations = (array) get_option( self::INACTIVE_CONFIRMATION_OPTION, array() );
		if ( ! isset( $observations[ $plugin ] ) ) {
			return;
		}
		unset( $observations[ $plugin ] );
		if ( $observations ) {
			update_option( self::INACTIVE_CONFIRMATION_OPTION, $observations, false );
		} else {
			delete_option( self::INACTIVE_CONFIRMATION_OPTION );
		}
	}

	/**
	 * Sanitize an upgrade options payload for storage.
	 *
	 * @param array $options Options.
	 * @return array
	 */
	private function sanitize_upgrade_options( $options ) {
		$out = array(
			'type'   => isset( $options['type'] ) ? sanitize_key( $options['type'] ) : '',
			'action' => isset( $options['action'] ) ? sanitize_key( $options['action'] ) : '',
		);

		foreach ( array( 'plugin', 'theme' ) as $key ) {
			if ( ! empty( $options[ $key ] ) ) {
				$out[ $key ] = sanitize_text_field( $options[ $key ] );
			}
		}
		foreach ( array( 'plugins', 'themes' ) as $key ) {
			if ( ! empty( $options[ $key ] ) ) {
				$out[ $key ] = array_values( array_map( 'sanitize_text_field', (array) $options[ $key ] ) );
			}
		}
		return $out;
	}

	/**
	 * Sanitize a capability definition.
	 *
	 * @param array  $capability Capability.
	 * @param string $fallback_id Fallback ID.
	 * @return array
	 */
	public function sanitize_capability( $capability, $fallback_id = '' ) {
		$capability = is_array( $capability ) ? $capability : array();
		$id         = ! empty( $capability['id'] ) ? sanitize_key( $capability['id'] ) : sanitize_key( $fallback_id );
		$required   = array();
		$optional   = array();

		foreach ( (array) ( isset( $capability['required_plugins'] ) ? $capability['required_plugins'] : array() ) as $plugin => $name ) {
			if ( is_int( $plugin ) ) {
				$plugin = sanitize_text_field( $name );
				$name   = $this->plugin_name( $plugin );
			}
			$plugin = sanitize_text_field( $plugin );
			if ( $plugin ) {
				$required[ $plugin ] = sanitize_text_field( $name ? $name : $this->plugin_name( $plugin ) );
			}
		}
		foreach ( (array) ( isset( $capability['optional_plugins'] ) ? $capability['optional_plugins'] : array() ) as $plugin => $name ) {
			$plugin = sanitize_text_field( $plugin );
			if ( $plugin ) {
				$optional[ $plugin ] = sanitize_text_field( $name ? $name : $this->plugin_name( $plugin ) );
			}
		}

		return array(
			'id'               => $id ? $id : 'capability-' . wp_generate_password( 8, false, false ),
			'name'             => ! empty( $capability['name'] ) ? sanitize_text_field( $capability['name'] ) : __( 'Protected capability', 'site-assurance' ),
			'category'         => ! empty( $capability['category'] ) ? sanitize_key( $capability['category'] ) : 'other',
			'source'           => ! empty( $capability['source'] ) ? sanitize_key( $capability['source'] ) : 'custom',
			'enabled'          => isset( $capability['enabled'] ) ? (int) (bool) $capability['enabled'] : 1,
			'required_plugins' => $required,
			'optional_plugins' => $optional,
			'page_url'         => ! empty( $capability['page_url'] ) ? SiteAssure_Utils::sanitize_monitor_url( $capability['page_url'] ) : '',
		);
	}

	/**
	 * Get plugin readable name.
	 *
	 * @param string $plugin Plugin basename.
	 * @return string
	 */
	public function plugin_name( $plugin ) {
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$file = WP_PLUGIN_DIR . '/' . ltrim( $plugin, '/' );
		if ( file_exists( $file ) ) {
			$data = get_plugin_data( $file, false, false );
			if ( ! empty( $data['Name'] ) ) {
				return sanitize_text_field( $data['Name'] );
			}
		}
		$directory = dirname( $plugin );
		return sanitize_text_field( '.' !== $directory ? $directory : basename( $plugin, '.php' ) );
	}

	/**
	 * Return warning/critical scan signatures for before-and-after comparison.
	 *
	 * @param array|null $scan Scan result.
	 * @return array
	 */
	private function scan_issue_signatures( $scan ) {
		$signatures = array();
		if ( ! is_array( $scan ) || empty( $scan['checks'] ) ) {
			return $signatures;
		}
		foreach ( (array) $scan['checks'] as $check ) {
			if ( empty( $check['id'] ) || empty( $check['status'] ) || ! in_array( $check['status'], array( 'warning', 'critical' ), true ) ) {
				continue;
			}
			$signatures[ $check['id'] ] = SiteAssure_Utils::fingerprint( array( $check['status'], isset( $check['message'] ) ? $check['message'] : '' ) );
		}
		return $signatures;
	}

	/**
	 * Remove duplicate issue messages.
	 *
	 * @param array $issues Issues.
	 * @return array
	 */
	private function unique_issues( $issues ) {
		$unique = array();
		foreach ( $issues as $issue ) {
			$key = SiteAssure_Utils::fingerprint( array( $issue['status'], $issue['title'], $issue['message'] ) );
			$unique[ $key ] = $issue;
		}
		return array_values( $unique );
	}
}
