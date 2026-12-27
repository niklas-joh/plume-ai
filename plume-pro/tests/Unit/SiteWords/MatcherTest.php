<?php
/**
 * Finding an address, phone number or email address however a page writes it.
 *
 * @package Plume\Pro\Tests
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\SiteWords;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plume\Pro\SiteWords\Fact;
use Plume\Pro\SiteWords\Matcher;
use Plume\Pro\SiteWords\Text;

class MatcherTest extends TestCase {

	private const OLD = '14 Mill Lane, Hopton ZZ1 4AB';
	private const NEW = '3 Station Road, Hopton ZZ1 4QT';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'wp_check_invalid_utf8' )->returnArg();
		Functions\when( 'is_email' )->alias( static fn( string $email ) => (bool) filter_var( $email, FILTER_VALIDATE_EMAIL ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * What a text reads after every hit is swapped.
	 */
	private static function swapped( Matcher $matcher, string $text ): string {
		foreach ( array_reverse( $matcher->find( $text ) ) as $hit ) {
			$text = substr_replace( $text, $hit['new'], $hit['at'], $hit['length'] );
		}

		return $text;
	}

	/**
	 * @dataProvider addresses
	 */
	#[DataProvider( 'addresses' )]
	public function test_an_address_is_found_however_it_is_written( string $text, string $after ): void {
		$this->assertSame( $after, self::swapped( new Matcher( Fact::ADDRESS, self::OLD, self::NEW ), $text ) );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function addresses(): array {
		return [
			'on one line'           => [ 'Visit 14 Mill Lane, Hopton ZZ1 4AB today.', 'Visit 3 Station Road, Hopton ZZ1 4QT today.' ],
			'a non breaking space'  => [ "At 14\u{00A0}Mill Lane.", "At 3\u{00A0}Station Road." ],
			'short street word'     => [ 'At 14 Mill Ln.', 'At 3 Station Rd.' ],
			'a comma after number'  => [ '14, Mill Lane', '3, Station Road' ],
			'capitals'              => [ '14 MILL LANE', '3 STATION ROAD' ],
			'the street alone'      => [ 'Parking on Mill Lane', 'Parking on Station Road' ],
			'postcode with a space' => [ 'Post to ZZ1 4AB', 'Post to ZZ1 4QT' ],
			'postcode without one'  => [ 'Post to ZZ14AB', 'Post to ZZ14QT' ],
		];
	}

	/**
	 * @dataProvider other_addresses
	 */
	#[DataProvider( 'other_addresses' )]
	public function test_another_address_that_looks_alike_is_left( string $text ): void {
		$this->assertSame( $text, self::swapped( new Matcher( Fact::ADDRESS, self::OLD, self::NEW ), $text ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function other_addresses(): array {
		return [
			'another number'     => [ '114 Mill Lane' ],
			'a range of numbers' => [ '12-14 Mill Lane' ],
			'another street'     => [ '14 Mill Lane East' ],
			'a longer name'      => [ 'Old Mill Lane' ],
			'the town alone'     => [ 'Hopton fair' ],
		];
	}

	/**
	 * @dataProvider numbers
	 */
	#[DataProvider( 'numbers' )]
	public function test_a_phone_number_is_written_the_way_the_page_wrote_it( string $old, string $new, string $text, string $after ): void {
		$this->assertSame( $after, self::swapped( new Matcher( Fact::PHONE, $old, $new ), $text ) );
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
	 */
	public static function numbers(): array {
		$old = '01632 960112';
		$new = '01632 960999';

		return [
			'as typed'                        => [ $old, $new, 'Call 01632 960112.', 'Call 01632 960999.' ],
			'with a country code'             => [ $old, $new, '+44 1632 960112', '+44 1632 960999' ],
			'in a link'                       => [ $old, $new, 'tel:+441632960112', 'tel:+441632960999' ],
			'in brackets'                     => [ $old, $new, '(01632) 960112', '(01632) 960999' ],
			'old one typed with country code' => [ '+44 1632 960112', $new, 'Call 01632 960112.', 'Call 01632 960999.' ],
			// Which country a number typed without a code belongs to is never assumed.
			'new one typed with country code' => [ $old, '+44 1632 960999', 'Call 01632 960112.', 'Call +44 1632 960999.' ],
		];
	}

	public function test_a_longer_number_is_left(): void {
		$matcher = new Matcher( Fact::PHONE, '01632 960112', '01632 960999' );

		$this->assertSame( [], $matcher->find( '101632 960112' ) );
		$this->assertSame( [], $matcher->find( '01632 9601123' ) );
	}

	public function test_only_the_whole_email_address_is_found(): void {
		$matcher = new Matcher( Fact::EMAIL, 'hello@hopper.test', 'shop@hopper.test' );

		$this->assertSame(
			'shop@hopper.test, nothello@hopper.test hello@hopper.test.uk shop@hopper.test.',
			self::swapped( $matcher, 'Hello@Hopper.test, nothello@hopper.test hello@hopper.test.uk hello@hopper.test.' )
		);
	}

	public function test_an_address_is_read_into_its_parts(): void {
		$this->assertSame(
			[
				'number'      => '14',
				'street'      => 'Mill Lane',
				'town'        => 'Hopton',
				'postcode'    => 'ZZ1 4AB',
				'number_last' => false,
			],
			Fact::address( self::OLD )
		);
		$this->assertSame( '14', Fact::address( 'Mill Lane 14, 10115 Berlin' )['number'] );
	}

	public function test_the_addresses_and_numbers_on_a_page_are_offered(): void {
		$this->assertContains( self::OLD, Fact::candidates( Fact::ADDRESS, 'Find us at 14 Mill Lane, Hopton ZZ1 4AB.' ) );
		$this->assertSame( [], Fact::candidates( Fact::PHONE, 'Born 1962-05-14.' ) );
	}

	public function test_a_new_detail_counts_as_said_only_when_the_person_typed_it(): void {
		$this->assertTrue( Fact::said( Fact::PHONE, '01632 960999', 'Our new number is 01632 960999, please change it' ) );
		$this->assertFalse( Fact::said( Fact::PHONE, '01632 960999', 'Please use the number on the leaflet' ) );
		$this->assertFalse( Fact::said( Fact::EMAIL, 'shop@hopper.test', '' ) );
	}

	public function test_a_page_is_read_into_sentences_attributes_and_block_settings(): void {
		$read = Text::read( '<!-- wp:paragraph --><p>Visit <a href="tel:+441632960112">us</a> at 14&nbsp;Mill Lane.</p><!-- /wp:paragraph --><!-- wp:social-link {"url":"mailto:hello@x.test","service":"mail"} /-->' );

		$this->assertSame( "Visit us at 14\u{00A0}Mill Lane.", trim( reset( $read['segments'] )['plain'] ) );
		$this->assertSame( 'core/paragraph', reset( $read['segments'] )['block'] );
		$this->assertSame( 'tel:+441632960112', $read['attributes'][0]['value'] );
		$this->assertSame( 'core/social-link', $read['comments'][0]['block'] );
	}
}
