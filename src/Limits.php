<?php
/**
 * Order limits: the count arithmetic and the full test for a date and a window (SPEC F11).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Pure: no WordPress call inside. The option is read and written by the caller; this class only
 * says what the counts become and whether a date or a window is full.
 */
final class Limits {

	/** The most dates the counts keep (SPEC §6 rule 9). */
	public const MAX_DATES = 1830;

	/**
	 * The counts with nothing in them yet.
	 *
	 * @return array{v:int,delivery:array<string,mixed>,pickup:array<string,mixed>}
	 */
	public static function empty_counts(): array {
		return array(
			'v'        => 1,
			'delivery' => array(),
			'pickup'   => array(),
		);
	}

	/**
	 * Whether a stored counts value can be read: version 1, both choices, and every date a real
	 * Y-m-d with a whole, non-negative count for the date and for each window.
	 *
	 * @param mixed $raw The stored value.
	 */
	public static function readable( $raw ): bool {
		if ( ! is_array( $raw ) || 1 !== ( $raw['v'] ?? null ) ) {
			return false;
		}
		foreach ( array( 'delivery', 'pickup' ) as $choice ) {
			if ( ! isset( $raw[ $choice ] ) || ! is_array( $raw[ $choice ] ) ) {
				return false;
			}
			foreach ( $raw[ $choice ] as $ymd => $day ) {
				if ( ! self::date_readable( $ymd, $day ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Add a delta (+1 or -1) to a date and, when given, to a window on it. A count never goes below
	 * zero, and a date with no count and no windows is removed.
	 *
	 * @param array<string,mixed> $counts The counts.
	 * @param string              $choice 'delivery' or 'pickup'.
	 * @param string              $ymd    The date, Y-m-d.
	 * @param string|null         $slot   The window text, HH:MM-HH:MM, or null for the date only.
	 * @param int                 $delta  +1 or -1.
	 * @return array<string,mixed>
	 */
	public static function add( array $counts, string $choice, string $ymd, ?string $slot, int $delta ): array {
		$day = $counts[ $choice ][ $ymd ] ?? self::empty_day();

		$day['date'] = max( 0, $day['date'] + $delta );
		if ( null !== $slot ) {
			$day['slots'] = self::bump( $day['slots'], $slot, $delta );
		}
		if ( 0 === $day['date'] && array() === $day['slots'] ) {
			unset( $counts[ $choice ][ $ymd ] );
		} else {
			$counts[ $choice ][ $ymd ] = $day;
		}
		return $counts;
	}

	/**
	 * Take one from the old place (when there is one) and add one to the new place. No limit is
	 * checked: an admin edit may go over a limit (SPEC F11).
	 *
	 * @param array<string,mixed> $counts  The counts.
	 * @param string              $choice  'delivery' or 'pickup'.
	 * @param string|null         $old_ymd Old date, or null when there was none.
	 * @param string|null         $old_slot Old window, or null.
	 * @param string|null         $new_ymd New date, or null.
	 * @param string|null         $new_slot New window, or null.
	 * @return array<string,mixed>
	 */
	public static function move( array $counts, string $choice, ?string $old_ymd, ?string $old_slot, ?string $new_ymd, ?string $new_slot ): array {
		if ( null !== $old_ymd ) {
			$counts = self::add( $counts, $choice, $old_ymd, $old_slot, -1 );
		}
		if ( null !== $new_ymd ) {
			$counts = self::add( $counts, $choice, $new_ymd, $new_slot, 1 );
		}
		return $counts;
	}

	/**
	 * Drop dates before the store's date, then keep at most MAX_DATES dates across both choices,
	 * the earliest first. A date on both choices counts once.
	 *
	 * @param array<string,mixed> $counts      The counts.
	 * @param string              $store_today The store's date, Y-m-d.
	 * @return array<string,mixed>
	 */
	public static function prune( array $counts, string $store_today ): array {
		$out = self::empty_counts();
		foreach ( array( 'delivery', 'pickup' ) as $choice ) {
			$out[ $choice ] = array_filter(
				(array) ( $counts[ $choice ] ?? array() ),
				static fn( string $ymd ): bool => $ymd >= $store_today,
				ARRAY_FILTER_USE_KEY
			);
		}
		$dates = array_unique( array_merge( array_keys( $out['delivery'] ), array_keys( $out['pickup'] ) ) );
		sort( $dates, SORT_STRING );
		$keep = array_flip( array_slice( $dates, 0, self::MAX_DATES ) );
		foreach ( array( 'delivery', 'pickup' ) as $choice ) {
			$out[ $choice ] = array_intersect_key( $out[ $choice ], $keep );
		}
		return $out;
	}

	/**
	 * Whether any limit is set: a date limit for either choice, or a window limit on any slot.
	 *
	 * @param array<string,mixed> $settings The stored settings.
	 */
	public static function any( array $settings ): bool {
		if ( ! empty( $settings['delivery_limit'] ) || ! empty( $settings['pickup_limit'] ) ) {
			return true;
		}
		foreach ( array( 'delivery_slots', 'pickup_slots' ) as $key ) {
			foreach ( (array) ( $settings[ $key ] ?? array() ) as $slot ) {
				if ( is_array( $slot ) && ! empty( $slot['limit'] ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether a date has reached its limit. No limit means never full.
	 *
	 * @param array<string,mixed> $counts The counts.
	 * @param string              $choice 'delivery' or 'pickup'.
	 * @param string              $ymd    The date, Y-m-d.
	 * @param int|null            $limit  The limit, or null for none.
	 */
	public static function date_full( array $counts, string $choice, string $ymd, ?int $limit ): bool {
		if ( null === $limit ) {
			return false;
		}
		return ( $counts[ $choice ][ $ymd ]['date'] ?? 0 ) >= $limit;
	}

	/**
	 * Whether a window on a date has reached its limit. No limit means never full.
	 *
	 * @param array<string,mixed> $counts The counts.
	 * @param string              $choice 'delivery' or 'pickup'.
	 * @param string              $ymd    The date, Y-m-d.
	 * @param string              $slot   The window text, HH:MM-HH:MM.
	 * @param int|null            $limit  The limit, or null for none.
	 */
	public static function slot_full( array $counts, string $choice, string $ymd, string $slot, ?int $limit ): bool {
		if ( null === $limit ) {
			return false;
		}
		return ( $counts[ $choice ][ $ymd ]['slots'][ $slot ] ?? 0 ) >= $limit;
	}

	/**
	 * The offered windows on a date that have reached their limit, with the orders taken and the limit (SPEC F11,
	 * "Check a date"). A window with no limit is never full; when entries give one window twice, the smaller limit applies.
	 *
	 * @param array<string,mixed> $counts  The counts.
	 * @param string              $choice  'delivery' or 'pickup'.
	 * @param string              $ymd     The date, Y-m-d.
	 * @param array<int,mixed>    $slots   Stored slot entries for the choice.
	 * @param string[]            $offered The windows offered on the date.
	 * @return array<int,array{window:string,taken:int,limit:int}>
	 */
	public static function full_windows( array $counts, string $choice, string $ymd, array $slots, array $offered ): array {
		$day  = (int) ( new DateTimeImmutable( $ymd . ' 12:00:00', new DateTimeZone( 'UTC' ) ) )->format( 'N' );
		$full = array();
		foreach ( $offered as $text ) {
			$limit = self::window_limit( $slots, $day, (string) $text );
			if ( null !== $limit && self::slot_full( $counts, $choice, $ymd, (string) $text, $limit ) ) {
				$full[] = array(
					'window' => (string) $text,
					'taken'  => (int) ( $counts[ $choice ][ $ymd ]['slots'][ $text ] ?? 0 ),
					'limit'  => $limit,
				);
			}
		}
		return $full;
	}

	/**
	 * The smallest limit among the entries for one window text that are offered on an ISO weekday; null for none.
	 *
	 * @param array<int,mixed> $slots Stored slot entries.
	 * @param int              $day   ISO weekday, 1 to 7.
	 * @param string           $text  The window, HH:MM-HH:MM.
	 */
	private static function window_limit( array $slots, int $day, string $text ): ?int {
		$limit = null;
		foreach ( $slots as $slot ) {
			if ( ! is_array( $slot ) || empty( $slot['limit'] ) || ! Slots::readable( array( $slot ) ) || Slots::text( $slot ) !== $text ) {
				continue;
			}
			if ( ! empty( $slot['days'] ) && is_array( $slot['days'] ) && ! in_array( $day, $slot['days'], true ) ) {
				continue;
			}
			$limit = null === $limit ? (int) $slot['limit'] : min( $limit, (int) $slot['limit'] );
		}
		return $limit;
	}

	/**
	 * The window texts on a date that are not full, in the order given. When two entries give the
	 * same window, the smaller limit applies.
	 *
	 * @param array<string,mixed> $counts The counts.
	 * @param string              $choice 'delivery' or 'pickup'.
	 * @param string              $ymd    The date, Y-m-d.
	 * @param array<int,mixed>    $slots  Slot entries offered on that date: from, to and an optional limit.
	 * @return string[]
	 */
	public static function open_slots( array $counts, string $choice, string $ymd, array $slots ): array {
		$limits = array();
		foreach ( $slots as $slot ) {
			$text            = Slots::text( $slot );
			$limit           = ! empty( $slot['limit'] ) ? (int) $slot['limit'] : null;
			$limits[ $text ] = self::smaller( $limits[ $text ] ?? null, $limit );
		}
		$open = array();
		foreach ( $limits as $text => $limit ) {
			if ( ! self::slot_full( $counts, $choice, $ymd, (string) $text, $limit ) ) {
				$open[] = (string) $text;
			}
		}
		return $open;
	}

	/**
	 * A date with no count yet.
	 *
	 * @return array{date:int,slots:array<string,int>}
	 */
	private static function empty_day(): array {
		return array(
			'date'  => 0,
			'slots' => array(),
		);
	}

	/**
	 * Add or take away from one window's count, dropping it at zero.
	 *
	 * @param array<string,int> $slots The window counts.
	 * @param string            $slot  The window text.
	 * @param int               $delta +1 or -1.
	 * @return array<string,int>
	 */
	private static function bump( array $slots, string $slot, int $delta ): array {
		$count = max( 0, ( $slots[ $slot ] ?? 0 ) + $delta );
		if ( 0 === $count ) {
			unset( $slots[ $slot ] );
		} else {
			$slots[ $slot ] = $count;
		}
		return $slots;
	}

	/**
	 * The smaller of two limits, where null means no limit.
	 *
	 * @param int|null $a One limit.
	 * @param int|null $b The other.
	 */
	private static function smaller( ?int $a, ?int $b ): ?int {
		if ( null === $a ) {
			return $b;
		}
		if ( null === $b ) {
			return $a;
		}
		return min( $a, $b );
	}

	/**
	 * Whether one date's entry is readable: a real Y-m-d, a whole date count and window counts.
	 *
	 * @param mixed $ymd The date key.
	 * @param mixed $day The entry for that date.
	 */
	private static function date_readable( $ymd, $day ): bool {
		if ( ! is_string( $ymd ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return false;
		}
		if ( ! is_array( $day ) || ! isset( $day['date'], $day['slots'] ) || ! is_int( $day['date'] ) || $day['date'] < 0 || ! is_array( $day['slots'] ) ) {
			return false;
		}
		foreach ( $day['slots'] as $count ) {
			if ( ! is_int( $count ) || $count < 0 ) {
				return false;
			}
		}
		return true;
	}
}
