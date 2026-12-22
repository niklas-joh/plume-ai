<?php
declare( strict_types=1 );

namespace Plume\Pro\Tests\Unit\Runs;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Pro\Runs\RunPrivacy;

class RunPrivacyTest extends TestCase {

	/**
	 * The database object before the test.
	 *
	 * @var object|null
	 */
	private $previous_wpdb;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_register_adds_the_exporter_and_the_eraser(): void {
		RunPrivacy::register();

		$this->assertNotFalse( has_filter( 'wp_privacy_personal_data_exporters', [ RunPrivacy::class, 'add_exporter' ] ) );
		$this->assertNotFalse( has_filter( 'wp_privacy_personal_data_erasers', [ RunPrivacy::class, 'add_eraser' ] ) );
	}

	public function test_the_exporter_and_eraser_keep_what_other_plugins_registered(): void {
		$this->tables( true );
		$exporters = RunPrivacy::add_exporter( [ 'other' => [ 'callback' => 'x' ] ] );
		$erasers   = RunPrivacy::add_eraser( [ 'other' => [ 'callback' => 'x' ] ] );

		$this->assertArrayHasKey( 'other', $exporters );
		$this->assertSame( [ RunPrivacy::class, 'export' ], $exporters['plume-background-runs']['callback'] );
		$this->assertArrayHasKey( 'other', $erasers );
		$this->assertSame( [ RunPrivacy::class, 'erase' ], $erasers['plume-background-runs']['callback'] );
	}

	public function test_nothing_is_added_on_a_site_without_the_run_tables(): void {
		$this->tables( false );

		$this->assertSame( [], RunPrivacy::add_exporter( [] ) );
		$this->assertSame( [], RunPrivacy::add_eraser( [] ) );
	}

	/**
	 * A database that has, or has not, the run tables.
	 *
	 * @param bool $present Whether they are there.
	 */
	private function tables( bool $present ): void {
		$GLOBALS['wpdb'] = new class( $present ) {
			public string $prefix = 'wp_';

			public function __construct( private bool $present ) {}

			public function esc_like( string $text ): string {
				return $text;
			}

			public function prepare( string $query, string $value ): string {
				return $value;
			}

			public function get_var( string $query ): ?string {
				return $this->present ? $query : null;
			}
		};
	}

	public function test_an_address_that_is_not_valid_finishes_at_once_without_touching_the_database(): void {
		Functions\when( 'sanitize_email' )->justReturn( '' );

		$this->assertSame( [ 'data' => [], 'done' => true ], RunPrivacy::export( 'not an address', 1 ) );
		$erased = RunPrivacy::erase( 'not an address', 1 );
		$this->assertFalse( $erased['items_removed'] );
		$this->assertTrue( $erased['done'] );
	}
}
