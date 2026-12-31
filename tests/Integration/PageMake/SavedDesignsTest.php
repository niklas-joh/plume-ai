<?php
/**
 * The site's own designs: who may keep them, what they draw, and what changing them leaves alone.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageMake;

use Plume\PageKit\SectionKit;
use Plume\PageKit\ThemeColours;
use Plume\PageMake\PageDesigns;
use Plume\PageMake\PageList;
use Plume\PageMake\PageLooks;
use Plume\PageMake\PageMaker;
use Plume\PageMake\PageRedraw;
use Plume\PageMake\PageSource;
use Plume\PageMake\PageTools;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * A design a person saves is a look with adjustments. Pages keep their own copy of what they were
 * drawn with.
 */
class SavedDesignsTest extends IntegrationTestCase {

	public function setUp(): void {
		parent::setUp();
		add_theme_support( 'align-wide' );
		wp_set_current_user( self::$editor_user_id );
		// The table upgrade commits options, so one a test saved would otherwise reach the next.
		delete_option( PageDesigns::OPTION );
	}

	public function tearDown(): void {
		remove_all_filters( 'wp_theme_json_data_theme' );
		wp_clean_theme_json_cache();
		delete_option( PageDesigns::OPTION );
		remove_theme_support( 'align-wide' );
		parent::tearDown();
	}

	/**
	 * Save a design through the route.
	 *
	 * @param array<string, string> $parts What differs from a plain Mosaic.
	 * @return \WP_REST_Response
	 */
	private function save( array $parts = [] ): \WP_REST_Response {
		return $this->rest_do(
			'POST',
			'/plume/v1/page-designs',
			$parts + [
				'name'  => 'Nursery',
				'style' => 'mosaic',
			]
		);
	}

	/**
	 * Keep a page with a button and cards, as the chat tool does.
	 *
	 * @return string List ID.
	 */
	private function planned(): string {
		$result = ( new PageTools() )->plan(
			[
				'title'    => 'Opening hours',
				'analysis' => 'A page.',
				'sections' => [
					[
						'type'         => 'hero',
						'tone'         => 'plain',
						'title'        => 'Come and see us',
						'text'         => 'We are open every weekday.',
						'buttons' => [
							[
								'label' => 'Find us',
								'link'  => 'https://example.org/find',
							],
						],
					],
					[
						'type'  => 'cards',
						'tone'  => 'plain',
						'title' => 'What to expect',
						'items' => [
							[
								'title' => 'Coffee',
								'text'  => 'Made well.',
							],
							[
								'title' => 'Cake',
								'text'  => 'Baked today.',
							],
						],
					],
				],
				'to_check' => [],
			],
			get_current_user_id()
		);

		return $result['id'];
	}

	public function test_a_saved_design_is_offered_first_and_can_be_chosen(): void {
		$answer = $this->save( [ 'corners' => 'square' ] );
		$this->assertSame( 200, $answer->get_status() );
		$id = $answer->get_data()['id'];

		$data = $this->rest_do( 'GET', '/plume/v1/design-choice' )->get_data();
		$this->assertSame( [ $id, ...SectionKit::LOOKS ], array_column( $data['designs'], 'id' ) );
		$this->assertSame( 'square', $data['designs'][0]['corners'] );
		$this->assertTrue( $data['canSave'] );

		$chosen = $this->rest_do( 'POST', '/plume/v1/design-choice', [ 'design' => $id ] );
		$this->assertSame( 'Nursery', $chosen->get_data()['name'] );
		$this->assertSame( $id, PageLooks::choose() );
	}

	public function test_a_page_is_drawn_in_the_saved_design_and_keeps_it_when_the_design_changes(): void {
		$id = $this->save( [ 'corners' => 'square' ] )->get_data()['id'];
		PageLooks::remember( $id );
		$list = $this->planned();
		( new PageMaker() )->make( $list, self::$editor_user_id );
		$post_id = (int) PageList::get( $list )['post_id'];
		$content = get_post( $post_id )->post_content;

		$this->assertStringContainsString( 'border-radius:0px', $content );
		$drawn = PageSource::designs( PageSource::of( $post_id ) )[0]['design'];
		$this->assertSame( 'mosaic', $drawn['style'] );
		$this->assertSame( 'square', $drawn['corners'] );

		$this->rest_do(
			'POST',
			"/plume/v1/page-designs/{$id}",
			[
				'name'    => 'Nursery',
				'style'   => 'mosaic',
				'corners' => 'round',
			]
		);
		$this->assertSame( $content, get_post( $post_id )->post_content );
		$this->assertSame( 'square', PageSource::designs( PageSource::of( $post_id ) )[0]['design']['corners'] );

		$this->rest_do( 'DELETE', "/plume/v1/page-designs/{$id}" );
		$this->assertSame( $content, get_post( $post_id )->post_content );
		$this->assertSame( 'Removed design', $this->rest_do( 'GET', "/plume/v1/pages/{$list}" )->get_data()['name'] );
	}

