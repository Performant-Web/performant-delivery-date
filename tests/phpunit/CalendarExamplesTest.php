<?php
/**
 * The worked examples W1 to W12 from tests/fixtures/calendar.json (SPEC F2).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Tests;

use DateTimeImmutable;
use DateTimeZone;
use Performant\DeliveryDate\Calendar;
use Performant\DeliveryDate\Rules;
use WP_UnitTestCase;

require_once __DIR__ . '/LabClock.php';

/**
 * Every line goes through Calendar directly and through the WordPress path.
 */
class CalendarExamplesTest extends WP_UnitTestCase {

	public function tear_down(): void {
		LabClock::reset();
		$this->assertFalse( has_filter( 'perfdd_now' ) );
		parent::tear_down();
	}

	/**
	 * One case per line and check.
	 *
	 * @return array<string,array{0:array<string,mixed>}>
	 */
	public static function examples(): array {
		$file = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/calendar.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$out  = array();
		foreach ( $file['examples'] as $line ) {
			if ( ! isset( $line['checks'][0]['rules'] ) ) {
				continue; // W13 to W16 are slot examples, run by SlotsTest.
			}
			foreach ( $line['checks'] as $i => $check ) {
				$out[ $line['id'] . '.' . ( $i + 1 ) ] = array( $check );
			}
		}
		return $out;
	}

	public function test_fixture_ids_include_w1_to_w12() {
		$file = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/calendar.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertSame( array_map( static fn( $n ) => 'W' . $n, range( 1, 12 ) ), array_slice( array_column( $file['examples'], 'id' ), 0, 12 ) );
	}

	/**
	 * One check straight through Calendar.
	 *
	 * @dataProvider examples
	 * @param array<string,mixed> $check One check.
	 */
	public function test_calendar_directly( array $check ) {
		$result = Calendar::offered( new DateTimeImmutable( $check['moment'] ), new DateTimeZone( $check['tz'] ), $check['rules'] );
		$this->assert_expected( $check['expect'], $result );
	}

	/**
	 * One check through the lab clock and the site's time zone.
	 *
	 * @dataProvider examples
	 * @param array<string,mixed> $check One check.
	 */
	public function test_through_wordpress( array $check ) {
		LabClock::set( $check['moment'], $check['tz'] );
		$result = Calendar::offered( Rules::now(), wp_timezone(), $check['rules'] );
		$this->assert_expected( $check['expect'], $result );
	}

	/**
	 * Compare the keys the fixture lists.
	 *
	 * @param array<string,mixed> $expect Fixture expectation.
	 * @param array<string,mixed> $result Calendar result.
	 */
	private function assert_expected( array $expect, array $result ): void {
		foreach ( array( 'status', 'day_zero', 'earliest', 'latest' ) as $key ) {
			$this->assertSame( $expect[ $key ], $result[ $key ], $key );
		}
		$this->assertSame( $expect['first'], array_slice( $result['dates'], 0, count( $expect['first'] ) ), 'first' );
		if ( isset( $expect['count'] ) ) {
			$this->assertCount( $expect['count'], $result['dates'] );
		}
	}
}
