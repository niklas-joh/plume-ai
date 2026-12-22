<?php

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Chat;

use Brain\Monkey\Functions;
use Plume\Modules\Chat\ToolExchange;
use Plume\Providers\CompletionResponse;
use PHPUnit\Framework\TestCase;

/**
 * What ToolExchange reads from, and writes back to, each provider.
 */
class ToolExchangeWireFormatTest extends TestCase {

    // ── append_tool_exchange: Gemini multi-tool ───────────────────────────────

    /**
     * Call ToolExchange::append_tool_exchange().
     */
    private function call_append_tool_exchange(
        array $messages,
        string $provider_slug,
        CompletionResponse $response,
        array $tool_results
    ): array {
        return ToolExchange::append_tool_exchange( $messages, $provider_slug, $response, $tool_results );
    }

    public function test_gemini_append_tool_exchange_handles_single_tool_call(): void {
        $raw_data = [
            'data' => [
                'candidates' => [ [
                    'content' => [
                        'parts' => [ [
                            'functionCall' => [ 'id' => 'c1', 'name' => 'get_site_info', 'args' => [] ],
                        ] ],
                    ],
                ] ],
            ],
            'call_id' => 'c1',
        ];

        $response = new CompletionResponse(
            content: '',
            model: 'gemini-3.6-flash',
            prompt_tokens: 10,
            completion_tokens: 5,
            raw: $raw_data,
            tool_call: [ 'id' => 'c1', 'name' => 'get_site_info', 'arguments' => [] ],
        );

        $messages = $this->call_append_tool_exchange( [], 'gemini', $response, [
            'c1' => [ 'name' => 'Plume AI' ],
        ] );

        $this->assertCount( 2, $messages );
        $parts = $messages[1]['parts'];
        $this->assertCount( 1, $parts );
        $this->assertSame( 'c1', $parts[0]['functionResponse']['id'] );
        $this->assertSame( [ 'name' => 'Plume AI' ], $parts[0]['functionResponse']['response'] );
    }

    public function test_gemini_append_tool_exchange_handles_multiple_tool_calls(): void {
        $raw_data = [
            'data' => [
                'candidates' => [ [
                    'content' => [
                        'parts' => [
                            [ 'functionCall' => [ 'id' => 'c1', 'name' => 'get_recent_posts', 'args' => [] ] ],
                            [ 'functionCall' => [ 'id' => 'c2', 'name' => 'get_site_info', 'args' => [] ] ],
                        ],
                    ],
                ] ],
            ],
            'call_id' => 'c1',
        ];

        $response = new CompletionResponse(
            content: '',
            model: 'gemini-3.6-flash',
            prompt_tokens: 10,
            completion_tokens: 5,
            raw: $raw_data,
            tool_call: [ 'id' => 'c1', 'name' => 'get_recent_posts', 'arguments' => [] ],
        );

        $messages = $this->call_append_tool_exchange( [], 'gemini', $response, [
            'c1' => [ 'posts' => [] ],
            'c2' => [ 'name' => 'Plume AI' ],
        ] );

        // One model turn + one user turn with both responses.
        $this->assertCount( 2, $messages );
        $model_parts = $messages[0]['parts'];
        $this->assertCount( 2, $model_parts, 'Model turn must contain both functionCall parts' );

        $user_parts = $messages[1]['parts'];
        $this->assertCount( 2, $user_parts, 'User turn must contain both functionResponse parts' );
        $this->assertSame( 'c1', $user_parts[0]['functionResponse']['id'] );
        $this->assertSame( 'get_recent_posts', $user_parts[0]['functionResponse']['name'] );
        $this->assertSame( 'c2', $user_parts[1]['functionResponse']['id'] );
        $this->assertSame( 'get_site_info', $user_parts[1]['functionResponse']['name'] );
    }

