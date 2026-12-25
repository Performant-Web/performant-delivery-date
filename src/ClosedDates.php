<?php
/**
 * Closed dates: store, check and expand single dates and ranges, every year included (SPEC F1, F2).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate;

use DateTimeImmutable;
use DateTimeZone;

/**
 * The check methods are pure (no WordPress call), so Calendar can use them freely.
 */
final class ClosedDates {

	public const OPTION   = 'perfdd_closed_dates';
	public const MAX_ROWS = 100;
	public const MAX_SPAN = 366;
	public const MAX_SCAN = 1830;

	/**
	 * The stored list, without entries that fail the checks (an option edited by hand).
	 *
	 * @return list<array{from:string,to:string,yearly:bool}>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		$list = array();
		foreach ( $stored as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$parsed = self::parse( $row );
			if ( null !== $parsed['entry'] ) {
				$list[] = $parsed['entry'];
			}
		}
		return array_slice( $list, 0, self::MAX_ROWS );
	}

	/**
	 * Check rows from the screen.
	 *
	 * @param array<int|string,mixed> $rows Rows with from, to and yearly.
	 * @return array{clean:list<array{from:string,to:string,yearly:bool}>,errors:array<int|string,string>}
	 */
	public static function validate( array $rows ): array {
		$clean  = array();
		$errors = array();
		foreach ( $rows as $index => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$parsed = self::parse( $row );
			if ( $parsed['blank'] ) {
				continue;
			}
			if ( null !== $parsed['error'] ) {
				$errors[ $index ] = $parsed['error'];
				continue;
			}
			$entry = $parsed['entry'];
			if ( null === $entry ) {
				continue;
			}
			$key           = $entry['from'] . '|' . $entry['to'] . '|' . (int) $entry['yearly'];
			$clean[ $key ] = $entry;
		}
		$unique = array_values( $clean );
		if ( count( $rows ) > self::MAX_ROWS && self::count_non_blank( $rows ) > self::MAX_ROWS ) {
			$errors['count'] = __( 'You can save up to 100 closed dates.', 'performant-delivery-date-for-woocommerce' );
		}
		usort(
			$unique,
			static fn( $a, $b ): int => array( $a['from'], $a['to'] ) <=> array( $b['from'], $b['to'] )
		);
		return array(
			'clean'  => $unique,
			'errors' => $errors,
		);
	}

	/**
	 * Save the list, all or nothing.
	 *
	 * @param array<int|string,mixed> $rows Rows from the screen.
	 * @return array<int|string,string> The errors; empty when saved.
	 */
	public static function save( array $rows ): array {
		$result = self::validate( $rows );
		if ( $result['errors'] ) {
			return $result['errors'];
		}
		update_option( self::OPTION, $result['clean'], false );
		return array();
	}

	/**
	 * Whether a date is closed.
	 *
	 * @param string                                         $ymd     Date as Y-m-d.
	 * @param list<array{from:string,to:string,yearly:bool}> $entries Entries as returned by all().
	 */
	public static function is_closed( string $ymd, array $entries ): bool {
		foreach ( $entries as $entry ) {
			if ( self::entry_closes( $ymd, $entry ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The closed dates from $from to $to inclusive, ascending; scans at most 1,830 days.
	 *
	 * @param string                                         $from    First date, Y-m-d.
	 * @param string                                         $to      Last date, Y-m-d.
	 * @param list<array{from:string,to:string,yearly:bool}> $entries Entries as returned by all().
	 * @return string[]
	 */
	public static function between( string $from, string $to, array $entries ): array {
		$day = self::date( $from );
		$end = self::date( $to );
		if ( null === $day || null === $end ) {
			return array();
		}
		$found = array();
		for ( $i = 0; $i < self::MAX_SCAN && $day <= $end; $i++ ) {
			$ymd = $day->format( 'Y-m-d' );
			if ( self::is_closed( $ymd, $entries ) ) {
				$found[] = $ymd;
			}
			$day = $day->modify( '+1 day' );
		}
		return $found;
	}

	/**
	 * Whether one entry closes a date.
	 *
	 * @param string              $ymd   Date as Y-m-d.
	 * @param array<string,mixed> $entry One entry.
	 */
	private static function entry_closes( string $ymd, array $entry ): bool {
		$from = (string) ( $entry['from'] ?? '' );
		$to   = (string) ( $entry['to'] ?? '' );
		if ( empty( $entry['yearly'] ) ) {
			return $from <= $ymd && $ymd <= ( '' !== $to ? $to : $from );
		}
		$day = substr( $ymd, 5 );
		if ( '' === $to ) {
			return substr( $from, 5 ) === $day;
		}
		$leap  = self::is_leap( (int) substr( $ymd, 0, 4 ) );
		$start = self::month_day( $from, $leap );
		$end   = self::month_day( $to, $leap );
		if ( $start <= $end ) {
			return $start <= $day && $day <= $end;
		}
		return $day >= $start || $day <= $end;
	}

	/**
	 * Month and day of a date, reading 29 February as 28 February in a year that is not a leap year.
	 *
	 * @param string $ymd  Date as Y-m-d.
	 * @param bool   $leap Whether the year being checked is a leap year.
	 */
	private static function month_day( string $ymd, bool $leap ): string {
		$md = substr( $ymd, 5 );
		return ( '02-29' === $md && ! $leap ) ? '02-28' : $md;
	}

	/**
	 * Whether a year is a leap year.
	 *
	 * @param int $year Year.
	 */
	private static function is_leap( int $year ): bool {
		return ( 0 === $year % 4 && 0 !== $year % 100 ) || 0 === $year % 400;
	}

	/**
	 * Count rows that are not blank.
	 *
	 * @param array<int|string,mixed> $rows Rows from the screen.
	 */
	private static function count_non_blank( array $rows ): int {
		$count = 0;
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && ! self::parse( $row )['blank'] ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Check one row.
	 *
	 * @param array<mixed> $row Row with from, to and yearly.
	 * @return array{blank:bool,entry:?array{from:string,to:string,yearly:bool},error:?string}
	 */
	private static function parse( array $row ): array {
		$from = isset( $row['from'] ) && is_string( $row['from'] ) ? trim( $row['from'] ) : '';
		$to   = isset( $row['to'] ) && is_string( $row['to'] ) ? trim( $row['to'] ) : '';
		if ( '' === $from && '' === $to ) {
			return array(
				'blank' => true,
				'entry' => null,
				'error' => null,
			);
		}
		$start = self::date( $from );
		$end   = '' === $to ? $start : self::date( $to );
		$error = null;
		if ( null === $start || null === $end ) {
			$error = __( 'Enter the date as YYYY-MM-DD.', 'performant-delivery-date-for-woocommerce' );
		} elseif ( $end < $start ) {
			$error = __( 'The end date must be on or after the start date.', 'performant-delivery-date-for-woocommerce' );
		} elseif ( $start->diff( $end )->days + 1 > self::MAX_SPAN ) {
			$error = __( 'A closed range can be 366 days at most.', 'performant-delivery-date-for-woocommerce' );
		}
		return array(
			'blank' => false,
			'entry' => null === $error ? array(
				'from'   => $from,
				'to'     => $to,
				'yearly' => ! empty( $row['yearly'] ),
			) : null,
			'error' => $error,
		);
	}

	/**
	 * A real calendar date in strict Y-m-d form, or null.
	 *
	 * @param string $ymd Text to read.
	 */
	private static function date( string $ymd ): ?DateTimeImmutable {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd, new DateTimeZone( 'UTC' ) );
		return ( false !== $date && $date->format( 'Y-m-d' ) === $ymd ) ? $date : null;
	}
}
