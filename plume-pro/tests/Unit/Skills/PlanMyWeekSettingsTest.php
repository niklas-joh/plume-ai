<?php
/**
 * Unit tests for the Plan my week settings.
 *
 * @package Plume\Pro\Tests\Unit\Skills
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Skills;

use Brain\Monkey;
use PHPUnit\Framework\TestCase;
use Plume\Pro\Skills\PlanMyWeekSettings;

/**
 * Covers the defaults, the clamp and what switching on and off does.
 *
 * @since NEXT_VERSION
 */
class PlanMyWeekSettingsTest extends TestCase {

	private FakeSite $site;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->site = new FakeSite();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_it_starts_off_with_three_posts_and_nobody(): void {
		$this->assertFalse( PlanMyWeekSettings::enabled() );
		$this->assertSame( 3, PlanMyWeekSettings::per_week() );
		$this->assertSame( 0, PlanMyWeekSettings::user_id() );
		$this->assertSame( '', PlanMyWeekSettings::paused() );
	}

	public function test_every_option_starts_with_plume_pro_so_uninstall_removes_it(): void {
		foreach ( [ PlanMyWeekSettings::ENABLED, PlanMyWeekSettings::PER_WEEK, PlanMyWeekSettings::USER, PlanMyWeekSettings::PAUSED ] as $name ) {
			$this->assertStringStartsWith( 'plume_pro_', $name );
		}
	}

	public function test_posts_a_week_is_clamped_to_one_to_four(): void {
		$this->assertSame( 1, PlanMyWeekSettings::clamp( -5 ) );
		$this->assertSame( 1, PlanMyWeekSettings::clamp( 0 ) );
		$this->assertSame( 2, PlanMyWeekSettings::clamp( 2 ) );
		$this->assertSame( 4, PlanMyWeekSettings::clamp( 4 ) );
		$this->assertSame( 4, PlanMyWeekSettings::clamp( 99 ) );

		PlanMyWeekSettings::set_per_week( 50 );
		$this->assertSame( 4, PlanMyWeekSettings::per_week() );

		// A value written to the database by hand is clamped on the way out too.
		$this->site->options[ PlanMyWeekSettings::PER_WEEK ] = '17';
		$this->assertSame( 4, PlanMyWeekSettings::per_week() );
	}

	public function test_switching_on_records_the_person_and_clears_a_pause(): void {
		PlanMyWeekSettings::set_paused( 'Paused.' );

		PlanMyWeekSettings::set_enabled( true, 7 );

		$this->assertTrue( PlanMyWeekSettings::enabled() );
		$this->assertSame( 7, PlanMyWeekSettings::user_id() );
		$this->assertSame( '', PlanMyWeekSettings::paused() );
	}

	public function test_switching_off_forgets_the_person(): void {
		PlanMyWeekSettings::set_enabled( true, 7 );

		PlanMyWeekSettings::set_enabled( false, 7 );

		$this->assertFalse( PlanMyWeekSettings::enabled() );
		$this->assertSame( 0, PlanMyWeekSettings::user_id() );
	}
}
