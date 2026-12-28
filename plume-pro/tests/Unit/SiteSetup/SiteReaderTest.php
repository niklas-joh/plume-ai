<?php
/**
 * Unit tests for what is taken from a reading.
 *
 * @package Plume\Pro\Tests\Unit\SiteSetup
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\SiteSetup;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plume\Extension\Pages;
use Plume\Pro\SiteSetup\SetupQuestions;
use Plume\Pro\SiteSetup\SiteReader;

/**
 * What counts as found on a page, what is still asked, and how much is sent.
 */
class SiteReaderTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'wp_check_invalid_utf8' )->returnArg();
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( string $text ): string => trim( $text ) );
		Functions\when( 'is_email' )->alias( static fn( string $text ) => filter_var( $text, FILTER_VALIDATE_EMAIL ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string, 3: bool}>
	 */
	public static function answers(): array {
		return [
			'a list in another order'         => [ 'offer', 'Cakes, bread', 'We sell bread. And Cakes too.', true ],
			'a list with one thing not there' => [ 'offer', 'Cakes, wine', 'We sell Cakes.', false ],
			'a price on the page'             => [ 'offer', 'A loaf is 4.50', 'A loaf is 4.50 today.', true ],
			'another figure'                  => [ 'offer', 'A loaf is 450', 'A loaf is 4.50 today.', false ],
			'digits run together'             => [ 'phone', '01234567890', 'Call 01234 567 890.', false ],
			'a phone as written'              => [ 'phone', '01234 567 890', 'Call 01234 567 890.', true ],
			'words for a phone number'        => [ 'phone', 'Call us', 'Call us today.', false ],
			'an address spelled out'          => [ 'email', 'Ana at example.com', 'Write to Ana at example.com', false ],
			'an email address'                => [ 'email', 'ana@example.com', 'Write to ana@example.com today.', true ],
			'a dot moved'                     => [ 'email', 'an.a@example.com', 'Write to ana@example.com today.', false ],
			'a tapped question'               => [ 'prices_shown', 'Bread', 'Bread', false ],
		];
	}

	#[DataProvider( 'answers' )]
	public function test_an_answer_counts_as_found_only_where_it_stands_on_its_page( string $id, string $words, string $page, bool $counts ): void {
		if ( ! method_exists( Pages::class, 'stands_in' ) ) {
			$this->markTestSkipped( 'This copy of Plume AI cannot replace pages, so sites are never read.' );
		}
		Functions\stubTranslationFunctions();

		$found = SetupQuestions::found(
			[
				[
					'id'    => $id,
					'words' => $words,
					'page'  => 1,
				],
			],
			[ 1 => $page ]
		);

		$this->assertSame( $counts, isset( $found[ $id ] ) );
	}

	public function test_an_answer_is_not_taken_from_a_page_that_was_not_sent(): void {
		Functions\stubTranslationFunctions();

		$found = SetupQuestions::found(
			[
				[
					'id'    => 'offer',
					'words' => 'Bread',
					'page'  => 2,
				],
			],
			[ 1 => 'Bread' ]
		);

		$this->assertSame( [], $found );
	}

	public function test_what_was_found_or_settled_is_not_asked_and_an_unsaid_offer_comes_first(): void {
		$this->assertSame( [ 'offer', 'area', 'story' ], SetupQuestions::left_to_ask( [ 'area', 'prices_shown', 'story', 'people' ], [ 'prices_shown' ], [] ) );
		$this->assertSame( [ 'people' ], SetupQuestions::left_to_ask( [ 'offer', 'area', 'people' ], [], [ 'offer', 'area' ] ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function scripts(): array {
		return [
			'Greek'    => [ 'Ψωμί και γλυκά κάθε πρωί. ' ],
			'Japanese' => [ '毎朝パンとお菓子を焼いています。' ],
		];
	}

	#[DataProvider( 'scripts' )]
	public function test_words_are_cut_by_bytes_without_breaking_a_letter( string $line ): void {
		$cut = SiteReader::cut( str_repeat( $line, 100 ), 1200 );

		$this->assertLessThanOrEqual( 1200, strlen( $cut ) );
		$this->assertGreaterThan( 1000, strlen( $cut ) );
		$this->assertTrue( mb_check_encoding( $cut, 'UTF-8' ) );
	}

	public function test_reading_more_costs_more_and_never_less_than_the_least(): void {
		$this->assertSame(
			[
				'low'  => 4,
				'high' => 6,
			],
			SiteReader::estimate( 0 )
		);
		$this->assertSame( 10, SiteReader::estimate( 12000 )['high'] );
	}
}
