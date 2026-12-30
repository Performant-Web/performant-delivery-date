<?php
/**
 * Validator: the server's check of the chosen date when an order is placed (SPEC F5).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Checkout;

use DateTimeImmutable;
use DateTimeZone;
use Performant\DeliveryDate\Limits;
use Performant\DeliveryDate\Order\Counts;
use Performant\DeliveryDate\Rules;
use Performant\DeliveryDate\Settings;
use Performant\DeliveryDate\Slots;
use WC_Cart;

/**
 * Decides what to do with a posted date. It never blocks an order the shopper could not have fixed (SPEC §6 rules 1 and 2).
 */
final class Validator {

	/**
	 * The verdict kept for this request.
	 *
	 * @var array{status:string,date:?string,choice:string,lead:int,message:?string,slot:?string,slot_status:string,limit?:string}|null
	 */
	private static $last = null;

	/**
	 * Check a posted date for the cart now, and keep the verdict for the request.
	 *
	 * @param mixed                   $posted         The raw request value.
	 * @param bool                    $present        Whether the field's key was in the request.
	 * @param WC_Cart                 $cart           The cart.
	 * @param array<int|string,mixed> $chosen_methods Chosen shipping rate ids.
	 * @param mixed                   $slot           The raw posted time window.
	 * @param bool                    $slot_present   Whether the time window field's key was in the request.
	 * @return array{status:string,date:?string,choice:string,lead:int,message:?string,slot:?string,slot_status:string,limit?:string}
	 */
	public static function for_request( $posted, bool $present, WC_Cart $cart, array $chosen_methods, $slot = null, bool $slot_present = false ): array {
		$verdict    = self::check( $posted, $present, Rules::for_cart( $cart, $chosen_methods ), $slot, $slot_present );
		self::$last = self::under_lock( $verdict );
		return self::$last;
	}

