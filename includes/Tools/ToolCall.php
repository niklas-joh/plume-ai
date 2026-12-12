<?php
/**
 * Who a tool call runs as, for the length of one call.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tools;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Carries the user, the chat surface and the executor of the tool call in progress.
 *
 * Core passes only the input to an ability's callbacks, but a tool must run as the user
 * the chat turn belongs to, and the SEO tool reports the chat surface. ToolExecutor and
 * ToolGate wrap their calls in as_user(); a callback then reads the values here. Outside
 * such a call, for example when another plugin runs an ability, the current user applies.
 *
 * @since NEXT_VERSION
 */
final class ToolCall {

	/**
	 * The call in progress, or null outside one.
	 *
	 * @var array{user_id: int, surface: string, executor: ToolExecutor|null}|null
	 */
	private static ?array $current = null;

	/**
	 * Run a callable as a user, then restore whatever call was in progress.
	 *
	 * @since NEXT_VERSION
	 * @param int               $user_id  WordPress user the call runs as.
	 * @param callable          $callback What to run.
	 * @param string            $surface  Plugin screen the chat turn came from, for usage statistics.
	 * @param ToolExecutor|null $executor Executor whose tool bodies the ability should run.
	 * @return mixed What the callback returns.
	 */
	public static function as_user( int $user_id, callable $callback, string $surface = '', ?ToolExecutor $executor = null ): mixed {
		$previous      = self::$current;
		self::$current = [
			'user_id'  => $user_id,
			'surface'  => $surface,
			'executor' => $executor,
		];
		try {
			return $callback();
		} finally {
			self::$current = $previous;
		}
	}

	/**
	 * The user the call runs as: the one given to as_user(), otherwise the current user.
	 *
	 * @since NEXT_VERSION
	 * @return int
	 */
	public static function user_id(): int {
		return self::$current['user_id'] ?? \get_current_user_id();
	}

	/**
	 * The chat surface of the call, or '' when there is none.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public static function surface(): string {
		return self::$current['surface'] ?? '';
	}

	/**
	 * The executor whose tool bodies run: the one given to as_user(), otherwise a default one.
	 *
	 * @since NEXT_VERSION
	 * @return ToolExecutor
	 */
	public static function executor(): ToolExecutor {
		return self::$current['executor'] ?? new ToolExecutor( new ToolRegistry() );
	}

	/**
	 * The active call context, or null when no call is in progress.
	 *
	 * Used by ToolExecutor::run() to guard against direct calls that bypass the execute() flow.
	 *
	 * @since NEXT_VERSION
	 * @return array{user_id: int, surface: string, executor: ToolExecutor|null}|null
	 */
	public static function current_context(): ?array {
		return self::$current;
	}
}
