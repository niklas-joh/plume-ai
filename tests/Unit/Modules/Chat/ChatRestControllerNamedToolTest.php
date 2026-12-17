<?php

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Chat;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Plume\DB\ConversationStore;
use Plume\Modules\Chat\ChatRestController;
use Plume\Modules\Chat\TurnObserver;
use Plume\Providers\CompletionResponse;
use Plume\Providers\CompletionRequest;
use Plume\Providers\ProviderFactory;
use Plume\Providers\ProviderInterface;
use Plume\Telemetry\Telemetry;
use Plume\Tests\Helpers\RecordingTurnObserver;
use Plume\Tests\Helpers\WpdbStubFactory;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolRegistry;
use Plume\Voice\VoiceInjector;
use PHPUnit\Framework\TestCase;

/**
 * run_turn() names submit_post_content in an instruction instead of forcing it, on a Claude shaped history.
 *
 * Kept apart from the terminal guard test so both can be read on their own. Every case pins the number
 * of provider calls, because the instruction replaces forcing on the same iteration and adds no call.
 */
class ChatRestControllerNamedToolTest extends TestCase {

	private ToolRegistry $tool_registry;
	private ToolExecutor $tool_executor;
	private RecordingTurnObserver $observer;
	private int $provider_calls = 0;

	/** @var CompletionRequest[] */
	private array $requests = [];

	private int $user_id = 1;

	/** @var array<string, mixed> */
	private array $transients = [];

	/** @var array<string, array<string, mixed>> Tool results by tool name. */
	private array $tool_results = [];

	/** @var string[] */
	private array $offered = [ 'plan_post', 'plan_update', 'submit_post_content', 'get_post_content', 'chat_response' ];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->provider_calls = 0;
		$this->requests       = [];
		$this->user_id        = 1;
		$this->transients     = [];
		$this->tool_results   = [];

		Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
		Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_option' )->justReturn( 'claude' );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		// An applied plan builds post actions, which prime the post cache before reading each post.
		Functions\when( '_prime_post_caches' )->justReturn( null );
		Functions\when( 'get_post' )->justReturn( null );
		Functions\when( 'get_transient' )->alias(
			fn( $key ) => str_starts_with( (string) $key, 'plume_credit_limit_' ) ? 100 : ( $this->transients[ (string) $key ] ?? false )
		);
		Functions\when( 'set_transient' )->alias(
			function ( $key, $value ) {
				$this->transients[ (string) $key ] = $value;
				return true;
			}
		);

