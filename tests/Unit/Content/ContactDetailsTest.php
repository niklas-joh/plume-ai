<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Content;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plume\Content\ContactDetails;

class ContactDetailsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( $text ) => trim( strip_tags( (string) $text ) ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function swaps(): array {
		return [
			'a phone number'                 => [ '<p>Call 01632 960123.</p>', '<p>Call 01632 960999.</p>' ],
			'an international number'        => [ 'Ring +44 20 7946 0018', 'Ring +44 20 7946 0999' ],
			'a number with brackets'         => [ 'Phone (555) 123-4567', 'Phone (555) 123-9999' ],
			'an email address'               => [ 'Write to hello@example.test', 'Write to office@example.test' ],
			'an address with its postcode'   => [ '<p>1 High Street, AB1 2CD</p>', '<p>9 Mill Lane, EF3 4GH</p>' ],
			'a Dutch postcode'               => [ 'Kerkstraat 1, 1234 AB Utrecht', 'Dorpsweg 2, 5678 CD Zeist' ],
			'a number in a paragraph of two' => [ '<p>Open daily.</p><p>01632 960123</p>', '<p>Open daily.</p><p>01632 960999</p>' ],
		];
	}

	#[DataProvider( 'swaps' )]
	public function test_a_detail_replaced_by_another_is_a_swap( string $before, string $after ): void {
		$this->assertTrue( ContactDetails::swapped( $before, $after ) );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function no_swaps(): array {
		return [
			'the same words'               => [ 'Call 01632 960123', 'Call 01632 960123' ],
			'a number only spaced afresh'  => [ 'Call 01632 960123', 'Call 01632 96 01 23' ],
			'a number added'               => [ 'Call 01632 960123', 'Call 01632 960123 or 01632 960999' ],
			'a number taken out'           => [ 'Call 01632 960123 or 01632 960999', 'Call 01632 960123' ],
			'words around it changed'      => [ 'Please ring 01632 960123', 'Ring us on 01632 960123' ],
			'a postcode only spaced'       => [ 'AB1 2CD', 'AB12CD' ],
			'opening hours'                => [ 'Open 09.00 - 17.00', 'Open 10.00 - 18.00' ],
			'a date'                       => [ 'From 01-02-2026', 'From 03-04-2027' ],
			'a price'                      => [ 'Costs 1 250,00', 'Costs 1 500,00' ],
			'a sum after its currency'     => [ 'Price SEK 4500 1200', 'Price SEK 4700 1200' ],
			'a sum after accented words'   => [ 'ééééééééé: €4500 1200', 'ééééééééé: €4700 1200' ],
			'years in brackets'            => [ 'Our story (2019-2025)', 'Our story (2019-2026)' ],
			'a size'                       => [ 'Up to 1500 MB', 'Up to 2000 MB' ],
			'a year and its era'           => [ 'Founded 1998 AD', 'Founded 1999 AD' ],
			'a product code'               => [ 'Model 100200300', 'Model 100200999' ],
			"a picture's file name"        => [ '<img src="IMG-0412-555123.jpg" alt="Shop">', '<img src="IMG-0413-555999.jpg" alt="Shop">' ],
		];
	}

	#[DataProvider( 'no_swaps' )]
	public function test_anything_else_is_not_a_swap( string $before, string $after ): void {
		$this->assertFalse( ContactDetails::swapped( $before, $after ) );
	}
}
