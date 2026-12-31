<?php
/**
 * Giving a made page another design while keeping what was typed into it.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageMake;

use Plume\PageKit\SectionKit;
use Plume\PageMake\PageLooks;
use Plume\PageMake\PageMaker;
use Plume\PageMake\PageRedesign;
use Plume\PageMake\PageSource;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * The route the editor asks, on pages drawn by the section kit and then edited as a person would.
 */
class PageRedesignTest extends IntegrationTestCase {

	/**
	 * Posts to delete afterwards.
	 *
	 * @var int[]
	 */
	private array $made = [];

	/**
	 * Two pictures of the media library.
	 *
	 * @var int[]
	 */
	private array $pictures = [];

	public function setUp(): void {
		parent::setUp();
		add_theme_support( 'align-wide' );
		wp_set_current_user( self::$editor_user_id );
		$this->made     = [];
		$this->pictures = [ $this->picture( 'bread' ), $this->picture( 'rye' ) ];
	}

	public function tearDown(): void {
		remove_all_filters( 'plume_page_looks_enabled' );
		remove_theme_support( 'align-wide' );
		foreach ( $this->made as $id ) {
			wp_delete_post( $id, true );
		}
		parent::tearDown();
	}

	public function test_typed_words_and_links_move_into_the_new_design_and_back(): void {
		[ $id, $content ] = $this->page();
		$edited           = str_replace(
			[ 'Fresh bread', 'Order now', 'https://example.org/order', 'Slow and sour.', 'We open early.' ],
			[ 'Warm bread & buns', 'Order today', 'https://example.org/today', 'Two days, <strong>slowly</strong>.', 'We open at six every weekday morning.' ],
			$content
		);
		$sections         = $this->sections( $edited );

		$mosaic = $this->redesign( $id, 'mosaic', $sections )->get_data();

		$this->assertSame( [], $mosaic['left'] );
		$this->assertSame( 'Mosaic', $mosaic['name'] );
		$drawn = $this->after( $sections, $mosaic );
		$all   = implode( "\n", $drawn );
		foreach ( [ 'Warm bread & buns', 'Order today', 'https://example.org/today', 'Two days, <strong>slowly</strong>.', 'We open at six every weekday morning.' ] as $typed ) {
			$this->assertStringContainsString( $typed, $all );
		}
		$this->assertNotSame( $sections, $drawn );
		$this->assertSame( $content, get_post( $id )->post_content, 'Nothing is saved.' );

		$back = $this->redesign( $id, 'clear', $drawn )->get_data();

		$this->assertSame( $sections, $this->after( $drawn, $back ) );
	}

	/**
	 * The other designs draw their own tones, and some put words on pictures. A page goes back to
	 * Clear with the tones, sides and pictures it had there, also a picture picked since.
	 */
	public function test_tones_and_pictures_come_back_with_the_design_that_shows_them(): void {
		$picture = static fn( int $id ): array => [
			'picture' => [
				'id'  => $id,
				'alt' => 'Bread & "butter"',
			],
		];
		$cards   = fn( string $title, string $tone ): array => [
			'type'  => 'cards',
			'tone'  => $tone,
			'title' => $title,
			'items' => array_map(
				fn( int $n ): array => [
					'title' => "{$title} {$n}",
					'text'  => 'Dark.',
				] + $picture( $this->pictures[ $n ] ),
				[ 0, 1 ]
			),
		];
		$media   = [
			'type'   => 'media',
			'tone'   => 'soft',
			'layout' => 'picture_left',
			'title'  => 'The oven',
			'text'   => 'Built in 1931.',
		] + $picture( $this->pictures[0] );

		[ $id, $content ] = $this->page( [ $cards( 'Loaves', 'soft' ), $media, $cards( 'Rolls', 'plain' ) ] );
		$third            = $this->picture( 'rolls' );
		$sections         = $this->sections( $content );
		$sections[6]      = str_replace(
			[ "\"id\":{$this->pictures[1]},", "wp-image-{$this->pictures[1]}", wp_get_attachment_url( $this->pictures[1] ) ],
			[ "\"id\":{$third},", "wp-image-{$third}", wp_get_attachment_url( $third ) ],
			$sections[6]
		);

		foreach ( array_diff( SectionKit::LOOKS, [ 'clear' ] ) as $design ) {
			$answer = $this->redesign( $id, $design, $sections )->get_data();
			$this->assertSame( [], $answer['left'], $design );
			$drawn = $this->after( $sections, $answer );
			foreach ( parse_blocks( implode( '', $drawn ) ) as $block ) {
				$this->assertStringContainsString( "plume-{$design}", $block['innerHTML'] );
			}
			$this->assertStringContainsString( wp_get_attachment_url( $third ), $drawn[6] );
			if ( in_array( $design, [ 'mosaic', 'showcase' ], true ) ) {
				$this->assertStringContainsString( '"url":"' . wp_get_attachment_url( $third ) . '"', $drawn[6], 'The editor reads it from the settings.' );
			}

			// Saving in the editor puts class names in an order of its own.
			$saved = str_replace( 'has-link-color has-background', 'has-background has-link-color', $drawn );
			$back  = $this->redesign( $id, 'clear', $saved )->get_data();

			$this->assertSame( [], $back['left'], $design );
			$this->assertSame( $sections, $this->after( $saved, $back ), $design );
		}
	}

