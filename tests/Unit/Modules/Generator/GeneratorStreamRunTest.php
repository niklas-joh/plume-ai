<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Generator;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Modules\Generator\GeneratorModule;
use Plume\Modules\Generator\GeneratorStreamRun;
use Plume\Providers\CompletionRequest;
use Plume\Providers\CompletionResponse;
use Plume\Providers\ProviderException;
use Plume\Providers\ProviderInterface;
use Plume\Providers\StreamControl;
use Plume\Providers\StreamEvent;
use Plume\Rest\SseEmitter;
use PHPUnit\Framework\TestCase;

/**
 * The streamed Generator: events, Stop, the saved draft and the credits it reports.
 *
 * @see GeneratorStreamRun
 * @see GeneratorModule::stream_generate()
 */
class GeneratorStreamRunTest extends TestCase {

	private const RUN = '0b7e3c1a-1111-4222-8333-944455556666';

	private string $out = '';
	private int $finished = 0;
	private float $now = 100.0;
	private int $polls = 0;
	private bool $flag = false;
	private bool $headers_sent = false;
	/** @var array<string, mixed> */
	private array $transients = [];
	/** @var array<int, array<string, mixed>> */
	private array $inserted = [];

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
		Functions\when( 'get_current_user_id' )->justReturn( 9 );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'has_blocks' )->justReturn( false );
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => $value );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'is_wp_error' )->alias( static fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'get_edit_post_link' )->alias( static fn( $id ) => "https://example.test/wp-admin/post.php?post={$id}&action=edit" );
		Functions\when( 'wp_insert_post' )->alias(
			function ( array $data ) {
				$this->inserted[] = $data;
				return 77;
			}
		);
		// No credit limit on the site, so the status is null.
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) => $default );
	}

	protected function tearDown(): void {
		ignore_user_abort( false );
		Monkey\tearDown();
		parent::tearDown();
	}

	private function run_object(): GeneratorStreamRun {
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
		return new GeneratorStreamRun(
			$emitter,
			self::RUN,
			fn(): float => $this->now,
			function ( string $id ): bool {
				++$this->polls;
				return $this->flag;
			}
		);
	}

	/** @return array<int, array{event: string, data: array}> */
	private function frames(): array {
		$frames = [];
		foreach ( explode( "\n\n", trim( $this->out ) ) as $block ) {
			if ( '' === $block || str_starts_with( $block, ':' ) ) {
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

	/** @return array<int, string> */
	private function events(): array {
		return array_column( $this->frames(), 'event' );
	}

	/**
	 * A provider that streams the given text pieces, then returns the response.
	 *
	 * @param array<int, string>      $pieces   Text pieces to stream.
	 * @param CompletionResponse|null $response What stream() returns; defaults to the joined text.
	 * @param \Throwable|null         $failure  Thrown instead of returning, after the pieces.
	 */
	private function provider( array $pieces, ?CompletionResponse $response = null, ?\Throwable $failure = null ): ProviderInterface {
		$provider = $this->createMock( ProviderInterface::class );
		$provider->method( 'supports_streaming' )->willReturn( true );
		$provider->method( 'stream' )->willReturnCallback(
			function ( CompletionRequest $req, callable $on_event, ?StreamControl $control = null ) use ( $pieces, $response, $failure ) {
				foreach ( $pieces as $piece ) {
					$on_event( StreamEvent::text_delta( $piece ) );
					$control?->should_stop();
					$control?->tick();
				}
				if ( null !== $failure ) {
					throw $failure;
				}
				return $response ?? new CompletionResponse( implode( '', $pieces ), 'claude-test', 10, 20, [], null, 0, 0, 3 );
			}
		);
		return $provider;
	}

	/**
	 * @param array<string, mixed> $override Fields of the job to replace.
	 * @return array{title: string, wanted: string, provider: ProviderInterface, request: CompletionRequest}
	 */
	private function job( ProviderInterface $provider, array $override = [] ): array {
		return array_merge(
			[
				'title'    => 'Ten tips for better sleep',
				'wanted'   => '',
				'provider' => $provider,
				'request'  => new CompletionRequest( messages: [ [ 'role' => 'user', 'content' => 'x' ] ] ),
			],
			$override
		);
	}

	public function test_a_complete_run_streams_the_draft_then_saves_it(): void {
		$response = GeneratorModule::stream_generate( $this->job( $this->provider( [ '## Sleep', "\n\nGo to bed." ] ) ), $this->run_object() );

		$this->assertSame( [ 'run.open', 'text.delta', 'text.delta', 'done' ], $this->events() );
		$frames = $this->frames();
		$this->assertSame( 'generator', $frames[0]['data']['feature'] );
		$this->assertSame( [ 'delta' => '## Sleep', 'part' => 'draft', 'run_id' => self::RUN ], $frames[1]['data'] );
		$done = $frames[3]['data'];
		$this->assertSame( 'complete', $done['run_status'] );
		$this->assertSame( 77, $done['post_id'] );
		$this->assertSame( 'draft', $done['status'], 'The body keeps the post status; the run status has its own key.' );
		$this->assertSame( 3, $done['credits_used'] );
		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( 'draft', $this->inserted[0]['post_status'] );
		$this->assertSame( 1, $this->finished );
	}

	public function test_the_saved_post_has_exactly_the_fields_the_generator_has_always_sent(): void {
		$kses_calls = 0;
		Functions\when( 'wp_kses_post' )->alias(
			static function ( $html ) use ( &$kses_calls ) {
				++$kses_calls;
				return $html;
			}
		);

		GeneratorModule::stream_generate( $this->job( $this->provider( [ 'Hello world' ] ) ), $this->run_object() );

		$saved = $this->inserted[0];
		ksort( $saved );
		$this->assertSame( [ 'post_author', 'post_content', 'post_status', 'post_title', 'post_type' ], array_keys( $saved ), 'A draft sends no date.' );
		$this->assertSame( 9, $saved['post_author'] );
		$this->assertSame( 'draft', $saved['post_status'] );
		$this->assertSame( 'post', $saved['post_type'], 'The Generator writes posts only.' );
		$this->assertSame( 'Ten tips for better sleep', $saved['post_title'] );
		$this->assertSame( 1, $kses_calls, 'The content is sanitised exactly once.' );
	}

	public function test_a_page_job_is_saved_as_a_page_and_the_done_event_says_so(): void {
		GeneratorModule::stream_generate( $this->job( $this->provider( [ 'Hello world' ] ), [ 'post_type' => 'page' ] ), $this->run_object() );

		$this->assertSame( 'page', $this->inserted[0]['post_type'] );
		$done = $this->frames()[2]['data'];
		$this->assertSame( 'page', $done['post_type'] );
		$this->assertSame( 77, $done['post_id'] );
	}

	public function test_a_job_with_no_type_is_still_saved_as_a_post(): void {
		GeneratorModule::stream_generate( $this->job( $this->provider( [ 'Hello world' ] ) ), $this->run_object() );

		$this->assertSame( 'post', $this->inserted[0]['post_type'] );
		$this->assertSame( 'post', $this->frames()[2]['data']['post_type'] );
	}

	public function test_the_generator_saves_a_post_when_the_write_tools_setting_is_off(): void {
		$asked = [];
		Functions\when( 'get_option' )->alias(
			static function ( $key, $default = false ) use ( &$asked ) {
				$asked[] = $key;
				return 'plume_enable_write_tools' === $key ? false : $default;
			}
		);

		GeneratorModule::stream_generate( $this->job( $this->provider( [ 'Hello world' ] ) ), $this->run_object() );

		$this->assertCount( 1, $this->inserted, 'The Generator is an explicit action and has never obeyed the chat write switch.' );
		$this->assertNotContains( 'plume_enable_write_tools', $asked );
	}

	public function test_the_response_body_carries_the_same_sanitised_content_that_is_stored(): void {
		Functions\when( 'wp_kses_post' )->alias( static fn( $html ) => str_replace( '<script>alert(1)</script>', '', $html ) );
		GeneratorModule::stream_generate( $this->job( $this->provider( [ 'Hello <script>alert(1)</script>world' ] ) ), $this->run_object() );

		$done = $this->frames()[2]['data'];
		$this->assertStringNotContainsString( '<script>', $done['content'] );
		$this->assertSame( $this->inserted[0]['post_content'], $done['content'] );
	}

	public function test_the_run_is_recorded_for_its_owner_and_forgotten_at_the_end(): void {
		GeneratorModule::stream_generate( $this->job( $this->provider( [ 'Hello' ] ) ), $this->run_object() );
		$this->assertArrayNotHasKey( 'plume_run_' . self::RUN, $this->transients );

		$this->out = '';
		$run       = $this->run_object();
		$run->open( 9 );
		$this->assertSame( [ 'user_id' => 9, 'feature' => 'generator' ], $this->transients[ 'plume_run_' . self::RUN ] );
	}

	public function test_a_stopped_run_saves_the_partial_text_as_a_draft_and_reports_it(): void {
		$partial = new CompletionResponse( '## Sleep', 'claude-test', 10, 5, [], null, 0, 0, 2, true );
		GeneratorModule::stream_generate( $this->job( $this->provider( [ '## Sleep' ], $partial ), [ 'wanted' => '2099-01-01T09:00' ] ), $this->run_object() );

		$done = $this->frames()[2]['data'];
		$this->assertSame( 'stopped', $done['run_status'] );
		$this->assertSame( 77, $done['post_id'] );
		$this->assertSame( 2, $done['credits_used'] );
		$this->assertSame( 'draft', $this->inserted[0]['post_status'], 'A half-written post is never scheduled.' );
		$this->assertArrayNotHasKey( 'scheduled_for', $done );
	}

	public function test_a_stop_before_any_text_makes_no_post(): void {
		$partial = new CompletionResponse( '', 'claude-test', 10, 0, [], null, 0, 0, 0, true );
		GeneratorModule::stream_generate( $this->job( $this->provider( [], $partial ) ), $this->run_object() );

		$done = $this->frames()[1]['data'];
		$this->assertSame( 'stopped', $done['run_status'] );
		$this->assertNull( $done['post_id'] );
		$this->assertNull( $done['edit_url'] );
		$this->assertSame( [], $this->inserted );
	}

	public function test_a_stop_that_arrives_too_late_is_a_complete_run(): void {
		$this->flag = true;
		GeneratorModule::stream_generate( $this->job( $this->provider( [ 'All of it' ] ) ), $this->run_object() );

		$this->assertSame( 'complete', $this->frames()[2]['data']['run_status'] );
	}

	public function test_a_provider_failure_becomes_an_error_event_with_the_json_status(): void {
		$failure = new ProviderException( "Monthly usage limit reached.", "claude", 429, [], null, "rate_limit_exceeded" );
		$response = GeneratorModule::stream_generate( $this->job( $this->provider( [], null, $failure ) ), $this->run_object() );

		$this->assertSame( [ 'run.open', 'error' ], $this->events() );
		$error = $this->frames()[1]['data'];
		$this->assertSame( 'rate_limit_exceeded', $error['code'] );
		$this->assertSame( 429, $error['http_status'] );
		$this->assertSame( 429, $response->get_status() );
		$this->assertSame( [], $this->inserted );
		$this->assertSame( 1, $this->finished );
	}

	public function test_an_unexpected_exception_hides_its_text(): void {
		GeneratorModule::stream_generate( $this->job( $this->provider( [], null, new \RuntimeException( 'secret detail' ) ) ), $this->run_object() );

		$error = $this->frames()[1]['data'];
		$this->assertSame( 'unexpected_error', $error['code'] );
		$this->assertSame( 500, $error['http_status'] );
		$this->assertStringNotContainsString( 'secret detail', $this->out );
	}

	public function test_a_failed_post_insert_is_reported_as_an_error_event(): void {
		Functions\when( 'wp_insert_post' )->justReturn( new \WP_Error( 'db', 'Could not save the post.' ) );
		GeneratorModule::stream_generate( $this->job( $this->provider( [ 'Text' ] ) ), $this->run_object() );

		$this->assertSame( [ 'run.open', 'text.delta', 'error' ], $this->events() );
		$this->assertSame( 'post_insert_failed', $this->frames()[2]['data']['code'] );
	}

	public function test_no_stream_when_headers_are_already_out(): void {
		$this->headers_sent = true;
		$response           = GeneratorModule::stream_generate( $this->job( $this->provider( [ 'Text' ] ) ), $this->run_object() );

		$this->assertNull( $response, 'The caller answers in JSON.' );
		$this->assertSame( '', $this->out );
		$this->assertSame( [], $this->inserted );
	}

	public function test_the_stop_flag_is_read_at_most_every_half_second(): void {
		$run = $this->run_object();
		$this->assertFalse( $run->should_stop() );
		$this->now += 0.2;
		$this->assertFalse( $run->should_stop() );
		$this->assertSame( 1, $this->polls );

		$this->flag = true;
		$this->now += 0.4;
		$this->assertTrue( $run->should_stop() );
		$this->assertSame( 2, $this->polls );

		$this->flag = false;
		$this->now += 5;
		$this->assertTrue( $run->should_stop(), 'Once seen, a Stop stays.' );
		$this->assertSame( 2, $this->polls );
	}
}
