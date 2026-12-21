<?php
/**
 * Presents a Chat turn live, as server-sent events.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Rest\RunControl;
use Plume\Rest\SseEmitter;

/**
 * Maps the moments of a Chat turn to the event protocol of the streaming spec (§4).
 *
 * The `done` event carries exactly the JSON body of send_message() plus `status`, so the
 * browser builds the finished message from the same body in both modes.
 *
 * @since 2.4.0
 */
final class SseTurnObserver implements TurnObserver {

	/**
	 * Minimum seconds between two reads of the Stop flag.
	 *
	 * @since 2.4.0
	 */
	public const STOP_POLL_S = 0.5;

	/**
	 * Minimum seconds between two `step.progress` events.
	 *
	 * @since 2.4.0
	 */
	public const PROGRESS_INTERVAL_S = 2.0;

	/**
	 * Heartbeat interval announced in `run.open`, in seconds.
	 *
	 * @since 2.4.0
	 */
	public const HEARTBEAT_S = SseEmitter::PING_INTERVAL_S;

	/**
	 * Returns the current time in seconds.
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Reads the Stop flag for a run ID.
	 *
	 * @var callable
	 */
	private $stop_check;

	/**
	 * `step:tool:call` keys whose step.start has been sent.
	 *
	 * @var array<string, true>
	 */
	private array $started = [];

	/**
	 * Calls announced so far, per `step:tool`, while their arguments stream.
	 *
	 * @var array<string, int>
	 */
	private array $announced = [];

	/**
	 * Calls run so far, per `step:tool`.
	 *
	 * @var array<string, int>
	 */
	private array $executed = [];

	/**
	 * Whether text.delta was sent since the last text.reset.
	 *
	 * @var bool
	 */
	private bool $sent_text = false;

	/**
	 * Time of the last Stop flag read; null before the first.
	 *
	 * @var float|null
	 */
	private ?float $last_poll = null;

	/**
	 * Whether a Stop has been seen.
	 *
	 * @var bool
	 */
	private bool $stopped = false;

	/**
	 * Whether the response could not become a stream, so nothing is sent as events.
	 *
	 * @var bool
	 */
	private bool $non_streaming = false;

	/**
	 * Time of the last step.progress; null before the first.
	 *
	 * @var float|null
	 */
	private ?float $last_progress = null;

	/**
	 * Constructor.
	 *
	 * @since 2.4.0
	 * @param SseEmitter    $emitter    Writes the events.
	 * @param string        $run_id     Run ID (UUID v4).
	 * @param callable|null $clock      Returns the current time in seconds; defaults to microtime( true ).
	 * @param callable|null $stop_check Receives the run ID, returns whether Stop was requested;
	 *                                  defaults to RunControl::stop_requested().
	 */
	public function __construct(
		private readonly SseEmitter $emitter,
		private readonly string $run_id,
		?callable $clock = null,
		?callable $stop_check = null
	) {
		$this->clock      = $clock ?? static fn(): float => microtime( true );
		$this->stop_check = $stop_check ?? static fn( string $id ): bool => RunControl::stop_requested( $id );
	}

	/**
	 * The run ID.
	 *
	 * @since 2.4.0
	 * @return string
	 */
	public function run_id(): string {
		return $this->run_id;
	}

	/**
	 * True unless the response could not become an event stream (see on_run_open()).
	 *
	 * @since 2.4.0
	 * @return bool
	 */
	public function wants_stream(): bool {
		return ! $this->non_streaming;
	}

	/**
	 * Record the run's owner, then switch the response to an event stream (run.open).
	 *
	 * The owner is recorded first, so a Stop sent as soon as `run.open` arrives finds it.
	 * When the response can no longer become a stream, the observer goes quiet instead and
	 * the turn is answered in JSON (the client reads either kind of reply).
	 *
	 * @since 2.4.0
	 * @param TurnContext $context What the turn resolved.
	 * @return void
	 */
	public function on_run_open( TurnContext $context ): void {
		if ( ! $this->emitter->can_begin() ) {
			// Headers are already out, so no stream is possible. Stay silent: the turn runs
			// as on the JSON path and send_message() returns its normal response.
			$this->non_streaming = true;
			return;
		}
		RunControl::open( $this->run_id, $context->user_id, 'chat' );
		$this->emitter->begin(
			$this->run_id,
			[
				'feature'         => 'chat',
				'conversation_id' => $context->conv_id,
				'user_message_id' => $context->user_message_id,
				'heartbeat_s'     => self::HEARTBEAT_S,
			]
		);
	}

	/**
	 * Send step.start once for the call.
	 *
	 * @since 2.4.0
	 * @since NEXT_VERSION Counts calls, so two calls of one tool in a response are two steps.
	 * @param int    $step Loop iteration.
	 * @param string $tool Tool name.
	 * @return void
	 */
	public function on_tool_announced( int $step, string $tool ): void {
		$key                     = $step . ':' . $tool;
		$this->announced[ $key ] = ( $this->announced[ $key ] ?? 0 ) + 1;
		$this->start_step( $step, $tool, $this->announced[ $key ] );
	}

	/**
	 * Send step.start, unless the call was already announced.
	 *
	 * Announcements and runs both follow the order of the calls in the response,
	 * so the nth run of a tool is its nth announcement.
	 *
	 * @since 2.4.0
	 * @param int    $step Loop iteration.
	 * @param string $tool Tool name.
	 * @return void
	 */
	public function on_step_start( int $step, string $tool ): void {
		$key                    = $step . ':' . $tool;
		$this->executed[ $key ] = ( $this->executed[ $key ] ?? 0 ) + 1;
		$this->start_step( $step, $tool, $this->executed[ $key ] );
	}

