<?php
/**
 * Reads what a chat message asks for and what a reply claims, without calling a model.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure helpers behind the terminal state guard: the request classifier and the claim guard.
 *
 * The signal is structural on purpose. It reads the user's latest message and the reply
 * text with regular expressions, so it spends no credits, gives the same answer every time
 * and can be unit tested. It depends on nothing but `__()`, so the plain PHP verifier can
 * load it.
 *
 * Documented false negatives (each returns '' and nothing is corrected): a follow up with
 * no verb such as "Yes, go ahead" or "Do it"; "Make me a post"; "Turn this into a post";
 * "Could this intro be tighter?"; the review chip prompt with no post attached; every
 * phrasing in a language other than English, German and Swedish (see `intent_other_language()`),
 * and every update request that is not in English; and "Write a post about images", because the
 * image exclusion wins.
 *
 * @since 2.5.0
 */
final class PlanGuard {

	/**
	 * How many characters of the message are scanned, so a pasted post body is never read.
	 *
	 * @since 2.5.0
	 */
	private const SCAN_LENGTH = 300;

	/**
	 * Words that open a question, which is never a request to change something.
	 *
	 * @since 2.5.0
	 */
	private const EXCLUDE_START = '/^(?:how|what|why|which|when|where|who|is|are|does|do|did|should|would)\b/iu';

	/**
	 * Phrases and topics that mean the user is asking for information or another feature.
	 *
	 * @since 2.5.0
	 */
	private const EXCLUDE_ANYWHERE = '/\b(?:explain|tell me|walk me through|what is|what are|how (?:do|to|can|should|would)|why (?:is|does|do)|seo|meta description|featured image|images?|alt text|summar(?:ise|ize))\b/iu';

	/**
	 * Verbs that ask for a change to existing text.
	 *
	 * @since 2.5.0
	 */
	private const UPDATE_VERB = '/\b(?:edit|update|revise|rewrite|rework|rename|improve|improvements?|polish|proofread|tighten|shorten|lengthen|expand|rephrase|reword|simplify|fix|tidy)\b/iu';

	/**
	 * "Make it better" style requests.
	 *
	 * @since 2.5.0
	 */
	private const UPDATE_MAKE = '/\bmake\b.{0,30}?\b(?:better|clearer|shorter|longer|punchier|more concise)\b/iu';

	/**
	 * Nouns that say the text being changed is a post.
	 *
	 * @since 2.5.0
	 */
	private const UPDATE_SUBJECT = '/\b(?:post|page|article|draft|intro|introduction|conclusion|paragraph|headline|title)\b/iu';

	/**
	 * A negation that turns an update verb into "do not".
	 *
	 * @since 2.5.0
	 */
	private const NEGATION = '/\b(?:don\'t|don’t|do not|no need to|without)\b/iu';

	/**
	 * "Write a new post" style requests. Capture 1 is the noun.
	 *
	 * @since 2.5.0
	 */
	private const CREATE = '/\b(?:write|draft|compose|create|generate)\b[^\n]{0,40}?\b(?:a|an|new|another)\b(?:\W+\w+){0,3}?\W+(post|article|page)\b/iu';

