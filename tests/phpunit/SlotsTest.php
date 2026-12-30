<?php
/**
 * Slots: parse, check and offer time windows (SPEC F9).
 *
 * @package Performant\DeliveryDate
 */

namespace Performant\DeliveryDate\Tests;

use Performant\DeliveryDate\Slots;
use PHPUnit\Framework\TestCase;

/**
 * Covers Slots without WordPress loaded.
 */
class SlotsTest extends TestCase {

	/**
	 * W13 to W16 from the fixture.
	 *
	 * @return array<string,array{0:array<string,mixed>}>
	 */
	public static function examples(): array {
		$file = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/calendar.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$out  = array();
		foreach ( $file['examples'] as $line ) {
			if ( isset( $line['checks'][0]['slots'] ) ) {
				$out[ $line['id'] ] = array( $line['checks'][0] );
			}
		}
		return $out;
	}

	public function test_fixture_has_w13_to_w16() {
		$this->assertSame( array( 'W13', 'W14', 'W15', 'W16' ), array_keys( self::examples() ) );
	}

	/**
	 * One case.
	 *
	 * @dataProvider examples
	 * @param array<string,mixed> $check One check.
	 */
	public function test_worked_examples( array $check ) {
		$today  = substr( $check['moment'], 0, 10 );
		$time   = substr( $check['moment'], 11, 5 );
		$result = Slots::offered( $check['slots'], $check['date'], $check['weekday'], $today, $time );
		$this->assertSame( $check['expect']['slots'], $result );
	}

	public function test_weekday_limited_slot() {
		$slots   = Slots::parse( '09:00-12:00 Mon,Tue', array( 1, 2, 3 ), 'delivery' )['slots'];
		$tuesday = Slots::offered( $slots, '2027-03-02', 2, '2027-03-01', '10:00' );
		$this->assertSame( array( '09:00-12:00' ), $tuesday['offered'] );
		$this->assertSame( array(), $tuesday['started'] );
		$this->assertSame( array(), Slots::offered( $slots, '2027-03-03', 3, '2027-03-01', '10:00' )['offered'] );
	}

	public function test_start_at_store_time_has_started_and_24_00_is_allowed() {
		$slots = Slots::parse( "10:00-11:00\n20:00 - 24:00", array( 1 ), 'delivery' );
		$this->assertSame( array(), $slots['errors'] );
		$r = Slots::offered( $slots['slots'], '2027-03-01', 1, '2027-03-01', '10:00' );
		$this->assertSame( array( '20:00-24:00' ), $r['offered'] );
		$this->assertSame( array( '10:00-11:00' ), $r['started'] );
	}

	public function test_tidy_input() {
		$r = Slots::parse( "\n  13:00-16:00  wed, MON\n\n09:00-12:00\r\n", array( 1, 3 ), 'pickup' );
		$this->assertSame( array(), $r['errors'] );
		$this->assertSame( array( 1, 3 ), $r['slots'][0]['days'] );
		$this->assertSame( '13:00-16:00', Slots::text( $r['slots'][0] ) );
		$this->assertSame( '09:00-12:00', Slots::text( $r['slots'][1] ) );
	}

	public function test_answer_is_null_when_windows_are_off() {
		$slots = Slots::parse( '09:00-12:00', array( 1 ), 'delivery' )['slots'];
		$this->assertNull( Slots::answer( 'off', $slots, '2027-03-01', '2027-03-01', '10:00' ) );
	}

	public function test_answer_offered_started_and_no_windows() {
		$slots  = Slots::parse( "09:00-12:00\n13:00-16:00 Tue", array( 1, 2 ), 'delivery' )['slots'];
		$monday = Slots::answer( 'optional', $slots, '2027-03-01', '2027-03-01', '10:00' );
		$this->assertTrue( $monday['has_windows'] );
		$this->assertSame( array(), $monday['offered'] );
		$this->assertSame( array( '09:00-12:00' ), $monday['started'] );
		$tuesday = Slots::answer( 'optional', $slots, '2027-03-02', '2027-03-01', '10:00' );
		$this->assertSame( array( '09:00-12:00', '13:00-16:00' ), $tuesday['offered'] );
		$this->assertSame( array(), $tuesday['started'] );
		$none = Slots::answer( 'required', array(), '2027-03-01', '2027-03-01', '10:00' );
		$this->assertFalse( $none['has_windows'] );
		$this->assertSame( array(), $none['offered'] );
	}

