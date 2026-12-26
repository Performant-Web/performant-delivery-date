<?php
/**
 * Classic: the date field in the shortcode checkout and its check at order placement (SPEC F3, F4, F5).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Checkout;

use DateTimeImmutable;
use DateTimeZone;
use Performant\DeliveryDate\Rules;
use Performant\DeliveryDate\Settings;
use Performant\DeliveryDate\Slots;
use Throwable;
use WP_Error;

/**
 * A row in the order review table. WooCommerce re-renders that table on every update_checkout,
 * so the dates follow a method or cart change with no script or style of ours (SPEC §10).
 */
final class Classic {

	public const FIELD = 'perfdd_date';

	public const SLOT_FIELD = 'perfdd_slot';

	/**
	 * Whether this request printed our row, so the notes fallback knows the field did not load (SPEC F5 step 4).
	 *
	 * @var bool
	 */
	private static $printed = false;

	/**
	 * Hook into the classic checkout.
	 */
	public static function register(): void {
		// templates/checkout/review-order.php fires this inside <tfoot>, before the order total row.
		add_action( 'woocommerce_review_order_before_order_total', array( self::class, 'render' ) );
		add_action( 'woocommerce_after_checkout_validation', array( self::class, 'validate' ), 10, 2 );
		// templates/checkout/form-checkout.php fires this after the order review, on the first page load.
		add_action( 'woocommerce_checkout_after_order_review', array( self::class, 'notes_prompt' ) );
	}

	/**
	 * Forget the row for this request (tests).
	 */
	public static function reset(): void {
		self::$printed = false;
	}

	/**
	 * When "Fall back to the order notes" is on, the cart needs a date and our row was not printed
	 * (a theme's template without the hook, or an error), ask for the date in the notes box (SPEC F5 step 4, §15 question 3).
	 */
	public static function notes_prompt(): void {
		try {
			if ( self::$printed || ! Settings::get( 'notes_fallback' ) ) {
				return;
			}
			$cart = self::cart_state();
			if ( null === $cart || empty( $cart['ask'] ) ) {
				return;
			}
			$text = 'pickup' === ( $cart['choice'] ?? '' )
				? __( 'Please type the pickup date you want in the order notes.', 'performant-delivery-date-for-woocommerce' )
				: __( 'Please type the delivery date you want in the order notes.', 'performant-delivery-date-for-woocommerce' );
			echo '<p class="perfdd-notes-fallback">' . esc_html( $text ) . '</p>';
		} catch ( Throwable $e ) {
			return;
		}
	}