	/**
	 * @dataProvider quote_lines
	 * @param string $line The line under the first quote, as it stands on the page.
	 */
	public function test_the_line_under_a_quote_changes_design_whatever_commas_it_holds( string $line ): void {
		[ $id, $content ] = $this->page(
			[
				[
					'type'  => 'quotes',
					'tone'  => 'soft',
					'title' => 'What neighbours say',
					'items' => [
						[
							'title'  => 'Ann Holt',
							'detail' => 'Back garden, Littleport',
							'text'   => 'They listened first.',
						],
						[
							'title' => 'Sam',
							'text'  => 'Lovely bread.',
						],
					],
				],
			]
		);
		$sections         = $this->sections( str_replace( 'Ann Holt, Back garden, Littleport', $line, $content ) );

		$mosaic = $this->redesign( $id, 'mosaic', $sections )->get_data();

		$this->assertSame( [], $mosaic['left'] );
		$drawn = $this->after( $sections, $mosaic );
		$this->assertStringContainsString( $line . '<', end( $drawn ) );
		$this->assertNotSame( end( $sections ), end( $drawn ) );
		$this->assertSame( $sections, $this->after( $drawn, $this->redesign( $id, 'clear', $drawn )->get_data() ) );
	}

	public function test_words_typed_behind_a_quotes_name_move_into_the_new_design(): void {
		[ $id, $content ] = $this->page(
			[
				[
					'type'  => 'quotes',
					'tone'  => 'soft',
					'items' => [
						[
							'title' => 'Ann Holt',
							'text'  => 'They listened first.',
						],
					],
				],
			]
		);
		// The editor puts them after the coloured text.
		$sections = $this->sections( str_replace( 'Ann Holt</mark>', 'Ann Holt</mark>, Ely', $content, $edits ) );
		$this->assertSame( 1, $edits );

		$mosaic = $this->redesign( $id, 'mosaic', $sections )->get_data();

		$this->assertSame( [], $mosaic['left'] );
		$drawn = $this->after( $sections, $mosaic );
		$this->assertStringContainsString( 'Ann Holt, Ely</mark></cite>', end( $drawn ) );
	}

	/**
	 * @return array<string, string[]>
	 */
	public static function quote_lines(): array {
		return [
			'as written'     => [ 'Ann Holt, Back garden, Littleport' ],
			'one more comma' => [ 'Ann Holt, Back garden, Littleport, Ely' ],
			'only a name'    => [ 'Ann Holt' ],
		];
	}

	public function test_moved_sections_and_the_persons_own_blocks_stay_where_they_are(): void {
		[ $id, $content ] = $this->page();
		$sections         = $this->sections( $content );
		$own              = "<!-- wp:paragraph -->\n<p>My own note.</p>\n<!-- /wp:paragraph -->";
		$sections         = [ $sections[0], $own, $sections[2], $sections[1], $sections[3] ];

		$answer = $this->redesign( $id, 'mosaic', $sections )->get_data();

		$this->assertSame( [], $answer['left'] );
		$this->assertSame( [ 0, 1, 2, 3, 4 ], array_column( $answer['sections'], 'from' ) );
		$this->assertNull( $answer['sections'][1]['markup'], 'What Plume did not make stays.' );
		$this->assertStringContainsString( 'What we bake', (string) $answer['sections'][2]['markup'] );
		$this->assertStringContainsString( 'Our story', (string) $answer['sections'][3]['markup'] );
	}

