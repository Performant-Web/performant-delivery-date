<?php
/**
 * The perfdd_settings option: defaults, checks and cheap reads (SPEC F1, §9).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate;

/**
 * One array in one option (autoload off). Every stored value is re-checked on read, so an
 * option edited by hand falls back to the default and never breaks checkout.
 */
final class Settings {

	public const OPTION = 'perfdd_settings';

	private const ASK_CHOICES = array( 'off', 'delivery', 'pickup', 'both' );
	private const SLOT_ASK    = array( 'off', 'optional', 'required' );
	private const SLOT_KEYS   = array( 'delivery_slots', 'pickup_slots' );
	private const BOOL_KEYS   = array( 'required', 'notes_fallback', 'preselect', 'keep_data' );
	private const DAY_KEYS    = array( 'delivery_days', 'pickup_days' );
	private const LEAD_KEYS   = array( 'delivery_lead', 'pickup_lead' );
	private const TEXT_KEYS   = array( 'label', 'help' );
	private const LIMIT_KEYS  = array( 'delivery_limit', 'pickup_limit' );

	/**
	 * The PHP date format for showing dates: the site's, through the perfdd_date_format filter.
	 */
	public static function date_format(): string {
		$format = apply_filters( 'perfdd_date_format', get_option( 'date_format' ) );
		return is_string( $format ) && '' !== $format ? $format : 'F j, Y';
	}

