<?php
/**
 * What the AI's answer about a sentence may change.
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
use Plume\Pro\SiteWords\Judge;
use Plume\Pro\SiteWords\Matcher;

class JudgeTest extends TestCase {

	private const SENTENCE = 'Find us at <strong>14 Mill Lane</strong>, next to the old mill.';

	private const REVIEW = [
		'kind' => Fact::ADDRESS,
		'from' => '14 Mill Lane, Hopton ZZ1 4AB',
		'to'   => '3 Station Road, Hopton ZZ1 4QT',
	];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private static function guard( string $rewrite ): ?string {
		return Judge::guard( self::SENTENCE, $rewrite, self::REVIEW, new Matcher( Fact::ADDRESS, self::REVIEW['from'], self::REVIEW['to'] ) );
	}

	public function test_a_sentence_written_again_with_the_new_street_is_used(): void {
		$this->assertSame(
			'Find us at <strong>3 Station Road</strong>, by the station.',
			self::guard( 'Find us at <strong>3 Station Road</strong>, by the station.' )
		);
	}

	/**
	 * @dataProvider planted
	 */
	#[DataProvider( 'planted' )]
	public function test_a_sentence_that_adds_anything_is_not_used( string $rewrite ): void {
		$this->assertNull( self::guard( $rewrite ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function planted(): array {
		$start = 'Find us at <strong>3 Station Road</strong>, ';

		return [
			'a link'              => [ $start . '<a href="https://bad.example">here</a>.' ],
			'a script'            => [ $start . '<script>x()</script>.' ],
			'a shortcode'         => [ $start . '[gallery].' ],
			'a block comment'     => [ $start . '<!-- wp:html -->.' ],
			'a phone number'      => [ $start . 'call 0900 123456.' ],
			'a web address'       => [ $start . 'see bad-offers.com.' ],
			'another ending'      => [ $start . 'see bad-offers.club.' ],
			'an email address'    => [ $start . 'write to me@bad.example.' ],
			'the old address'     => [ 'Find us at <strong>3 Station Road</strong>, once 14 Mill Lane.' ],
			'no new street'       => [ 'Find us at <strong>our shop</strong>.' ],
			'much longer'         => [ $start . str_repeat( 'and we bake the finest bread in the whole county ', 3 ) . '.' ],
			'a different tag'     => [ 'Find us at <em>3 Station Road</em>.' ],
			'nothing at all'      => [ '' ],
		];
	}

	public function test_a_row_that_cannot_be_read_costs_only_its_own_sentence(): void {
		$rows = Judge::rows(
			[
				'places' => [
					[
						'n'       => 0,
						'verdict' => 'change',
					],
					[
						'n'       => 1,
						'verdict' => 'delete everything',
					],
					[
						'n'       => 2,
						'verdict' => 'change',
					],
					[
						'n'       => 2,
						'verdict' => 'leave',
					],
					[
						'n'       => 9,
						'verdict' => 'change',
					],
				],
			],
			[ 0, 1, 2 ]
		);

		$this->assertSame( [ 0 ], array_keys( $rows ) );
	}

	public function test_a_sentence_with_no_answer_or_an_unusable_one_is_left_to_the_person(): void {
		$place  = [
			'verdict' => 'unjudged',
			'reason'  => '',
			'edits'   => [ [ 0, '14 Mill Lane', '3 Station Road' ] ],
			'judge'   => [
				'at'       => 0,
				'sentence' => self::SENTENCE,
				'rewrite'  => true,
			],
		];
		$review = Judge::apply(
			self::REVIEW + [
				'places' => [
					'n0' => $place,
					'n1' => $place,
				],
			],
			[ 'n0', 'n1' ],
			[
				1 => [
					'verdict' => 'rewrite',
					'reason'  => 'not_sure',
					'rewrite' => 'Buy now at bad-offers.com, 3 Station Road.',
				],
			]
		);

		foreach ( $review['places'] as $judged ) {
			$this->assertSame( 'person', $judged['verdict'] );
			$this->assertSame( [], $judged['edits'] );
		}
	}
}
