<?php
/**
 * Integration tests: the drafts of the new site's pages.
 *
 * @package Plume\Pro\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\SiteSetup;

use Plume\Pro\SiteSetup\Drafts;
use Plume\Pro\SiteSetup\SetupRestController;
use Plume\Pro\SiteSetup\SetupState;
use Plume\Pro\SiteSetup\SetupStore;

/**
 * Against real WordPress, with the pages already written.
 *
 * @group integration
 */
class DraftsTest extends SetupTestCase {

	protected function make(): array|\WP_Error {
		return Drafts::make( (int) SetupStore::read()['version'] );
	}

	private function content( string $name ): string {
		return (string) get_post( SetupStore::read()['pages'][ $name ]['post_id'] )->post_content;
	}

	private static function page_count(): int {
		return count(
			get_posts(
				[
					'post_type'   => 'page',
					'post_status' => 'any',
					'numberposts' => -1,
				]
			)
		);
	}

	public function test_every_written_page_gets_a_draft_linked_in_the_order_of_the_site(): void {
		$this->written_setup();

		$this->assertSame( [ 'refusal' => null ], $this->make() );

		$setup = SetupStore::read();
		$this->assertSame( 'check', $setup['step'] );
		$orders = [];
		foreach ( $setup['pages'] as $name => $page ) {
			$post              = get_post( $page['post_id'] );
			$orders[ $name ]   = $post->menu_order;
			$this->assertSame( 'draft', $post->post_status );
			$this->assertSame( md5( $post->post_content ), $page['hash'] );
		}
		$this->assertSame(
			[
				'p1' => 1,
				'p2' => 2,
				'p3' => 3,
			],
			$orders
		);
		$this->assertStringContainsString( 'href="' . $setup['pages']['p3']['path'] . '"', $this->content( 'p1' ) );
	}

	public function test_a_second_press_goes_on_where_the_first_stopped(): void {
		$this->written_setup();
		$die = static function ( int $id, \WP_Post $post ): void {
			if ( 'page' === $post->post_type && 'About' === $post->post_title && '' !== $post->post_content ) {
				throw new \RuntimeException( 'died' );
			}
		};
		add_action( 'post_updated', $die, 10, 2 );
		try {
			$this->make();
			$this->fail( 'It was meant to die.' );
		} catch ( \RuntimeException ) {
			remove_action( 'post_updated', $die, 10 );
		}

		$this->make();

		$this->assertSame( 3, self::page_count() );
		$this->assertSame( 'check', SetupStore::read()['step'] );
	}

	public function test_a_page_changed_by_hand_is_left_as_it_is(): void {
		$this->written_setup();
		$this->make();
		$setup = SetupStore::read();
		wp_update_post(
			[
				'ID'           => $setup['pages']['p2']['post_id'],
				'post_content' => 'My own words.',
			]
		);

		$this->assertSame( [ 'refusal' => null ], $this->make() );

		$this->assertSame( 'My own words.', $this->content( 'p2' ) );
	}

	public function test_links_to_a_page_no_longer_ticked_go_and_its_draft_stays(): void {
		$this->written_setup();
		$this->make();
		$setup = SetupStore::read();

		$setup['pages']['p3']['wanted'] = false;
		SetupStore::save( $setup );
		$this->assertNotSame( $setup['drawn'], Drafts::fingerprint( $setup ) );
		$this->make();

		$this->assertStringNotContainsString( $setup['pages']['p3']['path'] . '"', $this->content( 'p1' ) );
		$this->assertSame( 'draft', get_post_status( $setup['pages']['p3']['post_id'] ) );
	}

	public function test_an_old_view_makes_nothing(): void {
		$this->written_setup();

		$got = Drafts::make( 99 );

		$this->assertSame( 'plume_setup_stale', $got->get_error_code() );
		$this->assertSame( 0, self::page_count() );
	}

