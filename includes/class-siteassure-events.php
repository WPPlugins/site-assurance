<?php
/**
 * Curated WordPress activity tracking.
 *
 * @package SiteAssure
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SiteAssure_Events {

	/**
	 * Logger.
	 *
	 * @var SiteAssure_Logger
	 */
	private $logger;

	/**
	 * Protected capability monitor.
	 *
	 * @var SiteAssure_Capabilities
	 */
	private $capabilities;

	/**
	 * Notifier.
	 *
	 * @var SiteAssure_Notifier
	 */
	private $notifier;

	/**
	 * Upgrade signatures observed in the current request.
	 *
	 * @var array
	 */
	private $seen_upgrades = array();

	/**
	 * Form saves observed in the current request.
	 *
	 * @var array
	 */
	private $seen_form_saves = array();

	/**
	 * Curated settings changes collected during the current request.
	 *
	 * @var array
	 */
	private $pending_setting_changes = array();

	/**
	 * Constructor.
	 *
	 * @param SiteAssure_Logger       $logger Logger.
	 * @param SiteAssure_Capabilities $capabilities Protected capability monitor.
	 * @param SiteAssure_Notifier     $notifier Notifier.
	 */
	public function __construct( SiteAssure_Logger $logger, SiteAssure_Capabilities $capabilities, SiteAssure_Notifier $notifier ) {
		$this->logger       = $logger;
		$this->capabilities = $capabilities;
		$this->notifier     = $notifier;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'activated_plugin', array( $this, 'plugin_activated' ), 10, 2 );
		add_action( 'deactivated_plugin', array( $this, 'plugin_deactivated' ), 10, 2 );
		add_action( 'deleted_plugin', array( $this, 'plugin_deleted' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( $this, 'upgrade_completed' ), 10, 2 );

		add_action( 'switch_theme', array( $this, 'theme_switched' ), 10, 3 );
		add_action( 'deleted_theme', array( $this, 'theme_deleted' ), 10, 2 );

		add_action( 'updated_option', array( $this, 'option_updated' ), 10, 3 );
		add_action( 'shutdown', array( $this, 'flush_setting_changes' ), 5 );

		add_action( 'user_register', array( $this, 'user_created' ), 10, 2 );
		add_action( 'delete_user', array( $this, 'user_deleted' ), 10, 3 );
		add_action( 'set_user_role', array( $this, 'user_role_changed' ), 10, 3 );
		add_action( 'profile_update', array( $this, 'user_profile_updated' ), 10, 3 );

		add_action( 'save_post_wpcf7_contact_form', array( $this, 'cf7_form_saved' ), 10, 3 );
		add_action( 'wp_trash_post', array( $this, 'critical_page_trashed' ), 10, 2 );
		add_action( 'before_delete_post', array( $this, 'before_post_deleted' ), 10, 2 );

		register_shutdown_function( array( $this, 'capture_fatal_error' ) );
	}

	/**
	 * Track plugin activation.
	 *
	 * @param string $plugin Plugin basename.
	 * @param bool   $network_wide Network activation.
	 * @return void
	 */
	public function plugin_activated( $plugin, $network_wide ) {
		$name = $this->plugin_name( $plugin );
		$this->logger->log_event(
			'plugin_activated',
			'info',
			sprintf(
				/* translators: %s: plugin name. */
				__( '%s activated', 'site-assurance' ),
				$name
			),
			$network_wide ? __( 'The plugin was activated across the network.', 'site-assurance' ) : __( 'The plugin was activated.', 'site-assurance' ),
			array(
				'area'         => 'plugins',
				'plugin'       => $plugin,
				'network_wide' => (bool) $network_wide,
			)
		);
	}

	/**
	 * Track plugin deactivation.
	 *
	 * @param string $plugin Plugin basename.
	 * @param bool   $network_wide Network deactivation.
	 * @return void
	 */
	public function plugin_deactivated( $plugin, $network_wide ) {
		$name        = $this->plugin_name( $plugin );
		$protected   = $this->capabilities->is_protected_plugin( $plugin );
		$intentional = is_admin()
			&& current_user_can( 'activate_plugins' )
			&& empty( get_option( 'siteassure_pending_update_snapshot', array() ) );
		$severity    = $intentional ? 'info' : ( $protected ? 'critical' : 'warning' );

		$this->logger->log_event(
			'plugin_deactivated',
			$severity,
			sprintf(
				/* translators: %s: plugin name. */
				__( '%s deactivated', 'site-assurance' ),
				$name
			),
			$intentional
				? ( $network_wide ? __( 'An administrator intentionally deactivated the plugin across the network.', 'site-assurance' ) : __( 'An administrator intentionally deactivated the plugin.', 'site-assurance' ) )
				: ( $network_wide ? __( 'The plugin was deactivated across the network.', 'site-assurance' ) : __( 'The plugin was deactivated.', 'site-assurance' ) ),
			array(
				'area'         => 'plugins',
				'plugin'       => $plugin,
				'network_wide' => (bool) $network_wide,
				'intentional'  => $intentional,
				'protected'    => $protected,
			),
			SiteAssure_Utils::fingerprint( array( 'plugin_deactivated', $plugin, time() ) )
		);
	}

	/**
	 * Track plugin deletion.
	 *
	 * @param string $plugin Plugin basename.
	 * @param bool   $deleted Whether deletion succeeded.
	 * @return void
	 */
	public function plugin_deleted( $plugin, $deleted ) {
		if ( ! $deleted ) {
			return;
		}

		$protected = $this->capabilities->is_protected_plugin( $plugin );
		$name      = $this->plugin_name( $plugin );
		$message   = sprintf(
			/* translators: %s: plugin identifier. */
			__( '%s was removed from the website.', 'site-assurance' ),
			$name
		);

		$this->logger->log_event(
			'plugin_deleted',
			$protected ? 'critical' : 'warning',
			$protected ? __( 'Protected plugin deleted', 'site-assurance' ) : __( 'Plugin deleted', 'site-assurance' ),
			$message,
			array(
				'area'     => $protected ? 'capabilities' : 'plugins',
				'plugin'   => $plugin,
				'protected'=> $protected,
			)
		);

		if ( $protected ) {
			$this->notifier->send_immediate_alert(
				__( 'Protected plugin deleted', 'site-assurance' ),
				array(
					array(
						'status'  => 'critical',
						'title'   => $name,
						'message' => $message,
					),
				),
				'plugin_deleted'
			);
		}
	}

	/**
	 * Track completed plugin, theme, core, and translation operations.
	 *
	 * The upgrader hook can fire more than once for a single operation. An in-request
	 * signature and persistent fingerprint prevent duplicate activity entries.
	 *
	 * @param WP_Upgrader $upgrader Upgrader.
	 * @param array       $options Upgrade options.
	 * @return void
	 */
	public function upgrade_completed( $upgrader, $options ) {
		$type       = isset( $options['type'] ) ? sanitize_key( $options['type'] ) : 'unknown';
		$action     = isset( $options['action'] ) ? sanitize_key( $options['action'] ) : 'update';
		$item_keys  = array();
		$item_names = array();

		if ( ! empty( $options['plugins'] ) ) {
			$item_keys  = array_map( 'sanitize_text_field', (array) $options['plugins'] );
			$item_names = array_map( array( $this, 'plugin_name' ), $item_keys );
		} elseif ( ! empty( $options['plugin'] ) ) {
			$item_keys  = array( sanitize_text_field( $options['plugin'] ) );
			$item_names = array( $this->plugin_name( $options['plugin'] ) );
		} elseif ( ! empty( $options['themes'] ) ) {
			$item_keys  = array_map( 'sanitize_key', (array) $options['themes'] );
			$item_names = array_map( array( $this, 'theme_name' ), $item_keys );
		} elseif ( ! empty( $options['theme'] ) ) {
			$item_keys  = array( sanitize_key( $options['theme'] ) );
			$item_names = array( $this->theme_name( $options['theme'] ) );
		}

		if ( ! $item_names ) {
			$fallback = $this->upgrader_destination_name( $upgrader );
			if ( $fallback ) {
				$item_keys  = array( sanitize_title( $fallback ) );
				$item_names = array( $fallback );
			}
		}

		sort( $item_keys );
		$signature = SiteAssure_Utils::fingerprint( array( 'upgrade', $type, $action, implode( ',', $item_keys ) ) );
		if ( isset( $this->seen_upgrades[ $signature ] ) ) {
			return;
		}
		$this->seen_upgrades[ $signature ] = true;

		$area = 'plugin' === $type ? 'plugins' : ( 'theme' === $type ? 'themes' : 'core' );
		list( $title, $message ) = $this->upgrade_copy( $type, $action, $item_names );

		$this->logger->log_event(
			'update_completed',
			'info',
			$title,
			$message,
			array(
				'area'      => $area,
				'type'      => $type,
				'action'    => $action,
				'items'     => $item_names,
				'item_keys' => $item_keys,
			),
			$item_keys ? $signature : ''
		);
	}

	/**
	 * Track theme changes.
	 *
	 * @param string   $new_name New theme name.
	 * @param WP_Theme $new_theme New theme.
	 * @param WP_Theme $old_theme Old theme.
	 * @return void
	 */
	public function theme_switched( $new_name, $new_theme, $old_theme ) {
		$this->logger->log_event(
			'theme_switched',
			'warning',
			__( 'Active theme changed', 'site-assurance' ),
			sprintf(
				/* translators: 1: old theme name, 2: new theme name. */
				__( '%1$s was replaced by %2$s.', 'site-assurance' ),
				$old_theme instanceof WP_Theme ? $old_theme->get( 'Name' ) : __( 'The previous theme', 'site-assurance' ),
				$new_name
			),
			array(
				'area'      => 'themes',
				'new_theme' => $new_name,
			)
		);
	}

	/**
	 * Track theme deletion.
	 *
	 * @param string $stylesheet Stylesheet slug.
	 * @param bool   $deleted Whether deletion succeeded.
	 * @return void
	 */
	public function theme_deleted( $stylesheet, $deleted ) {
		if ( ! $deleted ) {
			return;
		}

		$this->logger->log_event(
			'theme_deleted',
			'warning',
			__( 'Theme deleted', 'site-assurance' ),
			sprintf(
				/* translators: %s: theme name. */
				__( '%s was removed from the website.', 'site-assurance' ),
				$this->theme_name( $stylesheet )
			),
			array(
				'area'       => 'themes',
				'stylesheet' => sanitize_key( $stylesheet ),
			)
		);
	}

	/**
	 * Collect curated material settings changes.
	 *
	 * Tracking every WordPress option would be noisy and could expose secrets. This
	 * method records only site-critical core settings, WooCommerce configuration,
	 * theme modifications, and options added by explicit integration adapters.
	 *
	 * @param string $option Option name.
	 * @param mixed  $old_value Old value.
	 * @param mixed  $value New value.
	 * @return void
	 */
	public function option_updated( $option, $old_value, $value ) {
		// WordPress and other plugins can update options while plugins are still
		// loading. Auditing those bootstrap writes would construct translated
		// labels before init and trigger WordPress 6.7's JIT-loading notice. User
		// and runtime settings changes happen after init and remain fully audited.
		if ( ! did_action( 'init' ) || $old_value === $value ) {
			return;
		}

		$definitions = array(
			'blogname'            => array( 'group' => 'core', 'label' => __( 'Site title', 'site-assurance' ) ),
			'blogdescription'     => array( 'group' => 'core', 'label' => __( 'Tagline', 'site-assurance' ) ),
			'site_icon'           => array( 'group' => 'core', 'label' => __( 'Site icon', 'site-assurance' ) ),
			'home'                => array( 'group' => 'core', 'label' => __( 'Site Address', 'site-assurance' ) ),
			'siteurl'             => array( 'group' => 'core', 'label' => __( 'WordPress Address', 'site-assurance' ) ),
			'admin_email'         => array( 'group' => 'core', 'label' => __( 'Administration email', 'site-assurance' ) ),
			'blog_public'         => array( 'group' => 'core', 'label' => __( 'Search engine visibility', 'site-assurance' ) ),
			'permalink_structure' => array( 'group' => 'core', 'label' => __( 'Permalink structure', 'site-assurance' ) ),
			'users_can_register'  => array( 'group' => 'core', 'label' => __( 'Public user registration', 'site-assurance' ) ),
			'default_role'        => array( 'group' => 'core', 'label' => __( 'Default new-user role', 'site-assurance' ) ),
			'timezone_string'     => array( 'group' => 'core', 'label' => __( 'Timezone', 'site-assurance' ) ),
			'gmt_offset'          => array( 'group' => 'core', 'label' => __( 'UTC offset', 'site-assurance' ) ),
			'show_on_front'       => array( 'group' => 'core', 'label' => __( 'Homepage display mode', 'site-assurance' ) ),
			'page_on_front'       => array( 'group' => 'core', 'label' => __( 'Homepage assignment', 'site-assurance' ) ),
			'page_for_posts'      => array( 'group' => 'core', 'label' => __( 'Posts page assignment', 'site-assurance' ) ),
			'woocommerce_enable_guest_checkout'              => array( 'group' => 'ecommerce', 'label' => __( 'Guest checkout', 'site-assurance' ) ),
			'woocommerce_enable_signup_and_login_from_checkout' => array( 'group' => 'ecommerce', 'label' => __( 'Checkout login and registration', 'site-assurance' ) ),
			'woocommerce_enable_myaccount_registration'       => array( 'group' => 'ecommerce', 'label' => __( 'My Account registration', 'site-assurance' ) ),
			'woocommerce_checkout_page_id'                    => array( 'group' => 'ecommerce', 'label' => __( 'Checkout page assignment', 'site-assurance' ) ),
			'woocommerce_cart_page_id'                        => array( 'group' => 'ecommerce', 'label' => __( 'Cart page assignment', 'site-assurance' ) ),
			'woocommerce_myaccount_page_id'                   => array( 'group' => 'ecommerce', 'label' => __( 'My Account page assignment', 'site-assurance' ) ),
		);

		/**
		 * Filter the curated options included in the SiteAssure audit trail.
		 *
		 * Definitions use: option => array( 'group' => 'core|themes|ecommerce|plugins', 'label' => '...' ).
		 * Values are intentionally not stored.
		 *
		 * @param array $definitions Option definitions.
		 */
		$definitions = apply_filters( 'siteassure_audited_options', $definitions );

		$definition = isset( $definitions[ $option ] ) ? $definitions[ $option ] : null;

		if ( ! $definition && 0 === strpos( $option, 'theme_mods_' ) ) {
			$definition = array( 'group' => 'themes', 'label' => __( 'Theme appearance settings', 'site-assurance' ) );
		}

		if ( ! $definition && preg_match( '/^woocommerce_[a-z0-9_-]+_settings$/', $option ) ) {
			$definition = array( 'group' => 'ecommerce', 'label' => __( 'WooCommerce integration or gateway settings', 'site-assurance' ) );
		}

		if ( ! is_array( $definition ) || empty( $definition['group'] ) || empty( $definition['label'] ) ) {
			return;
		}

		$group = sanitize_key( $definition['group'] );
		if ( ! isset( $this->pending_setting_changes[ $group ] ) ) {
			$this->pending_setting_changes[ $group ] = array();
		}

		$this->pending_setting_changes[ $group ][ sanitize_key( $option ) ] = sanitize_text_field( $definition['label'] );
		$this->schedule_targeted_assurance( $group, $option );
		$this->maybe_queue_critical_setting_alert( $option, $old_value, $value, $definition['label'] );
	}


	/**
	 * Schedule one targeted scan after important settings changes in this request.
	 *
	 * @param string $group Settings group.
	 * @param string $option Option name.
	 * @return void
	 */
	private function schedule_targeted_assurance( $group, $option ) {
		$pending = (array) get_option( 'siteassure_pending_targeted_assurance', array() );
		$areas   = isset( $pending['areas'] ) ? (array) $pending['areas'] : array();
		$options = isset( $pending['options'] ) ? (array) $pending['options'] : array();
		$areas[]   = sanitize_key( $group );
		$options[] = sanitize_key( $option );
		update_option(
			'siteassure_pending_targeted_assurance',
			array(
				'areas'      => array_values( array_unique( $areas ) ),
				'options'    => array_values( array_unique( $options ) ),
				'created_at' => time(),
			),
			false
		);
		if ( ! wp_next_scheduled( 'siteassure_targeted_assurance' ) ) {
			wp_schedule_single_event( time() + 75, 'siteassure_targeted_assurance' );
		}
	}

	/**
	 * Queue immediate notices for settings that create an obvious risk on save.
	 *
	 * @param string $option Option name.
	 * @param mixed  $old_value Old value.
	 * @param mixed  $value New value.
	 * @param string $label Human label.
	 * @return void
	 */
	private function maybe_queue_critical_setting_alert( $option, $old_value, $value, $label ) {
		$issue = null;
		if ( 'blog_public' === $option && '0' === (string) $value ) {
			$issue = array( 'status' => 'warning', 'title' => __( 'Search engine visibility disabled', 'site-assurance' ), 'message' => __( 'WordPress is now configured to discourage search engines from indexing the site.', 'site-assurance' ) );
		} elseif ( 'default_role' === $option && 'administrator' === (string) $value ) {
			$issue = array( 'status' => 'critical', 'title' => __( 'Administrator selected as the default user role', 'site-assurance' ), 'message' => __( 'New public registrations could receive administrator access.', 'site-assurance' ) );
		} elseif ( 'users_can_register' === $option && empty( $old_value ) && ! empty( $value ) ) {
			$issue = array( 'status' => 'warning', 'title' => __( 'Public user registration enabled', 'site-assurance' ), 'message' => __( 'Anyone can now register an account using the site’s configured default role.', 'site-assurance' ) );
		} elseif ( in_array( $option, array( 'home', 'siteurl' ), true ) ) {
			$issue = array( 'status' => 'warning', 'title' => sprintf( /* translators: %s: setting label. */ __( '%s changed', 'site-assurance' ), $label ), 'message' => __( 'Changing a primary WordPress URL can interrupt pages, logins, assets, integrations, and scheduled checks.', 'site-assurance' ) );
		} elseif ( 'woocommerce_checkout_page_id' === $option && ! absint( $value ) ) {
			$issue = array( 'status' => 'critical', 'title' => __( 'WooCommerce checkout page unassigned', 'site-assurance' ), 'message' => __( 'WooCommerce no longer has a configured checkout page.', 'site-assurance' ) );
		}
		if ( $issue ) {
			$this->notifier->queue_immediate_alert( __( 'A critical website setting changed', 'site-assurance' ), array( $issue ), 'critical_setting' );
		}
	}

	/**
	 * Write one consolidated event per settings area for the current request.
	 *
	 * @return void
	 */
	public function flush_setting_changes() {
		if ( ! $this->pending_setting_changes ) {
			return;
		}

		$copy = array(
			'core' => array(
				'title'    => __( 'WordPress settings changed', 'site-assurance' ),
				'severity' => 'warning',
				'area'     => 'core',
			),
			'themes' => array(
				'title'    => __( 'Theme settings changed', 'site-assurance' ),
				'severity' => 'info',
				'area'     => 'themes',
			),
			'ecommerce' => array(
				'title'    => __( 'WooCommerce settings changed', 'site-assurance' ),
				'severity' => 'info',
				'area'     => 'ecommerce',
			),
			'plugins' => array(
				'title'    => __( 'Plugin settings changed', 'site-assurance' ),
				'severity' => 'info',
				'area'     => 'plugins',
			),
		);

		foreach ( $this->pending_setting_changes as $group => $changes ) {
			if ( ! isset( $copy[ $group ] ) || ! $changes ) {
				continue;
			}

			$labels = array_values( array_unique( $changes ) );
			$this->logger->log_event(
				$group . '_settings_changed',
				$copy[ $group ]['severity'],
				$copy[ $group ]['title'],
				sprintf(
					/* translators: %s: comma-separated setting labels. */
					__( 'Changed: %s.', 'site-assurance' ),
					implode( ', ', $labels )
				),
				array(
					'area'    => $copy[ $group ]['area'],
					'options' => array_keys( $changes ),
				)
			);
		}

		$this->pending_setting_changes = array();
	}

	/**
	 * Track a new user account.
	 *
	 * @param int   $user_id User ID.
	 * @param array $userdata Submitted user data.
	 * @return void
	 */
	public function user_created( $user_id, $userdata = array() ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}

		$roles    = array_map( 'sanitize_key', (array) $user->roles );
		$is_admin = in_array( 'administrator', $roles, true );

		$this->logger->log_event(
			'user_created',
			$is_admin ? 'warning' : 'info',
			$is_admin ? __( 'Administrator account created', 'site-assurance' ) : __( 'User account created', 'site-assurance' ),
			sprintf(
				/* translators: 1: username, 2: role list. */
				__( '%1$s was added with role: %2$s.', 'site-assurance' ),
				$user->user_login,
				$roles ? implode( ', ', $roles ) : __( 'none', 'site-assurance' )
			),
			array(
				'area'        => 'users',
				'target_user' => absint( $user_id ),
				'roles'       => $roles,
			)
		);
	}

	/**
	 * Track user deletion.
	 *
	 * @param int         $user_id User ID.
	 * @param int|null    $reassign Reassignment user ID.
	 * @param WP_User|null $user User object.
	 * @return void
	 */
	public function user_deleted( $user_id, $reassign = null, $user = null ) {
		if ( ! $user instanceof WP_User ) {
			$user = get_userdata( $user_id );
		}

		$name  = $user instanceof WP_User ? $user->user_login : sprintf( /* translators: %d: record ID. */ __( 'User #%d', 'site-assurance' ), absint( $user_id ) );
		$roles = $user instanceof WP_User ? array_map( 'sanitize_key', (array) $user->roles ) : array();

		$this->logger->log_event(
			'user_deleted',
			in_array( 'administrator', $roles, true ) ? 'warning' : 'info',
			__( 'User account deleted', 'site-assurance' ),
			sprintf(
				/* translators: %s: username. */
				__( '%s was removed from the website.', 'site-assurance' ),
				$name
			),
			array(
				'area'        => 'users',
				'target_user' => absint( $user_id ),
				'roles'       => $roles,
				'reassign'    => absint( $reassign ),
			)
		);
	}

	/**
	 * Track a user role change.
	 *
	 * @param int    $user_id User ID.
	 * @param string $role New role.
	 * @param array  $old_roles Previous roles.
	 * @return void
	 */
	public function user_role_changed( $user_id, $role, $old_roles ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}

		$role      = sanitize_key( $role );
		$old_roles = array_map( 'sanitize_key', (array) $old_roles );

		if ( ! $old_roles && strtotime( $user->user_registered ) >= ( time() - 30 ) ) {
			return;
		}

		$this->logger->log_event(
			'user_role_changed',
			'administrator' === $role ? 'warning' : 'info',
			'administrator' === $role ? __( 'Administrator access granted', 'site-assurance' ) : __( 'User role changed', 'site-assurance' ),
			sprintf(
				/* translators: 1: username, 2: previous roles, 3: new role. */
				__( '%1$s changed from %2$s to %3$s.', 'site-assurance' ),
				$user->user_login,
				$old_roles ? implode( ', ', $old_roles ) : __( 'no role', 'site-assurance' ),
				$role ? $role : __( 'no role', 'site-assurance' )
			),
			array(
				'area'        => 'users',
				'target_user' => absint( $user_id ),
				'old_roles'   => $old_roles,
				'new_role'    => $role,
			)
		);
	}

	/**
	 * Track changes to a user's login email.
	 *
	 * @param int     $user_id User ID.
	 * @param WP_User $old_user_data Previous data.
	 * @param array   $userdata New data.
	 * @return void
	 */
	public function user_profile_updated( $user_id, $old_user_data, $userdata = array() ) {
		$user = get_userdata( $user_id );
		if ( ! $user || ! $old_user_data instanceof WP_User || $old_user_data->user_email === $user->user_email ) {
			return;
		}

		$this->logger->log_event(
			'user_email_changed',
			'warning',
			__( 'User email changed', 'site-assurance' ),
			sprintf(
				/* translators: %s: username. */
				__( 'The login email for %s was changed.', 'site-assurance' ),
				$user->user_login
			),
			array(
				'area'        => 'users',
				'target_user' => absint( $user_id ),
			)
		);
	}

	/**
	 * Track Contact Form 7 creation and updates.
	 *
	 * @param int     $post_id Form ID.
	 * @param WP_Post $post Form post.
	 * @param bool    $update Whether this is an update.
	 * @return void
	 */
	public function cf7_form_saved( $post_id, $post, $update ) {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || isset( $this->seen_form_saves[ $post_id ] ) ) {
			return;
		}
		$this->seen_form_saves[ $post_id ] = true;

		$title = get_the_title( $post_id ) ? get_the_title( $post_id ) : sprintf( /* translators: %d: record ID. */ __( 'Form #%d', 'site-assurance' ), absint( $post_id ) );

		$this->logger->log_event(
			$update ? 'form_updated' : 'form_created',
			'info',
			$update ? __( 'Contact form updated', 'site-assurance' ) : __( 'Contact form created', 'site-assurance' ),
			sprintf(
				/* translators: %s: form title. */
				$update ? __( '%s configuration was saved.', 'site-assurance' ) : __( '%s was created.', 'site-assurance' ),
				$title
			),
			array(
				'area'       => 'forms',
				'form_id'    => absint( $post_id ),
				'form_title' => sanitize_text_field( $title ),
			)
		);
	}


	/**
	 * Record a critical event when a monitored page is moved to the Trash.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $previous_status Previous status.
	 * @return void
	 */
	public function critical_page_trashed( $post_id, $previous_status = '' ) {
		$post = get_post( $post_id );
		$page = $this->find_monitored_critical_page( $post );
		if ( ! $page ) {
			return;
		}

		$this->logger->log_event(
			'critical_page_trashed',
			'critical',
			__( 'Critical page moved to Trash', 'site-assurance' ),
			sprintf(
				/* translators: %s: critical page label. */
				__( '%s is monitored as a critical page and was moved to the Trash.', 'site-assurance' ),
				$page['label']
			),
			array(
				'area'            => 'pages',
				'post_id'         => absint( $post_id ),
				'url'             => $page['url'],
				'previous_status' => sanitize_key( $previous_status ),
			),
			SiteAssure_Utils::fingerprint( array( 'critical_page_trashed', absint( $post_id ) ) )
		);
	}

	/**
	 * Track Contact Form 7 deletion before WordPress removes the record.
	 *
	 * @param int          $post_id Post ID.
	 * @param WP_Post|null $post Post object.
	 * @return void
	 */
	public function before_post_deleted( $post_id, $post = null ) {
		if ( ! $post instanceof WP_Post ) {
			$post = get_post( $post_id );
		}

		if ( ! $post ) {
			return;
		}

		$critical_page = $this->find_monitored_critical_page( $post );
		if ( $critical_page ) {
			$this->logger->log_event(
				'critical_page_deleted',
				'critical',
				__( 'Critical page permanently deleted', 'site-assurance' ),
				sprintf(
					/* translators: %s: critical page label. */
					__( '%s is monitored as a critical page and was permanently deleted.', 'site-assurance' ),
					$critical_page['label']
				),
				array(
					'area'    => 'pages',
					'post_id' => absint( $post_id ),
					'url'     => $critical_page['url'],
				),
				SiteAssure_Utils::fingerprint( array( 'critical_page_deleted', absint( $post_id ) ) )
			);
		}

		if ( 'wpcf7_contact_form' !== $post->post_type ) {
			return;
		}

		$title   = get_the_title( $post ) ? get_the_title( $post ) : sprintf( /* translators: %d: record ID. */ __( 'Form #%d', 'site-assurance' ), absint( $post_id ) );
		$tracked = class_exists( 'SiteAssure_Form_Auditor' ) && isset( siteassure()->form_auditor )
			? siteassure()->form_auditor->is_cf7_form_tracked( $post_id )
			: false;

		$this->logger->log_event(
			'form_deleted',
			$tracked ? 'critical' : 'info',
			$tracked ? __( 'Monitored contact form deleted', 'site-assurance' ) : __( 'Contact form deleted', 'site-assurance' ),
			sprintf(
				/* translators: %s: form title. */
				$tracked ? __( '%s was selected for monitoring and was removed.', 'site-assurance' ) : __( '%s was removed.', 'site-assurance' ),
				$title
			),
			array(
				'area'       => 'forms',
				'form_id'    => absint( $post_id ),
				'form_title' => sanitize_text_field( $title ),
				'tracked'    => $tracked,
			)
		);
	}

	/**
	 * Match a WordPress post against the configured critical-page baseline.
	 *
	 * @param WP_Post|null $post Post object.
	 * @return array|null
	 */
	private function find_monitored_critical_page( $post ) {
		if ( ! $post instanceof WP_Post ) {
			return null;
		}

		$settings  = SiteAssure_Utils::get_settings();
		$permalink = get_permalink( $post );
		$normalize = static function( $url ) {
			return untrailingslashit( strtolower( (string) $url ) );
		};

		foreach ( (array) $settings['critical_pages'] as $page ) {
			$post_id = isset( $page['post_id'] ) ? absint( $page['post_id'] ) : 0;
			$url     = isset( $page['url'] ) ? SiteAssure_Utils::sanitize_monitor_url( $page['url'] ) : '';
			if ( $post_id === absint( $post->ID ) || ( $url && $permalink && $normalize( $url ) === $normalize( $permalink ) ) ) {
				return array(
					'label' => ! empty( $page['label'] ) ? sanitize_text_field( $page['label'] ) : get_the_title( $post ),
					'url'   => $url ? $url : $permalink,
				);
			}
		}

		return null;
	}

	/**
	 * Capture a fatal PHP error observed by WordPress.
	 *
	 * @return void
	 */
	public function capture_fatal_error() {
		$error       = error_get_last();
		$fatal_types = array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR );

		if ( ! is_array( $error ) || ! in_array( $error['type'], $fatal_types, true ) ) {
			return;
		}

		$file   = isset( $error['file'] ) ? wp_normalize_path( $error['file'] ) : '';
		$plugin = $this->plugin_from_path( $file );
		$title  = $plugin
			? sprintf(
				/* translators: %s: plugin name. */
				__( 'Fatal error in %s', 'site-assurance' ),
				$this->plugin_name( $plugin )
			)
			: __( 'Fatal PHP error detected', 'site-assurance' );

		$fingerprint = SiteAssure_Utils::fingerprint(
			array(
				'fatal',
				$file,
				isset( $error['line'] ) ? $error['line'] : 0,
				isset( $error['message'] ) ? $error['message'] : '',
			)
		);

		$message = isset( $error['message'] ) ? wp_strip_all_tags( $error['message'] ) : __( 'An unknown fatal error occurred.', 'site-assurance' );
		$protected = $plugin ? $this->capabilities->is_protected_plugin( $plugin ) : false;
		$signature = SiteAssure_Utils::fingerprint( array( $file, isset( $error['line'] ) ? $error['line'] : 0,
			preg_split( '/\s+Stack trace:/i', $message, 2 )[0] ) );
		$confirmation = class_exists( 'SiteAssure_Fatal_Impact' ) ? SiteAssure_Fatal_Impact::capture( $signature, null, null, null, array( 'fingerprint' => $fingerprint, 'title' => $title, 'message' => $message, 'context' => array( 'file' => $file, 'line' => absint( $error['line'] ?? 0 ) ) ) ) : ( class_exists( 'SiteAssure_Fatal_Assurance' ) ? SiteAssure_Fatal_Assurance::capture( $signature ) : array() );

		$recorded = $this->logger->log_event(
			'fatal_error',
			'critical',
			$title,
			$message,
			array_merge( $confirmation, array(
				'area'      => $protected ? 'capabilities' : ( $plugin ? 'plugins' : 'core' ),
				'file'      => $file,
				'line'      => isset( $error['line'] ) ? absint( $error['line'] ) : 0,
				'plugin'    => $plugin,
				'protected' => $protected,
				'actor'     => array(
					'type'    => 'system',
					'user_id' => 0,
					'name'    => __( 'System', 'site-assurance' ),
				),
			) ),
			$fingerprint
		);

		if ( class_exists( 'SiteAssure_Fatal_Impact' ) ) {
			if ( ! wp_next_scheduled( 'siteassure_fatal_impact_report' ) ) { wp_schedule_single_event( time() + 5, 'siteassure_fatal_impact_report' ); }
			return;
		}
		// Update-associated occurrences are delivered only after confirmation.
		if ( $confirmation && false !== $recorded ) { return; }
		$this->notifier->queue_immediate_alert(
			$protected ? __( 'Fatal error affected a protected plugin', 'site-assurance' ) : __( 'Fatal PHP error detected', 'site-assurance' ),
			array(
				array(
					'status'  => 'critical',
					'title'   => $title,
					'message' => $message,
				),
			),
			$protected ? 'protected_fatal_error' : 'fatal_error'
		);
	}

	/**
	 * Build readable upgrade title and message.
	 *
	 * @param string $type Upgrade type.
	 * @param string $action Upgrade action.
	 * @param array  $items Item names.
	 * @return array
	 */
	private function upgrade_copy( $type, $action, $items ) {
		$verb = 'install' === $action ? __( 'installed', 'site-assurance' ) : __( 'updated', 'site-assurance' );

		if ( 'plugin' === $type ) {
			if ( count( $items ) > 1 ) {
				$title = 'install' === $action
					? sprintf( /* translators: %d: plugin count. */ _n( '%d plugin installed', '%d plugins installed', count( $items ), 'site-assurance' ), count( $items ) )
					: sprintf( /* translators: %d: plugin count. */ _n( '%d plugin updated', '%d plugins updated', count( $items ), 'site-assurance' ), count( $items ) );
			} else {
				$title = 'install' === $action ? __( 'Plugin installed', 'site-assurance' ) : __( 'Plugin updated', 'site-assurance' );
			}
		} elseif ( 'theme' === $type ) {
			if ( count( $items ) > 1 ) {
				$title = 'install' === $action
					? sprintf( /* translators: %d: theme count. */ _n( '%d theme installed', '%d themes installed', count( $items ), 'site-assurance' ), count( $items ) )
					: sprintf( /* translators: %d: theme count. */ _n( '%d theme updated', '%d themes updated', count( $items ), 'site-assurance' ), count( $items ) );
			} else {
				$title = 'install' === $action ? __( 'Theme installed', 'site-assurance' ) : __( 'Theme updated', 'site-assurance' );
			}
		} elseif ( 'core' === $type ) {
			$title = __( 'WordPress core updated', 'site-assurance' );
		} elseif ( 'translation' === $type ) {
			$title = __( 'Translations updated', 'site-assurance' );
		} else {
			$title = __( 'WordPress update operation completed', 'site-assurance' );
		}

		$message = $items
			? sprintf(
				/* translators: 1: item list, 2: action verb. */
				__( '%1$s %2$s successfully.', 'site-assurance' ),
				implode( ', ', array_map( 'sanitize_text_field', $items ) ),
				$verb
			)
			: __( 'WordPress completed the operation.', 'site-assurance' );

		return array( $title, $message );
	}

	/**
	 * Extract a readable destination name from an upgrader result.
	 *
	 * @param WP_Upgrader $upgrader Upgrader.
	 * @return string
	 */
	private function upgrader_destination_name( $upgrader ) {
		$candidates = array();

		if ( is_object( $upgrader ) && isset( $upgrader->result ) && is_array( $upgrader->result ) ) {
			$candidates[] = isset( $upgrader->result['destination_name'] ) ? $upgrader->result['destination_name'] : '';
			$candidates[] = isset( $upgrader->result['destination'] ) ? basename( wp_normalize_path( $upgrader->result['destination'] ) ) : '';
		}

		if ( is_object( $upgrader ) && isset( $upgrader->skin ) && is_object( $upgrader->skin ) && isset( $upgrader->skin->result ) && is_array( $upgrader->skin->result ) ) {
			$candidates[] = isset( $upgrader->skin->result['destination_name'] ) ? $upgrader->skin->result['destination_name'] : '';
		}

		foreach ( $candidates as $candidate ) {
			$candidate = sanitize_text_field( $candidate );
			if ( $candidate ) {
				return $candidate;
			}
		}

		return '';
	}

	/**
	 * Get a plugin's readable name.
	 *
	 * @param string $plugin Plugin basename.
	 * @return string
	 */
	private function plugin_name( $plugin ) {
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$file = WP_PLUGIN_DIR . '/' . ltrim( $plugin, '/' );

		if ( file_exists( $file ) ) {
			$data = get_plugin_data( $file, false, false );
			if ( ! empty( $data['Name'] ) ) {
				return $data['Name'];
			}
		}

		return sanitize_text_field( dirname( $plugin ) !== '.' ? dirname( $plugin ) : basename( $plugin, '.php' ) );
	}

	/**
	 * Get a theme's readable name.
	 *
	 * @param string $stylesheet Theme stylesheet.
	 * @return string
	 */
	private function theme_name( $stylesheet ) {
		$theme = wp_get_theme( sanitize_key( $stylesheet ) );
		return $theme->exists() && $theme->get( 'Name' ) ? $theme->get( 'Name' ) : sanitize_text_field( $stylesheet );
	}

	/**
	 * Determine whether a plugin is business-critical.
	 *
	 * @param string $plugin Plugin basename.
	 * @return bool
	 */
	private function is_business_critical_plugin( $plugin ) {
		$critical = array(
			'woocommerce/woocommerce.php',
			'contact-form-7/wp-contact-form-7.php',
			'ninja-forms/ninja-forms.php',
		);

		if ( in_array( $plugin, $critical, true ) ) {
			return true;
		}

		$gateway_state = get_option( 'siteassure_last_gateway_state', array() );
		$settings      = SiteAssure_Utils::get_settings();
		$expected      = isset( $settings['expected_gateways'] ) ? (array) $settings['expected_gateways'] : array();

		foreach ( (array) $gateway_state as $gateway ) {
			if (
				! empty( $gateway['plugin'] )
				&& $plugin === $gateway['plugin']
				&& in_array( $gateway['id'], $expected, true )
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Map a PHP file path to a plugin basename.
	 *
	 * @param string $file File path.
	 * @return string
	 */
	private function plugin_from_path( $file ) {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$plugins_dir = trailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) );

		if ( 0 !== strpos( $file, $plugins_dir ) ) {
			return '';
		}

		$relative = ltrim( substr( $file, strlen( $plugins_dir ) ), '/' );
		$parts    = explode( '/', $relative );

		if ( count( $parts ) > 1 ) {
			$directory = $parts[0];
			$plugins   = get_plugins( '/' . $directory );
			if ( $plugins ) {
				$main_file = array_key_first( $plugins );
				return $directory . '/' . $main_file;
			}
		}

		return $relative;
	}
}
