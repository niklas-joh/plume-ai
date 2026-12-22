<?php
/**
 * Real integration tests for returning a thinking model's reasoning with the tool results.
 *
 * Claude Sonnet 5.5 thinks by default and expects its thinking blocks back, unchanged and in
 * order, when a tool call is answered. These tests run a real two call tool loop on that model
 * and send the first reply back through the plugin's own code (`append_tool_exchange()`), then
 * prove what the documentation leaves open: that the replay is accepted, that it is still
 * accepted when the tool list changes between the calls (what `strip_single_use_tools()` does),
 * and what the API does when the blocks are left out.
 *
 * This proves the API contract on the own key shape (the API's own content blocks). The managed
 * Worker's `assistant_content` is covered by the Worker's tests, and its first live end to end
 * proof comes with the move of chat to this model.
 *
 * A skipped run (no CLAUDE_API_KEY) proves nothing.
 *
 * Cost: about five cents per run (a handful of short requests).
 *
 * @package Plume\Tests\RealIntegration\Chat
 */

declare( strict_types=1 );

namespace Plume\Tests\RealIntegration\Chat;

use Plume\Modules\Chat\ChatRestController;
use Plume\Providers\CompletionResponse;
use Plume\Tests\RealIntegration\RealIntegrationTestCase;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolRegistry;

/**
 * @since NEXT_VERSION
 */
class RealThinkingReplayTest extends RealIntegrationTestCase {

	private const MODEL = 'claude-sonnet-5-5';

	/**
	 * Skip the whole class without a key.
	 *
	 * @since NEXT_VERSION
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		self::skip_without_api_key();
	}

	/**
	 * The thinking settings to run each case with.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function settings(): array {
		$settings = [
			// What the Worker sends for chat on this model.
			'between_tools, medium effort' => [
				[
					'thinking'      => [ 'type' => 'between_tools' ],
					'output_config' => [ 'effort' => 'medium' ],
				],
			],
			// The model's own default: adaptive thinking, text omitted.
			'adaptive default'             => [ [] ],
		];

		// The core set runs only what the Worker really sends.
		return 'core' === self::live_set() ? array_slice( $settings, 0, 1, true ) : $settings;
	}

	/**
	 * A tool the model can call.
	 *
	 * @since NEXT_VERSION
	 * @param string $name Tool name.
	 * @return array<string, mixed>
	 */
	private function tool( string $name ): array {
		return [
			'name'         => $name,
			'description'  => 'Returns a short fact about the site named in the question.',
			'input_schema' => [
				'type'                 => 'object',
				'properties'           => [ 'topic' => [ 'type' => 'string' ] ],
				'required'             => [ 'topic' ],
				'additionalProperties' => false,
			],
		];
	}

	/**
	 * One request to the Messages API.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $body Request body.
	 * @return array{status: int, body: string, json: array<string, mixed>}
	 */
	private function messages( array $body ): array {
		$response = wp_remote_post(
			'https://api.anthropic.com/v1/messages',
			[
				'timeout' => 120,
				'headers' => [
					'x-api-key'         => getenv( 'CLAUDE_API_KEY' ),
					'anthropic-version' => '2023-06-01',
					'content-type'      => 'application/json',
				],
				'body'    => wp_json_encode( $body ),
			]
		);
		$this->assertNotWPError( $response );
		$text = (string) wp_remote_retrieve_body( $response );
		return [
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'body'   => $text,
			'json'   => (array) json_decode( $text, true ),
		];
	}

	/**
	 * The first call of the loop, which must end in a tool call.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $settings Thinking settings.
	 * @return array{messages: array<int, array<string, mixed>>, reply: array<string, mixed>, tool_id: string}
	 */
	private function first_call( array $settings ): array {
		$messages = [
			[
				'role'    => 'user',
				'content' => 'In one short sentence say what you are about to check, then call the site_fact tool with topic "name". Do not answer before the tool has run.',
			],
		];
		$reply    = $this->messages(
			array_merge(
				[
					'model'      => self::MODEL,
					'max_tokens' => 2048,
					'messages'   => $messages,
					'tools'      => [ $this->tool( 'site_fact' ) ],
				],
				$settings
			)
		);
		$this->assertSame( 200, $reply['status'], $reply['body'] );

		$tool_id = '';
		foreach ( (array) ( $reply['json']['content'] ?? [] ) as $block ) {
			if ( 'tool_use' === ( $block['type'] ?? '' ) ) {
				$tool_id = (string) $block['id'];
			}
		}
		if ( '' === $tool_id ) {
			$this->markTestSkipped( 'The model answered without calling the tool, so there is nothing to replay.' );
		}
		return [
			'messages' => $messages,
			'reply'    => $reply['json'],
			'tool_id'  => $tool_id,
		];
	}