	public function test_a_section_keeps_the_name_it_has_in_the_editor(): void {
		[ $id, $content ] = $this->page();
		// Renamed by the person, or named in another language.
		$sections = $this->sections( str_replace( '"name":"Text"', '"name":"Unsere Geschichte"', $content ) );

		$answer = $this->redesign( $id, 'mosaic', $sections )->get_data();

		$this->assertSame( [], $answer['left'] );
		$this->assertStringContainsString( '"name":"Unsere Geschichte"', (string) $answer['sections'][1]['markup'] );
	}

	public function test_a_contact_form_changes_design_and_back_with_its_form(): void {
		if ( ! defined( 'WPCF7_VERSION' ) ) {
			define( 'WPCF7_VERSION', 'test' );
		}
		$form             = self::factory()->post->create( [ 'post_type' => 'wpcf7_contact_form' ] );
		$this->made[]     = $form;
		[ $id, $content ] = $this->page(
			[
				[
					'type'  => 'form',
					// A form is drawn plain whatever tone was asked for, and the asked one is what is kept.
					'tone'  => 'soft',
					'title' => 'Write to us',
					'text'  => 'We answer the same day.',
					'form'  => $form,
				],
			]
		);
		$sections         = $this->sections( $content );
		$this->assertStringContainsString( '[contact-form-7 id="' . $form . '"', $sections[4] );

		$mosaic = $this->redesign( $id, 'mosaic', $sections )->get_data();

		$this->assertSame( [], $mosaic['left'] );
		$drawn = $this->after( $sections, $mosaic );
		$this->assertStringContainsString( '[contact-form-7 id="' . $form . '"', $drawn[4] );
		$this->assertSame( $sections, $this->after( $drawn, $this->redesign( $id, 'clear', $drawn )->get_data() ) );
	}

	public function test_a_section_with_a_card_added_is_left(): void {
		[ $id, $content ] = $this->page();
		$sections         = $this->sections( $content );
		$cards            = parse_blocks( $sections[2] )[0];
		foreach ( $cards['innerBlocks'] as &$inner ) {
			if ( 'core/columns' === $inner['blockName'] ) {
				$inner['innerBlocks'][] = $inner['innerBlocks'][0];
				array_splice( $inner['innerContent'], -1, 0, [ null ] );
			}
		}
		unset( $inner );
		$sections[2] = serialize_block( $cards );

		$answer = $this->redesign( $id, 'mosaic', $sections )->get_data();

		$this->assertSame( [ 2 ], $answer['left'] );
		$this->assertNull( $answer['sections'][2]['markup'] );
	}

	public function test_a_page_still_changes_after_the_themes_colours_do(): void {
		[ $id, $content ] = $this->page();
		$theme            = static fn( $data ) => $data->update_with(
			[
				'version'  => 3,
				'settings' => [
					'color' => [
						'palette' => [
							[
								'slug'  => 'base',
								'name'  => 'Base',
								'color' => '#101010',
							],
							[
								'slug'  => 'contrast',
								'name'  => 'Contrast',
								'color' => '#f5f5f5',
							],
							[
								'slug'  => 'accent-1',
								'name'  => 'Accent',
								'color' => '#ffcc00',
							],
						],
					],
				],
			]
		);
		add_filter( 'wp_theme_json_data_theme', $theme );
		wp_clean_theme_json_cache();

		$answer = $this->redesign( $id, 'mosaic', $this->sections( $content ) )->get_data();
		remove_filter( 'wp_theme_json_data_theme', $theme );
		wp_clean_theme_json_cache();

		$this->assertSame( [], $answer['left'] );
	}

	public function test_a_change_of_design_that_was_not_saved_leaves_the_page_named_as_it_was(): void {
		[ $id, $content ] = $this->page();

		$this->redesign( $id, 'mosaic', $this->sections( $content ) );

		$this->assertCount( 2, PageSource::of( $id )['designs'] );
		$this->assertSame( 'clear', PageRedesign::editor_data( $id )['design'] );
	}

	public function test_sections_that_look_alike_in_two_designs_do_not_decide_which_one_a_page_is_in(): void {
		[ $id, $content ] = $this->page();
		$sections         = $this->sections( $content );
		$saved            = PageSource::designs( PageSource::of( $id ) )[0]['design'];
		// A change not saved: the same look with other corners, which plain words do not show.
		PageSource::add( $id, [ 'corners' => 'square' === $saved['corners'] ? 'round' : 'square' ] + $saved );
		$page = implode( "\n\n", [ $sections[1], $sections[1], $sections[2] ] );

		$this->assertSame( $saved, PageRedesign::design_of( $page, PageSource::of( $id ) ) );
	}

