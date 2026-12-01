<?php
namespace Plume\Tests\Unit\Providers;

use Plume\Providers\StreamControl;
use Plume\Providers\StreamEvent;
use PHPUnit\Framework\TestCase;

class StreamControlTest extends TestCase {

	public function test_request_stop_stops_without_a_poller(): void {
		$control = new StreamControl();
		$this->assertFalse( $control->should_stop() );
		$this->assertFalse( $control->is_stopped() );
		$control->request_stop();
		$this->assertTrue( $control->is_stopped() );
		$this->assertTrue( $control->should_stop() );
	}

	public function test_poller_is_called_on_every_check_until_true_and_result_is_sticky(): void {
		$calls   = 0;
		$control = new StreamControl(
			function () use ( &$calls ): bool {
				return ++$calls >= 3;
			}
		);
		$this->assertFalse( $control->should_stop() );
		$this->assertFalse( $control->should_stop() );
		$this->assertFalse( $control->is_stopped() );
		$this->assertTrue( $control->should_stop() );
		$this->assertTrue( $control->should_stop() );
		$this->assertTrue( $control->is_stopped() );
		$this->assertSame( 3, $calls );
	}

	public function test_is_stopped_never_polls(): void {
		$calls   = 0;
		$control = new StreamControl( function () use ( &$calls ): bool { ++$calls; return true; } );
		$this->assertFalse( $control->is_stopped() );
		$this->assertSame( 0, $calls );
	}

	public function test_tick_calls_on_tick(): void {
		$ticks   = 0;
		$control = new StreamControl( null, function () use ( &$ticks ): void { ++$ticks; } );
		$control->tick();
		$control->tick();
		$this->assertSame( 2, $ticks );
		( new StreamControl() )->tick(); // No callable: no error.
	}

	public function test_stream_event_named_constructors(): void {
		$t = StreamEvent::text_delta( 'Hi' );
		$this->assertSame( [ StreamEvent::TEXT_DELTA, 'Hi', -1, '', '', [] ], [ $t->kind, $t->text, $t->index, $t->id, $t->name, $t->usage ] );
		$s = StreamEvent::tool_start( 1, 'toolu_1', 'chat_response' );
		$this->assertSame( [ StreamEvent::TOOL_START, '', 1, 'toolu_1', 'chat_response' ], [ $s->kind, $s->text, $s->index, $s->id, $s->name ] );
		$a = StreamEvent::tool_args_delta( 1, '{"a"' );
		$this->assertSame( [ StreamEvent::TOOL_ARGS_DELTA, '{"a"', 1 ], [ $a->kind, $a->text, $a->index ] );
		$u = StreamEvent::usage( [ 'input_tokens' => 3 ] );
		$this->assertSame( [ StreamEvent::USAGE, [ 'input_tokens' => 3 ] ], [ $u->kind, $u->usage ] );
	}
}
