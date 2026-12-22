<?php
/**
 * Integration tests for the requests the SEO and Images list screens make.
 *
 * @package Plume\Tests\Integration\Admin
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Admin;

use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Both screens name the fields they want, so these check WordPress still answers with everything they read.
 *
 * @since NEXT_VERSION
 */
class ListScreenRequestsTest extends IntegrationTestCase {

	/**
	 * Attachment made from a real file, removed with its copies after each test.
	 *
	 * @var int
	 */
	private int $image_id = 0;

	/**
	 * Remove the uploaded files.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function tear_down(): void {
		if ( $this->image_id > 0 ) {
			wp_delete_attachment( $this->image_id, true );
			$this->image_id = 0;
		}
		parent::tear_down();
	}

	/**
	 * The excerpt status is right although the list no longer asks for the excerpt.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_seo_status_reports_the_excerpt_when_the_list_does_not_ask_for_it(): void {
		wp_set_current_user( self::$editor_user_id );
		$post_id = self::factory()->post->create(
			[
				'post_author'  => self::$editor_user_id,
				'post_excerpt' => 'A nice summary.',
			]
		);

		$response = $this->rest_do(
			'GET',
			'/wp/v2/posts',
			[
				'context' => 'edit',
				'include' => [ $post_id ],
				'_fields' => 'id,type,title.rendered,link,status,modified,plume_seo_status',
			]
		);
		$post     = $response->get_data()[0];

		$this->assertArrayNotHasKey( 'excerpt', $post );
		$this->assertSame(
			[
				'status' => 'filled',
				'value'  => 'A nice summary.',
			],
			$post['plume_seo_status']['excerpt']
		);
	}

	/**
	 * The thumbnail request returns the sizes the card reads, for public and private images.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_thumbnail_request_returns_the_image_sizes(): void {
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $admin );
		$file = get_temp_dir() . 'plume-thumbnail-test.png';
		$img  = imagecreatetruecolor( 600, 400 );
		imagepng( $img, $file );
		$this->image_id = self::factory()->attachment->create_upload_object( $file, 0 );
		wp_delete_file( $file );

		foreach ( [ 'inherit', 'private' ] as $status ) {
			wp_update_post(
				[
					'ID'          => $this->image_id,
					'post_status' => $status,
				]
			);
			$response = $this->rest_do(
				'GET',
				'/wp/v2/media',
				[
					'per_page' => 100,
					'status'   => 'inherit,private',
					'include'  => (string) $this->image_id,
					'_fields'  => 'id,source_url,media_details',
				]
			);
			$items    = $response->get_data();

			$this->assertSame( [ $this->image_id ], array_column( $items, 'id' ), $status );
			$sizes = $items[0]['media_details']['sizes'];
			$this->assertNotEmpty( $sizes['medium']['source_url'], $status );
			$this->assertNotEmpty( $sizes['thumbnail']['source_url'], $status );
		}
	}
}
