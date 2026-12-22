<?php
/**
 * The stored plan and its signature, through every route that writes them.
 *
 * @package Plume\Tests\Unit\Tiers
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Tiers;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Payments\TierUpdateWebhookController;
use Plume\Proxy\SiteRegistration;
use Plume\Tiers\TierManager;
use Plume\Tiers\TierSync;
use Plume\Tiers\WorkerConfig;
use WP_REST_Request;

/**
 * Drives the real setup button, plan push and daily sync against one fake options table.
 *
 * A paid plan must survive being saved again, and only the service's answer may decide
 * which plan gets signed.
 *
 * @since NEXT_VERSION
 */
class TierSignatureTest extends TestCase {

	private const SECRET = 'site-secret';

	/**
	 * Fake options table.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = [];

	/**
	 * Option keys whose writes the fake database refuses.
	 *
	 * @var string[]
	 */
	private array $refused = [];

	/**
	 * Transients written during the test.
	 *
	 * @var array<string, mixed>
	 */
	private array $transients = [];

	/**
	 * Tiers announced through `plume_tier_changed`.
	 *
	 * @var string[]
	 */
	private array $announced = [];

	/**
	 * What the service answers next: status code and body.
	 *
	 * @var array{code: int, body: array<string, mixed>}
	 */
	private array $service = [
		'code' => 200,
		'body' => [],
	];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		WorkerConfig::reset_memo();
		$this->options    = [ SiteRegistration::OPTION_TOKEN => 'tok_1' ];
		$this->refused    = [];
		$this->transients = [];
		$this->announced  = [];

