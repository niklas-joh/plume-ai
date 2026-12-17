<?php
/**
 * The language one piece of generated text should be written in, and how to say so.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Voice;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The resolved language, with the four ways of putting it to a model.
 *
 * `source` is kept rather than dropped because the renderings differ by it:
 * voice_value() must omit the "unless the person writes in another language"
 * clause for a language the owner typed or a plugin set per post, since that is a
 * choice rather than a default, and the unit tests assert which branch was taken.
 *
 * @since NEXT_VERSION
 */
final class ResolvedLanguage {

	/**
	 * Build the resolved language.
	 *
	 * @since NEXT_VERSION
	 * @param string $locale   Locale the language came from, as resolved (`de_DE`), or a
	 *                         filter's own value when that was not a locale at all.
	 * @param string $language English language name for sources `filter` and `site`, the
	 *                         owner's own words for source `voice`, '' when a locale could
	 *                         not be named.
	 * @param string $source   One of `filter`, `voice`, `site`.
	 */
	public function __construct(
		public readonly string $locale,
		public readonly string $language,
		public readonly string $source
	) {
	}

	/**
	 * The language as a noun phrase, for a sentence built at a call site.
	 *
	 * Falls back to naming the locale code, which keeps a sentence grammatical on a
	 * locale the name map does not know.
	 *
	 * @since NEXT_VERSION
	 * @return string For example `German`, or `the language with the locale code ckb`.
	 */
	public function phrase(): string {
		return '' !== $this->language
			? $this->language
			: 'the language with the locale code ' . $this->locale;
	}

	/**
	 * The strict instruction, used wherever the text must simply be in that language.
	 *
	 * On a locale the map does not know this is character for character the wording
	 * the SEO alt text has shipped with, which is why the fallback is kept.
	 *
	 * @since NEXT_VERSION
	 * @return string For example `Write in German.`
	 */
	public function instruction(): string {
		return 'Write in ' . $this->phrase() . '.';
	}

	/**
	 * The value for the voice block's `Language: ` line.
	 *
	 * A language nobody chose carries a clause letting the person's own language
	 * win, so a German site answers an English question in English. A language the
	 * owner typed, or a plugin set for the post, is a choice and stays strict.
	 *
	 * Empty on an unnamed locale: a `Language: the language with the locale code
	 * ckb` line would leak a code into the voice block for no benefit, and an empty
	 * value skips the line exactly as a blank Voice field does.
	 *
	 * @since NEXT_VERSION
	 * @return string Language line value, or '' to leave the line out.
	 */
	public function voice_value(): string {
		if ( '' === $this->language ) {
			return '';
		}

		return 'site' === $this->source
			? $this->language . '. Use it unless the person writes in another language, then use theirs.'
			: $this->language;
	}

	/**
	 * The value for the voice block's `Language: ` line on the Ask Plume surface.
	 *
	 * Ask Plume edits text the person hands it, so translating that text would be
	 * destructive even on a site whose Voice names another language. The resolved
	 * language is therefore only the tie-breaker.
	 *
	 * @since NEXT_VERSION
	 * @return string Language line value, or '' to leave the line out.
	 */
	public function match_source_value(): string {
		if ( '' === $this->language ) {
			return '';
		}

		return 'Write in the language of the text you are given. Only when that text gives no signal, write in '
			. $this->language . '.';
	}
}
