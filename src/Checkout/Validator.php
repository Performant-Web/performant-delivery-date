<?php
/**
 * Validator: the server's check of the chosen date when an order is placed (SPEC F5).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Checkout;

use DateTimeImmutable;
use Performant\DeliveryDate\Rules;
use Performant\DeliveryDate\Settings;
use WC_Cart;

/**
 * Decides what to do with a posted date. It never blocks an order the shopper could not have fixed (SPEC §6 rules 1 and 2).
 */
final class Validator {

	/**
	 * The verdict kept for this request.
	 *
	 * @var array{status:string,date:?string,choice:string,lead:int,message:?string}|null
	 */
	private static $last = null;

	/**
	 * Check a posted date for the cart now, and keep the verdict for the request.
	 *
	 * @param mixed                   $posted         The raw request value.
	 * @param bool                    $present        Whether the field's key was in the request.
	 * @param WC_Cart                 $cart           The cart.
	 * @param array<int|string,mixed> $chosen_methods Chosen shipping rate ids.
	 * @return array{status:string,date:?string,choice:string,lead:int,message:?string}
	 */
	public static function for_request( $posted, bool $present, WC_Cart $cart, array $chosen_methods ): array {
		self::$last = self::check( $posted, $present, Rules::for_cart( $cart, $chosen_methods ) );
		return self::$last;
	}

	/**
	 * The verdict kept for this request, or null.
	 *
	 * @return array{status:string,date:?string,choice:string,lead:int,message:?string}|null
	 */
	public static function last(): ?array {
		return self::$last;
	}

	/**
	 * Forget the kept verdict (tests).
	 */
	public static function reset(): void {
		self::$last = null;
	}

	/**
	 * The verdict for a posted value against what `Rules::for_cart()` returned.
	 *
	 * @param mixed               $posted  The raw request value.
	 * @param bool                $present Whether the field's key was in the request.
	 * @param array<string,mixed> $cart    The shape Rules::for_cart() returns.
	 * @return array{status:string,date:?string,choice:string,lead:int,message:?string}
	 */
	public static function check( $posted, bool $present, array $cart ): array {
		$choice = (string) $cart['choice'];
		$lead   = (int) $cart['lead'];
		$make   = static function ( string $status, ?string $date = null, ?string $message = null ) use ( $choice, $lead ): array {
			return array(
				'status'  => $status,
				'date'    => $date,
				'choice'  => $choice,
				'lead'    => $lead,
				'message' => $message,
			);
		};

		if ( empty( $cart['ask'] ) ) {
			return $make( 'not_asked' );
		}

		$offered = is_array( $cart['offered'] ?? null ) ? $cart['offered'] : array();
		$date    = self::well_formed( $posted );

		if ( null !== $date ) {
			if ( in_array( $date, (array) ( $offered['dates'] ?? array() ), true ) ) {
				return $make( 'ok', $date );
			}
			return $make( 'refused', null, __( 'That date is no longer available. Please choose another date.', 'performant-delivery-date-for-woocommerce' ) );
		}

		if ( 'no_date' === ( $offered['status'] ?? '' ) ) {
			return $make( 'no_date' );
		}
		if ( ! $present ) {
			return $make( 'not_loaded' );
		}
		if ( Settings::get( 'required' ) ) {
			$message = 'pickup' === $choice
				? __( 'Please choose a pickup date.', 'performant-delivery-date-for-woocommerce' )
				: __( 'Please choose a delivery date.', 'performant-delivery-date-for-woocommerce' );
			return $make( 'required', null, $message );
		}
		return $make( 'ok' );
	}

	/**
	 * The posted value when it is a real calendar date written Y-m-d, otherwise null.
	 *
	 * @param mixed $posted The raw request value.
	 */
	private static function well_formed( $posted ): ?string {
		if ( ! is_string( $posted ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $posted ) ) {
			return null;
		}
		$parsed = DateTimeImmutable::createFromFormat( '!Y-m-d', $posted );
		return ( false !== $parsed && $parsed->format( 'Y-m-d' ) === $posted ) ? $posted : null;
	}
}
