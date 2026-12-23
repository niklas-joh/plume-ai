<?php
/**
 * Turns Plume's history, tools and tool results into the AI Client's shapes.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Providers\WordPressAi;

use Plume\Providers\ProviderException;
use Plume\Providers\ProviderFactory;
use Plume\Tools\ToolWireFormat;
use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Providers\Models\DTO\ModelConfig;
use WordPress\AiClient\Tools\DTO\FunctionDeclaration;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What a conversation with tools sends to a provider connected in WordPress.
 *
 * A model message is replayed as it arrived, because its thinking signatures belong to it.
 * A history item is `role` plus either text in `content` or an SDK message array in `wp_ai`.
 *
 * @since NEXT_VERSION
 */
final class Conversation {

	// Plume's own translated sentence, going out as JSON, so nothing to escape.
	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	/**
	 * Key for the SDK messages array in a CompletionResponse raw payload.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	public const WP_AI_MESSAGES_KEY = 'wp_ai_messages';

	/**
	 * Key for the [provider id, model id] pair in a CompletionResponse raw payload and history items.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	public const WP_AI_MODEL_KEY = 'wp_ai_model';

	/**
	 * Prefix for a generated call id when the provider sends none.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	private const CALL_ID_PREFIX = 'wp_ai_call_';

	/**
	 * Most stored messages sent to a provider connected in WordPress, which bills the owner
	 * for the whole history on every turn.
	 *
	 * @since NEXT_VERSION
	 * @var int
	 */
	private const HISTORY_LIMIT = 20;

	/**
	 * How many old messages are dropped at a time.
	 *
	 * @since NEXT_VERSION
	 * @var int
	 */
	private const HISTORY_STEP = 6;

	/**
	 * The latest stored messages, at most HISTORY_LIMIT of them. Old ones are dropped in
	 * steps, so the start stays the same for a few turns and the provider can reuse it.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, mixed> $history Plume history items, oldest first.
	 * @return array<int, mixed>
	 */
	public static function recent( array $history ): array {
		$excess = count( $history ) - self::HISTORY_LIMIT;

		return $excess > 0 ? array_slice( $history, (int) ceil( $excess / self::HISTORY_STEP ) * self::HISTORY_STEP ) : $history;
	}

	/**
	 * A model config that asks Claude to store the request for reuse, or null when the SDK
	 * cannot carry the option.
	 *
	 * @since NEXT_VERSION
	 * @return ModelConfig|null
	 */
	public static function reuse_config(): ?ModelConfig {
		if ( ! class_exists( ModelConfig::class ) || ! method_exists( ModelConfig::class, 'setCustomOption' ) ) {
			return null;
		}

		$config = new ModelConfig();
		$config->setCustomOption( 'cache_control', [ 'type' => 'ephemeral' ] );

		return $config;
	}

	/**
	 * The SDK messages for a history. Blank text items are dropped, and so are replies before
	 * the first question: the AI Client refuses a conversation that starts with one.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, mixed> $messages Plume history items.
	 * @return array<int, Message>
	 * @throws ProviderException When an item has a shape that cannot be sent.
	 */
	public static function to_messages( array $messages ): array {
		$sdk = [];

		foreach ( $messages as $item ) {
			$role = is_array( $item ) ? ( $item['role'] ?? '' ) : '';

			if ( 'user' !== $role && 'assistant' !== $role ) {
				throw self::unsupported();
			}

			// Drop leading assistant messages (the AI Client refuses a conversation that starts with one).
			if ( [] === $sdk && 'assistant' === $role ) {
				continue;
			}

			// Drop leading user messages that consist only of tool results: they are orphaned
			// when the history window cut off the matching tool call. The AI Client would
			// reject a conversation that opens with responses to calls it never saw.
			if ( [] === $sdk && 'user' === $role && is_array( $item['wp_ai'] ?? null ) ) {
				$parts         = $item['wp_ai']['parts'] ?? [];
				$non_responses = array_filter( $parts, static fn( $p ) => ( $p['type'] ?? '' ) !== 'functionResponse' );
				if ( [] !== $parts && [] === array_values( $non_responses ) ) {
					continue;
				}
			}

			if ( is_array( $item['wp_ai'] ?? null ) ) {
				$sdk[] = Message::fromArray( self::with_object_arguments( $item['wp_ai'] ) );
				continue;
			}

			if ( ! is_string( $item['content'] ?? null ) ) {
				throw self::unsupported();
			}

			if ( '' === trim( $item['content'] ) ) {
				continue;
			}

			$sdk[] = Message::fromArray(
				[
					'role'  => 'user' === $role ? 'user' : 'model',
					'parts' => [
						[
							'channel' => 'content',
							'type'    => 'text',
							'text'    => $item['content'],
						],
					],
				]
			);
		}

		return $sdk;
	}

