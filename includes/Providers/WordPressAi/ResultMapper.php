<?php
/**
 * Turns a WordPress AI Client result into Plume's own image and text value objects.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Providers\WordPressAi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Providers\CompletionResponse;
use Plume\Providers\GeneratedImage;
use Plume\Providers\ProviderException;
use Plume\Providers\ProviderFactory;

/**
 * The one place that reads the AI Client's own types.
 *
 * Kept apart from the provider and the client so the mapping can be tested without
 * the SDK installed: every object it reads is taken duck-typed, through
 * `method_exists()`, rather than by class name. That is deliberate. Plume runs on
 * WordPress 6.9 as well, where none of these classes exist, and a type declaration
 * naming one would turn a mapping bug into a fatal the moment the method is called
 * on the wrong object.
 *
 * @since 2.4.0
 */
final class ResultMapper {

	// Messages below are plain text in a JSON body, never HTML, so escaping them would
	// put entities in the response. Suppressed as at GeneratedImage.php:64.
	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	/**
	 * Largest base64 payload accepted from the AI Client, in bytes.
	 *
	 * Checked before `base64_decode()`, not after, because decoding is what allocates,
	 * so an oversized response would be a fatal rather than an error the owner can
	 * read. 16 MB encoded is about 12 MB of image, well above what a model returns.
	 *
	 * @since 2.4.0
	 * @var int
	 */
	public const MAX_ENCODED_BYTES = 16 * 1024 * 1024;

	/**
	 * Provider slug used in the exceptions raised here.
	 *
	 * Taken from the factory rather than written out again, because the factory is
	 * what resolves the slug a request is routed by. A second copy of the literal is
	 * how a renamed provider ends up reported under its old name.
	 *
	 * @since 2.4.0
	 * @var string
	 */
	private const SLUG = ProviderFactory::AI_CLIENT_SLUG;

	/**
	 * Map the first image in a result to a GeneratedImage.
	 *
	 * @since 2.4.0
	 * @param object $result A GenerativeAiResult from the AI Client.
	 * @return GeneratedImage
	 * @throws ProviderException When the result carries no usable inline image.
	 */
	public static function first_image( object $result ): GeneratedImage {
		if ( ! method_exists( $result, 'toFiles' ) ) {
			// Not translated: no site owner can act on it, and it means Plume is
			// calling an SDK whose shape it does not recognise.
			throw self::invalid_response( 'The WordPress AI Client returned a result Plume does not recognise' );
		}

		$files = $result->toFiles();

		if ( ! is_array( $files ) || [] === $files ) {
			self::refuse_failed_answer( $result );
			throw self::invalid_response( __( 'The AI did not return an image. Please try again.', 'plume' ) );
		}

		return self::to_generated_image( reset( $files ) );
	}

	/**
	 * Largest text accepted from the AI Client, in bytes.
	 *
	 * The caller's token limit already bounds a well behaved provider. This bounds a
	 * provider plugin that ignores it, because the text is stored and displayed. Over the
	 * limit fails rather than truncates, since a cut-off post would be saved as a draft.
	 *
	 * @since 2.5.0
	 * @var int
	 */
	public const MAX_TEXT_BYTES = 1024 * 1024;

	/**
	 * Map a text result to a CompletionResponse.
	 *
	 * The text is returned as the provider wrote it. Callers already sanitise model output
	 * before it is saved or shown, exactly as for the native providers, and altering it here
	 * would make the two routes disagree. The model id is kept only when it has the shape of
	 * one, because it is shown to the owner and sent in usage events.
	 *
	 * Anything unexpected while reading, such as `toText()` raising because there is no content
	 * text, becomes a final `invalid_response` with a sentence Plume wrote.
	 *
	 * @since 2.5.0
	 * @param object $result A GenerativeAiResult from the AI Client.
	 * @return CompletionResponse
	 * @throws ProviderException When the result carries no text, or too much.
	 */
	public static function text_response( object $result ): CompletionResponse {
		try {
			return self::read_text( $result );
		} catch ( ProviderException $e ) {
			throw $e;
		} catch ( \Throwable ) {
			throw new ProviderException( __( 'The AI did not return any text. Please try again.', 'plume' ), self::SLUG, 0, [], null, 'invalid_response' );
		}
	}

