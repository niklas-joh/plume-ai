<?php
/**
 * Provider backed by the WordPress AI Client.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Providers\WordPressAi\Client;
use Plume\Providers\WordPressAi\Connectors;
use Plume\Providers\WordPressAi\Conversation;
use Plume\Providers\WordPressAi\ResultMapper;

/**
 * Writes text, holds conversations with tools and generates images through core's AI Client,
 * with credentials that belong to core.
 *
 * `ProviderFactory::make_ai_client_provider()` (images) and `make_connected_provider()` (text) are
 * the ways in, and they refuse unless the AI Client can serve the capability asked for. `make()` can
 * never return this class: text reaches it only on the `connected` route, pinned to Claude. A
 * request is sent again only after a rate limit, because any other failure may follow a charge on
 * the owner's own bill. Images are never retried.
 *
 * @since 2.4.0
 */
final class WordPressAiProvider extends AbstractProvider {

	/**
	 * Pattern that the event schema accepts for a model id (mirrors EventSchema MODEL field).
	 *
	 * @var string
	 */
	private const MODEL_ID_PATTERN = '/^[A-Za-z0-9._:\/-]{1,64}$/';

	/**
	 * The shapes of first-party image model ids that are reported by name.
	 *
	 * Plume's own providers only ever report ids from a compiled list, because a free-text
	 * model name can identify a site. Core's AI Client can be pointed at a custom endpoint
	 * by a provider plugin, whose model id is then the operator's choice, so a family prefix
	 * is not enough (`gpt-image-acme-prod` has one). Each shape is a family, a version and
	 * only the descriptive words the vendors use, so an id with anything else in it, and any
	 * newer model not yet listed here, is reported as `custom`.
	 *
	 * @since 2.4.0
	 * @var string
	 */
	private const REPORTED_MODEL_PATTERN = '/^(?:gemini-\d+(?:\.\d+)*-(?:flash|pro)(?:-(?:lite|preview|image|generation|exp|\d{2,3}))*|imagen-\d+(?:\.\d+)*-(?:fast-|ultra-)?generate-\d{3}|gpt-image-\d+(?:\.\d+)*(?:-mini)?|dall-e-[23])$/';

	/**
	 * Fewest output tokens asked for when writing text or chatting.
	 *
	 * A connected model thinks before it answers, and the thinking counts against the same
	 * limit, so a limit sized for a short reply runs out first and the reply arrives cut off.
	 * It is a ceiling: the prompt decides how long the reply is.
	 *
	 * @since NEXT_VERSION
	 * @var int
	 */
	private const MIN_OUTPUT_TOKENS = 4096;

	/**
	 * The model core reported for the last image, for `telemetry_image_model()`, which
	 * the parent calls after `do_generate_image()` has returned or thrown.
	 *
	 * @var string
	 */
	private string $image_model = '';

	/**
	 * The shape asked of the AI for the last image, '' when none was.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	private string $image_ratio = '';

	/**
	 * Pin to one provider: Claude for text and chat, the chosen image AI for pictures.
	 * An unpinned instance refuses text.
	 *
	 * @since 2.7.0
	 * @since NEXT_VERSION Text needs the pin.
	 * @param string $only_provider Connector id. Text and pictures are refused without one.
	 */
	public function __construct( private readonly string $only_provider = '' ) {}

	/**
	 * Provider slug.
	 *
	 * @since 2.4.0
	 * @return string
	 */
	public function get_slug(): string {
		return ProviderFactory::AI_CLIENT_SLUG;
	}

	/**
	 * No model list: which model serves a request is core's decision.
	 *
	 * @since 2.4.0
	 * @return array<string, string>
	 */
	public function get_models(): array {
		return [];
	}

	/**
	 * No default model, for the same reason.
	 *
	 * @since 2.4.0
	 * @return string
	 */
	public function get_default_model(): string {
		return '';
	}

	/**
	 * Whether core's AI Client is present at all.
	 *
	 * Deliberately **not** `Client::is_available()`, which may cost a request to the
	 * site's provider (cached only in the object cache) and so must stay off any path a
	 * page load can reach. The factory checks it before building this class, and
	 * `Client::generate_image()` checks it again.
	 *
	 * @since 2.4.0
	 * @return bool
	 */
	public function is_available(): bool {
		return function_exists( 'wp_ai_client_prompt' );
	}

	/**
	 * Tools are declared to the SDK, which picks a model that can call them.
	 *
	 * @since 2.4.0
	 * @return bool
	 */
	public function supports_tools(): bool {
		return true;
	}

