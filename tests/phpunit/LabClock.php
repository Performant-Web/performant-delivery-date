<?php
/**
 * Lab clock: a fixed moment and store time zone for tests, over the perfdd_now filter (SPEC F2).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Tests;

use DateTimeImmutable;
use Performant\DeliveryDate\Rules;

/**
 * A test helper, not product code.
 */
final class LabClock {

	/**
	 * The filter callback while set.
	 *
	 * @var callable|null
	 */
	private static $callback = null;

	/**
	 * The time zone option before set().
	 *
	 * @var mixed
	 */
	private static $saved_tz = false;

	/**
	 * Fix the moment and the site's time zone.
	 *
	 * @param string $iso_moment A moment with its offset.
	 * @param string $tz         A time zone name.
	 */
	public static function set( string $iso_moment, string $tz ): void {
		self::reset();
		self::$saved_tz = get_option( 'timezone_string' );
		update_option( 'timezone_string', $tz );
		$moment         = new DateTimeImmutable( $iso_moment );
		self::$callback = static fn() => $moment;
		add_filter( 'perfdd_now', self::$callback );
		Rules::reset();
	}

	/**
	 * Remove the fixed moment and restore the time zone.
	 */
	public static function reset(): void {
		if ( null !== self::$callback ) {
			remove_filter( 'perfdd_now', self::$callback );
			self::$callback = null;
			update_option( 'timezone_string', self::$saved_tz );
		}
		Rules::reset();
	}
}
