<?php
/**
 * The locale to language name map, including the cleaning of core's values.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Voice;

use PHPUnit\Framework\TestCase;
use Plume\Voice\LanguageNames;

/**
 * LanguageNames::for_locale() names a locale's language, or says nothing.
 */
class LanguageNamesTest extends TestCase {

	/**
	 * Locales whose language has a name.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function named_locales(): array {
		return [
			'full locale'              => [ 'de_DE', 'German' ],
			'region core would lose'   => [ 'pt_BR', 'Brazilian Portuguese' ],
			'the other Portuguese'     => [ 'pt_PT', 'Portuguese' ],
			'British English'          => [ 'en_GB', 'British English' ],
			'American English'         => [ 'en_US', 'American English' ],
			'traditional Chinese'      => [ 'zh_TW', 'Traditional Chinese' ],
			'semicolon cut, Catalan'   => [ 'ca', 'Catalan' ],
			'semicolon cut, Spanish'   => [ 'es', 'Spanish' ],
			'hand-corrected Bokmal'    => [ 'nb', 'Norwegian Bokmål' ],
			'hand-corrected Greek'     => [ 'el', 'Greek' ],
			'unknown region, bare tag' => [ 'es_VE', 'Spanish' ],
			'variant ignored'          => [ 'pt_PT_ao90', 'Portuguese' ],
			'separator normalised'     => [ 'de-DE', 'German' ],
			'case normalised'          => [ 'DE_de', 'German' ],
		];
	}

	/**
	 * @dataProvider named_locales
	 * @param string $locale Locale code.
	 * @param string $name   Expected language name.
	 */
	public function test_a_known_locale_is_named( string $locale, string $name ): void {
		$this->assertSame( $name, LanguageNames::for_locale( $locale ) );
	}

	public function test_the_formality_variants_name_the_form_of_address(): void {
		$this->assertSame( 'German, using the formal form of address', LanguageNames::for_locale( 'de_DE_formal' ) );
		$this->assertSame( 'Swiss German, using the informal form of address', LanguageNames::for_locale( 'de_CH_informal' ) );
	}

	/**
	 * Codes with no name at all.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function unnamed_codes(): array {
		return [
			// A three-letter WordPress locale: core's two-letter array has no entry.
			'three-letter locale' => [ 'ckb' ],
			'not a locale at all' => [ 'not a locale at all' ],
			'empty'               => [ '' ],
		];
	}

	/**
	 * @dataProvider unnamed_codes
	 * @param string $code Code with no name.
	 */
	public function test_an_unknown_code_is_not_named( string $code ): void {
		$this->assertSame( '', LanguageNames::for_locale( $code ) );
	}

	public function test_normalise_rebuilds_the_canonical_form_or_says_it_is_not_a_locale(): void {
		$this->assertSame( 'de_DE', LanguageNames::normalise( 'de-DE' ) );
		$this->assertSame( 'de_DE', LanguageNames::normalise( ' DE_de ' ) );
		$this->assertSame( 'de_DE_formal', LanguageNames::normalise( 'de-DE-FORMAL' ) );
		$this->assertSame( 'de_formal', LanguageNames::normalise( 'de-FORMAL' ) );
		$this->assertSame( 'ckb', LanguageNames::normalise( 'ckb' ) );
		$this->assertSame( '', LanguageNames::normalise( 'not a locale at all' ) );
	}
}
