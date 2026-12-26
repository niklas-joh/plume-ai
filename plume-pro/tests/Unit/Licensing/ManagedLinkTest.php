<?php
/**
 * Unit tests for the licence link.
 *
 * @package Plume\Pro\Tests\Unit\Licensing
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Licensing;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Pro\Licensing\ManagedLink;

/**
 * Covers ManagedLink's decisions. The request itself is the free plugin's LicenceLink,
 * covered there; the SDK is not loaded in unit tests.
 *
 * @since NEXT_VERSION
 */
class ManagedLinkTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		defined( 'HOUR_IN_SECONDS' ) || define( 'HOUR_IN_SECONDS', 3600 );
		defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 );
		Functions\when( 'is_wp_error' )->alias( static fn( $value ) => $value instanceof \WP_Error );
		$this->reset_ran();
	}

	/**
	 * Reset the static $ran flag between tests to avoid cross-test contamination.
	 */
	private function reset_ran(): void {
		$ref = new \ReflectionProperty( ManagedLink::class, 'ran' );
		$ref->setAccessible( true );
		$ref->setValue( null, false );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_reads_install_and_licence_ids_from_the_sdk_site(): void {
		$site = (object) [
			'id'         => 777,
			'license_id' => '888',
		];

		$this->assertSame( [ '777', '888' ], ManagedLink::ids( $site ) );
	}

	public function test_an_install_without_a_licence_gives_an_empty_licence_id(): void {
		$this->assertSame( [ '777', '' ], ManagedLink::ids( (object) [ 'id' => '777' ] ) );
		$this->assertSame( [ '777', '' ], ManagedLink::ids( (object) [ 'id' => '777', 'license_id' => null ] ) );
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public static function unusable_sites(): array {
		return [
			'no site yet'      => [ null ],
			'not an object'    => [ '777' ],
			'no id'            => [ (object) [] ],
			'zero id'          => [ (object) [ 'id' => 0 ] ],
			'text id'          => [ (object) [ 'id' => '../x' ] ],
			'array id'         => [ (object) [ 'id' => [ 777 ] ] ],
		];
	}

	/**
	 * @dataProvider unusable_sites
	 * @param mixed $site Value the SDK might return.
	 */
	public function test_gives_no_ids_for_an_unusable_site( $site ): void {
		$this->assertNull( ManagedLink::ids( $site ) );
	}

	public function test_a_malformed_licence_id_is_left_out_not_sent(): void {
		$this->assertSame( [ '777', '' ], ManagedLink::ids( (object) [ 'id' => '777', 'license_id' => 'abc' ] ) );
	}

	public function test_knows_plume_screens(): void {
		$this->assertTrue( ManagedLink::is_plume_screen( 'toplevel_page_plume' ) );
		$this->assertTrue( ManagedLink::is_plume_screen( 'plume-ai_page_plume-settings' ) );
		$this->assertFalse( ManagedLink::is_plume_screen( 'dashboard' ) );
		$this->assertFalse( ManagedLink::is_plume_screen( 'edit-post' ) );
	}

	/**
	 * Make the request look like an administrator in the dashboard.
	 *
	 * @param bool $admin Whether the user may manage options in the dashboard.
	 */
	private function as_request( bool $admin ): void {
		Functions\when( 'is_admin' )->justReturn( $admin );
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'current_user_can' )->justReturn( $admin );
	}

	/**
	 * Stub the free plugin's Extension API for link().
	 *
	 * @param mixed $registered  What ensure_registered() returns (null when registered).
	 * @param mixed $link_answer What link_licence() returns.
	 * @param mixed $sync_answer What sync_tier() returns; calls are counted in $this->syncs.
	 */
	private function stub_api( $registered, $link_answer, $sync_answer = 'pro_managed' ): void {
		$this->syncs = 0;
		\Patchwork\redefine( 'Plume\Extension\Api::ensure_registered', static fn() => $registered );
		\Patchwork\redefine( 'Plume\Extension\Api::link_licence', static fn() => $link_answer );
		\Patchwork\redefine(
			'Plume\Extension\Api::sync_tier',
			function () use ( $sync_answer ) {
				++$this->syncs;
				return $sync_answer;
			}
		);
		Functions\when( 'sanitize_key' )->alias( static fn( $k ) => strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $k ) ) );
	}

	/** @var int */
	private int $syncs = 0;

	public function test_does_nothing_on_other_screens(): void {
		Functions\expect( 'get_transient' )->never();

		ManagedLink::on_current_screen( (object) [ 'id' => 'dashboard' ] );
		ManagedLink::on_current_screen( null );
	}

	public function test_does_nothing_for_a_user_who_cannot_manage_options(): void {
		$this->as_request( false );
		Functions\expect( 'get_transient' )->never();
		Functions\expect( 'update_option' )->never();

		ManagedLink::on_current_screen( (object) [ 'id' => 'toplevel_page_plume' ] );
	}

	public function test_does_nothing_while_a_recent_check_holds_it_back(): void {
		$this->as_request( true );
		Functions\expect( 'get_transient' )->once()->with( ManagedLink::TRANSIENT )->andReturn( 1 );
		Functions\expect( 'update_option' )->never();

		ManagedLink::on_current_screen( (object) [ 'id' => 'toplevel_page_plume' ] );

		$this->assertFalse( has_action( 'shutdown', [ ManagedLink::class, 'check_after_screen' ] ) );
	}

	public function test_checks_both_holds_when_neither_is_set(): void {
		$this->as_request( true );
		Functions\expect( 'get_transient' )->twice()->andReturn( false );
		$runs = 0;
		\Patchwork\redefine(
			ManagedLink::class . '::run',
			static function () use ( &$runs ) {
				++$runs;
				return null;
			}
		);

		ManagedLink::on_current_screen( (object) [ 'id' => 'toplevel_page_plume' ] );

		// Nothing is asked while the screen loads.
		$this->assertSame( 0, $runs );
		$this->assertNotFalse( has_action( 'shutdown', [ ManagedLink::class, 'check_after_screen' ] ) );
		ManagedLink::check_after_screen();
		$this->assertSame( 1, $runs );
	}

	public function test_a_licence_change_clears_both_holds(): void {
		$this->as_request( true );
		Functions\expect( 'delete_transient' )->once()->with( ManagedLink::TRANSIENT );
		Functions\expect( 'delete_transient' )->once()->with( ManagedLink::FAILURE_TRANSIENT );

		ManagedLink::on_licence_change();
	}

	public function test_a_licence_change_off_the_dashboard_only_clears_the_holds(): void {
		$this->as_request( false );
		Functions\expect( 'delete_transient' )->twice();
		Functions\expect( 'update_option' )->never();
		Functions\expect( 'set_transient' )->never();

		ManagedLink::on_licence_change();
	}

	public function test_a_linked_answer_adopts_the_plan_and_holds_for_a_day(): void {
		$this->stub_api( null, [ 'linked' => true, 'tier' => 'pro_managed', 'reason' => '' ] );
		Functions\expect( 'update_option' )->once()->with( ManagedLink::OPTION_STATUS, 'linked', false );
		Functions\expect( 'set_transient' )->once()->with( ManagedLink::TRANSIENT, 1, DAY_IN_SECONDS );

		$result = ManagedLink::link( [ '777', '888' ] );

		$this->assertTrue( $result['linked'] );
		$this->assertSame( 1, $this->syncs );
	}

	public function test_an_answer_without_the_allowance_stores_its_reason_and_holds_for_an_hour(): void {
		$this->stub_api( null, [ 'linked' => false, 'tier' => 'free', 'reason' => 'No Licence!' ] );
		Functions\expect( 'update_option' )->once()->with( ManagedLink::OPTION_STATUS, 'nolicence', false );
		Functions\expect( 'set_transient' )->once()->with( ManagedLink::FAILURE_TRANSIENT, 1, HOUR_IN_SECONDS );

		ManagedLink::link( [ '777', '' ] );

		$this->assertSame( 1, $this->syncs );
	}

	public function test_a_long_or_missing_reason_is_cut_or_replaced(): void {
		$this->stub_api( null, [ 'linked' => false, 'tier' => 'free', 'reason' => str_repeat( 'a', 200 ) ] );
		Functions\expect( 'update_option' )->once()->with( ManagedLink::OPTION_STATUS, str_repeat( 'a', 64 ), false );
		Functions\when( 'set_transient' )->justReturn( true );
		ManagedLink::link( [ '777', '' ] );
	}

	public function test_a_failed_request_stores_the_code_and_holds_for_an_hour(): void {
		$this->stub_api( null, new \WP_Error( 'service_unavailable', 'x' ) );
		Functions\expect( 'update_option' )->once()->with( ManagedLink::OPTION_STATUS, 'service_unavailable', false );
		Functions\expect( 'set_transient' )->once()->with( ManagedLink::FAILURE_TRANSIENT, 1, HOUR_IN_SECONDS );

		$result = ManagedLink::link( [ '777', '' ] );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 0, $this->syncs );
	}

	public function test_a_site_that_cannot_register_is_not_linked(): void {
		$this->stub_api( new \WP_Error( 'not_registered', 'x' ), [ 'linked' => true, 'tier' => 'pro_managed', 'reason' => '' ] );
		Functions\expect( 'update_option' )->once()->with( ManagedLink::OPTION_STATUS, 'not_registered', false );
		Functions\expect( 'set_transient' )->once()->with( ManagedLink::FAILURE_TRANSIENT, 1, HOUR_IN_SECONDS );

		$this->assertInstanceOf( \WP_Error::class, ManagedLink::link( [ '777', '' ] ) );
		$this->assertSame( 0, $this->syncs );
	}

	public function test_too_soon_keeps_the_stored_status_and_retries_in_an_hour(): void {
		$this->stub_api( null, new \WP_Error( 'too_soon', 'x' ) );
		Functions\expect( 'update_option' )->never();
		Functions\expect( 'set_transient' )->once()->with( ManagedLink::FAILURE_TRANSIENT, 1, HOUR_IN_SECONDS );

		ManagedLink::link( [ '777', '' ] );
	}

	public function test_a_service_that_is_switched_off_is_asked_again_tomorrow(): void {
		$this->stub_api( null, new \WP_Error( 'not_enabled', 'x' ) );
		Functions\expect( 'update_option' )->once()->with( ManagedLink::OPTION_STATUS, 'not_enabled', false );
		Functions\expect( 'set_transient' )->once()->with( ManagedLink::FAILURE_TRANSIENT, 1, DAY_IN_SECONDS );

		ManagedLink::link( [ '777', '' ] );
	}

	public function test_a_failed_plan_sync_is_recorded_and_retried_in_an_hour(): void {
		$this->stub_api( null, [ 'linked' => true, 'tier' => 'pro_managed', 'reason' => '' ], new \WP_Error( 'sync', 'x' ) );
		Functions\expect( 'update_option' )->once()->with( ManagedLink::OPTION_STATUS, 'sync_failed', false );
		Functions\expect( 'set_transient' )->once()->with( ManagedLink::FAILURE_TRANSIENT, 1, HOUR_IN_SECONDS );

		ManagedLink::link( [ '777', '888' ] );
	}

	public function test_run_does_nothing_when_the_free_plugin_cannot_link_licences(): void {
		\Patchwork\redefine( 'Plume\Extension\Api::supports', static fn() => false );
		Functions\expect( 'update_option' )->never();

		$this->assertNull( ManagedLink::run() );
	}

	public function test_run_does_nothing_without_a_freemius_install(): void {
		\Patchwork\redefine( 'Plume\Extension\Api::supports', static fn() => true );
		Functions\expect( 'update_option' )->never();

		// The SDK is not started in unit tests, so there is no site to read ids from.
		$this->assertNull( ManagedLink::run() );
	}

	public function test_run_does_not_fire_twice_in_the_same_page_load(): void {
		$ref = new \ReflectionProperty( ManagedLink::class, 'ran' );
		$ref->setAccessible( true );
		$ref->setValue( null, true );

		Functions\expect( 'update_option' )->never();

		$this->assertNull( ManagedLink::run() );
	}

	public function test_run_delegates_to_link_with_valid_ids(): void {
		\Patchwork\redefine( 'Plume\Extension\Api::supports', static fn() => true );
		\Patchwork\redefine( 'Plume\Pro\Licensing\ManagedLink::ids', static fn( $site ) => [ '777', '888' ] );
		$this->stub_api( null, [ 'linked' => true, 'tier' => 'pro_managed', 'reason' => '' ] );

		Functions\expect( 'update_option' )->once()->with( ManagedLink::OPTION_STATUS, 'linked', false );
		Functions\expect( 'set_transient' )->once()->with( ManagedLink::TRANSIENT, 1, DAY_IN_SECONDS );

		$result = ManagedLink::run();

		$this->assertIsArray( $result );
		$this->assertTrue( $result['linked'] );
		$this->assertSame( 1, $this->syncs );
	}

	public function test_registers_a_screen_check_and_no_front_end_or_cron_hook(): void {
		ManagedLink::register();

		$this->assertNotFalse( has_action( 'current_screen', [ ManagedLink::class, 'on_current_screen' ] ) );
		$this->assertFalse( has_action( 'init', [ ManagedLink::class, 'run' ] ) );
		$this->assertFalse( has_action( 'wp', [ ManagedLink::class, 'run' ] ) );
	}

	public function test_connecting_plume_clears_the_holds(): void {
		ManagedLink::register();
		$this->assertNotFalse( has_action( 'plume_connection_chosen', [ ManagedLink::class, 'on_licence_change' ] ) );

		// The connect button calls a REST route, so is_admin() is false there: only the holds are cleared.
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\expect( 'delete_transient' )->once()->with( ManagedLink::TRANSIENT );
		Functions\expect( 'delete_transient' )->once()->with( ManagedLink::FAILURE_TRANSIENT );
		Functions\expect( 'set_transient' )->never();

		ManagedLink::on_licence_change();
	}
}