	/**
	 * Print the row. Any failure prints nothing, and the order still goes through (SPEC §6 rule 1, F5 step 4).
	 */
	public static function render(): void {
		try {
			$cart = self::cart_state();
			if ( null === $cart || empty( $cart['ask'] ) ) {
				return;
			}
			$previous = self::previous_choice( (string) $cart['choice'] );
			echo self::row( $cart, $previous ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- row() escapes every part.
			echo self::slot_row( $cart, $previous, self::post_data_field( self::SLOT_FIELD ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- slot_row() escapes every part.
			self::$printed = true;
		} catch ( Throwable $e ) {
			return;
		}
	}

	/**
	 * Check the posted date when the order is placed (SPEC F5 steps 1 and 2).
	 *
	 * @param array<string,mixed> $data   The checkout data (unused).
	 * @param WP_Error            $errors WooCommerce's checkout errors.
	 */
	public static function validate( $data, $errors ): void {
		unset( $data );
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}
		// WooCommerce has verified its checkout nonce before this action.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$present = array_key_exists( self::FIELD, $_POST );
		$posted  = $present ? sanitize_text_field( wp_unslash( (string) $_POST[ self::FIELD ] ) ) : null;
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$slot_present = array_key_exists( self::SLOT_FIELD, $_POST );
		$slot         = $slot_present ? sanitize_text_field( wp_unslash( (string) $_POST[ self::SLOT_FIELD ] ) ) : null;
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$verdict = Validator::for_request( $posted, $present, WC()->cart, self::chosen_methods(), $slot, $slot_present );
		if ( null === $verdict['message'] ) {
			return;
		}
		$errors->add( 'refused' === $verdict['slot_status'] || 'missing' === $verdict['slot_status'] ? self::SLOT_FIELD : self::FIELD, $verdict['message'] );
		if ( 'refused' === $verdict['status'] && WC()->session ) {
			// WooCommerce's checkout script then runs update_checkout, which refills the field (F5 step 2).
			WC()->session->set( 'refresh_totals', true );
		}
	}

	/**
	 * What Rules says about the current cart, or null without a cart.
	 *
	 * @return array<string,mixed>|null
	 */
	private static function cart_state(): ?array {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return null;
		}
		return Rules::for_cart( WC()->cart, self::chosen_methods() );
	}

	/**
	 * The chosen shipping rate ids from the session.
	 *
	 * @return array<int|string,mixed>
	 */
	private static function chosen_methods(): array {
		if ( ! function_exists( 'WC' ) ) {
			return array();
		}
		return WC()->session ? (array) WC()->session->get( 'chosen_shipping_methods' ) : array();
	}

	/**
	 * The date the shopper had chosen, sent back by update_order_review in post_data. Only compared, never trusted.
	 * A date chosen for delivery is not carried over to pickup, or back.
	 *
	 * @param string $choice The choice the row is printed for now.
	 */
	private static function previous_choice( string $choice ): ?string {
		$value = self::post_data_field( self::FIELD );
		$for   = self::post_data_field( self::FIELD . '_for' ) ?? $choice;
		return null !== $value && $for === $choice ? $value : null;
	}

	/**
	 * One field of the form as update_order_review sent it in post_data. Only compared, never trusted.
	 *
	 * @param string $name The field name.
	 */
	private static function post_data_field( string $name ): ?string {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce checks update_order_review's nonce; the value is only matched against offered values.
		if ( ! isset( $_POST['post_data'] ) || ! is_string( $_POST['post_data'] ) ) {
			return null;
		}
		parse_str( wp_unslash( $_POST['post_data'] ), $fields ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- parsed, then only compared.
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$value = $fields[ $name ] ?? null;
		return is_string( $value ) ? $value : null;
	}

	/**
	 * The time window row, after the date row: the windows offered on the selected date (SPEC F10).
	 * Empty when windows are not asked for, no date is selected or no window is offered.
	 *
	 * @param array<string,mixed> $cart         The shape Rules::for_cart() returns.
	 * @param string|null         $previous     The shopper's earlier date.
	 * @param string|null         $previous_slot The shopper's earlier window.
	 */
	public static function slot_row( array $cart, ?string $previous, ?string $previous_slot ): string {
		$ask = (string) Settings::get( 'ask_slot' );
		if ( 'off' === $ask ) {
			return '';
		}
		$choice  = (string) $cart['choice'];
		$offered = is_array( $cart['offered'] ?? null ) ? $cart['offered'] : array();
		$dates   = array_values( (array) ( $offered['dates'] ?? array() ) );
		$date    = array() === $dates ? '' : self::selected( $dates, $previous, (bool) Settings::get( 'preselect' ) );
		if ( '' === $date ) {
			return '';
		}
		$stored  = Settings::get( $choice . '_slots' );
		$now     = Rules::now();
		$weekday = (int) ( new DateTimeImmutable( $date . ' 12:00:00', new DateTimeZone( 'UTC' ) ) )->format( 'N' );
		$windows = Slots::offered( is_array( $stored ) ? $stored : array(), $date, $weekday, $now->format( 'Y-m-d' ), $now->format( 'H:i' ) )['offered'];
		if ( array() === $windows ) {
			return '';
		}

		$required = 'required' === $ask;
		$label    = 'pickup' === $choice ? __( 'Pickup time', 'performant-delivery-date-for-woocommerce' ) : __( 'Delivery time', 'performant-delivery-date-for-woocommerce' );
		$mark     = $required ? ' <abbr class="required" title="' . esc_attr__( 'required', 'performant-delivery-date-for-woocommerce' ) . '">*</abbr>' : '';
		$options  = $required ? '' : '<option value="">' . esc_html__( 'No preference', 'performant-delivery-date-for-woocommerce' ) . '</option>';
		foreach ( $windows as $window ) {
			$options .= sprintf( '<option value="%1$s"%2$s>%1$s</option>', esc_attr( $window ), selected( $previous_slot, $window, false ) );
		}
		return '<tr class="perfdd-slot"><th><label for="' . self::SLOT_FIELD . '">' . esc_html( $label ) . '</label>' . $mark . '</th><td>'
			. '<select name="' . self::SLOT_FIELD . '" id="' . self::SLOT_FIELD . '">' . $options . '</select></td></tr>';
	}

	/**
	 * The row's markup.
	 *
	 * @param array<string,mixed> $cart     The shape Rules::for_cart() returns.
	 * @param string|null         $previous The shopper's earlier choice.
	 */
	public static function row( array $cart, ?string $previous ): string {
		$choice  = (string) $cart['choice'];
		$offered = is_array( $cart['offered'] ?? null ) ? $cart['offered'] : array();
		$dates   = array_values( (array) ( $offered['dates'] ?? array() ) );
		$label   = '<label for="' . self::FIELD . '">' . esc_html( (string) $cart['label'] ) . '</label>';

		if ( array() === $dates ) {
			$text = 'pickup' === $choice
				? __( 'No pickup date can be offered right now. You can still place your order.', 'performant-delivery-date-for-woocommerce' )
				: __( 'No delivery date can be offered right now. You can still place your order.', 'performant-delivery-date-for-woocommerce' );
			return '<tr class="perfdd-date"><th>' . esc_html( (string) $cart['label'] ) . '</th><td>' . esc_html( $text ) . '</td></tr>';
		}

		$required = (bool) Settings::get( 'required' );
		$help     = (string) Settings::get( 'help' );
		$selected = self::selected( $dates, $previous, (bool) Settings::get( 'preselect' ) );
		$mark     = $required ? ' <abbr class="required" title="' . esc_attr__( 'required', 'performant-delivery-date-for-woocommerce' ) . '">*</abbr>' : '';
		$describe = '' !== $help ? ' aria-describedby="' . self::FIELD . '_help"' : '';

		$options = '';
		if ( ! $required ) {
			$options .= '<option value="">' . esc_html__( 'Choose a date', 'performant-delivery-date-for-woocommerce' ) . '</option>';
		}
		foreach ( $dates as $ymd ) {
			$options .= sprintf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $ymd ), selected( $selected, $ymd, false ), esc_html( self::display( $ymd ) ) );
		}

		// WooCommerce's checkout.js runs update_checkout when a select inside .update_totals_on_change changes, so the time row follows the date.
		$html  = '<tr class="perfdd-date"><th>' . $label . $mark . '</th><td>';
		$html .= '<span class="update_totals_on_change"><select name="' . self::FIELD . '" id="' . self::FIELD . '"' . $describe . '>' . $options . '</select></span>';
		$html .= '<input type="hidden" name="' . self::FIELD . '_for" value="' . esc_attr( $choice ) . '" />';
		if ( '' !== $help ) {
			$html .= '<p class="description" id="' . self::FIELD . '_help">' . esc_html( $help ) . '</p>';
		}
		return $html . '</td></tr>';
	}

	/**
	 * The date to select: the earlier choice while still offered, else the first date when preselecting, else none.
	 *
	 * @param string[]    $dates     Offered dates.
	 * @param string|null $previous  The shopper's earlier choice.
	 * @param bool        $preselect Whether "Preselect the first date" is on.
	 */
	private static function selected( array $dates, ?string $previous, bool $preselect ): string {
		if ( null !== $previous && in_array( $previous, $dates, true ) ) {
			return $previous;
		}
		return $preselect ? (string) $dates[0] : '';
	}

	/**
	 * A date for shoppers: the weekday and the date in the store's format.
	 *
	 * @param string $ymd A Y-m-d date.
	 */
	public static function display( string $ymd ): string {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd, wp_timezone() );
		if ( false === $date ) {
			return $ymd;
		}
		$text = wp_date( 'l, ' . Settings::date_format(), $date->getTimestamp(), wp_timezone() );
		return false === $text ? $ymd : $text;
	}
}
