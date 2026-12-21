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

use Plume\Telemetry\Surface;
use Plume\Voice\VoiceInjector;

/**
 * The voice prompt, then the site brief, then the post in context.
 *
 * Internal to Plume.
 *
 * @since NEXT_VERSION
 */
final class ChatSystemPrompt {

	/**
	 * Keep the injector and the way to build the site brief.
	 *
	 * The brief is a closure so that it is built only when the prompt needs it, after
	 * the voice prompt, and a subclass of the controller can still replace it.
	 *
	 * @since NEXT_VERSION
	 * @param VoiceInjector $injector   Builds the voice part of the prompt.
	 * @param \Closure      $site_brief Returns the site brief; injected so the closure can be replaced in controller subclasses without subclassing `ChatSystemPrompt`.
	 * @phpstan-param \Closure(): string $site_brief
	 */
	public function __construct( private readonly VoiceInjector $injector, private readonly \Closure $site_brief ) {}

	/**
	 * The system string of one turn.
	 *
	 * Ask Plume (editor_block) gets a text-editor instruction and no site brief. The
	 * caller has already checked that the user may read the context post.
	 *
	 * @since NEXT_VERSION
	 * @param int           $user_id         User whose voice settings apply.
	 * @param string        $surface         Plugin screen the request came from.
	 * @param int           $context_post_id Post in context, 0 for none.
	 * @param \WP_Post|null $context_post    That post, null for none.
	 * @return string
	 */
	public function build( int $user_id, string $surface, int $context_post_id, ?\WP_Post $context_post ): string {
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

		if ( $context_post instanceof \WP_Post ) {
			$system .= "\n\nCurrent context: You are working on a WordPress post titled '"
				. sanitize_text_field( $context_post->post_title )
				. "' (ID: {$context_post_id}). You MUST call get_post_content with post_id={$context_post_id} to retrieve the full content before answering any question about this post's body, text, or details beyond its title.";
		}

		return $system;
	}
}