	public function test_the_editor_offers_a_design_only_to_someone_who_may_change_the_page(): void {
		[ $id ] = $this->page();
		$this->assertSame( 'clear', PageRedesign::editor_data( $id )['design'] );

		delete_post_meta( $id, PageSource::META_KEY );
		update_post_meta( $id, PageMaker::META, [ 'built' => 'x' ] );
		$this->assertSame(
			[
				'postId' => $id,
				'kept'   => false,
			],
			PageRedesign::editor_data( $id )
		);

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$this->assertNull( PageRedesign::editor_data( $id ) );
	}

	public function test_a_page_plume_did_not_make_has_no_design_in_the_editor(): void {
		$id           = self::factory()->post->create( [ 'post_type' => 'page' ] );
		$this->made[] = $id;

		$this->assertNull( PageRedesign::editor_data( $id ) );
	}

	public function test_a_person_whose_saves_are_filtered_can_change_the_design_and_save_it(): void {
		[ $id, $content ] = $this->page();
		$editor           = new \WP_User( self::$editor_user_id );
		$editor->add_cap( 'unfiltered_html', false );
		wp_set_current_user( 0 );
		wp_set_current_user( self::$editor_user_id );
		$sections = $this->sections( $content );

		$answer = $this->redesign( $id, 'mosaic', $sections );

		$this->assertSame( 200, $answer->get_status(), (string) wp_json_encode( $answer->get_data() ) );
		$drawn = implode( "\n\n", $this->after( $sections, $answer->get_data() ) );
		wp_update_post(
			wp_slash(
				[
					'ID'           => $id,
					'post_content' => $drawn,
				]
			)
		);
		$saved = get_post( $id )->post_content;
		$editor->remove_cap( 'unfiltered_html' );
		foreach ( [ 'Fresh bread', 'https://example.org/order', 'clamp(', "wp-image-{$this->pictures[0]}" ] as $kept ) {
			$this->assertStringContainsString( $kept, $saved );
		}
		$this->assertSame( [], $this->redesign( $id, 'clear', $this->sections( $saved ) )->get_data()['left'] );
	}

	public function test_a_replaced_picture_stays_with_its_file(): void {
		[ $id, $content ] = $this->page();
		[ $old, $new ]    = $this->pictures;
		// As the editor writes a picture picked from the media library.
		$edited = str_replace(
			[ "\"id\":{$old},", "wp-image-{$old}", wp_get_attachment_url( $old ), 'alt="A loaf"' ],
			[ "\"id\":{$new},\"linkDestination\":\"none\",", "wp-image-{$new}", wp_get_attachment_url( $new ), 'alt=""' ],
			$content
		);

		$answer = $this->redesign( $id, 'mosaic', $this->sections( $edited ) )->get_data();

		$this->assertSame( [], $answer['left'] );
		$all = implode( "\n", $this->after( $this->sections( $edited ), $answer ) );
		$this->assertStringContainsString( wp_get_attachment_url( $new ), $all );
		$this->assertStringContainsString( "wp-image-{$new}", $all );
		$this->assertStringNotContainsString( wp_get_attachment_url( $old ), $all );
	}

	public function test_a_section_whose_layout_was_changed_is_left_and_named(): void {
		[ $id, $content ] = $this->page();
		$sections         = $this->sections( $content );
		// A colour picked by hand in the cards.
		$sections[2] = preg_replace( '/<!-- wp:heading \{/', '<!-- wp:heading {"textColor":"contrast",', $sections[2], 1 );

		$answer = $this->redesign( $id, 'mosaic', $sections )->get_data();

		$this->assertSame( [ 2 ], $answer['left'] );
		$this->assertNull( $answer['sections'][2]['markup'] );
		$this->assertNotNull( $answer['sections'][3]['markup'] );
	}

	public function test_a_page_already_in_the_design_is_left(): void {
		[ $id, $content ] = $this->page();

		$answer = $this->redesign( $id, 'clear', $this->sections( $content ) )->get_data();

		$this->assertNull( $answer['sections'] );
		$this->assertSame( 'The page is already in this design.', $answer['message'] );
		$this->assertCount( 1, PageSource::designs( PageSource::of( $id ) ) );
	}

	public function test_the_persons_design_for_new_pages_is_left_alone(): void {
		[ $id, $content ] = $this->page();
		PageLooks::remember( 'magazine' );

		$this->redesign( $id, 'mosaic', $this->sections( $content ) );

		$this->assertSame( 'magazine', PageLooks::choose() );
	}

