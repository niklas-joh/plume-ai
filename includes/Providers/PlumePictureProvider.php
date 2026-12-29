<?php
/**
 * Pictures made by the managed service, paid with Plume credits.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Proxy\ProxyClient;

/**
 * Draws through ProxyClient::picture(), and never writes.
 *
 * Built only by ProviderFactory::make_image_provider(). It extends AbstractProvider for the usage event.
 *
 * @since NEXT_VERSION
 */
class PlumePictureProvider extends AbstractProvider {

	/**
	 * Provider slug.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public function get_slug(): string {
		return ProviderFactory::PLUME_PICTURES;
	}

	/**
	 * No models to choose from.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, string>
	 */
	public function get_models(): array {
		return [];
	}

	/**
	 * No default model, for the same reason.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public function get_default_model(): string {
		return '';
	}

	/**
	 * Whether the service draws pictures for this site.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function is_available(): bool {
		return ProviderFactory::offers_plume_pictures();
	}

	/**
	 * Calls no tools.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function supports_tools(): bool {
		return false;
	}

	/**
	 * Refuse to write.
	 *
	 * @since NEXT_VERSION
	 * @param CompletionRequest $request The completion request.
	 * @return never
	 * @throws ProviderException Always.
	 */
	protected function do_complete( CompletionRequest $request ): never { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Signature required by the abstract parent.
		throw new ProviderException( 'Pictures only', $this->get_slug(), 0, [], null, 'unsupported' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
	}

	/**
	 * Refuse to write.
	 *
	 * @since NEXT_VERSION
	 * @param CompletionRequest  $request  The completion request.
	 * @param callable           $on_event Receives each StreamEvent.
	 * @param StreamControl|null $control  Stop signal and tick hook.
	 * @return never
	 */
	protected function do_stream( CompletionRequest $request, callable $on_event, ?StreamControl $control ): never { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Signature required by the abstract parent.
		$this->do_complete( $request );
	}

	/**
	 * Draw one picture.
	 *
	 * @since NEXT_VERSION
	 * @param string $prompt  What to draw.
	 * @param array  $options Image generation options; only `aspect_ratio` is used.
	 * @return GeneratedImage
	 * @throws ProviderException With the plugin's own words for the person, and a status for the answer.
	 */
	protected function do_generate_image( string $prompt, array $options ): GeneratedImage {
		$answer = ProxyClient::picture( $prompt, (string) ( $options['aspect_ratio'] ?? '' ) );

		if ( is_string( $answer ) ) {
			try {
				$image = GeneratedImage::from_base64( $answer, $this->get_slug() );
			} catch ( ProviderException ) {
				$image = null;
			}
			// The service draws JPEGs, so anything else is not its answer.
			if ( 'image/jpeg' === $image?->mime ) {
				return $image;
			}
			$answer = ProxyClient::picture_lost();
		}

		throw new ProviderException( $answer->get_error_message(), $this->get_slug(), (int) ( $answer->get_error_data()['status'] ?? 503 ), [], null, (string) $answer->get_error_code() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The plugin's own text, surfaced through JSON.
	}

	/**
	 * Route for usage events.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	protected function telemetry_route(): string {
		return 'proxy';
	}
}