	/**
	 * A user message holding the picture and the text, only when pinned to Claude. The shape is
	 * the AI Client's own message array, which only this provider can send.
	 *
	 * Another connected provider gets null, so no picture is sent to it: the format is not yet
	 * checked there.
	 *
	 * @since 2.7.0
	 * @param string $text   Prompt text.
	 * @param string $mime   Image MIME type.
	 * @param string $base64 Base64-encoded image bytes.
	 * @return array<string,mixed>|null
	 */
	public function image_message( string $text, string $mime, string $base64 ): ?array {
		if ( Connectors::ROUTE_PROVIDER !== $this->only_provider ) {
			return null;
		}

		return [
			'role'  => 'user',
			'wp_ai' => [
				'role'  => 'user',
				'parts' => [
					[
						'channel' => 'content',
						'type'    => 'file',
						'file'    => [
							'fileType'   => 'inline',
							'mimeType'   => $mime,
							'base64Data' => $base64,
						],
					],
					[
						'channel' => 'content',
						'type'    => 'text',
						'text'    => $text,
					],
				],
			],
		];
	}

	/**
	 * Only a rate limit is sent again: the provider refused the request, so it is taken as uncharged.
	 *
	 * @since 2.6.0
	 * @param ProviderException $e The failure.
	 * @return bool
	 */
	protected function may_resend( ProviderException $e ): bool {
		return 429 === $e->get_http_status();
	}

	// Plume's own translated sentences, going out as JSON, so nothing to escape.
	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- Conversation::unsupported() returns ProviderException; PHPCS follows the class name, not the return type.
	/**
	 * Write text, or continue a conversation, through the AI Client.
	 *
	 * One user message of plain text with no tools keeps the one-shot path. Everything else is
	 * a conversation, preferring the provider and model that wrote its latest answer.
	 *
	 * @since 2.5.0
	 * @param CompletionRequest $request The completion request.
	 * @return CompletionResponse
	 * @throws ProviderException When the request cannot be sent, or the call fails.
	 *                           The request is never re-sent to another provider.
	 */
	protected function do_complete( CompletionRequest $request ): CompletionResponse {
		// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber
		// Text is only ever written by Claude, the one provider a site can choose in WordPress. An
		// unpinned instance is for pictures, so it must never leave core to pick who reads a prompt.
		if ( Connectors::ROUTE_PROVIDER !== $this->only_provider ) {
			throw Conversation::unsupported();
		}

		$message    = $request->messages[0] ?? null;
		$one_shot   = [] === $request->tools
			&& 1 === count( $request->messages )
			&& is_array( $message )
			&& 'user' === ( $message['role'] ?? '' )
			&& is_string( $message['content'] ?? null );
		$timeout    = HttpTimeout::resolve( $request->timeout, PLUME_HTTP_TIMEOUT );
		$max_tokens = max( self::MIN_OUTPUT_TOKENS, $request->max_tokens );

		try {
			$result = $one_shot
				? Client::generate_text( $message['content'], $request->system, $max_tokens, $timeout, $request->model, $this->only_provider )
				: Client::generate_conversation( $request->messages, $request->tools, $request->system, $max_tokens, $timeout, $this->preferred_model( $request ), $this->only_provider );
		} catch ( ProviderException $e ) {
			// The connection has gone or its key was refused, so the kept "yes" is wrong. Clearing
			// it makes the next request ask again instead of trusting it for up to five minutes.
			// This request is never re-sent to another destination.
			if ( 'ai_client_unavailable' === $e->get_error_code() || in_array( $e->get_http_status(), [ 401, 403 ], true ) ) {
				delete_option( ProviderFactory::AI_CLIENT_TEXT_OPTION );
			}
			throw $e;
		}

		return $one_shot ? ResultMapper::text_response( $result ) : ResultMapper::conversation_response( $result );
	}

	/**
	 * The `[provider, model]` of the latest answer in the history, else the requested model.
	 *
	 * @since 2.6.0
	 * @param CompletionRequest $request The completion request.
	 * @return array{0: string, 1: string}|string
	 * @throws ProviderException When an answer does not say who wrote it: another company could then receive it.
	 */
	private function preferred_model( CompletionRequest $request ): array|string {
		foreach ( array_reverse( $request->messages ) as $message ) {
			if ( ! is_array( $message ) || ! isset( $message['wp_ai'] ) || 'assistant' !== ( $message['role'] ?? '' ) ) {
				continue;
			}
			if ( ! isset( $message[ Conversation::WP_AI_MODEL_KEY ] ) ) {
				$refusal = Conversation::unsupported();
				throw $refusal;
			}
			return $message[ Conversation::WP_AI_MODEL_KEY ];
		}

		return $request->model;
	}

