<?php
/**
 * WP-CLI: check a date (SPEC F8).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate;

use DateTimeImmutable;
use DateTimeZone;

/**
 * `wp performant-dd check`: prints what "Check a date" on our screen shows, and records nothing.
 */
final class Cli {

	/**
	 * Register the command, when WP-CLI is running.
	 */
	public static function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'performant-dd check', array( self::class, 'check' ) );
		}
	}

	/**
	 * Says which delivery dates would be offered, and why, at a moment in store time. Records nothing.
	 *
	 * ## OPTIONS
	 *
	 * [--choice=<choice>]
	 * : delivery or pickup. Default delivery.
	 *
	 * [--lead=<n>]
	 * : Lead time in business days, 0 to 60. Default the saved lead time for the choice.
	 *
	 * [--at=<datetime>]
	 * : Store time as "Y-m-d H:i". Default now.
	 *
	 * ## EXAMPLES
	 *
	 *     wp performant-dd check --choice=delivery --lead=2 --at="2027-03-01 10:00"
	 *
	 * @param array<int,string>    $args  Positional arguments (none).
	 * @param array<string,string> $assoc Named arguments.
	 */
	public static function check( array $args, array $assoc ): void {
		unset( $args );
		$result = self::lines( $assoc );
		if ( ! $result['ok'] ) {
			\WP_CLI::error( $result['lines'][0] );
			return;
		}
		foreach ( $result['lines'] as $line ) {
			\WP_CLI::line( $line );
		}
	}

	/**
	 * The answer as plain lines; ok is false for bad input (then the first line is the message).
	 *
	 * @param array<string,mixed> $assoc choice, lead, at (all optional).
	 * @return array{ok:bool,lines:list<string>}
	 */
	public static function lines( array $assoc ): array {
		$choice = isset( $assoc['choice'] ) ? (string) $assoc['choice'] : 'delivery';
		if ( 'delivery' !== $choice && 'pickup' !== $choice ) {
			return self::fail( __( 'Choose delivery or pickup.', 'performant-delivery-date-for-woocommerce' ) );
		}
		$lead = isset( $assoc['lead'] ) ? trim( (string) $assoc['lead'] ) : (string) Settings::get( $choice . '_lead' );
		if ( ! preg_match( '/^(0|[1-9]\d?)$/', $lead ) || (int) $lead > 60 ) {
			return self::fail( __( 'Enter a lead time from 0 to 60 business days.', 'performant-delivery-date-for-woocommerce' ) );
		}
		$moment = Rules::now();
		if ( isset( $assoc['at'] ) ) {
			$moment = DateTimeImmutable::createFromFormat( '!Y-m-d H:i', (string) $assoc['at'], wp_timezone() );
			if ( false === $moment ) {
				$moment = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', (string) $assoc['at'], wp_timezone() );
			}
			if ( false === $moment ) {
				return self::fail( __( 'Enter a date and time.', 'performant-delivery-date-for-woocommerce' ) );
			}
		}
		$rules = Rules::calendar_rules( $choice, (int) $lead );
		$r     = Rules::explain( $choice, (int) $lead, $moment );
		/* translators: 1: date and time, 2: time zone name. */
		$lines = array( sprintf( __( 'Store time: %1$s (%2$s)', 'performant-delivery-date-for-woocommerce' ), $moment->format( 'Y-m-d H:i' ), wp_timezone_string() ) );
		return array(
			'ok'    => true,
			'lines' => array_merge( $lines, self::describe( $r, (string) $rules['cutoff'] ), self::window_lines( $r, $choice, $moment ) ),
		);
	}

	/**
	 * The time-window lines for the earliest date, when windows are asked for (SPEC F9).
	 *
	 * @param array<string,mixed> $r      The explain() result.
	 * @param string              $choice 'delivery' or 'pickup'.
	 * @param DateTimeImmutable   $moment The moment checked, in store time.
	 * @return list<string>
	 */
	private static function window_lines( array $r, string $choice, DateTimeImmutable $moment ): array {
		if ( 'ok' !== $r['status'] ) {
			return array();
		}
		$answer = Slots::answer( (string) Settings::get( 'ask_slot' ), (array) Settings::get( $choice . '_slots' ), (string) $r['earliest'], $moment->format( 'Y-m-d' ), $moment->format( 'H:i' ) );
		if ( null === $answer ) {
			return array();
		}
		$date = self::show_date( (string) $r['earliest'] );
		if ( ! $answer['has_windows'] ) {
			/* translators: %s: a date. */
			return array( sprintf( __( 'Time windows on %s: none set.', 'performant-delivery-date-for-woocommerce' ), $date ) );
		}
		$out = array();

		$full = Rules::full_windows( $choice, (string) $r['earliest'], $answer['offered'] );
		$open = array_values( array_diff( $answer['offered'], array_column( $full, 'window' ) ) );
		if ( $open ) {
			/* translators: 1: a date, 2: time windows as HH:MM-HH:MM, comma-separated. */
			$out[] = sprintf( __( 'Time windows on %1$s: %2$s', 'performant-delivery-date-for-woocommerce' ), $date, implode( ', ', $open ) );
		} else {
			/* translators: %s: a date. */
			$out[] = sprintf( __( 'Time windows on %s: none on this day.', 'performant-delivery-date-for-woocommerce' ), $date );
		}
		foreach ( $answer['started'] as $window ) {
			/* translators: %s: a time window, HH:MM-HH:MM. */
			$out[] = sprintf( __( '%s has started', 'performant-delivery-date-for-woocommerce' ), $window );
		}
		foreach ( $full as $window ) {
			/* translators: 1: a time window, HH:MM-HH:MM, 2: orders taken, 3: the limit. */
			$out[] = sprintf( __( '%1$s is full (%2$d of %3$d orders)', 'performant-delivery-date-for-woocommerce' ), $window['window'], $window['taken'], $window['limit'] );
		}
		return $out;
	}

	/**
	 * The lines for an explain() result.
	 *
	 * @param array<string,mixed> $r      The explain() result.
	 * @param string              $cutoff The cut-off, HH:MM, or ''.
	 * @return list<string>
	 */
	private static function describe( array $r, string $cutoff ): array {
		$out = array();
		if ( $r['cutoff_passed'] ) {
			/* translators: 1: the cut-off time, 2: the date counting starts on. */
			$out[] = sprintf( __( 'The cut-off (%1$s) had passed, so counting starts on %2$s.', 'performant-delivery-date-for-woocommerce' ), $cutoff, self::show_date( $r['day_zero'] ) );
		}
		if ( 'ok' === $r['status'] ) {
			/* translators: %s: a date. */
			$out[] = sprintf( __( 'Earliest date: %s', 'performant-delivery-date-for-woocommerce' ), self::show_date( $r['earliest'] ) );
			$out[] = __( 'Next offered dates:', 'performant-delivery-date-for-woocommerce' );
			foreach ( $r['first'] as $ymd ) {
				$out[] = '- ' . self::show_date( $ymd );
			}
		}
		if ( $r['skipped'] ) {
			$out[] = __( 'Not counted:', 'performant-delivery-date-for-woocommerce' );
			foreach ( $r['skipped'] as $skip ) {
				/* translators: %s: a date. */
				$format = 'weekday' === $skip['reason'] ? __( '%s (closed weekday)', 'performant-delivery-date-for-woocommerce' ) : __( '%s (closed date)', 'performant-delivery-date-for-woocommerce' );
				$out[]  = '- ' . sprintf( $format, self::show_date( $skip['date'] ) );
			}
		}
		foreach ( $r['full'] as $full ) {
			$out[] = self::full_line( $full );
		}
		if ( 'no_date' === $r['status'] ) {
			/* translators: 1: day zero, 2: the latest date. */
			$out[] = sprintf( __( 'No date can be offered between %1$s and %2$s. The field would not be required, and orders would go through without a date.', 'performant-delivery-date-for-woocommerce' ), self::show_date( $r['day_zero'] ), self::show_date( $r['latest'] ) );
			if ( null !== $r['earliest'] ) {
				/* translators: %s: a date. */
				$out[] = sprintf( __( 'The next open day is %s.', 'performant-delivery-date-for-woocommerce' ), self::show_date( $r['earliest'] ) );
			}
		}
		return $out;
	}

	/**
	 * A full date: "Full: <date> (n of m orders)", or "(all windows full)" when only its windows are full.
	 *
	 * @param array{date:string,taken:int,limit:?int} $full The full date, from Rules::explain().
	 */
	private static function full_line( array $full ): string {
		$date = self::show_date( $full['date'] );
		if ( null === $full['limit'] ) {
			/* translators: %s: a date. */
			return sprintf( __( 'Full: %s (all windows full)', 'performant-delivery-date-for-woocommerce' ), $date );
		}
		/* translators: 1: a date, 2: orders taken, 3: the limit. */
		return sprintf( __( 'Full: %1$s (%2$d of %3$d orders)', 'performant-delivery-date-for-woocommerce' ), $date, $full['taken'], $full['limit'] );
	}

	/**
	 * A failed answer.
	 *
	 * @param string $message What was wrong.
	 * @return array{ok:bool,lines:list<string>}
	 */
	private static function fail( string $message ): array {
		return array(
			'ok'    => false,
			'lines' => array( $message ),
		);
	}

	/**
	 * A date as "Thursday, 4 March 2027", never shifted by a time zone.
	 *
	 * @param string $ymd Date as Y-m-d.
	 */
	private static function show_date( string $ymd ): string {
		$utc = new DateTimeZone( 'UTC' );
		$ts  = (int) ( new DateTimeImmutable( $ymd . ' 12:00:00', $utc ) )->format( 'U' );
		return wp_date( 'l', $ts, $utc ) . ', ' . wp_date( Settings::date_format(), $ts, $utc );
	}
}
