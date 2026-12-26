<?php
/**
 * Tests for writing a connected provider's tool round back into the history.
 *
 * @package Plume\Tests\Unit\Modules\Chat
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Chat;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Modules\Chat\ToolExchange;
use Plume\Providers\CompletionResponse;

class ConnectedToolExchangeTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'wp_json_encode' )->alias( static fn( $value ) => json_encode( $value ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_a_connected_round_replays_every_message_then_answers_every_call(): void {
		$thought = [ 'channel' => 'thought', 'type' => 'text', 'text' => 'hm', 'thoughtSignature' => "a/b+c==\n\"é" ];
		$shapes  = [
			[ 'role' => 'model', 'parts' => [ $thought, [ 'channel' => 'content', 'type' => 'functionCall', 'functionCall' => [ 'name' => 'one' ] ] ] ],
			[ 'role' => 'model', 'parts' => [ [ 'channel' => 'content', 'type' => 'functionCall', 'functionCall' => [ 'id' => 'b', 'name' => 'two' ] ] ] ],
		];
		$calls    = [ [ 'id' => 'wp_ai_call_0', 'name' => 'one', 'arguments' => [] ], [ 'id' => 'b', 'name' => 'two', 'arguments' => [] ] ];
		$response = new CompletionResponse( '', 'm', 1, 1, [ 'tool_calls' => $calls, 'wp_ai_messages' => $shapes, 'wp_ai_model' => [ 'google', 'm' ] ], $calls[0] );
		$history  = [ [ 'role' => 'user', 'content' => 'Go' ] ];

		$this->assertSame( [ 'wp_ai_call_0', 'b' ], array_column( ToolExchange::extract_tool_calls( $response, 'wp_ai' ), 'id' ) );

		$messages = ToolExchange::append_tool_exchange( $history, 'wp_ai', $response, [ 'b' => [ 'n' => 2 ], 'wp_ai_call_0' => [ 'n' => 1 ] ] );

		$this->assertSame( $history[0], $messages[0] );
		$this->assertSame( [ 'role' => 'assistant', 'wp_ai' => $shapes[0], 'wp_ai_model' => [ 'google', 'm' ] ], $messages[1] );
		$this->assertSame( $shapes[1], $messages[2]['wp_ai'] );
		$this->assertCount( 5, $messages );
		$this->assertSame( [ 'user', 'user' ], [ $messages[3]['role'], $messages[4]['role'] ] );
		$this->assertSame( '{"name":"one","response":{"n":1}}', json_encode( $messages[3]['wp_ai']['parts'][0]['functionResponse'] ) );
		$this->assertSame( '{"id":"b","name":"two","response":{"n":2}}', json_encode( $messages[4]['wp_ai']['parts'][0]['functionResponse'] ) );
	}
}
