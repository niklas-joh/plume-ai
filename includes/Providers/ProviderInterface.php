<?php
/**
 * Common contract for all AI completion providers.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface ProviderInterface {

	/**
	 * Single-turn completion. Returns full response.
	 *
	 * @param CompletionRequest $request The completion request.
	 * @return CompletionResponse
	 *
	 * @throws ProviderException On API error or timeout.
	 */
	public function complete( CompletionRequest $request ): CompletionResponse;

	/**
	 * Streaming completion.
	 *
	 * Calls $on_event( StreamEvent $event ) as the response arrives, then returns the
	 * final CompletionResponse, which equals what complete() would have returned. When
	 * the caller stops the stream through $control, the response holds what arrived
	 * so far and is marked partial.
	 *
	 * @since 1.0.0
	 * @since NEXT_VERSION Takes StreamEvent callbacks and an optional StreamControl.
	 * @param CompletionRequest  $request  The completion request.
	 * @param callable           $on_event Receives each StreamEvent.
	 * @param StreamControl|null $control  Stop signal and tick hook.
	 * @return CompletionResponse
	 *
	 * @throws ProviderException On API error or timeout.
	 */
	public function stream( CompletionRequest $request, callable $on_event, ?StreamControl $control = null ): CompletionResponse;

	/**
	 * Whether stream() delivers events as they arrive on this site and route.
	 *
	 * When false, stream() still works but delivers every event at the end.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function supports_streaming(): bool;

	/**
	 * Generate an image from a text prompt.
	 *
	 * @since NEXT_VERSION Returns the image instead of saving it to the media library.
	 * @param string $prompt  The image prompt.
	 * @param array  $options Image generation options.
	 * @return GeneratedImage
	 *
	 * @throws ProviderException On generation failure or unsupported provider.
	 */
	public function generate_image( string $prompt, array $options = [] ): GeneratedImage;

	/**
	 * Returns the canonical provider slug, e.g. 'claude', 'openai'.
	 *
	 * @return string
	 */
	public function get_slug(): string;

	/**
	 * Returns available model IDs for this provider.
	 *
	 * @return array
	 */
	public function get_models(): array;

	/**
	 * Returns the default model ID for this provider.
	 *
	 * @return string
	 */
	public function get_default_model(): string;

	/**
	 * Returns true if the provider is configured (API key present / reachable).
	 *
	 * @return bool
	 */
	public function is_available(): bool;

	/**
	 * Returns true if this provider supports function/tool calling.
	 *
	 * @return bool
	 */
	public function supports_tools(): bool;

	/**
	 * Build one user message holding text and an inline image, in this provider's own format.
	 *
	 * @since NEXT_VERSION
	 * @param string $text   Prompt text.
	 * @param string $mime   Image MIME type (image/jpeg, image/png or image/webp).
	 * @param string $base64 Base64-encoded image bytes.
	 * @return array<string,mixed>|null Null when this provider cannot take images.
	 */
	public function image_message( string $text, string $mime, string $base64 ): ?array;
}
