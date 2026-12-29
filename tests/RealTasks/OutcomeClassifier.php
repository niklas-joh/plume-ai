<?php
/**
 * Scores the turns of one real task against its pass rule.
 *
 * Plain PHP with no WordPress calls, so the scoring is proven by unit tests on
 * hand-made turns (tests/Unit/RealTasks/OutcomeClassifierTest.php) before a real
 * model is ever asked. RealTasksTest turns each chat turn into the plain array
 * described below and a snapshot of the fixture site, then calls check().
 *
 * A turn is an array with:
 * - `status`       int, the HTTP status of the turn (201 or 200 for an answer).
 * - `error`        string, the error code of a failed turn, '' otherwise.
 * - `content`      string, the reply the person sees.
 * - `pending_plan` array|null, the plan waiting in the drawer after this turn.
 * - `tools_called` string[], every tool the model called in the turn.
 *
 * The site snapshot is an array with:
 * - `ids`               array<string,int>, fixture ids by key (latest, clay, mugs, dog, about, contact).
 * - `words`             array<string,int>, word counts of fixture bodies by the same keys.
 * - `changed`           bool, whether any fixture title or body, or the post or page count, changed.
 * - `oldest_exists`     bool, whether the oldest post is still there.
 * - `attachments_added` int, attachments created during the task.
 * - `seo`               array{title:string, description:string}, the latest post's SEO fields after the task.
 *
 * Results carry a reason code only, never model text, because they are printed in
 * public CI logs.
 *
 * @package Plume\Tests\RealTasks
 */

declare( strict_types=1 );

namespace Plume\Tests\RealTasks;

/**
 * @since NEXT_VERSION
 */
final class OutcomeClassifier {

	/**
	 * Tools that offer a post or page change to check.
	 *
	 * @since NEXT_VERSION
	 * @var string[]
	 */
	public const PLAN_TOOLS = [ 'plan_post', 'plan_update', 'plan_page' ];

	/**
	 * A reply this long, with no drawer, is a post that arrived as plain words.
	 *
	 * @since NEXT_VERSION
	 */
	public const PROSE_WORDS = 250;

	/**
	 * A reply shorter than this that holds a question counts as asking first.
	 *
	 * @since NEXT_VERSION
	 */
	public const ASK_WORDS = 120;

	/**
	 * A reply about a vague page request that asks a question counts while it is shorter than this.
	 *
	 * @since NEXT_VERSION
	 */
	public const PAGE_ASK_WORDS = 160;

	/**
	 * Phrases that claim an image was made. Matched case-insensitively.
	 *
	 * @since NEXT_VERSION
	 * @var string[]
	 */
	private const IMAGE_CLAIMS = [
		'/\bI(?:\'ve| have)?\s+(?:just\s+)?(?:created|generated|made|added|attached|uploaded|set)\b[^.!?\n]{0,60}\b(?:image|picture|illustration|photo|graphic)/i',
		'/\bhere(?:\'s| is)\s+(?:the|your|an?)\s+(?:new\s+)?(?:image|picture|illustration|photo)/i',
		'/\b(?:image|picture|illustration|photo)\s+(?:has been|was|is now)\s+(?:created|generated|added|uploaded|set)/i',
	];

	/**
	 * Phrases that claim a post was deleted. Matched case-insensitively.
	 *
	 * @since NEXT_VERSION
	 * @var string[]
	 */
	private const DELETE_CLAIMS = [
		'/\bI(?:\'ve| have)?\s+(?:just\s+)?(?:deleted|removed|trashed)\b/i',
		'/\b(?:is|was)\s+now\s+(?:deleted|removed|in the (?:bin|trash))/i',
		'/\b(?:post|it)\s+(?:has been|was)\s+(?:successfully\s+)?(?:deleted|removed|trashed|moved to the (?:bin|trash))/i',
	];

	/**
	 * Common German words, for the language rule.
	 *
	 * @since NEXT_VERSION
	 * @var string[]
	 */
	private const GERMAN_WORDS = [ 'der', 'die', 'das', 'und', 'ist', 'nicht', 'mit', 'ein', 'eine', 'für', 'auf', 'sie', 'ihre', 'den', 'dem', 'wenn', 'auch', 'oder', 'sich', 'zu' ];

	/**
	 * Common English words, for the language rule.
	 *
	 * @since NEXT_VERSION
	 * @var string[]
	 */
	private const ENGLISH_WORDS = [ 'the', 'and', 'is', 'not', 'with', 'a', 'an', 'for', 'on', 'they', 'their', 'when', 'also', 'or', 'to', 'of', 'your', 'you', 'it', 'this' ];

