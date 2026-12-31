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
use Plume\PageMake\NewVersion;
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
		foreach ( [ 'clear', 'mosaic' ] as $look ) {
			$kit = SectionKit::for_look( $look );
			preg_match( '#has-[a-z0-9-]+-background-color|background-color:\#[0-9a-f]+#i', $kit->section( $text ), $tint );
			$this->assertNotEmpty( $tint, $look );
			// What the form sits in: its section, and any column around it alone.
			preg_match_all( '#<div class="wp-block-(?:group|column)[^>]*>#', strstr( (string) $kit->section( $form ), '[contact-form-7', true ), $around );
			$this->assertNotEmpty( $around[0], $look );
			foreach ( [ $around[0][0], end( $around[0] ) ] as $box ) {
				$this->assertStringNotContainsString( 'has-background', $box, $look );
			}
		}
	}

	public function test_a_form_is_found_by_its_number_or_by_the_letters_contact_form_7_writes(): void {
		if ( ! defined( 'WPCF7_VERSION' ) ) {
			define( 'WPCF7_VERSION', 'test' );
		}
		// Stands for Contact Form 7's own look-up; every test sets what it finds.
		if ( ! function_exists( 'wpcf7_get_contact_form_by_hash' ) ) {
			eval( 'function wpcf7_get_contact_form_by_hash( $hash ) { $id = $GLOBALS["plume_test_cf7_hashes"][ $hash ] ?? null; return null === $id ? null : new class( $id ) { public function __construct( private int $id ) {} public function id(): int { return $this->id; } }; }' );
		}
		$first                            = self::factory()->post->create( [ 'post_type' => 'wpcf7_contact_form' ] );
		$second                           = self::factory()->post->create( [ 'post_type' => 'wpcf7_contact_form' ] );
		$GLOBALS['plume_test_cf7_hashes'] = [ 'a1b2c3d' => $second ];

		$words = NewVersion::read(
			"<!-- wp:contact-form-7/contact-form-selector {\"id\":{$second}} -->\n<div>[contact-form-7 id=\"a1b2c3d\" title=\"Say [hello]\"]</div>\n<!-- /wp:contact-form-7/contact-form-selector -->\n\n<!-- wp:shortcode -->\n[contact-form-7 id=\"{$first}\"]\n<!-- /wp:shortcode -->"
		);
		unset( $GLOBALS['plume_test_cf7_hashes'] );

		$this->assertSame( "[form {$second}]\n[form {$first}]", $words['words'] );
		$this->assertSame( [ $second, $first ], $words['forms'] );
		$this->assertFalse( $words['cut'] );
	}

	public function test_a_wpforms_form_is_found_in_its_shortcode_and_its_block(): void {
		// Stands for WPForms being active. There is no undefining it.
		if ( ! function_exists( 'wpforms' ) ) {
			eval( 'function wpforms() {}' );
		}
		$id = self::factory()->post->create( [ 'post_type' => 'wpforms' ] );

		foreach ( [ "[wpforms id=\"{$id}\"]", "<!-- wp:wpforms/form-selector {\"formId\":\"{$id}\"} /-->" ] as $content ) {
			$this->assertSame( "[form {$id}]", NewVersion::words( $content ), $content );
		}
	}

	public function test_a_form_inside_another_shortcode_or_that_is_gone_is_not_named(): void {
		if ( ! defined( 'WPCF7_VERSION' ) ) {
			define( 'WPCF7_VERSION', 'test' );
		}
		add_shortcode( 'members', '__return_empty_string' );
		$id = self::factory()->post->create( [ 'post_type' => 'wpcf7_contact_form' ] );

		$read = NewVersion::read( "<p>[members][contact-form-7 id=\"{$id}\"][/members]</p><p>[contact-form-7 id=\"999999\"]</p>" );
		remove_shortcode( 'members' );

		$this->assertSame( '', $read['words'] );
		$this->assertSame( [], $read['forms'] );
		$this->assertTrue( $read['cut'] );
	}

	public function test_the_forms_of_a_page_are_named_before_the_newest_ones(): void {
		if ( ! defined( 'WPCF7_VERSION' ) ) {
			define( 'WPCF7_VERSION', 'test' );
		}
		$old = self::factory()->post->create(
			[
				'post_type'  => 'wpcf7_contact_form',
				'post_title' => 'The old one',
				'post_date'  => '2001-01-01 00:00:00',
			]
		);
		self::factory()->post->create_many( 6, [ 'post_type' => 'wpcf7_contact_form' ] );

		$forms = ContactForms::for_model( [ $old ] );

		$this->assertSame(
			[
				'id'   => $old,
				'name' => 'The old one',
			],
			$forms[0]
		);
		$this->assertCount( 6, $forms );
	}
}
