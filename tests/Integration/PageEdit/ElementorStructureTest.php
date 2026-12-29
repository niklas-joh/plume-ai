<?php
/**
 * Moving, removing and copying parts of an Elementor page, and its newer elements.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageEdit;

use Plume\PageEdit\ElementorChange;
use Plume\PageEdit\ElementorFields;
use Plume\PageEdit\ElementorStructure;
use Plume\Tests\Integration\IntegrationTestCase;

require_once dirname( __DIR__, 2 ) . '/Helpers/elementor-utils-stub.php';

/**
 * Real WordPress, because the checks rely on its HTML, shortcode and media functions.
 * The elements are in the shape Elementor stores them.
 *
 * @group integration
 */
class ElementorStructureTest extends IntegrationTestCase {

	private int $page;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->page = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$this->store( self::page() );
	}

	private static function widget( string $id, string $type, array $settings ): array {
		return [
			'id'         => $id,
			'elType'     => 'widget',
			'widgetType' => $type,
			'settings'   => $settings,
			'elements'   => [],
		];
	}

	private static function box( string $id, array $children, string $type = 'container', array $settings = [] ): array {
		return [
			'id'       => $id,
			'elType'   => $type,
			'settings' => $settings,
			'elements' => $children,
		];
	}

	private static function card( string $id, string $title ): array {
		return self::box(
			$id,
			[
				self::widget(
					"{$id}h",
					'heading',
					[
						'title'       => $title,
						'_element_id' => "anchor-{$id}",
					]
				),
				self::widget(
					"{$id}b",
					'button',
					[
						'text' => 'More',
						'link' => [ 'url' => "/{$id}/" ],
					]
				),
			]
		);
	}

	/**
	 * A row of two cards, a list, and a box that holds code.
	 */
	private static function page(): array {
		return [
			self::box( 'row', [ self::card( 'one', 'Bouquets' ), self::card( 'two', 'Weddings' ) ] ),
			self::box(
				'rest',
				[
					self::widget(
						'list',
						'icon-list',
						[
							'icon_list' => [
								[
									'_id'  => 'l1',
									'text' => 'Monday',
								],
								[
									'_id'  => 'l2',
									'text' => 'Friday',
								],
								[
									'_id'  => 'l3',
									'text' => 'Sunday',
								],
							],
						]
					),
				]
			),
			self::box( 'coded', [ self::widget( 'raw', 'html', [ 'html' => '<i>x</i>' ] ) ] ),
		];
	}

	private function store( array $elements ): void {
		update_post_meta( $this->page, '_elementor_data', wp_slash( (string) wp_json_encode( $elements ) ) );
	}

	/**
	 * Parts and boxes by ID, as the model is given them.
	 */
	private static function numbers( array $elements ): array {
		return array_column( self::parts( $elements ), 'number', 'id' );
	}

	private static function parts( array $elements ): array {
		return ElementorStructure::with_boxes( ElementorFields::parts( $elements ), ElementorStructure::map( $elements ) );
	}

	/**
	 * What checking a proposal gives.
	 */
	private static function checked( array $input, ?array $elements = null ): array|\WP_Error {
		$elements ??= self::page();

		return ElementorChange::checked( $input, self::parts( $elements ), $elements, 'Change it' );
	}

	public function test_boxes_are_numbered_after_the_parts_and_say_what_they_hold(): void {
		$parts = array_column( self::parts( self::page() ), null, 'id' );
		$n     = self::numbers( self::page() );

		$this->assertSame( 0, $n['oneh'] );
		$this->assertSame( [ $n['one'], $n['two'] ], $parts['row']['holds'] );
		$this->assertSame( [ $n['oneh'], $n['oneb'] ], $parts['one']['holds'] );
		$this->assertSame( 0, $parts['one']['fixed'] );
		$this->assertSame( 2, $parts['raw']['fixed'] );
		$this->assertSame( 2, $parts['coded']['fixed'], 'A box is no freer than what it holds.' );
	}

	/**
	 * @dataProvider held_settings
	 */
	public function test_what_carries_code_or_conditions_cannot_be_handled( array $element, int $expected ): void {
		$this->assertSame( $expected, ElementorStructure::map( [ $element ] )[ $element['id'] ]['fixed'] );
	}

	public static function held_settings(): array {
		return [
			'custom CSS'       => [ self::widget( 'a', 'heading', [ 'custom_css' => 'selector{}' ] ), 2 ],
			'own attributes'   => [ self::box( 'a', [], 'container', [ '_attributes' => 'data-x|1' ] ), 2 ],
			'conditions'       => [ self::box( 'a', [], 'container', [ 'e_display_conditions' => [ 'x' ] ] ), 2 ],
			'filled elsewhere' => [ self::widget( 'a', 'heading', [ '__dynamic__' => [ 'title' => 'x' ] ] ), 2 ],
			'global widget'    => [ self::widget( 'a', 'global', [] ) + [ 'templateID' => 4 ], 2 ],
			'add-on widget'    => [ self::widget( 'a', 'fancy-thing', [] ), 2 ],
			'unknown box'      => [ self::box( 'a', [], 'e-form' ), 2 ],
			'shortcode'        => [ self::widget( 'a', 'text-editor', [ 'editor' => '[gallery]' ] ), 1 ],
			'spacer'           => [ self::widget( 'a', 'spacer', [] ), 0 ],
		];
	}

	public function test_one_more_card_has_its_own_ids_and_words_and_follows_the_one_it_copies(): void {
		$n      = self::numbers( self::page() );
		$result = self::checked(
			[
				'add' => [
					[
						'part'    => $n['two'],
						'changes' => [
							[
								'part'  => $n['twoh'],
								'field' => 'title',
								'value' => 'Funerals',
							],
						],
					],
				],
			]
		);

		$line = $result['lines'][0];
		$this->assertSame( 'Block added', $line['label'] );
		$this->assertStringContainsString( 'Funerals', $line['after'] );

		$new = ElementorChange::elements( $this->page, [ 'lines' => $result['lines'] ] );
		$this->assertCount( 3, $new[0]['elements'] );
		$copy = $new[0]['elements'][2];
		$this->assertSame( 'Weddings', $new[0]['elements'][1]['elements'][0]['settings']['title'] );
		$this->assertSame( 'Funerals', $copy['elements'][0]['settings']['title'] );
		$this->assertNotSame( 'two', $copy['id'] );
		$this->assertNotSame( 'twoh', $copy['elements'][0]['id'] );
		$this->assertArrayNotHasKey( '_element_id', $copy['elements'][0]['settings'] );
		// What is published equals what was shown, IDs and all.
		$this->assertSame( $new, ElementorChange::elements( $this->page, [ 'lines' => $result['lines'] ] ) );
		$this->assertSame( '+' . $copy['id'], ElementorChange::preview( [ 'lines' => $result['lines'] ] + [ 'answer' => '' ] )['lines'][0]['part'] );
	}

	public function test_parts_are_moved_and_removed_and_the_links_taken_off_are_listed(): void {
		$n      = self::numbers( self::page() );
		$result = self::checked(
			[
				'move'   => [
					[
						'part'   => $n['two'],
						'before' => $n['one'],
					],
				],
				'remove' => [ [ 'part' => $n['oneb'] ] ],
			]
		);
		$new    = ElementorChange::elements( $this->page, [ 'lines' => $result['lines'] ] );

		$this->assertSame( [ 'two', 'one' ], array_column( $new[0]['elements'], 'id' ) );
		$this->assertSame( [ 'oneh' ], array_column( $new[0]['elements'][1]['elements'], 'id' ) );
		$this->assertSame( [ '/one/' ], ElementorChange::preview( $result )['removed'] );
	}

	public function test_list_lines_are_added_and_removed_without_shifting_one_another(): void {
		$n      = self::numbers( self::page() );
		$added  = static fn( string $words ): array => [
			'part'    => $n['list'],
			'line'    => 1,
			'changes' => [
				[
					'part'  => $n['list'],
					'field' => 'icon_list.1.text',
					'value' => $words,
				],
			],
		];
		$result = self::checked(
			[
				'remove'  => [
					[
						'part' => $n['list'],
						'line' => 0,
					],
				],
				'add'     => [ $added( 'Saturday' ), $added( 'Holidays' ) ],
				'changes' => [
					[
						'part'  => $n['list'],
						'field' => 'icon_list.2.text',
						'value' => 'Closed Sunday',
					],
				],
			]
		);
		$lines  = ElementorChange::elements( $this->page, [ 'lines' => $result['lines'] ] )[1]['elements'][0]['settings']['icon_list'];

		$this->assertSame( [ 'Friday', 'Saturday', 'Holidays', 'Closed Sunday' ], array_column( $lines, 'text' ) );
		$this->assertCount( 4, array_unique( array_column( $lines, '_id' ) ) );
		$this->assertSame( [ 'list:3', 'list', 'list:1', 'list:2' ], array_column( ElementorChange::preview( $result )['lines'], 'part' ) );
		// With the removal unticked, everything below stays one line further down.
		$result['lines'] = array_map( static fn( array $line ): array => [ 'off' => 'remove' === ( $line['op'] ?? '' ) ] + $line, $result['lines'] );
		$shown           = array_column( ElementorChange::preview( $result )['lines'], 'part', 'after' );
		$this->assertSame( 'list:4', $shown['Closed Sunday'] );
		$this->assertSame( 'list:2', $shown['Saturday'] );
	}

	/**
	 * @dataProvider refused_steps
	 */
	public function test_a_step_that_would_break_the_page_or_copy_code_is_refused( string $kind, string $part, array $more ): void {
		$n = self::numbers( self::page() );
		foreach ( [ 'before', 'after' ] as $where ) {
			if ( isset( $more[ $where ] ) ) {
				$more[ $where ] = $n[ $more[ $where ] ];
			}
		}
		foreach ( $more['changes'] ?? [] as $index => $change ) {
			$more['changes'][ $index ]['part'] = $n[ $change['part'] ];
		}

		$this->assertWPError( self::checked( [ $kind => [ [ 'part' => $n[ $part ] ] + $more ] ] ) );
	}

	public static function refused_steps(): array {
		return [
			'removing code'                => [ 'remove', 'raw', [] ],
			'moving a box that holds code' => [ 'move', 'coded', [ 'before' => 'row' ] ],
			'copying code'                 => [ 'add', 'coded', [] ],
			'moving a part to the top'     => [ 'move', 'oneh', [ 'before' => 'row' ] ],
			'moving a box into itself'     => [ 'move', 'row', [ 'after' => 'one' ] ],
			'no such list line'            => [ 'remove', 'list', [ 'line' => 7 ] ],
			'words outside the copy'       => [
				'add',
				'two',
				[
					'changes' => [
						[
							'part'  => 'oneh',
							'field' => 'title',
							'value' => 'Other',
						],
					],
				],
			],
		];
	}

	public function test_a_column_gained_or_lost_shares_the_width_evenly(): void {
		$column = static fn( string $id ): array => self::box( $id, [], 'column', [ '_column_size' => 50 ] );
		$page   = [ self::box( 's', [ $column( 'a' ), $column( 'b' ) ], 'section' ) ];

		$three = ElementorStructure::apply(
			$page,
			[
				[
					'op'   => 'add',
					'id'   => 'b',
					'node' => $column( 'c' ),
				],
			]
		);

		$this->assertSame( [ 33, 33, 33 ], array_column( array_column( $three[0]['elements'], 'settings' ), '_column_size' ) );
		$this->assertSame(
			$page,
			ElementorStructure::apply( $page, [] ),
			'A page with nothing moved keeps the widths it has.'
		);
	}

	public function test_a_copy_of_the_main_heading_is_named_a_heading(): void {
		$n = self::numbers( self::page() );

		$this->assertSame( 'Heading added', self::checked( [ 'add' => [ [ 'part' => $n['oneh'] ] ] ] )['lines'][0]['label'] );
		$this->assertSame( 'Main heading removed', self::checked( [ 'remove' => [ [ 'part' => $n['oneh'] ] ] ] )['lines'][0]['label'] );
	}

	public function test_described_sets_no_copy_and_fixed_flags_and_box_type(): void {
		$ref = new \ReflectionMethod( ElementorChange::class, 'described' );
		$ref->setAccessible( true );
		$make = static fn( int $fixed, ?array $holds = null ): array => [
			'number' => 1,
			'fixed'  => $fixed,
			'widget' => 'heading',
			'fields' => [],
			'left'   => [],
		] + ( null !== $holds ? [ 'holds' => $holds ] : [] );

		// fixed == 0: no limit flags.
		$plain = $ref->invoke( null, $make( 0 ) );
		$this->assertArrayNotHasKey( 'no_copy', $plain );
		$this->assertArrayNotHasKey( 'fixed', $plain );

		// fixed == 1: no_copy, not fixed.
		$soft = $ref->invoke( null, $make( 1 ) );
		$this->assertSame( true, $soft['no_copy'] );
		$this->assertArrayNotHasKey( 'fixed', $soft );

		// fixed == 2: fixed, not no_copy.
		$hard = $ref->invoke( null, $make( 2 ) );
		$this->assertSame( true, $hard['fixed'] );
		$this->assertArrayNotHasKey( 'no_copy', $hard );

		// Box with fixed == 1: type box, holds forwarded, no_copy set.
		$box = $ref->invoke( null, $make( 1, [ 10, 11 ] ) );
		$this->assertSame( 'box', $box['type'] );
		$this->assertSame( [ 10, 11 ], $box['holds'] );
		$this->assertSame( true, $box['no_copy'] );
	}

	public function test_no_copy_widget_can_be_moved_and_removed_but_not_copied(): void {
		$page = [
			self::box(
				'row',
				[
					self::widget( 'short', 'text-editor', [ 'editor' => '[gallery]' ] ),
					self::widget( 'free', 'heading', [ 'title' => 'Bouquets' ] ),
					self::widget( 'btn', 'button', [ 'text' => 'Go' ] ),
				]
			),
		];
		$this->store( $page );
		$n = self::numbers( $page );

		// fixed == 1 → move succeeds.
		$this->assertIsArray( self::checked( [ 'move' => [ [ 'part' => $n['short'], 'after' => $n['btn'] ] ] ], $page ) );

		// fixed == 1 → remove succeeds.
		$this->assertIsArray( self::checked( [ 'remove' => [ [ 'part' => $n['short'] ] ] ], $page ) );

		// fixed == 1 → copy is refused.
		$this->assertWPError( self::checked( [ 'add' => [ [ 'part' => $n['short'] ] ] ], $page ) );
	}

	public function test_atomic_elements_can_be_moved_and_removed(): void {
		$page = [
			self::box(
				'flex',
				[
					self::widget( 'eh1', 'e-heading', [ 'title' => 'First' ] ),
					self::widget( 'eb', 'e-button', [ 'text' => 'Go' ] ),
					self::widget( 'eh2', 'e-heading', [ 'title' => 'Second' ] ),
				],
				'e-flexbox'
			),
		];
		$this->store( $page );
		$n = self::numbers( $page );

		// Move e-button after e-heading-2 → order becomes [eh1, eh2, eb].
		$moved = self::checked( [ 'move' => [ [ 'part' => $n['eb'], 'after' => $n['eh2'] ] ] ], $page );
		$this->assertIsArray( $moved );
		$new = ElementorChange::elements( $this->page, [ 'lines' => $moved['lines'] ] );
		$this->assertSame( [ 'eh1', 'eh2', 'eb' ], array_column( $new[0]['elements'], 'id' ) );

		// Remove e-button → remaining elements are [eh1, eh2].
		$removed = self::checked( [ 'remove' => [ [ 'part' => $n['eb'] ] ] ], $page );
		$this->assertIsArray( $removed );
		$new = ElementorChange::elements( $this->page, [ 'lines' => $removed['lines'] ] );
		$this->assertSame( [ 'eh1', 'eh2' ], array_column( $new[0]['elements'], 'id' ) );
	}

	public function test_newer_elements_keep_the_type_beside_each_value(): void {
		$text  = static fn( string $type, mixed $value ): array => [
			'$$type' => $type,
			'value'  => $value,
		];
		$page  = [
			self::box(
				'box',
				[
					self::widget( 'eh', 'e-heading', [ 'title' => $text( 'escaped-html', 'Old <strong>news</strong>' ) ] ),
					self::widget(
						'eb',
						'e-button',
						[
							'text' => $text( 'string', 'Go' ),
							'link' => $text(
								'link',
								[
									'destination'   => $text( 'url', '/old/' ),
									'isTargetBlank' => $text( 'boolean', true ),
								]
							),
						]
					),
					self::widget( 'ep', 'e-paragraph', [ 'paragraph' => $text( 'dynamic', [ 'name' => 'post-title' ] ) ] ),
				],
				'e-flexbox'
			),
		];
		$this->store( $page );
		$parts = array_column( self::parts( $page ), null, 'id' );
		$this->assertSame( 'Old <strong>news</strong>', $parts['eh']['fields']['title']['value'] );
		$this->assertSame( '/old/', $parts['eb']['fields']['link']['value'] );
		$this->assertContains( 'paragraph', $parts['ep']['left'] );
		$this->assertSame( 2, $parts['ep']['fixed'] );

		$this->assertWPError( ElementorFields::clean( $parts['eh']['fields']['title'], '<p>A block</p>', 0 ) );

		$result = self::checked(
			[
				'changes' => [
					[
						'part'  => $parts['eh']['number'],
						'field' => 'title',
						'value' => 'New news',
					],
					[
						'part'  => $parts['eb']['number'],
						'field' => 'link',
						'value' => '/new/',
					],
				],
			],
			$page
		);
		$new    = ElementorChange::elements( $this->page, [ 'lines' => $result['lines'] ] );

		$expected = $page;
		$expected[0]['elements'][0]['settings']['title']['value']                         = 'New news';
		$expected[0]['elements'][1]['settings']['link']['value']['destination']['value'] = '/new/';
		$this->assertSame( $expected, $new );
	}
}
