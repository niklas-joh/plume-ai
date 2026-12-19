<?php
namespace Plume\Tests\Unit\Providers\Streaming;

use Plume\Providers\Streaming\ClaudeStreamAssembler;
use PHPUnit\Framework\TestCase;

class ClaudeStreamAssemblerTest extends TestCase {

	/**
	 * Feed the assembler a list of Messages API stream events and return the finished body.
	 *
	 * @param array<int, array<string, mixed>> $events Decoded stream events.
	 * @return array<string, mixed>
	 */
	private function assemble( array $events ): array {
		$assembler = new ClaudeStreamAssembler();
		foreach ( $events as $event ) {
			$assembler->consume( [ 'event' => $event['type'], 'data' => json_encode( $event ) ], static function (): void {} );
		}
		return $assembler->final_body();
	}

	/**
	 * A model that thinks (Claude Sonnet 5.5) expects its thinking blocks back, unchanged and in order,
	 * so the assembled body must keep a redacted block, an empty thinking block with its signature, and
	 * the tool call that follows, in the order the model sent them.
	 */
	public function test_keeps_thinking_redacted_thinking_and_tool_use_blocks_in_order(): void {
		$body = $this->assemble(
			[
				[ 'type' => 'message_start', 'message' => [ 'id' => 'msg_1', 'model' => 'claude-sonnet-5-5', 'usage' => [ 'input_tokens' => 10 ] ] ],
				[ 'type' => 'content_block_start', 'index' => 0, 'content_block' => [ 'type' => 'redacted_thinking', 'data' => 'opaque-redacted-data' ] ],
				[ 'type' => 'content_block_stop', 'index' => 0 ],
				[ 'type' => 'content_block_start', 'index' => 1, 'content_block' => [ 'type' => 'thinking', 'thinking' => '', 'signature' => '' ] ],
				[ 'type' => 'content_block_delta', 'index' => 1, 'delta' => [ 'type' => 'signature_delta', 'signature' => 'EqQBsig' ] ],
				[ 'type' => 'content_block_stop', 'index' => 1 ],
				[ 'type' => 'content_block_start', 'index' => 2, 'content_block' => [ 'type' => 'thinking', 'thinking' => '' ] ],
				[ 'type' => 'content_block_delta', 'index' => 2, 'delta' => [ 'type' => 'thinking_delta', 'thinking' => 'Looking ' ] ],
				[ 'type' => 'content_block_delta', 'index' => 2, 'delta' => [ 'type' => 'thinking_delta', 'thinking' => 'at the site.' ] ],
				[ 'type' => 'content_block_delta', 'index' => 2, 'delta' => [ 'type' => 'signature_delta', 'signature' => 'EqQBsig-two' ] ],
				[ 'type' => 'content_block_stop', 'index' => 2 ],
				[ 'type' => 'content_block_start', 'index' => 3, 'content_block' => [ 'type' => 'tool_use', 'id' => 'toolu_01', 'name' => 'get_recent_posts', 'input' => [] ] ],
				[ 'type' => 'content_block_delta', 'index' => 3, 'delta' => [ 'type' => 'input_json_delta', 'partial_json' => '{"count":3}' ] ],
				[ 'type' => 'content_block_stop', 'index' => 3 ],
				[ 'type' => 'message_delta', 'delta' => [ 'stop_reason' => 'tool_use' ], 'usage' => [ 'output_tokens' => 20 ] ],
			]
		);

		$this->assertSame( 'tool_use', $body['stop_reason'] );
		$this->assertSame(
			[
				[ 'type' => 'redacted_thinking', 'data' => 'opaque-redacted-data' ],
				[ 'type' => 'thinking', 'thinking' => '', 'signature' => 'EqQBsig' ],
				[ 'type' => 'thinking', 'thinking' => 'Looking at the site.', 'signature' => 'EqQBsig-two' ],
				[ 'type' => 'tool_use', 'id' => 'toolu_01', 'name' => 'get_recent_posts', 'input' => [ 'count' => 3 ] ],
			],
			$body['content']
		);
	}
}
