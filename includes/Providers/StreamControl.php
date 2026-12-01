<?php
/**
 * Lets a caller stop a streamed provider call and run work while it waits.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stop signal and heartbeat hook for AbstractProvider::stream().
 *
 * The transfer checks should_stop() on every libcurl progress tick (about once a
 * second on an idle link, more often while data flows). A caller whose own check is
 * costly, such as a transient read, throttles it inside its $should_stop callable;
 * that throttle adds to the Stop latency.
 *
 * @since NEXT_VERSION
 */
final class StreamControl {

	/**
	 * Whether a stop was requested or observed.
	 *
	 * @var bool
	 */
	private bool $stopped = false;

	/**
	 * Optional poller returning true once the caller wants to stop.
	 *
	 * @var callable|null
	 */
	private $should_stop;

	/**
	 * Optional callable run on each tick (for example, to send a heartbeat).
	 *
	 * @var callable|null
	 */
	private $on_tick;

	/**
	 * Constructor.
	 *
	 * @since NEXT_VERSION
	 * @param callable|null $should_stop Returns true when the stream should stop; called on every check until then.
	 * @param callable|null $on_tick     Called on every progress tick that does not stop the stream.
	 */
	public function __construct( ?callable $should_stop = null, ?callable $on_tick = null ) {
		$this->should_stop = $should_stop;
		$this->on_tick     = $on_tick;
	}

	/**
	 * Ask the stream to stop at the next tick.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function request_stop(): void {
		$this->stopped = true;
	}

	/**
	 * Whether the stream should stop. Polls the caller's callable until it says yes.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function should_stop(): bool {
		if ( ! $this->stopped && null !== $this->should_stop && ( $this->should_stop )() ) {
			$this->stopped = true;
		}
		return $this->stopped;
	}

	/**
	 * Whether a stop has been requested or observed, without polling.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function is_stopped(): bool {
		return $this->stopped;
	}

	/**
	 * Run the caller's tick callable, if any.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function tick(): void {
		if ( null !== $this->on_tick ) {
			( $this->on_tick )();
		}
	}
}
