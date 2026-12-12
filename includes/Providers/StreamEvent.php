<?php
/**
 * One incremental event from a streamed provider response.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Immutable event passed to the stream() callback.
 *
 * A value object rather than a loose array so that callers can switch on `kind`
 * and static analysis can check the properties they read.
 *
 * @since 2.4.0
 */
final class StreamEvent {

	/**
	 * A fragment of the reply text, in `text`.
	 *
	 * @since 2.4.0
	 */
	public const TEXT_DELTA = 'text_delta';

	/**
	 * A tool call has started: `index`, `id` and `name` are set.
	 *
	 * @since 2.4.0
	 */
	public const TOOL_START = 'tool_start';

	/**
	 * A fragment of a tool call's JSON arguments, in `text`, for the call at `index`.
	 *
	 * @since 2.4.0
	 */
	public const TOOL_ARGS_DELTA = 'tool_args_delta';

	/**
	 * Token usage as last reported by the provider, in `usage` (provider-native keys).
	 *
	 * @since 2.4.0
	 */
	public const USAGE = 'usage';

	/**
	 * Constructor. Use the named constructors instead.
	 *
	 * @param string               $kind  One of the kind constants.
	 * @param string               $text  Text or argument fragment.
	 * @param int                  $index Tool call index (-1 when not a tool event).
	 * @param string               $id    Tool call ID.
	 * @param string               $name  Tool name.
	 * @param array<string, mixed> $usage Usage counts.
	 */
	private function __construct(
		public readonly string $kind,
		public readonly string $text = '',
		public readonly int $index = -1,
		public readonly string $id = '',
		public readonly string $name = '',
		public readonly array $usage = [],
	) {}

	/**
	 * A reply text fragment.
	 *
	 * @since 2.4.0
	 * @param string $text Text fragment.
	 * @return self
	 */
	public static function text_delta( string $text ): self {
		return new self( self::TEXT_DELTA, $text );
	}

	/**
	 * The start of a tool call.
	 *
	 * @since 2.4.0
	 * @param int    $index Tool call index within the response.
	 * @param string $id    Tool call ID ('' when the provider sends none).
	 * @param string $name  Tool name.
	 * @return self
	 */
	public static function tool_start( int $index, string $id, string $name ): self {
		return new self( self::TOOL_START, '', $index, $id, $name );
	}

	/**
	 * A fragment of a tool call's JSON arguments.
	 *
	 * @since 2.4.0
	 * @param int    $index    Tool call index within the response.
	 * @param string $fragment Raw JSON fragment (not valid JSON on its own).
	 * @return self
	 */
	public static function tool_args_delta( int $index, string $fragment ): self {
		return new self( self::TOOL_ARGS_DELTA, $fragment, $index );
	}

	/**
	 * Token usage as reported so far.
	 *
	 * @since 2.4.0
	 * @param array<string, mixed> $usage Provider-native usage counts.
	 * @return self
	 */
	public static function usage( array $usage ): self {
		return new self( self::USAGE, '', -1, '', '', $usage );
	}
}