	public function test_a_deleted_design_is_never_quietly_swapped_for_another(): void {
		$id   = $this->save()->get_data()['id'];
		$list = $this->planned();
		( new PageMaker() )->make( $list, self::$editor_user_id );
		$post_id = (int) PageList::get( $list )['post_id'];
		$content = get_post( $post_id )->post_content;
		PageDesigns::delete( $id );

		$this->assertSame( 404, $this->rest_do( 'POST', '/plume/v1/design-choice', [ 'design' => $id ] )->get_status() );
		$redrawn = ( new PageRedraw() )->redraw( $list, self::$editor_user_id, $id );

		$this->assertSame( 'plume_design_gone', $redrawn->get_error_code() );
		$this->assertSame( $content, get_post( $post_id )->post_content );
		$this->assertSame( 'clear', PageLooks::choose( $id ) );

		// A card drawn before the deletion does not make its page in another design either.
		$unmade = $this->planned();
		$made   = ( new PageMaker() )->make( $unmade, self::$editor_user_id, $id );
		$this->assertSame( 'plume_design_gone', $made->get_error_code() );
		$this->assertSame( 0, (int) PageList::get( $unmade )['post_id'] );
	}

	public function test_saving_needs_the_right_to_publish_pages(): void {
		$id     = $this->save()->get_data()['id'];
		$writer = self::factory()->user->create_and_get( [ 'role' => 'contributor' ] );
		$writer->add_cap( 'edit_pages' );
		wp_set_current_user( $writer->ID );

		$data = $this->rest_do( 'GET', '/plume/v1/design-choice' );
		$this->assertSame( 200, $data->get_status() );
		$this->assertFalse( $data->get_data()['canSave'] );
		$this->assertSame( 403, $this->save( [ 'name' => 'Another' ] )->get_status() );
		$this->assertSame( 403, $this->rest_do( 'DELETE', "/plume/v1/page-designs/{$id}" )->get_status() );
		$this->assertSame( [ $id ], array_keys( PageDesigns::all() ) );
	}

	public function test_a_name_is_needed_and_no_two_designs_share_one(): void {
		$this->save();

		foreach ( [ 'nursery', 'Mosaic' ] as $taken ) {
			$this->assertSame( 409, $this->save( [ 'name' => $taken ] )->get_status(), $taken );
		}
		foreach ( [ '   ', str_repeat( 'a', 41 ) ] as $unusable ) {
			$this->assertSame( 400, $this->save( [ 'name' => $unusable ] )->get_status() );
		}
		$this->assertCount( 1, PageDesigns::all() );
	}

	public function test_a_site_keeps_only_so_many_designs(): void {
		foreach ( range( 1, PageDesigns::MOST ) as $number ) {
			PageDesigns::create( "Design {$number}", [ 'style' => 'clear' ] );
		}

		$this->assertSame( 409, $this->save()->get_status() );
		$this->assertCount( PageDesigns::MOST, PageDesigns::all() );
	}

	public function test_a_colour_the_theme_offers_becomes_the_accent_and_no_other_is_kept(): void {
		$palette = [];
		foreach ( [
			'base'     => '#ffffff',
			'contrast' => '#111111',
			'accent'   => '#0a7d55',
			'plum'     => '#503aa8',
		] as $slug => $hex ) {
			$palette[] = [
				'slug'  => $slug,
				'name'  => ucfirst( $slug ),
				'color' => $hex,
			];
		}
		add_filter(
			'wp_theme_json_data_theme',
			static fn( $data ) => $data->update_with(
				[
					'version'  => 3,
					'settings' => [ 'color' => [ 'palette' => $palette ] ],
				]
			)
		);
		wp_clean_theme_json_cache();

		$colour = array_values(
			array_filter( ThemeColours::choices()['colours'], static fn( array $offered ): bool => 'plum' === $offered['slug'] )
		)[0];

		$id = $this->save( [ 'colour' => $colour['slug'] ] )->get_data()['id'];

		$this->assertSame( $colour['slug'], PageDesigns::all()[ $id ]['colour'] );
		$this->assertSame( $colour['hex'], PageLooks::swatch( $colour['slug'] ) );
		$list = $this->planned();
		( new PageMaker() )->make( $list, self::$editor_user_id, $id );
		$this->assertStringContainsString( $colour['slug'], get_post( (int) PageList::get( $list )['post_id'] )->post_content );

		$other = $this->save(
			[
				'name'   => 'Other',
				'colour' => 'no-such-colour',
			]
		)->get_data()['id'];
		$this->assertSame( '', PageDesigns::all()[ $other ]['colour'] );
	}

	public function test_the_switch_turns_saving_off_as_well(): void {
		add_filter( 'plume_page_looks_enabled', '__return_false' );

		$this->assertSame( 404, $this->save()->get_status() );
		$this->assertSame( [], PageDesigns::all() );
	}
}