	/**
	 * @dataProvider refusals
	 */
	public function test_nothing_is_worked_out( string $case, int $status ): void {
		[ $id, $content ] = $this->page();
		$design           = 'mosaic';
		if ( 'a subscriber' === $case ) {
			wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		} elseif ( 'switched off' === $case ) {
			add_filter( 'plume_page_looks_enabled', '__return_false' );
		} elseif ( 'nothing kept' === $case ) {
			delete_post_meta( $id, PageSource::META_KEY );
		} else {
			$design = 'd0000000000';
		}

		$this->assertSame( $status, $this->redesign( $id, $design, $this->sections( $content ) )->get_status() );
	}

	public function refusals(): array {
		return [
			'a subscriber'   => [ 'a subscriber', 403 ],
			'switched off'   => [ 'switched off', 403 ],
			'nothing kept'   => [ 'nothing kept', 409 ],
			'unknown design' => [ 'unknown design', 404 ],
		];
	}

	/**
	 * A draft as Plume makes it, in Clear, with what it was drawn from kept.
	 *
	 * @return array{0: int, 1: string}
	 */
	private function page( array $more = [] ): array {
		$sections = [
			[
				'type'    => 'hero',
				'tone'    => 'plain',
				'title'   => 'Fresh bread',
				'text'    => 'Baked daily.',
				'layout'  => 'picture_behind',
				'picture' => [
					'id'  => $this->pictures[0],
					'alt' => 'A loaf',
				],
				'buttons' => [
					[
						'label' => 'Order now',
						'link'  => 'https://example.org/order',
					],
				],
			],
			[
				'type'  => 'text',
				'tone'  => 'plain',
				'title' => 'Our story',
				'text'  => "We open early.\n\nAnd close late.",
			],
			[
				'type'  => 'cards',
				'tone'  => 'soft',
				'title' => 'What we bake',
				'items' => [
					[
						'title' => 'Sourdough',
						'text'  => 'Slow and sour.',
					],
					[
						'title' => 'Rye',
						'text'  => 'Dark.',
					],
				],
			],
			[
				'type'    => 'call_to_action',
				'tone'    => 'plain',
				'title'   => 'Visit us',
				'buttons' => [
					[
						'label' => 'Find us',
						'link'  => 'https://example.org/find',
					],
				],
			],
		];
		$sections = [ ...$sections, ...$more ];
		$content  = SectionKit::for_look( 'clear', PageLooks::settings( 'clear' ) )->page( [ 'sections' => $sections ], false );
		$this->assertIsString( $content );
		$id           = wp_insert_post(
			wp_slash(
				[
					'post_type'    => 'page',
					'post_status'  => 'draft',
					'post_title'   => 'Bakery',
					'post_content' => $content,
				]
			)
		);
		$this->made[] = $id;
		PageSource::keep( $id, $sections, PageLooks::settings( 'clear' ) );

		return [ $id, get_post( $id )->post_content ];
	}

	/**
	 * A picture in the media library.
	 *
	 * @param string $name File name.
	 * @return int
	 */
	private function picture( string $name ): int {
		$id = self::factory()->post->create(
			[
				'post_type'      => 'attachment',
				'post_mime_type' => 'image/jpeg',
				'post_status'    => 'inherit',
			]
		);
		update_post_meta( $id, '_wp_attached_file', "2026/12/{$name}.jpg" );

		return $id;
	}

	/**
	 * Each top-level block, as the editor sends them.
	 *
	 * @param string $content Page content.
	 * @return string[]
	 */
	private function sections( string $content ): array {
		return array_values(
			array_map(
				'serialize_block',
				array_filter( parse_blocks( $content ), static fn( array $block ): bool => null !== $block['blockName'] )
			)
		);
	}

	/**
	 * The page once an answer is applied.
	 *
	 * @param string[]             $sections Sections sent.
	 * @param array<string, mixed> $answer   The route's answer.
	 * @return string[]
	 */
	private function after( array $sections, array $answer ): array {
		return array_map( static fn( array $one ): string => $one['markup'] ?? $sections[ $one['from'] ], $answer['sections'] );
	}

	private function redesign( int $id, string $design, array $sections ): \WP_REST_Response {
		return $this->rest_do(
			'POST',
			"/plume/v1/page-design/{$id}",
			[
				'design'   => $design,
				'sections' => $sections,
			]
		);
	}
}
