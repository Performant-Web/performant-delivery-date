<?php
/**
 * Rules: the request's moment, the choice, whether a cart needs a date, its lead time and dates (SPEC F2, F4).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate;

use DateTimeImmutable;
use DateTimeZone;
use Performant\DeliveryDate\Order\Counts;
use WC_Cart;
use WC_Product;

/**
 * The WordPress and WooCommerce side of the date logic. Calendar does the arithmetic.
 */
final class Rules {

	private const MAX_LEAD = 60;

	/**
	 * One moment per site for the request (SPEC §7). Keyed by blog: a switch_to_blog() in the same request
	 * must not reuse another site's time zone (SPEC §11).
	 *
	 * @var array<int,DateTimeImmutable>
	 */
	private static $moment = array();

	/**
	 * Offered dates for this request, by site, choice and lead.
	 *
	 * @var array<int,array<string,array<string,mixed>>>
	 */
	private static $offered = array();

	/**
	 * The request's moment in store time, from the perfdd_now filter (default now). Kept for the request.
	 */
	public static function now(): DateTimeImmutable {
		$blog = get_current_blog_id();
		if ( ! isset( self::$moment[ $blog ] ) ) {
			$real   = new DateTimeImmutable( 'now', wp_timezone() );
			$moment = apply_filters( 'perfdd_now', $real );
			if ( ! $moment instanceof DateTimeImmutable ) {
				$moment = $real;
			}
			self::$moment[ $blog ] = $moment->setTimezone( wp_timezone() );
		}
		return self::$moment[ $blog ];
	}

	/**
	 * Forget the moment and the cached dates (tests, the lab clock).
	 */
	public static function reset(): void {
		self::$moment  = array();
		self::$offered = array();
	}

	/**
	 * The Calendar rule set for a choice.
	 *
	 * @param string $choice 'delivery' or 'pickup'.
	 * @param int    $lead   Lead time in open days.
	 * @return array<string,mixed>
	 */
	public static function calendar_rules( string $choice, int $lead ): array {
		$settings = Settings::all();
		return array(
			'open_days' => 'pickup' === $choice ? $settings['pickup_days'] : $settings['delivery_days'],
			'closed'    => ClosedDates::all(),
			'lead'      => $lead,
			'cutoff'    => $settings['cutoff'],
			'max_days'  => $settings['max_days'],
		);
	}

	/**
	 * Pickup when the first package's chosen method is local pickup, delivery otherwise.
	 *
	 * @param array<int|string,mixed> $chosen_methods Chosen rate ids, such as local_pickup:3.
	 */
	public static function choice_for( array $chosen_methods ): string {
		$rate = $chosen_methods[0] ?? '';
		if ( ! is_string( $rate ) ) {
			return 'delivery';
		}
		$method = explode( ':', $rate )[0];
		return in_array( $method, array( 'local_pickup', 'pickup_location' ), true ) ? 'pickup' : 'delivery';
	}

	/**
	 * Whether the 'Ask for a date' setting covers a choice.
	 *
	 * @param string $choice 'delivery' or 'pickup'.
	 */
	public static function asks_for( string $choice ): bool {
		$ask = Settings::get( 'ask' );
		return 'both' === $ask || $ask === $choice;
	}

	/**
	 * The cart items that need shipping, in cart order.
	 *
	 * @param WC_Cart $cart The cart.
	 * @return list<array{0:WC_Product,1:int}>
	 */
	public static function items_needing( WC_Cart $cart ): array {
		$items = array();
		foreach ( $cart->get_cart() as $line ) {
			$product = $line['data'] ?? null;
			if ( $product instanceof WC_Product && $product->needs_shipping() ) {
				$items[] = array( $product, (int) ( $line['quantity'] ?? 1 ) );
			}
		}
		return $items;
	}

	/**
	 * Whether the cart needs a date for the choice (SPEC F4).
	 *
	 * @param WC_Cart $cart   The cart.
	 * @param string  $choice 'delivery' or 'pickup'.
	 */
	public static function needs_date( WC_Cart $cart, string $choice ): bool {
		if ( ! self::asks_for( $choice ) || $cart->is_empty() ) {
			return false;
		}
		return 'pickup' === $choice || array() !== self::items_needing( $cart );
	}