	/**
	 * The history for the second call, built by the plugin's own code from the first reply.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, array<string, mixed>> $messages Messages sent on the first call.
	 * @param array<string, mixed>             $reply    The first reply, as the API sent it.
	 * @param string                           $tool_id  The tool call to answer.
	 * @return array<int, array<string, mixed>>
	 */
	private function replayed( array $messages, array $reply, string $tool_id ): array {
		$response   = new CompletionResponse(
			content: '',
			model: self::MODEL,
			prompt_tokens: 1,
			completion_tokens: 1,
			raw: $reply,
			tool_call: [
				'id'        => $tool_id,
				'name'      => 'site_fact',
				'arguments' => [ 'topic' => 'name' ],
			],
		);
		$registry   = new ToolRegistry();
		$controller = new ChatRestController( $registry, new ToolExecutor( $registry ) );
		$method     = new \ReflectionMethod( ChatRestController::class, 'append_tool_exchange' );
		$method->setAccessible( true );
		return $method->invoke( $controller, $messages, 'claude', $response, [ $tool_id => [ 'fact' => 'The site is called Plume.' ] ] );
	}

	/**
	 * The number of thinking blocks (of either kind) in a reply.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $reply A Messages API reply.
	 * @return int
	 */
	private function thinking_blocks( array $reply ): int {
		$count = 0;
		foreach ( (array) ( $reply['content'] ?? [] ) as $block ) {
			if ( in_array( $block['type'] ?? '', [ 'thinking', 'redacted_thinking' ], true ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * The plugin's replay of the first reply is accepted, and the model answers.
	 *
	 * @dataProvider settings
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $settings Thinking settings.
	 */
	public function test_the_replayed_turn_is_accepted( array $settings ): void {
		$first    = $this->first_call( $settings );
		$messages = $this->replayed( $first['messages'], $first['reply'], $first['tool_id'] );

		$second = $this->messages(
			array_merge(
				[
					'model'      => self::MODEL,
					'max_tokens' => 2048,
					'messages'   => $messages,
					'tools'      => [ $this->tool( 'site_fact' ) ],
				],
				$settings
			)
		);

		$this->assertSame( 200, $second['status'], $second['body'] );
		// The blocks the plugin sends are the ones the model produced, in the same order.
		$sent = array_values(
			array_filter(
				$messages[ count( $messages ) - 2 ]['content'],
				static fn( $b ) => in_array( $b['type'] ?? '', [ 'thinking', 'redacted_thinking' ], true )
			)
		);
		$made = array_values(
			array_filter(
				$first['reply']['content'],
				static fn( $b ) => in_array( $b['type'] ?? '', [ 'thinking', 'redacted_thinking' ], true )
			)
		);
		$this->assertSame( $made, $sent );
	}

	/**
	 * The replay is still accepted when the tool list changes between the two calls.
	 *
	 * `strip_single_use_tools()` and `restrict_tools_to()` change the list the loop sends, so
	 * this has to hold before chat can move to a model that expects its thinking blocks back.
	 *
	 * @dataProvider settings
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $settings Thinking settings.
	 */
	public function test_the_replay_is_accepted_when_the_tool_list_changes( array $settings ): void {
		$first    = $this->first_call( $settings );
		$messages = $this->replayed( $first['messages'], $first['reply'], $first['tool_id'] );

		$second = $this->messages(
			array_merge(
				[
					'model'      => self::MODEL,
					'max_tokens' => 2048,
					'messages'   => $messages,
					'tools'      => [ $this->tool( 'other_tool' ) ],
				],
				$settings
			)
		);

		$this->assertSame( 200, $second['status'], $second['body'] );
	}

	/**
	 * What the API does when the thinking blocks are left out. The documentation does not say,
	 * so this records it in the test output rather than assuming; either answer passes.
	 *
	 * @dataProvider settings
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $settings Thinking settings.
	 */
	public function test_record_what_happens_when_the_thinking_blocks_are_left_out( array $settings ): void {
		self::skip_unless_measuring();

		$first = $this->first_call( $settings );
		if ( 0 === $this->thinking_blocks( $first['reply'] ) ) {
			$this->markTestSkipped( 'The model sent no thinking block on this run, so there is nothing to leave out.' );
		}
		$stripped            = $first['reply'];
		$stripped['content'] = array_values(
			array_filter(
				$first['reply']['content'],
				static fn( $b ) => ! in_array( $b['type'] ?? '', [ 'thinking', 'redacted_thinking' ], true )
			)
		);
		$messages = $this->replayed( $first['messages'], $stripped, $first['tool_id'] );

		$second = $this->messages(
			array_merge(
				[
					'model'      => self::MODEL,
					'max_tokens' => 2048,
					'messages'   => $messages,
					'tools'      => [ $this->tool( 'site_fact' ) ],
				],
				$settings
			)
		);

		$this->assertContains( $second['status'], [ 200, 400 ], $second['body'] );
		fwrite( STDERR, sprintf( "\n[thinking replay] blocks left out -> HTTP %d %s\n", $second['status'], 200 === $second['status'] ? '' : substr( $second['body'], 0, 300 ) ) );
	}
}
