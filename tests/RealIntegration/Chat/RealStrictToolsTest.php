<?php
/**
 * Real integration tests for strict tool definitions.
 *
 * Sends the tool definitions Plume sends to Anthropic, in their strict form, to the real
 * API, and proves what no documentation page states: that `strict: true` and
 * `eager_input_streaming: true` work together on the same tool, and that the arguments a
 * streamed call delivers fit the schema. Also sends the exact strict output the managed
 * Worker must produce (the shared fixture), so the Worker's TypeScript mirror is proven
 * against the real API without a workflow change.
 *
 * A skipped run (no CLAUDE_API_KEY) proves nothing.
 *
 * Cost: a few cents per run (three tiny requests per model and one streamed plan call).
 *
 * @package Plume\Tests\RealIntegration\Chat
 */

declare( strict_types=1 );

namespace Plume\Tests\RealIntegration\Chat;

use Plume\Tests\RealIntegration\RealIntegrationTestCase;
use Plume\Tools\ToolRegistry;
use Plume\Tools\ToolWireFormat;

/**
 * @since NEXT_VERSION
 */
class RealStrictToolsTest extends RealIntegrationTestCase {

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
	 * Models the managed and own key routes serve for chat.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, array{0: string}>
	 */
	public static function models(): array {
		// One cheap model is enough to catch a schema the API refuses. The rest run before a release.
		if ( 'core' === self::live_set() ) {
			return [ 'haiku 5.5' => [ 'claude-haiku-5-5' ] ];
		}

		return [
			'haiku 4.5'  => [ 'claude-haiku-4-5-20251001' ],
			'sonnet 4.6' => [ 'claude-sonnet-4-6' ],
			'opus 4.6'   => [ 'claude-opus-4-6' ],
			'haiku 5.5'  => [ 'claude-haiku-5-5' ],
		];
	}

	/**
	 * Plume's own tool list, in the form sent to Claude, with every tool available.
	 *
	 * @since NEXT_VERSION
	 * @return array<int, array<string, mixed>>
	 */
	private function plume_tools(): array {
		update_option( 'plume_enable_write_tools', true );
		wp_set_current_user( self::$editor_user_id );
		$tools = ToolWireFormat::claude( ( new ToolRegistry() )->get_available() );

		$this->assertGreaterThanOrEqual( 8, count( $tools ), 'The whole tool list chat offers.' );
		foreach ( $tools as $tool ) {
			// plan_page is sent plain: strict, its schema is too complex for the API to compile.
			$this->assertSame( 'plan_page' !== $tool['name'], $tool['strict'] ?? false, $tool['name'] . ' is strict, or is plan_page.' );
		}
		return $tools;
	}

	/**
	 * One request to the Messages API.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $body Request body.
	 * @return array{status: int, body: string}
	 */
	private function messages( array $body ): array {
		$response = wp_remote_post(
			'https://api.anthropic.com/v1/messages',
			[
				'timeout' => 90,
				'headers' => [
					'x-api-key'         => getenv( 'CLAUDE_API_KEY' ),
					'anthropic-version' => '2023-06-01',
					'content-type'      => 'application/json',
				],
				'body'    => wp_json_encode( $body ),
			]
		);
		$this->assertNotWPError( $response );
		return [
			'status' => (int) wp_remote_retrieve_response_code( $response ),
			'body'   => (string) wp_remote_retrieve_body( $response ),
		];
	}

	/**
	 * The API accepts Plume's whole tool list, as chat sends it, on every model Plume serves.
	 *
	 * @dataProvider models
	 * @since NEXT_VERSION
	 * @param string $model Model id.
	 */
	public function test_the_api_accepts_the_whole_plume_tool_list( string $model ): void {
		$reply = $this->messages(
			[
				'model'      => $model,
				'max_tokens' => 20,
				'messages'   => [ [ 'role' => 'user', 'content' => 'Say hi.' ] ],
				'tools'      => $this->plume_tools(),
			]
		);

		$this->assertSame( 200, $reply['status'], $reply['body'] );
	}

