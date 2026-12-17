<?php

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Chat;

use Plume\Modules\Chat\ToolInstruction;
use PHPUnit\Framework\TestCase;

/**
 * The instruction that names a tool, and where it is attached.
 */
class ToolInstructionTest extends TestCase {

	/** A Claude shaped history after plan_update answered awaiting_content. */
	private function claude_history(): array {
		return [
			[ 'role' => 'user', 'content' => 'Improve post 224' ],
			[
				'role'    => 'assistant',
				'content' => [ [ 'type' => 'tool_use', 'id' => 'tc1', 'name' => 'plan_update', 'input' => new \stdClass() ] ],
			],
			[
				'role'    => 'user',
				'content' => [ [ 'type' => 'tool_result', 'tool_use_id' => 'tc1', 'content' => '{"status":"awaiting_content"}' ] ],
			],
		];
	}

	public function test_the_wording_names_the_tool_and_says_it_is_required(): void {
		$text = ToolInstruction::for_tool( 'submit_post_content' );

		$this->assertStringContainsString( 'submit_post_content', $text );
		$this->assertStringContainsString( 'must call', $text );
		$this->assertStringContainsString( 'Start your response with that call', $text );
	}

	public function test_claude_gets_a_text_block_after_the_tool_results(): void {
		$history = $this->claude_history();
		$out     = ToolInstruction::append( $history, 'claude', 'Call it.' );

		$this->assertIsArray( $out );
		$this->assertCount( 3, $out );
		$this->assertSame( [ 'tool_result', 'text' ], array_column( $out[2]['content'], 'type' ) );
		$this->assertSame( 'Call it.', $out[2]['content'][1]['text'] );
		$this->assertSame( array_slice( $history, 0, 2 ), array_slice( $out, 0, 2 ), 'Earlier messages are untouched.' );
	}

	public function test_the_history_passed_in_is_not_changed(): void {
		$history = $this->claude_history();
		ToolInstruction::append( $history, 'claude', 'Call it.' );

		$this->assertSame( $this->claude_history()[2]['content'][0], $history[2]['content'][0] );
		$this->assertCount( 1, $history[2]['content'] );
	}

	public function test_every_tool_result_stays_ahead_of_the_text(): void {
		$history = $this->claude_history();
		$history[2]['content'][] = [ 'type' => 'tool_result', 'tool_use_id' => 'tc2', 'content' => '{}' ];

		$out = ToolInstruction::append( $history, 'claude', 'Call it.' );

		$this->assertSame( [ 'tool_result', 'tool_result', 'text' ], array_column( $out[2]['content'], 'type' ) );
	}

	/** @return array<string, array{0: string}> */
	public static function other_slugs(): array {
		return [
			'openai' => [ 'openai' ],
			'grok'   => [ 'grok' ],
			'gemini' => [ 'gemini' ],
			'ollama' => [ 'ollama' ],
			'empty'  => [ '' ],
		];
	}

	/**
	 * @dataProvider other_slugs
	 */
	public function test_any_other_provider_returns_null_so_forcing_stays( string $slug ): void {
		$this->assertNull( ToolInstruction::append( $this->claude_history(), $slug, 'Call it.' ) );
	}

	public function test_a_history_that_is_not_claude_shaped_returns_null(): void {
		$openai = [
			[ 'role' => 'user', 'content' => 'Improve post 224' ],
			[ 'role' => 'tool', 'tool_call_id' => 'tc1', 'content' => '{}' ],
		];
		$plain  = [ [ 'role' => 'user', 'content' => 'hi' ] ];
		$text   = [ [ 'role' => 'user', 'content' => [ [ 'type' => 'text', 'text' => 'hi' ] ] ] ];

		$this->assertNull( ToolInstruction::append( $openai, 'claude', 'Call it.' ) );
		$this->assertNull( ToolInstruction::append( $plain, 'claude', 'Call it.' ) );
		$this->assertNull( ToolInstruction::append( $text, 'claude', 'Call it.' ) );
		$this->assertNull( ToolInstruction::append( [], 'claude', 'Call it.' ) );
	}

	public function test_an_empty_instruction_returns_null(): void {
		$this->assertNull( ToolInstruction::append( $this->claude_history(), 'claude', '' ) );
	}
}
