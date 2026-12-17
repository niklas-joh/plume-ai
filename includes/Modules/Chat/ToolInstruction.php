<?php
/**
 * Names the tool the model must call next, in place of a forced tool choice.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure helper: builds one instruction and attaches it to a Claude shaped message history.
 *
 * Anthropic withdrew `tool_choice` of `any` and `tool` on Claude Sonnet 5.5, Claude Opus 5.5 and
 * the Fable and Mythos 5.x models (HTTP 400), and documents an explicit instruction that names
 * the tool as the replacement. The chat loop uses this on the one iteration where it narrows the
 * tool list to `submit_post_content` and used to force it.
 *
 * Two rules from Anthropic's guidance for these models, kept here so they are not undone later:
 *  - The instruction goes on the one iteration that needs it. Text placed directly after a tool
 *    result is read as a possible prompt injection when it repeats, so never add it after every
 *    tool result.
 *  - It states plainly what is required. No threats and no capitals.
 *
 * Only the Claude shaped history is handled. OpenAI and Gemini still honour a forced choice, so
 * for them append() returns null and the caller keeps forcing exactly as before. That also keeps
 * the Worker's action count right: a trailing plain user message would make a tool result
 * continuation look like a new user action (plume-proxy usageBreakdown.ts countsAsAction()),
 * whereas a text block beside the `tool_result` blocks does not.
 *
 * No WordPress function is called, so the plain PHP verifier can load it.
 *
 * @since NEXT_VERSION
 */
final class ToolInstruction {

	/**
	 * Build the instruction for one tool.
	 *
	 * The wording and the tool name are constants of the plugin: nothing a user or a post
	 * contains can reach it. It is model facing text, like the system prompt, and is not translated.
	 *
	 * @since NEXT_VERSION
	 * @param string $tool_name Name of the tool the model must call.
	 * @return string
	 */
	public static function for_tool( string $tool_name ): string {
		return 'For this turn you must call the ' . $tool_name . ' tool, and it is the only tool available. '
			. 'Start your response with that call, with nothing written before it. '
			. 'Do not answer in plain text and do not ask a question first.';
	}

	/**
	 * Attach the instruction to the last message of a Claude shaped history.
	 *
	 * The last message is the user turn that carries the `tool_result` blocks, so the text block
	 * goes after them, which is the order the API requires. The history passed in is not changed
	 * and the result is meant for one request only: it is never stored and never carried to a
	 * later iteration.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, array<string, mixed>> $messages      Message history, ending with a tool exchange.
	 * @param string                           $provider_slug Provider identifier the history is shaped for.
	 * @param string                           $instruction   Text from for_tool().
	 * @return array<int, array<string, mixed>>|null The history with the instruction, or null when the
	 *                                               history is not Claude shaped and the caller should
	 *                                               keep forcing the tool.
	 */
	public static function append( array $messages, string $provider_slug, string $instruction ): ?array {
		if ( 'claude' !== $provider_slug || '' === $instruction || [] === $messages ) {
			return null;
		}

		$last_key = array_key_last( $messages );
		$last     = $messages[ $last_key ];

		if ( 'user' !== ( $last['role'] ?? '' ) || ! is_array( $last['content'] ?? null ) ) {
			return null;
		}

		$has_tool_result = false;
		foreach ( $last['content'] as $block ) {
			if ( is_array( $block ) && 'tool_result' === ( $block['type'] ?? '' ) ) {
				$has_tool_result = true;
				break;
			}
		}
		if ( ! $has_tool_result ) {
			return null;
		}

		$last['content'][]     = [
			'type' => 'text',
			'text' => $instruction,
		];
		$messages[ $last_key ] = $last;

		return $messages;
	}
}