		$this->tool_registry = $this->createMock( ToolRegistry::class );
		$this->tool_registry->method( 'get_available' )->willReturnCallback(
			fn() => array_map( static fn( string $name ): array => [ 'name' => $name ], $this->offered )
		);
		$this->tool_executor = $this->createMock( ToolExecutor::class );
		$this->tool_executor->method( 'execute' )->willReturnCallback(
			fn( string $name ) => $this->tool_results[ $name ] ?? [ 'content' => 'x' ]
		);
		$this->observer = new RecordingTurnObserver();
		global $wpdb;
		$wpdb = WpdbStubFactory::create(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb = WpdbStubFactory::create(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		Telemetry::reset();
		Monkey\tearDown();
		parent::tearDown();
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	private function fixture( string $name ): string {
		return trim( (string) file_get_contents( dirname( __DIR__, 3 ) . '/fixtures/chat-terminal-guard/' . $name . '.txt' ) );
	}

	private function controller( string $user_message, ProviderInterface $provider ): ChatRestController {
		Functions\when( 'get_current_user_id' )->justReturn( $this->user_id );

		$store = $this->createMock( ConversationStore::class );
		$store->method( 'get_conversation' )->willReturn( [ 'user_id' => $this->user_id ] );
		$store->method( 'get_messages' )->willReturn( [ [ 'role' => 'user', 'content' => $user_message ] ] );
		$store->method( 'add_message' )->willReturn( 1 );

		$factory = $this->createMock( ProviderFactory::class );
		$factory->method( 'resolve_text_slug' )->willReturnArgument( 0 );
		$factory->method( 'make' )->willReturn( $provider );

		$voice = $this->createMock( VoiceInjector::class );
		$voice->method( 'build_system_prompt' )->willReturn( '' );

		return new class( $this->tool_registry, $this->tool_executor, $store, $factory, $voice, $this->observer ) extends ChatRestController {
			public function __construct(
				ToolRegistry $tr,
				ToolExecutor $te,
				private ConversationStore $store_override,
				private ProviderFactory $factory_override,
				private VoiceInjector $voice_override,
				private TurnObserver $observer_override,
			) {
				parent::__construct( $tr, $te );
			}
			protected function make_store(): ConversationStore {
				return $this->store_override;
			}
			protected function make_provider_factory(): ProviderFactory {
				return $this->factory_override;
			}
			protected function current_tier(): string {
				return 'free';
			}
			protected function make_voice_injector(): VoiceInjector {
				return $this->voice_override;
			}
			protected function make_turn_observer( \WP_REST_Request $request ): TurnObserver {
				return $this->observer_override;
			}
		};
	}

	/** @param CompletionResponse[]|\Throwable[] $script Returned (or thrown) in order. */
	private function provider( array $script ): ProviderInterface {
		$provider = $this->createMock( ProviderInterface::class );
		$provider->method( 'is_available' )->willReturn( true );
		$provider->method( 'supports_tools' )->willReturn( true );
		$provider->method( 'complete' )->willReturnCallback(
			function ( CompletionRequest $request ) use ( &$script ) {
				++$this->provider_calls;
				$this->requests[] = $request;
				$next = array_shift( $script );
				if ( $next instanceof \Throwable ) {
					throw $next;
				}
				return $next;
			}
		);
		return $provider;
	}

	private function tool_call( string $name, array $args = [] ): CompletionResponse {
		return new CompletionResponse(
			content:           '',
			model:             'claude-3-5-sonnet',
			prompt_tokens:     1,
			completion_tokens: 1,
			credits_charged:   0,
			raw:               [ 'content' => [] ],
			tool_call:         [ 'id' => 'tc_' . $name, 'name' => $name, 'arguments' => $args ],
		);
	}

	private function text( string $content ): CompletionResponse {
		return new CompletionResponse( $content, 'claude-3-5-sonnet', 10, 5, 0 );
	}

	/** Send one message and return the JSON body the browser would get. */
	private function send( string $user_message, array $script, int $context_post_id = 0, string $provider_slug = 'claude' ): array {
		if ( $context_post_id > 0 ) {
			$post             = new \WP_Post();
			$post->post_title = 'A post';
			Functions\when( 'get_post' )->justReturn( $post );
			Functions\when( 'current_user_can' )->justReturn( true );
			Functions\when( 'esc_attr' )->returnArg();
		}
		$request = new \WP_REST_Request( 'POST' );
		$request->set_url_params( [ 'id' => '10' ] );
		$request->set_body_params(
			[
				'content'         => $user_message,
				'provider'        => $provider_slug,
				'model'           => '',
				'context_post_id' => $context_post_id,
			]
		);
		$response = $this->controller( $user_message, $this->provider( $script ) )->send_message( $request );
		$this->assertSame( 200, $response->get_status() );
		return $response->data;
	}

	/** A plan_update that stages a draft, as the real executor answers it. */
	private function stage_draft_script(): array {
		$this->tool_results['plan_update'] = [ 'status' => 'awaiting_content', 'plan_type' => 'update' ];
		return [ $this->tool_call( 'plan_update', [ 'post_id' => 224, 'analysis' => 'The analysis.' ] ) ];
	}

	/** The text blocks of a request's last message, as the model would read them. */
	private function trailing_text( CompletionRequest $request ): string {
		$last = end( $request->messages );
		$out  = '';
		foreach ( is_array( $last['content'] ?? null ) ? $last['content'] : [] as $block ) {
			if ( 'text' === ( $block['type'] ?? '' ) ) {
				$out .= $block['text'];
			}
		}
		return $out;
	}

	private function submit_script(): array {
		$this->tool_results['submit_post_content'] = [ 'id' => 'abc12345', 'status' => 'pending_approval', 'plan_type' => 'update', 'post_id' => 224 ];
		return array_merge( $this->stage_draft_script(), [ $this->tool_call( 'submit_post_content', [ 'post_id' => 224, 'content' => 'New body.' ] ) ] );
	}

	public function test_the_request_after_awaiting_content_names_the_tool_and_does_not_force_it(): void {
		$body = $this->send( 'Improve the wording of post ID 224.', $this->submit_script() );

		$this->assertCount( 2, $this->requests, 'No extra provider call.' );
		$second = $this->requests[1];

		$this->assertFalse( $second->force_tool_use );
		$this->assertSame( [ 'submit_post_content' ], array_column( $second->tools, 'name' ), 'The tool list is still narrowed.' );

		$last = end( $second->messages );
		$this->assertSame( 'user', $last['role'] );
		$this->assertSame( 'tool_result', $last['content'][0]['type'], 'The tool result stays first.' );
		$text = $this->trailing_text( $second );
		$this->assertStringContainsString( 'submit_post_content', $text );
		$this->assertStringContainsString( 'must call', $text );

		$this->assertSame( 'abc12345', $body['pending_plan']['id'], 'The happy path still stages the plan.' );
	}

	public function test_the_first_request_is_still_forced_and_carries_no_instruction(): void {
		$this->send( 'Improve the wording of post ID 224.', $this->submit_script() );

		$first = $this->requests[0];
		$this->assertTrue( $first->force_tool_use );
		$this->assertSame( '', $this->trailing_text( $first ) );
		$this->assertCount( 1, $first->messages, 'The history holds the user message only.' );
	}

	public function test_the_instruction_is_never_kept_in_the_history_of_a_later_request(): void {
		// plan_update, submit_post_content errors (no plan), then the model calls it again.
		$this->tool_results['submit_post_content'] = [ 'error' => 'No draft is waiting.' ];
		$script = array_merge(
			$this->stage_draft_script(),
			[
				$this->tool_call( 'submit_post_content', [ 'post_id' => 224, 'content' => 'New body.' ] ),
				$this->text( 'Done.' ),
			]
		);

		$this->send( 'Improve the wording of post ID 224.', $script );

		$this->assertCount( 3, $this->requests );
		foreach ( $this->requests[2]->messages as $message ) {
			foreach ( is_array( $message['content'] ) ? $message['content'] : [] as $block ) {
				$this->assertNotSame( 'text', $block['type'] ?? '', 'Request three holds no instruction text.' );
			}
		}
	}

	public function test_the_filter_is_read_once_per_turn_and_off_restores_forcing(): void {
		Filters\expectApplied( 'plume_chat_name_tool_instead_of_forcing' )->once()->andReturn( false );

		$this->send( 'Improve the wording of post ID 224.', $this->submit_script() );

		$second = $this->requests[1];
		$this->assertTrue( $second->force_tool_use, 'The kill switch brings back the forced choice.' );
		$this->assertSame( '', $this->trailing_text( $second ), 'And sends no instruction.' );
		$this->assertCount( 2, $this->requests );
	}

	public function test_a_turn_with_no_staged_draft_never_reads_the_filter(): void {
		Filters\expectApplied( 'plume_chat_name_tool_instead_of_forcing' )->never();

		$this->send( 'What can you do?', [ $this->tool_call( 'chat_response', [ 'message' => 'Plenty.' ] ) ] );

		$this->assertTrue( $this->requests[0]->force_tool_use );
	}

	/** @return array<string, array{0: string}> */
	public static function other_providers(): array {
		return [
			'openai' => [ 'openai' ],
			'gemini' => [ 'gemini' ],
			'grok'   => [ 'grok' ],
		];
	}

	/**
	 * Forcing still works on these, so nothing is replaced and no instruction is added.
	 *
	 * @dataProvider other_providers
	 */
	public function test_other_providers_keep_forcing_and_get_no_instruction( string $slug ): void {
		Filters\expectApplied( 'plume_chat_name_tool_instead_of_forcing' )->never();
		$this->tool_results['plan_update'] = [ 'status' => 'awaiting_content', 'plan_type' => 'update' ];

		$this->send(
			'Improve the wording of post ID 224.',
			[ $this->tool_call( 'plan_update', [ 'post_id' => 224, 'analysis' => 'The analysis.' ] ), $this->text( 'Here is my analysis.' ) ],
			0,
			$slug
		);

		$second = $this->requests[1];
		$this->assertTrue( $second->force_tool_use );
		$this->assertStringNotContainsString( 'must call', (string) json_encode( $second->messages ) );
	}

	public function test_a_miss_is_still_caught_by_the_terminal_guard(): void {
		$this->tool_executor->expects( $this->once() )->method( 'discard_staged_draft' )->with( 1 );

		$body = $this->send( 'Improve the wording of post ID 224.', array_merge( $this->stage_draft_script(), [ $this->text( 'Here is my analysis.' ) ] ) );

		$this->assertNull( $body['pending_plan'] );
		$this->assertCount( 2, $this->requests, 'A miss costs no extra call.' );
	}
}
