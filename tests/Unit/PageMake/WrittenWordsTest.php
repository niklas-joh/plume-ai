<?php
/**
 * Unit tests for what a page written for an add-on may hold.
 *
 * @package Plume\Tests\Unit\PageMake
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\PageMake;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plume\PageMake\WrittenWords;

/**
 * Only the pages of the set, and what the person typed, may be linked or written as contact details.
 */
class WrittenWordsTest extends TestCase {

	private const KNOWN = 'Ring 020 7946 0018 or write to anna@mine.example. See https://mine.example/menu?day=1#lunch and www.old.example and https://mine.example';

	private const LINKS = [ 'p2' => 'Services' ];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_post_meta' )->justReturn( 'Call 0701 234 567' );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * One section holding a text.
	 *
	 * @param string $text Text.
	 * @return array<int, array<string, string>>
	 */
	private static function section( string $text ): array {
		return [
			[
				'type'  => 'text',
				'tone'  => 'plain',
				'title' => 'Hello',
				'text'  => $text,
			],
		];
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function allowed(): array {
		return [
			'a page of the set'              => [ 'See [our work](/plume-page-p2/) today.' ],
			'a typed link, whole'            => [ 'The [menu](https://mine.example/menu?day=1#lunch).' ],
			'a typed site with a slash'      => [ 'Read [more](https://mine.example/).' ],
			'a typed email link'             => [ '[Write](mailto:Anna@mine.example)' ],
			'a typed number to dial'         => [ '[Ring](tel:02079460018)' ],
			'typed details in words'         => [ 'Ring 020 7946 0018, mail anna@mine.example or see www.old.example.' ],
			'a typed site without https'     => [ 'Find us on mine.example.' ],
			'years'                          => [ 'We were there 2019 - 2024.' ],
			'hours'                          => [ 'Open 09.00-17.00 and 0900-1700 daily.' ],
			'a price with a space'           => [ 'From 1 200 000 SEK, or $1234567.' ],
			'a date'                         => [ 'Closed until 2026-01-07.' ],
			'sizes and short forms'          => [ 'Boards of 3.5mm, e.g. oak. Come at 9 a.m.' ],
			'two sentences run together'     => [ 'We are open.We are here.' ],
			'a bracket that is not a link'   => [ 'Prices \[sic](see below)' ],
		];
	}

	#[DataProvider( 'allowed' )]
	public function test_what_may_be_there_is_left_alone( string $text ): void {
		$this->assertSame( [], WrittenWords::problems( self::section( $text ), self::LINKS, self::KNOWN ) );
		$this->assertSame( self::section( $text ), WrittenWords::mend( self::section( $text ), self::LINKS, self::KNOWN )['sections'] );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function mended(): array {
		return [
			'another site of ours'            => [ '[About](/about/)', 'About' ],
			'a page not in the list'          => [ '[Prices](/plume-page-p9/)', 'Prices' ],
			'an unsafe scheme'                => [ '[Menu](http://mine.example)', 'Menu' ],
			'the known address inside another' => [ '[x](https://evil.example/?x=https://mine.example)', 'x' ],
			'a longer host'                   => [ 'See mine.example.evil.com now', 'See [web address] now' ],
			'another query'                   => [ '[x](https://mine.example/menu?day=2#lunch)', 'x' ],
			'a message written for them'      => [ '[Write](mailto:anna@mine.example?subject=Hi)', 'Write' ],
			'another mailbox'                 => [ 'Mail bob@mine.example.', 'Mail [email address].' ],
			'part of a longer mailbox'        => [ 'Mail joanna@mine.example', 'Mail [email address]' ],
			'another number'                  => [ 'Ring 0701-234 567!', 'Ring [phone number]!' ],
			'a number in three threes'        => [ 'Ring 612 345 678', 'Ring [phone number]' ],
			'part of a longer number'         => [ 'Ring 020 7946 00180', 'Ring [phone number]' ],
			'a number before a bracket'       => [ 'Ring 0701234567(day)', 'Ring [phone number] (day)' ],
			'a bare domain'                   => [ 'Visit evil.shop/buy today', 'Visit [web address] today' ],
			'words that show an address'      => [ '[www.evil.example](/plume-page-p2/)', '[web address]' ],
			'a link after an escaped bracket' => [ '\[a]([x](http://evil.example))', '\[a](x)' ],
		];
	}

	#[DataProvider( 'mended' )]
	public function test_what_may_not_be_there_is_reported_and_taken_out( string $text, string $left ): void {
		$this->assertNotSame( [], WrittenWords::problems( self::section( $text ), self::LINKS, self::KNOWN ) );
		$this->assertSame( $left, WrittenWords::mend( self::section( $text ), self::LINKS, self::KNOWN )['sections'][0]['text'] );
	}

	public function test_a_taken_detail_is_listed_to_fill_in_once(): void {
		$mended = WrittenWords::mend( self::section( 'bob@evil.example, eve@evil.example' ), [], '' );

		$this->assertSame(
			[
				[
					'label' => 'Email address',
					'text'  => '[email address]',
				],
			],
			$mended['to_check']
		);
	}

	public function test_every_part_of_a_section_is_read_and_fixed_values_are_left(): void {
		$sections = [
			[
				'type'    => 'media',
				'tone'    => 'plain',
				'layout'  => 'picture_left',
				'title'   => 'Ring 0701234567',
				'detail'  => 'bob@evil.example',
				'points'  => [ 'evil.example' ],
				'items'   => [
					[
						'title'  => 'Phone',
						'text'   => '0701234567',
						'points' => [ '[x](/x/)' ],
					],
				],
				'picture' => [
					'id'  => 4,
					'alt' => '',
				],
			],
		];

		$got = WrittenWords::mend( $sections, [], '' )['sections'][0];

		$this->assertSame( 'Ring [phone number]', $got['title'] );
		$this->assertSame( '[email address]', $got['detail'] );
		$this->assertSame( [ '[web address]' ], $got['points'] );
		$this->assertSame( '[phone number]', $got['items'][0]['text'] );
		$this->assertSame( [ 'x' ], $got['items'][0]['points'] );
		// The library's own description would otherwise be used as it is.
		$this->assertSame( 'Call [phone number]', $got['picture']['alt'] );
		$this->assertSame( 'picture_left', $got['layout'] );
	}

	public function test_a_call_to_action_without_its_button_becomes_text_or_goes(): void {
		$buttons = [
			[
				'label' => 'Go',
				'link'  => '/elsewhere/',
			],
		];
		$action  = [
			'type'    => 'call_to_action',
			'tone'    => 'accent',
			'title'   => 'Come in',
			'buttons' => $buttons,
		];

		$got = WrittenWords::mend( [ $action + [ 'text' => 'Soon.' ], $action ], [], '' )['sections'];

		$this->assertSame(
			[
				[
					'type'  => 'text',
					'tone'  => 'accent',
					'title' => 'Come in',
					'text'  => 'Soon.',
				],
			],
			$got
		);
	}

	public function test_without_typed_words_only_links_to_unwanted_pages_go(): void {
		$text = 'Ring 0701234567, [mail](mailto:a@b.example), [prices](/plume-page-p9/) or [work](/plume-page-p2/).';

		$got = WrittenWords::mend( self::section( $text ), self::LINKS, null )['sections'][0]['text'];

		$this->assertSame( 'Ring 0701234567, [mail](mailto:a@b.example), prices or [work](/plume-page-p2/).', $got );
	}
}
