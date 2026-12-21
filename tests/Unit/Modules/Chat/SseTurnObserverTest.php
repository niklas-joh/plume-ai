<?php

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Chat;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\DB\ConversationStore;
use Plume\Modules\Chat\SseTurnObserver;
use Plume\Modules\Chat\TurnContext;
use Plume\Modules\Chat\TurnResult;
use Plume\Providers\ProviderInterface;
use Plume\Rest\SseEmitter;
use PHPUnit\Framework\TestCase;

/**
 * Each turn hook becomes the right SSE frame.
 */
class SseTurnObserverTest extends TestCase {

	private const RUN = '0b7e3c1a-1111-4222-8333-944455556666';

	private string $out = '';
	private int $finished = 0;
	private float $now = 100.0;
	private int $polls = 0;
	private bool $flag = false;
	/** @var array<string, mixed> */
	private array $transients = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( static fn( $data, $flags = 0 ) => json_encode( $data, $flags ) );
		Functions\when( 'set_transient' )->alias(
			function ( $k, $v ) {
				$this->transients[ $k ] = $v;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( $k ) {
				unset( $this->transients[ $k ] );
				return true;
			}
		);
	}

	protected function tearDown(): void {
		ignore_user_abort( false );
		Monkey\tearDown();
		parent::tearDown();
	}

	private bool $headers_sent = false;

	private function observer(): SseTurnObserver {
		$emitter = new SseEmitter(
			write: function ( string $b ): void {
				$this->out .= $b;
			},
			flush: static function (): void {},
			send_header: static function (): void {},
			finish: function (): void {
				++$this->finished;
			},
			clock: fn(): float => $this->now,
			clear_buffers: static function (): void {},
			headers_sent: fn(): bool => $this->headers_sent,
		);
		return new SseTurnObserver(
			$emitter,
			self::RUN,
			fn(): float => $this->now,
			function ( string $id ): bool {
				++$this->polls;
				return $this->flag;
			}
		);
	}

	private function open( SseTurnObserver $observer ): void {
		$observer->on_run_open(
			new TurnContext(
				conv_id: 5,
				user_id: 9,
				user_message_id: 41,
				store: $this->createMock( ConversationStore::class ),
				provider: $this->createMock( ProviderInterface::class ),
				provider_slug: 'claude',
				model: '',
				surface: 'admin_chat',
				system: '',
				messages: [],
			)
		);
	}

	/** @return array<int, array{event: string, data: array}> */
	private function frames(): array {
		$frames = [];
		foreach ( explode( "\n\n", trim( $this->out ) ) as $block ) {
			if ( str_starts_with( $block, ':' ) ) {
				continue;
			}
			preg_match( '/^event: (.+)$/m', $block, $event );
			preg_match( '/^data: (.+)$/m', $block, $data );
			$frames[] = [
				'event' => $event[1],
				'data'  => json_decode( $data[1], true ),
			];
		}
		return $frames;
	}

	private function events(): array {
		return array_column( $this->frames(), 'event' );
	}

	public function test_run_open_records_the_owner_and_describes_the_run(): void {
		$this->open( $this->observer() );
		$this->assertSame( [ 'user_id' => 9, 'feature' => 'chat' ], $this->transients[ 'plume_run_' . self::RUN ] );
		$this->assertSame(
			[
				'feature'         => 'chat',
				'conversation_id' => 5,
				'user_message_id' => 41,
				'heartbeat_s'     => 10,
				'run_id'          => self::RUN,
			],
			$this->frames()[0]['data']
		);
	}

	public function test_step_start_is_sent_once_per_call_and_never_for_chat_response(): void {
		$observer = $this->observer();
		$this->open( $observer );
		$observer->on_tool_announced( 1, 'get_post_content' );
		$observer->on_step_start( 1, 'get_post_content' );
		$observer->on_step_end( 1, 'get_post_content', true, 'Reading “Spring”' );
		$observer->on_tool_announced( 2, 'chat_response' );
		$observer->on_step_start( 2, 'get_post_content' );
		$this->assertSame( [ 'run.open', 'step.start', 'step.end', 'step.start' ], $this->events() );
		$this->assertSame(
			[
				'step'   => 1,
				'tool'   => 'get_post_content',
				'call'   => 1,
				'label'  => 'Reading your post',
				'run_id' => self::RUN,
			],
			$this->frames()[1]['data']
		);
		$this->assertSame(
			[
				'step'   => 1,
				'tool'   => 'get_post_content',
				'call'   => 1,
				'ok'     => true,
				'label'  => 'Reading “Spring”',
				'run_id' => self::RUN,
			],
			$this->frames()[2]['data']
		);
	}

	public function test_two_calls_of_one_tool_in_a_response_are_two_steps(): void {
		$observer = $this->observer();
		$this->open( $observer );
		// Both arrive while the response streams, then run one after the other.
		$observer->on_tool_announced( 1, 'get_post_content' );
		$observer->on_tool_announced( 1, 'get_post_content' );
		$observer->on_step_start( 1, 'get_post_content' );
		$observer->on_step_end( 1, 'get_post_content', true, 'Reading “A”' );
		$observer->on_step_start( 1, 'get_post_content' );
		$observer->on_step_end( 1, 'get_post_content', false, 'Reading your post' );

		$frames = $this->frames();
		$this->assertSame( [ 'run.open', 'step.start', 'step.start', 'step.end', 'step.end' ], $this->events() );
		$this->assertSame( [ 1, 2 ], [ $frames[1]['data']['call'], $frames[2]['data']['call'] ] );
		$this->assertSame( [ 1, true ], [ $frames[3]['data']['call'], $frames[3]['data']['ok'] ] );
		$this->assertSame( [ 2, false ], [ $frames[4]['data']['call'], $frames[4]['data']['ok'] ] );
	}

