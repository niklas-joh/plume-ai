<?php
/**
 * Integration tests: the drafts of the new site's pages.
 *
 * @package Plume\Pro\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\SiteSetup;

use Plume\Pro\SiteSetup\Drafts;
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

	public function test_a_page_changed_by_hand_is_left_and_a_deleted_one_is_made_again(): void {
		$this->written_setup();
		$this->make();
		$setup = SetupStore::read();
		wp_update_post(
			[
				'ID'           => $setup['pages']['p2']['post_id'],
				'post_content' => 'My own words.',
			]
		);
		wp_delete_post( $setup['pages']['p3']['post_id'], true );

		$this->assertSame( [ 'refusal' => null ], $this->make() );

		$this->assertSame( 'My own words.', $this->content( 'p2' ) );
		$this->assertNotSame( $setup['pages']['p3']['post_id'], SetupStore::read()['pages']['p3']['post_id'] );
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
}
