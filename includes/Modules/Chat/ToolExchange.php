<?php
/**
 * Reads the tool calls in a provider reply and writes them back into the history.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Providers\CompletionResponse;
use Plume\Providers\WordPressAi\Conversation;

/**
 * Each provider's wire format for one round of tool calls and their results.
 *
 * Internal to Plume.
 *
 * @since NEXT_VERSION
 */
final class ToolExchange {

	/**
	 * Extract every tool call from a provider response in a normalised shape.
	 *
	 * Claude exposes tool_use blocks in raw['content']; Gemini exposes functionCall
	 * parts in raw['data']. Gemini frequently omits call ids, so the tool name is
	 * used as the result key — append_tool_exchange applies the same id-or-name
	 * rule when matching results back to functionResponse parts.
	 *
	 * @since 1.9.0
	 * @param CompletionResponse $response      Provider response flagged as a tool call.
	 * @param string             $provider_slug Provider identifier.
	 * @return array<int, array{id: string, name: string, input: array, thoughtSignature?: string}> Normalised tool calls.
	 */
	public static function extract_tool_calls( CompletionResponse $response, string $provider_slug ): array {
		$tool_uses = [];

		if ( 'gemini' === $provider_slug ) {
			$raw_parts = $response->raw['data']['candidates'][0]['content']['parts'] ?? [];
			foreach ( $raw_parts as $part ) {
				if ( ! isset( $part['functionCall'] ) ) {
					continue;
				}
				$fc          = $part['functionCall'];
				$tool_uses[] = [
					'id'    => $fc['id'] ?? $fc['name'],
					'name'  => $fc['name'],
					'input' => $fc['args'] ?? [],
				];
			}
		} else {
			// Proxy responses set raw['content'] to a string; only iterate when it's an array.
			$raw_content = $response->raw['content'] ?? [];
			foreach ( \is_array( $raw_content ) ? $raw_content : [] as $block ) {
				if ( ( $block['type'] ?? '' ) === 'tool_use' ) {
					$tool_uses[] = [
						'id'    => $block['id'],
						'name'  => $block['name'],
						'input' => $block['input'] ?? [],
					];
				}
			}
		}

		// Fall back to the normalised proxy tool call(s) if raw parsing found nothing.
		// CompletionResponse::first_and_all_tool_calls_from_proxy() handles the tool_calls (plural) /
		// tool_call (singular) contract; older responses expose only the singular tool_call property.
		if ( empty( $tool_uses ) ) {
			[ , $all_tool_calls ] = CompletionResponse::first_and_all_tool_calls_from_proxy( $response->raw );
			if ( empty( $all_tool_calls ) && null !== $response->tool_call ) {
				$all_tool_calls = [ $response->tool_call ];
			}
			foreach ( $all_tool_calls as $tc ) {
				$normalised_call = [
					'id'    => $tc['id'] ?? '',
					'name'  => $tc['name'] ?? '',
					'input' => $tc['arguments'] ?? [],
				];
				// Gemini-only: carried through so append_tool_exchange() can replay it on the
				// functionCall part; Gemini 3.x rejects a replay that omits it.
				if ( ! empty( $tc['thoughtSignature'] ) ) {
					$normalised_call['thoughtSignature'] = $tc['thoughtSignature'];
				}
				$tool_uses[] = $normalised_call;
			}
		}

		return $tool_uses;
	}