	public function test_a_hand_edited_page_that_cannot_be_relinked_is_named_until_it_can(): void {
		$this->written_setup();
		$this->make();
		$about = (int) SetupStore::read()['pages']['p2']['post_id'];
		wp_update_post(
			[
				'ID'           => $about,
				'post_content' => wp_slash( $this->content( 'p2' ) . '<!-- wp:paragraph --><p>My own words.</p><!-- /wp:paragraph -->' ),
			]
		);
		$revision = $this->autosave( $about );
		$this->set_permalink_structure( '/%postname%/' );

		$refusal = $this->make()['refusal'];

		$this->assertSame( 'edited', $refusal['code'] );
		$this->assertStringContainsString( 'About', $refusal['message'] );
		wp_delete_post_revision( $revision );
		$this->assertSame( [ 'refusal' => null ], $this->make() );
		$this->assertStringContainsString( 'My own words.', $this->content( 'p2' ) );
		$this->assertStringContainsString( 'href="' . SetupStore::read()['pages']['p3']['path'] . '"', $this->content( 'p2' ) );
	}

	public function test_a_draft_filled_just_before_the_request_died_is_not_taken_for_hand_edited(): void {
		$this->written_setup();
		$this->make();
		// As left by a death between filling the draft and saving its hash.
		$setup                        = SetupStore::read();
		$setup['pages']['p2']['hash'] = '';
		SetupStore::save( $setup );

		$this->make();

		$this->assertSame( md5( $this->content( 'p2' ) ), SetupStore::read()['pages']['p2']['hash'] );
	}

	public function test_a_draft_thrown_away_by_hand_counts_as_unticked(): void {
		$this->written_setup();
		$this->make();
		$before = SetupStore::read();
		wp_trash_post( $before['pages']['p3']['post_id'] );

		$this->assertSame( [ 'p1', 'p2' ], Drafts::names( $before ) );
		$this->assertNotSame( $before['drawn'], Drafts::fingerprint( $before ) );
		$this->assertFalse( array_column( SetupState::build( $before )['pages'], 'wanted', 'name' )['p3'] );
		$this->assertSame( [ 'refusal' => null ], $this->make() );
		$this->assertSame( 'trash', get_post_status( $before['pages']['p3']['post_id'] ) );
		$this->assertStringNotContainsString( $before['pages']['p3']['path'] . '"', $this->content( 'p1' ) );
	}

	public function test_ticking_a_thrown_away_page_again_gives_it_a_new_draft(): void {
		$this->written_setup();
		$this->make();
		$old = SetupStore::read()['pages']['p3']['post_id'];
		wp_delete_post( $old, true );
		$request = new \WP_REST_Request( 'POST', '/plume-pro/v1/site-setup/choices' );
		$request->set_param( 'version', SetupStore::read()['version'] );
		$request->set_param( 'pages', [ 'p3' => true ] );

		SetupRestController::choices( $request );
		$this->make();

		$new = SetupStore::read()['pages']['p3']['post_id'];
		$this->assertNotSame( $old, $new );
		$this->assertStringContainsString( 'Words of Contact', $this->content( 'p3' ) );
	}

	public function test_a_thrown_away_homepage_gets_a_new_draft(): void {
		$this->written_setup();
		$this->make();
		$before = SetupStore::read();
		wp_trash_post( $before['pages']['p1']['post_id'] );

		$this->assertNotSame( $before['drawn'], Drafts::fingerprint( $before ) );
		$this->make();

		$home = SetupStore::read()['pages']['p1']['post_id'];
		$this->assertNotSame( $before['pages']['p1']['post_id'], $home );
		$this->assertSame( 'draft', get_post_status( $home ) );
	}

	public function test_a_page_renamed_in_wordpress_goes_by_that_name(): void {
		$this->written_setup();
		$this->make();
		wp_update_post(
			[
				'ID'         => SetupStore::read()['pages']['p2']['post_id'],
				'post_title' => 'Our story & us',
			]
		);

		$this->assertSame( 'Our story & us', array_column( SetupState::build( SetupStore::read() )['pages'], 'title', 'name' )['p2'] );
	}

	public function test_a_change_of_theme_leaves_the_drafts_behind(): void {
		$this->written_setup();
		$this->make();
		$setup = SetupStore::read();
		$this->assertSame( $setup['drawn'], Drafts::fingerprint( $setup ) );

		$this->use_classic_theme( [ 'primary' ] );

		$this->assertNotSame( $setup['drawn'], Drafts::fingerprint( $setup ) );
	}

	public function test_a_page_the_person_published_by_hand_does_not_stop_the_drawing(): void {
		$this->written_setup();
		$this->make();
		wp_publish_post( SetupStore::read()['pages']['p2']['post_id'] );

		$this->assertSame( [ 'refusal' => null ], $this->make() );
	}
}
