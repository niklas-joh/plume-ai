<?php
/**
 * Integration tests for what reaches the database when Plume saves a post.
 *
 * @package Plume\Tests\Integration\Tools
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Tools;

use Plume\Modules\Seo\SeoModule;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\PostWriter;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolRegistry;

/**
 * Core unslashes what the post and meta functions receive, so only a real save proves that
 * backslashes survive.
 *
 * @since NEXT_VERSION
 */
class SaveFidelityTest extends IntegrationTestCase {

	/** A Windows path and a regular expression, one backslash each. */
	private const TEXT = 'C:\new\test and /\d+\.\d+/';

	/** Block markup with backslashes in the body and an escape in the block settings. */
	private const BLOCKS = '<!-- wp:code {"metadata":{"name":"A \u002d\u002d B"}} -->' . "\n"
		. '<pre class="wp-block-code"><code>C:\new\test and /\d+\.\d+/</code></pre>' . "\n"
		. '<!-- /wp:code -->';

	/**
	 * Act as the shared editor, who may write posts.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function setUp(): void {
		parent::setUp();
		wp_set_current_user( self::$editor_user_id );
	}

	/**
	 * A new post and a later rewrite keep every backslash.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_creating_and_updating_a_post_keeps_backslashes(): void {
		$writer = new PostWriter( new ToolRegistry() );

		$created = $writer->create(
			[
				'title'       => self::TEXT,
				'content'     => self::BLOCKS,
				'meta_fields' => [ 'sku' => self::TEXT ],
			],
			self::$editor_user_id
		);

		$this->assertArrayNotHasKey( 'error', $created );
		$post = get_post( $created['post_id'] );
		$this->assertSame( self::TEXT, $post->post_title );
		$this->assertSame( self::BLOCKS, $post->post_content );
		$this->assertSame( self::TEXT, get_post_meta( $post->ID, 'sku', true ) );

		$updated = $writer->update(
			[
				'post_id'     => $post->ID,
				'title'       => 'Again ' . self::TEXT,
				'content'     => self::BLOCKS . "\n\n" . self::BLOCKS,
				'meta_fields' => [ 'sku' => 'Again ' . self::TEXT ],
			],
			self::$editor_user_id
		);

		$this->assertArrayNotHasKey( 'error', $updated );
		clean_post_cache( $post->ID );
		$this->assertSame( 'Again ' . self::TEXT, get_post( $post->ID )->post_title );
		$this->assertSame( self::BLOCKS . "\n\n" . self::BLOCKS, get_post( $post->ID )->post_content );
		$this->assertSame( 'Again ' . self::TEXT, get_post_meta( $post->ID, 'sku', true ) );
	}

	/**
	 * SEO fields and the image's alt text keep every backslash, and report as saved.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_saving_seo_details_keeps_backslashes(): void {
		$post_id  = self::factory()->post->create( [ 'post_author' => self::$editor_user_id ] );
		$image_id = self::factory()->attachment->create_object(
			'backslash.png',
			$post_id,
			[
				'post_mime_type' => 'image/png',
				'post_type'      => 'attachment',
				'post_author'    => self::$editor_user_id,
			]
		);
		update_post_meta( $post_id, '_thumbnail_id', $image_id );

		$result = SeoModule::apply_for_post(
			$post_id,
			[
				'excerpt'    => self::TEXT,
				'meta_title' => self::TEXT,
				'alt_text'   => self::TEXT,
			],
			self::$editor_user_id
		);

		$this->assertSame( [ 'excerpt', 'meta_title', 'alt_text' ], $result['updated'] );
		$this->assertSame( self::TEXT, get_post( $post_id )->post_excerpt );
		$this->assertSame( self::TEXT, get_post_meta( $post_id, 'rank_math_title', true ) );
		$this->assertSame( self::TEXT, get_post_meta( $image_id, '_wp_attachment_image_alt', true ) );
	}

	/**
	 * A type the site has not ticked cannot be changed, even by an administrator.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_post_type_that_is_not_allowed_cannot_be_changed(): void {
		$admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $admin );
		$block_id = self::factory()->post->create(
			[
				'post_type'    => 'wp_block',
				'post_title'   => 'Pattern',
				'post_content' => 'Original',
			]
		);
		$registry = new ToolRegistry();

		$planned = ( new ToolExecutor( $registry ) )->execute(
			'plan_update',
			[
				'post_id'      => $block_id,
				'changes'      => 'Rewrite it',
				'base_version' => substr( ToolExecutor::post_version( get_post( $block_id ) ), 0, ToolExecutor::READ_VERSION_LENGTH ),
				'content'      => 'Replaced',
			],
			$admin
		);
		$written = ( new PostWriter( $registry ) )->update(
			[
				'post_id' => $block_id,
				'content' => 'Replaced',
			],
			$admin
		);

		$this->assertSame( [ 'error' => 'Post type not permitted. It can be allowed in Plume Settings, under What Plume can work on.' ], $planned );
		$this->assertSame( [ 'error' => 'Post type not permitted. It can be allowed in Plume Settings, under What Plume can work on.' ], $written );
		$this->assertSame( 'Original', get_post( $block_id )->post_content );
	}
}
