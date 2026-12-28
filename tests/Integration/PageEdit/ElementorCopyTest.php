<?php
/**
 * Whose unpublished copy of a page it is.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageEdit;

use Plume\PageEdit\BeforeCopies;
use Plume\PageEdit\ElementorCopy;
use Plume\PageEdit\ElementorPage;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Elementor keeps unsaved work as a WordPress autosave with its own data on it, so the rules
 * about whose it is can be tried without Elementor.
 *
 * @group integration
 */
class ElementorCopyTest extends IntegrationTestCase {

	private int $page;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		$this->page = self::factory()->post->create(
			[
				'post_type'     => 'page',
				'post_date'     => '2026-01-01 10:00:00',
				'post_date_gmt' => '2026-01-01 10:00:00',
			]
		);
		update_post_meta( $this->page, '_elementor_data', wp_slash( '[{"id":"a","settings":{"title":"Saved"}}]' ) );
	}

	/** Unsaved work as Elementor leaves it: an autosave holding the elements. */
	private function unsaved_work( string $when ): int {
		$copy = _wp_put_post_revision( get_post( $this->page, ARRAY_A ), true );
		update_metadata( 'post', $copy, '_elementor_data', wp_slash( '[{"id":"a","settings":{"title":"Half written"}}]' ) );
		global $wpdb;
		$wpdb->update( $wpdb->posts, [ 'post_modified' => $when, 'post_modified_gmt' => $when ], [ 'ID' => $copy ] );
		clean_post_cache( $copy );

		return $copy;
	}

	public function test_a_persons_newer_unsaved_work_stops_plume_and_is_never_removed(): void {
		$copy = $this->unsaved_work( '2030-01-01 10:00:00' );

		$this->assertSame( 'plume_elementor_unsaved', ElementorCopy::blocking( get_post( $this->page ) )->get_error_code() );
		ElementorCopy::remove( $this->page );
		$this->assertNotNull( get_post( $copy ) );
	}

	public function test_a_copy_is_dated_after_its_page_so_that_elementor_draws_it(): void {
		$page = get_post( $this->page );
		$copy = $this->unsaved_work( $page->post_modified_gmt );

		ElementorCopy::date_after( $copy, $page );

		$this->assertGreaterThan( $page->post_modified_gmt, get_post( $copy )->post_modified_gmt );
	}

	public function test_older_unsaved_work_is_left_behind_only_on_a_yes_for_what_was_seen(): void {
		$copy  = $this->unsaved_work( '2025-01-01 10:00:00' );
		$stale = ElementorCopy::blocking( get_post( $this->page ) );
		$this->assertSame( 'plume_elementor_stale', $stale->get_error_code() );
		$data = $stale->get_error_data();
		$this->assertSame( $copy, $data['copy'] );

		// Changed since the person was asked.
		update_metadata( 'post', $copy, '_elementor_data', wp_slash( '[{"id":"a","settings":{"title":"More work"}}]' ) );
		ElementorCopy::leave( get_post( $this->page ), $copy, $data['hash'] );
		$this->assertNotNull( get_post( $copy ) );

		$data = ElementorCopy::blocking( get_post( $this->page ) )->get_error_data();
		ElementorCopy::leave( get_post( $this->page ), $copy, $data['hash'] );
		$this->assertNull( get_post( $copy ) );
		$this->assertNull( ElementorCopy::blocking( get_post( $this->page ) ) );
	}

	public function test_a_copy_holding_nothing_new_is_no_reason_to_stop(): void {
		$copy = _wp_put_post_revision( get_post( $this->page, ARRAY_A ), true );
		update_metadata( 'post', $copy, '_elementor_data', wp_slash( '[{"id":"a","settings":{"title":"Saved"}}]' ) );

		$this->assertNull( ElementorCopy::blocking( get_post( $this->page ) ) );
	}

	/** A copy noted as Plume's, as it is now. */
	private function noted_as_plumes( int $copy, int $user ): void {
		add_post_meta(
			$this->page,
			ElementorCopy::OWNER_META,
			[
				'user' => $user,
				'id'   => $copy,
				'hash' => md5( ElementorPage::fingerprint( $copy ) . get_post_field( 'post_content', $copy, 'raw' ) ),
			]
		);
	}

	public function test_deactivating_removes_plumes_own_copies_and_nobodys_work(): void {
		$editor = get_current_user_id();
		$other  = self::factory()->user->create( [ 'role' => 'editor' ] );
		$mine   = $this->unsaved_work( '2030-01-01 10:00:00' );
		$this->noted_as_plumes( $mine, $editor );
		wp_set_current_user( $other );
		$theirs = $this->unsaved_work( '2030-01-01 10:00:00' );
		$this->noted_as_plumes( $theirs, $other );
		update_metadata( 'post', $theirs, '_elementor_data', wp_slash( '[{"id":"a","settings":{"title":"Their own words"}}]' ) );

		ElementorCopy::remove_all();

		$this->assertNull( get_post( $mine ) );
		$this->assertNotNull( get_post( $theirs ) );
	}

	public function test_nothing_unseen_is_published_and_nothing_is_put_back_that_plume_did_not_save(): void {
		$page    = get_post( $this->page );
		$current = ElementorPage::fingerprint( $this->page );

		$this->assertSame( 'plume_page_moved_on', ElementorCopy::publish( $page, 'c', 'an older page', [] )->get_error_code() );
		$this->assertSame( 'plume_page_not_shown', ElementorCopy::publish( $page, 'c', $current, [] )->get_error_code() );
		$this->assertSame( 'plume_page_moved_on', ElementorCopy::put_back( $page, 'c' )->get_error_code() );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'contributor' ] ) );
		$this->assertSame( 'plume_page_forbidden', ElementorCopy::publish( $page, 'c', $current, [] )->get_error_code() );
		$this->assertSame( 'plume_page_forbidden', ElementorCopy::put_back( $page, 'c' )->get_error_code() );
	}

	public function test_an_older_card_cannot_put_back_a_newer_publish(): void {
		add_post_meta(
			$this->page,
			ElementorCopy::BEFORE_META,
			[
				'post_id' => $this->page,
				'change'  => 'newer',
				'data'    => '[]',
				'hash'    => ElementorPage::fingerprint( $this->page ),
			]
		);

		$this->assertNotNull( ElementorCopy::published( $this->page ) );
		$this->assertSame( 'plume_page_moved_on', ElementorCopy::put_back( get_post( $this->page ), 'older' )->get_error_code() );
	}

	public function test_what_plume_keeps_on_a_page_stays_out_of_exports_and_translations(): void {
		$keys = [ ElementorCopy::OWNER_META, ElementorCopy::BEFORE_META ];

		foreach ( $keys as $key ) {
			$this->assertTrue( BeforeCopies::skip_export( false, $key ) );
		}
		$this->assertSame( [ 'other' ], BeforeCopies::keep_off_translations( array_merge( [ 'other' ], $keys ) ) );
	}

	public function test_without_elementor_the_page_is_refused_with_a_reason(): void {
		update_post_meta( $this->page, '_elementor_edit_mode', 'builder' );

		$this->assertSame( 'plume_elementor_old', ElementorPage::access( $this->page )->get_error_code() );
	}

	public function test_someone_who_may_not_edit_the_page_is_refused(): void {
		update_post_meta( $this->page, '_elementor_edit_mode', 'builder' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'contributor' ] ) );

		$this->assertSame( 'plume_page_forbidden', ElementorPage::access( $this->page )->get_error_code() );
	}
}
