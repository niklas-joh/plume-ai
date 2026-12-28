<?php
/**
 * Tests for the link-resolution logic in PageLinks.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageMake;

use Plume\PageMake\PageLinks;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * PageLinks reports whether on-site links resolve, using only WordPress lookups.
 */
class PageLinksTest extends IntegrationTestCase {

	/**
	 * An external URL has a null `found` flag because it is not on this site.
	 *
	 * @return void
	 */
	public function test_external_link_has_null_found(): void {
		$content = '<a href="https://example.com/external">External</a>';
		$links   = PageLinks::in( $content );

		$this->assertCount( 1, $links );
		$this->assertNull( $links[0]['found'] );
	}

	/**
	 * The home URL with an empty path resolves because it is always reachable.
	 *
	 * @return void
	 */
	public function test_home_link_is_found(): void {
		$content = '<a href="' . \home_url( '/' ) . '">Home</a>';
		$links   = PageLinks::in( $content );

		$this->assertCount( 1, $links );
		$this->assertTrue( $links[0]['found'] );
	}

	/**
	 * A published page linked via ?page_id=N is found.
	 *
	 * @return void
	 */
	public function test_published_page_found_via_page_id_query(): void {
		$id      = self::factory()->post->create( [ 'post_type' => 'page', 'post_status' => 'publish' ] );
		$url     = \add_query_arg( 'page_id', $id, \home_url( '/' ) );
		$content = '<a href="' . \esc_attr( $url ) . '">Page</a>';
		$links   = PageLinks::in( $content );

		$this->assertTrue( $links[0]['found'] );
	}

	/**
	 * A draft page linked via ?page_id=N is not found.
	 *
	 * @return void
	 */
	public function test_draft_page_not_found_via_page_id_query(): void {
		$id      = self::factory()->post->create( [ 'post_type' => 'page', 'post_status' => 'draft' ] );
		$url     = \add_query_arg( 'page_id', $id, \home_url( '/' ) );
		$content = '<a href="' . \esc_attr( $url ) . '">Page</a>';
		$links   = PageLinks::in( $content );

		$this->assertFalse( $links[0]['found'] );
	}

	/**
	 * A ?page_id= query for a post that does not exist is not found.
	 *
	 * @return void
	 */
	public function test_nonexistent_page_id_not_found(): void {
		$url     = \add_query_arg( 'page_id', 999999, \home_url( '/' ) );
		$content = '<a href="' . \esc_attr( $url ) . '">Missing</a>';
		$links   = PageLinks::in( $content );

		$this->assertFalse( $links[0]['found'] );
	}

	/**
	 * own_paths() returns only the paths that belong to this site, stripped of slashes.
	 *
	 * @return void
	 */
	public function test_own_paths_excludes_external_links(): void {
		$internal = \home_url( '/about/' );
		$content  = '<a href="https://example.com/">External</a><a href="' . \esc_attr( $internal ) . '">About</a>';
		$paths    = PageLinks::own_paths( $content );

		$this->assertCount( 1, $paths );
		$this->assertSame( 'about', $paths[0] );
	}

	/**
	 * The anchor's visible words are captured alongside the URL and found flag.
	 *
	 * @return void
	 */
	public function test_link_words_are_captured(): void {
		$content = '<a href="' . \home_url( '/' ) . '">Go home</a>';
		$links   = PageLinks::in( $content );

		$this->assertSame( 'Go home', $links[0]['words'] );
	}

	/**
	 * Markup with no anchors produces an empty list.
	 *
	 * @return void
	 */
	public function test_no_links_returns_empty(): void {
		$links = PageLinks::in( '<p>No links here.</p>' );

		$this->assertCount( 0, $links );
	}

	/**
	 * A path that starts with two slashes would read as another site without its host.
	 *
	 * @return void
	 */
	public function test_an_address_of_this_site_with_a_double_slash_is_kept_in_full(): void {
		$url = \home_url( '/' ) . '/about/';

		$this->assertSame( $url, PageLinks::kept_address( $url ) );
	}
}
