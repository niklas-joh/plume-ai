<?php
/**
 * Maps a WordPress locale to the English name of its language.
 *
 * The subtag map is seeded from WordPress core's `$lang_codes` array in
 * `format_code_lang()` (`wp-admin/includes/ms.php`), copied on 16 December 2026.
 * Core is GPL-2.0-or-later, the same licence as this plugin. That function itself
 * cannot be called from a REST or front-end request: its file is an admin include,
 * it truncates every code to two characters, and it runs its array through a
 * third-party filter, so the data is copied rather than the call reused.
 *
 * The copied values are cleaned once, here in the committed constant, never at
 * runtime: each value is cut at the first semicolon (`Dutch; Flemish` becomes
 * `Dutch`), and the eight comma or parenthesis forms left after that cut are
 * corrected by hand, namely `el` to `Greek` (from `Greek, Modern`), `nb` to
 * `Norwegian Bokmål`, `oc` to `Occitan`, `st` to `Southern Sotho`, `nr` to
 * `South Ndebele`, `nd` to `North Ndebele`, `ia` to `Interlingua` and `to` to
 * `Tongan`. Core's `es` (`Spanish; Castilian`) and `nn`
 * (`Norwegian Nynorsk; Nynorsk, Norwegian`) come out clean from the semicolon cut
 * alone and need no hand correction. No other comma or parenthesis form remains.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Voice;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns a locale code such as `de_DE` into an English language name such as `German`.
 *
 * @since NEXT_VERSION
 */
final class LanguageNames {