	/**
	 * The SDK declarations for Plume's canonical tools.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, array<string, mixed>> $tools Canonical tools.
	 * @return array<int, FunctionDeclaration>
	 */
	public static function to_declarations( array $tools ): array {
		return array_map(
			static fn( array $tool ): FunctionDeclaration => new FunctionDeclaration(
				$tool['name'],
				$tool['description'] ?? '',
				ToolWireFormat::schema( $tool['parameters'] ?? [] )
			),
			array_values( $tools )
		);
	}

	/**
	 * The user messages that answer the calls in a set of model messages.
	 *
	 * One message per model message that held calls, one response per call, in the same order.
	 * That satisfies providers that return each call as its own message and those that
	 * return them together.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, array<string, mixed>> $model_messages SDK message arrays from the answer.
	 * @param array<int|string, mixed>         $results        Tool results keyed by call id (see call_id()).
	 * @return array<int, array<string, mixed>> SDK message arrays.
	 */
	public static function tool_results( array $model_messages, array $results ): array {
		$messages = [];
		$position = 0;

		foreach ( $model_messages as $message ) {
			$parts = [];

			foreach ( $message['parts'] ?? [] as $part ) {
				if ( ! isset( $part['functionCall'] ) ) {
					continue;
				}

				$call = $part['functionCall'];
				$id   = self::call_id( $call, $position++ );

				// A missing id stays missing: the provider never issued the internal one.
				$response             = array_intersect_key(
					$call,
					[
						'id'   => true,
						'name' => true,
					]
				);
				$response['response'] = self::response_value( $results[ $id ] ?? [ 'error' => 'No result.' ] );

				$parts[] = [
					'channel'          => 'content',
					'type'             => 'functionResponse',
					'functionResponse' => $response,
				];
			}

			if ( [] !== $parts ) {
				$messages[] = [
					'role'  => 'user',
					'parts' => $parts,
				];
			}
		}

		return $messages;
	}

	/**
	 * The id Plume knows a call by. Some providers send none.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $call     A `functionCall` array.
	 * @param int                  $position Position of the call among all calls of the answer, from 0.
	 * @return string
	 */
	public static function call_id( array $call, int $position ): string {
		$id = (string) ( $call['id'] ?? '' );

		return '' !== $id ? $id : self::CALL_ID_PREFIX . $position;
	}

	/**
	 * The refusal for something that cannot be sent to a connected provider.
	 *
	 * @since NEXT_VERSION
	 * @return ProviderException
	 */
	public static function unsupported(): ProviderException {
		return new ProviderException(
			__( 'Plume cannot send this kind of message to the AI provider connected in WordPress.', 'plume' ),
			ProviderFactory::AI_CLIENT_SLUG,
			422,
			[],
			null,
			'ai_client_unsupported'
		);
	}

	/**
	 * Give a call without arguments an empty object: the OpenAI plugin would send `null`.
	 *
	 * @param array<string, mixed> $message An SDK message array.
	 * @return array<string, mixed>
	 */
	private static function with_object_arguments( array $message ): array {
		foreach ( $message['parts'] ?? [] as $index => $part ) {
			if ( isset( $part['functionCall'] ) && empty( $part['functionCall']['args'] ) ) {
				$message['parts'][ $index ]['functionCall']['args'] = new \stdClass();
			}
		}

		return $message;
	}

	/**
	 * A tool result as a value that encodes to a JSON object or array.
	 *
	 * @param mixed $result What the tool returned.
	 * @return array<mixed>|object
	 */
	private static function response_value( $result ): array|object {
		$json  = wp_json_encode( $result );
		$value = is_string( $json ) ? json_decode( $json ) : null;

		if ( [] === $value ) {
			return new \stdClass();
		}

		return is_array( $value ) || is_object( $value ) ? $value : [ 'error' => 'The result could not be read.' ];
	}

	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
}
