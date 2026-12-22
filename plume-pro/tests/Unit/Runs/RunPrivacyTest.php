<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Runs;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Runs\RunPrivacy;

class RunPrivacyTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_register_adds_the_exporter_and_the_eraser(): void {
		RunPrivacy::register();

		$this->assertNotFalse( has_filter( 'wp_privacy_personal_data_exporters', [ RunPrivacy::class, 'add_exporter' ] ) );
		$this->assertNotFalse( has_filter( 'wp_privacy_personal_data_erasers', [ RunPrivacy::class, 'add_eraser' ] ) );
	}

	public function test_the_exporter_and_eraser_keep_what_other_plugins_registered(): void {
		$exporters = RunPrivacy::add_exporter( [ 'other' => [ 'callback' => 'x' ] ] );
		$erasers   = RunPrivacy::add_eraser( [ 'other' => [ 'callback' => 'x' ] ] );

		$this->assertArrayHasKey( 'other', $exporters );
		$this->assertSame( [ RunPrivacy::class, 'export' ], $exporters['plume-background-runs']['callback'] );
		$this->assertArrayHasKey( 'other', $erasers );
		$this->assertSame( [ RunPrivacy::class, 'erase' ], $erasers['plume-background-runs']['callback'] );
	}

	public function test_an_address_that_is_not_valid_finishes_at_once_without_touching_the_database(): void {
		Functions\when( 'sanitize_email' )->justReturn( '' );

		$this->assertSame( [ 'data' => [], 'done' => true ], RunPrivacy::export( 'not an address', 1 ) );
		$erased = RunPrivacy::erase( 'not an address', 1 );
		$this->assertFalse( $erased['items_removed'] );
		$this->assertTrue( $erased['done'] );
	}
}
