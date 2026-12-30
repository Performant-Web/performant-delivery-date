<?php
/**
 * Time windows: parse a slot line, check it, and say which are offered on a date (SPEC F9).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Pure: no WordPress call inside. Inputs come as arguments, as with Calendar, so the messages
 * here are plain English; the screen that shows them is the place to translate.
 */
final class Slots {

	public const MAX = 12;

	private const DAYS = array(
		'mon' => 1,
		'tue' => 2,
		'wed' => 3,
		'thu' => 4,
		'fri' => 5,
		'sat' => 6,
		'sun' => 7,
	);

	private const NAMES = array(
		1 => 'Monday',
		2 => 'Tuesday',
		3 => 'Wednesday',
		4 => 'Thursday',
		5 => 'Friday',
		6 => 'Saturday',
		7 => 'Sunday',
	);

	/**
	 * Parse the text box: one slot per line.
	 *
	 * @param string $text      The text, one slot per line.
	 * @param int[]  $open_days ISO weekdays open for this choice.
	 * @param string $choice    'delivery' or 'pickup'.
	 * @return array{slots: array<int,array{from:string,to:string,days:int[],limit?:int}>, errors: string[]}
	 */
	public static function parse( string $text, array $open_days, string $choice ): array {
		$slots  = array();
		$errors = array();
		$seen   = array();
		$count  = 0;
		foreach ( (array) preg_split( '/\r\n|\r|\n/', $text ) as $index => $line ) {
			$line = trim( (string) $line );
			if ( '' === $line ) {
				continue;
			}
			$number = $index + 1;
			++$count;
			if ( $count > self::MAX ) {
				$errors[] = sprintf( 'Line %d: use at most %d time windows.', $number, self::MAX );
				continue;
			}
			$result = self::parse_line( $line, $open_days, $choice );
			if ( is_string( $result ) ) {
				$errors[] = sprintf( 'Line %d: %s', $number, $result );
				continue;
			}
			$key = self::text( $result ) . ' ' . implode( ',', $result['days'] );
			if ( isset( $seen[ $key ] ) ) {
				$errors[] = sprintf( 'Line %d: this time window is already in the list.', $number );
				continue;
			}
			$seen[ $key ] = true;
			$slots[]      = $result;
		}
		return array(
			'slots'  => $errors ? array() : $slots,
			'errors' => $errors,
		);
	}

	/**
	 * Which windows are offered on a date, and which were left out for having started.
	 *
	 * @param array<int,mixed> $slots       Stored slots.
	 * @param string           $ymd         The date, Y-m-d.
	 * @param int              $weekday     ISO weekday of the date.
	 * @param string           $store_today The store's date, Y-m-d.
	 * @param string           $store_time  The store's time, HH:MM.
	 * @return array{offered: string[], started: string[]}
	 */
	public static function offered( array $slots, string $ymd, int $weekday, string $store_today, string $store_time ): array {
		$offered = array();
		$started = array();
		foreach ( $slots as $slot ) {
			if ( ! self::entry_readable( $slot ) ) {
				continue;
			}
			$days = isset( $slot['days'] ) && is_array( $slot['days'] ) ? $slot['days'] : array();
			if ( $days && ! in_array( $weekday, $days, true ) ) {
				continue;
			}
			if ( $ymd === $store_today && $slot['from'] <= $store_time ) {
				$started[] = self::text( $slot );
				continue;
			}
			$offered[] = self::text( $slot );
		}
		return array(
			'offered' => $offered,
			'started' => $started,
		);
	}

	/**
	 * What "Check a date" says about the windows on the earliest date; null when windows are not asked for.
	 *
	 * @param string           $ask         The ask_slot setting: off, optional or required.
	 * @param array<int,mixed> $slots       Stored slots for the choice.
	 * @param string           $ymd         The earliest date, Y-m-d.
	 * @param string           $store_today The store's date, Y-m-d.
	 * @param string           $store_time  The store's time, HH:MM.
	 * @return array{has_windows: bool, offered: string[], started: string[]}|null
	 */
	public static function answer( string $ask, array $slots, string $ymd, string $store_today, string $store_time ): ?array {
		if ( 'off' === $ask ) {
			return null;
		}
		$weekday = (int) ( new DateTimeImmutable( $ymd . ' 12:00:00', new DateTimeZone( 'UTC' ) ) )->format( 'N' );
		return array(
			'has_windows' => array() !== $slots,
		) + self::offered( $slots, $ymd, $weekday, $store_today, $store_time );
	}

