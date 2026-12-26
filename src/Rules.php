<?php
/**
 * Rules: the request's moment, the choice, whether a cart needs a date, its lead time and dates (SPEC F2, F4).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate;

use DateTimeImmutable;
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
			$result['offered'] = self::$offered[ $blog ][ $key ];
		}
		return $result;
	}
}
