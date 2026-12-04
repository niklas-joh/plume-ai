<?php
/**
 * Plume's one point of contact with the WordPress AI Client.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Providers\WordPressAi;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Availability of core's AI Client, and in the next slice the image call itself.
 *
 * **Everything goes through core's wrapper, never the bundled SDK directly.** The
 * wrapper (`wp_ai_client_prompt()` → `WP_AI_Client_Prompt_Builder`) proxies every
 * builder method through `__call()` in snake_case, turns the SDK's exceptions into
 * `WP_Error`, and fires `wp_ai_client_prevent_prompt`, which is a site owner's kill
 * switch. Calling the SDK directly would skip all three, and would make Plume name
 * SDK classes that do not exist on WordPress 6.9, where sites stay on Plume's own
 * providers.
 *
 * Plume therefore names no SDK class anywhere. The result object that comes back is
 * read duck-typed, by `ResultMapper`.
 *
 * @since NEXT_VERSION
 */
final class Client {

	/**
	 * Provider slug for the exceptions raised here.
	 *
	 * Public, unlike `ResultMapper`'s, because the provider and factory in a later
	 * slice need it and a second copy of the literal is how the two drift apart.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	public const SLUG = 'wp_ai';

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
			return (bool) wp_ai_client_prompt()->is_supported_for_image_generation();
		} catch ( \Throwable $e ) {
			// The SDK's own check catches only InvalidArgumentException, so anything
			// else escapes. Core does the same try/catch around the same call in
			// connectors.php. An availability check must answer, never raise.
			return false;
		}
	}

}
