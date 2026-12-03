<?php

declare( strict_types=1 );

namespace Plume\Tests\Unit\Rest;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Rest\SseEmitter;
use PHPUnit\Framework\TestCase;

/**
 * The SSE writer: headers, framing, heartbeat and surviving a dropped connection.
 */
class SseEmitterTest extends TestCase {

	private string $out = '';
	private array $headers = [];
	private int $finished = 0;
	private float $now = 1000.0;
	private bool $headers_already_sent = false;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'wp_json_encode' )->alias( static fn( $data, $flags = 0 ) => json_encode( $data, $flags ) );
	}

	protected function tearDown(): void {
		ignore_user_abort( false );
		Monkey\tearDown();
		parent::tearDown();
	}

	private function emitter( ?callable $write = null ): SseEmitter {
		return new SseEmitter(
			write: $write ?? function ( string $bytes ): void {
				$this->out .= $bytes;
			},
			flush: static function (): void {},
			send_header: function ( string $line ): void {
				$this->headers[] = $line;
			},
			finish: function (): void {
				++$this->finished;
			},
			clock: fn(): float => $this->now,
			clear_buffers: static function (): void {},
			headers_sent: fn(): bool => $this->headers_already_sent,
		);
	}

	/** @return array<int, array{id: string, event: string, data: array}> */
	private function frames(): array {
		$frames = [];
		foreach ( explode( "\n\n", trim( $this->out ) ) as $block ) {
			if ( str_starts_with( $block, ':' ) ) {
				continue;
			}
			$frame = [];
			foreach ( explode( "\n", $block ) as $line ) {
				[ $field, $value ] = explode( ': ', $line, 2 );
				$frame[ $field ]   = 'data' === $field ? json_decode( $value, true ) : $value;
			}
			$frames[] = $frame;
		}
		return $frames;
	}

	public function test_it_can_begin_only_while_headers_are_unsent(): void {
		$this->assertTrue( $this->emitter()->can_begin() );
		$this->headers_already_sent = true;
		$this->assertFalse( $this->emitter()->can_begin() );
	}

	public function test_begin_keeps_php_running_when_the_browser_leaves(): void {
		ignore_user_abort( false );
		$this->emitter()->begin( 'run-1', [ 'feature' => 'chat' ] );
		$this->assertSame( 1, ignore_user_abort() );
	}

	public function test_begin_sends_the_stream_headers_in_order(): void {
		$this->emitter()->begin( 'run-1', [] );
		$this->assertSame(
			[
				'Content-Type: text/event-stream; charset=utf-8',
				'Cache-Control: no-cache, no-transform',
				'X-Accel-Buffering: no',
				'X-Content-Type-Options: nosniff',
			],
			$this->headers
		);
	}

	public function test_begin_pads_then_sends_run_open_with_the_run_id(): void {
		$this->emitter()->begin( 'run-1', [ 'feature' => 'chat' ] );
		$this->assertStringStartsWith( ':' . str_repeat( ' ', SseEmitter::PADDING_BYTES ) . "\n\n", $this->out );
		$frames = $this->frames();
		$this->assertSame( 'run.open', $frames[0]['event'] );
		$this->assertSame( [ 'feature' => 'chat', 'run_id' => 'run-1' ], $frames[0]['data'] );
	}

	public function test_ids_are_monotonic_from_one(): void {
		$emitter = $this->emitter();
		$emitter->begin( 'r', [] );
		$emitter->event( 'text.delta', [ 'delta' => 'a' ] );
		$emitter->event( 'text.delta', [ 'delta' => 'b' ] );
		$this->assertSame( [ '1', '2', '3' ], array_column( $this->frames(), 'id' ) );
	}

	public function test_nothing_is_written_before_begin_or_after_end(): void {
		$emitter = $this->emitter();
		$emitter->event( 'text.delta', [ 'delta' => 'early' ] );
		$this->assertSame( '', $this->out );
		$emitter->begin( 'r', [] );
		$emitter->end();
		$before = $this->out;
		$emitter->event( 'text.delta', [ 'delta' => 'late' ] );
		$this->assertSame( $before, $this->out );
	}

	public function test_ping_is_throttled_to_ten_seconds_since_the_last_write(): void {
		$emitter = $this->emitter();
		$emitter->begin( 'r', [] );
		$emitter->ping();
		$this->assertStringNotContainsString( ': ping', $this->out );
		$this->now += 9.9;
		$emitter->ping();
		$this->assertStringNotContainsString( ': ping', $this->out );
		$this->now += 0.2;
		$emitter->ping();
		$this->assertSame( 1, substr_count( $this->out, ': ping' ) );
		$emitter->ping();
		$this->assertSame( 1, substr_count( $this->out, ': ping' ) );
	}

	public function test_a_failing_write_never_throws(): void {
		$calls   = 0;
		$emitter = $this->emitter(
			static function () use ( &$calls ): void {
				++$calls;
				throw new \RuntimeException( 'Broken pipe' );
			}
		);
		$emitter->begin( 'r', [] );
		$emitter->event( 'text.delta', [ 'delta' => 'x' ] );
		$emitter->end();
		$this->assertSame( 3, $calls );
		$this->assertSame( 1, $this->finished );
	}

	public function test_end_runs_the_finisher_once(): void {
		$emitter = $this->emitter();
		$emitter->begin( 'r', [] );
		$emitter->end();
		$emitter->end();
		$this->assertSame( 1, $this->finished );
	}

	public function test_payloads_keep_unicode_and_never_break_a_frame(): void {
		$emitter = $this->emitter();
		$emitter->begin( 'r', [] );
		$emitter->event( 'text.delta', [ 'delta' => "Café\n\nline" ] );
		$frames = $this->frames();
		$this->assertCount( 2, $frames );
		$this->assertSame( "Café\n\nline", $frames[1]['data']['delta'] );
	}
}