	/**
	 * The cart's lead time: the setting or the longest item lead, 0 to 60.
	 *
	 * @param string                          $choice 'delivery' or 'pickup'.
	 * @param list<array{0:WC_Product,1:int}> $items  Product and quantity pairs.
	 */
	public static function cart_lead( string $choice, array $items ): int {
		$setting = (int) Settings::get( 'pickup' === $choice ? 'pickup_lead' : 'delivery_lead' );
		$lead    = $setting;
		foreach ( $items as $item ) {
			$days = (int) apply_filters( 'perfdd_item_lead_days', $setting, $item[0], $item[1] );
			$lead = max( $lead, min( self::MAX_LEAD, max( 0, $days ) ) );
		}
		return $lead;
	}

	/**
	 * Everything checkout needs to know about a cart.
	 *
	 * @param WC_Cart                 $cart           The cart.
	 * @param array<int|string,mixed> $chosen_methods Chosen shipping rate ids.
	 * @return array{ask:bool,choice:string,lead:int,label:string,offered:?array<string,mixed>}
	 */
	public static function for_cart( WC_Cart $cart, array $chosen_methods ): array {
		$choice = self::choice_for( $chosen_methods );
		$ask    = self::needs_date( $cart, $choice );
		$lead   = self::cart_lead( $choice, self::items_needing( $cart ) );
		$result = array(
			'ask'     => $ask,
			'choice'  => $choice,
			'lead'    => $lead,
			'label'   => Settings::label( $choice ),
			'offered' => null,
		);
		if ( $ask ) {
			$blog = get_current_blog_id();
			$key  = $choice . ':' . $lead;
			if ( ! isset( self::$offered[ $blog ][ $key ] ) ) {
				self::$offered[ $blog ][ $key ] = Calendar::offered( self::now(), wp_timezone(), self::calendar_rules( $choice, $lead ) );
			}
			$result['offered'] = self::without_full( self::$offered[ $blog ][ $key ], $choice );
		}
		return $result;
	}

	/**
	 * The windows offered on a date that are not full (SPEC F11). With no window limit set this is
	 * what Slots::offered() says.
	 *
	 * @param string $choice 'delivery' or 'pickup'.
	 * @param string $ymd    The date, Y-m-d.
	 * @return string[]
	 */
	public static function windows( string $choice, string $ymd ): array {
		$stored = Settings::get( $choice . '_slots' );
		$stored = is_array( $stored ) ? $stored : array();
		$day    = (int) ( new DateTimeImmutable( $ymd . ' 12:00:00', new DateTimeZone( 'UTC' ) ) )->format( 'N' );
		$found  = self::all_windows( $choice, $ymd );
		if ( array() === $found || ! self::window_limits_set( $stored ) ) {
			return $found;
		}
		$entries = array_filter(
			$stored,
			static fn( $slot ): bool => is_array( $slot ) && Slots::readable( array( $slot ) )
				&& ( empty( $slot['days'] ) || ! is_array( $slot['days'] ) || in_array( $day, $slot['days'], true ) )
		);
		$open    = Limits::open_slots( Counts::read(), $choice, $ymd, $entries );
		return array_values( array_intersect( $found, $open ) );
	}

	/**
	 * Move the dates that are full out of `dates` into `full` (SPEC F11).
	 *
	 * @param array<string,mixed> $offered What Calendar::offered() returned.
	 * @param string              $choice  'delivery' or 'pickup'.
	 * @return array<string,mixed>
	 */
	private static function without_full( array $offered, string $choice ): array {
		$offered['full'] = array();
		$limit           = self::date_limit( $choice );
		$required_slots  = self::slots_required( $choice );
		if ( null === $limit && ! $required_slots ) {
			return $offered;
		}
		$counts = Counts::read();
		$open   = array();
		foreach ( (array) $offered['dates'] as $ymd ) {
			$ymd = (string) $ymd;
			if ( self::is_full( $counts, $choice, $ymd, $limit, $required_slots ) ) {
				$offered['full'][] = $ymd;
			} else {
				$open[] = $ymd;
			}
		}
		$offered['dates']  = $open;
		$offered['status'] = array() === $open ? 'no_date' : 'ok';
		return $offered;
	}

	/**
	 * Whether a date is full: its order limit is reached, or, when a time is required, every window on it is full.
	 *
	 * @param array<string,mixed> $counts         The counts.
	 * @param string              $choice         'delivery' or 'pickup'.
	 * @param string              $ymd            The date, Y-m-d.
	 * @param int|null            $limit          The date limit, or null for none.
	 * @param bool                $required_slots Whether a time window is required and has limits.
	 */
	private static function is_full( array $counts, string $choice, string $ymd, ?int $limit, bool $required_slots ): bool {
		if ( Limits::date_full( $counts, $choice, $ymd, $limit ) ) {
			return true;
		}
		if ( ! $required_slots ) {
			return false;
		}
		$all = self::all_windows( $choice, $ymd );
		return array() !== $all && array() === self::windows( $choice, $ymd );
	}