	/**
	 * Falls back to a normal completion, so a stream arrives as one piece.
	 *
	 * @since 2.4.0
	 * @param CompletionRequest  $request  The completion request.
	 * @param callable           $on_event Receives each StreamEvent.
	 * @param StreamControl|null $control  Stop signal and tick hook.
	 * @return CompletionResponse
	 * @throws ProviderException When the completion fails.
	 */
	protected function do_stream( CompletionRequest $request, callable $on_event, ?StreamControl $control ): CompletionResponse { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Signature required by abstract parent; the stream arrives as one piece, so there is nothing to stop.
		return $this->stream_via_complete( $request, $on_event );
	}

	/**
	 * The shape asked of the AI for the last image.
	 *
	 * @since NEXT_VERSION
	 * @return string '' when no shape was asked, so the AI chose its own.
	 */
	public function sent_image_ratio(): string {
		return $this->image_ratio;
	}

	// phpcs:disable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- Conversation::unsupported() returns ProviderException; PHPCS follows the class name, not the return type.
	/**
	 * Generate one image through the AI Client.
	 *
	 * Reading core's result can still throw, and the caller prints a provider's message
	 * into a REST response, so anything that is not already a `ProviderException` is
	 * replaced with a sentence Plume wrote. The chosen shape is asked for when the AI takes
	 * it, else the nearest of 3:2 and 2:3, else none; sent_image_ratio() says which.
	 *
	 * @since 2.4.0
	 * @since NEXT_VERSION Asks for the shape.
	 * @param string $prompt  The image prompt.
	 * @param array  $options Image generation options; only `aspect_ratio` is used.
	 * @return GeneratedImage
	 * @throws ProviderException When the call is refused, fails, or answers with something unusable,
	 *                           or the instance is not pinned to a provider.
	 */
	protected function do_generate_image( string $prompt, array $options ): GeneratedImage {
		// phpcs:enable Squiz.Commenting.FunctionCommentThrowTag.WrongNumber
		// Never leave core to pick who makes, and bills, a picture.
		if ( '' === $this->only_provider ) {
			throw Conversation::unsupported();
		}

		// Cleared first so a reused instance cannot report an earlier model.
		$this->image_model = '';

		$asked             = (string) ( $options['aspect_ratio'] ?? '' );
		$nearest           = [
			'16:9' => '3:2',
			'4:3'  => '3:2',
			'9:16' => '2:3',
		];
		$this->image_ratio = '' === $asked
			? ''
			: (string) Client::image_ratio( $this->only_provider, array_values( array_filter( [ $asked, $nearest[ $asked ] ?? '' ] ) ) );

		$result = Client::generate_image( $prompt, '', $this->only_provider, $this->image_ratio );

		// Before the mapping, so an unmappable result still reports the model that ran.
		$this->image_model = ResultMapper::model_id( $result );

		try {
			return ResultMapper::first_image( $result );
		} catch ( ProviderException $e ) {
			throw $e;
		} catch ( \Throwable ) {
			// Status 0: the provider may already have charged, so never re-sent.
			throw new ProviderException(
				__( 'Plume could not read the answer from the AI image service. Please try again.', 'plume' ),
				$this->get_slug(),
				0,
				[],
				null,
				'invalid_response'
			);
		}
	}

	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	/**
	 * Route for usage events. The parent's `'byok'` would label every image as made with
	 * a key the owner pasted into Plume. The event schema accepts `wp_ai`.
	 *
	 * @since 2.4.0
	 * @return string
	 */
	protected function telemetry_route(): string {
		return ProviderFactory::AI_CLIENT_SLUG;
	}

	/**
	 * The model that produced the last image when it has a first-party shape and the shape
	 * of a model id (the event schema's own rule), `custom` when it does not, or '' when
	 * none could be read.
	 *
	 * @since 2.4.0
	 * @return string
	 */
	protected function telemetry_image_model(): string {
		if ( '' === $this->image_model ) {
			return '';
		}

		if ( 1 !== preg_match( self::MODEL_ID_PATTERN, $this->image_model ) ) {
			return 'custom';
		}

		return 1 === preg_match( self::REPORTED_MODEL_PATTERN, $this->image_model )
			? $this->image_model
			: 'custom';
	}
}
