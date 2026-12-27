<?php
/**
 * Unit tests for the plan of a new site.
 *
 * @package Plume\Pro\Tests\Unit\SiteSetup
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\SiteSetup;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Pro\SiteSetup\SetupQuestions;
use Plume\Pro\SiteSetup\SitePlan;

/**
 * Nothing the AI returns decides anything by itself, and answers can be taken back.
 */
class SitePlanTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubTranslationFunctions();
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $text ): string => trim( (string) preg_replace( '/\s+/', ' ', strip_tags( $text ) ) ) );
		Functions\when( 'wp_check_invalid_utf8' )->returnArg();
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( string $text ): string => trim( $text ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private static function page( string $kind, string $title ): array {
		return [
			'kind'    => $kind,
			'title'   => $title,
			'purpose' => 'For visitors.',
		];
	}

	/**
	 * A set-up holding the pages of a cleaned answer.
	 */
	private static function planned( array $pages, array $answers = [] ): array {
		$setup = [
			'pages'   => [],
			'answers' => $answers,
		];
		foreach ( $pages as $page ) {
			$setup = SitePlan::with_page( $setup, $page['kind'], $page['title'], $page['purpose'] );
		}

		return SitePlan::apply_rules( $setup );
	}

	private static function answered( array $setup, array $sent ): array {
		$setup['answers'] = SetupQuestions::answer( SetupQuestions::ids(), $setup['answers'], $sent );

		return SitePlan::apply_rules( $setup );
	}

	private static function wanted( array $setup ): array {
		return array_values( array_column( array_filter( SitePlan::ordered( $setup['pages'] ), static fn( array $page ): bool => $page['wanted'] ), 'kind' ) );
	}

	public function test_an_answer_is_cut_down_to_what_may_be_used(): void {
		$pages = [ self::page( 'contact', 'Find us' ), self::page( 'shop', 'Our <b>shop</b> [x]' ), self::page( 'other', 'Privacy policy' ), self::page( 'other', 'Terms and conditions' ), self::page( 'other', str_repeat( 'a', 80 ) ), 'nonsense', self::page( 'other', '' ) ];
		for ( $i = 0; $i < 9; $i++ ) {
			$pages[] = self::page( 'other', "Extra {$i}" );
		}
		$pages[] = self::page( 'home', 'Welcome' );

		$got = SitePlan::check(
			[
				'business'  => str_repeat( 'b', 90 ),
				'summary'   => "Two\nlines",
				'questions' => [ 'story', 'made_up', 'reach', 'story', 5, 'area', 'offer', 'people' ],
				'pages'     => $pages,
			]
		);

		$this->assertSame( str_repeat( 'b', 60 ), $got['business'] );
		$this->assertSame( 'Two lines', $got['summary'] );
		$this->assertSame( [ 'story', 'area', 'offer' ], $got['questions'] );
		$this->assertCount( SitePlan::MAX_PAGES, $got['pages'] );
		$this->assertSame( 'Welcome', $got['pages'][0]['title'] );
		$this->assertSame( 'Find us', $got['pages'][7]['title'] );
		$this->assertSame( [ 'Our shop x', str_repeat( 'a', 60 ) ], array_column( array_slice( $got['pages'], 1, 2 ), 'title' ) );
		$this->assertSame( 'other', $got['pages'][1]['kind'] );
	}

	public function test_home_and_contact_are_there_and_a_useless_pick_gives_the_standard_questions(): void {
		$got = SitePlan::check(
			[
				'questions' => [ 'made_up' ],
				'pages'     => [ self::page( 'services', 'Services' ) ],
			]
		);

		$this->assertSame( [ 'home', 'services', 'contact' ], array_column( $got['pages'], 'kind' ) );
		$this->assertSame( SetupQuestions::STANDARD, $got['questions'] );
	}

	public function test_an_answer_with_no_page_is_sent_back(): void {
		$this->assertInstanceOf( \WP_Error::class, SitePlan::check( [ 'pages' => [ self::page( 'other', 'Cookie notice' ) ] ] ) );
		$this->assertInstanceOf( \WP_Error::class, SitePlan::check( [] ) );
	}

	public function test_the_fallback_is_four_pages_and_the_standard_questions(): void {
		$fallback = SitePlan::fallback();

		$this->assertSame( [ 'Home', 'About', 'Services', 'Contact' ], array_column( $fallback['pages'], 'title' ) );
		$this->assertSame( [ 'offer', 'first_step', 'prices' ], $fallback['questions'] );
	}

	public function test_a_rule_adds_its_page_once_before_contact_and_takes_it_back(): void {
		$setup = self::planned( SitePlan::fallback()['pages'] );

		// Both add About, which is there already, and Prices, which is not.
		$setup = self::answered(
			$setup,
			[
				'story'  => 'Long ago.',
				'people' => 'Sam.',
				'prices' => 'fill',
			]
		);
		$this->assertSame( [ 'home', 'about', 'services', 'prices', 'contact' ], self::wanted( $setup ) );
		$this->assertCount( 5, $setup['pages'] );

		$setup = self::answered( $setup, [ 'prices' => 'none' ] );
		$this->assertSame( [ 'home', 'about', 'services', 'contact' ], self::wanted( $setup ) );

		// The same page comes back under its own name.
		$setup = self::answered( $setup, [ 'prices' => 'fill' ] );
		$this->assertSame( [ 'p1', 'p2', 'p3', 'p5', 'p4' ], array_keys( SitePlan::ordered( $setup['pages'] ) ) );
		$this->assertCount( 5, $setup['pages'] );
	}

	public function test_an_answer_drops_a_planned_page_until_it_changes(): void {
		$setup = self::planned( [ self::page( 'home', 'Home' ), self::page( 'menu', 'Menu' ) ] );

		$this->assertSame( [ 'home' ], self::wanted( self::answered( $setup, [ 'food_menu' => 'no' ] ) ) );
		$setup = self::answered( self::answered( $setup, [ 'food_menu' => 'no' ] ), [ 'food_menu' => '' ] );
		$this->assertSame( [ 'home', 'menu' ], self::wanted( $setup ) );
	}

	public function test_a_page_added_or_ticked_by_hand_is_never_dropped_and_home_stays(): void {
		$setup                           = self::planned( [ self::page( 'home', 'Home' ), self::page( 'menu', 'Menu' ) ] );
		$setup                           = SitePlan::with_page( $setup, 'other', 'Gallery', '', true );
		$setup['pages']['p1']['ticked']  = false;
		$setup['pages']['p2']['ticked']  = true;

		$setup = self::answered( $setup, [ 'food_menu' => 'no' ] );

		$this->assertSame( [ 'home', 'menu', 'other' ], self::wanted( $setup ) );
	}

	public function test_a_set_up_never_holds_more_than_ten_pages(): void {
		$setup = self::planned( array_fill( 0, 12, self::page( 'other', 'x' ) ) );

		$this->assertSame( 'p10', array_key_last( $setup['pages'] ) );
		$this->assertCount( 10, $setup['pages'] );
	}
}
