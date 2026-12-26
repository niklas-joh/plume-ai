<?php
/**
 * Integration tests for who may call each REST route of the free plugin.
 *
 * Real WordPress, real roles and the real registered routes. Only the permission
 * callbacks are called, so no handler runs and nothing is sent to a provider.
 *
 * @package Plume\Tests\Integration\Core
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Core;

use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolPermissions;

/**
 * Tests the permission rule of every plume/v1 route for every role.
 *
 * @since NEXT_VERSION
 */
class RestPermissionsTest extends IntegrationTestCase {

	/**
	 * A permission callback that lets the request through.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	private const OK = 'allowed';

	/**
	 * Plan id used by the rows that store a plan.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	private const PLAN_ID = 'abc12345';

	/**
	 * Contributor shared by the tests in this class.
	 *
	 * @since NEXT_VERSION
	 * @var int
	 */
	protected static int $contributor_user_id;

	/**
	 * Administrator shared by the tests in this class.
	 *
	 * @since NEXT_VERSION
	 * @var int
	 */
	protected static int $administrator_user_id;

	/**
	 * Create the shared contributor and administrator once per class.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		self::$contributor_user_id   = self::factory()->user->create( [ 'role' => 'contributor' ] );
		self::$administrator_user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
	}

	/**
	 * Every endpoint with what it answers to a signed out visitor, a subscriber,
	 * a contributor, an editor and an administrator, in that order.
	 *
	 * A parameter value of `admin_post` or `own_draft` stands for a post made by the test:
	 * one the administrator wrote, or a draft the person asking wrote (the administrator's
	 * for a signed out visitor).
	 *
	 * @since NEXT_VERSION
	 * @return array<string, array{0: string, 1: string, 2: array<string,mixed>, 3: array<int,mixed>, 4?: array<string,mixed>}>
	 */
	public static function endpoints(): array {
		$no_cap      = [ 403, 'rest_forbidden', 'Insufficient permissions.' ];
		$no_settings = [ 403, 'rest_forbidden', 'You do not have permission to manage plugin settings.' ];
		$no_edit     = [ 403, 'rest_forbidden', 'Sorry, you are not allowed to edit this content.' ];
		$no_event    = [ 403, 'rest_forbidden', 'You do not have permission to do that.' ];
		$no_create   = [ 403, 'rest_forbidden', 'Sorry, you are not allowed to create content of this type.' ];
		$no_publish  = [ 403, 'rest_cannot_publish', 'Sorry, you are not allowed to publish this content.' ];
		$not_admin   = [ 403, 'rest_forbidden', 'Only an administrator can change what the assistant may do without asking.' ];
		$core_out    = [ 401, 'rest_forbidden', 'Sorry, you are not allowed to do that.' ];
		$core_in     = [ 403, 'rest_forbidden', 'Sorry, you are not allowed to do that.' ];

		$writers  = [ $no_cap, $no_cap, self::OK, self::OK, self::OK ];
		$admins   = [ $no_cap, $no_cap, $no_cap, $no_cap, self::OK ];
		$testers  = [ $no_settings, $no_settings, $no_settings, $no_settings, self::OK ];
		$streams  = [ [ 401, 'rest_forbidden', 'Insufficient permissions.' ], $no_cap, self::OK, self::OK, self::OK ];
		$gaps     = [
			[ 401, 'rest_forbidden', 'Sorry, you are not allowed to view this.' ],
			[ 403, 'rest_forbidden', 'Sorry, you are not allowed to view this.' ],
			self::OK,
			self::OK,
			self::OK,
		];
		$managers = [ $core_out, $core_in, $core_in, $core_in, self::OK ];
		$uploads  = [ $core_out, $core_in, $core_in, self::OK, self::OK ];
		$nobody   = [ $core_out, $core_in, $core_in, $core_in, $core_in ];
		$everyone = [ self::OK, self::OK, self::OK, self::OK, self::OK ];

		$conversation = '/plume/v1/conversations/(?P<id>\d+)';
		$execute      = '/plume/v1/plans/(?P<id>[a-f0-9]+)/execute';
		$preview      = '/plume/v1/plans/(?P<id>[a-f0-9]+)/preview';
		$plan         = [ 'id' => self::PLAN_ID ];
		$always       = [ 'id' => self::PLAN_ID, 'always_allow' => true ];

		return [
			'list conversations'                   => [ 'GET', '/plume/v1/conversations', [], $writers ],
			'create a conversation'                => [ 'POST', '/plume/v1/conversations', [], $writers ],
			'read messages'                        => [ 'GET', $conversation . '/messages', [], $writers ],
			'send a message'                       => [ 'POST', $conversation . '/messages', [], $writers ],
			'read the pending plan'                => [ 'GET', $conversation . '/pending-plan', [], $writers ],
			'rename a conversation'                => [ 'PATCH', $conversation, [], $writers ],
			'delete a conversation'                => [ 'DELETE', $conversation, [], $writers ],
			'list providers'                       => [ 'GET', '/plume/v1/providers', [], $writers ],
			'search posts'                         => [ 'GET', '/plume/v1/search-posts', [], $writers ],
			'dismiss a plan'                       => [ 'DELETE', '/plume/v1/plans/(?P<id>[a-f0-9]+)', $plan, $writers ],
			'execute an expired plan'              => [ 'POST', $execute, $plan, $writers ],
			'preview an expired plan'              => [ 'GET', $preview, $plan, $writers ],
			'always allow on an expired plan'      => [ 'POST', $execute, $always, [ $no_cap, $no_cap, $not_admin, $not_admin, self::OK ] ],
			'execute a new post'                   => [ 'POST', $execute, $plan, $writers, [ 'post_type' => 'post' ] ],
			'execute a new page'                   => [ 'POST', $execute, $plan, [ $no_cap, $no_cap, $no_create, self::OK, self::OK ], [ 'post_type' => 'page' ] ],
			'execute a post of an unknown type'    => [ 'POST', $execute, $plan, [ $no_cap, $no_cap, $no_create, $no_create, $no_create ], [ 'post_type' => 'plume_nope' ] ],
			'execute and publish a new post'       => [ 'POST', $execute, $plan + [ 'status' => 'publish' ], [ $no_cap, $no_cap, $no_publish, self::OK, self::OK ], [ 'post_type' => 'post' ] ],
			'preview a scheduled new post'         => [ 'GET', $preview, $plan + [ 'status' => 'future' ], [ $no_cap, $no_cap, $no_publish, self::OK, self::OK ], [ 'post_type' => 'post' ] ],
			'execute a change to another post'     => [
				'POST',
				$execute,
				$plan,
				[ $no_cap, $no_cap, $no_edit, self::OK, self::OK ],
				[ 'plan_type' => 'update', 'post_id' => 'admin_post' ],
			],
			'execute a change to an own draft'     => [
				'POST',
				$execute,
				$plan + [ 'status' => 'publish' ],
				[ $no_cap, $no_cap, $no_publish, self::OK, self::OK ],
				[ 'plan_type' => 'update', 'post_id' => 'own_draft' ],
			],
			'execute SEO details for another post' => [
				'POST',
				$execute,
				$plan,
				[ $no_cap, $no_cap, $no_edit, self::OK, self::OK ],
				[ 'plan_type' => 'seo', 'post_id' => 'admin_post' ],
			],
			'read settings'                        => [ 'GET', '/plume/v1/settings', [], $admins ],
			'save settings'                        => [ 'POST', '/plume/v1/settings', [], $admins ],
			'read connectors'                      => [ 'GET', '/plume/v1/settings/connectors', [], $admins ],
			'test a key'                           => [ 'POST', '/plume/v1/test-key', [], $testers ],
			'connect the site'                     => [ 'POST', '/plume/v1/connection', [], $testers ],
			'read how the site connects'           => [ 'GET', '/plume/v1/connection', [], $testers ],
			'stop a run'                           => [ 'POST', '/plume/v1/runs/(?P<run_id>[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})/stop', [], $streams ],
			'record streaming support'             => [ 'POST', '/plume/v1/streaming-capability', [], $streams ],
			'count content gaps'                   => [ 'GET', '/plume/v1/content-gaps', [], $gaps ],
			'read usage'                           => [ 'GET', '/plume/v1/usage', [], $managers ],
			'save the image look'                  => [ 'POST', '/plume/v1/images/look', [], $managers ],
			'generate an image'                    => [ 'POST', '/plume/v1/images/generate', [], $uploads ],
			'write an image prompt'                => [ 'POST', '/plume/v1/images/prompt', [ 'post_id' => 'admin_post' ], $uploads ],
			'apply an image to a post'             => [ 'POST', '/plume/v1/images/apply', [ 'post_id' => 'admin_post' ], $uploads ],
			'apply an image to a missing post'     => [ 'POST', '/plume/v1/images/apply', [ 'post_id' => 999999 ], $nobody ],
			'discard images'                       => [ 'POST', '/plume/v1/images/discard', [], $uploads ],
			'generate SEO for another post'        => [ 'POST', '/plume/v1/seo/generate', [ 'post_id' => 'admin_post' ], [ $no_edit, $no_edit, $no_edit, self::OK, self::OK ] ],
			'apply SEO to an own draft'            => [ 'POST', '/plume/v1/seo/apply', [ 'post_id' => 'own_draft' ], [ $no_edit, $no_edit, self::OK, self::OK, self::OK ] ],
			'generate SEO for a missing post'      => [ 'POST', '/plume/v1/seo/generate', [ 'post_id' => 999999 ], $everyone ],
			'record an upgrade click'              => [ 'POST', '/plume/v1/telemetry/event', [ 'event' => 'upgrade_click' ], [ $no_event, $no_event, self::OK, self::OK, self::OK ] ],
			'record a next step click'             => [ 'POST', '/plume/v1/telemetry/event', [ 'event' => 'next_step_click' ], [ $no_event, $no_event, self::OK, self::OK, self::OK ] ],
			'record an onboarding step'            => [ 'POST', '/plume/v1/telemetry/event', [ 'event' => 'onboarding_step' ], [ $no_event, $no_event, $no_event, $no_event, self::OK ] ],
			'receive a tier update'                => [ 'POST', '/plume/v1/tier-update', [], $everyone ],
			'verify activation'                    => [ 'GET', '/plume/v1/activation-verify', [], $everyone ],
		];
	}

