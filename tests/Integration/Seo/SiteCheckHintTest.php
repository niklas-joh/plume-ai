<?php
/**
 * Integration tests for the SEO screen's line about Plume Pro's site check.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Seo;

use Plume\Modules\Seo\SeoModule;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Who is shown the line, and that closing it lasts.
 *
 * @since NEXT_VERSION
 */
class SiteCheckHintTest extends IntegrationTestCase {

	/**
	 * Start every test as an administrator of a site open to search engines.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		update_option( 'blog_public', '1' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	/**
	 * The line leads to the plans, and is gone for that person once closed.
	 *
	 * @return void
	 */
	public function test_an_administrator_sees_the_line_until_closing_it(): void {
		$this->assertStringEndsWith( '#plume-plan', SeoModule::site_check_hint() );

		$this->assertSame( 200, $this->close()->get_status() );

		$this->assertSame( '', SeoModule::site_check_hint() );
	}

	/**
	 * Only somebody who manages the site is told about Plume Pro.
	 *
	 * @return void
	 */
	public function test_an_editor_is_shown_nothing(): void {
		wp_set_current_user( self::$editor_user_id );

		$this->assertSame( '', SeoModule::site_check_hint() );
		$this->assertSame( 403, $this->close()->get_status() );
	}

	/**
	 * Somebody who already has Plume Pro is not offered it.
	 *
	 * @return void
	 */
	public function test_a_site_with_plume_pro_is_shown_nothing(): void {
		add_filter( 'plume_licence_account_url', static fn(): string => admin_url( 'admin.php?page=plume-pro-account' ) );

		$this->assertSame( '', SeoModule::site_check_hint() );
	}

	/**
	 * The site check lists no page of a site hidden from search engines.
	 *
	 * @return void
	 */
	public function test_a_site_hidden_from_search_engines_is_shown_nothing(): void {
		update_option( 'blog_public', '0' );

		$this->assertSame( '', SeoModule::site_check_hint() );
	}

	/**
	 * Nor of a site whose only SEO plugin Plume cannot write to.
	 *
	 * @return void
	 */
	public function test_a_site_with_an_seo_plugin_plume_cannot_write_to_is_shown_nothing(): void {
		add_filter( 'jetpack_seo_conflicting_plugin', '__return_true' );

		$this->assertSame( '', SeoModule::site_check_hint() );
	}

	/**
	 * Remove the conflicting-plugin filter so it does not leak into subsequent tests.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_filter( 'jetpack_seo_conflicting_plugin', '__return_true' );
		parent::tear_down();
	}

	/**
	 * Close the line.
	 *
	 * @return \WP_REST_Response
	 */
	private function close(): \WP_REST_Response {
		return rest_do_request( new \WP_REST_Request( 'POST', '/plume/v1/seo/site-check-hint' ) );
	}
}