	/**
	 * German and Swedish "write a new post" requests, for `intent_other_language()`.
	 *
	 * Every pattern is used with the `iu` flags. `exclude_start` is anchored to the start of the
	 * trimmed message. `exclude_anywhere` entries have a leading `\b` and no trailing boundary, so each is
	 * a prefix match (`kein` also catches `keinen`). A negation anywhere cancels the request, even
	 * one that belongs to another clause: the cost is a miss, never a false draft. The noun must
	 * follow an indefinite or "new" determiner, so "diesen Beitrag" and "den Artikel" never match.
	 * `create_reverse` is for German, where the infinitive comes last. Set from #1604; German and
	 * Swedish were checked against replies from a live model, nothing else was.
	 *
	 * @since NEXT_VERSION
	 */
	private const OTHER_LANGUAGES = [
		'de' => [
			'exclude_start'    => '/^(?:erklär|wie|warum|wieso|weshalb|was|welche|wer|wann|wo)/iu',
			'exclude_anywhere' => '/\b(?:zusammenfass|übersetz|korrigier|überarbeit|umschreib|feedback|bewert|prüf|bild|seo|alt-?text|schlagwort|keyword|nicht|kein|niemals)|\bich\s+(?:schreibe|verfasse)\b|\b(?:schreib|schreibe|schreiben|verfasse|verfassen)\b[^.!?]{0,40}\b(?:um|neu)\b/iu',
			'create'           => '/\b(?:schreib|schreibe|schreiben|verfasse|verfassen)\b.{0,40}?\b(?:ein|eine|einen|neuen|neue|neues|neuer|weiteren|weitere)\s+(?:\p{L}+\s+){0,2}(?:blog-?beitrag|blog-?post|blog-?artikel|beitrag|artikel)\b/iu',
			'create_reverse'   => '/\b(?:ein|eine|einen|neuen|neue|neues|neuer|weiteren|weitere)\s+(?:\p{L}+\s+){0,2}(?:blog-?beitrag|blog-?post|blog-?artikel|beitrag|artikel)\b.{0,40}?\b(?:schreiben|verfassen)\b/iu',
		],
		'sv' => [
			'exclude_start'    => '/^(?:förklara|hur|varför|vad|vilken|vilket|vem|när|var)/iu',
			'exclude_anywhere' => '/\b(?:sammanfatt|översätt|korrigera|granska|omskriv|feedback|bild|seo|alt-?text|nyckelord|inte|ingen|inget|aldrig)|\bjag\s+skriver\b|\bskriv(?:a)?\s+om\b/iu',
			'create'           => '/\bskriv(?:a)?\b.{0,40}?\b(?:en|ett|ny|nytt|nya|en\s+annan|ett\s+annat)\s+(?:\p{L}+\s+){0,2}(?:blogg?-?inlägg|blogg?-?post|inlägg|artikel)\b/iu',
		],
	];

	/**
	 * Words before a claim that make the sentence a promise or a condition, not a claim.
	 *
	 * @since 2.5.0
	 */
	private const LEAD_IN = '/(?:\b(?:once|when|after|if|until|as soon as|will|should|can|whenever)\b|[\'’]ll\b)/iu';

	/**
	 * Claims that are always eligible. Each needs a completion or awaiting construction.
	 *
	 * @since 2.5.0
	 */
	private const CLAIMS_TIER_ONE = [
		'/(?:awaiting|waiting).{0,60}review (?:panel|drawer)/iu',
		'/review (?:panel|drawer).{0,60}(?:awaiting|waiting)/iu',
		'/(?:now open|is open).{0,60}review (?:panel|drawer)/iu',
		'/review (?:panel|drawer).{0,60}(?:now open|is open)/iu',
		'/(?:has|have) been (?:submitted|staged).{0,60}(?:plan|update|changes)/iu',
		'/(?:plan|update|changes).{0,60}(?:has|have) been (?:submitted|staged)/iu',
		'/(?:I\'ve|I’ve|I have) (?:just )?(?:submitted|staged).{0,60}(?:plan|update|changes)/iu',
		'/(?:plan|update|changes).{0,60}(?:I\'ve|I’ve|I have) (?:just )?(?:submitted|staged)/iu',
		'/submitted.{0,40}(?:plan|update).{0,40}for (?:your )?review/iu',
	];

	/**
	 * Claims that count only when the user's message asked for a plan.
	 *
	 * @since 2.5.0
	 */
	private const CLAIMS_TIER_TWO = [
		'/awaiting (?:your )?review/iu',
	];

	/**
	 * Splits a reply into sentences and keeps the separators.
	 *
	 * @since 2.5.0
	 */
	private const SENTENCE_SPLIT = '/((?<=[.!?])\s+|\n+)/u';