	/**
	 * Append a complete tool exchange (assistant tool call + user tool result) to the message history.
	 *
	 * @since 1.0.0
	 * @param array              $messages      Existing message history.
	 * @param string             $provider_slug Provider identifier.
	 * @param CompletionResponse $tool_response The provider response that triggered tool execution.
	 * @param array              $tool_results  Tool results keyed by tool_use/call id.
	 * @return array Updated message history.
	 */
	public static function append_tool_exchange(
		array $messages,
		string $provider_slug,
		CompletionResponse $tool_response,
		array $tool_results
	): array {
		$tool_call = $tool_response->tool_call;

		// Full ordered set of executed tool calls — every one must be written back so the
		// model sees all results next turn and does not re-request calls 2..N (#898).
		$all_tool_calls = self::extract_tool_calls( $tool_response, $provider_slug );

		// Convenience: result for the primary (first) tool call.
		$first_result        = reset( $tool_results );
		$default_result      = $tool_results[ $tool_call['id'] ] ?? ( ! empty( $first_result ) ? $first_result : [] );
		$default_result_json = self::encode_result( $default_result );

		switch ( $provider_slug ) {
			case 'claude':
				$raw_content = $tool_response->raw['content'] ?? [];
				// A model that thinks (Claude Sonnet 5.5) expects its thinking blocks back, unchanged
				// and in order, with the tool results. On the managed route the Worker returns the whole
				// assistant turn as `assistant_content`, because `content` is only its text. Without
				// thinking the field is absent and the turn is rebuilt from the tool calls, as before.
				$assistant_content = $tool_response->raw['assistant_content'] ?? null;
				if ( is_array( $assistant_content ) && [] !== $assistant_content ) {
					$raw_content = array_values( array_filter( $assistant_content, 'is_array' ) );
				}
				// PHP json_decode converts {} to [] for empty objects.
				// Claude requires tool_use.input to be a JSON object (dictionary), not an array.
				if ( is_array( $raw_content ) ) {
					foreach ( $raw_content as &$block ) {
						if ( ( $block['type'] ?? '' ) === 'tool_use' && ( $block['input'] ?? null ) === [] ) {
							$block['input'] = new \stdClass();
						}
					}
					unset( $block );
				}
				// Proxy normalises content to a flat string; reconstruct the tool_use block so Claude
				// receives a valid assistant turn when the next message contains tool_result blocks.
				$has_tool_use_block = is_array( $raw_content ) && ! empty(
					array_filter( $raw_content, fn( $b ) => ( $b['type'] ?? '' ) === 'tool_use' )
				);
				if ( ! $has_tool_use_block ) {
					// Rebuild one tool_use block per executed call so parallel calls 2..N survive (#898).
					$raw_content = [];
					foreach ( $all_tool_calls as $tc ) {
						$tool_input    = ! empty( $tc['input'] ) ? (object) $tc['input'] : new \stdClass();
						$raw_content[] = [
							'type'  => 'tool_use',
							'id'    => $tc['id'],
							'name'  => $tc['name'],
							'input' => $tool_input,
						];
					}
					// Fall back to the primary tool call if extraction yielded nothing.
					if ( empty( $raw_content ) ) {
						$tool_input  = ! empty( $tool_call['arguments'] ) ? (object) $tool_call['arguments'] : new \stdClass();
						$raw_content = [
							[
								'type'  => 'tool_use',
								'id'    => $tool_call['id'],
								'name'  => $tool_call['name'],
								'input' => $tool_input,
							],
						];
					}
				}
				$messages[] = [
					'role'    => 'assistant',
					'content' => $raw_content,
				];
				// Build one tool_result entry for every tool_use block in the assistant turn.
				$result_blocks = [];
				foreach ( $raw_content as $block ) {
					if ( ( $block['type'] ?? '' ) !== 'tool_use' ) {
						continue;
					}
					$tu_id           = $block['id'];
					$tu_result       = $tool_results[ $tu_id ] ?? [];
					$result_blocks[] = [
						'type'        => 'tool_result',
						'tool_use_id' => $tu_id,
						'content'     => self::encode_result( $tu_result ),
					];
				}
				// Fall back to the primary result if raw content had no tool_use blocks.
				if ( empty( $result_blocks ) ) {
					$result_blocks[] = [
						'type'        => 'tool_result',
						'tool_use_id' => $tool_call['id'],
						'content'     => $default_result_json,
					];
				}
				$messages[] = [
					'role'    => 'user',
					'content' => $result_blocks,
				];
				break;

			case 'openai':
			case 'grok':
				// Emit one tool_calls[] entry per executed call so calls 2..N are not dropped (#898).
				$tool_calls_payload = [];
				foreach ( $all_tool_calls as $tc ) {
					$tool_calls_payload[] = [
						'id'       => $tc['id'],
						'type'     => 'function',
						'function' => [
							'name'      => $tc['name'],
							'arguments' => \wp_json_encode( $tc['input'] ),
						],
					];
				}
				// Fall back to the primary tool call if extraction yielded nothing.
				if ( empty( $tool_calls_payload ) ) {
					$tool_calls_payload[] = [
						'id'       => $tool_call['id'],
						'type'     => 'function',
						'function' => [
							'name'      => $tool_call['name'],
							'arguments' => \wp_json_encode( $tool_call['arguments'] ),
						],
					];
				}
				$messages[] = [
					'role'       => 'assistant',
					'tool_calls' => $tool_calls_payload,
				];
				// One tool result message per tool_call_id.
				foreach ( $tool_calls_payload as $tc_entry ) {
					$tc_id      = $tc_entry['id'];
					$tc_result  = $tool_results[ $tc_id ] ?? $default_result;
					$messages[] = [
						'role'         => 'tool',
						'tool_call_id' => $tc_id,
						'content'      => self::encode_result( $tc_result ),
					];
				}
				break;

			case 'gemini':
				// Collect all functionCall parts from the raw Gemini response.
				$raw_parts      = $tool_response->raw['data']['candidates'][0]['content']['parts'] ?? [];
				$function_calls = array_values( array_filter( $raw_parts, fn( $p ) => isset( $p['functionCall'] ) ) );
				// Proxy responses carry no raw candidates (raw is the Worker's normalised
				// shape) — rebuild one functionCall part per executed call from
				// $all_tool_calls (mirrors the Claude branch's #898 multi-call fix),
				// forwarding thoughtSignature when the Worker captured one; Gemini 3.x
				// rejects a replayed functionCall part that omits it.
				if ( empty( $function_calls ) ) {
					$function_calls = array_map(
						static function ( array $tc ): array {
							$part = [
								'functionCall' => [
									'id'   => $tc['id'],
									'name' => $tc['name'],
									'args' => $tc['input'],
								],
							];
							if ( ! empty( $tc['thoughtSignature'] ) ) {
								$part['thoughtSignature'] = $tc['thoughtSignature'];
							}
							return $part;
						},
						$all_tool_calls
					);
				}
				$messages[]     = [
					'role'  => 'model',
					'parts' => $function_calls,
				];
				$response_parts = [];
				foreach ( $function_calls as $fc_part ) {
					$fc               = $fc_part['functionCall'];
					$fc_id            = $fc['id'] ?? $fc['name'];
					$result           = $tool_results[ $fc_id ] ?? [];
					$response_parts[] = [
						'functionResponse' => [
							'id'       => $fc_id,
							'name'     => $fc['name'],
							// json_encode turns [] into a JSON array; Gemini requires response to be an object.
							'response' => empty( $result ) ? new \stdClass() : $result,
						],
					];
				}
				$messages[] = [
					'role'  => 'user',
					'parts' => $response_parts,
				];
				break;

			case 'wp_ai':
				$model_messages = $tool_response->raw[ Conversation::WP_AI_MESSAGES_KEY ] ?? [];
				$model          = $tool_response->raw[ Conversation::WP_AI_MODEL_KEY ] ?? null;
				foreach ( $model_messages as $message ) {
					$item       = [
						'role'  => 'assistant',
						'wp_ai' => $message,
					];
					$messages[] = null === $model ? $item : $item + [ Conversation::WP_AI_MODEL_KEY => $model ];
				}
				foreach ( Conversation::tool_results( $model_messages, $tool_results ) as $message ) {
					$messages[] = [
						'role'  => 'user',
						'wp_ai' => $message,
					];
				}
				break;

			default:
				$messages[] = [
					'role'    => 'user',
					'content' => 'Tool result: ' . $default_result_json,
				];
		}

		return $messages;
	}

	/**
	 * A tool result as the text the model reads.
	 *
	 * Unescaped, so it sees real characters and addresses, not \uXXXX and \/, which also
	 * keeps a post in any script close to its own size.
	 *
	 * The return type mirrors wp_json_encode (string|false). The false path is unreachable
	 * for the well-formed arrays tool results always are, so callers assign to string safely.
	 *
	 * @since NEXT_VERSION
	 * @param array $result Tool result.
	 * @return string|false
	 */
	private static function encode_result( array $result ): string|false {
		return \wp_json_encode( $result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}
}