    public function test_gemini_append_tool_exchange_matches_results_by_name_when_ids_missing(): void {
        // Real Gemini responses frequently omit functionCall ids.
        $raw_data = [
            'data' => [
                'candidates' => [ [
                    'content' => [
                        'parts' => [
                            [ 'functionCall' => [ 'name' => 'get_recent_posts', 'args' => [] ] ],
                            [ 'functionCall' => [ 'name' => 'get_site_info', 'args' => [] ] ],
                        ],
                    ],
                ] ],
            ],
            'call_id' => 'gemini_generated_1',
        ];

        $response = new CompletionResponse(
            content: '',
            model: 'gemini-3.6-flash',
            prompt_tokens: 10,
            completion_tokens: 5,
            raw: $raw_data,
            tool_call: [ 'id' => 'gemini_generated_1', 'name' => 'get_recent_posts', 'arguments' => [] ],
        );

        // extract_tool_calls keys results by name when the id is absent.
        $messages = $this->call_append_tool_exchange( [], 'gemini', $response, [
            'get_recent_posts' => [ 'posts' => [ [ 'id' => 1 ] ] ],
        ] );

        $user_parts = $messages[1]['parts'];
        $this->assertCount( 2, $user_parts );
        $this->assertSame( [ 'posts' => [ [ 'id' => 1 ] ] ], $user_parts[0]['functionResponse']['response'] );
        // A missing result must be encoded as a JSON object, never a JSON array.
        $this->assertInstanceOf( \stdClass::class, $user_parts[1]['functionResponse']['response'] );
    }

    // ── append_tool_exchange: OpenAI/Grok & Claude proxy writeback (#898/#899) ──

    public function test_openai_append_tool_exchange_writes_back_all_tool_calls(): void {
        // Proxy responses set raw['content'] to a string and carry every call in tool_calls (plural).
        $response = new CompletionResponse(
            content: '',
            model: 'gpt-4o',
            prompt_tokens: 10,
            completion_tokens: 5,
            raw: [
                'content'    => '',
                'tool_calls' => [
                    [ 'id' => 'call_1', 'name' => 'get_recent_posts', 'arguments' => [ 'count' => 3 ] ],
                    [ 'id' => 'call_2', 'name' => 'get_site_info', 'arguments' => [] ],
                ],
            ],
            tool_call: [ 'id' => 'call_1', 'name' => 'get_recent_posts', 'arguments' => [ 'count' => 3 ] ],
        );

        $messages = $this->call_append_tool_exchange( [], 'openai', $response, [
            'call_1' => [ 'posts' => [] ],
            'call_2' => [ 'name' => 'Plume AI' ],
        ] );

        // One assistant turn carrying both calls + one tool result message per id.
        $this->assertCount( 3, $messages );
        $this->assertSame( 'assistant', $messages[0]['role'] );
        $this->assertCount( 2, $messages[0]['tool_calls'], 'Assistant turn must declare both parallel tool calls' );
        $this->assertSame( 'call_1', $messages[0]['tool_calls'][0]['id'] );
        $this->assertSame( 'get_recent_posts', $messages[0]['tool_calls'][0]['function']['name'] );
        $this->assertSame( 'call_2', $messages[0]['tool_calls'][1]['id'] );
        $this->assertSame( 'get_site_info', $messages[0]['tool_calls'][1]['function']['name'] );

        $this->assertSame( 'tool', $messages[1]['role'] );
        $this->assertSame( 'call_1', $messages[1]['tool_call_id'] );
        $this->assertSame( \wp_json_encode( [ 'posts' => [] ] ), $messages[1]['content'] );
        $this->assertSame( 'tool', $messages[2]['role'] );
        $this->assertSame( 'call_2', $messages[2]['tool_call_id'] );
        $this->assertSame( \wp_json_encode( [ 'name' => 'Plume AI' ] ), $messages[2]['content'] );
    }

