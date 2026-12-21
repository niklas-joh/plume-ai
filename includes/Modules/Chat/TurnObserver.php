<?php
/**
 * Observation points of one Chat turn.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What happens during a Chat turn, as seen by whoever presents it.
 *
 * ChatRestController::send_message() drives one code path for every response
 * mode and reports each moment of the turn here. Each hook names the streaming
 * event it maps to (docs/superpowers/specs/2026-11-22-streaming-design.md §4).
 *
 * Call guarantees:
 * - on_run_open() never fires when the request was rejected before the provider
 *   was called (403, 422, 503), so those keep their JSON status.
 * - on_done() fires only after everything the turn stores has been stored.
 * - on_text_reset() fires on every loop continuation.
 *
 * Internal to Plume. When wants_stream() is true and the provider streams, run_turn()
 * calls `stream()` instead of `complete()`, which feeds on_tool_announced(),
 * on_text_delta(), on_step_progress() and on_tick(), and polls should_stop().
 *
 * @since 2.4.0
 */
interface TurnObserver {

	/**
	 * Whether this observer presents the turn live, so the provider should stream.
	 *
	 * @since 2.4.0
	 * @return bool
	 */
	public function wants_stream(): bool;

	/**
	 * The turn is accepted and about to call the provider (run.open).
	 *
	 * @since 2.4.0
	 * @param TurnContext $context What the turn resolved.
	 * @return void
	 */
	public function on_run_open( TurnContext $context ): void;

	/**
	 * A tool call of loop iteration $step is about to run in PHP (step.start).
	 *
	 * The tool chat_response is never a step. The label shown while a tool runs is the observer's concern.
	 *
	 * @since 2.4.0
	 * @param int    $step Loop iteration, starting at 1.
	 * @param string $tool Tool name.
	 * @return void
	 */
	public function on_step_start( int $step, string $tool ): void;

	/**
	 * A tool call of loop iteration $step has started streaming; its arguments are still arriving.
	 *
	 * Fires before on_step_start() for the same call, and only on the streaming path.
	 * Never fires for chat_response.
	 *
	 * @since 2.4.0
	 * @param int    $step Loop iteration, starting at 1.
	 * @param string $tool Tool name.
	 * @return void
	 */
	public function on_tool_announced( int $step, string $tool ): void;

	/**
	 * Long tool arguments are still arriving (step.progress); the observer throttles.
	 *
	 * @since 2.4.0
	 * @param int    $step  Loop iteration, starting at 1.
	 * @param string $tool  Tool name.
	 * @param int    $words Words of the tool's main text received so far.
	 * @return void
	 */
	public function on_step_progress( int $step, string $tool, int $words ): void;

	/**
	 * Called while the provider call waits or streams (about once a second), for heartbeats.
	 *
	 * @since 2.4.0
	 * @return void
	 */
	public function on_tick(): void;

	/**
	 * That tool has run (step.end).
	 *
	 * @since 2.4.0
	 * @since NEXT_VERSION Takes the step's label, which can now name what the call was about.
	 * @param int    $step  Loop iteration, starting at 1.
	 * @param string $tool  Tool name.
	 * @param bool   $ok    False when the tool result carries an 'error', or the call was refused.
	 * @param string $label Translated line for the finished step (ChatSteps::label()).
	 * @return void
	 */
	public function on_step_end( int $step, string $tool, bool $ok, string $label ): void;

	/**
	 * Reply text as it is produced (text.delta). The complete() path never calls this.
	 *
	 * @since 2.4.0
	 * @param string $delta New reply text.
	 * @return void
	 */
	public function on_text_delta( string $delta ): void;

	/**
	 * The text sent so far is not the reply, because the loop continues (text.reset).
	 *
	 * Called on every continuation; observers that sent nothing ignore it.
	 *
	 * @since 2.4.0
	 * @return void
	 */
	public function on_text_reset(): void;

	/**
	 * Polled before each provider call after the first, and during a streamed call;
	 * true ends the turn early. The observer throttles its own check.
	 *
	 * @since 2.4.0
	 * @return bool
	 */
	public function should_stop(): bool;

	/**
	 * Terminal: the turn finished (done).
	 *
	 * @since 2.4.0
	 * @param array<string, mixed> $payload     Exactly the JSON body send_message() returns.
	 * @param string               $turn_status One of the TurnResult status constants.
	 * @return void
	 */
	public function on_done( array $payload, string $turn_status ): void;

	/**
	 * Terminal: the provider failed (error).
	 *
	 * Same code, message and status as the JSON error.
	 *
	 * @since 2.4.0
	 * @param string   $code        Error code.
	 * @param string   $message     Error message.
	 * @param int      $http_status HTTP status of the JSON error.
	 * @param int|null $retry_after Seconds until the limit resets; only set for a 429.
	 * @return void
	 */
	public function on_error( string $code, string $message, int $http_status, ?int $retry_after ): void;
}
