<?php
/**
 * Tests for ContactForms plugin detection and form listing.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageKit;

use Plume\PageKit\ContactForms;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * ContactForms only surfaces forms whose plugin is active and whose post is published.
 */
class ContactFormsTest extends IntegrationTestCase {

	/**
	 * An ID of zero is rejected immediately.
	 *
	 * @return void
	 */
	public function test_plugin_of_returns_null_for_zero_id(): void {
		$this->assertNull( ContactForms::plugin_of( 0 ) );
	}

	/**
	 * A post ID that does not exist in the database is rejected.
	 *
	 * @return void
	 */
	public function test_plugin_of_returns_null_for_nonexistent_post(): void {
		$this->assertNull( ContactForms::plugin_of( 999999 ) );
	}

	/**
	 * A draft post is not a usable form, even if the type would match.
	 *
	 * @return void
	 */
	public function test_plugin_of_returns_null_for_draft_post(): void {
		$id = self::factory()->post->create( [ 'post_status' => 'draft' ] );
		$this->assertNull( ContactForms::plugin_of( $id ) );
	}

	/**
	 * A published post whose post_type is not a recognised form type is rejected.
	 *
	 * @return void
	 */
	public function test_plugin_of_returns_null_for_published_post_of_unrecognised_type(): void {
		$id = self::factory()->post->create( [ 'post_type' => 'post', 'post_status' => 'publish' ] );
		$this->assertNull( ContactForms::plugin_of( $id ) );
	}

	/**
	 * When neither CF7 nor WPForms is active, no forms are listed.
	 *
	 * @return void
	 */
	public function test_listed_returns_empty_array_when_no_form_plugin_is_active(): void {
		$this->assertSame( [], ContactForms::listed() );
	}

	/**
	 * shortcode() formats CF7 and WPForms shortcodes in the expected shapes.
	 *
	 * @return void
	 */
	public function test_shortcode_formats_cf7_and_wpforms(): void {
		$this->assertSame( '[contact-form-7 id="42"]', ContactForms::shortcode( 'cf7', 42 ) );
		$this->assertSame( '[wpforms id="7"]', ContactForms::shortcode( 'wpforms', 7 ) );
	}
}