    public function test_claude_proxy_append_tool_exchange_reconstructs_all_tool_use_blocks(): void {
        // Proxy normalises raw['content'] to a flat string, so the tool_use blocks must be
        // reconstructed from the plural tool_calls array — one per executed call (#898).
        $response = new CompletionResponse(
            content: '',
            model: 'claude-3-5-sonnet',
            prompt_tokens: 10,
            completion_tokens: 5,
            raw: [
                'content'    => '',
                'tool_calls' => [
                    [ 'id' => 'tu_1', 'name' => 'get_recent_posts', 'arguments' => [ 'count' => 3 ] ],
                    [ 'id' => 'tu_2', 'name' => 'get_site_info', 'arguments' => [] ],
                ],
            ],
            tool_call: [ 'id' => 'tu_1', 'name' => 'get_recent_posts', 'arguments' => [ 'count' => 3 ] ],
        );

        $messages = $this->call_append_tool_exchange( [], 'claude', $response, [
            'tu_1' => [ 'posts' => [] ],
            'tu_2' => [ 'name' => 'Plume AI' ],
        ] );

        // One assistant turn with both tool_use blocks + one user turn with both tool_result blocks.
        $this->assertCount( 2, $messages );
        $assistant_blocks = $messages[0]['content'];
        $this->assertCount( 2, $assistant_blocks, 'Assistant turn must carry both reconstructed tool_use blocks' );
        $this->assertSame( 'tool_use', $assistant_blocks[0]['type'] );
        $this->assertSame( 'tu_1', $assistant_blocks[0]['id'] );
        $this->assertSame( 'get_recent_posts', $assistant_blocks[0]['name'] );
        $this->assertSame( 'tu_2', $assistant_blocks[1]['id'] );
        // An empty argument set must be encoded as a JSON object, never a JSON array.
        $this->assertInstanceOf( \stdClass::class, $assistant_blocks[1]['input'] );

        $result_blocks = $messages[1]['content'];
        $this->assertCount( 2, $result_blocks, 'User turn must carry both tool_result blocks' );
        $this->assertSame( 'tool_result', $result_blocks[0]['type'] );
        $this->assertSame( 'tu_1', $result_blocks[0]['tool_use_id'] );
        $this->assertSame( \wp_json_encode( [ 'posts' => [] ] ), $result_blocks[0]['content'] );
        $this->assertSame( 'tu_2', $result_blocks[1]['tool_use_id'] );
        $this->assertSame( \wp_json_encode( [ 'name' => 'Plume AI' ] ), $result_blocks[1]['content'] );
    }

    public function test_claude_proxy_append_tool_exchange_replays_the_assistant_turn_with_its_thinking_blocks(): void {
        // A model that thinks (Claude Sonnet 5.5) expects its thinking blocks back, unchanged and in order.
        // The Worker returns the whole assistant turn as assistant_content; raw['content'] is only text.
        $turn = [
            [ 'type' => 'redacted_thinking', 'data' => 'opaque-redacted-data' ],
            [ 'type' => 'thinking', 'thinking' => '', 'signature' => 'EqQBsig-one' ],
            [ 'type' => 'text', 'text' => 'Let me check.' ],
            [ 'type' => 'tool_use', 'id' => 'tu_1', 'name' => 'get_recent_posts', 'input' => [ 'count' => 3 ] ],
            [ 'type' => 'tool_use', 'id' => 'tu_2', 'name' => 'get_site_info', 'input' => [] ],
        ];
        $response = new CompletionResponse(
            content: 'Let me check.',
            model: 'claude-sonnet-5-5',
            prompt_tokens: 10,
            completion_tokens: 5,
            raw: [
                'content'           => 'Let me check.',
                'tool_calls'        => [
                    [ 'id' => 'tu_1', 'name' => 'get_recent_posts', 'arguments' => [ 'count' => 3 ] ],
                    [ 'id' => 'tu_2', 'name' => 'get_site_info', 'arguments' => [] ],
                ],
                'assistant_content' => $turn,
            ],
            tool_call: [ 'id' => 'tu_1', 'name' => 'get_recent_posts', 'arguments' => [ 'count' => 3 ] ],
        );

        $messages = $this->call_append_tool_exchange( [], 'claude', $response, [
            'tu_1' => [ 'posts' => [] ],
            'tu_2' => [ 'name' => 'Plume AI' ],
        ] );

        $this->assertCount( 2, $messages );
        $assistant = $messages[0]['content'];
        $this->assertCount( 5, $assistant, 'Every block of the turn is sent back, none dropped or reordered' );
        $this->assertSame( $turn[0], $assistant[0], 'A redacted block is returned unchanged' );
        $this->assertSame( $turn[1], $assistant[1], 'A thinking block with empty text keeps its signature' );
        $this->assertSame( $turn[2], $assistant[2] );
        $this->assertSame( $turn[3], $assistant[3] );
        // An empty tool input must still be a JSON object.
        $this->assertInstanceOf( \stdClass::class, $assistant[4]['input'] );

        $result_blocks = $messages[1]['content'];
        $this->assertCount( 2, $result_blocks );
        $this->assertSame( 'tu_1', $result_blocks[0]['tool_use_id'] );
        $this->assertSame( 'tu_2', $result_blocks[1]['tool_use_id'] );
    }