	/**
	 * Map a conversation result: its text, its tool calls and the messages to replay.
	 *
	 * `raw['wp_ai_messages']` holds every candidate as its own message, unchanged, because
	 * providers differ in how they split an answer and want it back as they sent it.
	 * `raw['wp_ai_model']` is the `[provider id, model id]` that wrote it.
	 *
	 * @since 2.6.0
	 * @param object $result A GenerativeAiResult from the AI Client.
	 * @return CompletionResponse
	 * @throws ProviderException When the result carries no text and no call, or too much.
	 */
	public static function conversation_response( object $result ): CompletionResponse {
		try {
			return self::read_conversation( $result );
		} catch ( ProviderException $e ) {
			throw $e;
		} catch ( \Throwable ) {
			throw new ProviderException( __( 'The AI did not return any text. Please try again.', 'plume' ), self::SLUG, 0, [], null, 'invalid_response' );
		}
	}

	/**
	 * Read the candidates of a conversation result.
	 *
	 * @since 2.6.0
	 * @param object $result A GenerativeAiResult from the AI Client.
	 * @return CompletionResponse
	 * @throws ProviderException When the result is not recognised or carries nothing usable.
	 */
	private static function read_conversation( object $result ): CompletionResponse {
		if ( ! method_exists( $result, 'getCandidates' ) ) {
			throw self::invalid_response( 'The WordPress AI Client returned a result Plume does not recognise' );
		}

		$messages = [];
		$calls    = [];
		$texts    = [];
		$cut_off  = false;

		self::refuse_failed_answer( $result );

		foreach ( $result->getCandidates() as $candidate ) {
			$cut_off = $cut_off || self::stopped_at_limit( $candidate );

			$message = $candidate->getMessage()->toArray();

			if ( [] === $message['parts'] ) {
				continue;
			}

			$messages[] = $message;
			$text       = '';

			foreach ( $message['parts'] as $part ) {
				if ( isset( $part['functionCall'] ) ) {
					$call    = $part['functionCall'];
					$args    = $call['args'] ?? [];
					$calls[] = [
						'id'        => Conversation::call_id( $call, count( $calls ) ),
						'name'      => (string) ( $call['name'] ?? '' ),
						'arguments' => is_array( $args ) || is_object( $args ) ? (array) $args : [],
					];
				} elseif ( 'content' === ( $part['channel'] ?? '' ) && isset( $part['text'] ) ) {
					$text .= $part['text'];
				}
			}

			if ( '' !== $text ) {
				$texts[] = $text;
			}
		}

		$content = implode( "\n\n", $texts );

		if ( '' === $content && [] === $calls ) {
			throw self::invalid_response( __( 'The AI did not return any text. Please try again.', 'plume' ) );
		}

		// The messages hold the text too, so this bounds both.
		$encoded = wp_json_encode( $messages );

		if ( ! is_string( $encoded ) || strlen( $encoded ) > self::MAX_TEXT_BYTES ) {
			throw self::invalid_response( __( 'The text the AI returned is too large to use. Please try again.', 'plume' ) );
		}

		$raw = [
			'tool_calls'                     => $calls,
			Conversation::WP_AI_MESSAGES_KEY => $messages,
			'cut_off'                        => $cut_off,
		];

		$provider = method_exists( $result, 'getProviderMetadata' ) ? (string) $result->getProviderMetadata()->getId() : '';
		$model    = self::model_id( $result );

		if ( '' !== $provider && '' !== $model ) {
			$raw[ Conversation::WP_AI_MODEL_KEY ] = [ $provider, $model ];
		}

		[ $prompt_tokens, $completion_tokens ] = self::token_counts( $result );

		return new CompletionResponse(
			content:           $content,
			model:             self::reported_model( $model ),
			prompt_tokens:     $prompt_tokens,
			completion_tokens: $completion_tokens,
			raw:               $raw,
			tool_call:         $calls[0] ?? null,
		);
	}