	/**
	 * The default for every setting.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array(
			'ask'            => 'off',
			'required'       => false,
			'notes_fallback' => false,
			'delivery_days'  => array( 1, 2, 3, 4, 5 ),
			'pickup_days'    => array( 1, 2, 3, 4, 5 ),
			'delivery_lead'  => 1,
			'pickup_lead'    => 0,
			'cutoff'         => '',
			'max_days'       => 60,
			'label'          => '',
			'help'           => '',
			'preselect'      => true,
			'keep_data'      => false,
			'ask_slot'       => 'off',
			'delivery_slots' => array(),
			'pickup_slots'   => array(),
			'delivery_limit' => null,
			'pickup_limit'   => null,
		);
	}

	/**
	 * The stored settings over the defaults. A bad stored value reads as its default.
	 *
	 * @return array<string,mixed>
	 */
	public static function all(): array {
		// One query for the three autoload-off options (SPEC §10); later reads come from the object cache.
		wp_prime_option_caches( array( self::OPTION, 'perfdd_closed_dates', 'perfdd_counts' ) );

		$settings = self::defaults();
		$stored   = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return $settings;
		}
		foreach ( $settings as $key => $default ) {
			if ( ! array_key_exists( $key, $stored ) ) {
				continue;
			}
			$result = self::check( $key, $stored[ $key ], false );
			if ( null === $result['error'] ) {
				$settings[ $key ] = $result['value'];
			}
		}
		return $settings;
	}

	/**
	 * One setting, or null for an unknown key.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function get( string $key ) {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	/**
	 * Whether the owner has saved the settings once (SPEC §14).
	 */
	public static function has_saved(): bool {
		return false !== get_option( self::OPTION, false );
	}

	/**
	 * The field label for a choice: the saved label, or the translated default.
	 *
	 * @param string $choice 'delivery' or 'pickup'.
	 */
	public static function label( string $choice ): string {
		$label = (string) self::get( 'label' );
		if ( '' !== $label ) {
			return $label;
		}
		return 'pickup' === $choice ? __( 'Pickup date', 'performant-delivery-date-for-woocommerce' ) : __( 'Delivery date', 'performant-delivery-date-for-woocommerce' );
	}

	/**
	 * Check a form post.
	 *
	 * @param array<string,mixed> $input Unslashed form post.
	 * @return array{clean: array<string,mixed>, errors: array<string,string>}
	 */
	public static function validate( array $input ): array {
		$clean  = array();
		$errors = array();
		foreach ( array_keys( self::defaults() ) as $key ) {
			$always = in_array( $key, self::BOOL_KEYS, true ) || in_array( $key, self::DAY_KEYS, true );
			if ( ! array_key_exists( $key, $input ) && ! $always ) {
				continue;
			}
			if ( in_array( $key, self::SLOT_KEYS, true ) ) {
				continue;
			}
			$result = self::check( $key, $input[ $key ] ?? null, true );
			if ( null === $result['error'] ) {
				$clean[ $key ] = $result['value'];
			} else {
				$errors[ $key ] = $result['error'];
			}
		}
		self::validate_slots( $input, $clean, $errors );
		return array(
			'clean'  => $clean,
			'errors' => $errors,
		);
	}

	/**
	 * Check the slot text boxes against the open days of this same submission (SPEC F9).
	 *
	 * @param array<string,mixed>  $input  Form post.
	 * @param array<string,mixed>  $clean  Valid values so far.
	 * @param array<string,string> $errors Errors so far.
	 */
	private static function validate_slots( array $input, array &$clean, array &$errors ): void {
		foreach ( self::SLOT_KEYS as $key ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$choice   = 'delivery_slots' === $key ? 'delivery' : 'pickup';
			$days_key = $choice . '_days';
			$open     = $clean[ $days_key ] ?? self::get( $days_key );
			if ( ! is_string( $input[ $key ] ) ) {
				$errors[ $key ] = 'Enter one time window per line.';
				continue;
			}
			$parsed = Slots::parse( $input[ $key ], (array) $open, $choice );
			if ( $parsed['errors'] ) {
				$errors[ $key ] = implode( ' ', $parsed['errors'] );
			} else {
				$clean[ $key ] = $parsed['slots'];
			}
		}
	}

	/**
	 * Save the valid fields; a refused field keeps its earlier value.
	 *
	 * @param array<string,mixed> $input Unslashed form post.
	 * @return array<string,string> Errors keyed by setting key.
	 */
	public static function save( array $input ): array {
		$result = self::validate( $input );
		update_option( self::OPTION, array_merge( self::all(), $result['clean'] ), false );
		return $result['errors'];
	}

	/**
	 * Check one value.
	 *
	 * @param string $key       Setting key.
	 * @param mixed  $raw       The value.
	 * @param bool   $from_form True for a form post (booleans are checkbox strings); false for a stored value.
	 * @return array{value: mixed, error: ?string}
	 */
	private static function check( string $key, $raw, bool $from_form ): array {
		$fail = static fn( string $message ): array => array(
			'value' => null,
			'error' => $message,
		);
		$ok   = static fn( $value ): array => array(
			'value' => $value,
			'error' => null,
		);

		if ( in_array( $key, self::BOOL_KEYS, true ) ) {
			if ( $from_form ) {
				return $ok( in_array( $raw, array( '1', 'on', 'true', 1, true ), true ) );
			}
			return is_bool( $raw ) ? $ok( $raw ) : $fail( '' );
		}

		if ( in_array( $key, self::DAY_KEYS, true ) ) {
			$days = array();
			foreach ( is_array( $raw ) ? $raw : array() as $day ) {
				$day = self::whole_number( $day );
				if ( null !== $day && $day >= 1 && $day <= 7 ) {
					$days[ $day ] = $day;
				}
			}
			sort( $days );
			return $days ? $ok( $days ) : $fail( __( 'Pick at least one open weekday.', 'performant-delivery-date-for-woocommerce' ) );
		}

		if ( in_array( $key, self::LEAD_KEYS, true ) ) {
			$lead = self::whole_number( $raw );
			return null !== $lead && $lead <= 60 ? $ok( $lead ) : $fail( __( 'Enter a lead time from 0 to 60 business days.', 'performant-delivery-date-for-woocommerce' ) );
		}

		if ( in_array( $key, self::LIMIT_KEYS, true ) ) {
			if ( null === $raw || ( is_string( $raw ) && '' === trim( $raw ) ) ) {
				return $ok( null );
			}
			$limit = self::whole_number( $raw );
			return null !== $limit && $limit >= 1 && $limit <= 9999 ? $ok( $limit ) : $fail( __( 'Enter a whole number from 1 to 9999, or leave it empty.', 'performant-delivery-date-for-woocommerce' ) );
		}

		if ( in_array( $key, self::TEXT_KEYS, true ) ) {
			$text = is_string( $raw ) ? sanitize_text_field( $raw ) : null;
			return null !== $text && mb_strlen( $text ) <= 100 ? $ok( $text ) : $fail( __( 'Use 100 characters or fewer.', 'performant-delivery-date-for-woocommerce' ) );
		}

		if ( in_array( $key, self::SLOT_KEYS, true ) ) {
			// Only stored lists come here; form text goes through validate_slots().
			return Slots::readable( $raw ) ? $ok( array_values( $raw ) ) : $fail( '' );
		}

		switch ( $key ) {
			case 'ask_slot':
				return in_array( $raw, self::SLOT_ASK, true ) ? $ok( $raw ) : $fail( __( 'Choose whether to ask for a time window.', 'performant-delivery-date-for-woocommerce' ) );
			case 'ask':
				return in_array( $raw, self::ASK_CHOICES, true ) ? $ok( $raw ) : $fail( __( 'Choose when to ask for a date.', 'performant-delivery-date-for-woocommerce' ) );
			case 'cutoff':
				$valid = is_string( $raw ) && ( '' === $raw || 1 === preg_match( '/^([01]\d|2[0-3]):(00|15|30|45)$/', $raw ) );
				return $valid ? $ok( $raw ) : $fail( __( 'Choose a cut-off time in 15-minute steps, or no cut-off.', 'performant-delivery-date-for-woocommerce' ) );
			case 'max_days':
				$days = self::whole_number( $raw );
				return null !== $days && $days >= 1 && $days <= 120 ? $ok( $days ) : $fail( __( 'Enter a maximum of 1 to 120 days ahead.', 'performant-delivery-date-for-woocommerce' ) );
		}
		return $fail( '' );
	}

	/**
	 * A whole number from an int or a string of digits, else null.
	 *
	 * @param mixed $value The value.
	 */
	private static function whole_number( $value ): ?int {
		if ( is_int( $value ) ) {
			return $value >= 0 ? $value : null;
		}
		if ( is_string( $value ) ) {
			$value = trim( $value );
			if ( '' !== $value && ctype_digit( $value ) && strlen( $value ) < 10 ) {
				return (int) $value;
			}
		}
		return null;
	}
}
