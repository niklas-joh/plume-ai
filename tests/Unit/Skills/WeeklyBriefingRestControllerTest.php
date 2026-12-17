<?php
/**
 * Unit tests for the weekly briefing routes.
 *
 * @package Plume\Tests\Unit\Skills
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Skills;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Skills\WeeklyBriefingRestController;

class WeeklyBriefingRestControllerTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'rest_authorization_required_code' )->justReturn( 403 );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_a_site_manager_may_use_the_routes(): void {
		Functions\when( 'current_user_can' )->alias( static fn( string $cap ): bool => 'manage_options' === $cap );

		$this->assertTrue( WeeklyBriefingRestController::check_permission() );
	}

	public function test_an_editor_may_not(): void {
		Functions\when( 'current_user_can' )->alias( static fn( string $cap ): bool => 'edit_posts' === $cap );

		$result = WeeklyBriefingRestController::check_permission();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'rest_forbidden', $result->get_error_code() );
	}

	public function test_nobody_may_while_the_inbox_is_switched_off(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => 'plume_review_inbox_enabled' === $hook ? false : $value );

		$this->assertInstanceOf( \WP_Error::class, WeeklyBriefingRestController::check_permission() );
	}

	public function test_all_three_routes_are_registered_behind_that_check(): void {
		$routes = [];
		Functions\when( 'register_rest_route' )->alias(
			static function ( string $namespace, string $route, array $args ) use ( &$routes ): void {
				$routes[ $route ] = $args;
			}
		);

		WeeklyBriefingRestController::register_routes();

		$this->assertSame( [ '/weekly-briefing', '/weekly-briefing/run' ], array_keys( $routes ) );
		$this->assertCount( 2, $routes['/weekly-briefing'], 'GET and POST' );
		foreach ( $routes['/weekly-briefing'] as $handler ) {
			$this->assertSame( [ WeeklyBriefingRestController::class, 'check_permission' ], $handler['permission_callback'] );
		}
		$this->assertSame( [ WeeklyBriefingRestController::class, 'check_permission' ], $routes['/weekly-briefing/run']['permission_callback'] );
		$this->assertSame( 'boolean', $routes['/weekly-briefing'][1]['args']['enabled']['type'] );
		$this->assertTrue( $routes['/weekly-briefing'][1]['args']['enabled']['required'] );
	}
}
