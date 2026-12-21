<?php

declare( strict_types=1 );

namespace Plume\Tests\Helpers;

use Plume\Modules\Chat\TurnContext;
use Plume\Modules\Chat\TurnObserver;

/**
 * Test double that records every observer call as [ method, ...args ].
 */
final class RecordingTurnObserver implements TurnObserver {

	/** @var array<int, array<int, mixed>> */
	public array $events = [];

	public bool $stop = false;

	public bool $stream = false;

	public function wants_stream(): bool {
		return $this->stream;
	}

	public function on_tool_announced( int $step, string $tool ): void {
		$this->events[] = [ 'on_tool_announced', $step, $tool ];
	}

	public function on_step_progress( int $step, string $tool, int $words ): void {
		$this->events[] = [ 'on_step_progress', $step, $tool, $words ];
	}

	public function on_tick(): void {
		$this->events[] = [ 'on_tick' ];
	}

	public function on_run_open( TurnContext $context ): void {
		$this->events[] = [ 'on_run_open', $context ];
	}

	public function on_step_start( int $step, string $tool ): void {
		$this->events[] = [ 'on_step_start', $step, $tool ];
	}

	/**
	 * @var array<int, string> Labels passed to on_step_end, in call order.
	 */
	public array $step_labels = [];

	public function on_step_end( int $step, string $tool, bool $ok, string $label ): void {
		$this->events[]      = [ 'on_step_end', $step, $tool, $ok ];
		$this->step_labels[] = $label;
	}

	public function on_text_delta( string $delta ): void {
		$this->events[] = [ 'on_text_delta', $delta ];
	}

	public function on_text_reset(): void {
		$this->events[] = [ 'on_text_reset' ];
	}

	public function should_stop(): bool {
		return $this->stop;
	}

	public function on_done( array $payload, string $turn_status ): void {
		$this->events[] = [ 'on_done', $payload, $turn_status ];
	}

	public function on_error( string $code, string $message, int $http_status, ?int $retry_after ): void {
		$this->events[] = [ 'on_error', $code, $message, $http_status, $retry_after ];
	}

	/** @return string[] Method names in call order. */
	public function names(): array {
		return array_column( $this->events, 0 );
	}
}