	public function test_a_call_that_was_not_announced_starts_when_it_runs(): void {
		$observer = $this->observer();
		$this->open( $observer );
		$observer->on_step_start( 1, 'search_posts' );
		$observer->on_step_end( 1, 'search_posts', true, 'Searching your posts for “tea”' );
		$this->assertSame( [ 'run.open', 'step.start', 'step.end' ], $this->events() );
		$this->assertSame( 'Searching your posts', $this->frames()[1]['data']['label'] );
	}

	public function test_step_progress_is_throttled_to_two_seconds(): void {
		$observer = $this->observer();
		$this->open( $observer );
		$observer->on_step_progress( 2, 'submit_post_content', 10 );
		$this->now += 1.0;
		$observer->on_step_progress( 2, 'submit_post_content', 50 );
		$this->now += 1.1;
		$observer->on_step_progress( 2, 'submit_post_content', 90 );
		$progress = array_values( array_filter( $this->frames(), static fn( $f ) => 'step.progress' === $f['event'] ) );
		$this->assertSame( [ 10, 90 ], array_column( array_column( $progress, 'data' ), 'words' ) );
	}

	public function test_text_reset_is_only_sent_after_text(): void {
		$observer = $this->observer();
		$this->open( $observer );
		$observer->on_text_reset();
		$observer->on_text_delta( '' );
		$observer->on_text_delta( 'Hello' );
		$observer->on_text_reset();
		$observer->on_text_reset();
		$this->assertSame( [ 'run.open', 'text.delta', 'text.reset' ], $this->events() );
		$this->assertSame( 'reply', $this->frames()[1]['data']['part'] );
	}

	public function test_done_carries_the_json_body_unchanged_plus_status_and_ends(): void {
		$observer = $this->observer();
		$this->open( $observer );
		$body = [
			'content'      => 'Saved.',
			'post_actions' => [ [ 'action' => 'seo_applied', 'post_id' => 4 ] ],
			'credits'      => 3,
		];
		$observer->on_done( $body, TurnResult::STOPPED );
		$done = $this->frames()[1];
		$this->assertSame( 'done', $done['event'] );
		$this->assertSame( array_merge( [ 'status' => 'stopped' ], $body, [ 'run_id' => self::RUN ] ), $done['data'] );
		$this->assertSame( 1, $this->finished );
		$this->assertArrayNotHasKey( 'plume_run_' . self::RUN, $this->transients );
	}

	public function test_error_carries_status_and_retry_after(): void {
		$observer = $this->observer();
		$this->open( $observer );
		$observer->on_error( 'rate_limit_exceeded', 'Out of credits.', 429, 3600 );
		$this->assertSame(
			[
				'code'        => 'rate_limit_exceeded',
				'message'     => 'Out of credits.',
				'http_status' => 429,
				'retry_after' => 3600,
				'run_id'      => self::RUN,
			],
			$this->frames()[1]['data']
		);
		$this->assertSame( 1, $this->finished );
	}

	public function test_error_without_retry_after_omits_it(): void {
		$observer = $this->observer();
		$this->open( $observer );
		$observer->on_error( 'provider_error', 'Boom', 502, null );
		$this->assertArrayNotHasKey( 'retry_after', $this->frames()[1]['data'] );
	}

	public function test_the_stop_flag_is_read_at_most_every_half_second_and_latches(): void {
		$observer = $this->observer();
		$this->assertFalse( $observer->should_stop() );
		$this->assertFalse( $observer->should_stop() );
		$this->assertSame( 1, $this->polls );
		$this->flag = true;
		$this->now += 0.4;
		$this->assertFalse( $observer->should_stop() );
		$this->now += 0.2;
		$this->assertTrue( $observer->should_stop() );
		$this->flag = false;
		$this->now += 5;
		$this->assertTrue( $observer->should_stop() );
		$this->assertSame( 2, $this->polls );
	}

	public function test_a_tick_sends_a_throttled_ping(): void {
		$observer = $this->observer();
		$this->open( $observer );
		$observer->on_tick();
		$this->now += 10.5;
		$observer->on_tick();
		$observer->on_tick();
		$this->assertSame( 1, substr_count( $this->out, ': ping' ) );
	}

	public function test_it_wants_a_stream(): void {
		$this->assertTrue( $this->observer()->wants_stream() );
	}

	// ── Headers already sent: no stream is possible ───────────────────────────

	public function test_it_goes_quiet_when_headers_are_already_sent(): void {
		$this->headers_sent = true;
		$observer           = $this->observer();
		$this->open( $observer );
		$observer->on_text_delta( 'Hello' );
		$observer->on_tick();
		$observer->on_done( [ 'content' => 'Hello' ], TurnResult::COMPLETE );
		$observer->on_error( 'x', 'y', 500, null );

		$this->assertFalse( $observer->wants_stream() );
		$this->assertFalse( $observer->should_stop() );
		$this->assertSame( '', $this->out, 'Nothing is written.' );
		$this->assertSame( 0, $this->finished, 'The response is not ended, so the JSON reply goes out.' );
		$this->assertSame( [], $this->transients, 'No run is recorded.' );
		$this->assertSame( 0, $this->polls );
	}
}
