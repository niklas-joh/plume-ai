<?php
/**
 * The requests that write a whole post.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Content;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Modules\Chat\ProseDraft;
use Plume\Providers\CompletionRequest;
use Plume\Providers\ProviderInterface;
use Plume\Tiers\TierManager;
use Plume\Tiers\WorkerConfig;
use Plume\Tools\ToolPermissions;
use Plume\Tools\ToolRegistry;
use Plume\Voice\VoiceInjector;

/**
 * One place for how a post is asked for, so background drafts and the chat starter are
 * priced and shaped the same.
 *
 * @since 2.6.0
 */
final class PostDrafting {

	/**
	 * Output-token ceiling for one generated post.
	 *
	 * Sized for the longest option (1200 to 1800 words, with Markdown and non-English
	 * text needing more tokens per word). A lower ceiling cut long drafts off
	 * mid-sentence. This is a ceiling, not a cost: billing is on tokens actually
	 * produced, and the managed service caps every plan above this value.
	 *
	 * @since 2.6.0
	 * @var int
	 */
	public const MAX_OUTPUT_TOKENS = 4096;

	/**
	 * HTTP timeout in seconds for one generation request.
	 *
	 * A full 4096-token draft takes about 55 s at ~78 tokens/s and 80 to 100 s on slower
	 * models, so the 60 s default cut long drafts off. Hosts and CDNs that close
	 * connections sooner are unaffected by this value; streaming is the fix for those.
	 *
	 * @since 2.6.0
	 * @var int
	 */
	public const REQUEST_TIMEOUT = 120;

	/**
	 * Sampling temperature for a post.
	 */
	private const TEMPERATURE = 0.7;

	/**
	 * Longest text above the title that is dropped as a lead-in, such as "Here is your post:".
	 */
	private const LEAD_IN_BYTES = 80;

	/**
	 * What the chat starter asks for. The person's brief follows it, so a cut only ever takes the brief.
	 */
	private const STARTER_INSTRUCTIONS = 'Write a complete blog post from the brief below, in Markdown. '
		. 'The first line is "# " followed by the title, then only the body: no preamble, no closing remarks and no code fence around the post. '
		. 'Use ## for main section headings and ### for sub-headings. '
		. "Write 600 to 900 words unless the brief asks for another length.\n\nBrief:\n";

	/**
	 * Whether the person may have a new post drafted on this site.
	 *
	 * @since 2.6.0
	 * @param ToolRegistry $registry The registry that holds the site's tool settings.
	 * @return bool
	 */
	public static function is_allowed( ToolRegistry $registry ): bool {
		if ( ! $registry->is_available( 'plan_post' ) || ! in_array( 'post', $registry->allowed_post_types(), true ) ) {
			return false;
		}
		return ToolPermissions::may_create( 'post' );
	}

	/**
	 * Build the request that asks a provider for a post.
	 *
	 * @since 2.6.0
	 * @since NEXT_VERSION Takes a model.
	 * @param string            $prompt   The user message.
	 * @param int               $user_id  The person the post is for, whose voice settings apply.
	 * @param ProviderInterface $provider The provider the request is for.
	 * @param string            $title    Post title, or '' when the answer is to give it.
	 * @param string            $surface  Plugin screen, for usage statistics.
	 * @param string            $model    Model to ask for, or '' for the provider's default.
	 * @return CompletionRequest
	 */
	public static function request( string $prompt, int $user_id, ProviderInterface $provider, string $title, string $surface, string $model = '' ): CompletionRequest {
		return new CompletionRequest(
			messages:    [
				[
					'role'    => 'user',
					'content' => $prompt,
				],
			],
			system:      ( new VoiceInjector() )->build_system_prompt( 'Post generation', $user_id ),
			model:       '' !== $model ? $model : $provider->get_default_model(),
			temperature: self::TEMPERATURE,
			max_tokens:  self::MAX_OUTPUT_TOKENS,
			timeout:     self::REQUEST_TIMEOUT,
			metadata:    [
				'feature'    => 'generator',
				'post_title' => $title,
				'surface'    => $surface,
			]
		);
	}

	/**
	 * The instruction that asks the provider to write a post from a title.
	 *
	 * @since 2.6.0
	 * @param string $title    Post title.
	 * @param string $keywords Keywords to include, or ''.
	 * @param string $tone     Tone of voice.
	 * @param string $length   short, medium or long. Anything else is medium.
	 * @return string
	 */
	public static function build_prompt( string $title, string $keywords, string $tone, string $length ): string {
		$length_map = [
			'short'  => "300\u{2013}500",
			'medium' => "600\u{2013}900",
			'long'   => "1200\u{2013}1800",
		];
		$word_count = $length_map[ $length ] ?? "600\u{2013}900";

		return "Write a complete blog post with the following specifications:\n\n"
			. "Title: {$title}\n"
			. ( '' !== $keywords ? "Keywords to include: {$keywords}\n" : '' )
			. "Tone: {$tone}\n"
			. "Length: approximately {$word_count} words\n\n"
			. 'Write the post in Markdown. Use ## for main section headings and ### for sub-headings. '
			. "Return only the post body \u{2014} no title, no preamble, no code fence around the post.";
	}

	/**
	 * The user message of the chat starter: the instructions, then the person's brief.
	 *
	 * A brief that would take the message past what the managed service reads loses its end. The returned 'cut'
	 * flag tells the caller whether that happened, so it does not need to re-derive it.
	 *
	 * @since 2.6.0
	 * @param string $brief What the person typed.
	 * @return array{prompt: string, cut: bool}
	 */
	public static function starter_prompt( string $brief ): array {
		$brief = trim( $brief );
		$limit = WorkerConfig::known( TierManager::get_user_tier() )['limits']['generator']['user_bytes'];
		$room  = max( 0, $limit - strlen( self::STARTER_INSTRUCTIONS ) );
		$cut   = strlen( $brief ) > $room;
		if ( $cut ) {
			// Not mb_strcut(), which needs the mbstring extension. The pattern drops a character the cut split.
			$brief = (string) preg_replace( '/[\xC0-\xFF][\x80-\xBF]*$/', '', substr( $brief, 0, $room ) );
		}
		return [
			'prompt' => self::STARTER_INSTRUCTIONS . $brief,
			'cut'    => $cut,
		];
	}

	/**
	 * Read the answer to starter_prompt() into a title and a Markdown body.
	 *
	 * @since 2.6.0
	 * @param string $markdown The provider's answer.
	 * @return array{title: string, body: string}
	 */
	public static function read( string $markdown ): array {
		// Only a short lead-in may come before the title. A later "# " belongs to the post, and the text above it must not be lost.
		$has_title = 1 === preg_match( '/^#[ \t]+(.+)$/m', $markdown, $found, PREG_OFFSET_CAPTURE );
		$lead_in   = $has_title ? trim( substr( $markdown, 0, $found[0][1] ) ) : '';
		if ( $has_title && strlen( $lead_in ) <= self::LEAD_IN_BYTES && ! str_contains( $lead_in, "\n" ) ) {
			$title = trim( str_replace( '**', '', $found[1][0] ), "# \t\r" );
			if ( '' !== $title ) {
				return [
					'title' => $title,
					'body'  => trim( substr( $markdown, $found[0][1] + strlen( $found[0][0] ) ) ),
				];
			}
		}
		return ProseDraft::split( $markdown );
	}
}
