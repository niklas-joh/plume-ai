<?php
/**
 * Observer that observes nothing: the JSON response path.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The JSON path's observer.
 *
 * Observing nothing is what guarantees the JSON path behaves exactly as before
 * the turn was split into steps (spec §3.3).
 *
 * @since 2.4.0
 */
final class NullTurnObserver implements TurnObserver {

	/**
	 * The JSON path presents nothing live, so the provider is never asked to stream.
	 *
	 * @since 2.4.0
	 * @return bool
	 */
	public function wants_stream(): bool {
		return false;
	}

	/**
	 * No-op.
	 *
	 * @since 2.4.0
	 * @param int    $step Loop iteration.
	 * @param string $tool Tool name.
	 * @return void
	 */
	public function on_tool_announced( int $step, string $tool ): void {} // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Interface contract.

	/**
	 * No-op.
	 *
	 * @since 2.4.0
	 * @param int    $step  Loop iteration.
	 * @param string $tool  Tool name.
	 * @param int    $words Words so far.
	 * @return void
	 */
	public function on_step_progress( int $step, string $tool, int $words ): void {} // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Interface contract.

	/**
	 * No-op.
	 *
	 * @since 2.4.0
	 * @return void
	 */
	public function on_tick(): void {}

	/**
	 * Ignore the run opening.
	 *
	 * @since 2.4.0
	 * @param TurnContext $context What the turn resolved.
	 * @return void
	 */
	public function on_run_open( TurnContext $context ): void {} // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Interface contract.

	/**
	 * Ignore a step starting.
	 *
	 * @since 2.4.0
	 * @param int    $step Loop iteration.
	 * @param string $tool Tool name.
	 * @return void
	 */
	public function on_step_start( int $step, string $tool ): void {} // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Interface contract.

	/**
	 * Ignore a step ending.
	 *
	 * @since 2.4.0
	 * @since NEXT_VERSION Takes the step's label.
	 * @param int    $step  Loop iteration.
	 * @param string $tool  Tool name.
	 * @param bool   $ok    Whether the tool succeeded.
	 * @param string $label Line for the finished step.
	 * @return void
	 */
	public function on_step_end( int $step, string $tool, bool $ok, string $label ): void {} // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Interface contract.

	/**
	 * Ignore reply text.
	 *
	 * @since 2.4.0
	 * @param string $delta New reply text.
	 * @return void
	 */
	public function on_text_delta( string $delta ): void {} // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Interface contract.

	/**
	 * Ignore a text reset.
	 *
	 * @since 2.4.0
	 * @return void
	 */
	public function on_text_reset(): void {}

	/**
	 * Never ask the turn to stop.
	 *
	 * @since 2.4.0
	 * @return bool
	 */
	public function should_stop(): bool {
		return false;
	}

	/**
	 * Ignore the finished turn.
	 *
	 * @since 2.4.0
	 * @param array<string, mixed> $payload     The JSON body.
	 * @param string               $turn_status Turn status.
	 * @return void
	 */
	public function on_done( array $payload, string $turn_status ): void {} // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Interface contract.

	/**
	 * Ignore the provider failure.
	 *
	 * @since 2.4.0
	 * @param string   $code        Error code.
	 * @param string   $message     Error message.
	 * @param int      $http_status HTTP status.
	 * @param int|null $retry_after Seconds until reset, for a 429.
	 * @return void
	 */
	public function on_error( string $code, string $message, int $http_status, ?int $retry_after ): void {} // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Interface contract.
}
