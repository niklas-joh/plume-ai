<?php
/**
 * Unit tests for the home screen ranking signals.
 *
 * @package Plume\Tests\Unit\Admin
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Filters;
use PHPUnit\Framework\TestCase;
use Plume\Admin\HomeSignals;

/**
 * Covers the measured credit averages and the layout switch.
 *
 * @since NEXT_VERSION
 */
class HomeSignalsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * @param int $credits Credits.
	 * @param int $actions Actions.
	 * @return array<string, array{credits: int, actions: int}>
	 */
	private function seo( int $credits, int $actions ): array {
		return [ 'seo' => [ 'credits' => $credits, 'actions' => $actions ] ];
	}

	public function test_no_breakdown_means_no_average_for_any_feature(): void {
		$this->assertSame(
			[ 'seo' => null, 'images' => null, 'generator' => null ],
			HomeSignals::averages( null )
		);
	}

	public function test_an_average_needs_at_least_three_actions(): void {
		$few = HomeSignals::averages( [ 'months' => [ [ 'features' => $this->seo( 20, 2 ) ] ] ] );
		$ok  = HomeSignals::averages( [ 'months' => [ [ 'features' => $this->seo( 12, 3 ) ] ] ] );

		$this->assertNull( $few['seo'] );
		$this->assertSame( 4.0, $ok['seo'] );
	}

	public function test_months_are_pooled(): void {
		$averages = HomeSignals::averages(
			[
				'months' => [
					[ 'features' => $this->seo( 10, 2 ) ],
					[ 'features' => $this->seo( 5, 4 ) ],
				],
			]
		);

		$this->assertSame( 2.5, $averages['seo'] );
	}

	public function test_actions_that_cost_nothing_give_no_average(): void {
		$averages = HomeSignals::averages( [ 'months' => [ [ 'features' => $this->seo( 0, 9 ) ] ] ] );

		$this->assertNull( $averages['seo'] );
	}

	public function test_the_action_led_layout_is_on_by_default(): void {
		$this->assertTrue( HomeSignals::action_led() );
	}

	public function test_the_filter_turns_the_action_led_layout_off(): void {
		Filters\expectApplied( 'plume_home_action_led' )->once()->andReturn( false );
		$this->assertFalse( HomeSignals::action_led() );
	}
}