	/**
	 * Each role gets the same answer, code and message from each endpoint.
	 *
	 * @since NEXT_VERSION
	 * @dataProvider endpoints
	 * @param string                    $method   HTTP method of the endpoint.
	 * @param string                    $route    Route as registered.
	 * @param array<string,mixed>       $params   Request parameters.
	 * @param array<int,mixed>          $expected Answers for the five roles.
	 * @param array<string,mixed>|null  $plan     Plan to store for the person asking.
	 * @return void
	 */
	public function test_each_route_answers_each_role_as_expected( string $method, string $route, array $params, array $expected, ?array $plan = null ): void {
		$endpoint   = $this->endpoint( $method, $route );
		$admin_post = self::factory()->post->create(
			[
				'post_author' => self::$administrator_user_id,
				'post_status' => 'draft',
			]
		);
		$roles      = [
			'signed out'    => 0,
			'subscriber'    => self::$subscriber_user_id,
			'contributor'   => self::$contributor_user_id,
			'editor'        => self::$editor_user_id,
			'administrator' => self::$administrator_user_id,
		];

		$actual = [];
		foreach ( $roles as $role => $user_id ) {
			$posts = [
				'admin_post' => $admin_post,
				'own_draft'  => self::factory()->post->create(
					[
						'post_author' => 0 !== $user_id ? $user_id : self::$administrator_user_id,
						'post_status' => 'draft',
					]
				),
			];
			$fill  = static fn( $value ) => is_string( $value ) && isset( $posts[ $value ] ) ? $posts[ $value ] : $value;

			wp_set_current_user( $user_id );
			if ( null !== $plan ) {
				set_transient( ToolExecutor::plan_transient_key( $user_id, self::PLAN_ID ), array_map( $fill, $plan ), HOUR_IN_SECONDS );
			}

			$request = new \WP_REST_Request( $method, $route );
			foreach ( $params as $key => $value ) {
				$request->set_param( $key, $fill( $value ) );
			}
			$actual[ $role ] = $this->answer( $endpoint, $request );
		}

		$this->assertSame( array_combine( array_keys( $roles ), $expected ), $actual );
	}

