<?php
/**
 * Builds the system prompt of a chat turn.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\PageEdit\PageEditing;
use Plume\Telemetry\Surface;
use Plume\Tools\ToolRegistry;
use Plume\Voice\VoiceInjector;

/**
 * The voice prompt, then the site brief, then the post in context.
 *
 * Internal to Plume.
 *
 * @since 2.6.0
 */
final class ChatSystemPrompt {

	/**
	 * Maximum character length passed to SiteBrief::clean() for the context post title.
	 *
	 * @since 2.7.0
	 */
	private const CONTEXT_TITLE_MAX_LENGTH = 200;

	/**
	 * Keep the injector and the way to build the site brief.
	 *
	 * The brief is a closure so that it is built only when the prompt needs it, after
	 * the voice prompt, and a subclass of the controller can still replace it.
	 *
	 * @since 2.6.0
	 * @param VoiceInjector $injector   Builds the voice part of the prompt.
	 * @param \Closure      $site_brief Returns the site brief; called only when the prompt needs it.
	 * @phpstan-param \Closure(): string $site_brief
	 */
	public function __construct( private readonly VoiceInjector $injector, private readonly \Closure $site_brief ) {}

	/**
	 * The system string of one turn.
	 *
	 * Ask Plume (editor_block) gets a text-editor instruction and no site brief. The
	 * caller has already checked that the user may read the context post.
	 *
	 * @since 2.6.0
	 * @param int           $user_id         User whose voice settings apply.
	 * @param string        $surface         Plugin screen the request came from.
	 * @param int           $context_post_id Post in context, 0 for none.
	 * @param \WP_Post|null $context_post    That post, null for none.
	 * @param bool          $changes_post    Whether a change to it is made in the post itself; since NEXT_VERSION.
	 * @return string
	 */
	public function build( int $user_id, string $surface, int $context_post_id, ?\WP_Post $context_post, bool $changes_post = false ): string {
		$is_text_edit = Surface::EDITOR_BLOCK === $surface;

		$system = $this->injector->build_system_prompt(
			$is_text_edit
				? 'You are a text editor inside the WordPress block editor. You only change the text the user gives you. You have no tools and no access to posts, images or settings: never ask which post it is, never mention post IDs, tools or images, and never act as a chat assistant.'
				: '',
			$user_id,
			$context_post_id,
			$surface
		);

		// The stable text first (voice, site brief), the per conversation line last.
		if ( ! $is_text_edit ) {
			$brief = ( $this->site_brief )();
			if ( '' !== $brief ) {
				$system .= "\n\n" . $brief;
			}
		}

		if ( $context_post instanceof \WP_Post && ! in_array( $context_post->post_type, ToolRegistry::site_post_types(), true ) ) {
			$system .= "\n\nCurrent context: The user has a post open whose type you are not allowed to read. If they ask about it, say so, and that it can be allowed in Plume Settings, under What Plume can work on.";
		} elseif ( $context_post instanceof \WP_Post ) {
			$kind = 'page' === $context_post->post_type ? 'page' : 'post';
			// Plain text, so cleaned like the site brief's titles: no HTML entities, and no quote to end the title early.
			$system .= "\n\nCurrent context: You are working on a WordPress {$kind} titled '"
				. str_replace( "'", "\u{2019}", SiteBrief::clean( $context_post->post_title, self::CONTEXT_TITLE_MAX_LENGTH ) )
				. "' (ID: {$context_post_id}). You MUST call get_post_content with post_id={$context_post_id} to retrieve the full content before answering any question about this {$kind}'s body, text, or details beyond its title.";
			if ( $changes_post ) {
				// The change is worked out from what is on the person's screen, so the saved copy is not read first.
				$system .= " It is open in the editor beside this chat. For a change to its words or blocks, do not read it first and do not write the new text anywhere: call plan_update with post_id={$context_post_id}, a short description in changes and content and base_version set to empty strings, and the change is made "
					. ( 'page' === $kind ? 'on the page.' . PageEditing::chat_rules( $context_post, $user_id ) : 'in the post.' );
			}
		}

		return $system;
	}
}
