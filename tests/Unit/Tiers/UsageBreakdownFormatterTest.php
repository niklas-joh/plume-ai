<?php
/**
 * Unit tests for UsageBreakdownFormatter.
 *
 * @package Plume\Tests\Unit\Tiers
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Tiers;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Plume\Tiers\UsageBreakdownFormatter;

/**
 * Mirrors tests/js/usageBreakdown.test.js for the PHP twin of the formatter.
 *
 * @since NEXT_VERSION
 */
class UsageBreakdownFormatterTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '_n' )->alias( static fn( $single, $plural, $n ) => 1 === $n ? $single : $plural );
		Functions\when( '_x' )->returnArg();
		Functions\when( '__' )->returnArg();
		Functions\when( 'number_format_i18n' )->alias( static fn( $n ) => number_format( (float) $n ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A recorded month with the given action counts.
	 *
	 * @param array<string, mixed> $actions Feature => actions.
	 * @param bool                 $recorded Recorded flag.
	 * @return array<string, mixed>
	 */
	private function month( array $actions, bool $recorded = true ): array {
		$features = [];
		foreach ( $actions as $feature => $count ) {
			$features[ $feature ] = [
				'credits' => 0,
				'actions' => $count,
			];
		}
		return [
			'month'    => '2026-11',
			'recorded' => $recorded,
			'features' => $features,
		];
	}

	public function test_constants_are_pinned_to_the_js(): void {
		$this->assertSame( [ 'generator', 'picture', 'seo', 'images', 'chat' ], UsageBreakdownFormatter::DISPLAY_ORDER );
		$this->assertSame( [ 'images' ], UsageBreakdownFormatter::HIDDEN_FEATURES );
	}

	/**
	 * @return array<string, array{string, string, string}>
	 */
	public static function feature_provider(): array {
		return [
			'generator' => [ 'generator', '1 draft', '2 drafts' ],
			'picture'   => [ 'picture', '1 picture', '2 pictures' ],
			'seo'       => [ 'seo', '1 SEO suggestion', '2 SEO suggestions' ],
			'images'    => [ 'images', '1 image', '2 images' ],
			'chat'      => [ 'chat', '1 chat message', '2 chat messages' ],
		];
	}

	#[DataProvider( 'feature_provider' )]
	public function test_actions_pick_singular_and_plural_by_count( string $feature, string $one, string $two ): void {
		$this->assertSame( $one, UsageBreakdownFormatter::format_actions( $feature, 1 ) );
		$this->assertSame( $two, UsageBreakdownFormatter::format_actions( $feature, 2 ) );
	}

	public function test_actions_use_the_site_number_format(): void {
		$this->assertSame( '1,234 drafts', UsageBreakdownFormatter::format_actions( 'generator', 1234 ) );
	}

	public function test_actions_unknown_feature_is_empty(): void {
		$this->assertSame( '', UsageBreakdownFormatter::format_actions( 'video', 3 ) );
	}

	public function test_list_orders_most_tangible_first_and_omits_zero(): void {
		$this->assertSame(
			'12 drafts, 30 SEO suggestions, 3 chat messages',
			UsageBreakdownFormatter::format_produced_list(
				$this->month(
					[
						'chat'      => 3,
						'seo'       => 30,
						'generator' => 12,
						'images'    => 0,
					]
				)
			)
		);
		$this->assertSame(
			'12 drafts, 3 chat messages',
			UsageBreakdownFormatter::format_produced_list(
				$this->month(
					[
						'chat'      => 3,
						'seo'       => 0,
						'generator' => 12,
					]
				)
			)
		);
	}

	public function test_list_hides_images_even_when_non_zero(): void {
		$this->assertSame(
			'2 drafts',
			UsageBreakdownFormatter::format_produced_list(
				$this->month(
					[
						'generator' => 2,
						'images'    => 9,
					]
				)
			)
		);
		$this->assertSame( '', UsageBreakdownFormatter::format_produced_list( $this->month( [ 'images' => 9 ] ) ) );
	}

	public function test_list_empty_for_all_zero_or_unrecorded_month(): void {
		$this->assertSame(
			'',
			UsageBreakdownFormatter::format_produced_list(
				$this->month(
					[
						'generator' => 0,
						'seo'       => 0,
						'chat'      => 0,
					]
				)
			)
		);
		$this->assertSame( '', UsageBreakdownFormatter::format_produced_list( $this->month( [ 'generator' => 5 ], false ) ) );
		$this->assertSame( '', UsageBreakdownFormatter::format_produced_list( null ) );
		$this->assertSame( '', UsageBreakdownFormatter::format_produced_list( 'x' ) );
	}

	public function test_list_reads_malformed_counts_as_zero(): void {
		$this->assertSame( '', UsageBreakdownFormatter::format_produced_list( [ 'recorded' => true ] ) );
		$this->assertSame(
			'',
			UsageBreakdownFormatter::format_produced_list(
				$this->month(
					[
						'generator' => -4,
						'seo'       => '5',
						'chat'      => INF,
					]
				)
			)
		);
		$this->assertSame(
			'',
			UsageBreakdownFormatter::format_produced_list(
				[
					'recorded' => true,
					'features' => [ 'generator' => 'x' ],
				]
			)
		);
	}

	public function test_line_describes_the_current_month_on_this_site(): void {
		$breakdown = [
			'months' => [
				$this->month(
					[
						'generator' => 12,
						'seo'       => 30,
					]
				),
				$this->month( [ 'chat' => 99 ] ),
			],
		];

		$this->assertSame(
			'This month on this site: 12 drafts, 30 SEO suggestions.',
			UsageBreakdownFormatter::format_produced_line( $breakdown )
		);
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public static function empty_breakdown_provider(): array {
		return [
			'empty array'     => [ [] ],
			'no months'       => [ [ 'months' => [] ] ],
			'months a string' => [ [ 'months' => 'x' ] ],
			'unrecorded'      => [
				[
					'months' => [
						[
							'month'    => '2026-11',
							'recorded' => false,
							'features' => [
								'generator' => [
									'credits' => 1,
									'actions' => 1,
								],
							],
						],
					],
				],
			],
		];
	}

	/**
	 * @param array<string, mixed> $breakdown Breakdown.
	 */
	#[DataProvider( 'empty_breakdown_provider' )]
	public function test_line_empty_for_empty_unrecorded_or_malformed( array $breakdown ): void {
		$this->assertSame( '', UsageBreakdownFormatter::format_produced_line( $breakdown ) );
	}

	/**
	 * The early return before any gettext call, which the render tests rely on.
	 */
	public function test_line_empty_for_null_without_translating(): void {
		Functions\expect( '_n' )->never();
		Functions\expect( '__' )->never();

		$this->assertSame( '', UsageBreakdownFormatter::format_produced_line( null ) );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function msgid_provider(): array {
		$literals = [
			'%s draft',
			'%s drafts',
			'%s picture',
			'%s pictures',
			'%s SEO suggestion',
			'%s SEO suggestions',
			'%s image',
			'%s images',
			'%s chat message',
			'%s chat messages',
			'%1$s, %2$s',
			'list separator',
			'This month on this site: %s.',
			'translators: %s: number of post drafts written.',
			'translators: %s: number of pictures made.',
			'translators: %s: number of SEO suggestion runs.',
			'translators: %s: number of images generated.',
			'translators: %s: number of chat messages sent.',
			'translators: Joins a list of produced items. 1: the items so far, 2: the next item.',
			'translators: %s: list of what was produced, e.g. "12 drafts, 30 SEO suggestions".',
		];
		return array_combine( $literals, array_map( static fn( $l ) => [ $l ], $literals ) );
	}

	/**
	 * Drift guard: one translation serves both screens only while the strings match.
	 *
	 * @param string $literal Msgid, context or translator comment.
	 */
	#[DataProvider( 'msgid_provider' )]
	public function test_msgids_match_the_js_formatter( string $literal ): void {
		$root = dirname( __DIR__, 3 );
		$php  = (string) file_get_contents( $root . '/includes/Tiers/UsageBreakdownFormatter.php' );
		$js   = (string) file_get_contents( $root . '/src/shared/usageBreakdown.js' );

		// Strings are matched with their quotes, so '%s draft' cannot pass on '%s drafts';
		// comments are matched bare. Both files use single quotes here.
		$needle = str_starts_with( $literal, 'translators:' ) ? $literal : "'" . $literal . "'";

		$this->assertStringContainsString( $needle, $php, 'PHP' );
		$this->assertStringContainsString( $needle, $js, 'JS' );
	}
}
