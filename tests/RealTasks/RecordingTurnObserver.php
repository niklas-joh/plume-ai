<?php
/**
 * A turn observer that asks for a stream and records the steps, for the real tasks.
 *
 * The chat screen's streamed turn uses SseTurnObserver, which writes server-sent events.
 * This observer takes its place in a test: wants_stream() is true, so the controller calls
 * the provider's streaming path exactly as it does for the screen, but nothing is written
 * to the output. The steps it records (which tool ran, in which order, and whether it
 * finished) are what the screen would show while the turn runs.
 *
 * @package Plume\Tests\RealTasks
 */

declare( strict_types=1 );

namespace Plume\Tests\RealTasks;

use Plume\Modules\Chat\TurnContext;
use Plume\Modules\Chat\TurnObserver;

/**
 * @since NEXT_VERSION
 */
final class RecordingTurnObserver implements TurnObserver {

	/**
	 * Steps in the order they started: tool name and whether it ended well.
	 *
	 * @since NEXT_VERSION
	 * @var array<int, array{tool:string, ok:bool|null}>
	 */
	public array $steps = [];

	/**
	 * The turn's final status from on_done(), '' until then.
	 *
	 * @since NEXT_VERSION
	 */
	public string $turn_status = '';

	/**
	 * The error code from on_error(), '' when there was none.
	 *
	 * @since NEXT_VERSION
	 */
	public string $error_code = '';

	/**
	 * Characters of reply text that streamed, to prove the stream ran.
	 *
	 * @since NEXT_VERSION
	 */
	public int $streamed_characters = 0;

	/**
	 * Ask for the provider's streaming path, as the chat screen does.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function wants_stream(): bool {
		return true;
	}

	/**
	 * Nothing to open: no output is written.
	 *
	 * @since NEXT_VERSION
	 * @param TurnContext $context The resolved turn.
	 * @return void
	 */
	public function on_run_open( TurnContext $context ): void {} // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Interface contract.

	/**
	 * Record a step that started.
	 *
	 * @since NEXT_VERSION
	 * @param int    $step Loop iteration.
	 * @param string $tool Tool name.
	 * @return void
	 */
	public function on_step_start( int $step, string $tool ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Interface contract.
		$this->steps[] = [
			'tool' => $tool,
			'ok'   => null,
		];
	}

	/**
	 * Nothing to record: the step is recorded when it starts.
	 *
	 * @since NEXT_VERSION
	 * @param int    $step Loop iteration.
	 * @param string $tool Tool name.
	 * @return void
	 */
	public function on_tool_announced( int $step, string $tool ): void {} // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Interface contract.

	/**
	 * Nothing to record.
	 *
	 * @since NEXT_VERSION
	 * @param int    $step  Loop iteration.
	 * @param string $tool  Tool name.
	 * @param int    $words Words so far.
	 * @return void
	 */
	public function on_step_progress( int $step, string $tool, int $words ): void {} // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Interface contract.

	/**
	 * Nothing to do on a heartbeat.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function on_tick(): void {}

	/**
	 * Mark the newest open step for this tool as ended.
	 *
	 * @since NEXT_VERSION
	 * @param int    $step Loop iteration.
	 * @param string $tool Tool name.
	 * @param bool   $ok   Whether the step succeeded.
	 * @return void
	 */
	public function on_step_end( int $step, string $tool, bool $ok ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Interface contract.
		for ( $i = count( $this->steps ) - 1; $i >= 0; $i-- ) {
			if ( $tool === $this->steps[ $i ]['tool'] && null === $this->steps[ $i ]['ok'] ) {
				$this->steps[ $i ]['ok'] = $ok;
				return;
			}
		}
	}

	/**
	 * Count streamed reply characters, never keep the text.
	 *
	 * @since NEXT_VERSION
	 * @param string $delta Reply text.
	 * @return void
	 */
	public function on_text_delta( string $delta ): void {
		$this->streamed_characters += mb_strlen( $delta );
	}

	/**
	 * Nothing to reset: no text is kept.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function on_text_reset(): void {}

	/**
	 * The person never presses Stop in a test.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function should_stop(): bool {
		return false;
	}

	/**
	 * Keep the turn's final status.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,mixed> $payload     The JSON body of the turn.
	 * @param string              $turn_status How the turn ended.
	 * @return void
	 */
	public function on_done( array $payload, string $turn_status ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Interface contract.
		$this->turn_status = $turn_status;
	}

	/**
	 * Keep the error code only; the message may hold provider text.
	 *
	 * @since NEXT_VERSION
	 * @param string   $code        Error code.
	 * @param string   $message     Error message.
	 * @param int      $http_status HTTP status.
	 * @param int|null $retry_after Seconds to wait, if any.
	 * @return void
	 */
	public function on_error( string $code, string $message, int $http_status, ?int $retry_after ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Interface contract.
		$this->error_code = $code;
	}
}