	/**
	 * Language subtag to English language name, from core's `$lang_codes` (185 entries).
	 *
	 * @since NEXT_VERSION
	 * @var array<string,string>
	 */
	private const LANGUAGES = [
		'aa' => 'Afar',
		'ab' => 'Abkhazian',
		'af' => 'Afrikaans',
		'ak' => 'Akan',
		'sq' => 'Albanian',
		'am' => 'Amharic',
		'ar' => 'Arabic',
		'an' => 'Aragonese',
		'hy' => 'Armenian',
		'as' => 'Assamese',
		'av' => 'Avaric',
		'ae' => 'Avestan',
		'ay' => 'Aymara',
		'az' => 'Azerbaijani',
		'ba' => 'Bashkir',
		'bm' => 'Bambara',
		'eu' => 'Basque',
		'be' => 'Belarusian',
		'bn' => 'Bengali',
		'bh' => 'Bihari',
		'bi' => 'Bislama',
		'bs' => 'Bosnian',
		'br' => 'Breton',
		'bg' => 'Bulgarian',
		'my' => 'Burmese',
		'ca' => 'Catalan',
		'ch' => 'Chamorro',
		'ce' => 'Chechen',
		'zh' => 'Chinese',
		'cu' => 'Church Slavic',
		'cv' => 'Chuvash',
		'kw' => 'Cornish',
		'co' => 'Corsican',
		'cr' => 'Cree',
		'cs' => 'Czech',
		'da' => 'Danish',
		'dv' => 'Divehi',
		'nl' => 'Dutch',
		'dz' => 'Dzongkha',
		'en' => 'English',
		'eo' => 'Esperanto',
		'et' => 'Estonian',
		'ee' => 'Ewe',
		'fo' => 'Faroese',
		'fj' => 'Fijjian',
		'fi' => 'Finnish',
		'fr' => 'French',
		'fy' => 'Western Frisian',
		'ff' => 'Fulah',
		'ka' => 'Georgian',
		'de' => 'German',
		'gd' => 'Gaelic',
		'ga' => 'Irish',
		'gl' => 'Galician',
		'gv' => 'Manx',
		'el' => 'Greek',
		'gn' => 'Guarani',
		'gu' => 'Gujarati',
		'ht' => 'Haitian',
		'ha' => 'Hausa',
		'he' => 'Hebrew',
		'hz' => 'Herero',
		'hi' => 'Hindi',
		'ho' => 'Hiri Motu',
		'hu' => 'Hungarian',
		'ig' => 'Igbo',
		'is' => 'Icelandic',
		'io' => 'Ido',
		'ii' => 'Sichuan Yi',
		'iu' => 'Inuktitut',
		'ie' => 'Interlingue',
		'ia' => 'Interlingua',
		'id' => 'Indonesian',
		'ik' => 'Inupiaq',
		'it' => 'Italian',
		'jv' => 'Javanese',
		'ja' => 'Japanese',
		'kl' => 'Kalaallisut',
		'kn' => 'Kannada',
		'ks' => 'Kashmiri',
		'kr' => 'Kanuri',
		'kk' => 'Kazakh',
		'km' => 'Central Khmer',
		'ki' => 'Kikuyu',
		'rw' => 'Kinyarwanda',
		'ky' => 'Kirghiz',
		'kv' => 'Komi',
		'kg' => 'Kongo',
		'ko' => 'Korean',
		'kj' => 'Kuanyama',
		'ku' => 'Kurdish',
		'lo' => 'Lao',
		'la' => 'Latin',
		'lv' => 'Latvian',
		'li' => 'Limburgan',
		'ln' => 'Lingala',
		'lt' => 'Lithuanian',
		'lb' => 'Luxembourgish',
		'lu' => 'Luba-Katanga',
		'lg' => 'Ganda',
		'mk' => 'Macedonian',
		'mh' => 'Marshallese',
		'ml' => 'Malayalam',
		'mi' => 'Maori',
		'mr' => 'Marathi',
		'ms' => 'Malay',
		'mg' => 'Malagasy',
		'mt' => 'Maltese',
		'mo' => 'Moldavian',
		'mn' => 'Mongolian',
		'na' => 'Nauru',
		'nv' => 'Navajo',
		'nr' => 'South Ndebele',
		'nd' => 'North Ndebele',
		'ng' => 'Ndonga',
		'ne' => 'Nepali',
		'nn' => 'Norwegian Nynorsk',
		'nb' => 'Norwegian Bokmål',
		'no' => 'Norwegian',
		'ny' => 'Chichewa',
		'oc' => 'Occitan',
		'oj' => 'Ojibwa',
		'or' => 'Oriya',
		'om' => 'Oromo',
		'os' => 'Ossetian',
		'pa' => 'Panjabi',
		'fa' => 'Persian',
		'pi' => 'Pali',
		'pl' => 'Polish',
		'pt' => 'Portuguese',
		'ps' => 'Pushto',
		'qu' => 'Quechua',
		'rm' => 'Romansh',
		'ro' => 'Romanian',
		'rn' => 'Rundi',
		'ru' => 'Russian',
		'sg' => 'Sango',
		'sa' => 'Sanskrit',
		'sr' => 'Serbian',
		'hr' => 'Croatian',
		'si' => 'Sinhala',
		'sk' => 'Slovak',
		'sl' => 'Slovenian',
		'se' => 'Northern Sami',
		'sm' => 'Samoan',
		'sn' => 'Shona',
		'sd' => 'Sindhi',
		'so' => 'Somali',
		'st' => 'Southern Sotho',
		'es' => 'Spanish',
		'sc' => 'Sardinian',
		'ss' => 'Swati',
		'su' => 'Sundanese',
		'sw' => 'Swahili',
		'sv' => 'Swedish',
		'ty' => 'Tahitian',
		'ta' => 'Tamil',
		'tt' => 'Tatar',
		'te' => 'Telugu',
		'tg' => 'Tajik',
		'tl' => 'Tagalog',
		'th' => 'Thai',
		'bo' => 'Tibetan',
		'ti' => 'Tigrinya',
		'to' => 'Tongan',
		'tn' => 'Tswana',
		'ts' => 'Tsonga',
		'tk' => 'Turkmen',
		'tr' => 'Turkish',
		'tw' => 'Twi',
		'ug' => 'Uighur',
		'uk' => 'Ukrainian',
		'ur' => 'Urdu',
		'uz' => 'Uzbek',
		've' => 'Venda',
		'vi' => 'Vietnamese',
		'vo' => 'Volapük',
		'cy' => 'Welsh',
		'wa' => 'Walloon',
		'wo' => 'Wolof',
		'xh' => 'Xhosa',
		'yi' => 'Yiddish',
		'yo' => 'Yoruba',
		'za' => 'Zhuang',
		'zu' => 'Zulu',
	];

