<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Tools;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Tools\PlanChanges;
use PHPUnit\Framework\TestCase;

class PlanChangesTest extends TestCase {

	/**
	 * Stored meta, keyed by meta key; each value is the list get_post_meta() returns.
	 *
	 * @var array<string, array>
	 */
	private array $stored = [];

	/**
	 * Arguments of every user_can() call.
	 *
	 * @var array[]
	 */
	private array $access_checks = [];

	/**
	 * What user_can() answers.
	 *
	 * @var bool
	 */
	private bool $may_read = true;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->stored        = [];
		$this->access_checks = [];
		$this->may_read      = true;
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_post_meta' )->alias( fn( int $id, string $key, bool $single = false ) => $this->stored[ $key ] ?? [] );
		Functions\when( 'is_protected_meta' )->alias( static fn( string $key ) => str_starts_with( $key, '_' ) );
		Functions\when( 'user_can' )->alias(
			function ( ...$args ): bool {
				$this->access_checks[] = $args;
				return $this->may_read;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function post( array $overrides = [] ): object {
		return (object) array_merge(
			[
				'ID'          => 9,
				'post_type'   => 'page',
				'post_title'  => 'Shop',
				'post_status' => 'publish',
			],
			$overrides
		);
	}

	public function test_lists_status_then_title_then_meta(): void {
		$changes = PlanChanges::describe(
			$this->post(),
			[
				'post_title'  => 'Our shop',
				'post_status' => 'draft',
			],
			[ 'rank_math_title' => 'Shop' ],
			1
		);

		$this->assertSame(
			[
				[
					'field'      => 'status',
					'key'        => 'post_status',
					'label'      => '',
					'current'    => 'publish',
					'proposed'   => 'draft',
					'visibility' => 'offline',
				],
				[
					'field'      => 'title',
					'key'        => 'post_title',
					'label'      => '',
					'current'    => 'Shop',
					'proposed'   => 'Our shop',
					'visibility' => '',
				],
				[
					'field'      => 'meta',
					'key'        => 'rank_math_title',
					'label'      => 'SEO title (Rank Math)',
					'current'    => '',
					'proposed'   => 'Shop',
					'visibility' => '',
				],
			],
			$changes
		);
	}

	public function test_leaves_out_values_that_are_already_so(): void {
		$this->stored = [ 'subtitle' => [ 'Same' ] ];

		$this->assertSame(
			[],
			PlanChanges::describe(
				$this->post(),
				[
					'post_title'  => 'Shop',
					'post_status' => 'publish',
				],
				[ 'subtitle' => 'Same' ],
				1
			)
		);
	}

	public function test_values_are_compared_as_strings_so_a_reformatted_number_is_shown(): void {
		$this->stored = [ '_price' => [ '1.0' ] ];

		$changes = PlanChanges::describe( $this->post(), [], [ '_price' => '1.00' ], 1 );

		$this->assertSame( '1.0', $changes[0]['current'] );
		$this->assertSame( '1.00', $changes[0]['proposed'] );
	}

	public function test_titles_are_compared_and_returned_with_entities_decoded(): void {
		$this->assertSame( [], PlanChanges::describe( $this->post( [ 'post_title' => 'Fish &amp; chips' ] ), [ 'post_title' => 'Fish & chips' ], [], 1 ) );

		$changes = PlanChanges::describe( $this->post( [ 'post_title' => 'Fish &amp; chips' ] ), [ 'post_title' => 'Fish &amp; rice' ], [], 1 );

		$this->assertSame( 'Fish & chips', $changes[0]['current'] );
		$this->assertSame( 'Fish & rice', $changes[0]['proposed'] );
	}

	/**
	 * @dataProvider stored_data_that_is_not_one_value
	 * @param array $stored What get_post_meta() returns for the key.
	 */
	public function test_stored_data_that_is_not_one_text_value_is_reported_as_null( array $stored ): void {
		$this->stored = [ 'subtitle' => $stored ];

		$changes = PlanChanges::describe( $this->post(), [], [ 'subtitle' => 'Text' ], 1 );

		$this->assertNull( $changes[0]['current'] );
		$this->assertArrayNotHasKey( 'hidden', $changes[0] );
	}

	public static function stored_data_that_is_not_one_value(): array {
		return [
			'an array'       => [ [ [ 'a' => 1 ] ] ],
			'several values' => [ [ 'one', 'two' ] ],
		];
	}

	/**
	 * @dataProvider status_moves
	 * @param string $from       Status now.
	 * @param string $to         Proposed status.
	 * @param string $visibility What the move does to visitors.
	 */
	public function test_says_what_a_status_change_does_to_visitors( string $from, string $to, string $visibility ): void {
		$changes = PlanChanges::describe( $this->post( [ 'post_status' => $from ] ), [ 'post_status' => $to ], [], 1 );

		$this->assertSame( $visibility, $changes[0]['visibility'] );
	}

	public static function status_moves(): array {
		return [
			'publish to draft'    => [ 'publish', 'draft', 'offline' ],
			'publish to private'  => [ 'publish', 'private', 'offline' ],
			'publish to trash'    => [ 'publish', 'trash', 'offline' ],
			'future to draft'     => [ 'future', 'draft', 'unscheduled' ],
			'future to pending'   => [ 'future', 'pending', 'unscheduled' ],
			'draft to publish'    => [ 'draft', 'publish', 'live' ],
			'private to publish'  => [ 'private', 'publish', 'live' ],
			'draft to pending'    => [ 'draft', 'pending', '' ],
			'future to private'   => [ 'future', 'private', '' ],
		];
	}

	public function test_hides_a_value_the_user_may_not_read_but_still_lists_the_row(): void {
		$this->stored = [ 'secret_note' => [ 'Private words' ] ];
		$this->may_read = false;

		// Equal to the stored value: still listed, so the omission cannot be used to guess it.
		$changes = PlanChanges::describe( $this->post(), [], [ 'secret_note' => 'Private words' ], 1 );

		$this->assertNull( $changes[0]['current'] );
		$this->assertTrue( $changes[0]['hidden'] );
		$this->assertSame( 'Private words', $changes[0]['proposed'] );
	}

	public function test_checks_read_access_for_an_unprotected_key_on_that_post(): void {
		PlanChanges::describe( $this->post(), [], [ 'subtitle' => 'New' ], 4 );

		$this->assertSame( [ [ 4, 'edit_post_meta', 9, 'subtitle' ] ], $this->access_checks );
	}

	public function test_does_not_check_an_allow_listed_protected_key_that_way(): void {
		// Core denies an underscored key without an auth callback, although Apply writes it.
		$this->stored = [ '_price' => [ '5' ] ];

		$changes = PlanChanges::describe( $this->post(), [], [ '_price' => '10' ], 1 );

		$this->assertSame( [], $this->access_checks );
		$this->assertSame( '5', $changes[0]['current'] );
		$this->assertArrayNotHasKey( 'hidden', $changes[0] );
	}

	/**
	 * @dataProvider access_rule_hooks
	 * @param string $hook Filter that holds the access rule for the key.
	 */
	public function test_checks_an_allow_listed_protected_key_that_has_an_access_rule( string $hook ): void {
		add_filter( $hook, '__return_false' );
		$this->stored   = [ '_price' => [ '5' ] ];
		$this->may_read = false;

		$changes = PlanChanges::describe( $this->post(), [], [ '_price' => '10' ], 4 );

		$this->assertSame( [ [ 4, 'edit_post_meta', 9, '_price' ] ], $this->access_checks );
		$this->assertNull( $changes[0]['current'] );
		$this->assertTrue( $changes[0]['hidden'] );
	}

	public static function access_rule_hooks(): array {
		return [
			'any post type'               => [ 'auth_post_meta__price' ],
			'one post type'               => [ 'auth_post_meta__price_for_page' ],
			'deprecated, still in core'   => [ 'auth_post_page_meta__price' ],
		];
	}

	public function test_a_new_post_has_no_current_values_and_no_access_check(): void {
		Functions\expect( 'get_post_meta' )->never();

		$changes = PlanChanges::describe( null, [], [ 'subtitle' => 'New' ], 1 );

		$this->assertSame( [], $this->access_checks );
		$this->assertSame( '', $changes[0]['current'] );
		$this->assertArrayNotHasKey( 'hidden', $changes[0] );
	}

	public function test_skipped_keys_carry_their_labels_and_an_unknown_key_has_none(): void {
		$this->assertSame(
			[
				[
					'key'   => '_yoast_wpseo_title',
					'label' => 'SEO title (Yoast SEO)',
				],
				[
					'key'   => '_my_private',
					'label' => '',
				],
			],
			PlanChanges::skipped( [ '_yoast_wpseo_title', '_my_private' ] )
		);
	}
}
