<?php
/**
 * Presents a Generator run live, as server-sent events.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Modules\Generator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Rest\RunControl;
use Plume\Rest\SseEmitter;

/**
 * Maps the moments of a streamed post generation to the event protocol of the
 * streaming spec (§4): `run.open`, `text.delta` (part `draft`), `done` and `error`.
 *
 * Stop is the only way to end a run early. A browser that simply goes away never sets
 * the flag, so the run finishes, the post is saved and the credits are charged, as on
 * the JSON path (see SseEmitter).
 *
 * @since NEXT_VERSION
 */
final class GeneratorStreamRun {

	/**
	 * Minimum seconds between two reads of the Stop flag.
	 *
	 * @since NEXT_VERSION
	 */
	public const STOP_POLL_S = 0.5;

	/**
	 * Run status of a generation that finished.
	 *
	 * @since NEXT_VERSION
	 */
	public const COMPLETE = 'complete';

	/**
	 * Run status of a generation that Stop cut short.
	 *
	 * @since NEXT_VERSION
	 */
	public const STOPPED = 'stopped';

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
	 * Constructor.
	 *
	 * @since NEXT_VERSION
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
	 * @since NEXT_VERSION
	 * @return string
	 */
	public function run_id(): string {
		return $this->run_id;
	}

	/**
	 * Record the run's owner, then switch the response to an event stream (run.open).
	 *
	 * The owner is recorded first, so a Stop sent as soon as `run.open` arrives finds it.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id Owner of the run.
	 * @return bool False when headers are already out, so no stream is possible and the
	 *              caller answers in JSON.
	 */
	public function open( int $user_id ): bool {
		if ( ! $this->emitter->can_begin() ) {
			return false;
		}
		RunControl::open( $this->run_id, $user_id, 'generator' );
		$this->emitter->begin(
			$this->run_id,
			[
				'feature'     => 'generator',
				'heartbeat_s' => SseEmitter::PING_INTERVAL_S,
			]
		);
		return true;
	}

	/**
	 * Send a piece of the draft.
	 *
	 * @since NEXT_VERSION
	 * @param string $delta New Markdown.
	 * @return void
	 */
	public function text_delta( string $delta ): void {
		if ( '' === $delta ) {
			return;
		}
		$this->emitter->event(
			'text.delta',
			[
				'delta' => $delta,
				'part'  => 'draft',
			]
		);
	}

	/**
	 * Whether the user pressed Stop; reads the flag at most every STOP_POLL_S.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function should_stop(): bool {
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
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function tick(): void {
		$this->emitter->ping();
	}

	/**
	 * Send done, then end the response.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $body       The JSON body of the generate route.
	 * @param string               $run_status COMPLETE or STOPPED. Sent as `run_status`, because
	 *                                         the body's own `status` is the post status.
	 * @return void
	 */
	public function done( array $body, string $run_status ): void {
		$this->emitter->event( 'done', array_merge( $body, [ 'run_status' => $run_status ] ) );
		$this->finish();
	}

	/**
	 * Send error, then end the response.
	 *
	 * @since NEXT_VERSION
	 * @param string $code        Error code.
	 * @param string $message     Error message.
	 * @param int    $http_status Status the JSON path would have returned.
	 * @return void
	 */
	public function error( string $code, string $message, int $http_status ): void {
		$this->emitter->event(
			'error',
			[
				'code'        => $code,
				'message'     => $message,
				'http_status' => $http_status,
			]
		);
		$this->finish();
	}

	/**
	 * Forget the run, then end the response.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	private function finish(): void {
		RunControl::close( $this->run_id );
		$this->emitter->end();
	}
}
