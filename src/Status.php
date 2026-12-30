<?php
/**
 * Status: the lines of the header at the top of our screen (SPEC F8). It only reads.
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate;

/**
 * Works out what the owner should know: green, amber, red or grey, each with its words.
 */
final class Status {

	public const GUIDE = 'https://performantweb.com/guides/delivery-date-block-checkout';

	public const DAYS = 30;

	public const LIMIT = 20;

	/**
	 * The header's lines, worst first.
	 *
	 * @return list<array<string,string>>
	 */
	public static function lines(): array {
		if ( 'off' === Settings::get( 'ask' ) ) {
			return array(
				array(
					'colour' => 'grey',
					'text'   => __( 'Not asking for a date yet.', 'performant-delivery-date-for-woocommerce' ),
				),
			);
		}
		$lines = array_merge(
			self::block_line(),
			self::closed_line(),
			self::missing_line(),
			self::slot_missing_line(),
			self::slot_lines(),
			self::unchecked_line(),
			self::rebuilt_line(),
			self::flagged_line()
		);
		if ( array() === $lines ) {
			$lines[] = array(
				'colour' => 'green',
				'text'   => __( 'Shoppers choose a date at checkout.', 'performant-delivery-date-for-woocommerce' ),
			);
		}
		return $lines;
	}

	/**
	 * The worst colour among the lines: red, amber, grey or green.
	 */
	public static function worst(): string {
		$colours = array_column( self::lines(), 'colour' );
		foreach ( array( 'red', 'amber', 'grey' ) as $colour ) {
			if ( in_array( $colour, $colours, true ) ) {
				return $colour;
			}
		}
		return 'green';
	}

	/**
	 * Orders placed without a date in the last 30 days, newest first, at most 20, and the full count.
	 *
	 * @return array{count:int,entries:list<array{order:int,reason:string,at:string}>}
	 */
	public static function missing(): array {
		return self::limited( array( 'no_date', 'not_loaded' ) );
	}

	/**
	 * Orders placed without a time (the time field did not load) in the last 30 days, same shape as missing().
	 *
	 * @return array{count:int,entries:list<array{order:int,reason:string,at:string}>}
	 */
	public static function slot_missing(): array {
		return self::limited( array( 'slot_not_loaded' ) );
	}

	/**
	 * Orders placed without the order limit check because the lock was busy, same shape as missing().
	 *
	 * @return array{count:int,entries:list<array{order:int,reason:string,at:string}>}
	 */
	public static function unchecked(): array {
		return self::limited( array( 'lock_busy' ) );
	}