	/**
	 * With publishing switched off the card says so, but a missing right to create is reported first.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_card_reports_the_create_right_before_publishing_being_off(): void {
		ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::MODE_NEVER );
		$endpoint = $this->endpoint( 'POST', '/plume/v1/plans/(?P<id>[a-f0-9]+)/execute' );
		$codes    = [];

		foreach ( [ self::$contributor_user_id, self::$editor_user_id ] as $user_id ) {
			wp_set_current_user( $user_id );
			set_transient( ToolExecutor::plan_transient_key( $user_id, self::PLAN_ID ), [ 'post_type' => 'page' ], HOUR_IN_SECONDS );
			$request = new \WP_REST_Request( 'POST', '/plume/v1/plans/' . self::PLAN_ID . '/execute' );
			$request->set_param( 'id', self::PLAN_ID );
			$request->set_param( 'status', 'publish' );
			$codes[] = $this->answer( $endpoint, $request )[1];
		}
		delete_option( ToolPermissions::OPTION );

		$this->assertSame( [ 'rest_forbidden', 'rest_publish_switched_off' ], $codes );
	}

	/**
	 * Only the two signed routes are open to a signed out visitor, which also catches a new route opened by mistake.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_only_the_two_signed_routes_are_open_to_visitors(): void {
		wp_set_current_user( 0 );
		$open = [];

		foreach ( rest_get_server()->get_routes( 'plume/v1' ) as $route => $endpoints ) {
			// Core's own index of the namespace.
			if ( '/plume/v1' === $route ) {
				continue;
			}
			foreach ( $endpoints as $endpoint ) {
				$request = new \WP_REST_Request( (string) array_key_first( $endpoint['methods'] ), $route );
				if ( self::OK === $this->answer( $endpoint, $request ) ) {
					$open[] = $route;
				}
			}
		}
		sort( $open );

		$this->assertSame( [ '/plume/v1/activation-verify', '/plume/v1/tier-update' ], $open );
	}

	/**
	 * The one registered endpoint for a method and route.
	 *
	 * @since NEXT_VERSION
	 * @param string $method HTTP method.
	 * @param string $route  Route as registered.
	 * @return array<string,mixed>
	 */
	private function endpoint( string $method, string $route ): array {
		$routes = rest_get_server()->get_routes( 'plume/v1' );
		$this->assertArrayHasKey( $route, $routes );

		$found = array_values(
			array_filter( $routes[ $route ], static fn( array $endpoint ): bool => ! empty( $endpoint['methods'][ $method ] ) )
		);
		$this->assertCount( 1, $found, "One endpoint for {$method} {$route}." );

		return $found[0];
	}

	/**
	 * What the endpoint's permission rule answers, read the way core reads it.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $endpoint Registered endpoint.
	 * @param \WP_REST_Request    $request  Request to judge.
	 * @return string|array{0: int, 1: string, 2: string} OK, or the status, code and message of the refusal.
	 */
	private function answer( array $endpoint, \WP_REST_Request $request ): string|array {
		$this->assertNotEmpty( $endpoint['permission_callback'] );
		$permission = call_user_func( $endpoint['permission_callback'], $request );

		if ( is_wp_error( $permission ) ) {
			return [ (int) $permission->get_error_data()['status'], $permission->get_error_code(), $permission->get_error_message() ];
		}
		if ( false === $permission || null === $permission ) {
			return [ rest_authorization_required_code(), 'rest_forbidden', __( 'Sorry, you are not allowed to do that.' ) ];
		}

		return self::OK;
	}
}