	/**
	 * Say whether a message asks to create or to update a post.
	 *
	 * Reads only the first 300 characters, so a pasted post body is never mistaken for a request.
	 *
	 * @since 2.5.0
	 * @param string $message         The user's latest message.
	 * @param int    $context_post_id Post the chat is attached to, or 0.
	 * @return string 'update', 'create' or '' when the message is not a clear request.
	 */
	public static function intent( string $message, int $context_post_id ): string {
		$scan = self::scan_message( $message );
		if ( '' === $scan ) {
			return '';
		}

		if ( 0 !== preg_match( self::EXCLUDE_START, $scan )
			|| 0 !== preg_match( self::EXCLUDE_ANYWHERE, $scan ) ) {
			return '';
		}

		$verb_at = self::first_update_verb( $scan );
		$update  = false;
		if ( null !== $verb_at
			&& ( $context_post_id > 0 || 1 === preg_match( self::UPDATE_SUBJECT, $scan ) ) ) {
			// A negation before the verb ("don't rewrite the post") cancels the whole request.
			if ( 1 === preg_match( self::NEGATION, $scan, $negation, PREG_OFFSET_CAPTURE ) && $negation[0][1] < $verb_at ) {
				return '';
			}
			$update = true;
		}

		$create = 1 === preg_match( self::CREATE, $scan );

		if ( $update && $create ) {
			return $context_post_id > 0 ? 'update' : 'create';
		}
		if ( $update ) {
			return 'update';
		}
		return $create ? 'create' : '';
	}

	/**
	 * Say whether a German or Swedish message asks for a new post.
	 *
	 * For a message `intent()` did not recognise. Returns 'create' or '' and never 'update'. The
	 * English exclusions run first, then the language's, so a request about an image or SEO stays
	 * excluded. Reads only the first 300 characters. A request for a page, a summary, a
	 * translation, a rewrite or feedback never matches, and neither does a negated or first
	 * person sentence, so a miss (no recovery) is the usual outcome of a doubt.
	 *
	 * @since NEXT_VERSION
	 * @param string $message The user's latest message.
	 * @return string 'create' or ''.
	 */
	public static function intent_other_language( string $message ): string {
		$scan = self::scan_message( $message );
		if ( '' === $scan
			|| 0 !== preg_match( self::EXCLUDE_START, $scan )
			|| 0 !== preg_match( self::EXCLUDE_ANYWHERE, $scan ) ) {
			return '';
		}

		foreach ( self::OTHER_LANGUAGES as $language ) {
			// A pattern that errors (false) counts as an exclusion: when in doubt, no recovery.
			if ( 0 !== preg_match( $language['exclude_start'], $scan )
				|| 0 !== preg_match( $language['exclude_anywhere'], $scan ) ) {
				continue;
			}
			if ( 1 === preg_match( $language['create'], $scan )
				|| ( isset( $language['create_reverse'] ) && 1 === preg_match( $language['create_reverse'], $scan ) ) ) {
				return 'create';
			}
		}
		return '';
	}

	/**
	 * The post type a create request names, so a page request is not staged as a post.
	 *
	 * Only passes on the noun the user wrote. It adds no page tool and no page specific rule.
	 *
	 * @since 2.5.0
	 * @param string $message The user's latest message.
	 * @return string 'page' when the request names a page, otherwise 'post'.
	 */
	public static function post_type_hint( string $message ): string {
		$scan = mb_substr( $message, 0, self::SCAN_LENGTH );
		if ( 1 === preg_match( self::CREATE, $scan, $m ) && 'page' === strtolower( $m[1] ) ) {
			return 'page';
		}
		return 'post';
	}