	/** The most full dates "Check a date" lists (as Calendar::SKIPPED_LIMIT for the closed ones). */
	private const FULL_LIMIT = 60;

	/**
	 * What "Check a date" says for a choice, lead and moment: Calendar::explain() with the full dates left out
	 * (SPEC F8, F11). 'dates', 'first' and 'earliest' hold open dates only, and 'full' lists, in date order, the
	 * full dates passed before the fifth open date: date, taken, and the date limit (null when the date is full
	 * only because all its windows are). Records nothing.
	 *
	 * @param string            $choice The choice, 'delivery' or 'pickup'.
	 * @param int               $lead   The lead time in business days.
	 * @param DateTimeImmutable $moment The moment checked, in store time.
	 * @return array<string,mixed>
	 */
	public static function explain( string $choice, int $lead, DateTimeImmutable $moment ): array {
		$result   = Calendar::explain( $moment, wp_timezone(), self::calendar_rules( $choice, $lead ) );
		$limit    = self::date_limit( $choice );
		$required = self::slots_required( $choice );
		$counts   = Counts::read();
		$dates    = array();
		$full     = array();
		foreach ( (array) $result['dates'] as $ymd ) {
			$ymd = (string) $ymd;
			if ( ! self::is_full( $counts, $choice, $ymd, $limit, $required ) ) {
				$dates[] = $ymd;
				if ( 5 === count( $dates ) ) {
					break;
				}
				continue;
			}
			if ( count( $full ) < self::FULL_LIMIT ) {
				$by_date = Limits::date_full( $counts, $choice, $ymd, $limit );
				$full[]  = array(
					'date'  => $ymd,
					'taken' => (int) ( $counts[ $choice ][ $ymd ]['date'] ?? 0 ),
					'limit' => $by_date ? $limit : null,
				);
			}
		}
		$result['dates']    = $dates;
		$result['first']    = $dates;
		$result['earliest'] = $dates[0] ?? null;
		$result['status']   = array() === $dates ? 'no_date' : 'ok';
		$result['full']     = $full;
		return $result;
	}

	/**
	 * The windows on a date that are full, of those offered on it at the moment checked (SPEC F11, "Check a date").
	 *
	 * @param string   $choice  'delivery' or 'pickup'.
	 * @param string   $ymd     The date, Y-m-d.
	 * @param string[] $offered The windows offered on the date.
	 * @return array<int,array{window:string,taken:int,limit:int}>
	 */
	public static function full_windows( string $choice, string $ymd, array $offered ): array {
		$stored = Settings::get( $choice . '_slots' );
		return Limits::full_windows( Counts::read(), $choice, $ymd, is_array( $stored ) ? $stored : array(), $offered );
	}

	/**
	 * The order limit per date for a choice.
	 *
	 * @param string $choice 'delivery' or 'pickup'.
	 * @return int|null Null for no limit.
	 */
	private static function date_limit( string $choice ): ?int {
		$limit = Settings::get( $choice . '_limit' );
		return null === $limit ? null : (int) $limit;
	}

	/**
	 * Whether a time window is required and some window has a limit.
	 *
	 * @param string $choice 'delivery' or 'pickup'.
	 */
	private static function slots_required( string $choice ): bool {
		return 'required' === Settings::get( 'ask_slot' ) && self::window_limits_set( (array) Settings::get( $choice . '_slots' ) );
	}

	/**
	 * The windows on a date before any limit is applied.
	 *
	 * @param string $choice 'delivery' or 'pickup'.
	 * @param string $ymd    The date, Y-m-d.
	 * @return string[]
	 */
	private static function all_windows( string $choice, string $ymd ): array {
		$stored = Settings::get( $choice . '_slots' );
		$now    = self::now();
		$day    = (int) ( new DateTimeImmutable( $ymd . ' 12:00:00', new DateTimeZone( 'UTC' ) ) )->format( 'N' );
		return Slots::offered( is_array( $stored ) ? $stored : array(), $ymd, $day, $now->format( 'Y-m-d' ), $now->format( 'H:i' ) )['offered'];
	}

	/**
	 * Whether any window in the list has a limit.
	 *
	 * @param array<int,mixed> $slots Stored slots.
	 */
	private static function window_limits_set( array $slots ): bool {
		foreach ( $slots as $slot ) {
			if ( is_array( $slot ) && ! empty( $slot['limit'] ) ) {
				return true;
			}
		}
		return false;
	}
}
