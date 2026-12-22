<?php
/**
 * Unit tests for what a background run asks Plume AI to write.
 *
 * @package Plume\Pro\Tests\Unit\Runs
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Runs;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Extension\BackgroundText;
use Plume\Pro\Content\PostIdeas;
use Plume\Pro\Content\SiteCalendar;
use Plume\Pro\Runs\Drafting;
use Plume\Pro\Runs\RunStore;

/**
 * The words of a background request do not change with where the code that writes them lives.
 *
 * @since NEXT_VERSION
 */
class DraftingRequestTest extends TestCase {

	/**
	 * The tasks handed to Plume AI.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $tasks = [];

	protected function setUp(): void {
		parent::setUp();
		if ( ! class_exists( BackgroundText::class ) ) {
			$this->markTestSkipped( 'This copy of Plume AI has no background text.' );
		}
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_locale' )->justReturn( 'en_GB' );
		$this->tasks = [];
		$tasks       = &$this->tasks;
		\Patchwork\redefine(
			BackgroundText::class . '::write',
			static function ( array $task ) use ( &$tasks ): array {
				$tasks[] = $task;
				return [
					'text'    => '',
					'credits' => 0,
					'managed' => true,
				];
			}
		);
		\Patchwork\redefine( SiteCalendar::class . '::categories', static fn() => [ [ 'name' => 'News', 'count' => 2 ] ] );
		\Patchwork\redefine( SiteCalendar::class . '::recent_titles', static fn() => [ 'An older post' ] );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_the_ideas_request_is_the_prompt_for_the_days_in_the_sites_voice(): void {
		( new Drafting( $this->createMock( RunStore::class ) ) )->ideas( 1, 7, [ '2026-12-24' ], 20 );

		$this->assertSame(
			[
				'kind'      => 'text',
				'prompt'    => PostIdeas::build_prompt( [ [ 'name' => 'News', 'count' => 2 ] ], [ 'An older post' ], [ '2026-12-24' ], 'en_GB' ),
				'voice_for' => 'Post ideas for a publishing calendar',
			],
			$this->tasks[0]
		);
	}

	public function test_the_draft_request_names_the_title_and_the_angle(): void {
		( new Drafting( $this->createMock( RunStore::class ) ) )->draft( 1, 7, 'A title', 'An angle', 20 );

		$this->assertSame(
			[
				'kind'  => 'draft',
				'title' => 'A title',
				'angle' => 'An angle',
			],
			$this->tasks[0]
		);
	}
}