	/**
	 * The store date the order counts were last rebuilt after being unreadable, when it is within 30 days; else ''.
	 */
	public static function rebuilt_on(): string {
		$state = get_option( 'perfdd_status', array() );
		$on    = is_array( $state ) && is_string( $state['counts_rebuilt'] ?? null ) ? $state['counts_rebuilt'] : '';
		$limit = Rules::now()->modify( '-' . self::DAYS . ' days' )->format( 'Y-m-d' );
		return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $on ) && $on >= $limit ? $on : '';
	}

	/**
	 * The entries with one of these reasons: the full count and the first 20.
	 *
	 * @param array<int,string> $reasons Reasons to keep.
	 * @return array{count:int,entries:list<array{order:int,reason:string,at:string}>}
	 */
	private static function limited( array $reasons ): array {
		$kept = array_values(
			array_filter(
				self::missing_entries(),
				static function ( array $entry ) use ( $reasons ): bool {
					return in_array( $entry['reason'], $reasons, true );
				}
			)
		);
		return array(
			'count'   => count( $kept ),
			'entries' => array_slice( $kept, 0, self::LIMIT ),
		);
	}

	/**
	 * Every recorded entry of the last 30 days (the option holds at most 100), newest first.
	 *
	 * @return list<array{order:int,reason:string,at:string}>
	 */
	public static function missing_entries(): array {
		$state  = get_option( 'perfdd_status', array() );
		$list   = is_array( $state ) && is_array( $state['missing'] ?? null ) ? $state['missing'] : array();
		$oldest = Rules::now()->modify( '-' . self::DAYS . ' days' )->format( 'Y-m-d' );
		$kept   = array();
		foreach ( $list as $entry ) {
			if ( is_array( $entry ) && isset( $entry['order'], $entry['at'] ) && (string) $entry['at'] >= $oldest ) {
				$kept[] = array(
					'order'  => (int) $entry['order'],
					'reason' => in_array( $entry['reason'] ?? '', array( 'not_loaded', 'slot_not_loaded', 'lock_busy' ), true ) ? $entry['reason'] : 'no_date',
					'at'     => (string) $entry['at'],
				);
			}
		}
		usort(
			$kept,
			static function ( array $a, array $b ): int {
				return array( $b['at'], $b['order'] ) <=> array( $a['at'], $a['order'] );
			}
		);
		return $kept;
	}

	/**
	 * Red when the checkout block is in use and WooCommerce did not take our field.
	 *
	 * @return list<array<string,string>>
	 */
	private static function block_line(): array {
		if ( ! function_exists( 'wc_get_page_id' ) ) {
			return array();
		}
		$page = (int) wc_get_page_id( 'checkout' );
		if ( $page <= 0 || ! has_block( 'woocommerce/checkout', $page ) ) {
			return array();
		}
		$state = get_option( 'perfdd_status', array() );
		$error = is_array( $state ) && is_string( $state['block_field'] ?? null ) ? $state['block_field'] : '';
		if ( '' === $error && function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return array();
		}
		return array(
			array(
				'colour'    => 'red',
				'text'      => __( 'The date field is not in the block checkout.', 'performant-delivery-date-for-woocommerce' ),
				'cause'     => '' !== $error
					/* translators: %s: the message WooCommerce gave. */
					? sprintf( __( 'WooCommerce did not accept the field: %s.', 'performant-delivery-date-for-woocommerce' ), rtrim( $error, '.' ) )
					: __( 'This WooCommerce has no additional checkout fields.', 'performant-delivery-date-for-woocommerce' ),
				'fix'       => __( 'Update WooCommerce, then reload this page. Shoppers can still place orders, without a date.', 'performant-delivery-date-for-woocommerce' ),
				'link'      => self::GUIDE,
				'link_text' => __( 'Learn more', 'performant-delivery-date-for-woocommerce' ),
			),
		);
	}

	/**
	 * Amber when no date in the next 12 months is closed.
	 *
	 * @return list<array<string,string>>
	 */
	private static function closed_line(): array {
		$today = Rules::now();
		$end   = $today->modify( '+364 days' )->format( 'Y-m-d' );
		if ( array() !== ClosedDates::between( $today->format( 'Y-m-d' ), $end, ClosedDates::all() ) ) {
			return array();
		}
		return array(
			array(
				'colour' => 'amber',
				'text'   => __( 'No closed dates in the next 12 months: every open weekday is offered, holidays included.', 'performant-delivery-date-for-woocommerce' ),
			),
		);
	}

	/**
	 * Amber when orders in the last 30 days were placed without a date.
	 *
	 * @return list<array<string,string>>
	 */
	private static function missing_line(): array {
		$count = self::missing()['count'];
		if ( $count < 1 ) {
			return array();
		}
		return array(
			array(
				'colour'    => 'amber',
				'text'      => sprintf(
					/* translators: %d: number of orders. */
					_n( '%d order in the last 30 days was placed without a date.', '%d orders in the last 30 days were placed without a date.', $count, 'performant-delivery-date-for-woocommerce' ),
					$count
				),
				'link'      => '#perfdd-missing',
				'link_text' => __( 'See the orders', 'performant-delivery-date-for-woocommerce' ),
			),
		);
	}

	/**
	 * Amber when orders in the last 30 days were placed without a time because the time field did not load.
	 *
	 * @return list<array<string,string>>
	 */
	private static function slot_missing_line(): array {
		$count = self::slot_missing()['count'];
		if ( $count < 1 ) {
			return array();
		}
		return array(
			array(
				'colour'    => 'amber',
				'text'      => sprintf(
					/* translators: %d: number of orders. */
					_n( '%d order in the last 30 days was placed without a time because the time field did not load.', '%d orders in the last 30 days were placed without a time because the time field did not load.', $count, 'performant-delivery-date-for-woocommerce' ),
					$count
				),
				'link'      => '#perfdd-slot-missing',
				'link_text' => __( 'See the orders', 'performant-delivery-date-for-woocommerce' ),
			),
		);
	}

	/**
	 * Amber lines for time windows: a saved list that cannot be read, or a choice that is asked for a date and has none.
	 * An unreadable list is reported whatever 'ask' is, and replaces that choice's "has none" line.
	 *
	 * @return list<array<string,string>>
	 */
	private static function slot_lines(): array {
		if ( 'off' === Settings::get( 'ask_slot' ) ) {
			return array();
		}
		$ask   = Settings::get( 'ask' );
		$lines = array();
		foreach ( array( 'delivery', 'pickup' ) as $choice ) {
			if ( self::slots_unreadable( $choice ) ) {
				$lines[] = self::slot_line( $choice, true );
			} elseif ( in_array( $ask, array( 'both', $choice ), true ) && array() === Settings::get( $choice . '_slots' ) ) {
				$lines[] = self::slot_line( $choice, false );
			}
		}
		return $lines;
	}

	/**
	 * Whether a choice's saved window list is there but cannot be read. Settings reads such a list as none.
	 *
	 * @param string $choice 'delivery' or 'pickup'.
	 */
	private static function slots_unreadable( string $choice ): bool {
		$stored = get_option( Settings::OPTION, array() );
		$key    = $choice . '_slots';
		if ( ! is_array( $stored ) || ! array_key_exists( $key, $stored ) || array() === $stored[ $key ] ) {
			return false;
		}
		return ! Slots::readable( $stored[ $key ] );
	}

	/**
	 * The amber text for one choice's time windows: unreadable, or none.
	 *
	 * @param string $choice     'delivery' or 'pickup'.
	 * @param bool   $unreadable Whether the saved list cannot be read.
	 * @return array<string,string>
	 */
	private static function slot_line( string $choice, bool $unreadable ): array {
		if ( $unreadable ) {
			$text = 'pickup' === $choice
				? __( 'The saved pickup time windows cannot be read, so none are offered. Save them again below.', 'performant-delivery-date-for-woocommerce' )
				: __( 'The saved delivery time windows cannot be read, so none are offered. Save them again below.', 'performant-delivery-date-for-woocommerce' );
		} else {
			$text = 'pickup' === $choice
				? __( 'Time windows are on but pickup has none.', 'performant-delivery-date-for-woocommerce' )
				: __( 'Time windows are on but delivery has none.', 'performant-delivery-date-for-woocommerce' );
		}
		return array(
			'colour' => 'amber',
			'text'   => $text,
		);
	}

	/**
	 * Amber when orders hold a date that is no longer open.
	 *
	 * @return list<array<string,string>>
	 */
	private static function flagged_line(): array {
		$count = Flagger::find()['count'];
		if ( $count < 1 ) {
			return array();
		}
		return array(
			array(
				'colour'    => 'amber',
				'text'      => sprintf(
					/* translators: %d: number of orders. */
					_n( '%d order has a date that is no longer open.', '%d orders have a date that is no longer open.', $count, 'performant-delivery-date-for-woocommerce' ),
					$count
				),
				'link'      => '#perfdd-flagged',
				'link_text' => __( 'See the orders', 'performant-delivery-date-for-woocommerce' ),
			),
		);
	}

	/**
	 * Amber when orders in the last 30 days went through without the order limit check.
	 *
	 * @return list<array<string,string>>
	 */
	private static function unchecked_line(): array {
		$count = self::unchecked()['count'];
		if ( $count < 1 ) {
			return array();
		}
		return array(
			array(
				'colour'    => 'amber',
				'text'      => sprintf(
					/* translators: %d: number of orders. */
					_n( '%d order in the last 30 days was placed without the order limit check because the store was busy.', '%d orders in the last 30 days were placed without the order limit check because the store was busy.', $count, 'performant-delivery-date-for-woocommerce' ),
					$count
				),
				'link'      => '#perfdd-unchecked',
				'link_text' => __( 'See the orders', 'performant-delivery-date-for-woocommerce' ),
			),
		);
	}

	/**
	 * Amber for 30 days after the order counts could not be read and were rebuilt.
	 *
	 * @return list<array<string,string>>
	 */
	private static function rebuilt_line(): array {
		$on = self::rebuilt_on();
		if ( '' === $on ) {
			return array();
		}
		$utc  = new \DateTimeZone( 'UTC' );
		$time = (int) ( new \DateTimeImmutable( $on . ' 12:00:00', $utc ) )->format( 'U' );
		return array(
			array(
				'colour' => 'amber',
				'text'   => sprintf(
					/* translators: %s: a date. */
					__( 'The order counts could not be read and were rebuilt from the orders on %s.', 'performant-delivery-date-for-woocommerce' ),
					wp_date( Settings::date_format(), $time, $utc )
				),
			),
		);
	}
}
