<?php
/**
 * Builds system prompts by merging site-wide and per-user voice preferences.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Voice;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Telemetry\Surface;

/**
 * Builds AI system prompts by merging site-wide and per-user voice preferences.
 *
 * @since 1.0.0
 */
class VoiceInjector {

	private const USER_META = 'plume_voice';

	/**
	 * Standing instruction against inserting unrequested hyperlinks.
	 *
	 * Models occasionally invent internal permalinks (instant 404s) or cite stale
	 * external URLs when none were asked for — always appended, see #919.
	 */
	private const NO_LINKS_GUIDANCE = 'Do not insert hyperlinks or URLs in generated content unless the user explicitly asks for one, or a tool result provides one. Never invent internal permalinks.';

	/**
	 * Build a system prompt combining voice preferences and a feature-specific instruction.
	 *
	 * @since 1.0.0
	 * @since NEXT_VERSION Accepts $post_id and $surface, and fills the language from the
	 *                     site locale when nobody has chosen one.
	 * @param string $feature_instruction Optional feature-specific instruction appended after the voice rules.
	 * @param int    $user_id             User ID whose meta overrides site-level values; 0 means no user override.
	 * @param int    $post_id             Post the text is for, for a per-post language override; 0 when there is none.
	 * @param string $surface             Plugin screen the request came from (Surface::VALUES); the Ask Plume
	 *                                    surface gets a match-the-source language rule instead of a plain one.
	 * @return string System prompt string; always non-empty because the no-links guidance is always appended.
	 */
	public function build_system_prompt( string $feature_instruction = '', int $user_id = 0, int $post_id = 0, string $surface = '' ): string {
		$voice = $this->get_merged_voice( $user_id );

		// The site locale is the default language, but a per-post override still beats
		// a language the owner typed, so the resolver decides rather than this branch.
		//
		// Guarded here rather than at each call site: chat builds its prompt while a user
		// turn is already stored and outside any try, and the generator builds it while
		// assembling a request, so a third-party callback on plume_content_locale that
		// throws would fatal and leave that turn orphaned. Falling back to the owner's own
		// language, or to none, loses one sentence and nothing else.
		try {
			$resolved          = ContentLanguage::resolve( $post_id, '', (string) ( $voice['language'] ?? '' ) );
			$voice['language'] = Surface::EDITOR_BLOCK === $surface
				? $resolved->match_source_value()
				: $resolved->voice_value();
		} catch ( \Throwable $e ) {
			// Cleaned the same way the resolver would have, so no path leaves an
			// unbounded value in the language line.
			$voice['language'] = ContentLanguage::clean( (string) ( $voice['language'] ?? '' ) );
		}

		$parts = [];

		// Sanitising trims and collapses whitespace, so a whitespace-only field
		// becomes empty here and is skipped rather than injected as a blank line.
		$labelled = [
			'tone'     => 'Tone: ',
			'style'    => 'Writing style: ',
			'language' => 'Language: ',
			'audience' => 'Target audience: ',
			'avoid'    => 'Avoid: ',
		];
		foreach ( $labelled as $key => $prefix ) {
			if ( empty( $voice[ $key ] ) ) {
				continue;
			}
			$value = sanitize_text_field( (string) $voice[ $key ] );
			if ( '' !== $value ) {
				$parts[] = $prefix . $value;
			}
		}

		if ( ! empty( $voice['extra'] ) ) {
			$extra = trim( sanitize_textarea_field( (string) $voice['extra'] ) );
			if ( '' !== $extra ) {
				$parts[] = $extra;
			}
		}

		$parts[] = self::NO_LINKS_GUIDANCE;

		$base = "You are an AI writing assistant. Follow these guidelines:\n" . implode( "\n", $parts );

		if ( '' !== $feature_instruction ) {
			$base = trim( $base . "\n\n" . $feature_instruction );
		}

		return $base;
	}

	/**
	 * Merge site-level and per-user voice settings; user values take precedence when non-empty.
	 *
	 * @since 1.0.0
	 * @param int $user_id User ID; 0 returns only site-level values.
	 * @return array<string, string>
	 */
	private function get_merged_voice( int $user_id ): array {
		$site = SiteVoice::get();

		if ( $user_id > 0 ) {
			// Harden per-user meta through the same key/scalar filter as the site value,
			// so a nested meta value cannot reach build_system_prompt() either (see #1067).
			$user_voice = SiteVoice::normalise( get_user_meta( $user_id, self::USER_META, true ) );
			// User values override site values only when non-empty.
			foreach ( $user_voice as $k => $v ) {
				if ( '' !== $v ) {
					$site[ $k ] = $v;
				}
			}
		}

		return $site;
	}
}
