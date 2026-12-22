<?php
/**
 * Unit tests for TierSync.
 *
 * @package Plume\Tests\Unit\Tiers
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Tiers;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Proxy\SiteRegistration;
use Plume\Tiers\TierManager;
use Plume\Tiers\TierSync;
use Plume\Tiers\WorkerConfig;

/**
 * Covers reading the Worker's tier back on Plume admin screens.
 *
 * @since NEXT_VERSION
 */
class TierSyncTest extends TestCase {

	/**
	 * Fake options table.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = [];

	/**
	 * Transients written during the test.
	 *
	 * @var array<string, mixed>
	 */
	private array $transients = [];

	/**
	 * Transient keys deleted during the test.
	 *
	 * @var string[]
	 */
	private array $deleted = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		WorkerConfig::reset_memo();
		$this->options    = [ SiteRegistration::OPTION_TOKEN => 'tok_1' ];
		$this->transients = [];
		$this->deleted    = [];

		Functions\when( 'is_wp_error' )->alias( static fn( $v ) => $v instanceof \WP_Error );
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_option' )->alias( fn( string $key, $default = false ) => $this->options[ $key ] ?? $default );
		// Like WordPress: false when the value is unchanged.
		Functions\when( 'update_option' )->alias(
			function ( string $key, $value ) {
				if ( array_key_exists( $key, $this->options ) && $this->options[ $key ] === $value ) {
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
		Functions\when( 'get_transient' )->alias( fn( string $key ) => $this->transients[ $key ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( string $key, $value ) {
				$this->transients[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( string $key ) {
				$this->deleted[] = $key;
				return true;
			}
		);
	}

	protected function tearDown(): void {
		WorkerConfig::reset_memo();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Stub one /v1/config response.
	 *
	 * @param string $body Raw body.
	 * @param int    $code HTTP status.
	 */
	private function stub_config( string $body, int $code = 200 ): void {
		Functions\expect( 'wp_remote_get' )->once()->andReturn( [ 'config' ] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( $code );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( $body );
	}

	/**
	 * Fake WP_Screen with the given id.
	 *
	 * @param string $id Screen id.
	 * @return object
	 */
	private function screen( string $id ): object {
		return (object) [ 'id' => $id ];
	}

	public function test_register_hooks_current_screen_only(): void {
		TierSync::register();

		$this->assertNotFalse( has_action( 'current_screen', [ TierSync::class, 'on_current_screen' ] ) );
		$this->assertFalse( has_action( 'init', [ TierSync::class, 'on_current_screen' ] ) );
	}

	/**
	 * @dataProvider screen_ids
	 */
	public function test_recognises_plume_screens( string $id, bool $expected ): void {
		$this->assertSame( $expected, TierSync::is_plume_screen( $id ) );
	}

	/**
	 * @return array<string, array{string, bool}>
	 */
	public static function screen_ids(): array {
		return [
			'dashboard'          => [ 'toplevel_page_plume', true ],
			'seo'                => [ 'plume-ai_page_plume-seo', true ],
			'translated parent'  => [ 'plume-ki_page_plume-settings', true ],
			'posts'              => [ 'edit-post', false ],
			'other plugin'       => [ 'toplevel_page_plumber', false ],
			'other plugin child' => [ 'tools_page_plumber-tool', false ],
		];
	}

	public function test_non_plume_screen_makes_no_request(): void {
		Functions\expect( 'wp_remote_get' )->never();

		TierSync::on_current_screen( $this->screen( 'edit-post' ) );

		$this->assertSame( [], $this->transients );
	}

	public function test_unregistered_site_makes_no_request(): void {
		$this->options = [];
		Functions\expect( 'wp_remote_get' )->never();

		TierSync::on_current_screen( $this->screen( 'toplevel_page_plume' ) );

		$this->assertSame( [], $this->transients );
	}

	/**
	 * A site with nothing chosen has no token, so a direct sync sends nothing either.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_direct_sync_with_nothing_chosen_sends_nothing(): void {
		$this->options = [];
		Functions\when( '__' )->returnArg();
		Functions\expect( 'wp_remote_get' )->never();

		$result = TierSync::sync();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'not_registered', $result->get_error_code() );
	}

	public function test_recent_sync_makes_no_request(): void {
		$this->transients[ TierSync::TRANSIENT ] = 1;
		Functions\expect( 'wp_remote_get' )->never();

		TierSync::on_current_screen( $this->screen( 'plume-ai_page_plume-seo' ) );

		$this->addToAssertionCount( 1 );
	}

	public function test_plume_screen_adopts_a_new_tier_and_clears_caches(): void {
		$this->stub_config( '{"tier":"pro_managed"}' );
		Monkey\Actions\expectDone( 'plume_tier_changed' )->once()->with( 'pro_managed' );

		TierSync::on_current_screen( $this->screen( 'toplevel_page_plume' ) );

		$this->assertSame( 'pro_managed', $this->options[ TierManager::SITE_OPTION ] );
		$this->assertSame( 1, $this->transients[ TierSync::TRANSIENT ] );
		$this->assertContains( 'plume_credit_limit_pro_managed', $this->deleted );
		$this->assertContains( 'plume_credit_limit_free', $this->deleted );
		$this->assertContains( 'plume_managed_catalogue_pro_managed', $this->deleted );
	}

	public function test_unchanged_tier_writes_nothing_but_the_transient(): void {
		$this->options[ TierManager::SITE_OPTION ] = 'free';
		$this->stub_config( '{"tier":"free"}' );
		Monkey\Actions\expectDone( 'plume_tier_changed' )->never();

		$this->assertSame( 'free', TierSync::sync() );
		$this->assertSame( [], $this->deleted );
		$this->assertSame( 1, $this->transients[ TierSync::TRANSIENT ] );
	}

	public function test_unverified_paid_tier_is_signed_when_the_worker_confirms_it(): void {
		$this->options[ TierManager::SITE_OPTION ] = 'pro_managed';
		$this->options['plume_tier_sync_secret']   = 'secret';
		$this->stub_config( '{"tier":"pro_managed"}' );
		Monkey\Actions\expectDone( 'plume_tier_changed' )->never();

		$this->assertSame( 'free', TierManager::get_user_tier() );
		$this->assertSame( 'pro_managed', TierSync::sync() );
		$this->assertSame( 'pro_managed', TierManager::get_user_tier() );
		$this->assertSame( 1, $this->transients[ TierSync::TRANSIENT ] );
	}

	public function test_failed_screen_sync_backs_off_for_an_hour(): void {
		$this->stub_config( 'oops', 500 );

		TierSync::on_current_screen( $this->screen( 'toplevel_page_plume' ) );

		$this->assertSame( 1, $this->transients[ TierSync::FAILURE_TRANSIENT ] );
		$this->assertArrayNotHasKey( TierSync::TRANSIENT, $this->transients );
	}

	public function test_recent_failure_makes_no_request(): void {
		$this->transients[ TierSync::FAILURE_TRANSIENT ] = 1;
		Functions\expect( 'wp_remote_get' )->never();

		TierSync::on_current_screen( $this->screen( 'toplevel_page_plume' ) );

		$this->addToAssertionCount( 1 );
	}

	public function test_worker_downgrade_is_adopted(): void {
		$this->options[ TierManager::SITE_OPTION ] = 'pro_managed';
		$this->stub_config( '{"tier":"free"}' );

		$this->assertSame( 'free', TierSync::sync() );
		$this->assertSame( 'free', $this->options[ TierManager::SITE_OPTION ] );
	}

	public function test_unknown_tier_is_rejected(): void {
		$this->options[ TierManager::SITE_OPTION ] = 'free';
		$this->stub_config( '{"tier":"enterprise"}' );

		$result = TierSync::sync();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'invalid_tier', $result->get_error_code() );
		$this->assertSame( 'free', $this->options[ TierManager::SITE_OPTION ] );
		$this->assertArrayNotHasKey( TierSync::TRANSIENT, $this->transients );
	}

	public function test_worker_failure_is_reported_and_retried_next_load(): void {
		$this->stub_config( 'oops', 500 );

		$result = TierSync::sync();

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'config_unavailable', $result->get_error_code() );
		$this->assertArrayNotHasKey( TierSync::TRANSIENT, $this->transients );
	}
}
