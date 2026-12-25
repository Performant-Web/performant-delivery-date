<?php
/**
 * Calendar: day zero, the earliest and latest dates and the offered dates (SPEC F2).
 *
 * Pure functions: no WordPress call inside, so it is tested on its own.
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Date arithmetic for one rule set: open_days (ISO 1-7), closed, lead, cutoff, max_days.
 */
final class Calendar {

	/** Calendar days a search for the earliest date may go after day zero (SPEC §6). */
	public const SEARCH_LIMIT = 1830;

	/**
	 * Day zero: the store's date for the moment, or the next one at or after the cut-off.
	 *
	 * @param DateTimeImmutable $moment   The moment.
	 * @param DateTimeZone      $store_tz The store's time zone.
	 * @param string            $cutoff   'HH:MM', or '' for none.
	 * @throws InvalidArgumentException When the cut-off is malformed.
	 */
	public static function day_zero( DateTimeImmutable $moment, DateTimeZone $store_tz, string $cutoff ): string {
		if ( '' !== $cutoff && ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $cutoff ) ) {
			throw new InvalidArgumentException( 'Malformed cut-off.' );
		}
		$local = $moment->setTimezone( $store_tz );
		$ymd   = $local->format( 'Y-m-d' );
		if ( '' !== $cutoff && $local->format( 'H:i' ) >= $cutoff ) {
			return self::add_days( $ymd, 1 );
		}
		return $ymd;
	}

	/**
	 * Whether a date is an open day.
	 *
	 * @param string              $ymd   Date as Y-m-d.
	 * @param array<string,mixed> $rules The rule set.
	 * @throws InvalidArgumentException When the date is malformed.
	 */
	public static function is_open( string $ymd, array $rules ): bool {
		$date = self::parse( $ymd );
		if ( ! in_array( (int) $date->format( 'N' ), $rules['open_days'], true ) ) {
			return false;
		}
		return ! ClosedDates::is_closed( $ymd, $rules['closed'] );
	}

	/**
	 * The earliest date: the n-th open day after day zero (lead 0: day zero if open, else the next open day).
	 *
	 * @param string              $day_zero Day zero, Y-m-d.
	 * @param array<string,mixed> $rules    The rule set.
	 * @return string|null Null when none is found within the search limit.
	 */
	public static function earliest( string $day_zero, array $rules ): ?string {
		$need = max( 1, (int) $rules['lead'] );
		$ymd  = $day_zero;
		if ( 0 === (int) $rules['lead'] && self::is_open( $ymd, $rules ) ) {
			return $ymd;
		}
		for ( $i = 1; $i <= self::SEARCH_LIMIT; $i++ ) {
			$ymd = self::add_days( $ymd, 1 );
			if ( self::is_open( $ymd, $rules ) && 0 === --$need ) {
				return $ymd;
			}
		}
		return null;
	}

	/**
	 * The latest date: day zero plus max_days calendar days.
	 *
	 * @param string $day_zero Day zero, Y-m-d.
	 * @param int    $max_days Calendar days ahead.
	 */
	public static function latest( string $day_zero, int $max_days ): string {
		return self::add_days( $day_zero, $max_days );
	}

	/**
	 * Everything for one moment: day zero, earliest, latest and the offered dates.
	 *
	 * @param DateTimeImmutable   $moment   The moment.
	 * @param DateTimeZone        $store_tz The store's time zone.
	 * @param array<string,mixed> $rules    The rule set.
	 * @return array{status:string,day_zero:string,earliest:?string,latest:string,dates:string[]}
	 */
	public static function offered( DateTimeImmutable $moment, DateTimeZone $store_tz, array $rules ): array {
		$day_zero = self::day_zero( $moment, $store_tz, (string) $rules['cutoff'] );
		$earliest = self::earliest( $day_zero, $rules );
		$latest   = self::latest( $day_zero, (int) $rules['max_days'] );
		$dates    = array();

		if ( null !== $earliest && $earliest <= $latest ) {
			for ( $ymd = $earliest; $ymd <= $latest; $ymd = self::add_days( $ymd, 1 ) ) {
				if ( self::is_open( $ymd, $rules ) ) {
					$dates[] = $ymd;
				}
			}
		}

		return array(
			'status'   => array() === $dates ? 'no_date' : 'ok',
			'day_zero' => $day_zero,
			'earliest' => $earliest,
			'latest'   => $latest,
			'dates'    => $dates,
		);
	}

	/** Most dates "Not counted" lists. */
	private const SKIPPED_LIMIT = 60;

	/**
	 * Everything for one moment and why: offered() plus the store time, the cut-off, the first dates and the closed days passed.
	 *
	 * @param DateTimeImmutable   $moment   The moment.
	 * @param DateTimeZone        $store_tz The store's time zone.
	 * @param array<string,mixed> $rules    The rule set.
	 * @param int                 $count    How many offered dates to list in 'first'.
	 * @return array<string,mixed>
	 */
	public static function explain( DateTimeImmutable $moment, DateTimeZone $store_tz, array $rules, int $count = 5 ): array {
		$result     = self::offered( $moment, $store_tz, $rules );
		$store_time = $moment->setTimezone( $store_tz )->format( 'Y-m-d H:i' );
		$cutoff     = (string) $rules['cutoff'];
		$stop       = $result['earliest'] ?? self::add_days( $result['day_zero'], self::SKIPPED_LIMIT );
		$skipped    = array();
		$ymd        = $result['day_zero'];
		$listed     = 0;

		while ( $ymd < $stop && $listed < self::SKIPPED_LIMIT ) {
			$day = $ymd;
			$ymd = self::add_days( $ymd, 1 );
			if ( self::is_open( $day, $rules ) ) {
				continue;
			}
			$weekday = in_array( (int) self::parse( $day )->format( 'N' ), $rules['open_days'], true );
			++$listed;
			$skipped[] = array(
				'date'   => $day,
				'reason' => $weekday ? 'closed' : 'weekday',
			);
		}

		return array_merge(
			$result,
			array(
				'store_time'    => $store_time,
				'cutoff_passed' => '' !== $cutoff && substr( $store_time, 11 ) >= $cutoff,
				'first'         => array_slice( $result['dates'], 0, max( 0, $count ) ),
				'skipped'       => $skipped,
			)
		);
	}

	/**
	 * Add calendar days in UTC, which has no daylight saving, so one step is one date.
	 *
	 * @param string $ymd  Date as Y-m-d.
	 * @param int    $days Days to add.
	 */
	private static function add_days( string $ymd, int $days ): string {
		return self::parse( $ymd )->modify( sprintf( '%+d day', $days ) )->format( 'Y-m-d' );
	}

	/**
	 * Read a Y-m-d date at midnight UTC.
	 *
	 * @param string $ymd Date as Y-m-d.
	 * @throws InvalidArgumentException When malformed.
	 */
	private static function parse( string $ymd ): DateTimeImmutable {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd, new DateTimeZone( 'UTC' ) );
		if ( false === $date || $date->format( 'Y-m-d' ) !== $ymd ) {
			throw new InvalidArgumentException( 'Malformed date.' );
		}
		return $date;
	}
}
