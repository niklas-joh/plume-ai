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
use Plume\Extension\Pages;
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
			'short forms with dots'          => [ 'Ek, t.ex. till bord m.fl. saker, f.eks. her, p.ex. aqui, Dr.med. Berg.' ],
			'names of files and tools'       => [ 'Built with Node.js, see meny.pdf or photo.JPG? Yes.' ],
			'a range of dates'               => [ 'Vom 12.05.–15.08. geschlossen.' ],
			'a range of full dates'          => [ 'Open 1.5.2026–31.8.2026 and 01.05.2027 - 31.08.2027.' ],
			'hours with spaced dashes'       => [ 'Open 8.00 - 17.00 and 08.00 - 17.00.' ],
			'years with a spaced dash'       => [ 'We were there 1998 - 2024.' ],
			'prices with spaced dashes'      => [ 'From 1 000 - 2 000 or 500 - 1500 each, 100 000 - 200 000 kr.' ],
			'typed site before Japanese'     => [ '詳しくはhttps://mine.exampleをご覧ください' ],
			'typed site before marks'        => [ 'https://mine.example。 https://mine.example” https://mine.example» https://mine.example— https://mine.example،' ],
			'hours before words in brackets'  => [ 'Open 09.00 - 17.00 (24 hour line).' ],
			'two sets of hours'               => [ 'Open 08.00 - 12.00 13.00 - 17.00.' ],
			'hours before a date'             => [ 'Tue 08.00 - 17.00 2 April.' ],
			'hours before a year'             => [ '0900 - 1700 (2025)' ],
			'short forms with a title'        => [ 'By Dr.med. Berg, m.fl. and t.ex. bread.' ],
			'a range of large numbers'        => [ 'Seats 10 000-15 000 people.' ],
			'a range starting at a hundred'   => [ 'Seats 900-1 500 or 500 - 1 000 people.' ],
			'years before a count in brackets' => [ 'We traded 1990-2020 (30 years).' ],
			// Letters of scripts without spaces are never read as part of a domain, so this passes typed or not.
			'a domain in such a script'      => [ '詳しくは例え.jpへ' ],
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
			'a domain inside Japanese'        => [ '詳しくはevil.comをご覧ください', '詳しくは[web address]をご覧ください' ],
			'an address inside Japanese'      => [ '詳しくはhttps://evil.example/aをご覧ください', '詳しくは[web address]をご覧ください' ],
			'a mailbox inside Japanese'       => [ 'メールはbob@evil.comです', 'メールは[email address]です' ],
			'a number inside Japanese'        => [ '電話番号は03-1234-5678です', '電話番号は[phone number]です' ],
			'a number inside Chinese'         => [ '请致电13812345678联系', '请致电[phone number]联系' ],
			'a number inside Thai'            => [ 'โทร0812345678ครับ', 'โทร[phone number]ครับ' ],
			'a domain after a long vowel'     => [ 'サーバーevil.comです', 'サーバー[web address]です' ],
			'a link to a domain in such a script' => [ '詳しくはhttps://偽サイト.jp', '詳しくは[web address]' ],
			'a spaced dash after a bracket'   => [ 'Ring (0701) - 23 45 67', 'Ring [phone number]' ],
			'a capitalised domain'            => [ 'Visit Evil.Com today', 'Visit [web address] today' ],
			'a short name with a path'        => [ 'See x.com/foo now', 'See [web address] now' ],
			'a domain not typed'              => [ 'See other.example now', 'See [web address] now' ],
			'a spaced dash after a prefix'    => [ 'Ring 0701 - 234567', 'Ring [phone number]' ],
			'spaced dashes between pairs'     => [ 'Ring 01 - 23 - 45 - 67 - 89.', 'Ring [phone number].' ],
			'a spaced dash and spaces'        => [ 'Ring 070 - 123 45 67 today', 'Ring [phone number] today' ],
			'a number after hours'            => [ 'Open 09.00 - 17.00 070 123 45 67', 'Open 09.00 - 17.00 [phone number]' ],
			'a mobile prefix like a time'     => [ 'Ring 0730 - 12 34 56', 'Ring [phone number]' ],
			'a British domain'                => [ 'See evil.co.uk now', 'See [web address] now' ],
			'a New Zealand domain'            => [ 'See evil.co.nz now', 'See [web address] now' ],
			'a South African domain'          => [ 'See www2.evil.co.za now', 'See [web address] now' ],
			'a number in brackets after an amount' => [ 'Call 1 000 (0701 234 567 mobile)', 'Call [phone number] mobile)' ],
			'a chat link without a path'      => [ 'Write on wa.me or T.me today', 'Write on [web address] or [web address] today' ],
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

	public function test_a_description_of_only_spaces_is_none(): void {
		$sections = [
			[
				'type'    => 'media',
				'picture' => [
					'id'  => 4,
					'alt' => " \n ",
				],
			],
		];

		$this->assertSame( 'Call [phone number]', WrittenWords::mend( $sections, [], '' )['sections'][0]['picture']['alt'] );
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

	public function test_a_detail_that_stands_on_the_page_may_stay_as_words_and_makes_no_link(): void {
		$here = 'Ring 01353 555 123 or write to shop@mine.example.';
		$text = 'Ring 01353 555123, shop@mine.example or [ring](tel:01353555123).';

		$this->assertSame( 'Ring 01353 555123, shop@mine.example or ring.', WrittenWords::mend( self::section( $text ), [], '', $here )['sections'][0]['text'] );
		$this->assertCount( 1, WrittenWords::problems( self::section( 'Ring 01353 555123.' ), [], '' ) );
		$this->assertSame( [], WrittenWords::problems( self::section( 'Ring 01353 555123.' ), [], '', $here ) );
		$this->assertStringContainsString( 'page_today', WrittenWords::problems( self::section( 'Ring 0701234567.' ), [], '', $here )[0] );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function found(): array {
		return [
			'in another case'             => [ 'oak tables', 'We build Oak Tables to order.' ],
			'a list, part by part'        => [ "chairs, oak tables\nrepairs", 'Repairs. Oak tables and chairs.' ],
			'a price as written'          => [ '4.50', 'Coffee is £4.50 here.' ],
			'an amount with a comma'      => [ '1,200', 'Over 1,200 trees.' ],
			'words around a link'         => [ 'see our menu today', 'See [our menu](/plume-page-k1/) today' ],
			'an email only in a link'     => [ 'anna@mine.example', '[Email us](mailto:anna@mine.example)' ],
			'a number to dial'            => [ '01353 555 123', 'Call 01353 555 123.' ],
			'letters written unspaced'    => [ '植物', 'イーリーの植物園です' ],
			'greek'                       => [ 'καφές', 'Ο ΚΑΦΈς μας είναι καλός, καφές.' ],
		];
	}

	#[DataProvider( 'found' )]
	public function test_an_answer_that_stands_on_the_page_is_found( string $answer, string $words ): void {
		$this->assertTrue( Pages::stands_in( $answer, $words ) );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function not_found(): array {
		return [
			'digits without their dot'    => [ '450', 'Coffee is 4.50 here.' ],
			'a moved dot'                 => [ '45.0', 'Coffee is 4.50 here.' ],
			'joined digits'               => [ '450', 'Buy 4 50 packs.' ],
			'part of a word'              => [ 'oak', 'We like soaking.' ],
			'another order'               => [ 'tables oak', 'Oak tables.' ],
			'one part of a list missing'  => [ 'oak tables, chairs', 'Oak tables.' ],
			'a site read into an email'   => [ 'example.com', 'Ana at ana@example.com.' ],
			'a number that is not whole'  => [ '353 555 123', 'Call 01353 555 123.' ],
			'nothing'                     => [ ' , ', 'Oak tables.' ],
		];
	}

	#[DataProvider( 'not_found' )]
	public function test_an_answer_that_does_not_stand_on_the_page_is_not_found( string $answer, string $words ): void {
		$this->assertFalse( Pages::stands_in( $answer, $words ) );
	}

	public function test_ana_at_a_site_is_no_email_address(): void {
		$this->assertFalse( Pages::stands_in( 'ana@example.com', 'Ana at example.com' ) );
	}

	public function test_only_figures_that_are_new_are_listed(): void {
		$sections = [
			[
				'type'    => 'text',
				'tone'    => 'plain',
				'title'   => 'Since 1998',
				'text'    => 'Trees from £45, [see all](/plume-page-k1/). Over 300 kinds, 2 sites.',
				'columns' => 3,
				// A layout's name is not words.
				'variant' => 'cards-9',
				'buttons' => [
					[
						'label' => 'Ring 7 days',
						'link'  => '/plume-page-k2/',
					],
				],
			],
		];

		$this->assertSame( [ '300', '2', '7' ], WrittenWords::figures( $sections, 'Open since 1998, [prices](/plume-page-k2/). Trees 45.' ) );
	}
}
