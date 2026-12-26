<?php
/**
 * Unit tests for Plume\Core\RestApi.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Core;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Core\RestApi;

class RestApiTest extends TestCase {

	/**
	 * The namespace, route and arguments handed to core.
	 *
	 * @var array{0: string, 1: string, 2: array}|null
	 */
	private ?array $registered = null;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'register_rest_route' )->alias(
			function ( string $rest_namespace, string $route, array $args ): void {
				$this->registered = [ $rest_namespace, $route, $args ];
			}
		);
		Functions\when( '__' )->returnArg();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_every_method_of_a_route_gets_the_rule_and_the_schema_is_kept(): void {
		$rule   = static fn(): bool => false;
		$schema = static fn(): array => [];

		RestApi::register(
			'/things',
			$rule,
			[
				[ 'methods' => 'GET' ],
				[ 'methods' => 'POST' ],
				'schema' => $schema,
			]
		);

		[ $rest_namespace, $route, $args ] = $this->registered;
		$this->assertSame( 'plume/v1', $rest_namespace );
		$this->assertSame( '/things', $route );
		$this->assertSame( $rule, $args[0]['permission_callback'] );
		$this->assertSame( $rule, $args[1]['permission_callback'] );
		$this->assertSame( $schema, $args['schema'] );
		$this->assertArrayNotHasKey( 'permission_callback', $args );
	}

	public function test_a_looser_rule_written_on_an_endpoint_is_replaced(): void {
		$rule = static fn(): bool => false;

		RestApi::register(
			'/one',
			$rule,
			[
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
			]
		);
		$this->assertSame( $rule, $this->registered[2]['permission_callback'] );

		RestApi::register(
			'/several',
			$rule,
			[
				[
					'methods'             => 'GET',
					'permission_callback' => '__return_true',
				],
			]
		);
		$this->assertSame( $rule, $this->registered[2][0]['permission_callback'] );
	}

	public function test_a_person_with_the_capability_is_let_through(): void {
		Functions\expect( 'current_user_can' )->once()->with( 'manage_options' )->andReturn( true );

		$this->assertTrue( RestApi::require_cap( 'manage_options' )() );
	}

	public function test_a_person_without_the_capability_gets_403_with_the_message(): void {
		Functions\when( 'current_user_can' )->justReturn( false );

		$default = RestApi::require_cap( 'edit_posts' )();
		$given   = RestApi::require_cap( 'manage_options', 'Administrators only.' )();

		$this->assertSame( 'rest_forbidden', $default->get_error_code() );
		$this->assertSame( 'Insufficient permissions.', $default->get_error_message() );
		$this->assertSame( [ 'status' => 403 ], $default->get_error_data() );
		$this->assertSame( 'Administrators only.', $given->get_error_message() );
		$this->assertSame( [ 'status' => 403 ], $given->get_error_data() );
	}
}
