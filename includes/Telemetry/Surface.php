<?php
/**
 * Allow-list of the plugin screens an AI request can come from.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Telemetry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The plugin screen an AI request came from, as a fixed label.
 *
 * It lives in Telemetry because both statistics pipelines use it: the managed service's
 * request statistics (sent by ProxyClient) and the opt-in usage events (the
 * `ai_request.surface` field of EventSchema). A value is a fixed screen name, never
 * personal data. '' means "not reported" (older callers, WP-CLI, cron, third-party code).
 *
 * VALUES must match `ai_request.surface` in plume-proxy/src/event-schema.json
 * (EventSchemaTest keeps them identical). Add a value only together with its caller, and
 * deploy the Worker first: until the Worker knows a value, it stores ''.
 *
 * @since 2.3.0
 */
final class Surface {

	/**
	 * The block-editor "Ask Plume" requests (toolbar and sidebar block actions).
	 *
	 * ChatRestController treats this surface as a plain text edit: no tools, no
	 * post context.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	public const EDITOR_BLOCK = 'editor_block';

	/**
	 * Every screen an AI request may report.
	 *
	 * @since 2.3.0
	 * @var string[]
	 */
	public const VALUES = [
		'admin_chat',
		'admin_generator',
		'admin_seo',
		'admin_images',
		'editor_chat',
		self::EDITOR_BLOCK,
	];

	/**
	 * Return the value if it is allow-listed, '' for anything else.
	 *
	 * Case-sensitive and never throws. Also used as a REST `sanitize_callback`, so the
	 * extra arguments WordPress passes (request, parameter name) are ignored.
	 *
	 * @since 2.3.0
	 * @param mixed $value Raw value.
	 * @return string One of VALUES, or ''.
	 */
	public static function normalise( mixed $value ): string {
		return is_string( $value ) && in_array( $value, self::VALUES, true ) ? $value : '';
	}

	/**
	 * Read the `surface` from a metadata or options array, '' when absent or not a string.
	 *
	 * The value is intentionally left un-normalised: the schema (EventSchema::sanitise) and
	 * ProxyClient::normalise deliberately own allow-list enforcement downstream, so this is
	 * a pure shape helper, not a validator.
	 *
	 * @since 2.3.0
	 * @param array<string, mixed> $metadata Request metadata or provider options.
	 * @return string The raw surface string, or ''.
	 */
	public static function from_metadata( array $metadata ): string {
		return is_string( $metadata['surface'] ?? null ) ? $metadata['surface'] : '';
	}

	/**
	 * REST argument definition for `surface`, shared by every route that makes an AI request.
	 *
	 * There is deliberately no `enum` and never a `validate_callback`. With a custom
	 * `sanitize_callback`, WordPress enforces neither `type` nor `enum` (those checks only
	 * run in the default rest_parse_request_arg()), so an `enum` would be dead data that
	 * could drift from VALUES. A `validate_callback` would answer 400 for an unknown value,
	 * and statistics must never break an AI request: normalise() turns it into '' instead.
	 * `type` stays for the route schema only. No translated `description`: routes are
	 * registered before translations matter, and no other Plume route arg has one.
	 *
	 * @since 2.3.0
	 * @return array<string, mixed> Argument definition for register_rest_route().
	 */
	public static function rest_arg(): array {
		return [
			'type'              => 'string',
			'default'           => '',
			'sanitize_callback' => [ self::class, 'normalise' ],
		];
	}
}