	/**
	 * The strict output the managed Worker must produce is accepted too.
	 *
	 * The Worker's TypeScript is tested against the same fixture, so this proves it.
	 *
	 * @dataProvider models
	 * @since NEXT_VERSION
	 * @param string $model Model id.
	 */
	public function test_the_strict_form_the_worker_produces_is_accepted( string $model ): void {
		$fixture = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/strict-tools.json' ), true );
		$case    = $fixture['cases'][0];
		$expect  = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/strict-tools.json' ) )->cases[0]->expected[0];

		$reply = $this->messages(
			[
				'model'      => $model,
				'max_tokens' => 20,
				'messages'   => [ [ 'role' => 'user', 'content' => 'Say hi.' ] ],
				'tools'      => [
					[
						'name'                  => $case['tools'][0]['name'],
						'description'           => 'Stage a post.',
						'input_schema'          => $expect,
						'strict'                => true,
						'eager_input_streaming' => true,
					],
				],
			]
		);

		$this->assertSame( 200, $reply['status'], $reply['body'] );
	}

	/**
	 * A streamed call with strict and eager_input_streaming on the same tool delivers valid arguments.
	 *
	 * This is the combination no Anthropic page documents. The fragments are joined and
	 * checked against the schema, and meta_fields must arrive as a list of pairs.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_a_streamed_plan_call_with_strict_and_eager_streaming_fits_its_schema(): void {
		$tools = array_values(
			array_filter( $this->plume_tools(), static fn( array $t ): bool => 'plan_post' === $t['name'] )
		);
		$this->assertCount( 1, $tools );
		$tools[0]['eager_input_streaming'] = true;

		$reply = $this->messages(
			[
				'model'       => self::CHEAP_MODEL,
				'max_tokens'  => 800,
				'stream'      => true,
				'tool_choice' => [ 'type' => 'tool', 'name' => 'plan_post' ],
				'messages'    => [
					[
						'role'    => 'user',
						'content' => 'Propose a very short post about tea as a draft. Set the post meta "_mood" to "calm" and "sku" to "T-1".',
					],
				],
				'tools'       => $tools,
			]
		);
		$this->assertSame( 200, $reply['status'], $reply['body'] );

		// A model may make more than one call in a turn, each in its own content block.
		$calls       = [];
		$stop_reason = null;
		foreach ( explode( "\n", $reply['body'] ) as $line ) {
			if ( ! str_starts_with( $line, 'data: ' ) ) {
				continue;
			}
			$event = json_decode( substr( $line, 6 ), true );
			if ( 'content_block_delta' === ( $event['type'] ?? '' ) && 'input_json_delta' === ( $event['delta']['type'] ?? '' ) ) {
				$calls[ $event['index'] ] = ( $calls[ $event['index'] ] ?? '' ) . $event['delta']['partial_json'];
			}
			if ( 'message_delta' === ( $event['type'] ?? '' ) ) {
				$stop_reason = $event['delta']['stop_reason'] ?? null;
			}
		}
		$this->assertNotEmpty( $calls, 'The model called plan_post: ' . $reply['body'] );
		$this->assertSame( 'tool_use', $stop_reason, 'Stream ended cleanly (not truncated by max_tokens): ' . $reply['body'] );

		$schema = $tools[0]['input_schema'];
		foreach ( $calls as $json ) {
			$args = json_decode( $json, true );
			$this->assertIsArray( $args, 'The joined fragments are valid JSON: ' . $json );

			foreach ( $schema['required'] as $required ) {
				$this->assertArrayHasKey( $required, $args, "{$required} is present." );
			}
			foreach ( array_keys( $args ) as $key ) {
				$this->assertArrayHasKey( $key, (array) $schema['properties'], "{$key} is a declared property." );
			}
			$this->assertIsString( $args['title'] );
			$this->assertIsString( $args['content'] );
			if ( isset( $args['status'] ) ) {
				$this->assertContains( $args['status'], [ 'draft', 'publish', 'pending' ] );
			}
			$this->assertIsArray( $args['meta_fields'] ?? [], 'meta_fields is a list of pairs.' );
			foreach ( $args['meta_fields'] ?? [] as $pair ) {
				$keys = array_keys( $pair );
				sort( $keys );
				$this->assertSame( [ 'key', 'value' ], $keys );
				$this->assertIsString( $pair['key'] );
				$this->assertIsString( $pair['value'] );
			}
		}
	}
}