	/**
	 * A model id, kept only when it has the shape of one: it is shown to the owner and sent in usage events.
	 *
	 * @since 2.6.0
	 * @param string $model Model id from the result.
	 * @return string The id, or ''.
	 */
	private static function reported_model( string $model ): string {
		return 1 === preg_match( '/^[A-Za-z0-9._:\/-]{1,64}$/D', $model ) ? $model : '';
	}

	/**
	 * Read the text, model id and token counts off a text result.
	 *
	 * @since 2.5.0
	 * @param object $result A GenerativeAiResult from the AI Client.
	 * @return CompletionResponse
	 * @throws ProviderException When the result is not recognised, carries no text, or too much.
	 */
	private static function read_text( object $result ): CompletionResponse {
		if ( ! method_exists( $result, 'toText' ) ) {
			throw self::invalid_response( 'The WordPress AI Client returned a result Plume does not recognise' );
		}

		// Before toText(), which raises when a failed answer carries no text.
		self::refuse_failed_answer( $result );

		$text = $result->toText();

		if ( ! is_string( $text ) ) {
			throw self::invalid_response( __( 'The AI did not return any text. Please try again.', 'plume' ) );
		}

		if ( strlen( $text ) > self::MAX_TEXT_BYTES ) {
			throw self::invalid_response( __( 'The text the AI returned is too large to use. Please try again.', 'plume' ) );
		}

		[ $prompt_tokens, $completion_tokens ] = self::token_counts( $result );

		$cut_off = false;

		foreach ( method_exists( $result, 'getCandidates' ) ? $result->getCandidates() : [] as $candidate ) {
			$cut_off = $cut_off || self::stopped_at_limit( $candidate );
		}

		return new CompletionResponse(
			content:           $text,
			model:             self::reported_model( self::model_id( $result ) ),
			prompt_tokens:     $prompt_tokens,
			completion_tokens: $completion_tokens,
			raw:               [ 'cut_off' => $cut_off ],
		);
	}

	/**
	 * Whether a candidate stopped because it reached the output limit.
	 *
	 * @since 2.7.0
	 * @param object $candidate A Candidate from the AI Client.
	 * @return bool
	 */
	private static function stopped_at_limit( object $candidate ): bool {
		return 'length' === self::finish_reason( $candidate );
	}

	/**
	 * A candidate's finish reason, or '' when it does not say.
	 *
	 * @since NEXT_VERSION
	 * @param object $candidate A Candidate from the AI Client.
	 * @return string
	 */
	private static function finish_reason( object $candidate ): string {
		return method_exists( $candidate, 'getFinishReason' ) ? (string) $candidate->getFinishReason()->value : '';
	}

	/**
	 * Refuse an answer that ended in an error.
	 *
	 * A provider plugin that fails may return instead of throwing, with its own error sentence as
	 * the reply, which would be read as written text. Partial text is refused too: half a reply must
	 * not become a post. The provider's words are not passed on, as they can carry a URL or other
	 * private detail.
	 *
	 * @since NEXT_VERSION
	 * @param object $result A GenerativeAiResult from the AI Client.
	 * @return void
	 * @throws ProviderException When a candidate's finish reason is an error.
	 */
	private static function refuse_failed_answer( object $result ): void {
		foreach ( method_exists( $result, 'getCandidates' ) ? $result->getCandidates() : [] as $candidate ) {
			if ( 'error' === self::finish_reason( $candidate ) ) {
				throw new ProviderException( __( 'The AI connected in WordPress reported an error instead of answering. Please try again, or check it under Settings → Connectors in WordPress.', 'plume' ), self::SLUG, 0, [], null, 'provider_unavailable' );
			}
		}
	}

