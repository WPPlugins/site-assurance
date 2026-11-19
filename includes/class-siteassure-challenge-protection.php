<?php
/**
 * Browser challenge protection discovery and compatibility reporting.
 *
 * @package SiteAssure
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SiteAssure_Challenge_Protection {

	/** Only specific findings on selected forms affect monitoring health. */
	public static function monitoring_assessment( $challenge_inventory, $challenge_summary ) {
		$detected_challenge = $challenge_summary['primary'] ?? null;
		$challenge_forms = array();
		foreach ( $challenge_inventory as $form ) {
			if ( empty( $form['tracked'] ) || empty( $form['challenge'] ) || ! is_array( $form['challenge'] ) ) {
				continue;
			}
			$runtime = isset( $form['runtime'] ) && is_array( $form['runtime'] ) ? $form['runtime'] : array();
			$config_status = isset( $form['challenge']['status'] ) ? sanitize_key( $form['challenge']['status'] ) : 'neutral';
			$frontend_status = isset( $runtime['challenge_frontend_status'] ) ? sanitize_key( $runtime['challenge_frontend_status'] ) : 'unknown';
			if ( in_array( $config_status, array( 'warning', 'critical' ), true ) || in_array( $frontend_status, array( 'warning', 'critical' ), true ) ) {
				$challenge_forms[] = array(
					'name'    => sanitize_text_field( $form['title'] ),
					'key'     => sanitize_text_field( $form['key'] ),
					'url'     => SiteAssure_Utils::sanitize_form_monitor_url( $form['last_known_url'] ?? '' ),
					'status'  => in_array( $config_status, array( 'warning', 'critical' ), true ) ? $config_status : $frontend_status,
					'label'   => sanitize_text_field( isset( $form['challenge']['label'] ) ? $form['challenge']['label'] : __( 'Challenge protection', 'site-assurance' ) ),
					'message' => sanitize_text_field( in_array( $config_status, array( 'warning', 'critical' ), true ) ? $form['challenge']['message'] : ( isset( $runtime['challenge_frontend_message'] ) ? $runtime['challenge_frontend_message'] : '' ) ),
				);
			}
		}

		$tracked_count = count( array_filter( $challenge_inventory, static function ( $form ) { return ! empty( $form['tracked'] ); } ) );
		$integration_details = array();
		foreach ( (array) ( $challenge_summary['integrations'] ?? array() ) as $integration ) {
			$integration_details[] = array(
				'id' => sanitize_key( $integration['id'] ?? '' ), 'name' => sanitize_text_field( $integration['name'] ?? '' ),
				'configured' => ! empty( $integration['configured'] ), 'status' => sanitize_key( $integration['tone'] ?? 'info' ),
				'scope' => sanitize_text_field( $integration['providers'] ?? '' ),
				'message' => SiteAssure_Utils::sanitize_monitoring_diagnostic( $integration['message'] ?? '' ),
			);
		}
		$details = array( 'scope' => $challenge_forms ? 'forms' : 'website', 'tracked_form_count' => $tracked_count,
			'forms' => $challenge_forms, 'challenge' => $challenge_forms, 'integrations' => $integration_details );
		$challenge_tone = $challenge_forms ? 'warning' : 'info';
		if ( $challenge_forms ) {
			$reasons = array_unique( array_filter( wp_list_pluck( $challenge_forms, 'message' ) ) );
			$challenge_message = sprintf( /* translators: %d: monitored forms needing review. */ _n( '%d tracked form needs CAPTCHA protection review.', '%d tracked forms need CAPTCHA protection review.', count( $challenge_forms ), 'site-assurance' ), count( $challenge_forms ) ) . ' ' . implode( ' ', array_slice( $reasons, 0, 3 ) );
		} elseif ( ! $tracked_count ) {
			$challenge_message = __( 'No forms are selected for monitoring. Detected CAPTCHA integrations are listed for information only; their presence does not establish a conflict.', 'site-assurance' );
		} else {
			$challenge_message = $detected_challenge
				? __( 'CAPTCHA integrations were detected. No configuration or rendering issue was identified for the tracked forms.', 'site-assurance' )
				: __( 'No supported CAPTCHA integration was detected on the tracked forms. This is informational because other anti-spam protection may be active.', 'site-assurance' );
		}
		return array( 'tone' => $challenge_tone, 'message' => $challenge_message, 'details' => $details );
	}

	/**
	 * Cached Really Simple CAPTCHA usage check.
	 *
	 * @var bool|null
	 */
	private $really_simple_captcha_used = null;

	/**
	 * Cached Contact Form 7 token searches.
	 *
	 * @var array
	 */
	private $cf7_token_usage = array();

	/**
	 * Return detected sitewide challenge integrations.
	 *
	 * The registry reports configuration and scope only. SiteAssure never
	 * attempts to solve or permanently bypass a production browser challenge.
	 *
	 * @return array
	 */
	public function get_integrations() {
		$integrations = array();

		$simple_turnstile = $this->simple_turnstile_integration();
		if ( $simple_turnstile['active'] && ! empty( $simple_turnstile['relevant'] ) ) {
			$integrations[] = $simple_turnstile;
		}

		$bestwebsoft = $this->bestwebsoft_recaptcha_integration();
		if ( $bestwebsoft['active'] ) {
			$integrations[] = $bestwebsoft;
		}

		$really_simple = $this->really_simple_captcha_integration();
		if ( $really_simple['active'] && ! empty( $really_simple['used'] ) ) {
			$integrations[] = $really_simple;
		}

		foreach ( $this->native_integrations() as $integration ) {
			if ( $integration['active'] ) {
				$integrations[] = $integration;
			}
		}

		return $integrations;
	}

	/**
	 * Return a compact sitewide summary for the Forms page and scanner.
	 *
	 * @return array
	 */
	public function get_summary( $forms = array() ) {
		$integrations = $this->get_integrations();
		$derived      = array();
		foreach ( (array) $forms as $form ) {
			if ( empty( $form['challenge']['protected'] ) || empty( $form['challenge']['integrations'] ) ) {
				continue;
			}
			foreach ( (array) $form['challenge']['integrations'] as $protection ) {
				$name     = isset( $protection['label'] ) ? sanitize_text_field( $protection['label'] ) : __( 'Challenge protection', 'site-assurance' );
				$provider = isset( $protection['provider'] ) ? sanitize_text_field( $protection['provider'] ) : '';
				$tone     = isset( $protection['tone'] ) ? sanitize_key( $protection['tone'] ) : 'info';
				$key      = sanitize_key( $name . '-' . $provider );
				if ( isset( $derived[ $key ] ) ) {
					if ( in_array( $tone, array( 'warning', 'critical' ), true ) ) {
						$derived[ $key ]['tone']       = $tone;
						$derived[ $key ]['configured'] = false;
						$derived[ $key ]['status']     = __( 'Needs review', 'site-assurance' );
					}
					continue;
				}
				$derived[ $key ] = array(
					'id'         => 'form-' . $key,
					'name'       => $name,
					'active'     => true,
					'configured' => ! in_array( $tone, array( 'warning', 'critical' ), true ),
					'status'     => in_array( $tone, array( 'warning', 'critical' ), true ) ? __( 'Needs review', 'site-assurance' ) : __( 'Detected', 'site-assurance' ),
					'tone'       => $tone,
					'providers'  => $provider,
					'message'    => isset( $protection['message'] ) ? sanitize_text_field( $protection['message'] ) : __( 'Challenge protection was detected in a saved form.', 'site-assurance' ),
				);
			}
		}

		/* Merge form-derived evidence into the site summary without counting the same technology once per form. */
		$represented = array();
		foreach ( $integrations as $index => $integration ) {
			$represented[ sanitize_key( $integration['name'] ) ] = $index;
		}
		foreach ( $derived as $integration ) {
			$name_key = sanitize_key( $integration['name'] );
			if ( ! isset( $represented[ $name_key ] ) ) {
				$represented[ $name_key ] = count( $integrations );
				$integrations[] = $integration;
				continue;
			}
			$index = $represented[ $name_key ];
			if ( ! empty( $integration['providers'] ) && false === strpos( (string) $integrations[ $index ]['providers'], (string) $integration['providers'] ) ) {
				$integrations[ $index ]['providers'] .= ', ' . $integration['providers'];
			}
			if ( in_array( $integration['tone'], array( 'warning', 'critical' ), true ) ) {
				$integrations[ $index ]['tone']       = $integration['tone'];
				$integrations[ $index ]['configured'] = false;
				$integrations[ $index ]['status']     = __( 'Needs review', 'site-assurance' );
				$integrations[ $index ]['message']    = $integration['message'];
			}
		}
		$active       = count( $integrations );
		$warnings     = 0;
		$names        = array();
		foreach ( $integrations as $integration ) {
			$names[] = $integration['name'];
			if ( in_array( $integration['tone'], array( 'warning', 'critical' ), true ) ) {
				++$warnings;
			}
		}

		$primary = null;
		if ( 1 === $active ) {
			$primary = $integrations[0];
		} elseif ( $active > 1 ) {
			$unique_names = array_values( array_unique( $names ) );
			$same_type    = 1 === count( $unique_names );
			$primary      = array(
				'id'         => $same_type ? sanitize_key( $unique_names[0] ) : 'multiple',
				'name'       => $same_type ? $unique_names[0] : __( 'Multiple CAPTCHA integrations', 'site-assurance' ),
				'status'     => $warnings ? __( 'Review setup', 'site-assurance' ) : __( 'Detected', 'site-assurance' ),
				'tone'       => $warnings ? 'warning' : 'info',
				'providers'  => implode( ', ', $unique_names ),
				'message'    => $same_type
					? __( 'This challenge technology was detected through more than one form-provider integration. SiteAssure evaluates duplicate protection on each tracked form.', 'site-assurance' )
					: __( 'More than one browser-challenge technology is active. SiteAssure checks each tracked form for duplicate protection before treating this as a problem.', 'site-assurance' ),
				'configured' => 0 === $warnings,
			);
		}

		return array(
			'active'       => $active,
			'warnings'     => $warnings,
			'integrations' => $integrations,
			'primary'      => $primary,
		);
	}

	/**
	 * Return configuration status for one provider-qualified form.
	 *
	 * @param string     $provider Provider ID.
	 * @param int|string $form_id Form ID.
	 * @param mixed      $source Provider form configuration.
	 * @return array
	 */
	public function get_form_status( $provider, $form_id, $source = array() ) {
		$provider     = sanitize_key( $provider );
		$form_id      = in_array( $provider, array( 'elementor', 'divi' ), true ) ? sanitize_text_field( (string) $form_id ) : absint( $form_id );
		$protections  = array();
		$source_text  = strtolower( $this->flatten_value( $source ) );

		foreach ( $this->native_form_protections( $provider, $source, $source_text ) as $protection ) {
			$protections[] = $protection;
		}

		$simple = $this->simple_turnstile_integration();
		if ( $this->simple_turnstile_enabled_for_form( $provider, $form_id, $source_text ) ) {
			$simple_tone = empty( $simple['plugin_active'] ) ? 'critical' : ( $simple['configured'] ? 'pass' : 'warning' );
			$protections[] = $this->form_protection(
				'turnstile',
				'Cloudflare Turnstile',
				'Simple CAPTCHA with Cloudflare Turnstile',
				$simple_tone,
				empty( $simple['plugin_active'] )
					? __( 'This form is configured for the standalone Turnstile integration, but the integration plugin is not active.', 'site-assurance' )
					: ( $simple['configured'] ? __( 'The standalone Turnstile integration is enabled for this form provider and required keys were found.', 'site-assurance' ) : __( 'The standalone Turnstile integration appears enabled for this form provider, but its keys or setup test need review.', 'site-assurance' ) )
			);
		}

		$bestwebsoft = $this->bestwebsoft_recaptcha_integration();
		if ( $bestwebsoft['active'] && $this->bestwebsoft_enabled_for_provider( $provider ) ) {
			$protections[] = $this->form_protection(
				'recaptcha',
				'Google reCAPTCHA',
				'reCaptcha by BestWebSoft',
				! empty( $bestwebsoft['pro_active'] ) ? ( $bestwebsoft['configured'] ? 'info' : 'warning' ) : 'critical',
				! empty( $bestwebsoft['pro_active'] )
					? ( $bestwebsoft['configured'] ? __( 'BestWebSoft reCAPTCHA is enabled for this form provider. Frontend inspection confirms whether the challenge is rendered on the tracked form.', 'site-assurance' ) : __( 'BestWebSoft reCAPTCHA Pro is active, but its key or provider configuration needs review.', 'site-assurance' ) )
					: __( 'BestWebSoft form-provider settings remain enabled, but the Pro integration plugin is not active.', 'site-assurance' )
			);
		}

		$really_simple = $this->really_simple_captcha_integration();
		if ( 'cf7' === $provider && $this->cf7_uses_really_simple_captcha( $source_text ) ) {
			$has_image  = false !== strpos( $source_text, 'captchac' );
			$has_answer = false !== strpos( $source_text, 'captchar' );
			$rsc_tone   = ! $really_simple['active'] ? 'critical' : ( $has_image && $has_answer ? 'pass' : 'warning' );
			$rsc_message = ! $really_simple['active']
				? __( 'This Contact Form 7 form contains Really Simple CAPTCHA tags, but the required plugin is not active.', 'site-assurance' )
				: ( $has_image && $has_answer ? __( 'Contact Form 7 CAPTCHA image and answer tags were found in this form.', 'site-assurance' ) : __( 'This Contact Form 7 form contains an incomplete Really Simple CAPTCHA tag pair.', 'site-assurance' ) );
			$protections[] = $this->form_protection( 'image-captcha', 'Really Simple CAPTCHA', 'Really Simple CAPTCHA', $rsc_tone, $rsc_message );
		}

		$protections = $this->unique_protections( $protections );
		$duplicate   = $this->has_duplicate_protection( $protections );
		$technologies = array_values( array_unique( wp_list_pluck( $protections, 'technology' ) ) );

		if ( ! $protections ) {
			return array(
				'protected'        => false,
				'status'           => 'neutral',
				'label'            => __( 'None detected', 'site-assurance' ),
				'provider'         => '',
				'message'          => __( 'No supported browser challenge was detected for this form. This is informational; a separate anti-spam integration may still protect it.', 'site-assurance' ),
				'integrations'     => array(),
				'technologies'     => array(),
				'duplicate'        => false,
				'frontend_status'  => 'unknown',
				'frontend_message' => __( 'Frontend challenge presence has not been checked yet.', 'site-assurance' ),
			);
		}

		$tone = 'pass';
		foreach ( $protections as $protection ) {
			if ( 'critical' === $protection['tone'] ) {
				$tone = 'critical';
				break;
			}
			if ( 'warning' === $protection['tone'] ) {
				$tone = 'warning';
			} elseif ( 'info' === $protection['tone'] && 'pass' === $tone ) {
				$tone = 'info';
			}
		}
		if ( $duplicate ) {
			$tone = 'warning';
		}

		$labels    = array_values( array_unique( wp_list_pluck( $protections, 'label' ) ) );
		$providers = array_values( array_unique( wp_list_pluck( $protections, 'provider' ) ) );
		$message   = $duplicate
			? __( 'Potential duplicate challenge protection was detected for this form. Multiple integrations can load competing scripts or require more than one token.', 'site-assurance' )
			: ( 1 === count( $protections ) ? $protections[0]['message'] : __( 'More than one challenge technology is configured for this form. Review whether both are intentional.', 'site-assurance' ) );

		return array(
			'protected'        => true,
			'status'           => $tone,
			'label'            => implode( ' + ', $labels ),
			'provider'         => implode( ', ', $providers ),
			'message'          => $message,
			'integrations'     => $protections,
			'technologies'     => $technologies,
			'duplicate'        => $duplicate,
			'frontend_status'  => 'unknown',
			'frontend_message' => __( 'Frontend challenge presence has not been checked yet.', 'site-assurance' ),
		);
	}

	/**
	 * Inspect a public response for the configured challenge markers.
	 *
	 * This confirms scripts or fields are present in HTML; it does not execute the
	 * browser challenge or prove that a token can be obtained.
	 *
	 * @param array  $form Normalized form record.
	 * @param string $body Public response body.
	 * @return array
	 */
	public function inspect_frontend( $form, $body ) {
		$challenge = isset( $form['challenge'] ) && is_array( $form['challenge'] ) ? $form['challenge'] : array();
		if ( empty( $challenge['protected'] ) ) {
			return array(
				'status'  => 'neutral',
				'message' => __( 'No supported browser challenge is configured for this form.', 'site-assurance' ),
			);
		}
		if ( '' === (string) $body ) {
			return array(
				'status'  => 'unknown',
				'message' => __( 'The public response was unavailable, so challenge presence could not be checked.', 'site-assurance' ),
			);
		}

		$body = strtolower( (string) $body );
		$missing = array();
		foreach ( (array) $challenge['technologies'] as $technology ) {
			$found = false;
			if ( 'turnstile' === $technology ) {
				// Match the site's existing HTML only; this code fetches no challenge assets.
				$found = false !== strpos( $body, 'challenges.cloudflare.com/turnstile' ) || false !== strpos( $body, 'cf-turnstile' ) || false !== strpos( $body, 'cf-turnstile-response' ); // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent
			} elseif ( 'recaptcha' === $technology ) {
				$found = false !== strpos( $body, 'google.com/recaptcha' ) || false !== strpos( $body, 'g-recaptcha' ) || false !== strpos( $body, 'grecaptcha' ) || false !== strpos( $body, 'g-recaptcha-response' );
			} elseif ( 'hcaptcha' === $technology ) {
				// Inspect the site's existing HTML; no remote script is loaded here.
				$found = false !== strpos( $body, 'hcaptcha.com/1/api.js' ) || false !== strpos( $body, 'h-captcha' ) || false !== strpos( $body, 'h-captcha-response' ); // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent
			} elseif ( 'image-captcha' === $technology ) {
				$found = false !== strpos( $body, 'wpcf7-captchac' ) || false !== strpos( $body, 'wpcf7-captchar' ) || false !== strpos( $body, 'really-simple-captcha' );
			}
			if ( ! $found ) {
				$missing[] = $technology;
			}
		}

		if ( ! $missing ) {
			return array(
				'status'  => ! empty( $challenge['duplicate'] ) ? 'warning' : 'pass',
				'message' => ! empty( $challenge['duplicate'] )
					? __( 'Challenge markers were found on the public form, but potential duplicate protection still needs review.', 'site-assurance' )
					: __( 'The expected challenge script or form field was found in the public page response. Browser execution was not attempted.', 'site-assurance' ),
			);
		}

		return array(
			'status'  => 'warning',
			'message' => __( 'Challenge protection is configured, but its expected script or field was not found in the public form response. Caching, conditional loading, or a configuration problem may be involved.', 'site-assurance' ),
		);
	}

	/** @return array */
	private function native_integrations() {
		$integrations = array();

		if ( $this->cf7_service_active( 'recaptcha' ) ) {
			$integrations[] = $this->integration( 'cf7-recaptcha', 'Google reCAPTCHA', true, true, 'pass', __( 'Contact Form 7 native integration', 'site-assurance' ), __( 'Contact Form 7 reCAPTCHA settings were detected.', 'site-assurance' ) );
		}
		if ( $this->cf7_service_active( 'turnstile' ) ) {
			$integrations[] = $this->integration( 'cf7-turnstile', 'Cloudflare Turnstile', true, true, 'pass', __( 'Contact Form 7 native integration', 'site-assurance' ), __( 'Contact Form 7 Turnstile settings were detected.', 'site-assurance' ) );
		}

		$wpforms = $this->wpforms_challenge_settings();
		if ( ! empty( $wpforms['active'] ) ) {
			$labels = array(
				'recaptcha' => 'Google reCAPTCHA',
				'hcaptcha'  => 'hCaptcha',
				'turnstile' => 'Cloudflare Turnstile',
			);
			$provider = $wpforms['provider'];
			$label    = isset( $labels[ $provider ] ) ? $labels[ $provider ] : __( 'Challenge protection', 'site-assurance' );
			$integrations[] = $this->integration(
				'wpforms-' . $provider,
				$label,
				true,
				! empty( $wpforms['configured'] ),
				! empty( $wpforms['configured'] ) ? 'pass' : 'warning',
				__( 'WPForms native integration', 'site-assurance' ),
				! empty( $wpforms['configured'] )
					? sprintf( /* translators: %s: challenge or anti-spam provider name. */ __( '%s keys were detected in WPForms. SiteAssure checks whether the integration is enabled on each tracked form.', 'site-assurance' ), $label )
					: sprintf( /* translators: %s: challenge or anti-spam provider name. */ __( '%s is selected in WPForms, but its key configuration needs review.', 'site-assurance' ), $label )
			);
		}

		$gravity_recaptcha = $this->gravity_recaptcha_configuration();
		if ( ! empty( $gravity_recaptcha['configured'] ) ) {
			$integrations[] = $this->integration( 'gravity-recaptcha', $gravity_recaptcha['label'], true, true, 'info', __( 'Gravity Forms reCAPTCHA Add-On', 'site-assurance' ), __( 'The Gravity Forms reCAPTCHA Add-On settings were detected. SiteAssure checks the configured protection on each tracked form.', 'site-assurance' ) );
		}
		if ( $this->active_plugin_matches( array( 'gravityformsturnstile', 'gravity-forms-turnstile' ) ) ) {
			$integrations[] = $this->integration( 'gravity-turnstile', 'Cloudflare Turnstile', true, true, 'info', __( 'Gravity Forms Turnstile Add-On', 'site-assurance' ), __( 'The Gravity Forms Turnstile Add-On is active. Turnstile fields are evaluated per form.', 'site-assurance' ) );
		}
		return $integrations;
	}

	/** @param string $provider Provider. @param mixed $source Source. @param string $text Flattened source. @return array */
	private function native_form_protections( $provider, $source, $text ) {
		$protections = array();
		if ( 'cf7' === $provider ) {
			if ( $this->cf7_service_active( 'recaptcha' ) ) {
				$protections[] = $this->form_protection( 'recaptcha', 'Google reCAPTCHA v3', 'Contact Form 7', 'pass', __( 'Contact Form 7 native reCAPTCHA is configured sitewide.', 'site-assurance' ) );
			}
			if ( $this->cf7_service_active( 'turnstile' ) ) {
				$protections[] = $this->form_protection( 'turnstile', 'Cloudflare Turnstile', 'Contact Form 7', 'pass', __( 'Contact Form 7 native Turnstile is configured sitewide.', 'site-assurance' ) );
			}
		} elseif ( 'elementor' === $provider ) {
			if ( false !== strpos( $text, 'recaptcha' ) || false !== strpos( $text, 'g-recaptcha' ) ) { $protections[] = $this->form_protection( 'recaptcha', 'Google reCAPTCHA', 'Elementor Forms', 'pass', __( 'An Elementor Forms reCAPTCHA field was detected.', 'site-assurance' ) ); }
			if ( false !== strpos( $text, 'turnstile' ) || false !== strpos( $text, 'cf-turnstile' ) ) { $protections[] = $this->form_protection( 'turnstile', 'Cloudflare Turnstile', 'Elementor Forms', 'pass', __( 'An Elementor Forms Turnstile field was detected.', 'site-assurance' ) ); }
			if ( false !== strpos( $text, 'hcaptcha' ) ) { $protections[] = $this->form_protection( 'hcaptcha', 'hCaptcha', 'Elementor Forms', 'pass', __( 'An Elementor Forms hCaptcha field was detected.', 'site-assurance' ) ); }
		} elseif ( 'divi' === $provider ) {
			$settings      = $this->array_value( $source, 'captcha', array() );
			$settings      = is_array( $settings ) ? $settings : array();
			$spam_enabled  = 'on' === ( isset( $settings['enabled'] ) ? $settings['enabled'] : ( isset( $settings['spam'] ) ? $settings['spam'] : 'off' ) );
			$basic_enabled = 'on' === ( isset( $settings['useBasicCaptcha'] ) ? $settings['useBasicCaptcha'] : ( isset( $settings['captcha'] ) ? $settings['captcha'] : 'on' ) );
			if ( $spam_enabled ) {
				$spam_provider = sanitize_key( isset( $settings['provider'] ) ? $settings['provider'] : 'recaptcha' );
				$labels        = array( 'recaptcha' => 'Google reCAPTCHA', 'turnstile' => 'Cloudflare Turnstile', 'hcaptcha' => 'hCaptcha' );
				$label         = isset( $labels[ $spam_provider ] ) ? $labels[ $spam_provider ] : __( 'Spam protection service', 'site-assurance' );
				$protections[] = $this->form_protection( $spam_provider ? $spam_provider : 'spam-service', $label, 'Divi Contact Forms', 'pass', sprintf( /* translators: %s: challenge or anti-spam provider name. */ __( '%s is enabled in this Divi contact form.', 'site-assurance' ), $label ) );
			} elseif ( $basic_enabled ) {
				$protections[] = $this->form_protection( 'basic-captcha', 'Divi basic CAPTCHA', 'Divi Contact Forms', 'pass', __( 'Divi basic CAPTCHA is enabled in this contact form.', 'site-assurance' ) );
			}
		} elseif ( 'wpforms' === $provider ) {
			$wpforms = $this->wpforms_challenge_settings();
			if ( ! empty( $wpforms['active'] ) && $this->wpforms_form_challenge_enabled( $source, $wpforms['provider'] ) ) {
				$labels = array(
					'recaptcha' => 'Google reCAPTCHA',
					'hcaptcha'  => 'hCaptcha',
					'turnstile' => 'Cloudflare Turnstile',
				);
				$key   = $wpforms['provider'];
				$label = isset( $labels[ $key ] ) ? $labels[ $key ] : __( 'Challenge protection', 'site-assurance' );
				$protections[] = $this->form_protection(
					$key,
					$label,
					'WPForms',
					! empty( $wpforms['configured'] ) ? 'pass' : 'warning',
					! empty( $wpforms['configured'] )
						? sprintf( /* translators: %s: challenge or anti-spam provider name. */ __( '%s is enabled in this WPForms form.', 'site-assurance' ), $label )
						: sprintf( /* translators: %s: challenge or anti-spam provider name. */ __( '%s is enabled in this WPForms form, but its global key configuration needs review.', 'site-assurance' ), $label )
				);
			}
		} elseif ( 'gravityforms' === $provider ) {
			$protections = $this->gravity_form_protections( $source );
		} elseif ( 'formidable' === $provider ) {
			$fields = $this->array_value( $source, 'fields', array() );
			$has_captcha = false;
			foreach ( (array) $fields as $field ) {
				$type = strtolower( (string) $this->array_value( $field, 'type', '' ) );
				if ( 'captcha' === $type || false !== strpos( $type, 'captcha' ) ) {
					$has_captcha = true;
					break;
				}
			}
			if ( $has_captcha ) {
				$captcha = $this->formidable_captcha_settings();
				if ( ! $captcha['has_site_key'] ) {
					return $protections;
				}
				$protections[] = $this->form_protection(
					$captcha['technology'],
					$captcha['label'],
					'Formidable Forms',
					'pass',
					sprintf( /* translators: %s: challenge or anti-spam provider name. */ __( 'A Formidable Forms CAPTCHA field using %s was found in this form.', 'site-assurance' ), $captcha['label'] )
				);
			}
		}
		return $protections;
	}


	/** Return the active Formidable CAPTCHA provider and whether its public key exists. */
	private function formidable_captcha_settings() {
		$settings = null;
		if ( class_exists( 'FrmAppHelper' ) && is_callable( array( 'FrmAppHelper', 'get_settings' ) ) ) {
			try {
				$settings = FrmAppHelper::get_settings();
			} catch ( Throwable $exception ) {
				$settings = null;
			}
		}
		if ( ! $settings ) {
			$settings = get_option( 'frm_options', array() );
		}
		$get = static function ( $key, $default = '' ) use ( $settings ) {
			if ( is_object( $settings ) && isset( $settings->{$key} ) ) {
				return $settings->{$key};
			}
			return is_array( $settings ) && isset( $settings[ $key ] ) ? $settings[ $key ] : $default;
		};
		$labels = array( 'recaptcha' => 'Google reCAPTCHA', 'hcaptcha' => 'hCaptcha', 'turnstile' => 'Cloudflare Turnstile' );
		$active = sanitize_key( (string) $get( 'active_captcha', 'recaptcha' ) );
		$active = isset( $labels[ $active ] ) ? $active : 'recaptcha';
		$key_option = 'recaptcha' === $active ? 'pubkey' : $active . '_pubkey';
		$has_site_key = '' !== trim( (string) $get( $key_option, '' ) );
		if ( is_callable( array( 'FrmFieldCaptcha', 'should_show_captcha' ) ) ) {
			try {
				$has_site_key = (bool) FrmFieldCaptcha::should_show_captcha();
			} catch ( Throwable $exception ) {
				// Retain the saved settings when the rendering helper is unavailable.
			}
		}
		return array( 'technology' => $active, 'label' => $labels[ $active ], 'has_site_key' => $has_site_key );
	}

	/** @return array */
	private function simple_turnstile_integration() {
		$plugin_active = $this->active_plugin_matches( array( 'simple-cloudflare-turnstile/simple-cloudflare-turnstile.php', 'simple-cloudflare-turnstile' ) );
		$relevant      = $this->simple_turnstile_has_supported_form_scope();
		$site          = defined( 'CF_TURNSTILE_SITE_KEY' ) ? (string) CF_TURNSTILE_SITE_KEY : (string) get_option( 'cfturnstile_key', '' );
		$secret        = defined( 'CF_TURNSTILE_SECRET_KEY' ) ? (string) CF_TURNSTILE_SECRET_KEY : (string) get_option( 'cfturnstile_secret', '' );
		$tested        = (string) get_option( 'cfturnstile_tested', '' );
		$configured    = $plugin_active && $relevant && '' !== trim( $site ) && '' !== trim( $secret ) && 'yes' === strtolower( $tested );
		$result        = $this->integration(
			'simple-turnstile',
			'Cloudflare Turnstile',
			$plugin_active,
			$configured,
			! $plugin_active ? 'neutral' : ( ! $relevant ? 'neutral' : ( $configured ? 'pass' : 'warning' ) ),
			__( 'Contact Form 7, WPForms, Gravity Forms, and Elementor Forms when enabled', 'site-assurance' ),
			! $plugin_active
				? __( 'Simple CAPTCHA with Cloudflare Turnstile is not active.', 'site-assurance' )
				: ( ! $relevant ? __( 'The Turnstile plugin is active, but no supported contact-form provider is enabled in its settings.', 'site-assurance' ) : ( $configured ? __( 'Cloudflare Turnstile keys and the plugin setup test were detected.', 'site-assurance' ) : __( 'The Turnstile plugin is enabled for a supported form provider, but its keys or setup test need review.', 'site-assurance' ) ) )
		);
		$result['plugin_active'] = $plugin_active;
		$result['relevant']      = $relevant;
		return $result;
	}

	/** @return bool */
	private function simple_turnstile_has_supported_form_scope() {
		return $this->option_truthy( get_option( 'cfturnstile_cf7_all', '' ) )
			|| $this->option_truthy( get_option( 'cfturnstile_wpforms', '' ) )
			|| $this->option_truthy( get_option( 'cfturnstile_gravity', '' ) )
			|| $this->option_truthy( get_option( 'cfturnstile_elementor', '' ) )
			|| $this->has_cf7_form_token( array( 'cf7-simple-turnstile' ) );
	}

	/** @return array */
	private function bestwebsoft_recaptcha_integration() {
		$free_active = $this->active_plugin_matches( array( 'google-captcha/google-captcha.php' ) );
		$pro_active  = $this->active_plugin_matches( array( 'google-captcha-pro/google-captcha-pro.php', 'google-captcha-pro' ) );
		$options     = get_option( 'gglcptch_options', array() );
		$scope       = $this->bestwebsoft_any_form_provider_enabled( $options );

		/*
		 * The free plugin protects WordPress core forms. Its CF7, WPForms,
		 * Gravity Forms, Ninja Forms, and Formidable integrations are Pro
		 * features, so a free-only installation must not be presented as lead-
		 * form challenge protection.
		 */
		$active     = $pro_active || $scope;
		$configured = $pro_active && $scope && $this->option_has_key_material( $options );
		$tone       = ! $active ? 'neutral' : ( ! $pro_active && $scope ? 'critical' : ( $configured ? 'info' : 'warning' ) );
		$result     = $this->integration(
			'bestwebsoft-recaptcha',
			'Google reCAPTCHA',
			$active,
			$configured,
			$tone,
			__( 'Enabled Pro form-provider integrations', 'site-assurance' ),
			! $active
				? ( $free_active ? __( 'The free BestWebSoft plugin is active, but its third-party contact-form integrations require the Pro edition.', 'site-assurance' ) : __( 'reCaptcha by BestWebSoft is not active for supported contact-form providers.', 'site-assurance' ) )
				: ( ! $pro_active && $scope ? __( 'BestWebSoft contact-form integration settings remain enabled, but the required Pro plugin is not active.', 'site-assurance' ) : ( $configured ? __( 'BestWebSoft reCAPTCHA key material and a supported form-provider integration were detected. Frontend rendering is checked per form.', 'site-assurance' ) : __( 'BestWebSoft reCAPTCHA Pro is active, but its keys or supported form-provider settings need review.', 'site-assurance' ) ) )
		);
		$result['free_active'] = $free_active;
		$result['pro_active']  = $pro_active;
		return $result;
	}

	/** @return array */
	private function really_simple_captcha_integration() {
		$active = $this->active_plugin_matches( array( 'really-simple-captcha/really-simple-captcha.php', 'really-simple-captcha' ) );
		$used   = $this->has_really_simple_captcha_form();
		$result = $this->integration(
			'really-simple-captcha',
			'Really Simple CAPTCHA',
			$active,
			$used,
			! $active ? 'neutral' : ( $used ? 'info' : 'neutral' ),
			__( 'Contact Form 7 forms containing CAPTCHA tags', 'site-assurance' ),
			! $active
				? __( 'Really Simple CAPTCHA is not active.', 'site-assurance' )
				: ( $used ? __( 'Really Simple CAPTCHA tags were found in at least one Contact Form 7 form.', 'site-assurance' ) : __( 'The module is active, but no Contact Form 7 form using its CAPTCHA tags was found.', 'site-assurance' ) )
		);
		$result['used'] = $used;
		return $result;
	}

	/**
	 * Determine whether any saved Contact Form 7 form uses Really Simple CAPTCHA.
	 *
	 * @return bool
	 */
	private function has_really_simple_captcha_form() {
		if ( null === $this->really_simple_captcha_used ) {
			$this->really_simple_captcha_used = $this->has_cf7_form_token( array( 'captchac', 'captchar' ) );
		}
		return $this->really_simple_captcha_used;
	}

	/** @param array $tokens Tokens to find in saved CF7 form templates. @return bool */
	private function has_cf7_form_token( $tokens ) {
		$tokens    = array_values( array_filter( array_map( 'strtolower', (array) $tokens ) ) );
		$cache_key = md5( implode( '|', $tokens ) );
		if ( isset( $this->cf7_token_usage[ $cache_key ] ) ) {
			return $this->cf7_token_usage[ $cache_key ];
		}
		$this->cf7_token_usage[ $cache_key ] = false;
		if ( ! $tokens || ! function_exists( 'get_posts' ) ) {
			return false;
		}
		$forms = get_posts(
			array(
				'post_type'      => 'wpcf7_contact_form',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
			)
		);
		foreach ( (array) $forms as $form ) {
			$content = is_object( $form ) && isset( $form->post_content ) ? strtolower( (string) $form->post_content ) : '';
			foreach ( $tokens as $token ) {
				if ( false !== strpos( $content, $token ) ) {
					$this->cf7_token_usage[ $cache_key ] = true;
					break 2;
				}
			}
		}
		return $this->cf7_token_usage[ $cache_key ];
	}

	/** @param string $provider Provider. @param int|string $form_id ID. @param string $text Source text. @return bool */
	private function simple_turnstile_enabled_for_form( $provider, $form_id, $text ) {
		if ( 'cf7' === $provider ) {
			return $this->option_truthy( get_option( 'cfturnstile_cf7_all', '' ) ) || false !== strpos( $text, 'cf7-simple-turnstile' );
		}
		if ( 'elementor' === $provider ) {
			return $this->option_truthy( get_option( 'cfturnstile_elementor', '' ) ) || false !== strpos( $text, 'turnstile' ) || false !== strpos( $text, 'cf-turnstile' );
		}
		$key = 'wpforms' === $provider ? 'wpforms' : ( 'gravityforms' === $provider ? 'gravity' : '' );
		if ( ! $key || ! $this->option_truthy( get_option( 'cfturnstile_' . $key, '' ) ) ) {
			return false;
		}
		$disabled = $this->normalize_id_list( get_option( 'cfturnstile_' . $key . '_disable', array() ) );
		return ! in_array( absint( $form_id ), $disabled, true );
	}

	/** @param string $provider Provider. @param array $source Source. @return bool */
	private function bestwebsoft_enabled_for_provider( $provider ) {
		$options = get_option( 'gglcptch_options', array() );
		$aliases = $this->bestwebsoft_provider_aliases( $provider );
		return $aliases ? $this->option_key_truthy( $options, $aliases ) : false;
	}

	/** @param mixed $options BestWebSoft options. @return bool */
	private function bestwebsoft_any_form_provider_enabled( $options ) {
		foreach ( array( 'cf7', 'wpforms', 'gravityforms' ) as $provider ) {
			if ( $this->option_key_truthy( $options, $this->bestwebsoft_provider_aliases( $provider ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** @param string $provider Provider ID. @return array */
	private function bestwebsoft_provider_aliases( $provider ) {
		$aliases = array(
			'cf7'          => array( 'contact_form_7', 'contact-form-7', 'contact form 7', 'cf7', 'wpcf7' ),
			'wpforms'      => array( 'wpforms' ),
			'gravityforms' => array( 'gravity_forms', 'gravityforms', 'gravity-form', 'gravity form' ),
		);
		return isset( $aliases[ $provider ] ) ? $aliases[ $provider ] : array();
	}

	/** Read the official add-on settings without initializing its verification API. */
	private function gravity_recaptcha_configuration() {
		if ( ! function_exists( 'gf_recaptcha' ) ) {
			return array();
		}

		try {
			$addon = gf_recaptcha();
			if ( ! is_object( $addon ) || ! is_callable( array( $addon, 'get_plugin_settings' ) ) ) {
				return array();
			}
			$settings = $addon->get_plugin_settings();
			if ( ! is_array( $settings ) ) {
				return array();
			}
			$mode           = $settings['connection_type'] ?? 'classic';
			$manages_fields = is_callable( array( $addon, 'maybe_adjust_form_fields' ) );
			$checkbox       = false;
			if ( 'v2' === $mode ) {
				$label      = __( 'Google reCAPTCHA v2', 'site-assurance' );
				$configured = ! empty( $settings['site_key_v2'] ) && ! empty( $settings['secret_key_v2'] );
			} elseif ( 'enterprise' === $mode ) {
				$label      = __( 'Google reCAPTCHA Enterprise', 'site-assurance' );
				$checkbox   = is_callable( array( $addon, 'has_enterprise_checkbox_key' ) ) && $addon->has_enterprise_checkbox_key();
				$configured = ! empty( $settings['access_token'] ) && is_callable( array( $addon, 'enterprise_keys_configured' ) ) && $addon->enterprise_keys_configured();
			} else {
				$label      = __( 'Google reCAPTCHA v3', 'site-assurance' );
				$key_status = $settings['recaptcha_keys_status_v3'] ?? ( $manages_fields ? '0' : '1' );
				$configured = ! empty( $settings['site_key_v3'] ) && ! empty( $settings['secret_key_v3'] ) && '1' === (string) $key_status;
			}

			return array(
				'mode'                => $mode,
				'label'               => $label,
				'configured'          => $configured,
				'manages_fields'      => $manages_fields,
				'enterprise_checkbox' => $checkbox,
				'score_configured'    => 'v2' !== $mode && ! $checkbox && $configured,
				'enabled_by_default'  => '0' !== (string) ( $settings['global'] ?? '1' ),
			);
		} catch ( Throwable $error ) {
			// A partially loaded add-on cannot establish a second integration.
			return array();
		}
	}

	/** Report the challenge fields and score integration used by this form. */
	private function gravity_form_protections( $source ) {
		$protections = array();
		$recaptcha   = $this->gravity_recaptcha_configuration();
		foreach ( (array) $this->array_value( $source, 'fields', array() ) as $field ) {
			$field_type = strtolower( (string) $this->array_value( $field, 'type', '' ) );
			$type       = $field_type . ' ' . strtolower( (string) $this->array_value( $field, 'inputType', '' ) );
			$captcha    = $this->array_value( $field, 'captchaType', '' );
			$v2_field   = 'captcha' === $field_type && ( empty( $captcha ) || 'captcha' === $captcha );
			$checkbox   = 'recaptcha_checkbox' === $field_type;

			// The add-on removes saved fields for the other connection types before rendering.
			if ( ! empty( $recaptcha['manages_fields'] ) &&
				( ( $v2_field && 'v2' !== $recaptcha['mode'] ) || ( $checkbox && ! $recaptcha['enterprise_checkbox'] ) ) ) {
				continue;
			}
			if ( false !== strpos( $type, 'turnstile' ) ) {
				$protections[] = $this->form_protection( 'turnstile', 'Cloudflare Turnstile', 'Gravity Forms', 'pass', __( 'A Gravity Forms Turnstile field was found in this form.', 'site-assurance' ) );
			} elseif ( false !== strpos( $type, 'captcha' ) ) {
				$label = $checkbox ? __( 'Google reCAPTCHA Enterprise', 'site-assurance' ) : __( 'Google reCAPTCHA', 'site-assurance' );
				if ( $v2_field ) {
					$label = __( 'Google reCAPTCHA v2', 'site-assurance' );
				}
				$protections[] = $this->form_protection( 'recaptcha', $label, 'Gravity Forms', 'pass', __( 'A Gravity Forms reCAPTCHA field was found in this form.', 'site-assurance' ) );
			}
		}
		if ( ! empty( $recaptcha['score_configured'] ) && $this->gravity_recaptcha_enabled_for_form( $source, $recaptcha['enabled_by_default'] ) ) {
			$protections[] = $this->form_protection( 'recaptcha', $recaptcha['label'], 'Gravity Forms reCAPTCHA Add-On', 'info', __( 'Score-based reCAPTCHA is enabled for this Gravity Forms form.', 'site-assurance' ) );
		}
		return $protections;
	}

	/** Account for the current opt-in, the older opt-out and the site default. */
	private function gravity_recaptcha_enabled_for_form( $source, $enabled_by_default ) {
		$settings = $this->array_value( $source, 'gravityformsrecaptcha', array() );
		$enabled  = $this->array_value( $settings, 'enable-recaptchav3', null );
		if ( null !== $enabled ) {
			return '1' === (string) $enabled;
		}
		$disabled = $this->array_value( $settings, 'disable-recaptchav3', null );
		if ( null !== $disabled ) {
			return '1' !== (string) $disabled;
		}
		return $enabled_by_default && ! $this->option_key_truthy(
			$source,
			array( 'disable_recaptcha', 'disableRecaptcha', 'disable_recaptcha_v3', 'disable reCAPTCHA v3' )
		);
	}

	/** @param string $text Text. @return bool */
	private function cf7_uses_really_simple_captcha( $text ) {
		return false !== strpos( $text, '[captchac' ) || false !== strpos( $text, '[captchar' ) || ( false !== strpos( $text, 'captchac' ) && false !== strpos( $text, 'captchar' ) );
	}

	/** @param array $protections Protections. @return array */
	private function unique_protections( $protections ) {
		$unique = array();
		foreach ( $protections as $protection ) {
			$key = sanitize_key( $protection['technology'] . '-' . $protection['provider'] );
			$unique[ $key ] = $protection;
		}
		return array_values( $unique );
	}

	/** @param array $protections Protections. @return bool */
	private function has_duplicate_protection( $protections ) {
		$counts = array();
		foreach ( $protections as $protection ) {
			$technology = sanitize_key( $protection['technology'] );
			$counts[ $technology ] = isset( $counts[ $technology ] ) ? $counts[ $technology ] + 1 : 1;
		}
		foreach ( $counts as $count ) {
			if ( $count > 1 ) {
				return true;
			}
		}
		return count( $counts ) > 1;
	}

	/** @return array */
	private function integration( $id, $name, $active, $configured, $tone, $providers, $message ) {
		return array(
			'id'         => sanitize_key( $id ),
			'name'       => sanitize_text_field( $name ),
			'active'     => (bool) $active,
			'configured' => (bool) $configured,
			'status'     => ! $active ? __( 'Not active', 'site-assurance' ) : ( $configured ? __( 'Configured', 'site-assurance' ) : __( 'Needs setup', 'site-assurance' ) ),
			'tone'       => sanitize_key( $tone ),
			'providers'  => sanitize_text_field( $providers ),
			'message'    => sanitize_text_field( $message ),
		);
	}

	/** @return array */
	private function form_protection( $technology, $label, $provider, $tone, $message ) {
		return array(
			'technology' => sanitize_key( $technology ),
			'label'      => sanitize_text_field( $label ),
			'provider'   => sanitize_text_field( $provider ),
			'tone'       => sanitize_key( $tone ),
			'message'    => sanitize_text_field( $message ),
		);
	}

	/** @param mixed $value Value. @return string */
	private function flatten_value( $value ) {
		if ( is_scalar( $value ) || null === $value ) {
			return (string) $value;
		}
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		$parts = array();
		foreach ( (array) $value as $key => $item ) {
			$parts[] = (string) $key;
			$parts[] = $this->flatten_value( $item );
		}
		return implode( ' ', $parts );
	}


	/** @param string $service Contact Form 7 service ID. @return bool */
	private function cf7_service_active( $service ) {
		$class = 'recaptcha' === $service ? 'WPCF7_RECAPTCHA' : 'WPCF7_Turnstile';
		if ( class_exists( $class ) && is_callable( array( $class, 'get_instance' ) ) ) {
			try {
				$instance = call_user_func( array( $class, 'get_instance' ) );
				if ( is_object( $instance ) && method_exists( $instance, 'is_active' ) ) {
					return (bool) $instance->is_active();
				}
			} catch ( Throwable $error ) {
				// Fall back to stored service data below.
			}
		}
		if ( class_exists( 'WPCF7' ) && is_callable( array( 'WPCF7', 'get_option' ) ) ) {
			$data = WPCF7::get_option( $service );
			return is_array( $data ) && ! empty( $data );
		}
		return false;
	}

	/**
	 * Return the selected WPForms CAPTCHA provider and key health.
	 *
	 * WPForms stores CAPTCHA settings globally but enables the selected provider
	 * separately on each form.
	 *
	 * @return array
	 */
	private function wpforms_challenge_settings() {
		$result = array(
			'active'     => false,
			'provider'   => '',
			'configured' => false,
		);
		if ( ! $this->active_plugin_matches( array( 'wpforms-lite/wpforms.php', 'wpforms/wpforms.php' ) ) ) {
			return $result;
		}

		$settings = get_option( 'wpforms_settings', array() );
		if ( ! is_array( $settings ) ) {
			return $result;
		}
		$provider = isset( $settings['captcha-provider'] ) ? sanitize_key( $settings['captcha-provider'] ) : '';
		if ( ! in_array( $provider, array( 'recaptcha', 'hcaptcha', 'turnstile' ), true ) ) {
			$provider = '';
		}

		$candidates = $provider ? array( $provider ) : array( 'recaptcha', 'hcaptcha', 'turnstile' );
		foreach ( $candidates as $candidate ) {
			$site = $this->first_nonempty_setting(
				$settings,
				array( $candidate . '-site-key', $candidate . '_site_key', $candidate . '-public-key', $candidate . '_public_key' )
			);
			$secret = $this->first_nonempty_setting(
				$settings,
				array( $candidate . '-secret-key', $candidate . '_secret_key', $candidate . '-private-key', $candidate . '_private_key' )
			);
			if ( '' === $site && '' === $secret ) {
				continue;
			}
			$result['active']     = true;
			$result['provider']   = $candidate;
			$result['configured'] = '' !== $site && '' !== $secret;
			break;
		}
		return $result;
	}

	/** @param mixed $source WPForms form data. @param string $provider Provider. @return bool */
	private function wpforms_form_challenge_enabled( $source, $provider ) {
		$settings = $this->array_value( $source, 'settings', array() );
		if ( ! is_array( $settings ) && ! is_object( $settings ) ) {
			return false;
		}
		foreach ( array( $provider, 'recaptcha', 'captcha' ) as $key ) {
			$value = $this->array_value( $settings, $key, null );
			if ( null !== $value && $this->option_truthy( $value ) ) {
				return true;
			}
		}
		return false;
	}

	/** @param array $settings Settings. @param array $keys Keys. @return string */
	private function first_nonempty_setting( $settings, $keys ) {
		foreach ( $keys as $key ) {
			if ( isset( $settings[ $key ] ) && is_scalar( $settings[ $key ] ) && '' !== trim( (string) $settings[ $key ] ) ) {
				return trim( (string) $settings[ $key ] );
			}
		}
		return '';
	}

	/**
	 * Find a truthy option whose key identifies one of the requested scopes.
	 *
	 * @param mixed $value Option tree.
	 * @param array $aliases Key aliases.
	 * @return bool
	 */
	private function option_key_truthy( $value, $aliases ) {
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( ! is_array( $value ) ) {
			return false;
		}
		foreach ( $value as $key => $item ) {
			$key_text    = strtolower( (string) $key );
			$key_compact = preg_replace( '/[^a-z0-9]+/', '', $key_text );
			foreach ( $aliases as $alias ) {
				$alias_text    = strtolower( (string) $alias );
				$alias_compact = preg_replace( '/[^a-z0-9]+/', '', $alias_text );
				if ( '' !== $alias_compact && false !== strpos( $key_compact, $alias_compact ) && ! is_array( $item ) && ! is_object( $item ) && $this->option_truthy( $item ) ) {
					return true;
				}
			}
			if ( ( is_array( $item ) || is_object( $item ) ) && $this->option_key_truthy( $item, $aliases ) ) {
				return true;
			}
		}
		return false;
	}

	/** @param mixed $value Value. @return bool */
	private function option_has_key_material( $value ) {
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		foreach ( (array) $value as $key => $item ) {
			$key_text = strtolower( (string) $key );
			if ( ( false !== strpos( $key_text, 'site' ) || false !== strpos( $key_text, 'public' ) || false !== strpos( $key_text, 'secret' ) || false !== strpos( $key_text, 'private' ) ) && false !== strpos( $key_text, 'key' ) && is_scalar( $item ) && '' !== trim( (string) $item ) ) {
				return true;
			}
			if ( ( is_array( $item ) || is_object( $item ) ) && $this->option_has_key_material( $item ) ) {
				return true;
			}
		}
		return false;
	}

	/** @param mixed $value Value. @return bool */
	private function option_truthy( $value ) {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( ! is_scalar( $value ) && null !== $value ) {
			return false;
		}
		return in_array( strtolower( trim( (string) $value ) ), array( '1', 'yes', 'true', 'on', 'enabled' ), true );
	}

	/** @param mixed $value Value. @return array */
	private function normalize_id_list( $value ) {
		if ( is_string( $value ) ) {
			$value = preg_split( '/[^0-9]+/', $value );
		}
		return array_values( array_unique( array_filter( array_map( 'absint', (array) $value ) ) ) );
	}

	/** @param mixed $source Source. @param string $key Key. @param mixed $default Default. @return mixed */
	private function array_value( $source, $key, $default = '' ) {
		if ( is_array( $source ) && array_key_exists( $key, $source ) ) {
			return $source[ $key ];
		}
		if ( is_object( $source ) && isset( $source->{$key} ) ) {
			return $source->{$key};
		}
		return $default;
	}

	/** @param array $needles Plugin basename fragments. @return bool */
	private function active_plugin_matches( $needles ) {
		$plugins = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$network = (array) get_site_option( 'active_sitewide_plugins', array() );
			$plugins = array_merge( $plugins, array_keys( $network ) );
		}
		foreach ( $plugins as $plugin ) {
			$plugin = strtolower( (string) $plugin );
			foreach ( (array) $needles as $needle ) {
				if ( false !== strpos( $plugin, strtolower( (string) $needle ) ) ) {
					return true;
				}
			}
		}
		return false;
	}
}