    public function test_claude_proxy_append_tool_exchange_ignores_an_empty_assistant_content(): void {
        // Absent or empty means the model did not think: the turn is rebuilt from the tool calls, as before.
        foreach ( [ [], null ] as $assistant_content ) {
            $raw = [
                'content'    => '',
                'tool_calls' => [ [ 'id' => 'tu_1', 'name' => 'get_site_info', 'arguments' => [] ] ],
            ];
            if ( null !== $assistant_content ) {
                $raw['assistant_content'] = $assistant_content;
            }
            $response = new CompletionResponse(
                content: '',
                model: 'claude-sonnet-4-6',
                prompt_tokens: 10,
                completion_tokens: 5,
                raw: $raw,
                tool_call: [ 'id' => 'tu_1', 'name' => 'get_site_info', 'arguments' => [] ],
            );

            $messages = $this->call_append_tool_exchange( [], 'claude', $response, [ 'tu_1' => [ 'name' => 'Plume AI' ] ] );

            $this->assertCount( 1, $messages[0]['content'] );
            $this->assertSame( 'tool_use', $messages[0]['content'][0]['type'] );
            $this->assertSame( 'tu_1', $messages[1]['content'][0]['tool_use_id'] );
        }
    }

    public function test_own_key_claude_append_tool_exchange_still_replays_its_thinking_blocks(): void {
        // The own key route keeps every block in raw['content'] (the API's own reply), so nothing is rebuilt.
        $content  = [
            [ 'type' => 'thinking', 'thinking' => 'Looking.', 'signature' => 'EqQBsig-two' ],
            [ 'type' => 'tool_use', 'id' => 'tu_9', 'name' => 'get_site_info', 'input' => [] ],
        ];
        $response = new CompletionResponse(
            content: '',
            model: 'claude-sonnet-5-5',
            prompt_tokens: 10,
            completion_tokens: 5,
            raw: [ 'content' => $content ],
            tool_call: [ 'id' => 'tu_9', 'name' => 'get_site_info', 'arguments' => [] ],
        );

        $messages = $this->call_append_tool_exchange( [], 'claude', $response, [ 'tu_9' => [ 'name' => 'Plume AI' ] ] );

        $this->assertSame( $content[0], $messages[0]['content'][0] );
        $this->assertSame( 'tu_9', $messages[1]['content'][0]['tool_use_id'] );
    }

