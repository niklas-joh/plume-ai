<?php
/**
 * The one place that decides which language generated text is written in.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Voice;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolves the language for the generator, chat, AI SEO and the Images screen.
 *
 * The order is: a per-post override set through a filter, then the language the
 * owner typed into Voice, then the site locale. One copy of that order, used by
 * every caller, so no surface can drift from the others.
 *
 * @since NEXT_VERSION
 */
final class ContentLanguage {

	/**
	 * Filter name for a per-post language override on every feature.
	 *
	 * @since NEXT_VERSION
	 */
	public const FILTER = 'plume_content_locale';

	/**
	 * Longest filter return that may reach a prompt, in characters.
	 *
	 * @since NEXT_VERSION
	 */
	private const MAX_LENGTH = 100;

	/**
	 * Which language this piece of generated text should be written in.
	 *
	 * @since NEXT_VERSION
	 * @param int    $post_id        Post the text is for; 0 when there is none.
	 * @param string $feature        `seo` makes the SEO-only filter fire first; nothing else reads it.
	 * @param string $voice_language The language this caller's owner has chosen, from the Voice
	 *                               settings; '' means none chosen. Always passed by the caller,
	 *                               so the resolver never reads the Voice option itself.
	 * @return ResolvedLanguage
	 */
	public static function resolve( int $post_id = 0, string $feature = '', string $voice_language = '' ): ResolvedLanguage {
		$site_locale = (string) \get_locale();
		$locale      = self::overridden_locale( $post_id, $feature, $site_locale );

		// A filter that gave back something other than the site locale has deliberately
		// said "this post is in that language", which beats everything else. There is no
		// other way to tell a hooked filter from an unhooked one.
		if ( ! self::same_locale( $locale, $site_locale ) ) {
			return new ResolvedLanguage( $locale, LanguageNames::for_locale( $locale ), 'filter' );
		}

		// Capped like a filter return, so no path can put an unbounded string of the
		// owner's own words into a prompt.
		$voice_language = self::clean( $voice_language );
		if ( '' !== $voice_language ) {
			// An owner who typed a language is never overridden by the site locale.
			return new ResolvedLanguage( $site_locale, $voice_language, 'voice' );
		}

		return new ResolvedLanguage( $site_locale, LanguageNames::for_locale( $site_locale ), 'site' );
	}

	/**
	 * The locale after both filters have had their say.
	 *
	 * @since NEXT_VERSION
	 * @param int    $post_id     Post the text is for; 0 when there is none.
	 * @param string $feature     Calling feature; `seo` fires the SEO-only filter first.
	 * @param string $site_locale Locale to start from, that is get_locale().
	 * @return string Sanitised locale, never empty.
	 */
	private static function overridden_locale( int $post_id, string $feature, string $site_locale ): string {
		$locale = $site_locale;

		if ( 'seo' === $feature ) {
			/**
			 * Filters the locale used for SEO suggestions for a post.
			 *
			 * Multilingual plugins can return the post's own language here. Kept for
			 * backward compatibility; `plume_content_locale` covers every feature and
			 * runs after this one.
			 *
			 * The return value is sanitised with sanitize_text_field() and cut to 100
			 * characters before it can reach a prompt, which earlier versions did not do.
			 * Since the SEO text fields are written in the resolved language too, this
			 * filter now also fires on posts with no featured image and on the WordPress
			 * AI Client path, where no image is ever sent.
			 *
			 * @since 2.4.0
			 * @since NEXT_VERSION The return value is sanitised and capped, a language
			 *                     name rather than the locale code reaches the prompt,
			 *                     a return equal to get_locale() loses to a Voice
			 *                     language, and the filter fires on paths that send no image.
			 *
			 * @param string $locale  Locale code, by default get_locale().
			 * @param int    $post_id Post the suggestions are for.
			 */
			$locale = self::sanitise( (string) \apply_filters( 'plume_seo_post_locale', $locale, $post_id ), $site_locale );
		}

		/**
		 * Filters the locale generated text for a post is written in.
		 *
		 * Covers the post generator, chat, AI SEO and the Images screen. Returning
		 * anything other than get_locale() marks the post as being in that language,
		 * which outranks the language set under Voice. A filter that must also beat
		 * the Voice field is deliberately not offered.
		 *
		 * The return value is sanitised with sanitize_text_field() and cut to 100
		 * characters before it can reach a prompt.
		 *
		 * @since NEXT_VERSION
		 *
		 * @param string $locale  Locale code, by default get_locale().
		 * @param int    $post_id Post the text is for; 0 when there is none.
		 * @param string $feature Calling feature; `seo` for AI SEO, '' otherwise.
		 */
		return self::sanitise( (string) \apply_filters( self::FILTER, $locale, $post_id, $feature ), $site_locale ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- constant value is 'plume_content_locale'
	}

	/**
	 * Clean any value that is about to reach a prompt: a filter return or a Voice field.
	 *
	 * Uses `sanitize_text_field()` to strip tags, control characters and line breaks, so nothing
	 * here can open a new line or a block in the prompt. The cap bounds what is left.
	 *
	 * Public so a caller that has to skip the resolver, such as VoiceInjector when a
	 * filter callback throws, can still hold the same guarantee.
	 *
	 * @since NEXT_VERSION
	 * @param string $value Value to clean.
	 * @return string Cleaned value, which may be empty.
	 */
	public static function clean( string $value ): string {
		return mb_substr( \sanitize_text_field( $value ), 0, self::MAX_LENGTH );
	}

	/**
	 * Clean a filter's return value, keeping a locale there whatever it gave back.
	 *
	 * @since NEXT_VERSION
	 * @param string $value    Whatever the filter gave back.
	 * @param string $fallback Value to use when nothing is left, that is the site locale.
	 * @return string
	 */
	private static function sanitise( string $value, string $fallback ): string {
		$value = self::clean( $value );

		return '' !== $value ? $value : $fallback;
	}

	/**
	 * Whether two locale codes name the same language, whatever their spelling.
	 *
	 * `de-DE` on a `de_DE` site is the same language written another way, so it is
	 * not an override. A value that is not a locale at all can only match itself.
	 *
	 * @since NEXT_VERSION
	 * @param string $a First code.
	 * @param string $b Second code.
	 * @return bool
	 */
	private static function same_locale( string $a, string $b ): bool {
		return self::locale_key( $a ) === self::locale_key( $b );
	}

	/**
	 * A locale code reduced to the form two spellings of it share.
	 *
	 * @since NEXT_VERSION
	 * @param string $value Locale code, or something a filter returned instead.
	 * @return string
	 */
	private static function locale_key( string $value ): string {
		$canonical = LanguageNames::normalise( $value );

		return '' !== $canonical ? $canonical : trim( $value );
	}
}
