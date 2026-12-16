<?php
/**
 * Signature-only stub for the one WordPress AI Client SDK class Plume names, for static
 * analysis only.
 *
 * Listed under `scanFiles` in phpstan.neon and never under `bootstrapFiles`, for the reason
 * given in `wp-ai-client.php`. It is a separate file because that one declares global
 * functions and classes, and a namespaced class would force a namespace block around all of it.
 *
 * Only `isConfigured()` is declared. Its signature was checked by reflection against the SDK
 * that WordPress 7.0 ships (the output is on the pull request that added this file), because
 * a stub written by hand proves nothing about the real one.
 *
 * @package Plume
 */

namespace WordPress\AiClient;

/** The SDK's entry point. */
class AiClient {

	/**
	 * Whether a provider is configured and available for use.
	 *
	 * @param mixed $availabilityOrIdOrClassName A provider id, class name or availability object.
	 */
	public static function isConfigured( $availabilityOrIdOrClassName ): bool {}
}