	/**
	 * The canonical text of a slot, HH:MM-HH:MM.
	 *
	 * @param array<string,mixed> $slot A slot.
	 */
	public static function text( array $slot ): string {
		return $slot['from'] . '-' . $slot['to'];
	}

	/**
	 * Whether a stored list can be read: an array of entries that each have from and to.
	 *
	 * @param mixed $raw The stored value.
	 */
	public static function readable( $raw ): bool {
		if ( ! is_array( $raw ) ) {
			return false;
		}
		foreach ( $raw as $slot ) {
			if ( ! self::entry_readable( $slot ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether one stored entry has a readable from and to.
	 *
	 * @param mixed $slot One stored entry.
	 */
	private static function entry_readable( $slot ): bool {
		return is_array( $slot )
			&& isset( $slot['from'], $slot['to'] )
			&& is_string( $slot['from'] ) && 1 === preg_match( '/^\d\d:\d\d$/', $slot['from'] )
			&& is_string( $slot['to'] ) && 1 === preg_match( '/^\d\d:\d\d$/', $slot['to'] );
	}

	/**
	 * One line: a slot, or the error text.
	 *
	 * @param string $line      Trimmed line.
	 * @param int[]  $open_days Open ISO weekdays.
	 * @param string $choice    'delivery' or 'pickup'.
	 * @return array{from:string,to:string,days:int[],limit?:int}|string
	 */
	private static function parse_line( string $line, array $open_days, string $choice ) {
		if ( 1 !== preg_match( '/^(\d{1,2}):(\d{2})\s*-\s*(\d{1,2}):(\d{2})(?:\s+(\S.*))?$/', $line, $m ) ) {
			return 'use the form 09:00-12:00, or 09:00-12:00 Mon,Tue.';
		}
		$start = (int) $m[1] * 60 + (int) $m[2];
		$end   = (int) $m[3] * 60 + (int) $m[4];
		if ( $end > 1440 ) {
			return 'the end cannot be after 24:00.';
		}
		foreach ( array( $m[2], $m[4] ) as $minute ) {
			if ( ! in_array( $minute, array( '00', '15', '30', '45' ), true ) ) {
				return 'use minutes 00, 15, 30 or 45.';
			}
		}
		if ( $start >= $end ) {
			return 'the start must be before the end.';
		}
		$days  = array();
		$rest  = isset( $m[5] ) ? trim( $m[5] ) : '';
		$limit = null;
		if ( 1 === preg_match( '/(?:^|\s)([+-]?\.?\d[\d.]*)$/', $rest, $n ) ) {
			if ( 1 !== preg_match( '/^\d{1,4}$/', $n[1] ) || (int) $n[1] < 1 ) {
				return 'use a whole number from 1 to 9999 for the limit.';
			}
			$limit = (int) $n[1];
			$rest  = trim( substr( $rest, 0, -strlen( $n[1] ) ) );
		}
		if ( '' !== $rest ) {
			foreach ( (array) preg_split( '/\s*,\s*/', $rest ) as $name ) {
				$day = self::DAYS[ strtolower( (string) $name ) ] ?? null;
				if ( null === $day ) {
					return sprintf( '"%s" is not a weekday; use Mon to Sun.', $name );
				}
				if ( ! in_array( $day, $open_days, true ) ) {
					return sprintf( '%s is closed for %s.', self::NAMES[ $day ], $choice );
				}
				$days[ $day ] = $day;
			}
			sort( $days );
		}
		$slot = array(
			'from' => sprintf( '%02d:%02d', intdiv( $start, 60 ), $start % 60 ),
			'to'   => sprintf( '%02d:%02d', intdiv( $end, 60 ), $end % 60 ),
			'days' => $days,
		);
		if ( null !== $limit ) {
			$slot['limit'] = $limit;
		}
		return $slot;
	}
}
