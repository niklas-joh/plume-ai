<?php
/**
 * Plume's one point of contact with the WordPress AI Client.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Providers\WordPressAi;

use Plume\Providers\ProviderException;
use Plume\Providers\ProviderFactory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Asks core's AI Client whether this site can generate an image, and for the image.
 *
 * **Everything goes through core's wrapper, never the bundled SDK directly.** The
 * wrapper (`wp_ai_client_prompt()` → `WP_AI_Client_Prompt_Builder`) proxies every
 * builder method through `__call()` in snake_case, turns the SDK's exceptions into
 * `WP_Error`, and fires `wp_ai_client_prevent_prompt`, which is a site owner's kill
 * switch. Calling the SDK directly would skip all three, and would make Plume name
 * SDK classes that do not exist on WordPress 6.9, where sites stay on Plume's own
 * providers.
 *
 * Plume therefore names no SDK class anywhere. A result object that comes back is
 * read duck-typed, by `ResultMapper`.
 *
 * @since NEXT_VERSION
 */
final class Client {

	/**
	 * Whether this site can generate an image through the AI Client right now.
	 *
	 * Deliberately not `wp_supports_ai()`, which is not an availability check: its
	 * whole body is `defined( 'WP_AI_SUPPORT' ) && ! WP_AI_SUPPORT` plus a filter
	 * defaulting to true, so it says yes on a site with no provider configured at all.
	 *
	 * `is_supported_for_image_generation()` is the configuration-aware one. It ends in
	 * `findModelsMetadataForSupport()`, which skips any provider that is not
	 * configured, so a non-empty answer means both "a model can do this" and "a
	 * Connector is set up for it". It also honours `wp_ai_client_prevent_prompt`,
	 * because the wrapper returns false from every `is_supported*` method when a
	 * filter prevents the prompt.
	 *
	 * `function_exists()` rather than `class_exists()` on an SDK class: on WordPress
	 * 6.9 another plugin can ship the SDK's classes without core's wrapper, and it is
	 * the wrapper this depends on.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function is_available(): bool {
		if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
			return false;
		}

		try {
			// Cast because the real method is reached through the wrapper's `__call()`,
			// which is typed to return `mixed`. The stub declares `bool`, matching the
			// `@method` tag core documents it with, so the cast is belt and braces.
			return (bool) wp_ai_client_prompt()->is_supported_for_image_generation();
		} catch ( \Throwable ) {
			// The SDK's own check catches only InvalidArgumentException, so anything
			// else escapes. Core does the same try/catch around the same call in
			// connectors.php. An availability check must answer, never raise.
			return false;
		}
	}

	/**
	 * Generate an image and hand back the AI Client's own result object.
	 *
	 * Returns the result rather than a `GeneratedImage`, because turning one into the
	 * other is `ResultMapper`'s job and this class should not have two. The caller
	 * passes the result straight to `ResultMapper::first_image()`.
	 *
	 * @since NEXT_VERSION
	 * @param string $prompt The image prompt.
	 * @param string $model  Model id to ask for.
	 * @return object The AI Client's result.
	 * @throws ProviderException When the prompt is refused, fails, or answers with something unusable.
	 */
	public static function generate_image( string $prompt, string $model ): object {
		// Checked here as well as by the factory that routes to this provider. It is
		// a second registry lookup in the same request, which is in-process and cheap,
		// and it buys a clear 422 instead of whatever a prompt against an unconfigured
		// site happens to produce. A public static method should not depend on its
		// caller having asked the question first.
		if ( ! self::is_available() ) {
			throw self::failure(
				esc_html__( 'The WordPress AI Client is not available on this site.', 'plume' ),
				'ai_client_unavailable',
				422
			);
		}

		try {
			$result = wp_ai_client_prompt( $prompt )
				->using_model( $model )
				->generate_image_result();
		} catch ( \Throwable $e ) {
			// The wrapper converts the SDK's exceptions to WP_Error, so reaching here
			// means something else broke. Its message is not Plume's and could carry
			// anything the SDK was holding, so it is dropped rather than surfaced.
			throw self::failure(
				esc_html__( 'The AI image service could not be reached. Please try again.', 'plume' ),
				'http_request_failed',
				503
			);
		}

		if ( \is_wp_error( $result ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- $result is a WP_Error object, not output; from_wp_error() builds the exception message internally.
			throw self::from_wp_error( $result );
		}

		if ( ! is_object( $result ) ) {
			throw self::failure(
				esc_html__( 'The AI did not return an image. Please try again.', 'plume' ),
				'invalid_response',
				0
			);
		}

		return $result;
	}

	/**
	 * Turn one of core's prompt errors into a Plume one.
	 *
	 * Core raises a closed set of codes from `exception_to_wp_error()`, plus
	 * `prompt_prevented` from the kill switch. Two of them are given a Plume code so
	 * telemetry files them correctly: `ErrorCodes::CODE_MAP` keys on the code first
	 * and falls back to the HTTP status, and on status alone a prevented prompt and a
	 * network failure would both read as a generic server error. The rest keep core's
	 * code and status, which the status rules already categorise properly.
	 *
	 * **Core's message is never passed on.** It is `$e->getMessage()` from the SDK,
	 * written for a developer and able to carry a model id, a URL or prompt text. The
	 * owner gets Plume's sentence for the category instead.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_Error $error The error core returned.
	 * @return ProviderException
	 */
	private static function from_wp_error( \WP_Error $error ): ProviderException {
		$code   = $error->get_error_code();
		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 500;

		if ( 'prompt_prevented' === $code ) {
			return self::failure(
				__( 'AI features are switched off on this site.', 'plume' ),
				'provider_unavailable',
				$status
			);
		}

		if ( 'prompt_network_error' === $code ) {
			return self::failure(
				__( 'The AI image service could not be reached. Please try again.', 'plume' ),
				'http_request_failed',
				$status
			);
		}

		return self::failure(
			__( 'The AI could not generate this image. Please try again.', 'plume' ),
			is_string( $code ) && '' !== $code ? $code : 'prompt_builder_error',
			$status
		);
	}

	/**
	 * Build a ProviderException carrying this provider's slug.
	 *
	 * @since NEXT_VERSION
	 * @param string $message Owner-readable, Plume-written.
	 * @param string $code    Error code for telemetry and the REST body.
	 * @param int    $status  HTTP status; 0 for a failure that retrying cannot fix.
	 * @return ProviderException
	 */
	private static function failure( string $message, string $code, int $status ): ProviderException {
		// The message is plain translated text, surfaced through JSON REST responses, not HTML.
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		return new ProviderException( $message, ProviderFactory::AI_CLIENT_SLUG, $status, [], null, $code );
	}
}