	/**
	 * Whether a reply says a plan was staged or is waiting for review.
	 *
	 * Every pattern needs a completion or awaiting construction, so a bare mention of a tool
	 * name or of the review panel never matches. A sentence is skipped when a conditional
	 * or future lead-in comes before the claim in that same sentence.
	 *
	 * @since 2.5.0
	 * @param string $text            The reply text.
	 * @param bool   $intent_detected Whether the user's message asked for a plan; unlocks the weaker pattern.
	 * @return bool
	 */
	public static function claims_staged( string $text, bool $intent_detected ): bool {
		foreach ( self::sentences( $text ) as $part ) {
			if ( $part['is_sentence'] && self::sentence_claims( $part['text'], $intent_detected ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Remove the sentences that claim a plan was staged and keep the rest.
	 *
	 * @since 2.5.0
	 * @param string $text            The reply text.
	 * @param bool   $intent_detected Whether the user's message asked for a plan.
	 * @return string The reply without the flagged sentences, trimmed.
	 */
	public static function strip_claims( string $text, bool $intent_detected ): string {
		$out         = '';
		$skip_spacer = false;
		foreach ( self::sentences( $text ) as $part ) {
			if ( $part['is_sentence'] ) {
				if ( self::sentence_claims( $part['text'], $intent_detected ) ) {
					$skip_spacer = true;
					continue;
				}
				$skip_spacer = false;
				$out        .= $part['text'];
				continue;
			}
			if ( $skip_spacer ) {
				$skip_spacer = false;
				continue;
			}
			$out .= $part['text'];
		}
		return trim( $out );
	}

	/**
	 * Notice for a reply that claimed a plan nobody staged (case 1b).
	 *
	 * @since 2.5.0
	 * @return string
	 */
	public static function failure_notice(): string {
		return \__( 'I could not prepare the changes for your review this time, so nothing has been staged. Please try again, or name the post and tell me what to change.', 'plume' );
	}

	/**
	 * Line added after a post that arrived as plain text and was staged (case 1c, create).
	 *
	 * @since 2.5.0
	 * @return string
	 */
	public static function prose_staged_line(): string {
		return \__( 'The post came back as plain text, so I have put it in the review panel for you to check. Nothing has been saved to your site yet.', 'plume' );
	}

	/**
	 * Line added after a rewrite that arrived as plain text (case 1c, update).
	 *
	 * @since 2.5.0
	 * @return string
	 */
	public static function offer_update_line(): string {
		return \__( 'I have not changed your post. If you would like this as an update to review, say so and I will prepare it.', 'plume' );
	}

	/**
	 * Trim the first SCAN_LENGTH characters of a message, so only the request is read.
	 *
	 * @since NEXT_VERSION
	 * @param string $message The user's latest message.
	 * @return string
	 */
	private static function scan_message( string $message ): string {
		return trim( mb_substr( $message, 0, self::SCAN_LENGTH ) );
	}

	/**
	 * Byte offset of the earliest update verb in the scan, or null when there is none.
	 *
	 * @since 2.5.0
	 * @param string $scan The scanned part of the message.
	 * @return int|null
	 */
	private static function first_update_verb( string $scan ): ?int {
		$offsets = [];
		foreach ( [ self::UPDATE_VERB, self::UPDATE_MAKE ] as $pattern ) {
			if ( 1 === preg_match( $pattern, $scan, $m, PREG_OFFSET_CAPTURE ) ) {
				$offsets[] = $m[0][1];
			}
		}
		return [] === $offsets ? null : min( $offsets );
	}

	/**
	 * Split a reply into sentences and the separators between them.
	 *
	 * @since 2.5.0
	 * @param string $text The reply text.
	 * @return array<int, array{text: string, is_sentence: bool}>
	 */
	private static function sentences( string $text ): array {
		$pieces = preg_split( self::SENTENCE_SPLIT, $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( false === $pieces ) {
			return [];
		}
		$parts = [];
		foreach ( $pieces as $i => $piece ) {
			// With DELIM_CAPTURE the odd positions are the separators.
			$parts[] = [
				'text'        => $piece,
				'is_sentence' => 0 === $i % 2,
			];
		}
		return $parts;
	}

	/**
	 * Whether one sentence makes a claim that is not vetoed by an earlier lead-in.
	 *
	 * @since 2.5.0
	 * @param string $sentence        One sentence.
	 * @param bool   $intent_detected Whether the weaker patterns are eligible.
	 * @return bool
	 */
	private static function sentence_claims( string $sentence, bool $intent_detected ): bool {
		$patterns = $intent_detected
			? array_merge( self::CLAIMS_TIER_ONE, self::CLAIMS_TIER_TWO )
			: self::CLAIMS_TIER_ONE;

		foreach ( $patterns as $pattern ) {
			if ( 1 !== preg_match( $pattern, $sentence, $m, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}
			// A lead-in after the claim does not veto it, only one before it.
			$before = substr( $sentence, 0, $m[0][1] );
			if ( 1 === preg_match( self::LEAD_IN, $before ) ) {
				continue;
			}
			return true;
		}
		return false;
	}
}
