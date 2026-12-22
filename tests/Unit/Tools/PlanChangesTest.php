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

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->stored = [];
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_post_meta' )->alias( fn( int $id, string $key, bool $single = false ) => $this->stored[ $key ] ?? [] );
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
			[ 'rank_math_title' => 'Shop' ]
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
				[ 'subtitle' => 'Same' ]
			)
		);
	}

	public function test_values_are_compared_as_strings_so_a_reformatted_number_is_shown(): void {
		$this->stored = [ '_price' => [ '1.0' ] ];

		$changes = PlanChanges::describe( $this->post(), [], [ '_price' => '1.00' ] );

		$this->assertSame( '1.0', $changes[0]['current'] );
		$this->assertSame( '1.00', $changes[0]['proposed'] );
	}

	public function test_titles_are_compared_and_returned_with_entities_decoded(): void {
		$this->assertSame( [], PlanChanges::describe( $this->post( [ 'post_title' => 'Fish &amp; chips' ] ), [ 'post_title' => 'Fish & chips' ], [] ) );

		$changes = PlanChanges::describe( $this->post( [ 'post_title' => 'Fish &amp; chips' ] ), [ 'post_title' => 'Fish &amp; rice' ], [] );

		$this->assertSame( 'Fish & chips', $changes[0]['current'] );
		$this->assertSame( 'Fish & rice', $changes[0]['proposed'] );
	}

	/**
	 * @dataProvider stored_data_that_is_not_one_value
	 * @param array $stored What get_post_meta() returns for the key.
	 */
	public function test_stored_data_that_is_not_one_text_value_is_reported_as_null( array $stored ): void {
		$this->stored = [ 'subtitle' => $stored ];

		$changes = PlanChanges::describe( $this->post(), [], [ 'subtitle' => 'Text' ] );

		$this->assertNull( $changes[0]['current'] );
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
		$changes = PlanChanges::describe( $this->post( [ 'post_status' => $from ] ), [ 'post_status' => $to ], [] );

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

	public function test_a_new_post_has_no_current_values(): void {
		Functions\expect( 'get_post_meta' )->never();

		$changes = PlanChanges::describe( null, [], [ 'subtitle' => 'New' ] );

		$this->assertSame( '', $changes[0]['current'] );
	}

	public function test_skipped_keys_carry_their_labels_and_reasons_and_an_unknown_key_has_no_label(): void {
		$this->assertSame(
			[
				[
					'key'    => '_yoast_wpseo_title',
					'label'  => 'SEO title (Yoast SEO)',
					'reason' => 'cannot_edit_field',
				],
				[
					'key'    => '_my_private',
					'label'  => '',
					'reason' => 'site',
				],
				[
					'key'    => '2024',
					'label'  => '',
					'reason' => 'site',
				],
			],
			PlanChanges::skipped(
				[
					'_yoast_wpseo_title' => 'cannot_edit_field',
					'_my_private'        => 'site',
					'2024'               => 'site',
				]
			)
		);
	}

	public function test_says_nothing_when_nothing_was_left_out(): void {
		$this->assertSame( '', PlanChanges::not_saved_message( [] ) );
	}

	public function test_says_which_fields_were_not_saved_and_why(): void {
		$this->assertSame(
			'Not saved, because you are not allowed to edit them: SEO title (Yoast SEO), subtitle. Not saved, because this site does not allow it: _sku_x.',
			PlanChanges::not_saved_message(
				[
					'_sku_x'             => 'site',
					'_yoast_wpseo_title' => 'cannot_edit_field',
					'subtitle'           => 'cannot_edit_field',
				]
			)
		);
	}
}