    public function test_gemini_proxy_append_tool_exchange_reconstructs_calls_with_thought_signature(): void {
        // Proxy responses carry no raw candidates (raw is the Worker's normalised shape) —
        // functionCall parts must be rebuilt from the plural tool_calls array, and any
        // thoughtSignature the Worker captured must be replayed on the part or Gemini 3.x
        // rejects the follow-up turn ("required thought_signature").
        $response = new CompletionResponse(
            content: '',
            model: 'gemini-3.6-flash',
            prompt_tokens: 10,
            completion_tokens: 5,
            raw: [
                'content'    => '',
                'tool_calls' => [
                    [
                        'id'               => 'gemini_1',
                        'name'             => 'get_recent_posts',
                        'arguments'        => [ 'count' => 3 ],
                        'thoughtSignature' => 'sig_abc123',
                    ],
                    [ 'id' => 'gemini_2', 'name' => 'get_site_info', 'arguments' => [] ],
                ],
            ],
            tool_call: [ 'id' => 'gemini_1', 'name' => 'get_recent_posts', 'arguments' => [ 'count' => 3 ] ],
        );

        $messages = $this->call_append_tool_exchange( [], 'gemini', $response, [
            'gemini_1' => [ 'posts' => [] ],
            'gemini_2' => [ 'name' => 'Plume AI' ],
        ] );

        $model_parts = $messages[0]['parts'];
        $this->assertCount( 2, $model_parts, 'Model turn must contain both functionCall parts' );
        $this->assertSame( 'sig_abc123', $model_parts[0]['thoughtSignature'] );
        $this->assertArrayNotHasKey(
            'thoughtSignature',
            $model_parts[1],
            'A call with no captured signature must not synthesise one'
        );
        $this->assertSame( 'get_recent_posts', $model_parts[0]['functionCall']['name'] );
        $this->assertSame( 'get_site_info', $model_parts[1]['functionCall']['name'] );
    }

    /**
     * A provider with no wire format of its own gets the result as plain text.
     *
     * @since NEXT_VERSION
     */
    public function test_append_tool_exchange_without_a_wire_format_adds_one_plain_user_message(): void {
        Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );

        $response = new CompletionResponse(
            content: '',
            model: 'llama3.2',
            prompt_tokens: 10,
            completion_tokens: 5,
            raw: [],
            tool_call: [ 'id' => 'o1', 'name' => 'get_site_info', 'arguments' => [] ],
        );
        $history  = [ [ 'role' => 'user', 'content' => 'What is this site?' ] ];

        $messages = $this->call_append_tool_exchange( $history, 'ollama', $response, [
            'o1' => [ 'name' => 'Plume AI' ],
        ] );

