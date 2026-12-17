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
use Plume\Rest\SseEmitter;
use PHPUnit\Framework\TestCase;

/**
 * A finished run that wrote no text makes no post and ends in an error, not in `done`.
 *
 * Every empty case here fails before the change, where the run saved a blank draft and
 * reported success. The cases named "still" are regression guards that pass before and after.
 *
 * @see GeneratorModule::stream_generate()
 */
class GeneratorEmptyAnswerTest extends TestCase {

	private const RUN = '0b7e3c1a-1111-4222-8333-944455556666';

	private string $out = '';
	/** @var array<int, array<string, mixed>> */
	private array $inserted = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( '_n' )->alias( static fn( $single, $plural, $number ) => 1 === $number ? $single : $plural );
		Functions\when( 'wp_json_encode' )->alias( static fn( $data, $flags = 0 ) => json_encode( $data, $flags ) );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'get_current_user_id' )->justReturn( 9 );
		Functions\when( 'has_blocks' )->justReturn( false );
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => $value );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'is_wp_error' )->alias( static fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'get_edit_post_link' )->justReturn( 'https://example.test/edit' );
		Functions\when( 'wp_insert_post' )->alias(
			function ( array $data ) {
				$this->inserted[] = $data;
				return 77;
			}
		);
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
			finish: static function (): void {},
			clock: static fn(): float => 100.0,
			clear_buffers: static function (): void {},
			headers_sent: static fn(): bool => false,
		);
		return new GeneratorStreamRun( $emitter, self::RUN, static fn(): float => 100.0, static fn( string $id ): bool => false );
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

	/**
	 * A provider whose stream() returns the given response without streaming any text.
	 *
	 * @param CompletionResponse|\Throwable $outcome What stream() returns or throws.
	 */
	private function provider( CompletionResponse|\Throwable $outcome ): ProviderInterface {
		$provider = $this->createMock( ProviderInterface::class );
		$provider->method( 'supports_streaming' )->willReturn( true );
		$provider->method( 'stream' )->willReturnCallback(
			static function ( CompletionRequest $req, callable $on_event, ?StreamControl $control = null ) use ( $outcome ) {
				if ( $outcome instanceof \Throwable ) {
					throw $outcome;
				}
				return $outcome;
			}
		);
		return $provider;
	}

	/** @return array{title: string, wanted: string, provider: ProviderInterface, request: CompletionRequest} */
	private function job( ProviderInterface $provider ): array {
		return [
			'title'    => 'Ten tips for better sleep',
			'wanted'   => '',
			'provider' => $provider,
			'request'  => new CompletionRequest( messages: [ [ 'role' => 'user', 'content' => 'x' ] ] ),
		];
	}

	private function response( string $text, int $credits = 0, bool $partial = false ): CompletionResponse {
		return new CompletionResponse( $text, 'claude-test', 10, 20, [], null, 0, 0, $credits, $partial );
	}

	/** @return array<string, array{0: string}> */
	public static function empty_texts(): array {
		return [
			'empty string'    => [ '' ],
			'whitespace only' => [ " \n\t " ],
		];
	}

	/**
	 * @dataProvider empty_texts
	 */
	public function test_an_empty_complete_run_ends_in_an_error_and_makes_no_post( string $text ): void {
		$response = GeneratorModule::stream_generate( $this->job( $this->provider( $this->response( $text ) ) ), $this->run_object() );

		$events = array_column( $this->frames(), 'event' );
		$this->assertSame( [ 'run.open', 'error' ], $events );
		$this->assertNotContains( 'done', $events );
		$error = $this->frames()[1]['data'];
		$this->assertSame( 'empty_answer', $error['code'] );
		$this->assertSame( 502, $error['http_status'] );
		$this->assertSame( 'The AI model returned no text, so no post was created. Please try again.', $error['message'] );
		$this->assertSame( 502, $response->get_status() );
		$this->assertSame( 'empty_answer', $response->get_data()['code'] );
		$this->assertSame( [], $this->inserted, 'No post may be inserted.' );
	}

	public function test_credits_that_were_used_are_named_in_the_message(): void {
		GeneratorModule::stream_generate( $this->job( $this->provider( $this->response( '', 10 ) ) ), $this->run_object() );

		$message = $this->frames()[1]['data']['message'];
		$this->assertSame( 'The AI model returned no text, so no post was created. 10 credits were used for this attempt. Please try again.', $message );
		$this->assertSame( [], $this->inserted );
	}

	public function test_a_single_credit_uses_the_singular_sentence(): void {
		GeneratorModule::stream_generate( $this->job( $this->provider( $this->response( '', 1 ) ) ), $this->run_object() );

		$this->assertStringContainsString( 'credit was used', $this->frames()[1]['data']['message'] );
	}

	public function test_no_credits_means_no_sentence_about_cost(): void {
		GeneratorModule::stream_generate( $this->job( $this->provider( $this->response( '', 0 ) ) ), $this->run_object() );

		$this->assertStringNotContainsString( 'credit', $this->frames()[1]['data']['message'] );
	}

	public function test_the_worker_empty_answer_error_keeps_its_code_and_status(): void {
		$failure = new ProviderException( 'The AI model returned no text, so nothing was charged. Please try again.', 'claude', 0, [], null, 'empty_answer' );
		$response = GeneratorModule::stream_generate( $this->job( $this->provider( $failure ) ), $this->run_object() );

		$error = $this->frames()[1]['data'];
		$this->assertSame( 'empty_answer', $error['code'] );
		$this->assertSame( 502, $error['http_status'] );
		$this->assertStringContainsString( 'nothing was charged', $error['message'] );
		$this->assertSame( 502, $response->get_status() );
		$this->assertSame( [], $this->inserted );
	}

	public function test_a_stop_before_any_text_still_makes_no_post_and_still_succeeds(): void {
		$response = GeneratorModule::stream_generate( $this->job( $this->provider( $this->response( '', 0, true ) ) ), $this->run_object() );

		$done = $this->frames()[1]['data'];
		$this->assertSame( 'done', $this->frames()[1]['event'] );
		$this->assertSame( 'stopped', $done['run_status'] );
		$this->assertNull( $done['post_id'] );
		$this->assertSame( 201, $response->get_status() );
		$this->assertSame( [], $this->inserted );
	}

	public function test_a_run_with_text_still_saves_its_post(): void {
		$response = GeneratorModule::stream_generate( $this->job( $this->provider( $this->response( 'Go to bed early.', 10 ) ) ), $this->run_object() );

		$this->assertSame( 201, $response->get_status() );
		$this->assertCount( 1, $this->inserted );
	}
}
