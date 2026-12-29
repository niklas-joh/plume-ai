<?php
/**
 * Integration tests for a draft that keeps its date, as an add-on makes one.
 *
 * @package Plume\Tests\Integration\Extension
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Extension;

use Plume\Extension\ScheduledPosts;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\ToolPermissions;

/**
 * Tests ScheduledPosts::create_draft() on a real WordPress.
 *
 * @since NEXT_VERSION
 */
class ScheduledDraftTest extends IntegrationTestCase {

	/**
	 * Allow writing.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		update_option( 'plume_enable_write_tools', '1' );
	}

	/**
	 * Restore what these tests change.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function tear_down(): void {
		delete_option( ToolPermissions::OPTION );
		delete_option( 'plume_enable_write_tools' );
		parent::tear_down();
	}

	/**
	 * A local date and time a few days from now.
	 *
	 * @return string `YYYY-MM-DDTHH:mm`.
	 */
	private function ahead(): string {
		return ( new \DateTimeImmutable( 'now', wp_timezone() ) )->modify( '+3 days' )->format( 'Y-m-d\TH:i' );
	}

	public function test_saves_a_dated_draft_in_blocks_without_scripts(): void {
		$date  = $this->ahead();
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );

		$result = ScheduledPosts::create_draft(
			[
				'title'   => 'Planned post',
				'content' => "## A heading\n\nBody text with a C:\\path.<script>alert(1)</script>",
			],
			$date,
			$admin
		);

		$post = get_post( $result['post_id'] );
		$this->assertSame( 'draft', $post->post_status );
		$this->assertSame( str_replace( 'T', ' ', $date ) . ':00', $post->post_date );
		$this->assertSame( get_gmt_from_date( $post->post_date ), $post->post_date_gmt );
		$this->assertSame( $admin, (int) $post->post_author );
		$this->assertStringContainsString( '<!-- wp:heading', $post->post_content );
		$this->assertStringContainsString( 'Body text with a C:\\path.', $post->post_content );
		$this->assertStringNotContainsString( '<script', $post->post_content );
		$this->assertNotSame( '', $result['edit_url'] );
	}

	public function test_refuses_a_person_who_may_not_schedule(): void {
		$contributor = self::factory()->user->create( [ 'role' => 'contributor' ] );

		$result = ScheduledPosts::create_draft(
			[
				'title'   => 'Planned post',
				'content' => 'Body',
			],
			$this->ahead(),
			$contributor
		);

		$this->assertSame( 'forbidden_publish', $result['code'] );
		$this->assertSame( [], get_posts( [ 'post_status' => 'any', 'author' => $contributor ] ) );
	}
}