	/**
	 * The verdict kept for this request, or null.
	 *
	 * @return array{status:string,date:?string,choice:string,lead:int,message:?string,slot:?string,slot_status:string,limit?:string}|null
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
	 * @param mixed               $slot    The raw posted time window.
	 * @param bool                $slot_present Whether the time window field's key was in the request.
	 * @return array{status:string,date:?string,choice:string,lead:int,message:?string,slot:?string,slot_status:string,limit?:string}
	 */
	public static function check( $posted, bool $present, array $cart, $slot = null, bool $slot_present = false ): array {
		$choice = (string) $cart['choice'];
		$lead   = (int) $cart['lead'];
		$make   = static function ( string $status, ?string $date = null, ?string $message = null, ?string $window = null, string $window_status = 'none' ) use ( $choice, $lead ): array {
			return array(
				'status'      => $status,
				'date'        => $date,
				'choice'      => $choice,
				'lead'        => $lead,
				'message'     => $message,
				'slot'        => $window,
				'slot_status' => $window_status,
			);
		};

		if ( empty( $cart['ask'] ) ) {
			return $make( 'not_asked' );
		}

		$offered = is_array( $cart['offered'] ?? null ) ? $cart['offered'] : array();
		$date    = self::well_formed( $posted );

		if ( null !== $date ) {
			if ( in_array( $date, (array) ( $offered['dates'] ?? array() ), true ) ) {
				return self::with_slot( $make, $date, $choice, $slot, $slot_present );
			}
			if ( in_array( $date, (array) ( $offered['full'] ?? array() ), true ) ) {
				return $make( 'refused', null, __( 'That date is full. Please choose another.', 'performant-delivery-date-for-woocommerce' ) );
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
	 * The verdict for a chosen, offered date, with what the time window check says (SPEC F10).
	 *
	 * @param callable $make         Builds a verdict.
	 * @param string   $date         The chosen date, Y-m-d.
	 * @param string   $choice       'delivery' or 'pickup'.
	 * @param mixed    $slot         The raw posted time window.
	 * @param bool     $slot_present Whether the field's key was in the request.
	 * @return array{status:string,date:?string,choice:string,lead:int,message:?string,slot:?string,slot_status:string,limit?:string}
	 */
	private static function with_slot( callable $make, string $date, string $choice, $slot, bool $slot_present ): array {
		$ask = (string) Settings::get( 'ask_slot' );
		if ( 'off' === $ask ) {
			return $make( 'ok', $date );
		}
		$stored  = Settings::get( $choice . '_slots' );
		$now     = Rules::now();
		$weekday = (int) ( new DateTimeImmutable( $date . ' 12:00:00', new DateTimeZone( 'UTC' ) ) )->format( 'N' );
		$offered = Slots::offered( is_array( $stored ) ? $stored : array(), $date, $weekday, $now->format( 'Y-m-d' ), $now->format( 'H:i' ) )['offered'];
		$posted  = is_string( $slot ) ? trim( $slot ) : $slot;

		if ( null !== $posted && '' !== $posted ) {
			if ( is_string( $posted ) && in_array( $posted, $offered, true ) ) {
				if ( ! in_array( $posted, Rules::windows( $choice, $date ), true ) ) {
					return $make( 'ok', $date, __( 'That time is full. Please choose another.', 'performant-delivery-date-for-woocommerce' ), null, 'refused' );
				}
				return $make( 'ok', $date, null, $posted, 'ok' );
			}
			return $make( 'ok', $date, __( 'That time is no longer available. Please choose another time.', 'performant-delivery-date-for-woocommerce' ), null, 'refused' );
		}
		if ( ! $offered ) {
			return $make( 'ok', $date );
		}
		if ( ! $slot_present ) {
			return $make( 'ok', $date, null, null, 'not_loaded' );
		}
		if ( 'required' === $ask ) {
			return $make( 'ok', $date, __( 'Please choose a time.', 'performant-delivery-date-for-woocommerce' ), null, 'missing' );
		}
		return $make( 'ok', $date );
	}

	/**
	 * The second check of a limit, under the named lock (SPEC F11 Checking again). A passing verdict keeps the
	 * lock until Order\Recorder has taken the place; a full date or window frees it. A busy lock lets the order
	 * through, marked `limit` = `unchecked` (SPEC §6 rule 1).
	 *
	 * @param array{status:string,date:?string,choice:string,lead:int,message:?string,slot:?string,slot_status:string,limit?:string} $verdict What check() returned.
	 * @return array{status:string,date:?string,choice:string,lead:int,message:?string,slot:?string,slot_status:string,limit?:string}
	 */
	private static function under_lock( array $verdict ): array {
		if ( 'ok' !== $verdict['status'] || empty( $verdict['date'] ) || null !== $verdict['message'] ) {
			return $verdict;
		}
		$choice = (string) $verdict['choice'];
		$date   = (string) $verdict['date'];
		$slot   = 'ok' === $verdict['slot_status'] && ! empty( $verdict['slot'] ) ? (string) $verdict['slot'] : null;
		$limit  = Settings::get( $choice . '_limit' );
		$limit  = null === $limit ? null : (int) $limit;
		$these  = null === $slot ? array() : self::window_entries( $choice, $date, $slot );
		if ( null === $limit && ! array_filter( $these, static fn( $entry ): bool => ! empty( $entry['limit'] ) ) ) {
			return $verdict;
		}
		if ( ! Counts::lock() ) {
			Counts::give_up();
			$verdict['limit'] = 'unchecked';
			return $verdict;
		}
		$counts = Counts::fresh();
		if ( Limits::date_full( $counts, $choice, $date, $limit ) ) {
			Counts::unlock();
			$verdict['status']      = 'refused';
			$verdict['date']        = null;
			$verdict['message']     = __( 'That date is full. Please choose another.', 'performant-delivery-date-for-woocommerce' );
			$verdict['slot']        = null;
			$verdict['slot_status'] = 'none';
		} elseif ( null !== $slot && ! in_array( $slot, Limits::open_slots( $counts, $choice, $date, $these ), true ) ) {
			Counts::unlock();
			$verdict['message']     = __( 'That time is full. Please choose another.', 'performant-delivery-date-for-woocommerce' );
			$verdict['slot']        = null;
			$verdict['slot_status'] = 'refused';
		}
		return $verdict;
	}

	/**
	 * The stored window entries that give this window text on this date.
	 *
	 * @param string $choice 'delivery' or 'pickup'.
	 * @param string $date   Y-m-d.
	 * @param string $slot   The window, HH:MM-HH:MM.
	 * @return array<int,array<string,mixed>>
	 */
	private static function window_entries( string $choice, string $date, string $slot ): array {
		$stored = Settings::get( $choice . '_slots' );
		$day    = (int) ( new DateTimeImmutable( $date . ' 12:00:00', new DateTimeZone( 'UTC' ) ) )->format( 'N' );
		$found  = array();
		foreach ( is_array( $stored ) ? $stored : array() as $entry ) {
			if ( is_array( $entry ) && Slots::readable( array( $entry ) ) && Slots::text( $entry ) === $slot
				&& ( empty( $entry['days'] ) || ! is_array( $entry['days'] ) || in_array( $day, $entry['days'], true ) ) ) {
				$found[] = $entry;
			}
		}
		return $found;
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