	/**
	 * Full locale to English language name, for the regions core's two-character
	 * truncation loses.
	 *
	 * Any other `es_*` or `en_*` locale falls through to its bare subtag and is
	 * named `Spanish` or `English`, which is the right answer for it.
	 *
	 * @since NEXT_VERSION
	 * @var array<string,string>
	 */
	private const REGIONAL = [
		'pt_BR' => 'Brazilian Portuguese',
		'pt_PT' => 'Portuguese',
		'zh_CN' => 'Simplified Chinese',
		'zh_TW' => 'Traditional Chinese',
		'zh_HK' => 'Traditional Chinese as written in Hong Kong',
		'en_GB' => 'British English',
		'en_US' => 'American English',
		'en_AU' => 'Australian English',
		'en_CA' => 'Canadian English',
		'en_NZ' => 'New Zealand English',
		'en_ZA' => 'South African English',
		'es_ES' => 'European Spanish',
		'es_MX' => 'Mexican Spanish',
		'es_AR' => 'Argentinian Spanish',
		'es_CO' => 'Colombian Spanish',
		'fr_FR' => 'French',
		'fr_CA' => 'Canadian French',
		'fr_BE' => 'Belgian French',
		'fr_CH' => 'Swiss French',
		'nl_NL' => 'Dutch',
		'nl_BE' => 'Flemish',
		'de_DE' => 'German',
		'de_AT' => 'Austrian German',
		'de_CH' => 'Swiss German',
		'nb_NO' => 'Norwegian Bokmål',
		'nn_NO' => 'Norwegian Nynorsk',
		'sr_RS' => 'Serbian',
		'bs_BA' => 'Bosnian',
		'hr'    => 'Croatian',
	];

	/**
	 * The English name of the language a locale is written in.
	 *
	 * Looks up the normalised locale in full (`pt_BR`), then language plus region
	 * with any variant suffix dropped (`de_CH`), then the bare subtag (`de`). A
	 * `_formal` or `_informal` suffix, which WordPress ships for several locales,
	 * appends a clause naming the form of address; any other variant suffix
	 * (`ao90`) is ignored.
	 *
	 * @since NEXT_VERSION
	 * @param string $locale Locale code in any separator or case, for example `de-DE`.
	 * @return string English language name, or '' when the locale is unknown or is not a locale.
	 */
	public static function for_locale( string $locale ): string {
		$locale = self::normalise( $locale );
		if ( '' === $locale ) {
			return '';
		}

		$parts   = explode( '_', $locale );
		$subtag  = $parts[0];
		$variant = count( $parts ) > 2 ? $parts[2] : '';
		$region  = count( $parts ) > 1 ? $subtag . '_' . $parts[1] : '';

		$name = '';
		if ( '' !== $region ) {
			$name = self::REGIONAL[ $region ] ?? '';
		}
		if ( '' === $name ) {
			$name = self::REGIONAL[ $subtag ] ?? self::LANGUAGES[ $subtag ] ?? '';
		}

		if ( '' === $name ) {
			return '';
		}

		// WordPress ships formality variants (de_DE_formal, nl_NL_formal,
		// de_CH_informal). Naming the form of address is the whole point of them.
		if ( 'formal' === $variant ) {
			return $name . ', using the formal form of address';
		}
		if ( 'informal' === $variant ) {
			return $name . ', using the informal form of address';
		}

		return $name;
	}

	/**
	 * Canonical form of a locale code, or '' when the value is not shaped like one.
	 *
	 * A filter may return `de-DE`, `DE_de` or `de_de` for a `de_DE` site, so the
	 * separator and the case are settled here before anything compares or looks up
	 * a locale.
	 *
	 * @since NEXT_VERSION
	 * @param string $locale Raw locale code.
	 * @return string Canonical locale (`de_DE`, `de_DE_formal`), or '' when it is not a locale.
	 */
	public static function normalise( string $locale ): string {
		$locale = trim( str_replace( '-', '_', $locale ) );

		if ( ! preg_match( '/^([A-Za-z]{2,3})(?:_([A-Za-z]{2}|[0-9]{3}))?(?:_([A-Za-z0-9]+))?$/', $locale, $m ) ) {
			return '';
		}

		$canonical = strtolower( $m[1] );
		if ( isset( $m[2] ) && '' !== $m[2] ) {
			$canonical .= '_' . ( ctype_digit( $m[2] ) ? $m[2] : strtoupper( $m[2] ) );
		}
		if ( isset( $m[3] ) && '' !== $m[3] ) {
			$canonical .= '_' . strtolower( $m[3] );
		}

		return $canonical;
	}
}
