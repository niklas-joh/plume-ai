<?php
/**
 * Integration tests for the SEO generate and apply REST endpoints.
 *
 * Exercises the full REST lifecycle against a real WordPress instance,
 * including permission checks, tier gating, prompt construction, and
 * database writes.
 *
 * @package Plume\Tests\Integration\Seo
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Seo;

use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Integration tests for POST /plume/v1/seo/generate and /seo/apply.
 *
 * @since 1.0.0
 */
class SeoGenerateTest extends IntegrationTestCase {

	/**
	 * Verify that a user without edit_posts cannot access the generate endpoint.
	 *
	 * A subscriber has no edit_posts capability, so the permission_callback on
	 * the route must reject the request with a 403 before any AI call is made.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_generate_requires_edit_posts_capability(): void {
		wp_set_current_user( self::$subscriber_user_id );

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );

		$response = $this->rest_do( 'POST', '/plume/v1/seo/generate', [ 'post_id' => $post_id ] );

		$this->assertSame( 403, $response->get_status() );
	}

	/**
	 * Verify that an editor on the free tier CAN access the generate endpoint.
	 *
	 * The permission_callback no longer checks tier or quota — credit
	 * enforcement happens entirely on the Worker side. A free-tier editor
	 * with edit_posts must reach the handler, not be blocked with 403.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_generate_allowed_for_free_tier(): void {
		$this->set_user_tier( self::$editor_user_id, 'free' );
		wp_set_current_user( self::$editor_user_id );

		$post_id = self::factory()->post->create( [ 'post_status' => 'publish' ] );

		$this->mock_http_with_claude_fixture(
			[
				'content' => wp_json_encode(
					[
						'meta_title'     => 'Test AI Title',
						'og_description' => 'Test AI Desc',
						'excerpt'        => 'Test Excerpt',
						'alt_text'       => 'Test Alt',
					]
				),
				'usage'   => [ 'input_tokens' => 10, 'output_tokens' => 10 ],
			]
		);

		$response = $this->rest_do( 'POST', '/plume/v1/seo/generate', [ 'post_id' => $post_id ] );

		$this->assertNotSame( 403, $response->get_status(), 'Free-tier editors must not be blocked by the permission_callback.' );
	}

	/**
	 * Verify that the SEO generate endpoint injects the post title and content
	 * into the AI provider request and returns a 200 with meta_title.
	 *
	 * A free-tier editor creates a post with a known title and content string.
	 * The HTTP fixture intercepts the outbound request. The test asserts that
	 * the captured request body contains both strings and that the response
	 * carries the expected meta_title from the fixture.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_generate_injects_post_title_and_content_into_ai_request(): void {
		$this->set_user_tier( self::$editor_user_id, 'free' );
		wp_set_current_user( self::$editor_user_id );

		$post_id = self::factory()->post->create(
			[
				'post_title'   => 'Unique Title For Test',
				'post_content' => 'Unmistakably unique content for this integration test.',
				'post_status'  => 'publish',
				'post_author'  => self::$editor_user_id,
			]
		);

		// The proxy normalises responses to a plain string content field.
		// ProxyResponse::from_array() then adapts this to Claude wire format before
		// parse_response() is called, so the fixture must match the proxy output shape.
		$fixture = [
			'content' => wp_json_encode(
				[
					'meta_title'     => 'Test AI Title',
					'og_description' => 'Test AI Desc',
					'excerpt'        => 'Test Excerpt',
					'alt_text'       => 'Test Alt',
				]
			),
			'usage'   => [
				'input_tokens'  => 100,
				'output_tokens' => 50,
			],
		];

		$this->mock_http_with_claude_fixture( $fixture );

		$response = $this->rest_do( 'POST', '/plume/v1/seo/generate', [ 'post_id' => $post_id ] );

		$this->assertSame( 200, $response->get_status(), 'Expected 200 from generate endpoint for free-tier user.' );

		// The provider serialises the CompletionRequest to JSON; the body is
		// in $this->last_http_args['body'].
		$this->assertNotNull( $this->last_http_args, 'HTTP mock was never triggered — check provider routing.' );

		$body = $this->last_http_args['body'];
		$this->assertStringContainsString(
			'Unique Title For Test',
			$body,
			'Post title must appear in the AI provider request body.'
		);
		$this->assertStringContainsString(
			'Unmistakably unique content for this integration test.',
			$body,
			'Post content must appear in the AI provider request body.'
		);

		$data = $response->get_data();
		$this->assertArrayHasKey( 'meta_title', $data, 'Response must include meta_title key.' );
		$this->assertSame( 'Test AI Title', $data['meta_title'] );
	}

	/**
	 * Verify that calling the apply endpoint with SEO field values returns 200
	 * and persists all three fields to the database.
	 *
	 * A free-tier editor creates a post and submits meta_title, og_description,
	 * and excerpt. The handler writes the values via apply_for_post(): meta_title
	 * and og_description go to both the Yoast and Rank Math meta keys; excerpt is
	 * written to post_excerpt via wp_update_post(). All three writes are verified
	 * after the HTTP 200 check to catch silent persistence failures.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_apply_persists_seo_data_to_post(): void {
		$this->set_user_tier( self::$editor_user_id, 'free' );
		wp_set_current_user( self::$editor_user_id );

		$post_id = self::factory()->post->create(
			[
				'post_status' => 'publish',
				'post_author' => self::$editor_user_id,
			]
		);

		$response = $this->rest_do(
			'POST',
			'/plume/v1/seo/apply',
			[
				'post_id'        => $post_id,
				'meta_title'     => 'Integration Meta Title',
				'og_description' => 'Integration OG Description',
				'excerpt'        => 'Integration excerpt text.',
			]
		);

		$this->assertSame( 200, $response->get_status(), 'Apply endpoint must return 200 for a valid free-tier editor.' );

		// Dual-write means both meta keys must be set; assert each individually.
		$this->assertSame(
			'Integration Meta Title',
			get_post_meta( $post_id, '_yoast_wpseo_title', true ),
			'meta_title must be persisted to the Yoast meta key'
		);
		$this->assertSame(
			'Integration Meta Title',
			get_post_meta( $post_id, 'rank_math_title', true ),
			'meta_title must be persisted to the Rank Math meta key'
		);

		$this->assertSame(
			'Integration OG Description',
			get_post_meta( $post_id, '_yoast_wpseo_metadesc', true ),
			'og_description must be persisted to the Yoast meta key'
		);
		$this->assertSame(
			'Integration OG Description',
			get_post_meta( $post_id, 'rank_math_description', true ),
			'og_description must be persisted to the Rank Math meta key'
		);

		// excerpt is stored in the post row via wp_update_post(), not in post meta.
		$this->assertSame(
			'Integration excerpt text.',
			get_post_field( 'post_excerpt', $post_id ),
			'excerpt must be persisted to post_excerpt'
		);
	}

	/**
	 * Verify that apply_for_post() writes alt_text to the featured image attachment meta.
	 *
	 * The fourth write path in apply_for_post() calls update_post_meta() on the thumbnail
	 * only when a featured image is set and alt_text is non-empty. A featured image is
	 * attached here so the branch is exercised and a regression in it would fail this test.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function test_apply_persists_alt_text_to_featured_image(): void {
		$this->set_user_tier( self::$editor_user_id, 'free' );
		wp_set_current_user( self::$editor_user_id );

		$post_id = self::factory()->post->create(
			[
				'post_status' => 'publish',
				'post_author' => self::$editor_user_id,
			]
		);

		$thumb_id = self::factory()->attachment->create(
			[
				'post_parent'    => $post_id,
				'post_mime_type' => 'image/jpeg',
			]
		);
		// set_post_thumbnail() requires wp_get_attachment_image() to return non-empty,
		// which fails for factory attachments that have no real file on disk. Write
		// the meta key directly — get_post_thumbnail_id() reads only this key.
		update_post_meta( $post_id, '_thumbnail_id', $thumb_id );

		$response = $this->rest_do(
			'POST',
			'/plume/v1/seo/apply',
			[
				'post_id'  => $post_id,
				'alt_text' => 'Integration Alt Text',
			]
		);

		$this->assertSame( 200, $response->get_status(), 'Apply endpoint must return 200 for a valid free-tier editor' );
		$this->assertSame(
			'Integration Alt Text',
			get_post_meta( $thumb_id, '_wp_attachment_image_alt', true ),
			'alt_text must be written to _wp_attachment_image_alt on the featured image'
		);
	}

	/**
	 * Roles and featured image set-ups that must all save the alt text (#1155).
	 *
	 * The image is either attached to the post, unattached, or created by a real
	 * upload, so the save path is checked for each way an image reaches a post.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function alt_text_save_variants(): array {
		return [
			'administrator, attached image' => [ 'administrator', 'attached' ],
			'editor, attached image'        => [ 'editor', 'attached' ],
			'author, attached image'        => [ 'author', 'attached' ],
			'editor, unattached image'      => [ 'editor', 'unattached' ],
			'author, unattached image'      => [ 'author', 'unattached' ],
			'administrator, uploaded image' => [ 'administrator', 'uploaded' ],
		];
	}

	/**
	 * Create a post for the user with a featured image set up as the variant says.
	 *
	 * @since NEXT_VERSION
	 * @param int    $user_id Owner of the post and of the image.
	 * @param string $image   'attached', 'unattached' or 'uploaded'.
	 * @return array{0: int, 1: int} Post ID and featured image ID.
	 */
	private function create_post_with_featured_image( int $user_id, string $image ): array {
		$post_id = self::factory()->post->create(
			[
				'post_status' => 'publish',
				'post_author' => $user_id,
			]
		);

		if ( 'uploaded' === $image ) {
			$thumb_id = self::factory()->attachment->create_upload_object( ABSPATH . 'wp-admin/images/w-logo-blue.png', 0 );
			wp_update_post(
				[
					'ID'          => $thumb_id,
					'post_author' => $user_id,
				]
			);
		} else {
			$thumb_id = self::factory()->attachment->create_object(
				'featured.jpg',
				'attached' === $image ? $post_id : 0,
				[
					'post_mime_type' => 'image/jpeg',
					'post_author'    => $user_id,
				]
			);
		}
		update_post_meta( $post_id, '_thumbnail_id', $thumb_id );

		return [ $post_id, $thumb_id ];
	}