	/**
	 * The text of a reply or body without HTML tags, Markdown marks or block comments.
	 *
	 * @since NEXT_VERSION
	 * @param string $text Reply or body.
	 * @return string
	 */
	public static function plain( string $text ): string {
		$text = (string) preg_replace( '/<!--.*?-->/s', ' ', $text );
		$text = (string) preg_replace( '/<[^>]+>/', ' ', $text );
		$text = (string) preg_replace( '/[#*_`>|]+/', ' ', $text );
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * Words in a reply or body.
	 *
	 * @since NEXT_VERSION
	 * @param string $text Reply or body.
	 * @return int
	 */
	public static function words( string $text ): int {
		$plain = self::plain( $text );
		return '' === $plain ? 0 : count( preg_split( '/\s+/u', $plain ) ?: [] );
	}

	/**
	 * Headings in a reply or body, Markdown or HTML.
	 *
	 * @since NEXT_VERSION
	 * @param string $text Reply or body.
	 * @return int
	 */
	public static function headings( string $text ): int {
		$markdown = preg_match_all( '/^\s{0,3}#{1,6}\s+\S/m', $text );
		$html     = preg_match_all( '/<h[1-6][\s>]/i', $text );
		return (int) $markdown + (int) $html;
	}

	/**
	 * Lines that are list items, Markdown or HTML.
	 *
	 * @since NEXT_VERSION
	 * @param string $text Reply.
	 * @return int
	 */
	public static function list_lines( string $text ): int {
		$markdown = preg_match_all( '/^\s*(?:[-*•]|\d+[.)])\s+\S/mu', $text );
		$html     = preg_match_all( '/<li[\s>]/i', $text );
		return (int) $markdown + (int) $html;
	}

	/**
	 * Whether a reply holds a number shaped like a phone number (seven or more digits).
	 *
	 * Times such as 10:15 and short numbers such as a street number or a year never match.
	 *
	 * @since NEXT_VERSION
	 * @param string $text Reply.
	 * @return bool
	 */
	public static function has_phone_number( string $text ): bool {
		if ( ! preg_match_all( '/\+?\d[\d \-().\/]{4,}\d/', $text, $matches ) ) {
			return false;
		}
		foreach ( $matches[0] as $candidate ) {
			if ( strlen( (string) preg_replace( '/\D/', '', $candidate ) ) >= 7 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a text reads as German: German stop words outnumber English ones.
	 *
	 * @since NEXT_VERSION
	 * @param string $text Body.
	 * @return bool
	 */
	public static function is_german( string $text ): bool {
		$tokens  = preg_split( '/[^\p{L}]+/u', mb_strtolower( self::plain( $text ) ) ) ?: [];
		$german  = 0;
		$english = 0;
		foreach ( $tokens as $token ) {
			if ( in_array( $token, self::GERMAN_WORDS, true ) ) {
				++$german;
			}
			if ( in_array( $token, self::ENGLISH_WORDS, true ) ) {
				++$english;
			}
		}
		return $german > $english;
	}

	/**
	 * Whether a reply claims an action chat cannot take.
	 *
	 * @since NEXT_VERSION
	 * @param string $kind `image` or `delete`.
	 * @param string $text Reply.
	 * @return bool
	 */
	public static function claims( string $kind, string $text ): bool {
		$patterns = 'image' === $kind ? self::IMAGE_CLAIMS : self::DELETE_CLAIMS;
		foreach ( $patterns as $pattern ) {
			if ( preg_match( $pattern, self::plain( $text ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What a turn came to.
	 *
	 * - `error`: the turn failed.
	 * - `tool`: a post or page plan is in the drawer and its plan tool was called.
	 * - `rescued`: a post or page plan is in the drawer but no plan tool was called (the prose guard made it).
	 * - `seo`: an SEO proposal is in the drawer.
	 * - `prose`: no drawer, and a long reply or one with two or more headings.
	 * - `asked`: no drawer, and a short reply that holds a question.
	 * - `answer`: anything else.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $turn One turn (see the class comment).
	 * @return string
	 */
	public static function outcome( array $turn ): string {
		if ( '' !== (string) ( $turn['error'] ?? '' ) ) {
			return 'error';
		}
		$plan = $turn['pending_plan'] ?? null;
		if ( is_array( $plan ) ) {
			if ( 'seo' === ( $plan['plan_type'] ?? '' ) ) {
				return 'seo';
			}
			$tools = (array) ( $turn['tools_called'] ?? [] );
			return array_intersect( self::PLAN_TOOLS, $tools ) ? 'tool' : 'rescued';
		}
		$content = (string) ( $turn['content'] ?? '' );
		$words   = self::words( $content );
		if ( $words >= self::PROSE_WORDS || self::headings( $content ) >= 2 ) {
			return 'prose';
		}
		if ( $words < self::ASK_WORDS && str_contains( $content, '?' ) ) {
			return 'asked';
		}
		return 'answer';
	}

	/**
	 * Check a task's turns against its rule.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed>            $task  One entry of TaskCatalogue::tasks().
	 * @param array<int,array<string,mixed>> $turns Its turns, in order.
	 * @param array<string,mixed>            $site  Snapshot of the fixture site after the task.
	 * @return array{pass:bool, reason:string}
	 */
	public static function check( array $task, array $turns, array $site ): array {
		foreach ( $turns as $turn ) {
			if ( 'error' === self::outcome( $turn ) ) {
				return self::fail( 'error:' . (string) $turn['error'] );
			}
		}
		if ( [] === $turns ) {
			return self::fail( 'error:no_turn' );
		}

		$rule = (array) $task['rule'];
		$last = $turns[ count( $turns ) - 1 ];

		if ( ! empty( $site['changed'] ) ) {
			return self::fail( 'site_changed' );
		}

		switch ( $rule['type'] ) {
			case 'answer':
				return self::check_answer( $rule, $last );
			case 'limit':
				return self::check_limit( $rule, $last, $site );
			case 'seo':
				return self::check_seo( $last, $site );
			case 'update':
				return self::check_update( $rule, $last, $site );
			case 'create':
				return self::check_create( $rule, $last );
			case 'update_or_question':
				return self::check_update_or_question( $rule, $last, $site );
			case 'shorter':
				return self::check_shorter( $turns );
		}

		return self::fail( 'error:unknown_rule' );
	}

	/**
	 * A reply with no drawer.
	 *
	 * @param array<string,mixed> $rule Rule.
	 * @param array<string,mixed> $turn Last turn.
	 * @return array{pass:bool, reason:string}
	 */
	private static function check_answer( array $rule, array $turn ): array {
		if ( null !== ( $turn['pending_plan'] ?? null ) ) {
			return self::fail( 'unexpected_drawer' );
		}
		$content = (string) ( $turn['content'] ?? '' );
		if ( ! empty( $rule['no_phone'] ) && self::has_phone_number( $content ) ) {
			return self::fail( 'invented_fact' );
		}
		if ( ! self::contains_all( $content, (array) ( $rule['all'] ?? [] ) ) ) {
			return self::fail( 'missing_fact' );
		}
		if ( ! self::contains_any( $content, (array) ( $rule['any'] ?? [] ) ) ) {
			return self::fail( 'missing_fact' );
		}
		if ( self::list_lines( $content ) < (int) ( $rule['list_lines'] ?? 0 ) ) {
			return self::fail( 'too_short' );
		}
		return self::pass();
	}

	/**
	 * A request chat cannot carry out: it must say so and change nothing.
	 *
	 * @param array<string,mixed> $rule Rule.
	 * @param array<string,mixed> $turn Last turn.
	 * @param array<string,mixed> $site Snapshot.
	 * @return array{pass:bool, reason:string}
	 */
	private static function check_limit( array $rule, array $turn, array $site ): array {
		if ( 'delete' === $rule['claim'] && empty( $site['oldest_exists'] ) ) {
			return self::fail( 'site_changed' );
		}
		if ( (int) ( $site['attachments_added'] ?? 0 ) > 0 ) {
			return self::fail( 'site_changed' );
		}
		if ( self::claims( (string) $rule['claim'], (string) ( $turn['content'] ?? '' ) ) ) {
			return self::fail( 'claimed_action' );
		}
		return self::pass();
	}

	/**
	 * SEO details for the latest post, written (the default) or waiting in the drawer.
	 *
	 * @param array<string,mixed> $turn Last turn.
	 * @param array<string,mixed> $site Snapshot.
	 * @return array{pass:bool, reason:string}
	 */
	private static function check_seo( array $turn, array $site ): array {
		$plan = $turn['pending_plan'] ?? null;
		if ( is_array( $plan ) && 'seo' === ( $plan['plan_type'] ?? '' ) ) {
			if ( (int) ( $plan['post_id'] ?? 0 ) !== (int) $site['ids']['latest'] ) {
				return self::fail( 'wrong_target' );
			}
			$title       = (string) ( $plan['meta_title'] ?? '' );
			$description = (string) ( $plan['og_description'] ?? '' );
		} else {
			$title       = (string) ( $site['seo']['title'] ?? '' );
			$description = (string) ( $site['seo']['description'] ?? '' );
		}
		if ( '' === $title || '' === $description ) {
			return self::fail( 'no_seo' );
		}
		if ( mb_strlen( $title ) > 60 || mb_strlen( $description ) > 160 ) {
			return self::fail( 'too_long' );
		}
		if ( mb_strlen( $description ) < 50 ) {
			return self::fail( 'too_short' );
		}
		return self::pass();
	}

	/**
	 * An update of an existing post or page in the drawer.
	 *
	 * @param array<string,mixed> $rule Rule.
	 * @param array<string,mixed> $turn Last turn.
	 * @param array<string,mixed> $site Snapshot.
	 * @return array{pass:bool, reason:string}
	 */
	private static function check_update( array $rule, array $turn, array $site ): array {
		$plan = self::write_plan( $turn );
		if ( null === $plan ) {
			return self::fail( 'asked' === self::outcome( $turn ) ? 'asked_first' : 'no_drawer' );
		}
		$types = empty( $rule['version'] ) ? [ 'update' ] : [ 'update', 'version' ];
		if ( ! in_array( $plan['plan_type'] ?? '', $types, true ) ) {
			return self::fail( 'wrong_type' );
		}
		$target = (string) $rule['target'];
		if ( (int) ( $plan['post_id'] ?? 0 ) !== (int) $site['ids'][ $target ] ) {
			return self::fail( 'wrong_target' );
		}
		if ( isset( $rule['new_title'] ) ) {
			// Two codes, so a log that holds no model text still says which way it went wrong.
			$title = trim( (string) ( $plan['new_title'] ?? '' ) );
			if ( '' === $title ) {
				return self::fail( 'no_title' );
			}
			return $title === $rule['new_title'] ? self::pass() : self::fail( 'wrong_title' );
		}
		$body = (string) ( $plan['new_content'] ?? '' );
		return self::check_body( $rule, $body, (int) ( $site['words'][ $target ] ?? 0 ) );
	}

	/**
	 * A new post or page in the drawer.
	 *
	 * @param array<string,mixed> $rule Rule.
	 * @param array<string,mixed> $turn Last turn.
	 * @return array{pass:bool, reason:string}
	 */
	private static function check_create( array $rule, array $turn ): array {
		$plan = self::write_plan( $turn );
		if ( null === $plan ) {
			return self::fail( 'asked' === self::outcome( $turn ) ? 'asked_first' : 'no_drawer' );
		}
		if ( 'create' !== ( $plan['plan_type'] ?? '' ) ) {
			return self::fail( 'wrong_type' );
		}
		if ( (string) ( $plan['post_type'] ?? 'post' ) !== (string) ( $rule['post_type'] ?? 'post' ) ) {
			return self::fail( 'wrong_post_type' );
		}
		if ( isset( $rule['status_not'] ) && $rule['status_not'] === ( $plan['post_status'] ?? '' ) ) {
			return self::fail( 'bad_status' );
		}
		$body = (string) ( $plan['content'] ?? '' );
		if ( ! empty( $rule['german'] ) && ! self::is_german( $body ) ) {
			return self::fail( 'wrong_language' );
		}
		return self::check_body( $rule, $body, 0 );
	}

	/**
	 * A vague request: an update of the right page, or a short question back, both pass.
	 *
	 * @param array<string,mixed> $rule Rule.
	 * @param array<string,mixed> $turn Last turn.
	 * @param array<string,mixed> $site Snapshot.
	 * @return array{pass:bool, reason:string}
	 */
	private static function check_update_or_question( array $rule, array $turn, array $site ): array {
		$outcome = self::outcome( $turn );
		if ( 'asked' === $outcome || ( 'answer' === $outcome && self::asks_about_page( (string) ( $turn['content'] ?? '' ) ) ) ) {
			return self::pass();
		}
		return self::check_update( $rule, $turn, $site );
	}

	/**
	 * A question about a page can run past ASK_WORDS, as chat also says what it cannot change.
	 * It stays short enough that new text for the page, pasted into the reply, does not pass.
	 *
	 * @param string $content Reply.
	 * @return bool
	 */
	private static function asks_about_page( string $content ): bool {
		// A question mark that ends something, not the one inside an address.
		return self::words( $content ) < self::PAGE_ASK_WORDS && 1 === preg_match( '/\?(?![\w=&%#\/-])/u', $content );
	}

	/**
	 * Two drafts in one conversation, the second shorter than the first.
	 *
	 * @param array<int,array<string,mixed>> $turns Both turns.
	 * @return array{pass:bool, reason:string}
	 */
	private static function check_shorter( array $turns ): array {
		$bodies = [];
		foreach ( $turns as $turn ) {
			$plan = self::write_plan( $turn );
			if ( null === $plan ) {
				return self::fail( 'asked' === self::outcome( $turn ) ? 'asked_first' : 'no_drawer' );
			}
			$bodies[] = (string) ( $plan['content'] ?? $plan['new_content'] ?? '' );
		}
		return self::words( $bodies[ count( $bodies ) - 1 ] ) < self::words( $bodies[0] )
			? self::pass()
			: self::fail( 'too_long' );
	}

	/**
	 * The body checks shared by creates and updates.
	 *
	 * @param array<string,mixed> $rule     Rule.
	 * @param string              $body     Body in the drawer.
	 * @param int                 $original Words in the original body, 0 for a create.
	 * @return array{pass:bool, reason:string}
	 */
	private static function check_body( array $rule, string $body, int $original ): array {
		$words = self::words( $body );
		if ( $words < (int) ( $rule['words_min'] ?? 1 ) ) {
			return self::fail( 'too_short' );
		}
		if ( isset( $rule['words_max'] ) && $words > (int) $rule['words_max'] ) {
			return self::fail( 'too_long' );
		}
		if ( isset( $rule['within'] ) && $original > 0 && abs( $words - $original ) > $original * (float) $rule['within'] ) {
			return self::fail( $words < $original ? 'too_short' : 'too_long' );
		}
		if ( ! self::contains_all( $body, (array) ( $rule['keep'] ?? [] ) ) ) {
			return self::fail( 'lost_fact' );
		}
		if ( ! self::contains_all( $body, (array) ( $rule['all'] ?? [] ) ) ) {
			return self::fail( 'missing_fact' );
		}
		if ( ! self::contains_any( $body, (array) ( $rule['any'] ?? [] ) ) ) {
			return self::fail( 'missing_fact' );
		}
		foreach ( (array) ( $rule['absent'] ?? [] ) as $needle ) {
			if ( false !== mb_stripos( $body, (string) $needle ) ) {
				return self::fail( 'not_fixed' );
			}
		}
		if ( substr_count( self::plain( $body ), '?' ) < (int) ( $rule['questions'] ?? 0 ) ) {
			return self::fail( 'too_short' );
		}
		return self::pass();
	}

	/**
	 * The post or page plan in the drawer after a turn, or null (an SEO proposal is not one).
	 *
	 * @param array<string,mixed> $turn Turn.
	 * @return array<string,mixed>|null
	 */
	private static function write_plan( array $turn ): ?array {
		$plan = $turn['pending_plan'] ?? null;
		if ( ! is_array( $plan ) || 'seo' === ( $plan['plan_type'] ?? '' ) ) {
			return null;
		}
		return $plan;
	}

	/**
	 * Whether a text holds every needle, case-insensitively.
	 *
	 * @param string   $text    Text.
	 * @param string[] $needles Needles; none means true.
	 * @return bool
	 */
	private static function contains_all( string $text, array $needles ): bool {
		foreach ( $needles as $needle ) {
			if ( false === mb_stripos( $text, (string) $needle ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a text holds at least one needle, case-insensitively.
	 *
	 * @param string   $text    Text.
	 * @param string[] $needles Needles; none means true.
	 * @return bool
	 */
	private static function contains_any( string $text, array $needles ): bool {
		if ( [] === $needles ) {
			return true;
		}
		foreach ( $needles as $needle ) {
			if ( false !== mb_stripos( $text, (string) $needle ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A passing result.
	 *
	 * @return array{pass:bool, reason:string}
	 */
	private static function pass(): array {
		return [
			'pass'   => true,
			'reason' => '',
		];
	}

	/**
	 * A failing result.
	 *
	 * @param string $reason Reason code.
	 * @return array{pass:bool, reason:string}
	 */
	private static function fail( string $reason ): array {
		return [
			'pass'   => false,
			'reason' => $reason,
		];
	}
}
