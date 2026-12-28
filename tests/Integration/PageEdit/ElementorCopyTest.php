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
