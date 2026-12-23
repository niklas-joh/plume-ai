<?php
/**
 * Tests for turning Plume's history, tools and results into AI Client shapes.
 *
 * @package Plume\Tests\Unit\Providers\WordPressAi
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Providers\WordPressAi;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Providers\ProviderException;
use Plume\Providers\WordPressAi\Conversation;
use Plume\Tests\Helpers\SdkDoubles;

class ConversationTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		SdkDoubles::install();
		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( static fn( $value ) => json_encode( $value ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function shapes( array $messages ): array {
		return array_map( static fn( $message ) => $message->toArray(), Conversation::to_messages( $messages ) );
	}

	private static function call( ?string $id, string $name, $args = null ): array {
		$call = null !== $id ? [ 'id' => $id, 'name' => $name ] : [ 'name' => $name ];
		if ( null !== $args ) {
			$call['args'] = $args;
		}
		return [ 'channel' => 'content', 'type' => 'functionCall', 'functionCall' => $call ];
	}

	private static function model( array ...$parts ): array {
		return [ 'role' => 'model', 'parts' => $parts ];
	}

	/** @dataProvider provide_history_lengths */
	public function test_old_messages_are_dropped_in_steps( int $stored, int $first_kept ): void {
		$this->assertSame( range( $first_kept, $stored ), Conversation::recent( range( 1, $stored ) ) );
	}

	public static function provide_history_lengths(): array {
		return [
			'at the limit'      => [ 20, 1 ],
			'one over'          => [ 21, 7 ],
			'same start at six' => [ 26, 7 ],
			'the next step'     => [ 27, 13 ],
		];
	}

	public function test_history_keeps_its_order_and_roles_and_drops_blank_text(): void {
		$shapes = $this->shapes(
			[
				[ 'role' => 'user', 'content' => 'Hello' ],
				[ 'role' => 'assistant', 'content' => "  \n" ],
				[ 'role' => 'assistant', 'content' => 'Hi' ],
				[ 'role' => 'user', 'content' => 'Again' ],
			]
		);

		$this->assertSame( [ 'user', 'model', 'user' ], array_column( $shapes, 'role' ) );
		$this->assertSame( [ [ 'channel' => 'content', 'type' => 'text', 'text' => 'Hi' ] ], $shapes[1]['parts'] );
	}

	/**
	 * When the history limit cuts a tool-call/result sequence, the
	 * history starts with a user message that holds only tool results (a functionResponse
	 * without its matching functionCall). The AI Client would reject it, so it is dropped.
	 *
	 * Both the orphaned tool-result and the following assistant message (which the
	 * leading-assistant check removes) are discarded; the first real user turn starts the
	 * conversation.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_orphaned_leading_tool_result_is_dropped(): void {
		$tool_result = [
			'role'  => 'user',
			'wp_ai' => [
				'role'  => 'user',
				'parts' => [
					[
						'channel'          => 'content',
						'type'             => 'functionResponse',
						'functionResponse' => [ 'id' => 'a', 'name' => 'get_post_content', 'response' => [ 'title' => 'Post' ] ],
					],
				],
			],
		];

		$shapes = $this->shapes(
			[
				$tool_result,  // sliced in without its matching functionCall
				[ 'role' => 'assistant', 'content' => 'Here is a summary.' ],  // reply to the dropped call
				[ 'role' => 'user', 'content' => 'What else?' ],
				[ 'role' => 'assistant', 'content' => 'More info.' ],
			]
		);

		// The orphaned tool result is dropped by the new check; the assistant reply that
		// followed it is then also at the leading position and dropped by the existing check.
		// The conversation resumes cleanly from the next user turn.
		$this->assertSame( [ 'user', 'model' ], array_column( $shapes, 'role' ) );
		$this->assertSame( 'What else?', $shapes[0]['parts'][0]['text'] );
	}

	public function test_replies_before_the_first_question_are_dropped(): void {
		$shapes = $this->shapes(
			[
				[ 'role' => 'assistant', 'content' => 'Welcome' ],
				[ 'role' => 'assistant', 'content' => 'Again' ],
				[ 'role' => 'user', 'content' => 'One' ],
				[ 'role' => 'user', 'content' => 'Two' ],
				[ 'role' => 'assistant', 'content' => 'Three' ],
			]
		);

		$this->assertSame( [ 'user', 'user', 'model' ], array_column( $shapes, 'role' ) );
	}

	public function test_a_wp_ai_shape_passes_through_and_empty_arguments_become_an_object(): void {
		$thought = [ 'channel' => 'thought', 'type' => 'text', 'text' => '', 'thoughtSignature' => 'sig==' ];
		$shape   = self::model( $thought, self::call( 'a', 'list_posts' ), self::call( 'b', 'get_post', [] ), self::call( 'c', 'get_post', [ 'id' => 1 ] ) );

		$parts = $this->shapes( [ [ 'role' => 'user', 'content' => 'Go' ], [ 'role' => 'assistant', 'wp_ai' => $shape ] ] )[1]['parts'];

		$this->assertSame( $thought, $parts[0] );
		$this->assertEquals( new \stdClass(), $parts[1]['functionCall']['args'] );
		$this->assertInstanceOf( \stdClass::class, $parts[1]['functionCall']['args'] );
		$this->assertInstanceOf( \stdClass::class, $parts[2]['functionCall']['args'] );
		$this->assertSame( [ 'id' => 1 ], $parts[3]['functionCall']['args'] );
	}

	/** @dataProvider unsupported_items */
	public function test_any_other_item_is_refused( $item ): void {
		try {
			Conversation::to_messages( [ $item ] );
			$this->fail( 'Expected a ProviderException' );
		} catch ( ProviderException $e ) {
			$this->assertSame( 'ai_client_unsupported', $e->get_error_code() );
			$this->assertSame( 422, $e->get_http_status() );
		}
	}

	public static function unsupported_items(): array {
		return [
			'image content' => [ [ 'role' => 'user', 'content' => [ [ 'type' => 'image' ] ] ] ],
			'tool role'     => [ [ 'role' => 'tool', 'content' => 'x' ] ],
			'no content'    => [ [ 'role' => 'user' ] ],
			'not an array'  => [ 'hello' ],
		];
	}

	public function test_tools_become_declarations_with_an_object_schema(): void {
		$declarations = Conversation::to_declarations(
			[
				[ 'name' => 'site_info', 'description' => 'Info.', 'parameters' => [ 'properties' => [] ] ],
				[ 'name' => 'get_post', 'parameters' => [ 'properties' => [ 'id' => [ 'type' => 'integer' ] ], 'required' => [ 'id' ] ] ],
			]
		);

		$this->assertSame( 'site_info', $declarations[0]->name );
		$this->assertSame( 'Info.', $declarations[0]->description );
		$this->assertSame( '{"type":"object","properties":{},"required":[]}', json_encode( $declarations[0]->parameters ) );
		$this->assertSame( '', $declarations[1]->description );
		$this->assertSame( [ 'id' ], $declarations[1]->parameters['required'] );
	}

	public function test_two_calls_in_one_message_are_answered_in_one_message(): void {
		$messages = Conversation::tool_results(
			[ self::model( self::call( 'a', 'one' ), self::call( 'b', 'two' ) ) ],
			// Out of order: results are matched by id.
			[ 'b' => [ 'n' => 2 ], 'a' => [ 'n' => 1 ] ]
		);

		$this->assertCount( 1, $messages );
		$this->assertSame( 'user', $messages[0]['role'] );
		$this->assertSame( '[{"channel":"content","type":"functionResponse","functionResponse":{"id":"a","name":"one","response":{"n":1}}},{"channel":"content","type":"functionResponse","functionResponse":{"id":"b","name":"two","response":{"n":2}}}]', json_encode( $messages[0]['parts'] ) );
	}

	public function test_each_model_message_with_calls_gets_its_own_answer(): void {
		$messages = Conversation::tool_results(
			[
				self::model( self::call( 'a', 'one' ) ),
				self::model( [ 'channel' => 'content', 'type' => 'text', 'text' => 'Looking.' ] ),
				self::model( self::call( 'b', 'two' ) ),
			],
			[ 'a' => [ 'n' => 1 ], 'b' => [ 'n' => 2 ] ]
		);

		$this->assertCount( 2, $messages );
		$this->assertCount( 1, $messages[0]['parts'] );
		$this->assertSame( 'b', $messages[1]['parts'][0]['functionResponse']['id'] );
	}

	public function test_missing_ids_are_matched_by_position_and_stay_missing(): void {
		$messages = Conversation::tool_results(
			[ self::model( self::call( null, 'one' ), self::call( 'x', 'two' ) ), self::model( self::call( null, 'one' ) ) ],
			[ 'wp_ai_call_2' => [ 'n' => 3 ], 'x' => [ 'n' => 2 ], 'wp_ai_call_0' => [ 'n' => 1 ] ]
		);

		$first = $messages[0]['parts'][0]['functionResponse'];
		$this->assertArrayNotHasKey( 'id', $first );
		$this->assertSame( '{"n":1}', json_encode( $first['response'] ) );
		$this->assertSame( '{"n":3}', json_encode( $messages[1]['parts'][0]['functionResponse']['response'] ) );
	}

	public function test_every_call_is_answered_with_an_object_or_array(): void {
		$messages = Conversation::tool_results(
			[ self::model( self::call( 'a', 'one' ), self::call( 'b', 'two' ), self::call( 'c', 'three' ), self::call( 'd', 'four' ) ) ],
			[ 'b' => [], 'c' => [ [ 'id' => 1 ] ], 'd' => [ 'meta' => new \stdClass(), 'bad' => NAN ] ]
		);

		$responses = array_map( static fn( $part ) => json_encode( $part['functionResponse']['response'] ), $messages[0]['parts'] );

		$this->assertSame( '{"error":"No result."}', $responses[0] );
		$this->assertSame( '{}', $responses[1] );
		$this->assertSame( '[{"id":1}]', $responses[2] );
		$this->assertSame( '{"error":"The result could not be read."}', $responses[3] );
	}
}
