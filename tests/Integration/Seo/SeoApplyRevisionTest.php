<?php
/**
 * What applying SEO values leaves to go back to.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Seo;

use Plume\Modules\Seo\SeoModule;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Applying an excerpt never loses the one the person had.
 */
class SeoApplyRevisionTest extends IntegrationTestCase {

	/**
	 * A post that has never been edited has no revision yet, so one is saved before the excerpt changes.
	 *
	 * @return void
	 */
	public function test_the_old_excerpt_is_kept_in_a_revision(): void {
		wp_set_current_user( self::$editor_user_id );
		$post_id = self::factory()->post->create(
			[
				'post_author'  => self::$editor_user_id,
				'post_excerpt' => 'The excerpt I wrote.',
			]
		);

		SeoModule::apply_for_post( $post_id, [ 'excerpt' => 'A new excerpt.' ] );

		$this->assertContains( 'The excerpt I wrote.', wp_list_pluck( wp_get_post_revisions( $post_id ), 'post_excerpt' ) );
	}
}
