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
			'shortcode'        => [ self::widget( 'a', 'text-editor', [ 'editor' => '[gallery]' ] ), 2 ],
			'script in text'   => [ self::widget( 'a', 'text-editor', [ 'editor' => '<p>Hi</p><script>x()</script>' ] ), 2 ],
			'script unlisted'  => [ self::widget( 'a', 'counter', [ 'prefix' => '<img src=x onerror=x()>' ] ), 2 ],
			'form in a line'   => [ self::widget( 'a', 'icon-list', [ 'icon_list' => [ [ 'text' => '<form></form>' ] ] ] ), 2 ],
			'script after >'   => [ self::widget( 'a', 'text-editor', [ 'editor' => '<img alt=">" src=x onerror=x()>' ] ), 2 ],
			'script address'   => [ self::widget( 'a', 'counter', [ 'prefix' => '<a href="java&#115;cript:x()">x</a>' ] ), 2 ],
			'script link'      => [ self::widget( 'a', 'button', [ 'link' => [ 'url' => 'javascript:x()' ] ] ), 2 ],
			'base address'     => [ self::widget( 'a', 'counter', [ 'prefix' => '<base href="//example.org/">' ] ), 2 ],
			'tag left open'    => [ self::widget( 'a', 'counter', [ 'prefix' => '<img src=x onerror=x() ' ] ), 2 ],
			'role visibility'  => [ self::box( 'a', [], 'container', [ 'enabled_visibility' => 'yes' ] ), 2 ],
			'own JavaScript'   => [ self::box( 'a', [], 'container', [ 'custom_js' => 'x()' ] ), 2 ],
			'hidden for all'   => [
				self::box(
					'a',
					[],
					'container',
					[
						'hide_desktop' => 'hidden-desktop',
						'hide_tablet'  => 'hidden-tablet',
						'hide_mobile'  => 'hidden-mobile',
					]
				),
				2,
			],
			'hidden by style'  => [
				self::box( 'a', [], 'e-div-block' ) + [ 'styles' => [ 's' => [ 'variants' => [ [ 'props' => [ 'display' => [ 'value' => 'none' ] ] ] ] ] ] ],
				2,
			],
			'noscript trick'   => [ self::widget( 'a', 'counter', [ 'prefix' => '<noscript><p title="</noscript><img src=x onerror=x()>">' ] ), 2 ],
			'template literal' => [ self::widget( 'a', 'button', [ 'link' => [ 'url' => 'javascript: x`1`' ] ] ), 2 ],
			'hidden on phones' => [ self::box( 'a', [], 'container', [ 'hide_mobile' => 'hidden-mobile' ] ), 0 ],
			'a title'          => [ self::widget( 'a', 'heading', [ 'title' => 'JavaScript: the basics' ] ), 0 ],
			'formatting only'  => [ self::widget( 'a', 'text-editor', [ 'editor' => '<p><span style="color:red">Red</span></p>' ] ), 1 ],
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

	public function test_the_model_is_told_which_parts_it_cannot_copy_or_move(): void {
		$page = [
			self::box(
				'row',
				[
					self::widget( 'red', 'text-editor', [ 'editor' => '<p><span style="color:red">Red</span></p>' ] ),
					self::widget( 'raw', 'html', [ 'html' => '<i>x</i>' ] ),
					self::widget( 'free', 'heading', [ 'title' => 'Bouquets' ] ),
				]
			),
		];

		$told = array_map( [ ElementorChange::class, 'described' ], ElementorStructure::with_boxes( ElementorFields::parts( $page ), ElementorStructure::map( $page ) ) );

		$this->assertSame(
			[
				[ 'no_copy' => true ],
				[ 'fixed' => true ],
				[],
				// The box holds something that stays where it is, so it stays too.
				[ 'fixed' => true ],
			],
			array_map( static fn( array $part ): array => array_intersect_key( $part, array_flip( [ 'no_copy', 'fixed' ] ) ), $told )
		);
	}

	public function test_nothing_inside_a_newer_form_or_tabs_is_handled_on_its_own(): void {
		$page = [
			self::box( 'row', [ self::card( 'one', 'Bouquets' ) ] ),
			self::box( 'form', [ self::box( 'done', [ self::widget( 'thanks', 'heading', [ 'title' => 'Thank you' ] ) ], 'e-form-success-message' ) ], 'e-form' ),
		];
		$this->store( $page );
		$n = self::numbers( $page );

		$this->assertWPError( self::checked( [ 'remove' => [ [ 'part' => $n['thanks'] ] ] ], $page ) );
		$this->assertWPError( self::checked( [ 'add' => [ [ 'part' => $n['thanks'] ] ] ], $page ) );
		$this->assertWPError( self::checked( [ 'move' => [ [ 'part' => $n['thanks'], 'after' => $n['oneh'] ] ] ], $page ) );
		// A copy cannot be given words that belong inside the form either.
		$this->assertWPError(
			self::checked(
				[
					'add' => [
						[
							'part'    => $n['one'],
							'changes' => [
								[
									'part'  => $n['thanks'],
									'field' => 'title',
									'value' => 'Other',
								],
							],
						],
					],
				],
				$page
			)
		);
	}

	public function test_no_copy_widget_can_be_moved_and_removed_but_not_copied(): void {
		$page = [
			self::box(
				'row',
				[
					self::widget( 'short', 'text-editor', [ 'editor' => '<p><span style="color:red">Red</span></p>' ] ),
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

	public function test_nothing_inside_a_widget_is_handled_on_its_own(): void {
		$page = [
			self::box(
				'top',
				[
					self::widget( 'acc', 'nested-accordion', [] ),
					self::widget( 'free', 'heading', [ 'title' => 'Bouquets' ] ),
				]
			),
		];

		$page[0]['elements'][0]['elements'] = [ self::box( 'panel', [ self::widget( 'inner', 'heading', [ 'title' => 'Inside' ] ) ] ) ];

		$this->assertSame( [ 'top', 'acc', 'free' ], array_keys( ElementorStructure::map( $page ) ) );
		$this->assertArrayNotHasKey( 'panel', array_column( self::parts( $page ), null, 'id' ) );
		// Nothing can be put into a panel either, since a panel has no number.
		$this->assertArrayNotHasKey( 'inner', self::numbers( $page ) );
	}

	public function test_nothing_is_taken_out_of_or_put_into_a_box_shown_to_some_people_only(): void {
		$page = [
			self::box(
				'top',
				[
					self::box(
						'members',
						[
							self::widget( 'a', 'heading', [ 'title' => 'Members' ] ),
							self::widget( 'b', 'heading', [ 'title' => 'Offers' ] ),
						],
						'container',
						[ 'e_display_conditions' => [ 'logged_in' ] ]
					),
					self::widget( 'free', 'heading', [ 'title' => 'Welcome' ] ),
				]
			),
		];
		$this->store( $page );
		$n    = self::numbers( $page );
		$move = static fn( string $what, string $after ) => self::checked(
			[
				'move' => [
					[
						'part'  => $n[ $what ],
						'after' => $n[ $after ],
					],
				],
			],
			$page
		);

		$this->assertWPError( $move( 'a', 'free' ), 'Out of the box would show it to everyone.' );
		$this->assertWPError( $move( 'free', 'a' ), 'Into the box would hide it.' );
		$this->assertIsArray( $move( 'a', 'b' ), 'Within the box nobody new sees it.' );
	}

	public function test_steps_that_would_lose_something_together_are_refused(): void {
		$page = [
			self::box(
				'top',
				[
					self::box( 'x', [ self::widget( 'x1', 'heading', [ 'title' => 'One' ] ) ] ),
					self::box( 'y', [ self::widget( 'y1', 'heading', [ 'title' => 'Two' ] ) ] ),
					self::widget(
						'l',
						'icon-list',
						[
							'icon_list' => [
								[
									'_id'  => 'l1',
									'text' => 'Monday',
								],
							],
						]
					),
				]
			),
		];
		$this->store( $page );
		$n     = self::numbers( $page );
		$cross = [
			[
				'part'   => $n['x'],
				'before' => $n['y1'],
			],
			[
				'part'   => $n['y'],
				'before' => $n['x1'],
			],
		];

		$this->assertWPError( self::checked( [ 'move' => $cross ], $page ), 'Each into the other.' );
		$into = [
			'part'  => $n['x1'],
			'after' => $n['y1'],
		];
		$this->assertWPError(
			self::checked(
				[
					'move'   => [ $into ],
					'remove' => [ [ 'part' => $n['y'] ] ],
				],
				$page
			),
			'Moved into what goes.'
		);
		$this->assertWPError(
			self::checked(
				[
					'add'    => [ [ 'part' => $n['x1'] ] ],
					'remove' => [ [ 'part' => $n['x'] ] ],
				],
				$page
			),
			'Copied into what goes.'
		);
		$this->assertWPError(
			self::checked(
				[
					'add'    => [
						[
							'part' => $n['l'],
							'line' => 0,
						],
					],
					'remove' => [ [ 'part' => $n['l'] ] ],
				],
				$page
			),
			'A line added to what goes.'
		);
		$this->assertIsArray(
			self::checked(
				[
					'move'   => [ $into ],
					'remove' => [ [ 'part' => $n['x'] ] ],
				],
				$page
			),
			'Taken out first, the rest may go.'
		);

		// Unticking can leave only half of an allowed list, which still loses nothing.
		$steps = [
			[
				'op'     => 'move',
				'id'     => 'x',
				'to'     => 'y1',
				'before' => true,
			],
			[
				'op'     => 'move',
				'id'     => 'y',
				'to'     => 'x1',
				'before' => true,
			],
		];
		$this->assertContains( 'x1', array_keys( ElementorStructure::map( ElementorStructure::apply( $page, $steps ) ) ) );
		$this->assertContains( 'y1', array_keys( ElementorStructure::map( ElementorStructure::apply( $page, $steps ) ) ) );
	}

	public function test_a_page_with_a_repeated_id_keeps_everything_where_it_is(): void {
		$page = [
			self::box(
				'top',
				[
					self::widget( 'same', 'heading', [ 'title' => 'One' ] ),
					self::widget( 'same', 'html', [ 'html' => '<i>x</i>' ] ),
				]
			),
		];
		$this->store( $page );

		$this->assertWPError( self::checked( [ 'remove' => [ [ 'part' => 0 ] ] ], $page ) );
	}

	public function test_a_newer_picture_and_rich_words_are_written_in_their_own_shape(): void {
		$typed = static fn( string $type, mixed $value ): array => [
			'$$type' => $type,
			'value'  => $value,
		];
		$photo = self::factory()->post->create(
			[
				'post_type'      => 'attachment',
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
			]
		);
		update_post_meta( $photo, '_wp_attached_file', '2026/12/door.jpg' );
		$page = [
			self::box(
				'box',
				[
					self::widget(
						'ei',
						'e-image',
						[
							'image' => $typed(
								'image',
								[
									'src'  => $typed(
										'image-src',
										[
											'id'  => null,
											'url' => $typed( 'url', 'https://example.org/old.jpg' ),
										]
									),
									'size' => $typed( 'string', 'large' ),
								]
							),
						]
					),
					self::widget(
						'ep',
						'e-paragraph',
						[
							'paragraph' => $typed(
								'html-v3',
								[
									'content'  => $typed( 'string', 'Old words' ),
									'children' => [],
								]
							),
						]
					),
				],
				'e-flexbox'
			),
		];
		$this->store( $page );
		$n = self::numbers( $page );

		$result = self::checked(
			[
				'changes' => [
					[
						'part'     => $n['ei'],
						'field'    => 'image',
						'image_id' => $photo,
					],
					[
						'part'  => $n['ep'],
						'field' => 'paragraph',
						'value' => 'New words',
					],
				],
			],
			$page
		);
		$new    = ElementorChange::elements( $this->page, [ 'lines' => $result['lines'] ] );

		$image = $new[0]['elements'][0]['settings']['image'];
		$this->assertSame( 'image', $image['$$type'] );
		$this->assertSame( $typed( 'image-attachment-id', $photo ), $image['value']['src']['value']['id'] );
		$this->assertNull( $image['value']['src']['value']['url'] );
		$this->assertSame( $typed( 'string', 'large' ), $image['value']['size'] );
		$this->assertSame( $typed( 'string', 'New words' ), $new[0]['elements'][1]['settings']['paragraph']['value']['content'] );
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
