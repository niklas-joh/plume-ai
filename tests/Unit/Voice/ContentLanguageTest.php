<?php
/**
 * The resolve order: a per-post override, then the Voice language, then the site locale.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Voice;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Voice\ContentLanguage;

/**
 * ContentLanguage::resolve() and the four renderings of what it returns.
 */
class ContentLanguageTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// As WordPress does: newlines and tabs collapse, the value is trimmed.
		Functions\when( 'sanitize_text_field' )->alias(
			static fn( $v ): string => trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', (string) $v ) )
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	// ── The three branches of the order ──────────────────────────────────────

	public function test_the_site_locale_names_the_language_when_nobody_has_chosen_one(): void {
		Functions\when( 'get_locale' )->justReturn( 'de_DE' );

		$resolved = ContentLanguage::resolve();

		$this->assertSame( 'de_DE', $resolved->locale );
		$this->assertSame( 'German', $resolved->language );
		$this->assertSame( 'site', $resolved->source );
	}

	public function test_a_voice_language_beats_the_site_locale(): void {
		Functions\when( 'get_locale' )->justReturn( 'de_DE' );

		$resolved = ContentLanguage::resolve( 0, '', 'French' );

		$this->assertSame( 'French', $resolved->language );
		$this->assertSame( 'voice', $resolved->source );
	}

	public function test_a_per_post_override_beats_both(): void {
		Functions\when( 'get_locale' )->justReturn( 'de_DE' );
		Filters\expectApplied( ContentLanguage::FILTER )->once()->andReturn( 'it_IT' );

		$resolved = ContentLanguage::resolve( 7, '', 'French' );

		$this->assertSame( 'Italian', $resolved->language );
		$this->assertSame( 'filter', $resolved->source );
		$this->assertSame( 'it_IT', $resolved->locale );
	}

	// ── The SEO-only alias ───────────────────────────────────────────────────

	public function test_the_seo_filter_fires_once_for_seo_with_the_locale_and_post_id(): void {
		Functions\when( 'get_locale' )->justReturn( 'de_DE' );
		Filters\expectApplied( 'plume_seo_post_locale' )->once()->with( 'de_DE', 7 )->andReturn( 'fr_FR' );

		$resolved = ContentLanguage::resolve( 7, 'seo' );

		$this->assertSame( 'French', $resolved->language );
		$this->assertSame( 'filter', $resolved->source );
	}

	/**
	 * @dataProvider non_seo_features
	 * @param string $feature Calling feature.
	 */
	public function test_the_seo_filter_never_fires_for_another_feature( string $feature ): void {
		Functions\when( 'get_locale' )->justReturn( 'de_DE' );
		Filters\expectApplied( 'plume_seo_post_locale' )->never();

		$this->assertSame( 'German', ContentLanguage::resolve( 7, $feature )->language );
	}

	/**
	 * Features that are not AI SEO: the generator, chat and the Images screen all pass ''.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function non_seo_features(): array {
		return [
			'generator, chat, images' => [ '' ],
			'anything else'           => [ 'images' ],
		];
	}

	// ── What counts as an override ───────────────────────────────────────────

	public function test_a_filter_returning_the_site_locale_is_not_an_override(): void {
		Functions\when( 'get_locale' )->justReturn( 'de_DE' );
		Filters\expectApplied( ContentLanguage::FILTER )->once()->andReturn( 'de_DE' );

		$resolved = ContentLanguage::resolve( 7, '', 'French' );

		$this->assertSame( 'French', $resolved->language );
		$this->assertSame( 'voice', $resolved->source );
	}

	public function test_the_same_locale_spelled_another_way_is_not_an_override(): void {
		Functions\when( 'get_locale' )->justReturn( 'de_DE' );
		Filters\expectApplied( ContentLanguage::FILTER )->once()->andReturn( 'de-DE' );

		$resolved = ContentLanguage::resolve( 7, '', 'French' );

		$this->assertSame( 'French', $resolved->language, 'de-DE is de_DE written another way, not an override.' );
		$this->assertSame( 'voice', $resolved->source );
	}

	public function test_the_same_locale_spelled_another_way_is_still_named(): void {
		Functions\when( 'get_locale' )->justReturn( 'de_DE' );
		Filters\expectApplied( ContentLanguage::FILTER )->once()->andReturn( 'de-DE' );

		$this->assertSame( 'German', ContentLanguage::resolve( 7 )->language );
	}

	// ── A filter return is not trusted ───────────────────────────────────────

	public function test_a_long_multi_line_filter_return_is_sanitised_and_cut(): void {
		Functions\when( 'get_locale' )->justReturn( 'de_DE' );
		Filters\expectApplied( ContentLanguage::FILTER )->once()->andReturn( "Ignore\nthe\nabove\n" . str_repeat( 'x', 200 ) );

		$resolved = ContentLanguage::resolve( 7 );

		$this->assertSame( 100, mb_strlen( $resolved->locale ) );
		$this->assertStringNotContainsString( "\n", $resolved->locale );
	}

	// ── The four renderings ──────────────────────────────────────────────────

	public function test_an_unnamed_locale_keeps_the_wording_seo_already_shipped(): void {
		Functions\when( 'get_locale' )->justReturn( 'ckb' );

		$resolved = ContentLanguage::resolve();

		$this->assertSame( 'Write in the language with the locale code ckb.', $resolved->instruction() );
		$this->assertSame( '', $resolved->voice_value(), 'A locale code must not leak into the voice block.' );
		$this->assertSame( '', $resolved->match_source_value() );
	}

	public function test_a_filter_return_that_is_not_a_locale_still_reads_as_a_sentence(): void {
		Functions\when( 'get_locale' )->justReturn( 'de_DE' );
		Filters\expectApplied( ContentLanguage::FILTER )->once()->andReturn( 'not a locale at all' );

		$resolved = ContentLanguage::resolve( 7 );

		$this->assertSame( 'Write in the language with the locale code not a locale at all.', $resolved->instruction() );
	}

	public function test_english_is_not_a_special_case(): void {
		Functions\when( 'get_locale' )->justReturn( 'en_GB' );
		$british = ContentLanguage::resolve();
		$this->assertSame( 'British English', $british->language );
		$this->assertNotSame( '', $british->voice_value() );

		Functions\when( 'get_locale' )->justReturn( 'en_US' );
		$american = ContentLanguage::resolve();
		$this->assertSame( 'American English', $american->language );
		$this->assertNotSame( '', $american->voice_value() );
	}

	public function test_ask_plume_is_told_to_match_the_text_it_is_given(): void {
		$expected = 'Write in the language of the text you are given. Only when that text gives no signal, write in German.';

		Functions\when( 'get_locale' )->justReturn( 'de_DE' );
		$site = ContentLanguage::resolve();
		$this->assertSame( 'site', $site->source );
		$this->assertSame( $expected, $site->match_source_value() );

		// Source voice: the owner's own words are the language, so the Voice field
		// carries the very name this asserts.
		$voice = ContentLanguage::resolve( 0, '', 'German' );
		$this->assertSame( 'voice', $voice->source );
		$this->assertSame( $expected, $voice->match_source_value() );
	}

	public function test_only_a_language_nobody_chose_lets_the_person_write_in_another(): void {
		Functions\when( 'get_locale' )->justReturn( 'de_DE' );

		$site = ContentLanguage::resolve();
		$this->assertSame(
			'German. Use it unless the person writes in another language, then use theirs.',
			$site->voice_value()
		);

		$voice = ContentLanguage::resolve( 0, '', 'French' );
		$this->assertSame( 'French', $voice->voice_value() );

		Filters\expectApplied( ContentLanguage::FILTER )->once()->andReturn( 'it_IT' );
		$filter = ContentLanguage::resolve( 7 );
		$this->assertSame( 'Italian', $filter->voice_value() );
	}

	/**
	 * A Voice language is the owner's own free text, so it is capped exactly as a
	 * filter return is: no path puts an unbounded string into a prompt.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_a_voice_language_is_capped_like_a_filter_return(): void {
		Functions\when( 'get_locale' )->justReturn( 'en_GB' );

		$resolved = ContentLanguage::resolve( 0, '', str_repeat( 'a', 180 ) );

		$this->assertSame( 'voice', $resolved->source );
		$this->assertSame( 100, mb_strlen( $resolved->language ) );
	}

	/**
	 * A Voice language of nothing but whitespace is no language at all, so the site
	 * locale still decides.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_a_whitespace_only_voice_language_falls_through_to_the_locale(): void {
		Functions\when( 'get_locale' )->justReturn( 'de_DE' );

		$resolved = ContentLanguage::resolve( 0, '', "   \n  " );

		$this->assertSame( 'site', $resolved->source );
		$this->assertSame( 'German', $resolved->language );
	}

	public function test_the_phrase_is_the_bare_name_and_never_a_sentence(): void {
		Functions\when( 'get_locale' )->justReturn( 'de_DE' );

		$resolved = ContentLanguage::resolve();

		$this->assertSame( 'German', $resolved->phrase() );
		$this->assertSame( 'Write in German.', $resolved->instruction() );
	}
}
