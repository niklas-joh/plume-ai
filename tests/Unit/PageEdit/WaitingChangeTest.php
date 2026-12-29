<?php
/**
 * Unit tests for WaitingChange.
 *
 * @package Plume\Tests\Unit\PageEdit
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\PageEdit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\PageEdit\WaitingChange;

/**
 * Exercises WaitingChange::replaces() edge cases and settled() leaf filtering.
 */
class WaitingChangeTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * replaces() returns WP_Error when two waiting entries share a target and
	 * only one copy of that target is given.
	 */
	public function test_replaces_returns_error_for_duplicate_waiting_targets(): void {
		$result = WaitingChange::replaces( [ 'target_a', 'target_a' ], [ 'target_a' ], [] );

		$this->assertInstanceOf( \WP_Error::class, $result );
	}

	/**
	 * replaces() returns true when given is empty and every waiting item is
	 * listed in take_back (take-back-only drops all path).
	 */
	public function test_replaces_true_when_all_waiting_items_are_taken_back(): void {
		$result = WaitingChange::replaces( [ 't1', 't2' ], [], [ 0, 1 ] );

		$this->assertTrue( $result );
	}

	/**
	 * settled() keeps false and 0 (strict comparison), but filters '', null and [].
	 */
	public function test_settled_keeps_false_and_zero_but_filters_empty(): void {
		Functions\when( 'wp_json_encode' )->alias( static fn( $v ) => json_encode( $v ) );

		$with_false = WaitingChange::of_addition( [ 'v' => false ] );
		$with_zero  = WaitingChange::of_addition( [ 'v' => 0 ] );
		$with_empty = WaitingChange::of_addition( [ 'v' => '' ] );
		$with_null  = WaitingChange::of_addition( [ 'v' => null ] );

		$this->assertStringContainsString( '"v"', $with_false, 'false leaf must survive' );
		$this->assertStringContainsString( '"v"', $with_zero, '0 leaf must survive' );
		$this->assertStringNotContainsString( '"v"', $with_empty, 'empty-string leaf must be filtered' );
		$this->assertStringNotContainsString( '"v"', $with_null, 'null leaf must be filtered' );
	}
}
