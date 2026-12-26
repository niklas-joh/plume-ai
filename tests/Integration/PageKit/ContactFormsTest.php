<?php
/**
 * Tests for ContactForms plugin detection and form listing.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\PageKit;

use Plume\Modules\Chat\SiteBrief;
use Plume\PageKit\ContactForms;
use Plume\PageKit\SectionKit;
use Plume\PageKit\SectionList;
use Plume\PageMake\PageMaker;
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

	/**
	 * A published form of an active plugin is named to the model and drawn in every look, and its
	 * section is left out once the form has gone.
	 *
	 * @return void
	 */
	public function test_a_published_form_is_offered_and_drawn_until_it_goes(): void {
		// There is no undefining it: from here on the process has Contact Form 7, but no forms of it.
		if ( ! defined( 'WPCF7_VERSION' ) ) {
			define( 'WPCF7_VERSION', 'test' );
		}
		wp_set_current_user( self::$editor_user_id );
		$id      = self::factory()->post->create(
			[
				'post_type'  => 'wpcf7_contact_form',
				'post_title' => 'Say hello',
			]
		);
		$section = [
			'type'  => 'form',
			'tone'  => 'plain',
			'title' => 'Write to us',
			'form'  => $id,
		];

		$this->assertStringContainsString( "Contact forms: {$id} Say hello.", SiteBrief::content() );
		foreach ( SectionKit::LOOKS as $look ) {
			$this->assertStringContainsString( "[contact-form-7 id=\"{$id}\"]", SectionKit::for_look( $look )->section( $section ), $look );
		}

		wp_trash_post( $id );
		$this->assertWPError( SectionList::check_section( $section ) );
		[ $kept, $notes ] = PageMaker::still_usable( [ $section ] );
		$this->assertSame( [], $kept );
		$this->assertCount( 1, $notes );
	}

	/**
	 * Themes style form fields for the page's background, so a form is never drawn on a tint.
	 *
	 * @return void
	 */
	public function test_a_form_is_never_drawn_on_a_tint(): void {
		if ( ! defined( 'WPCF7_VERSION' ) ) {
			define( 'WPCF7_VERSION', 'test' );
		}
		$form = [
			'type'  => 'form',
			'tone'  => 'soft',
			'title' => 'Write to us',
			'form'  => self::factory()->post->create( [ 'post_type' => 'wpcf7_contact_form' ] ),
		];
		$text = [
			'type'  => 'text',
			'tone'  => 'soft',
			'title' => 'Visit',
			'text'  => 'Mill Lane.',
		];

		// The two looks that tint a soft section.
		foreach ( [ 'clear', 'bold' ] as $look ) {
			$kit = SectionKit::for_look( $look );
			preg_match( '#has-[a-z0-9-]+-background-color|background-color:\#[0-9a-f]+#i', $kit->section( $text ), $tint );
			$this->assertNotEmpty( $tint, $look );
			$this->assertStringNotContainsString( $tint[0], $kit->section( $form ), $look );
		}
	}
}
