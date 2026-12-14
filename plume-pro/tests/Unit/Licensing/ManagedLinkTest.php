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

	public function test_does_nothing_on_other_screens(): void {
		Functions\expect( 'get_transient' )->never();

		ManagedLink::on_current_screen( (object) [ 'id' => 'dashboard' ] );
		ManagedLink::on_current_screen( null );
	}

	public function test_does_nothing_while_a_recent_check_holds_it_back(): void {
		Functions\when( 'get_transient' )->justReturn( 1 );
		Functions\expect( 'wp_remote_post' )->never();
		Functions\expect( 'update_option' )->never();

		ManagedLink::on_current_screen( (object) [ 'id' => 'toplevel_page_plume' ] );
	}

	public function test_registers_a_screen_check_and_no_front_end_or_cron_hook(): void {
		ManagedLink::register();

		$this->assertNotFalse( has_action( 'current_screen', [ ManagedLink::class, 'on_current_screen' ] ) );
		$this->assertFalse( has_action( 'init', [ ManagedLink::class, 'run' ] ) );
		$this->assertFalse( has_action( 'wp', [ ManagedLink::class, 'run' ] ) );
	}
}