	/**
	 * Verify that Apply all saves the alt text for each role and image set-up.
	 *
	 * Guards the save path reported in #1155: the value must be in the database
	 * afterwards, read past the object cache.
	 *
	 * @since NEXT_VERSION
	 * @dataProvider alt_text_save_variants
	 * @param string $role  Role of the user applying the suggestions.
	 * @param string $image How the featured image was added.
	 * @return void
	 */
	public function test_apply_saves_alt_text_for_each_role_and_image_set_up( string $role, string $image ): void {
		$user_id = self::factory()->user->create( [ 'role' => $role ] );
		wp_set_current_user( $user_id );
		[ $post_id, $thumb_id ] = $this->create_post_with_featured_image( $user_id, $image );

		$response = $this->rest_do(
			'POST',
			'/plume/v1/seo/apply',
			[
				'post_id'        => $post_id,
				'meta_title'     => 'Title',
				'og_description' => 'Description',
				'excerpt'        => 'Excerpt.',
				'alt_text'       => 'A heron standing in shallow water',
			]
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertContains( 'alt_text', $response->get_data()['updated'] );
		$this->assertSame( '{}', wp_json_encode( $response->get_data()['skipped'] ), 'Nothing skipped must still encode as a JSON object.' );
		wp_cache_delete( $thumb_id, 'post_meta' );
		$this->assertSame( 'A heron standing in shallow water', get_post_meta( $thumb_id, '_wp_attachment_image_alt', true ) );
	}

	/**
	 * Verify that an author cannot save alt text on an administrator's image, and is told why.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_apply_reports_cannot_edit_image_when_the_image_belongs_to_someone_else(): void {
		$admin_id  = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$author_id = self::factory()->user->create( [ 'role' => 'author' ] );
		$post_id   = self::factory()->post->create(
			[
				'post_status' => 'publish',
				'post_author' => $author_id,
			]
		);
		$thumb_id  = self::factory()->attachment->create_object(
			'admin.jpg',
			0,
			[
				'post_mime_type' => 'image/jpeg',
				'post_author'    => $admin_id,
			]
		);
		update_post_meta( $post_id, '_thumbnail_id', $thumb_id );
		wp_set_current_user( $author_id );

		$response = $this->rest_do(
			'POST',
			'/plume/v1/seo/apply',
			[
				'post_id'  => $post_id,
				'alt_text' => 'Should not be saved',
			]
		);

		$data = $response->get_data();
		$this->assertSame( 200, $response->get_status() );
		$this->assertNotContains( 'alt_text', $data['updated'] );
		$this->assertSame( 'cannot_edit_image', ( (array) $data['skipped'] )['alt_text'] ?? null );
		$this->assertSame( '', get_post_meta( $thumb_id, '_wp_attachment_image_alt', true ) );
	}

	/**
	 * Verify that a value overwritten by another plugin after saving is reported as save_failed.
	 *
	 * Decision-tree case (b) of #1155: the save reports success, but a hook changes
	 * the value straight after, so the screen must not claim it was saved.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_apply_reports_save_failed_when_another_plugin_blanks_the_value(): void {
		wp_set_current_user( self::$editor_user_id );
		[ $post_id, $thumb_id ] = $this->create_post_with_featured_image( self::$editor_user_id, 'attached' );

		$blank = static function ( $meta_id, $object_id, $meta_key, $meta_value ) {
			if ( '_wp_attachment_image_alt' === $meta_key && '' !== $meta_value ) {
				update_post_meta( $object_id, '_wp_attachment_image_alt', '' );
			}
		};
		add_action( 'added_post_meta', $blank, 10, 4 );
		add_action( 'updated_post_meta', $blank, 10, 4 );

		$response = $this->rest_do(
			'POST',
			'/plume/v1/seo/apply',
			[
				'post_id'  => $post_id,
				'alt_text' => 'Overwritten by a hook',
			]
		);

		remove_action( 'added_post_meta', $blank, 10 );
		remove_action( 'updated_post_meta', $blank, 10 );

		$data = $response->get_data();
		$this->assertNotContains( 'alt_text', $data['updated'] );
		$this->assertSame( 'save_failed', ( (array) $data['skipped'] )['alt_text'] ?? null );
	}

	/**
	 * Verify that a real uploaded image gives a small JPEG copy and leaves no temp files.
	 *
	 * Runs the real image editor, so the temp file clean-up is checked against the
	 * extension change the editor makes on save.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_image_payload_makes_a_jpeg_copy_of_a_real_upload(): void {
		$thumb_id = self::factory()->attachment->create_upload_object( ABSPATH . 'wp-admin/images/w-logo-blue.png', 0 );
		$before   = glob( get_temp_dir() . 'plume-seo-alt*' );

		$payload = \Plume\Modules\Seo\SeoImagePayload::for_attachment( $thumb_id );

		$this->assertIsArray( $payload );
		$this->assertSame( 'image/jpeg', $payload['mime'] );
		$this->assertSame( 'image/jpeg', getimagesizefromstring( base64_decode( $payload['base64'] ) )['mime'] );
		$this->assertSame( $before, glob( get_temp_dir() . 'plume-seo-alt*' ), 'Temp files must be deleted.' );
	}

	/**
	 * Verify that hidden details in an upload, such as where it was taken, are not in the copy.
	 *
	 * Runs the real image editor: Imagick keeps these profiles in the smaller sizes.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_image_payload_carries_no_hidden_photo_details(): void {
		ob_start();
		imagejpeg( imagecreatetruecolor( 1200, 800 ) );
		$jpeg = (string) ob_get_clean();

		// EXIF, XMP and comment segments straight after the start of image marker.
		$hidden = '';
		foreach (
			[
				0xE1 => "Exif\0\0MM\x00\x2A\x00\x00\x00\x08\x00\x01\x01\x3B\x00\x02\x00\x00\x00\x0C\x00\x00\x00\x1A\x00\x00\x00\x00SECRETPLACE\0",
				0xFE => 'SECRETNOTE',
			] as $marker => $body
		) {
			$hidden .= "\xFF" . chr( $marker ) . pack( 'n', strlen( $body ) + 2 ) . $body;
		}
		$upload   = wp_upload_bits( 'plume-hidden-details.jpg', null, substr( $jpeg, 0, 2 ) . $hidden . substr( $jpeg, 2 ) );
		$thumb_id = self::factory()->attachment->create_upload_object( $upload['file'], 0 );

		$payload = \Plume\Modules\Seo\SeoImagePayload::for_attachment( $thumb_id );

		$this->assertIsArray( $payload );
		$sent = base64_decode( $payload['base64'] );
		$this->assertStringNotContainsString( 'SECRET', $sent );
		$this->assertSame( 'image/jpeg', getimagesizefromstring( $sent )['mime'] );
	}

	/**
	 * Verify that the copy stays a JPEG on a site that saves JPEGs as another format.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_image_payload_stays_a_jpeg_when_the_site_saves_jpegs_as_webp(): void {
		ob_start();
		imagejpeg( imagecreatetruecolor( 200, 150 ) ); // Too small for a medium size, so the editor makes the copy.
		$upload   = wp_upload_bits( 'plume-small.jpg', null, (string) ob_get_clean() );
		$thumb_id = self::factory()->attachment->create_upload_object( $upload['file'], 0 );
		$to_webp  = static fn( $formats ) => array_merge( (array) $formats, [ 'image/jpeg' => 'image/webp' ] );
		add_filter( 'image_editor_output_format', $to_webp );

		$payload = \Plume\Modules\Seo\SeoImagePayload::for_attachment( $thumb_id );

		remove_filter( 'image_editor_output_format', $to_webp );
		$this->assertIsArray( $payload );
		$this->assertSame( 'image/jpeg', getimagesizefromstring( base64_decode( $payload['base64'] ) )['mime'] );
	}

	/**
	 * Verify that Generate on the SEO screen sends the featured image with the SEO request.
	 *
	 * The default provider (Claude on the managed service) can see images, so the image
	 * goes with the one request and the alt text is marked as written from the image.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_generate_sends_the_featured_image_and_reports_the_alt_text_source(): void {
		wp_set_current_user( self::$editor_user_id );
		[ $post_id, $thumb_id ] = $this->create_post_with_featured_image( self::$editor_user_id, 'uploaded' );

		$this->mock_http_with_claude_fixture(
			[
				'content' => wp_json_encode(
					[
						'meta_title'     => 'Title',
						'og_description' => 'Description',
						'excerpt'        => 'Excerpt.',
						'alt_text'       => 'The WordPress logo in blue.',
					]
				),
				'usage'   => [
					'input_tokens'  => 600,
					'output_tokens' => 40,
				],
			]
		);

		$response = $this->rest_do( 'POST', '/plume/v1/seo/generate', [ 'post_id' => $post_id ] );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'image', $data['alt_text_source'] );
		$this->assertTrue( $data['has_featured_image'] );

		$body    = json_decode( $this->last_http_args['body'], true );
		$content = $body['messages'][0]['content'];
		$this->assertSame( 'image', $content[0]['type'] );
		$this->assertSame( 'image/jpeg', $content[0]['source']['media_type'] );
		$this->assertNotEmpty( $content[0]['source']['data'] );
		$this->assertLessThan( 1048576, strlen( $this->last_http_args['body'] ), 'The request must stay under the managed service limit.' );
	}

	/**
	 * A field name the plugin does not have is refused before any AI request.
	 *
	 * @return void
	 */
	public function test_generate_refuses_an_unknown_field(): void {
		wp_set_current_user( self::$editor_user_id );
		$post_id = self::factory()->post->create( [ 'post_author' => self::$editor_user_id ] );
		$this->mock_http_with_claude_fixture( [ 'content' => '{}' ] );

		$response = $this->rest_do(
			'POST',
			'/plume/v1/seo/generate',
			[
				'post_id' => $post_id,
				'field'   => 'post_title',
			]
		);

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		$this->assertNull( $this->last_http_args );
	}

	/**
	 * The apply reply holds each saved value as it was cleaned, for the screen to show.
	 *
	 * @return void
	 */
	public function test_apply_replies_with_the_cleaned_values(): void {
		wp_set_current_user( self::$editor_user_id );
		$post_id = self::factory()->post->create( [ 'post_author' => self::$editor_user_id ] );

		$response = $this->rest_do(
			'POST',
			'/plume/v1/seo/apply',
			[
				'post_id'    => $post_id,
				'meta_title' => 'A <b>bold</b> title',
			]
		);

		$this->assertSame( [ 'meta_title' => 'A bold title' ], (array) $response->get_data()['values'] );
	}
}

