<?php
/**
 * Calendar: day zero, earliest, latest and offered dates (SPEC F2).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Tests;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Performant\DeliveryDate\Calendar;
use PHPUnit\Framework\TestCase;

/**
 * Covers Calendar.
 */
class CalendarTest extends TestCase {

	private function tz(): DateTimeZone {
		return new DateTimeZone( 'America/Toronto' );
	}

	private function local( string $local ): DateTimeImmutable {
		return new DateTimeImmutable( $local, $this->tz() );
	}

	/**
	 * Build a rule set.
	 *
	 * @param array<string,mixed> $over Overrides.
	 * @return array<string,mixed>
	 */
	private function rules( array $over = array() ): array {
		return array_merge(
			array(
				'open_days' => array( 1, 2, 3, 4, 5 ),
				'closed'    => array(),
				'lead'      => 1,
				'cutoff'    => '',
				'max_days'  => 60,
			),
			$over
		);
	}

	public function test_lead_in_open_days() {
		$r = Calendar::offered( $this->local( '2027-03-01 10:00' ), $this->tz(), $this->rules( array( 'lead' => 3 ) ) );
		$this->assertSame( '2027-03-04', $r['earliest'] );
		$this->assertSame( 'ok', $r['status'] );
	}

	public function test_cutoff_moves_day_zero() {
		$m = $this->local( '2027-03-01 15:00' );
		$r = Calendar::offered( $m, $this->tz(), $this->rules( array( 'cutoff' => '14:00' ) ) );
		$this->assertSame( '2027-03-02', $r['day_zero'] );
		$this->assertSame( '2027-03-03', $r['earliest'] );
	}

	public function test_clocks_go_forward_night() {
		$rules = $this->rules( array( 'open_days' => array( 1, 2, 3, 4, 5, 6, 7 ) ) );
		$r     = Calendar::offered( $this->local( '2027-03-13 23:30' ), $this->tz(), $rules );
		$this->assertSame( '2027-03-14', $r['earliest'] );
		$this->assertSame( '2027-03-15', $r['dates'][1] );
		foreach ( $r['dates'] as $i => $d ) {
			if ( $i > 0 ) {
				$prev = new DateTimeImmutable( $r['dates'][ $i - 1 ], new DateTimeZone( 'UTC' ) );
				$this->assertSame( $d, $prev->modify( '+1 day' )->format( 'Y-m-d' ) );
			}
		}
	}

	public function test_lead_zero_on_closed_day_zero() {
		$this->assertSame( '2027-03-08', Calendar::earliest( '2027-03-06', $this->rules( array( 'lead' => 0 ) ) ) );
		$this->assertSame( '2027-03-05', Calendar::earliest( '2027-03-05', $this->rules( array( 'lead' => 0 ) ) ) );
	}

	public function test_everything_closed_is_bounded() {
		$closed = array(
			array(
				'from'   => '2027-01-01',
				'to'     => '2027-12-31',
				'yearly' => true,
			),
		);
		$rules  = $this->rules( array( 'closed' => $closed ) );
		$r      = Calendar::offered( $this->local( '2027-03-01 10:00' ), $this->tz(), $rules );
		$this->assertSame( 'no_date', $r['status'] );
		$this->assertNull( $r['earliest'] );
		$this->assertSame( array(), $r['dates'] );
	}

	public function test_max_days_bounds() {
		$rules = $this->rules(
			array(
				'lead'     => 3,
				'max_days' => 1,
			)
		);
		$r     = Calendar::offered( $this->local( '2027-03-01 10:00' ), $this->tz(), $rules );
		$this->assertSame( 'no_date', $r['status'] );
		$this->assertSame( '2027-03-04', $r['earliest'] );
		$this->assertSame( '2027-03-02', $r['latest'] );

		$rules = $this->rules( array( 'open_days' => array( 1, 2, 3, 4, 5, 6, 7 ) ) );
		$r     = Calendar::offered( $this->local( '2027-03-01 10:00' ), $this->tz(), $rules );
		$this->assertLessThanOrEqual( 61, count( $r['dates'] ) );
	}

	public function test_utc_moment_uses_store_zone() {
		$m = new DateTimeImmutable( '2027-03-02T00:30:00Z' );
		$this->assertSame( '2027-03-01', Calendar::day_zero( $m, $this->tz(), '' ) );
	}

	public function test_malformed_input_throws() {
		$this->expectException( InvalidArgumentException::class );
		Calendar::day_zero( $this->local( '2027-03-01 10:00' ), $this->tz(), '25:99' );
	}

	public function test_source_is_pure() {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Calendar.php' );
		foreach ( array( 'apply_filters', 'get_option', 'wp_', '__(' ) as $needle ) {
			$this->assertStringNotContainsString( $needle, $src );
		}
	}

	public function test_explain_cutoff_passed_and_first_five() {
		$r = Calendar::explain( $this->local( '2027-03-01 15:00' ), $this->tz(), $this->rules( array( 'cutoff' => '14:00' ) ) );
		$this->assertTrue( $r['cutoff_passed'] );
		$this->assertSame( '2027-03-01 15:00', $r['store_time'] );
		$this->assertSame( '2027-03-02', $r['day_zero'] );
		$this->assertSame( '2027-03-03', $r['earliest'] );
		$this->assertSame( array( '2027-03-03', '2027-03-04', '2027-03-05', '2027-03-08', '2027-03-09' ), $r['first'] );
		$this->assertSame( array(), $r['skipped'] );
	}

	public function test_explain_skipped_weekdays_and_closed() {
		$moment = $this->local( '2027-03-05 10:00' );
		$r      = Calendar::explain( $moment, $this->tz(), $this->rules( array( 'lead' => 3 ) ) );
		$this->assertFalse( $r['cutoff_passed'] );
		$this->assertSame( '2027-03-10', $r['earliest'] );
		$this->assertSame(
			array(
				array(
					'date'   => '2027-03-06',
					'reason' => 'weekday',
				),
				array(
					'date'   => '2027-03-07',
					'reason' => 'weekday',
				),
			),
			$r['skipped']
		);

		$closed = array(
			array(
				'from'   => '2027-03-09',
				'to'     => '',
				'yearly' => false,
			),
		);
		$rules  = $this->rules(
			array(
				'lead'   => 3,
				'closed' => $closed,
			)
		);
		$r      = Calendar::explain( $moment, $this->tz(), $rules );
		$this->assertSame( '2027-03-11', $r['earliest'] );
		$this->assertSame( array( '2027-03-06', '2027-03-07', '2027-03-09' ), array_column( $r['skipped'], 'date' ) );
		$this->assertSame( 'closed', $r['skipped'][2]['reason'] );
	}

	public function test_explain_everything_closed_is_bounded() {
		$closed = array(
			array(
				'from'   => '2027-01-01',
				'to'     => '2027-12-31',
				'yearly' => true,
			),
		);
		$r      = Calendar::explain( $this->local( '2027-03-01 10:00' ), $this->tz(), $this->rules( array( 'closed' => $closed ) ) );
		$this->assertSame( 'no_date', $r['status'] );
		$this->assertCount( 60, $r['skipped'] );
	}
}
