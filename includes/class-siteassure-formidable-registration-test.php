<?php
/**
 * Native entry and notification checks for an authorized Formidable registration test.
 *
 * @package SiteAssure
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SiteAssure_Formidable_Registration_Test {
	const CLEANUP_HOOK = 'siteassure_formidable_test_cleanup';
	const OPTION_PREFIX = 'siteassure_formidable_test_';

	/** This path uses the provider model and never enters its public submission controller. */
	public static function available() {
		return is_callable( array( 'FrmEntry', 'create' ) )
			&& is_callable( array( 'FrmEntry', 'getOne' ) )
			&& is_callable( array( 'FrmEntry', 'destroy' ) );
	}

	/** Persist the exact cleanup key before allowing any write to Formidable. */
	public static function reserve( $context, $token ) {
		$option = self::OPTION_PREFIX . substr( hash( 'sha256', $context['run_id'] ), 0, 32 );
		$claim = array(
			'form_id'  => absint( $context['form_id'] ),
			'item_key' => 'siteassure-' . substr( hash_hmac( 'sha256', 'formidable-entry', $token ), 0, 32 ),
			'expires'  => (int) $context['expires'],
		);
		// The same authorization always produces the same non-autoloaded value.
		// WordPress's unique option name prevents overlapping requests from claiming it twice.
		if ( ! add_option( $option, $claim, '', false ) ) {
			return false;
		}
		if ( ! wp_schedule_single_event( max( time() + 120, $claim['expires'] + 30 ), self::CLEANUP_HOOK, array( $option ) ) ) {
			delete_option( $option );
			return false;
		}
		$claim['option'] = $option;
		return $claim;
	}

	public static function release( $claim ) {
		delete_option( $claim['option'] );
		wp_clear_scheduled_hook( self::CLEANUP_HOOK, array( $claim['option'] ) );
	}

	/** Retry cleanup after a fatal error or interrupted request. */
	public static function cleanup_pending( $option ) {
		if ( ! is_string( $option ) || ! preg_match( '/^' . self::OPTION_PREFIX . '[a-f0-9]{32}$/D', $option ) ) {
			return;
		}
		$claim = get_option( $option );
		if ( ! is_array( $claim ) || ! absint( $claim['form_id'] ?? 0 )
			|| ! preg_match( '/^siteassure-[a-f0-9]{32}$/D', $claim['item_key'] ?? '' ) ) {
			return;
		}
		$claim['option'] = $option;
		if ( self::available() && self::delete_entry( $claim ) ) {
			self::release( $claim );
		} elseif ( time() < (int) $claim['expires'] + DAY_IN_SECONDS ) {
			wp_schedule_single_event( time() + 300, self::CLEANUP_HOOK, array( $option ) );
		}
	}

	/** Save and verify one synthetic entry, then run native email actions and remove it. */
	public static function run( $values, $sensitive_fields, $automation_action_ids, $context, $claim ) {
		$entry = null;
		$notifications = array();
		$write_started = false;
		$values['item_key'] = $claim['item_key'];
		$values['item_name'] = 'SiteAssure controlled test';
		foreach ( array_keys( $values['item_meta'] ) as $field_id ) {
			if ( ! ctype_digit( (string) $field_id ) || in_array( (int) $field_id, $sensitive_fields, true ) ) {
				unset( $values['item_meta'][ $field_id ] );
			}
		}

		try {
			$entry = self::isolated(
				static function() use ( $values, $claim, &$write_started ) {
					if ( self::find_entry( $claim['item_key'] ) ) {
						return null;
					}
					$write_started = true;
					$entry_id = FrmEntry::create( wp_slash( $values ) );
					$saved = self::find_entry( $claim['item_key'] );
					return $entry_id && self::matches_entry( $saved, $claim ) && (int) $saved->id === (int) $entry_id ? $saved : null;
				},
				'save'
			);
			if ( $entry ) {
				$notifications = self::check_emails( $entry, $sensitive_fields, $automation_action_ids, $context );
			}
		} catch ( Throwable $error ) {
			// Provider exceptions can contain entry values. Return fixed diagnostics.
			unset( $error );
		} finally {
			$cleaned = ! $write_started || self::delete_entry( $claim );
		}

		return array(
			'entry_created' => is_object( $entry ),
			'entry_cleanup' => $cleaned ? 'deleted' : 'failed',
			'notifications' => $notifications,
		);
	}

	private static function find_entry( $key ) {
		global $wpdb;
		$entry = FrmEntry::getOne( $key, true );
		if ( ! empty( $wpdb->last_error ) ) {
			throw new RuntimeException( 'Formidable entry lookup failed.' );
		}
		return $entry;
	}

	private static function matches_entry( $entry, $claim ) {
		return is_object( $entry ) && absint( $entry->id ?? 0 )
			&& (int) ( $entry->form_id ?? 0 ) === $claim['form_id']
			&& ( $entry->item_key ?? '' ) === $claim['item_key'];
	}

	private static function delete_entry( $claim ) {
		try {
			return self::isolated(
				static function() use ( $claim ) {
					$entry = self::find_entry( $claim['item_key'] );
					return ! $entry || ( self::matches_entry( $entry, $claim )
						&& FrmEntry::destroy( $entry->id ) && ! self::find_entry( $claim['item_key'] ) );
				},
				'delete'
			);
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/** Recognize the registration add-on's event without publishing that event. */
	private static function registration_event( $events ) {
		$triggers = apply_filters( 'frm_action_triggers', array(), 'email' );
		foreach ( (array) $triggers as $event => $label ) {
			if ( is_string( $label ) && in_array( $event, $events, true )
				&& ( 0 === strcasecmp( trim( $label ), 'Successful user registration' )
					|| translate( 'Successful user registration', 'frmreg' ) === trim( $label ) ) ) {
				return true;
			}
		}
		return (bool) array_intersect( $events, array( 'register', 'registered', 'register_user', 'user_register', 'user_registered', 'registration', 'registration_success', 'user_registration', 'user_registration_success', 'successful_user_registration', 'frmreg_user_registered' ) );
	}

	private static function check_emails( $entry, $sensitive_fields, $automation_action_ids, $context ) {
		if ( ! is_callable( array( 'FrmFormAction', 'get_action_for_form' ) ) || ! is_callable( array( 'FrmForm', 'getOne' ) ) ) {
			return array();
		}
		$form = self::isolated( static function() use ( $entry ) { return FrmForm::getOne( $entry->form_id ); }, 'read' );
		$actions = self::isolated(
			static function() use ( $entry ) {
				return FrmFormAction::get_action_for_form( $entry->form_id, 'email', array( 'post_status' => 'publish' ) );
			},
			'read'
		);
		$results = array();
		foreach ( (array) $actions as $action ) {
			if ( ! is_object( $action ) || 'email' !== ( $action->post_excerpt ?? '' )
				|| 'publish' !== ( $action->post_status ?? '' ) || (int) ( $action->menu_order ?? 0 ) !== (int) $entry->form_id
				|| ! absint( $action->ID ?? 0 ) || ! is_array( $action->post_content ?? null ) ) {
				continue;
			}
			$id = (string) absint( $action->ID );
			$events = array_filter( (array) ( $action->post_content['event'] ?? array() ), 'is_string' );
			$created = in_array( 'create', $events, true );
			$registered = ! $created && self::isolated( static function() use ( $events ) { return self::registration_event( $events ); }, 'render' );
			$recipient = preg_replace( '/@/', '-fa' . $id . '@', $context['inbox_address'], 1 );
			if ( ! $created && ! $registered ) {
				$outcome = array( 'status' => 'not_tested', 'reason' => 'unsupported_trigger' );
			} elseif ( ! is_email( $recipient ) ) {
				$outcome = array( 'status' => 'not_tested', 'reason' => 'invalid_test_recipient' );
			} elseif ( in_array( (int) $id, $automation_action_ids, true ) ) {
				$outcome = array( 'status' => 'not_tested', 'reason' => 'scheduled_notification' );
			} elseif ( ! $form || ! class_exists( 'FrmEmail' ) || ! is_callable( array( 'FrmFormAction', 'action_conditions_met' ) ) ) {
				$outcome = array( 'status' => 'not_tested', 'reason' => 'provider_mailer_unavailable' );
			} else {
				$outcome = self::check_email( $action, $entry, $form, $sensitive_fields, $recipient, $context['run_id'] );
			}
			$label = sanitize_text_field( $action->post_title ?? '' );
			$label = wp_html_excerpt( preg_replace( '/[^\s<>]+@[^\s<>]+/u', '[email]', $label ), 80, '' );
			$results[ $id ] = array(
				'id'      => $id,
				'label'   => $label,
				'trigger' => $created ? 'entry_created' : ( $registered ? 'registration_success' : 'other' ),
			) + $outcome;
			if ( count( $results ) >= 20 ) {
				break;
			}
		}
		return array_values( $results );
	}

	private static function check_email( $action, $entry, $form, $sensitive_fields, $recipient, $run_id ) {
		try {
			$email = self::isolated(
				static function() use ( $action, $entry, $form, $sensitive_fields, $recipient, $run_id ) {
					$copy = clone $action;
					if ( is_string( $copy->post_content['email_message'] ?? null ) ) {
						// Empty conditionals cannot render account data in the message.
						$copy->post_content['email_message'] = preg_replace(
							'/(?<!\[)\[if\s+(\d+)\]\s*\[\/if\s+\1\](?!\])/i',
							'',
							$copy->post_content['email_message']
						);
					}
					if ( self::requires_account( $copy->post_content, $sensitive_fields ) ) {
						return array( 'status' => 'requires_account' );
					}
					if ( FrmFormAction::action_conditions_met( $action, $entry ) ) {
						return array( 'status' => 'conditions_not_met' );
					}
					$copy->post_content['email_to'] = $recipient;
					$copy->post_content['cc'] = '';
					$copy->post_content['bcc'] = '';
					$copy->post_content['email_subject'] = '[SiteAssure Test ' . $run_id . '] ' . ( $copy->post_content['email_subject'] ?? '' );
					$mail = new FrmEmail( $copy, $entry, $form );
					if ( ! is_callable( array( $mail, 'package_atts' ) ) || ! is_callable( array( $mail, 'should_send' ) ) || ! is_callable( array( $mail, 'send' ) ) ) {
						return array( 'status' => 'not_tested', 'reason' => 'provider_mailer_unavailable' );
					}
					$atts = $mail->package_atts();
					if ( array( $recipient ) !== array_values( (array) ( $atts['to_email'] ?? array() ) ) || ! empty( $atts['cc'] )
						|| ! empty( $atts['bcc'] ) ) {
						return array( 'status' => 'not_tested', 'reason' => 'unexpected_recipients' );
					}
					if ( ! empty( $atts['attachments'] ) ) {
						return array( 'status' => 'not_tested', 'reason' => 'attachments_present' );
					}
					// Custom shortcodes are disabled while rendering. Do not send a
					// message that still has an unresolved Formidable field or shortcode.
					if ( preg_match( '/\[(?:\d+|\/?if\b|[a-z][\w]*[-_][\w-]+)(?:[^\]\r\n]*)\]/i', (string) ( $atts['message'] ?? '' ) . (string) ( $atts['subject'] ?? '' ) ) ) {
						return array( 'status' => 'not_tested', 'reason' => 'unresolved_merge_tags' );
					}
					return $mail->should_send() ? $mail : array( 'status' => 'conditions_not_met' );
				},
				'render'
			);
			if ( ! is_object( $email ) ) {
				return $email;
			}
			$sent = self::isolated(
				static function() use ( $email, $recipient ) {
					add_filter( 'frm_email_header', array( __CLASS__, 'remove_recipient_headers' ), PHP_INT_MAX );
					add_filter( 'wp_mail', static function( $args ) use ( $recipient ) {
						$args['to'] = $recipient;
						$args['headers'] = self::remove_recipient_headers( $args['headers'] ?? array() );
						return $args;
					}, PHP_INT_MAX );
					add_action( 'phpmailer_init', static function( $mailer ) use ( $recipient ) {
						$mailer->clearAllRecipients();
						$mailer->addAddress( $recipient );
					}, PHP_INT_MAX );
					return $email->send();
				},
				'mail'
			);
			return array( 'status' => $sent ? 'handed_off' : 'failed' );
		} catch ( Throwable $error ) {
			return array( 'status' => 'failed', 'reason' => 'provider_error' );
		}
	}

	/** Passwords and new-account fields are deliberately absent from the test entry. */
	private static function requires_account( $settings, $sensitive_fields ) {
		$content = implode( "\n", array_filter( array(
			$settings['email_subject'] ?? '', $settings['email_message'] ?? '', $settings['from'] ?? '',
			$settings['reply_to'] ?? '', $settings['reply_to_email'] ?? '',
		), 'is_string' ) );
		if ( preg_match( '/\[(?:frmreg[_-][\w-]+|(?:user|wp_user)[_-](?:id|meta|email|login|role)|(?:activation|activate|reset_password|password_reset)[_-]?(?:url|link|key)?)(?=[\s\]])/i', $content ) ) {
			return true;
		}
		foreach ( $sensitive_fields as $id ) {
			if ( preg_match( '/\[(?:if\s+)?' . (int) $id . '(?=[\s\]])/i', $content ) ) {
				return true;
			}
		}
		return self::conditions_need_account( $settings['conditions'] ?? array(), $sensitive_fields );
	}

	private static function conditions_need_account( $conditions, $sensitive_fields, $field_list = false ) {
		if ( ! is_array( $conditions ) ) {
			return $field_list && in_array( (int) $conditions, $sensitive_fields, true );
		}
		foreach ( $conditions as $key => $condition ) {
			if ( self::conditions_need_account( $condition, $sensitive_fields, $field_list || in_array( $key, array( 'field', 'field_id', 'hide_field' ), true ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** Formidable can fall back to PHP mail, so remove copied recipients at the provider boundary too. */
	public static function remove_recipient_headers( $headers ) {
		$lines = is_array( $headers ) ? $headers : array( (string) $headers );
		$lines = preg_split( '/\r\n|\r|\n/', implode( "\n", $lines ) );
		$clean = array();
		foreach ( $lines as $line ) {
			if ( preg_match( '/^(?:[\t ]|(?:to|cc|bcc|resent-[a-z-]+)\s*:)/i', $line ) ) {
				continue;
			}
			if ( '' !== $line ) {
				$clean[] = $line;
			}
		}
		return is_array( $headers ) ? $clean : implode( "\r\n", $clean );
	}

	/** Limit hooks to native rendering callbacks or the site's normal mail transport. */
	private static function isolated( $operation, $phase ) {
		global $wpdb, $wp_filter, $wp_current_filter, $wp_actions, $wp_filters, $shortcode_tags, $frm_vars;
		$original_hooks = $wp_filter;
		$original_filter_stack = $wp_current_filter;
		$original_action_counts = $wp_actions;
		$original_filter_counts = $wp_filters;
		$original_shortcodes = $shortcode_tags;
		$original_form_state = $frm_vars;
		$wp_filter = array();
		$shortcode_tags = array();
		try {
			if ( 'render' === $phase ) {
				self::retain_native_render_filters( $original_hooks );
			}
			if ( 'mail' === $phase ) {
				foreach ( array( 'wp_mail', 'pre_wp_mail', 'phpmailer_init', 'wp_mail_from', 'wp_mail_from_name', 'wp_mail_content_type', 'wp_mail_charset', 'wp_mail_succeeded', 'wp_mail_failed' ) as $hook ) {
					if ( isset( $original_hooks[ $hook ] ) && is_object( $original_hooks[ $hook ] ) ) {
						$wp_filter[ $hook ] = clone $original_hooks[ $hook ];
					}
				}
			} else {
				$block = static function() { throw new RuntimeException( 'Unexpected write during a controlled Formidable check.' ); };
				$table = preg_quote( $wpdb->prefix, '/' ) . 'frm_(?:items|item_metas)';
				add_filter( 'query', static function( $sql ) use ( $phase, $table, $block ) {
					if ( preg_match( '/^\s*(SELECT|SHOW|DESCRIBE|EXPLAIN)\b/i', $sql )
						|| ( 'save' === $phase && preg_match( '/^\s*INSERT\s+INTO\s+`?' . $table . '`?(?=\s|\()/i', $sql ) )
						|| ( 'delete' === $phase && preg_match( '/^\s*DELETE\s+FROM\s+`?' . $table . '`?\s+WHERE\s+`?(?:id|item_id)`?\s*=\s*[0-9]+\s*$/i', $sql ) ) ) {
						return $sql;
					}
					$block();
				}, PHP_INT_MAX );
				foreach ( array( 'pre_wp_mail', 'pre_http_request', 'pre_schedule_event', 'pre_user_login' ) as $hook ) {
					add_filter( $hook, $block, PHP_INT_MIN );
				}
			}
			return $operation();
		} finally {
			$wp_filter = $original_hooks;
			$wp_current_filter = $original_filter_stack;
			$wp_actions = $original_action_counts;
			$wp_filters = $original_filter_counts;
			$shortcode_tags = $original_shortcodes;
			$frm_vars = $original_form_state;
		}
	}

	private static function retain_native_render_filters( $original_hooks ) {
		$roots = array();
		$registration_roots = array();
		foreach ( array( 'FrmAppHelper', 'FrmProAppHelper', 'FrmRegAppHelper', 'FrmRegAction' ) as $class ) {
			if ( class_exists( $class ) ) {
				$path = ( new ReflectionClass( $class ) )->getFileName();
				$classes = is_string( $path ) ? strpos( $path, DIRECTORY_SEPARATOR . 'classes' . DIRECTORY_SEPARATOR ) : false;
				if ( false !== $classes ) {
					$root = substr( $path, 0, $classes + 1 );
					if ( 0 === strpos( $class, 'FrmReg' ) ) {
						$registration_roots[] = $root;
					} else {
						$roots[] = $root;
					}
				}
			}
		}
		foreach ( (array) $original_hooks as $hook => $handler ) {
			if ( ! preg_match( '/^frm_(?:content$|action_|skip_form_action$|replace_|email_(?:subject|message|value)$|format_|display_|show_it$|send_email$)/', $hook )
				|| ! is_object( $handler ) || ! isset( $handler->callbacks ) ) {
				continue;
			}
			foreach ( $handler->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];
					if ( is_string( $function ) && false !== strpos( $function, '::' ) ) {
						$function = explode( '::', $function, 2 );
					}
					if ( ! is_array( $function ) || ! is_callable( $function ) ) {
						continue;
					}
					$path = ( new ReflectionMethod( $function[0], $function[1] ) )->getFileName();
					$allowed_roots = 'frm_action_triggers' === $hook ? array_merge( $roots, $registration_roots ) : $roots;
					foreach ( $allowed_roots as $root ) {
						if ( is_string( $path ) && 0 === strpos( $path, $root ) ) {
							add_filter( $hook, $callback['function'], $priority, $callback['accepted_args'] );
							break;
						}
					}
				}
			}
		}
	}
}