		Functions\when( 'is_wp_error' )->alias( static fn( $v ) => $v instanceof \WP_Error );
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( static fn( $v ) => json_encode( $v ) );
		Functions\when( 'get_option' )->alias( fn( string $key, $default = false ) => $this->options[ $key ] ?? $default );
		// Like WordPress: false when the value is unchanged, or when the write fails.
		Functions\when( 'update_option' )->alias(
			function ( string $key, $value ) {
				if ( in_array( $key, $this->refused, true )
					|| ( array_key_exists( $key, $this->options ) && $this->options[ $key ] === $value ) ) {
					return false;
				}
				$this->options[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( string $key ) {
				unset( $this->options[ $key ] );
				return true;
			}
		);
		Functions\when( 'do_action' )->alias(
			function ( string $hook, $tier = null ) {
				if ( 'plume_tier_changed' === $hook ) {
					$this->announced[] = $tier;
				}
			}
		);
		Functions\when( 'get_transient' )->alias( fn( string $key ) => $this->transients[ $key ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( string $key, $value ) {
				$this->transients[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'wp_remote_get' )->alias( fn() => $this->service );
		Functions\when( 'wp_remote_post' )->alias( fn() => $this->service );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( array $r ) => $r['code'] );
		Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( array $r ) => json_encode( $r['body'] ) );
	}

	protected function tearDown(): void {
		WorkerConfig::reset_memo();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Store a tier, a secret and a signature in the given state.
	 *
	 * @param string $tier      Stored tier.
	 * @param string $signature One of 'valid', 'stale' or 'missing'.
	 */
	private function store( string $tier, string $signature ): void {
		$this->options[ TierManager::SITE_OPTION ]                 = $tier;
		$this->options[ TierUpdateWebhookController::OPTION_SECRET ] = self::SECRET;
		if ( 'missing' !== $signature ) {
			$this->options[ TierManager::SITE_OPTION_SIG ] = hash_hmac( 'sha256', $tier, 'valid' === $signature ? self::SECRET : 'old-secret' );
		}
	}

	/**
	 * Run the setup button, the plan push or the daily sync with the service holding a tier.
	 *
	 * @param string $route 'setup', 'push' or 'sync'.
	 * @param string $tier  Tier the service holds.
	 */
	private function run_route( string $route, string $tier ): void {
		if ( 'push' === $route ) {
			$this->assertSame( 200, $this->push( $tier ) );
			return;
		}

		$this->service = [
			'code' => 200,
			'body' => [
				'tier'             => $tier,
				'tier_sync_secret' => self::SECRET,
			],
		];
		if ( 'setup' === $route ) {
			$this->assertSame( self::SECRET, SiteRegistration::rotate_secret() );
			return;
		}
		$this->assertSame( $tier, TierSync::sync() );
	}

	/**
	 * Deliver a plan push.
	 *
	 * @param string $tier      Pushed tier.
	 * @param string $signed_by Secret the push is signed with.
	 * @return int HTTP status.
	 */
	private function push( string $tier, string $signed_by = self::SECRET ): int {
		$body      = (string) json_encode( [ 'tier' => $tier ] );
		$timestamp = time();
		$request   = new WP_REST_Request( 'POST', '/plume/v1/tier-update' );
		$request->set_header( 'content_type', 'application/json' );
		$request->set_header( 'x_plume_signature', hash_hmac( 'sha256', $timestamp . '.' . $body, $signed_by ) );
		$request->set_header( 'x_plume_timestamp', (string) $timestamp );
		$request->set_body( $body );
		// Each call is a separate delivery, so earlier replay marks do not apply.
		$this->transients = [];

		return TierUpdateWebhookController::handle( $request )->get_status();
	}

	// ── A paid plan stays paid ───────────────────────────────────────────────

	public function test_setup_on_a_site_without_a_secret_keeps_the_paid_plan(): void {
		$this->options[ TierManager::SITE_OPTION ] = 'pro_managed';

		$this->run_route( 'setup', 'pro_managed' );

		$this->assertSame( 'pro_managed', TierManager::get_user_tier() );
		$this->assertSame( [], $this->announced );
	}

	public function test_setup_with_a_stale_signature_keeps_the_paid_plan(): void {
		$this->store( 'pro_managed', 'stale' );

		$this->run_route( 'setup', 'pro_managed' );

		$this->assertSame( 'pro_managed', TierManager::get_user_tier() );
	}

	/**
	 * @dataProvider signature_states
	 */
	public function test_push_of_the_stored_paid_tier_succeeds( string $signature ): void {
		$this->store( 'pro_managed', $signature );

		$this->assertSame( 200, $this->push( 'pro_managed' ) );
		$this->assertSame( 'pro_managed', TierManager::get_user_tier() );
		$this->assertSame( [], $this->announced );
	}

	public static function signature_states(): array {
		return [
			'valid'   => [ 'valid' ],
			'stale'   => [ 'stale' ],
			'missing' => [ 'missing' ],
		];
	}

	// ── A refunded or cancelled licence drops to Free ────────────────────────

	/**
	 * @dataProvider lowering_cases
	 */
	public function test_service_saying_free_always_gives_free( string $route, string $stored, string $signature ): void {
		$this->store( $stored, $signature );

		$this->run_route( $route, 'free' );

		$this->assertSame( 'free', $this->options[ TierManager::SITE_OPTION ] );
		$this->assertSame( 'free', TierManager::get_user_tier() );
		// The daily sync writes nothing when the plan and the answer already agree.
		if ( 'sync' !== $route || 'free' !== $stored ) {
			$this->assertArrayNotHasKey( TierManager::SITE_OPTION_SIG, $this->options );
		}
	}

	public static function lowering_cases(): array {
		$cases = [];
		foreach ( [ 'setup', 'push', 'sync' ] as $route ) {
			foreach ( [ 'pro_managed', 'free' ] as $stored ) {
				foreach ( array_keys( self::signature_states() ) as $signature ) {
					$cases[ "$route, $stored, $signature signature" ] = [ $route, $stored, $signature ];
				}
			}
		}
		return $cases;
	}

	public function test_downgrade_is_seen_by_the_next_read_in_the_same_request(): void {
		$this->store( 'pro_managed', 'valid' );
		$this->assertSame( 'pro_managed', TierManager::get_user_tier() );

		$this->run_route( 'push', 'free' );

		$this->assertSame( 'free', TierManager::get_user_tier() );
	}

	// ── A stored value alone never earns a signature ─────────────────────────

	public function test_push_that_fails_verification_changes_nothing(): void {
		$this->store( 'pro_managed', 'missing' );
		$before = $this->options;

		$this->assertSame( 401, $this->push( 'pro_managed', 'someone-elses-secret' ) );
		$this->assertSame( $before, $this->options );
		$this->assertSame( 'free', TierManager::get_user_tier() );
	}

	public function test_push_of_an_unknown_tier_changes_nothing(): void {
		$this->store( 'pro_managed', 'missing' );
		$before = $this->options;

		$this->assertSame( 400, $this->push( 'enterprise' ) );
		$this->assertSame( $before, $this->options );
		$this->assertSame( 'free', TierManager::get_user_tier() );
	}

	/**
	 * @dataProvider service_failures
	 */
	public function test_failed_setup_or_sync_changes_nothing( string $route ): void {
		$this->store( 'pro_managed', 'missing' );
		$before        = $this->options;
		$this->service = [
			'code' => 500,
			'body' => [ 'tier' => 'pro_managed' ],
		];

		$result = 'setup' === $route ? SiteRegistration::rotate_secret() : TierSync::sync();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( $before, $this->options );
		$this->assertSame( 'free', TierManager::get_user_tier() );
	}

	public static function service_failures(): array {
		return [
			'setup' => [ 'setup' ],
			'sync'  => [ 'sync' ],
		];
	}

	// ── Refused writes ───────────────────────────────────────────────────────

	public function test_refused_tier_write_signs_nothing(): void {
		$this->store( 'free', 'missing' );
		$this->refused = [ TierManager::SITE_OPTION ];

		$this->assertSame( 500, $this->push( 'pro_managed' ) );
		$this->assertArrayNotHasKey( TierManager::SITE_OPTION_SIG, $this->options );
		$this->assertSame( 'free', TierManager::get_user_tier() );
		$this->assertSame( [], $this->announced );
	}

	public function test_refused_first_tier_write_is_a_failure(): void {
		$this->refused = [ TierManager::SITE_OPTION ];

		$this->assertFalse( TierManager::set_site_tier( 'free' ) );
		$this->assertSame( [], $this->announced );
	}

	public function test_refused_signature_write_fails_and_still_announces_the_change(): void {
		$this->store( 'free', 'missing' );
		$this->refused = [ TierManager::SITE_OPTION_SIG ];

		$this->assertSame( 500, $this->push( 'pro_managed' ) );
		$this->assertSame( 'free', TierManager::get_user_tier() );
		$this->assertSame( [ 'pro_managed' ], $this->announced );
	}
}