        $this->assertSame(
            [
                $history[0],
                [ 'role' => 'user', 'content' => 'Tool result: {"name":"Plume AI"}' ],
            ],
            $messages
        );
    }

    // ── extract_tool_calls ─────────────────────────────────────────────────────

    /**
     * Call ToolExchange::extract_tool_calls().
     */
    private function call_extract_tool_calls( CompletionResponse $response, string $provider_slug ): array {
        return ToolExchange::extract_tool_calls( $response, $provider_slug );
    }

    public function test_extract_tool_calls_returns_all_gemini_function_calls(): void {
        $response = new CompletionResponse(
            content: '',
            model: 'gemini-3.6-flash',
            prompt_tokens: 10,
            completion_tokens: 5,
            raw: [
                'data' => [
                    'candidates' => [ [
                        'content' => [
                            'parts' => [
                                [ 'functionCall' => [ 'name' => 'get_recent_posts', 'args' => [ 'count' => 3 ] ] ],
                                [ 'text' => 'thinking…' ],
                                [ 'functionCall' => [ 'name' => 'get_site_info', 'args' => [] ] ],
                            ],
                        ],
                    ] ],
                ],
                'call_id' => 'gemini_generated_1',
            ],
            tool_call: [ 'id' => 'gemini_generated_1', 'name' => 'get_recent_posts', 'arguments' => [ 'count' => 3 ] ],
        );

        $calls = $this->call_extract_tool_calls( $response, 'gemini' );

        $this->assertCount( 2, $calls, 'Both functionCall parts must be extracted for execution' );
        $this->assertSame( 'get_recent_posts', $calls[0]['name'] );
        $this->assertSame( [ 'count' => 3 ], $calls[0]['input'] );
        // Without a provider id, the name doubles as the result key.
        $this->assertSame( 'get_recent_posts', $calls[0]['id'] );
        $this->assertSame( 'get_site_info', $calls[1]['name'] );
        $this->assertSame( 'get_site_info', $calls[1]['id'] );
    }

    public function test_extract_tool_calls_falls_back_to_normalised_tool_call(): void {
        $response = new CompletionResponse(
            content: '',
            model: 'gemini-3.6-flash',
            prompt_tokens: 10,
            completion_tokens: 5,
            raw: [ 'call_id' => 'gemini_generated_1' ],
            tool_call: [ 'id' => 'gemini_generated_1', 'name' => 'get_site_info', 'arguments' => [] ],
        );

        $calls = $this->call_extract_tool_calls( $response, 'gemini' );

        $this->assertCount( 1, $calls );
        $this->assertSame( 'gemini_generated_1', $calls[0]['id'] );
        $this->assertSame( 'get_site_info', $calls[0]['name'] );
    }

    public function test_extract_tool_calls_returns_all_proxy_tool_calls(): void {
        // Proxy responses set raw['content'] to a string and carry every tool call in the
        // tool_calls (plural) array — all of them must execute in a single turn (#887).
        $response = new CompletionResponse(
            content: '',
            model: 'gpt-4o',
            prompt_tokens: 10,
            completion_tokens: 5,
            raw: [
                'content'    => '',
                'tool_calls' => [
                    [ 'id' => 'call_1', 'name' => 'get_recent_posts', 'arguments' => [ 'count' => 3 ] ],
                    [ 'id' => 'call_2', 'name' => 'get_site_info', 'arguments' => [] ],
                ],
            ],
            tool_call: [ 'id' => 'call_1', 'name' => 'get_recent_posts', 'arguments' => [ 'count' => 3 ] ],
        );

        $calls = $this->call_extract_tool_calls( $response, 'openai' );

        $this->assertCount( 2, $calls, 'Both proxy tool_calls must be extracted for execution' );
        $this->assertSame( 'call_1', $calls[0]['id'] );
        $this->assertSame( 'get_recent_posts', $calls[0]['name'] );
        $this->assertSame( [ 'count' => 3 ], $calls[0]['input'] );
        $this->assertSame( 'call_2', $calls[1]['id'] );
        $this->assertSame( 'get_site_info', $calls[1]['name'] );
    }

    public function test_extract_tool_calls_returns_all_claude_tool_use_blocks(): void {
        $response = new CompletionResponse(
            content: '',
            model: 'claude-3-5-sonnet',
            prompt_tokens: 10,
            completion_tokens: 5,
            raw: [
                'content' => [
                    [ 'type' => 'tool_use', 'id' => 'tu_1', 'name' => 'get_recent_posts', 'input' => [ 'count' => 3 ] ],
                    [ 'type' => 'text', 'text' => 'thinking…' ],
                    [ 'type' => 'tool_use', 'id' => 'tu_2', 'name' => 'get_site_info', 'input' => [] ],
                ],
            ],
            tool_call: [ 'id' => 'tu_1', 'name' => 'get_recent_posts', 'arguments' => [ 'count' => 3 ] ],
        );

        $calls = $this->call_extract_tool_calls( $response, 'claude' );

        $this->assertCount( 2, $calls, 'Both tool_use blocks must be extracted; text blocks must be skipped' );
        $this->assertSame( 'tu_1', $calls[0]['id'] );
        $this->assertSame( 'get_recent_posts', $calls[0]['name'] );
        $this->assertSame( [ 'count' => 3 ], $calls[0]['input'] );
        $this->assertSame( 'tu_2', $calls[1]['id'] );
        $this->assertSame( 'get_site_info', $calls[1]['name'] );
    }

    public function test_extract_tool_calls_falls_back_to_tool_call_when_raw_is_empty(): void {
        $response = new CompletionResponse(
            content: '',
            model: 'claude-3-5-sonnet',
            prompt_tokens: 10,
            completion_tokens: 5,
            raw: [ 'content' => [] ],
            tool_call: [ 'id' => 'tc_1', 'name' => 'get_site_info', 'arguments' => [ 'extra' => 'val' ] ],
        );

        $calls = $this->call_extract_tool_calls( $response, 'claude' );

        $this->assertCount( 1, $calls );
        $this->assertSame( 'tc_1', $calls[0]['id'] );
        $this->assertSame( 'get_site_info', $calls[0]['name'] );
        $this->assertSame( [ 'extra' => 'val' ], $calls[0]['input'] );
    }
}
