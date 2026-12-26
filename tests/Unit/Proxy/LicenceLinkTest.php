<?php
/**
 * Unit tests for the licence link client.
 *
 * @package Plume\Tests\Unit\Proxy
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Proxy;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Proxy\LicenceLink;
use Plume\Proxy\SiteRegistration;
use Plume\Tiers\TierConfig;

/**
 * Covers Plume\Proxy\LicenceLink.
 *
 * @since NEXT_VERSION
 */
class LicenceLinkTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'is_wp_error' )->alias( static fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v ) => json_encode( $v ) );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $r ) => $r['response']['code'] );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $r ) => $r['body'] );
		Functions\when( 'get_option' )->alias(
			static fn( string $key, $default = false ) => SiteRegistration::OPTION_TOKEN === $key ? 'tok_123' : $default
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A wp_remote_post() result.
	 *
	 * @param int                  $code HTTP status.
	 * @param array<string, mixed> $body JSON body.
	 * @return array<string, mixed>
	 */
	private static function reply( int $code, array $body ): array {
		return [
			'response' => [ 'code' => $code ],
			'body'     => (string) json_encode( $body ),
		];
	}

	public function test_a_refused_token_is_dropped_and_the_site_registers_again_later(): void {
		Functions\when( 'wp_remote_post' )->justReturn( self::reply( 401, [ 'error' => 'Unauthorised' ] ) );
		Functions\expect( 'delete_option' )->once()->with( SiteRegistration::OPTION_TOKEN );

		$result = LicenceLink::link( '777' );

		$this->assertSame( 'link_failed', $result->get_error_code() );
		$this->assertNotFalse( has_action( 'shutdown', [ SiteRegistration::class, 'maybe_register' ] ) );
	}

	public function test_posts_the_ids_to_the_worker_with_the_site_token(): void {
		Functions\expect( 'wp_remote_post' )
			->once()
			->with(
				TierConfig::get_proxy_url() . '/v1/licence/link',
				\Mockery::on(
					static function ( array $args ): bool {
						return 'Bearer tok_123' === $args['headers']['Authorization']
							&& 'application/json' === $args['headers']['Content-Type']
							&& [
								'install_id' => '777',
								'license_id' => '888',
							] === json_decode( $args['body'], true )
							&& LicenceLink::TIMEOUT === $args['timeout'];
					}
				)
			)
			->andReturn( self::reply( 200, [ 'linked' => true, 'tier' => 'pro_managed' ] ) );

		$this->assertSame(
			[
				'linked' => true,
				'tier'   => 'pro_managed',
				'reason' => '',
			],
			LicenceLink::link( '777', '888' )
		);
	}

	public function test_leaves_out_the_licence_id_when_the_install_has_none(): void {
		Functions\expect( 'wp_remote_post' )
			->once()
			->with(
				\Mockery::any(),
				\Mockery::on( static fn( array $args ): bool => [ 'install_id' => '777' ] === json_decode( $args['body'], true ) )
			)
			->andReturn( self::reply( 200, [ 'linked' => false, 'tier' => 'free', 'reason' => 'no_licence' ] ) );

		$this->assertSame(
			[
				'linked' => false,
				'tier'   => 'free',
				'reason' => 'no_licence',
			],
			LicenceLink::link( '777' )
		);
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function invalid_ids(): array {
		return [
			'text install'   => [ '../licenses/1', '' ],
			'zero install'   => [ '0', '' ],
			'empty install'  => [ '', '' ],
			'leading zero'   => [ '01', '' ],
			'text licence'   => [ '777', 'abc' ],
			'long install'   => [ str_repeat( '1', 21 ), '' ],
		];
	}

	/**
	 * @dataProvider invalid_ids
	 */
	public function test_refuses_ids_that_are_not_numbers_without_a_request( string $install, string $licence ): void {
		Functions\expect( 'wp_remote_post' )->never();

		$result = LicenceLink::link( $install, $licence );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'invalid_install_id', $result->get_error_code() );
	}

	public function test_reports_an_unregistered_site_without_a_request(): void {
		Functions\when( 'get_option' )->justReturn( '' );
		Functions\expect( 'wp_remote_post' )->never();

		$result = LicenceLink::link( '777' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'not_registered', $result->get_error_code() );
	}

	public function test_passes_a_transport_error_through(): void {
		$error = new \WP_Error( 'http_request_failed', 'cURL error 28' );
		Functions\when( 'wp_remote_post' )->justReturn( $error );

		$this->assertSame( $error, LicenceLink::link( '777' ) );
	}

	/**
	 * @return array<string, array{0: int, 1: array<string, mixed>, 2: string}>
	 */
	public static function failures(): array {
		return [
			'too soon'                => [ 429, [ 'error' => 'too_soon' ], 'too_soon' ],
			'not enabled'             => [ 503, [ 'error' => 'not_enabled' ], 'not_enabled' ],
			'freemius down'           => [ 502, [ 'error' => 'freemius_unavailable' ], 'freemius_unavailable' ],
			'licence unreadable'      => [ 502, [ 'error' => 'licence_unreadable' ], 'licence_unreadable' ],
			'other address'           => [ 403, [ 'error' => 'site_mismatch' ], 'site_mismatch' ],
			'stale licence'           => [ 409, [ 'error' => 'licence_mismatch' ], 'licence_mismatch' ],
			'install held'            => [ 409, [ 'error' => 'install_held' ], 'install_held' ],
			'unknown code'            => [ 500, [ 'error' => 'something <b>new</b>' ], 'link_failed' ],
			'no body'                 => [ 500, [], 'link_failed' ],
			'unauthorised'            => [ 401, [ 'error' => 'Unauthorised' ], 'link_failed' ],
		];
	}

	/**
	 * @dataProvider failures
	 * @param int                  $status   HTTP status.
	 * @param array<string, mixed> $body     JSON body.
	 * @param string               $expected Expected WP_Error code.
	 */
	public function test_maps_worker_failures_to_known_codes( int $status, array $body, string $expected ): void {
		Functions\when( 'wp_remote_post' )->justReturn( self::reply( $status, $body ) );
		// A refused token is dropped.
		Functions\when( 'delete_option' )->justReturn( true );

		$result = LicenceLink::link( '777' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( $expected, $result->get_error_code() );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function bad_successes(): array {
		return [
			'no linked flag'   => [ [ 'tier' => 'pro_managed' ] ],
			'linked as text'   => [ [ 'linked' => 'yes', 'tier' => 'pro_managed' ] ],
			'unknown tier'     => [ [ 'linked' => true, 'tier' => 'platinum' ] ],
			'no tier'          => [ [ 'linked' => true ] ],
		];
	}

	/**
	 * @dataProvider bad_successes
	 * @param array<string, mixed> $body JSON body.
	 */
	public function test_rejects_a_200_it_does_not_understand( array $body ): void {
		Functions\when( 'wp_remote_post' )->justReturn( self::reply( 200, $body ) );

		$result = LicenceLink::link( '777' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'bad_response', $result->get_error_code() );
	}
}
