<?php
/**
 * Unit tests for the home screen preferences.
 *
 * @package Plume\Tests\Unit\Admin
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Admin\HomePrefs;

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

/**
 * Covers the shape, the limits and the registration of the stored value.
 *
 * @since NEXT_VERSION
 */
class HomePrefsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_nothing_stored_gives_the_full_default_shape(): void {
		Functions\when( 'get_user_meta' )->justReturn( '' );

		$this->assertSame( HomePrefs::defaults(), HomePrefs::get( 3 ) );
		$this->assertSame( [ 'pinned', 'uses', 'dismissed', 'setupHidden', 'proDismissed' ], array_keys( HomePrefs::defaults() ) );
	}

	public function test_junk_values_fall_back_to_the_defaults(): void {
		$this->assertSame( HomePrefs::defaults(), HomePrefs::sanitize( 'text' ) );
		$this->assertSame( HomePrefs::defaults(), HomePrefs::sanitize( null ) );
		$this->assertSame( HomePrefs::defaults(), HomePrefs::sanitize( [ 'pinned' => 'x', 'uses' => 5, 'dismissed' => false ] ) );
	}

	public function test_ids_must_look_like_action_ids(): void {
		$clean = HomePrefs::sanitize(
			[
				'pinned' => [ 'write-post', 'Write Post', '<script>', 'write-post', '../x', str_repeat( 'a', 41 ), 7, 'fill-seo-fields' ],
				'uses'   => [
					'write-post'  => '4',
					'bad id'      => 2,
					'create-image' => 0,
					'review-seo'  => 99999999,
				],
			]
		);

		$this->assertSame( [ 'write-post', 'fill-seo-fields' ], $clean['pinned'] );
		$this->assertSame(
			[
				'write-post' => 4,
				'review-seo' => 1000000,
			],
			$clean['uses']
		);
	}

	public function test_lists_are_capped(): void {
		$many = [];
		for ( $i = 0; $i < 100; $i++ ) {
			$many[ 'id-' . $i ] = $i + 1;
		}
		$clean = HomePrefs::sanitize(
			[
				'pinned'    => array_keys( $many ),
				'uses'      => $many,
				'dismissed' => array_map( static fn( $n ) => time(), $many ),
			]
		);

		$this->assertCount( HomePrefs::MAX_ITEMS, $clean['pinned'] );
		$this->assertCount( HomePrefs::MAX_ITEMS, $clean['uses'] );
		$this->assertCount( HomePrefs::MAX_ITEMS, $clean['dismissed'] );
	}

	public function test_a_hide_older_than_thirty_days_is_dropped(): void {
		$now   = time();
		$clean = HomePrefs::sanitize(
			[
				'dismissed' => [
					'fix-seo'    => $now - 2 * DAY_IN_SECONDS,
					'set-voice'  => $now - 31 * DAY_IN_SECONDS,
					'first-post' => 'soon',
				],
			]
		);

		$this->assertSame( [ 'fix-seo' => $now - 2 * DAY_IN_SECONDS ], $clean['dismissed'] );
	}

	public function test_the_two_flags_are_booleans(): void {
		$clean = HomePrefs::sanitize(
			[
				'setupHidden'  => 1,
				'proDismissed' => 'yes',
			]
		);

		$this->assertTrue( $clean['setupHidden'] );
		$this->assertTrue( $clean['proDismissed'] );
		$this->assertFalse( HomePrefs::sanitize( [ 'setupHidden' => 0 ] )['setupHidden'] );
	}

	public function test_registration_exposes_a_strict_object_schema_to_the_users_route(): void {
		$captured = null;
		Functions\when( 'register_meta' )->alias(
			static function ( $type, $key, $args ) use ( &$captured ) {
				$captured = [ $type, $key, $args ];
				return true;
			}
		);

		HomePrefs::register_meta();

		$this->assertSame( 'user', $captured[0] );
		$this->assertSame( 'plume_home_prefs', $captured[1] );
		$args = $captured[2];
		$this->assertSame( 'object', $args['type'] );
		$this->assertTrue( $args['single'] );
		$this->assertSame( HomePrefs::defaults(), $args['default'] );
		$this->assertSame( [ HomePrefs::class, 'sanitize' ], $args['sanitize_callback'] );
		$schema = $args['show_in_rest']['schema'];
		$this->assertFalse( $schema['additionalProperties'] );
		$this->assertSame( [ 'pinned', 'uses', 'dismissed', 'setupHidden', 'proDismissed' ], array_keys( $schema['properties'] ) );
		$this->assertSame( [ 'type' => 'integer' ], $schema['properties']['uses']['additionalProperties'] );
	}

	public function test_only_a_user_the_current_user_may_edit_can_be_written(): void {
		Functions\when( 'current_user_can' )->alias( static fn( $cap, $id = 0 ) => 'edit_user' === $cap && 7 === $id );

		$this->assertTrue( HomePrefs::can_write( false, 'plume_home_prefs', 7 ) );
		$this->assertFalse( HomePrefs::can_write( true, 'plume_home_prefs', 8 ) );
	}
}