	/**
	 * Send step.progress, at most every PROGRESS_INTERVAL_S.
	 *
	 * @since 2.4.0
	 * @param int    $step  Loop iteration.
	 * @param string $tool  Tool name.
	 * @param int    $words Words so far.
	 * @return void
	 */
	public function on_step_progress( int $step, string $tool, int $words ): void {
		$now = ( $this->clock )();
		if ( null !== $this->last_progress && $now - $this->last_progress < self::PROGRESS_INTERVAL_S ) {
			return;
		}
		$this->last_progress = $now;
		$this->emitter->event(
			'step.progress',
			[
				'step'  => $step,
				'tool'  => $tool,
				'words' => $words,
			]
		);
	}

	/**
	 * Send step.end, with the call number and the finished step's label.
	 *
	 * @since 2.4.0
	 * @since NEXT_VERSION Sends `call` and `label`.
	 * @param int    $step  Loop iteration.
	 * @param string $tool  Tool name.
	 * @param bool   $ok    False when the tool reported an error.
	 * @param string $label Line for the finished step.
	 * @return void
	 */
	public function on_step_end( int $step, string $tool, bool $ok, string $label ): void {
		$this->emitter->event(
			'step.end',
			[
				'step'  => $step,
				'tool'  => $tool,
				// Tools run one at a time, so the call that ends is the one that started last.
				'call'  => $this->executed[ $step . ':' . $tool ] ?? 1,
				'ok'    => $ok,
				'label' => $label,
			]
		);
	}

	/**
	 * Send text.delta.
	 *
	 * @since 2.4.0
	 * @param string $delta New reply text.
	 * @return void
	 */
	public function on_text_delta( string $delta ): void {
		if ( '' === $delta ) {
			return;
		}
		$this->sent_text = true;
		$this->emitter->event(
			'text.delta',
			[
				'delta' => $delta,
				'part'  => 'reply',
			]
		);
	}

	/**
	 * Send text.reset, when text was sent since the last one.
	 *
	 * @since 2.4.0
	 * @return void
	 */
	public function on_text_reset(): void {
		if ( ! $this->sent_text ) {
			return;
		}
		$this->sent_text = false;
		$this->emitter->event( 'text.reset', [] );
	}

	/**
	 * Whether the user pressed Stop; reads the flag at most every STOP_POLL_S.
	 *
	 * @since 2.4.0
	 * @return bool
	 */
	public function should_stop(): bool {
		if ( $this->non_streaming ) {
			return false;
		}
		if ( $this->stopped ) {
			return true;
		}
		$now = ( $this->clock )();
		if ( null !== $this->last_poll && $now - $this->last_poll < self::STOP_POLL_S ) {
			return false;
		}
		$this->last_poll = $now;
		$this->stopped   = (bool) ( $this->stop_check )( $this->run_id );
		return $this->stopped;
	}

	/**
	 * Send a heartbeat (throttled by the emitter).
	 *
	 * @since 2.4.0
	 * @return void
	 */
	public function on_tick(): void {
		$this->emitter->ping();
	}

	/**
	 * Send done, then end the response.
	 *
	 * @since 2.4.0
	 * @param array<string, mixed> $payload     The JSON body of send_message().
	 * @param string               $turn_status One of the TurnResult status constants.
	 * @return void
	 */
	public function on_done( array $payload, string $turn_status ): void {
		if ( $this->non_streaming ) {
			return;
		}
		$this->emitter->event( 'done', array_merge( [ 'status' => $turn_status ], $payload ) );
		$this->finish();
	}

	/**
	 * Send error, then end the response.
	 *
	 * @since 2.4.0
	 * @param string   $code        Error code.
	 * @param string   $message     Error message.
	 * @param int      $http_status Status the JSON path would have returned.
	 * @param int|null $retry_after Seconds until the limit resets (429 only).
	 * @return void
	 */
	public function on_error( string $code, string $message, int $http_status, ?int $retry_after ): void {
		if ( $this->non_streaming ) {
			return;
		}
		$payload = [
			'code'        => $code,
			'message'     => $message,
			'http_status' => $http_status,
		];
		if ( null !== $retry_after ) {
			$payload['retry_after'] = $retry_after;
		}
		$this->emitter->event( 'error', $payload );
		$this->finish();
	}

	/**
	 * Send step.start once per call; chat_response is never a step.
	 *
	 * The label is the general one: the call's arguments may still be arriving.
	 *
	 * @param int    $step Loop iteration.
	 * @param string $tool Tool name.
	 * @param int    $call Which call of this tool in the iteration, from 1.
	 * @return void
	 */
	private function start_step( int $step, string $tool, int $call ): void {
		if ( 'chat_response' === $tool ) {
			return;
		}
		$key = $step . ':' . $tool . ':' . $call;
		if ( isset( $this->started[ $key ] ) ) {
			return;
		}
		$this->started[ $key ] = true;
		$this->emitter->event(
			'step.start',
			[
				'step'  => $step,
				'tool'  => $tool,
				'call'  => $call,
				'label' => ChatSteps::label( $tool ),
			]
		);
	}

	/**
	 * Forget the run, then end the response.
	 *
	 * @return void
	 */
	private function finish(): void {
		RunControl::close( $this->run_id );
		$this->emitter->end();
	}
}