	/**
	 * Lines that must be refused.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function bad_lines(): array {
		return array(
			'no match'    => array( "09:00-12:00\nlunchtime", 'Line 2: use the form 09:00-12:00, or 09:00-12:00 Mon,Tue.' ),
			'start > end' => array( '12:00-09:00', 'Line 1: the start must be before the end.' ),
			'past 24:00'  => array( '09:00-24:15', 'Line 1: the end cannot be after 24:00.' ),
			'off grid'    => array( '09:10-10:00', 'Line 1: use minutes 00, 15, 30 or 45.' ),
			'duplicate'   => array( "09:00-12:00 Mon\n\n09:00-12:00 mon", 'Line 3: this time window is already in the list.' ),
			'closed day'  => array( '09:00-12:00 Sun', 'Line 1: Sunday is closed for delivery.' ),
			'limit zero'  => array( '09:00-12:00 0', 'Line 1: use a whole number from 1 to 9999 for the limit.' ),
			'limit big'   => array( '09:00-12:00 10000', 'Line 1: use a whole number from 1 to 9999 for the limit.' ),
			'limit dec'   => array( '09:00-12:00 Mon 2.5', 'Line 1: use a whole number from 1 to 9999 for the limit.' ),
			'limit sign'  => array( '09:00-12:00 -1', 'Line 1: use a whole number from 1 to 9999 for the limit.' ),
			'limit dup'   => array( "09:00-12:00 5\n09:00-12:00 3", 'Line 2: this time window is already in the list.' ),
			'not a day'   => array( '09:00-12:00 Funday', 'Line 1: "Funday" is not a weekday; use Mon to Sun.' ),
		);
	}

	/**
	 * One case.
	 *
	 * @dataProvider bad_lines
	 * @param string $text  Input.
	 * @param string $error Expected error.
	 */
	public function test_bad_lines_refuse_the_whole_list( string $text, string $error ) {
		$r = Slots::parse( $text, array( 1, 2, 3, 4, 5 ), 'delivery' );
		$this->assertSame( array( $error ), $r['errors'] );
		$this->assertSame( array(), $r['slots'] );
	}

	public function test_the_limit_is_the_last_word_and_optional() {
		$r = Slots::parse( "09:00-12:00 Mon,Tue 5\n13:00-14:00 7\n15:00-16:00", array( 1, 2, 3, 4, 5 ), 'delivery' );
		$this->assertSame( array(), $r['errors'] );
		$this->assertSame( array( 1, 2 ), $r['slots'][0]['days'] );
		$this->assertSame( 5, $r['slots'][0]['limit'] );
		$this->assertSame( array(), $r['slots'][1]['days'] );
		$this->assertSame( 7, $r['slots'][1]['limit'] );
		$this->assertArrayNotHasKey( 'limit', $r['slots'][2] );
	}

	public function test_thirteenth_line_is_refused_and_blank_lines_do_not_count() {
		$lines = array();
		for ( $i = 0; $i < 12; $i++ ) {
			$lines[] = sprintf( '%02d:00-%02d:15', $i, $i );
			$lines[] = '';
		}
		$this->assertSame( array(), Slots::parse( implode( "\n", $lines ), array( 1 ), 'delivery' )['errors'] );
		$lines[] = '12:00-12:15';
		$r       = Slots::parse( implode( "\n", $lines ), array( 1 ), 'delivery' );
		$this->assertSame( array( 'Line 25: use at most 12 time windows.' ), $r['errors'] );
	}

	public function test_readable() {
		$this->assertTrue( Slots::readable( array() ) );
		$this->assertTrue( Slots::readable( array( array( 'from' => '09:00', 'to' => '12:00' ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertFalse( Slots::readable( 'x' ) );
		$this->assertFalse( Slots::readable( array( array( 'from' => '09:00' ) ) ) );
	}

	public function test_source_is_pure() {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Slots.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		foreach ( array( 'apply_filters', 'get_option', 'wp_', '__(' ) as $needle ) {
			$this->assertStringNotContainsString( $needle, $src );
		}
	}
}
