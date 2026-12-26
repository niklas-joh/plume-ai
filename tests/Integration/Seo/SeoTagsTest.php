<?php
/**
 * What a visitor sees of saved SEO details on a site with no SEO plugin.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Seo;

use Plume\Modules\Seo\SeoModule;
use Plume\Modules\Seo\SeoTags;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * A saved title and description reach the public page, escaped, and can be turned off.
 */
class SeoTagsTest extends IntegrationTestCase {

	/**
	 * A published post with a title and description saved through Plume.
	 *
	 * @param array<string,string> $post Post fields.
	 * @return int Post ID.
	 */
	private function post_with_details( array $post = [] ): int {
		wp_set_current_user( self::$editor_user_id );
		$post_id = self::factory()->post->create( $post + [ 'post_author' => self::$editor_user_id ] );
		SeoModule::apply_for_post(
			$post_id,
			[
				'meta_title'     => 'Tea & "cake" <script>x</script>',
				'og_description' => 'Fresh "daily" & <b>local</b>',
			]
		);
		wp_set_current_user( 0 );

		return $post_id;
	}

	/**
	 * The description tag printed for the page being viewed.
	 *
	 * @return string
	 */
	private function description_tag(): string {
		ob_start();
		SeoTags::print_description();

		return (string) ob_get_clean();
	}

	/**
	 * Both values show on the post's own page, with no markup getting through.
	 *
	 * @return void
	 */
	public function test_the_page_shows_the_saved_title_and_description(): void {
		$this->go_to( get_permalink( $this->post_with_details() ) );

		$this->assertNotFalse( has_action( 'wp_head', [ SeoTags::class, 'print_description' ] ) );
		$this->assertSame( 'Tea &amp; &quot;cake&quot; &lt;script&gt;x&lt;/script&gt;', wp_get_document_title() );
		$this->assertSame(
			'<meta name="description" content="Fresh &quot;daily&quot; &amp; &lt;b&gt;local&lt;/b&gt;" />' . "\n",
			$this->description_tag()
		);
	}

	/**
	 * A list of posts is not the post, so nothing is added there.
	 *
	 * @return void
	 */
	public function test_nothing_is_added_to_other_pages(): void {
		$this->post_with_details();
		$this->go_to( home_url( '/' ) );

		$this->assertStringNotContainsString( 'cake', wp_get_document_title() );
		$this->assertSame( '', $this->description_tag() );
	}

	/**
	 * A password protected post gives nothing away before the password.
	 *
	 * @return void
	 */
	public function test_nothing_is_added_to_a_password_protected_post(): void {
		$this->go_to( get_permalink( $this->post_with_details( [ 'post_password' => 'secret' ] ) ) );

		$this->assertStringNotContainsString( 'cake', wp_get_document_title() );
		$this->assertSame( '', $this->description_tag() );
	}

	/**
	 * A site or theme can turn the printing off.
	 *
	 * @return void
	 */
	public function test_the_filter_turns_it_off(): void {
		$this->go_to( get_permalink( $this->post_with_details() ) );
		add_filter( 'plume_print_seo_tags', '__return_false' );

		$this->assertStringNotContainsString( 'cake', wp_get_document_title() );
		$this->assertSame( '', $this->description_tag() );
	}
}