	/**
	 * Read the token counts off a result, as two non-negative integers.
	 *
	 * Missing or malformed usage is 0 and 0: a count must never fail text that was written and paid for.
	 *
	 * @since 2.5.0
	 * @param object $result A GenerativeAiResult from the AI Client.
	 * @return array{0: int, 1: int} Prompt tokens and completion tokens.
	 */
	private static function token_counts( object $result ): array {
		try {
			if ( ! method_exists( $result, 'getTokenUsage' ) ) {
				return [ 0, 0 ];
			}

			$usage = $result->getTokenUsage();

			if ( ! is_object( $usage ) || ! method_exists( $usage, 'getPromptTokens' ) || ! method_exists( $usage, 'getCompletionTokens' ) ) {
				return [ 0, 0 ];
			}

			return [ max( 0, (int) $usage->getPromptTokens() ), max( 0, (int) $usage->getCompletionTokens() ) ];
		} catch ( \Throwable ) {
			return [ 0, 0 ];
		}
	}

	/**
	 * Read the id of the model that actually produced a result.
	 *
	 * `using_model_preference()` substitutes another model silently when the one asked
	 * for is not served, so the id requested says nothing about what ran or what was
	 * billed. Read duck-typed, like everything here, and answers '' rather than raising
	 * when the result does not carry one, because a missing model id must never fail an
	 * image that was generated and paid for.
	 *
	 * @since 2.4.0
	 * @param object $result A GenerativeAiResult from the AI Client.
	 * @return string The model id, or '' when it cannot be read.
	 */
	public static function model_id( object $result ): string {
		try {
			if ( ! method_exists( $result, 'getModelMetadata' ) ) {
				return '';
			}

			$metadata = $result->getModelMetadata();

			if ( ! is_object( $metadata ) || ! method_exists( $metadata, 'getId' ) ) {
				return '';
			}

			$id = $metadata->getId();

			return is_string( $id ) ? $id : '';
		} catch ( \Throwable ) {
			return '';
		}
	}

	/**
	 * Map one AI Client file to a GeneratedImage.
	 *
	 * @since 2.4.0
	 * @param mixed $file A File from the AI Client.
	 * @return GeneratedImage
	 * @throws ProviderException When the file is not an inline image Plume can read.
	 */
	public static function to_generated_image( $file ): GeneratedImage {
		if ( ! is_object( $file ) || ! method_exists( $file, 'getBase64Data' ) ) {
			throw self::invalid_response( 'The WordPress AI Client returned a file Plume does not recognise' );
		}

		$b64 = $file->getBase64Data();

		// getBase64Data() returns null for a remote file, where the SDK gives a URL
		// instead. Plume does not fetch it: that would be an outbound request to a
		// host the provider chose, which needs its own size limit, timeout and host
		// policy, and nothing in the current providers does it. A provider that
		// answers with a URL is therefore refused rather than half-supported, and the
		// message says what the owner can do about it.
		if ( ! is_string( $b64 ) || '' === $b64 ) {
			throw self::invalid_response( __( 'The AI returned a link to an image rather than the image itself, which Plume cannot yet save. Choose a different image provider in Plume AI → Settings.', 'plume' ) );
		}

		if ( strlen( $b64 ) > self::MAX_ENCODED_BYTES ) {
			throw self::invalid_response( __( 'The image the AI returned is too large to save. Please try again.', 'plume' ) );
		}

		// The MIME type is read from the decoded bytes by GeneratedImage, not taken
		// from the file's own getMimeType(), which is the provider's claim about data
		// Plume is about to write into the media library.
		return GeneratedImage::from_base64( $b64, self::SLUG );
	}

	/**
	 * Build a non-retryable ProviderException for a structural response failure.
	 *
	 * @since 2.4.0
	 * @param string $message Human-readable description of the failure.
	 * @return ProviderException
	 */
	private static function invalid_response( string $message ): ProviderException {
		return new ProviderException( $message, self::SLUG, 0, [], null, 'invalid_response' );
	}

	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
}
