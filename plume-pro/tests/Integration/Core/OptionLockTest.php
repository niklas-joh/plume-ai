<?php
/**
 * Reading an option afresh.
 *
 * @package Plume\Pro\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\Core;

use Plume\Pro\Core\OptionLock;
use WP_UnitTestCase;

/**
 * What forgetting one option changes in the cache, and what it leaves alone.
 */
class OptionLockTest extends WP_UnitTestCase {

	public function test_forgetting_an_option_keeps_what_is_known_of_other_missing_options(): void {
		global $wpdb;
		$this->assertFalse( get_option( 'plume_test_written_elsewhere' ) );
		$this->assertFalse( get_option( 'plume_test_still_missing' ) );
		// As another request would write it: past this request's cache.
		$wpdb->insert(
			$wpdb->options,
			[
				'option_name'  => 'plume_test_written_elsewhere',
				'option_value' => 'there',
				'autoload'     => 'off',
			]
		);

		OptionLock::forget( 'plume_test_written_elsewhere' );

		$this->assertSame( 'there', get_option( 'plume_test_written_elsewhere' ) );
		$queries = $wpdb->num_queries;
		$this->assertFalse( get_option( 'plume_test_still_missing' ) );
		$this->assertSame( $queries, $wpdb->num_queries );
	}
}
