<?php
/**
 * Unit tests for the skill registrar.
 *
 * @package Plume\Pro\Tests\Unit\Skills
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Skills;

use Brain\Monkey;
use PHPUnit\Framework\TestCase;
use Plume\Extension\Api;
use Plume\Pro\Runs\RunEngine;
use Plume\Pro\Admin\PlanMyWeekPage;
use Plume\Pro\Core\Compat;
use Plume\Pro\Skills\PlanMyWeekSchedule;
use Plume\Pro\Skills\Skills;

/**
 * An older Plume AI must simply have no Plan my week, and must never stop the rest of Plume Pro.
 *
 * @since NEXT_VERSION
 */
class SkillsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		FakeSite::skip_unless_contract();
		Monkey\setUp();
		RunEngine::reset_handlers();
	}

	protected function tearDown(): void {
		RunEngine::reset_handlers();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Pretend Plume AI offers exactly these capabilities.
	 *
	 * @param string[] $offered Capability names.
	 */
	private function offer( array $offered ): void {
		\Patchwork\redefine( Api::class . '::supports', static fn( string $capability ) => in_array( $capability, $offered, true ) );
	}

	public function test_everything_registers_when_plume_offers_both_capabilities(): void {
		$this->offer( [ 'background.text', 'posts.schedule' ] );

		Skills::register();

		$this->assertTrue( RunEngine::has_handlers() );
		$this->assertNotFalse( has_action( PlanMyWeekSchedule::HOOK, [ PlanMyWeekSchedule::class, 'fire' ] ) );
		$this->assertNotFalse( has_action( 'init', [ PlanMyWeekSchedule::class, 'heal' ] ) );
		$this->assertNotFalse( has_action( 'admin_menu', [ PlanMyWeekPage::class, 'add_menu' ] ) );
		$this->assertNotFalse( has_action( 'admin_post_' . PlanMyWeekPage::ACTION_SAVE, [ PlanMyWeekPage::class, 'handle_save' ] ) );
		$this->assertNotFalse( has_action( 'admin_post_' . PlanMyWeekPage::ACTION_NOW, [ PlanMyWeekPage::class, 'handle_now' ] ) );
	}

	/**
	 * @dataProvider incomplete_offers
	 *
	 * @param string[] $offered What the older Plume AI offers.
	 */
	public function test_nothing_registers_without_both_capabilities( array $offered ): void {
		$this->offer( $offered );

		Skills::register();

		$this->assertFalse( RunEngine::has_handlers() );
		$this->assertFalse( has_action( PlanMyWeekSchedule::HOOK ) );
		$this->assertFalse( has_action( 'init', [ PlanMyWeekSchedule::class, 'heal' ] ) );
		$this->assertFalse( has_action( 'admin_menu', [ PlanMyWeekPage::class, 'add_menu' ] ) );
	}

	/**
	 * @return array<string,array{0:string[]}>
	 */
	public static function incomplete_offers(): array {
		return [
			'an older Plume AI'      => [ [ 'licence.link', 'tier.sync' ] ],
			'text but no scheduling' => [ [ 'background.text' ] ],
			'scheduling but no text' => [ [ 'posts.schedule' ] ],
		];
	}

	public function test_the_skill_is_never_a_reason_to_stop_the_rest_of_plume_pro(): void {
		foreach ( Skills::PLAN_MY_WEEK_CAPABILITIES as $capability ) {
			$this->assertNotContains( $capability, Compat::REQUIRED_CAPABILITIES );
		}
	}
}
