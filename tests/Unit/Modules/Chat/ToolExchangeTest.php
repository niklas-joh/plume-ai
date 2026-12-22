<?php
/**
 * Unit tests for ToolExchange.
 *
 * @package Plume\Tests\Unit\Modules\Chat
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Chat;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Modules\Chat\ToolExchange;
use Plume\Providers\CompletionResponse;
use PHPUnit\Framework\TestCase;

/**
 * Tests the tool-exchange message formatting for each provider.
 *
 * @since NEXT_VERSION
 */
class ToolExchangeTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'wp_json_encode' )->alias( static fn( $value, $flags = 0 ) => json_encode( $value, $flags ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * @dataProvider providers_with_a_text_result
	 */
	public function test_a_tool_result_is_sent_unescaped( string $provider ): void {
		$response = new CompletionResponse(
			content:           '',
			model:             'm',
			prompt_tokens:     1,
			completion_tokens: 1,
			raw:               [ 'content' => [] ],
			tool_call:         [ 'id' => 'tc_1', 'name' => 'get_post_content', 'arguments' => [ 'post_id' => 1 ] ],
		);

		$messages = ToolExchange::append_tool_exchange( [], $provider, $response, [ 'tc_1' => [ 'content' => 'Grüße, 東京 https://example.test/a/' ] ] );

		$result = end( $messages );
		$text   = 'claude' === $provider ? $result['content'][0]['content'] : $result['content'];
		$this->assertSame( '{"content":"Grüße, 東京 https://example.test/a/"}', $text );
	}

	public static function providers_with_a_text_result(): array {
		return [
			'claude' => [ 'claude' ],
			'openai' => [ 'openai' ],
		];
	}
}
