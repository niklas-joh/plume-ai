<?php

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Chat;

use Brain\Monkey\Functions;
use Plume\Modules\Chat\TurnRunner;
use Plume\Tools\ToolRegistry;
use Plume\Tools\ToolExecutor;
use Plume\Providers\CompletionRequest;
use Plume\Providers\CompletionResponse;
use Plume\Tests\Helpers\TelemetryHarness;

/**
 * send_message() turns that call tools or propose a change.
 */
class ChatRestControllerToolLoopTest extends ChatControllerTestCase {

    // ── Tool loop ──────────────────────────────────────────────────────────────

    public function test_send_message_tool_loop_executes_tool_and_returns_final(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_option' )->alias( function( $key, $default = '' ) {
            return match ( $key ) {
                'plume_default_provider' => 'claude',
                default                       => $default,
            };
        } );
        Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );

        // Store mock.
        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [
            [ 'role' => 'user', 'content' => 'Hello' ],
        ] );
        $saved_messages = [];
        $store_mock->expects( $this->exactly( 2 ) )->method( 'add_message' )
            ->willReturnCallback( function ( ...$args ) use ( &$saved_messages ) {
                $saved_messages[] = $args;
                return count( $saved_messages );
            } );

        // Tool call response (iteration 1).
        $tool_response = new CompletionResponse(
            content:           '',
            model:             'claude-3-5-sonnet',
            prompt_tokens:     10,
            completion_tokens: 5,
            raw:               [ 'content' => [] ],
            tool_call:         [ 'id' => 'tc_1', 'name' => 'get_recent_posts', 'arguments' => [ 'count' => 3 ] ],
        );

        // Final text response (iteration 2).
        $final_response = new CompletionResponse(
            content:           'Final answer',
            model:             'claude-3-5-sonnet',
            prompt_tokens:     20,
            completion_tokens: 15,
            raw:               [],
            tool_call:         null,
        );

        // ToolRegistry returns empty tools (no real tool wire-format needed here).
        $this->tool_registry->method( 'get_available' )->willReturn( [] );

        // ToolExecutor executes exactly once.
        $this->tool_executor->expects( $this->once() )
            ->method( 'execute' )
            ->with( 'get_recent_posts', [ 'count' => 3 ], 1 )
            ->willReturn( [ 'posts' => [] ] );

        // Provider mock.
        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( true );
        $provider_mock->method( 'supports_tools' )->willReturn( true );
        $provider_mock->method( 'complete' )->willReturnOnConsecutiveCalls( $tool_response, $final_response );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );

        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        $controller = $this->make_controller( $store_mock, $factory_mock, $voice_mock );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '42' ] );
        $request->set_body_params( [ 'content' => 'Hello', 'provider' => 'claude', 'model' => 'claude-3-5-sonnet' ] );

        $response = $controller->send_message( $request );

        $this->assertInstanceOf( \WP_REST_Response::class, $response );
        $this->assertSame( 200, $response->get_status() );
        $this->assertSame( 'Final answer', $response->data['content'] );
        $this->assertSame( 'Claude 3.5 Sonnet', $response->data['model_label'] );
        // Usage is summed across both loop iterations (10+20, 5+15), not just the final call.
        $this->assertSame( 30, $response->data['prompt_tokens'] );
        $this->assertSame( 20, $response->data['completion_tokens'] );
        $this->assertArrayNotHasKey( 'cost_usd', $response->data );
        // A read tool changes no post: the key is always present, and empty.
        $this->assertSame( [], $response->data['post_actions'] );
        // The assistant message is persisted with the whole turn's token total (30 + 20).
        $this->assertSame( 'assistant', $saved_messages[1][1] );
        $this->assertSame( 50, $saved_messages[1][4] );
    }

    /**
     * The chat's surface reaches every provider call and the tool executor (which
     * hands it to the nested SEO request); without the param both get ''.
     *
     * @dataProvider surface_params
     */
    public function test_send_message_passes_the_surface_to_the_provider_and_tools( array $params, string $expected ): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_option' )->alias( fn( $key, $default = '' ) => 'plume_default_provider' === $key ? 'claude' : $default );
        Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [ [ 'role' => 'user', 'content' => 'Hello' ] ] );
        $store_mock->method( 'add_message' )->willReturn( 1 );

        $tool_response  = new CompletionResponse(
            content:           '',
            model:             'claude-3-5-sonnet',
            prompt_tokens:     1,
            completion_tokens: 1,
            raw:               [ 'content' => [] ],
            tool_call:         [ 'id' => 'tc_1', 'name' => 'generate_seo_meta', 'arguments' => [ 'post_id' => 7 ] ],
        );
        $final_response = new CompletionResponse( 'Done', 'claude-3-5-sonnet', 1, 1 );

        $this->tool_registry->method( 'get_available' )->willReturn( [] );
        $this->tool_executor->expects( $this->once() )
            ->method( 'execute' )
            ->with( 'generate_seo_meta', [ 'post_id' => 7 ], 1, $expected )
            ->willReturn( [ 'applied' => [] ] );

        $surfaces      = [];
        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( true );
        $provider_mock->method( 'supports_tools' )->willReturn( true );
        $responses = [ $tool_response, $final_response ];
        $provider_mock->method( 'complete' )->willReturnCallback(
            function ( CompletionRequest $req ) use ( &$surfaces, &$responses ) {
                $surfaces[] = $req->metadata['surface'] ?? null;
                return array_shift( $responses );
            }
        );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );
        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '42' ] );
        $request->set_body_params( [ 'content' => 'Hello', 'provider' => 'claude', 'model' => 'claude-3-5-sonnet' ] + $params );

        $response = $this->make_controller( $store_mock, $factory_mock, $voice_mock )->send_message( $request );

        $this->assertSame( 200, $response->get_status() );
        $this->assertSame( [ $expected, $expected ], $surfaces );
    }

    /**
     * A successful generate_seo_meta call comes back as a post action and is stored
     * with the reply as {action, post_id} only, so it survives a reload.
     *
     * @since NEXT_VERSION
     */
    public function test_send_message_returns_and_stores_post_actions_after_seo_is_applied(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_option' )->alias( fn( $key, $default = '' ) => 'plume_default_provider' === $key ? 'claude' : $default );
        Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
        Functions\when( 'absint' )->alias( fn( $v ) => abs( (int) $v ) );
        $post            = new \WP_Post();
        $post->ID        = 7;
        $post->post_type = 'post';
        Functions\when( 'get_post' )->justReturn( $post );
        Functions\when( '_prime_post_caches' )->justReturn( null );
        Functions\when( 'user_can' )->justReturn( true );
        Functions\when( 'get_the_title' )->justReturn( 'Launch &amp; learn' );
        Functions\when( 'wp_strip_all_tags' )->returnArg();
        Functions\when( 'get_edit_post_link' )->justReturn( 'https://example.test/wp-admin/post.php?post=7&action=edit' );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [ [ 'role' => 'user', 'content' => 'Hello' ] ] );
        $saved = [];
        $store_mock->method( 'add_message' )->willReturnCallback(
            function ( ...$args ) use ( &$saved ) {
                $saved[] = $args;
                return count( $saved );
            }
        );

        $tool_response = new CompletionResponse(
            content:           '',
            model:             'claude-3-5-sonnet',
            prompt_tokens:     1,
            completion_tokens: 1,
            raw:               [ 'content' => [] ],
            tool_call:         [ 'id' => 'tc_1', 'name' => 'generate_seo_meta', 'arguments' => [ 'post_id' => 7 ] ],
        );
        $final_response = new CompletionResponse( 'Done', 'claude-3-5-sonnet', 1, 1 );

        $this->tool_registry->method( 'get_available' )->willReturn( [] );
        $this->tool_executor->method( 'execute' )->willReturn( [ 'post_id' => 7, 'applied' => [ 'meta_title' ] ] );

        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( true );
        $provider_mock->method( 'supports_tools' )->willReturn( true );
        $provider_mock->method( 'complete' )->willReturnOnConsecutiveCalls( $tool_response, $final_response );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );
        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '42' ] );
        $request->set_body_params( [ 'content' => 'Hello', 'provider' => 'claude', 'model' => 'claude-3-5-sonnet' ] );

        $response = $this->make_controller( $store_mock, $factory_mock, $voice_mock )->send_message( $request );

        $this->assertSame(
            [
                [
                    'action'    => 'seo_applied',
                    'post_id'   => 7,
                    'post_type' => 'post',
                    'title'     => 'Launch & learn',
                    'edit_url'  => 'https://example.test/wp-admin/post.php?post=7&action=edit',
                ],
            ],
            $response->data['post_actions']
        );
        $this->assertSame( 'assistant', $saved[1][1] );
        $this->assertSame(
            [
                'post_actions' => [ [ 'action' => 'seo_applied', 'post_id' => 7 ] ],
                'steps'        => [ [ 'tool' => 'generate_seo_meta', 'ok' => true, 'subject' => '' ] ],
            ],
            $saved[1][5],
            'Only the action and post id are stored, beside the step that applied them.'
        );
    }

    public function test_send_message_returns_and_stores_the_one_post_a_turn_read(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_option' )->alias( fn( $key, $default = '' ) => 'plume_default_provider' === $key ? 'claude' : $default );
        Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
        Functions\when( 'absint' )->alias( fn( $v ) => abs( (int) $v ) );
        $post            = new \WP_Post();
        $post->ID        = 7;
        $post->post_type = 'post';
        Functions\when( 'get_post' )->justReturn( $post );
        Functions\when( '_prime_post_caches' )->justReturn( null );
        Functions\when( 'user_can' )->justReturn( true );
        Functions\when( 'get_the_title' )->justReturn( 'Launch &amp; learn' );
        Functions\when( 'wp_strip_all_tags' )->returnArg();
        Functions\when( 'get_edit_post_link' )->justReturn( 'https://example.test/wp-admin/post.php?post=7&action=edit' );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [ [ 'role' => 'user', 'content' => 'Hello' ] ] );
        $saved = [];
        $store_mock->method( 'add_message' )->willReturnCallback(
            function ( ...$args ) use ( &$saved ) {
                $saved[] = $args;
                return count( $saved );
            }
        );

        $tool_response = new CompletionResponse(
            content:           '',
            model:             'claude-3-5-sonnet',
            prompt_tokens:     1,
            completion_tokens: 1,
            raw:               [ 'content' => [] ],
            tool_call:         [ 'id' => 'tc_1', 'name' => 'get_post_content', 'arguments' => [ 'post_id' => 7 ] ],
        );
        $final_response = new CompletionResponse( 'Done', 'claude-3-5-sonnet', 1, 1 );

        $this->tool_registry->method( 'get_available' )->willReturn( [] );
        $this->tool_executor->method( 'execute' )->willReturn( [ 'id' => 7, 'title' => 'Launch & learn' ] );

        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( true );
        $provider_mock->method( 'supports_tools' )->willReturn( true );
        $provider_mock->method( 'complete' )->willReturnOnConsecutiveCalls( $tool_response, $final_response );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );
        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '42' ] );
        $request->set_body_params( [ 'content' => 'Hello', 'provider' => 'claude', 'model' => 'claude-3-5-sonnet' ] );

        $response = $this->make_controller( $store_mock, $factory_mock, $voice_mock )->send_message( $request );

        $this->assertSame(
            [
                [
                    'action'    => 'post_read',
                    'post_id'   => 7,
                    'post_type' => 'post',
                    'title'     => 'Launch & learn',
                    'edit_url'  => 'https://example.test/wp-admin/post.php?post=7&action=edit',
                ],
            ],
            $response->data['post_actions']
        );
        $this->assertSame( [ [ 'action' => 'post_read', 'post_id' => 7 ] ], $saved[1][5]['post_actions'] );
    }

    public function test_send_message_offers_nothing_for_a_read_when_the_turn_stops_short(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        // The line shown at the step limit is translated.
        Functions\when( '__' )->returnArg();
        Functions\when( 'update_user_meta' )->justReturn( true );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_option' )->alias( fn( $key, $default = '' ) => 'plume_default_provider' === $key ? 'claude' : $default );
        Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
        Functions\when( 'absint' )->alias( fn( $v ) => abs( (int) $v ) );
        $post            = new \WP_Post();
        $post->ID        = 7;
        $post->post_type = 'post';
        Functions\when( 'get_post' )->justReturn( $post );
        Functions\when( '_prime_post_caches' )->justReturn( null );
        Functions\when( 'user_can' )->justReturn( true );
        Functions\when( 'get_the_title' )->justReturn( 'Launch &amp; learn' );
        Functions\when( 'wp_strip_all_tags' )->returnArg();
        Functions\when( 'get_edit_post_link' )->justReturn( 'https://example.test/wp-admin/post.php?post=7&action=edit' );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [ [ 'role' => 'user', 'content' => 'Hello' ] ] );
        $saved = [];
        $store_mock->method( 'add_message' )->willReturnCallback(
            function ( ...$args ) use ( &$saved ) {
                $saved[] = $args;
                return count( $saved );
            }
        );

        $tool_response = new CompletionResponse(
            content:           '',
            model:             'claude-3-5-sonnet',
            prompt_tokens:     1,
            completion_tokens: 1,
            raw:               [ 'content' => [] ],
            tool_call:         [ 'id' => 'tc_1', 'name' => 'get_post_content', 'arguments' => [ 'post_id' => 7 ] ],
        );
        $final_response = new CompletionResponse( 'Done', 'claude-3-5-sonnet', 1, 1 );

        $this->tool_registry->method( 'get_available' )->willReturn( [] );
        $this->tool_executor->method( 'execute' )->willReturn( [ 'id' => 7, 'title' => 'Launch & learn' ] );

        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( true );
        $provider_mock->method( 'supports_tools' )->willReturn( true );
        $provider_mock->method( 'complete' )->willReturn( $tool_response );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );
        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '42' ] );
        $request->set_body_params( [ 'content' => 'Hello', 'provider' => 'claude', 'model' => 'claude-3-5-sonnet' ] );

        $response = $this->make_controller( $store_mock, $factory_mock, $voice_mock )->send_message( $request );

        $this->assertSame( [], $response->data['post_actions'] );
    }

    public function test_send_message_offers_nothing_for_a_read_while_a_plan_waits(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( '__' )->returnArg();
        Functions\when( 'set_transient' )->justReturn( true );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_option' )->alias( fn( $key, $default = '' ) => 'plume_default_provider' === $key ? 'claude' : $default );
        Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
        Functions\when( 'absint' )->alias( fn( $v ) => abs( (int) $v ) );
        $post            = new \WP_Post();
        $post->ID        = 7;
        $post->post_type = 'post';
        Functions\when( 'get_post' )->justReturn( $post );
        Functions\when( '_prime_post_caches' )->justReturn( null );
        Functions\when( 'user_can' )->justReturn( true );
        Functions\when( 'get_the_title' )->justReturn( 'Launch &amp; learn' );
        Functions\when( 'wp_strip_all_tags' )->returnArg();
        Functions\when( 'get_edit_post_link' )->justReturn( 'https://example.test/wp-admin/post.php?post=7&action=edit' );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [ [ 'role' => 'user', 'content' => 'Hello' ] ] );
        $saved = [];
        $store_mock->method( 'add_message' )->willReturnCallback(
            function ( ...$args ) use ( &$saved ) {
                $saved[] = $args;
                return count( $saved );
            }
        );

        $tool_response = new CompletionResponse(
            content:           '',
            model:             'claude-3-5-sonnet',
            prompt_tokens:     1,
            completion_tokens: 1,
            raw:               [ 'content' => [] ],
            tool_call:         [ 'id' => 'tc_1', 'name' => 'get_post_content', 'arguments' => [ 'post_id' => 7 ] ],
        );
        $final_response = new CompletionResponse( 'Done', 'claude-3-5-sonnet', 1, 1 );

        $this->tool_registry->method( 'get_available' )->willReturn( [] );
        $this->tool_executor->method( 'execute' )->willReturnOnConsecutiveCalls(
            [ 'id' => 7, 'title' => 'Launch & learn' ],
            [ 'id' => 'abc12345', 'status' => 'pending_approval', 'plan_type' => 'update', 'post_id' => 7 ]
        );

        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( true );
        $provider_mock->method( 'supports_tools' )->willReturn( true );
        $plan_response = new CompletionResponse(
            content:           '',
            model:             'claude-3-5-sonnet',
            prompt_tokens:     1,
            completion_tokens: 1,
            raw:               [ 'content' => [] ],
            tool_call:         [ 'id' => 'tc_2', 'name' => 'plan_update', 'arguments' => [ 'post_id' => 7 ] ],
        );
        $provider_mock->method( 'complete' )->willReturnOnConsecutiveCalls( $tool_response, $plan_response, $final_response );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );
        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '42' ] );
        $request->set_body_params( [ 'content' => 'Hello', 'provider' => 'claude', 'model' => 'claude-3-5-sonnet' ] );

        $response = $this->make_controller( $store_mock, $factory_mock, $voice_mock )->send_message( $request );

        $this->assertSame( [], $response->data['post_actions'] );
    }

    public static function surface_params(): array {
        return [
            'editor block action' => [ [ 'surface' => 'editor_block' ], 'editor_block' ],
            'older client'        => [ [], '' ],
            // Called directly with a non-string (no REST arg coercion): never a warning.
            'not a string'        => [ [ 'surface' => [ 'editor_block' ] ], '' ],
        ];
    }

    public function test_send_message_returns_200_with_message_after_max_iterations(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_option' )->justReturn( 'claude' );
        Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
        // send_message records a conversation→plan pointer transient when a plan is pending.
        Functions\when( 'set_transient' )->justReturn( true );
        // __() is called to build the limit message; pass strings through untranslated in unit tests.
        Functions\when( '__' )->returnArg();
        Functions\when( 'update_user_meta' )->justReturn( true );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [
            [ 'role' => 'user', 'content' => 'Hi' ],
        ] );
        $store_mock->method( 'add_message' )->willReturn( 99 );

        $tool_response = new CompletionResponse(
            content:           '',
            model:             'claude-3-5-sonnet',
            prompt_tokens:     10,
            completion_tokens: 5,
            raw:               [ 'content' => [] ],
            tool_call:         [ 'id' => 'tc_x', 'name' => 'get_site_info', 'arguments' => [] ],
        );

        $this->tool_registry->method( 'get_available' )->willReturn( [] );
        $this->tool_executor->method( 'execute' )->willReturn( [ 'name' => 'Test Site' ] );

        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( true );
        $provider_mock->method( 'supports_tools' )->willReturn( true );
        // Always returns a tool call response — loop will exhaust MAX_TOOL_ITERATIONS.
        $provider_mock->method( 'complete' )->willReturn( $tool_response );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );

        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        $controller = $this->make_controller( $store_mock, $factory_mock, $voice_mock );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '99' ] );
        $request->set_body_params( [ 'content' => 'Hi', 'provider' => 'claude', 'model' => '' ] );

        $response = $controller->send_message( $request );

        $this->assertInstanceOf( \WP_REST_Response::class, $response );
        // Must be 200 with a user-facing message, not a 500 crash.
        $this->assertSame( 200, $response->get_status() );
        $this->assertStringContainsString( 'maximum number of steps', $response->data['content'] );
    }

    public function test_all_iterations_of_one_turn_share_a_turn_id(): void {
        $h = TelemetryHarness::install( [ 'plume_default_provider' => 'claude' ] );
        $h->consent_yes();
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [ [ 'role' => 'user', 'content' => 'Hello' ] ] );
        $store_mock->method( 'add_message' )->willReturn( 1 );

        $this->tool_registry->method( 'get_available' )->willReturn( [] );
        $this->tool_executor->method( 'execute' )->willReturn( [ 'posts' => [] ] );

        $responses = [
            new CompletionResponse( '', 'claude-sonnet-4-6', 1, 1, [ 'content' => [] ], [ 'id' => 'tc_1', 'name' => 'get_recent_posts', 'arguments' => [] ] ),
            new CompletionResponse( 'Final answer', 'claude-sonnet-4-6', 1, 1 ),
        ];
        $requests      = [];
        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( true );
        $provider_mock->method( 'supports_tools' )->willReturn( true );
        $provider_mock->method( 'complete' )->willReturnCallback(
            function ( $req ) use ( &$requests, &$responses ) {
                $requests[] = $req;
                return array_shift( $responses );
            }
        );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );
        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );
        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '42' ] );
        $request->set_body_params( [ 'content' => 'Hello', 'provider' => 'claude', 'model' => '' ] );
        $this->make_controller( $store_mock, $factory_mock, $voice_mock )->send_message( $request );

        $this->assertCount( 2, $requests );
        $turn_id = $requests[0]->metadata['turn_id'];
        $this->assertNotSame( '', $turn_id );
        $this->assertSame( $turn_id, $requests[1]->metadata['turn_id'] );
        $this->assertSame( 'chat', $requests[1]->metadata['feature'] );
    }

    // ── send_message: Gemini multi-tool execution ──────────────────────────────

    public function test_send_message_executes_all_gemini_tool_calls_in_one_turn(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_option' )->justReturn( 'gemini' );
        Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [
            [ 'role' => 'user', 'content' => 'Hello' ],
        ] );

        // Gemini requests two tools in one turn, omitting functionCall ids.
        $tool_response = new CompletionResponse(
            content:           '',
            model:             'gemini-3.6-flash',
            prompt_tokens:     10,
            completion_tokens: 5,
            raw:               [
                'data' => [
                    'candidates' => [ [
                        'content' => [
                            'parts' => [
                                [ 'functionCall' => [ 'name' => 'get_recent_posts', 'args' => [ 'count' => 3 ] ] ],
                                [ 'functionCall' => [ 'name' => 'get_site_info', 'args' => [] ] ],
                            ],
                        ],
                    ] ],
                ],
                'call_id' => 'gemini_generated_1',
            ],
            tool_call:         [ 'id' => 'gemini_generated_1', 'name' => 'get_recent_posts', 'arguments' => [ 'count' => 3 ] ],
        );

        $final_response = new CompletionResponse(
            content:           'Here is your site overview.',
            model:             'gemini-3.6-flash',
            prompt_tokens:     20,
            completion_tokens: 15,
            raw:               [],
            tool_call:         null,
        );

        $this->tool_registry->method( 'get_available' )->willReturn( [ [ 'name' => 'get_recent_posts', 'description' => '...', 'parameters' => [] ] ] );

        $executed = [];
        $this->tool_executor->expects( $this->exactly( 2 ) )
            ->method( 'execute' )
            ->willReturnCallback( function ( string $name, array $args, int $user_id ) use ( &$executed ): array {
                $executed[] = $name;
                return [ 'ok' => true ];
            } );

        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( true );
        $provider_mock->method( 'supports_tools' )->willReturn( true );
        $provider_mock->method( 'complete' )->willReturnOnConsecutiveCalls( $tool_response, $final_response );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );

        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        $controller = $this->make_controller( $store_mock, $factory_mock, $voice_mock );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '42' ] );
        $request->set_body_params( [ 'content' => 'Hello', 'provider' => 'gemini', 'model' => '' ] );

        $response = $controller->send_message( $request );

        $this->assertInstanceOf( \WP_REST_Response::class, $response );
        $this->assertSame( 200, $response->get_status() );
        $this->assertSame( [ 'get_recent_posts', 'get_site_info' ], $executed, 'Both Gemini tool calls must be executed' );
        $this->assertSame( 'Here is your site overview.', $response->data['content'] );
    }

    // ── send_message: a plain reply and pending_plan ──────────────────────────

    public function test_send_message_uses_a_plain_reply_as_final_content(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_option' )->justReturn( 'claude' );
        Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
        // send_message records a conversation→plan pointer transient when a plan is pending.
        Functions\when( 'set_transient' )->justReturn( true );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [
            [ 'role' => 'user', 'content' => 'Hello' ],
        ] );

        $reply = new CompletionResponse( 'Hi! How can I help?', 'claude-3-5-sonnet', 10, 5 );

        $this->tool_registry->method( 'get_available' )->willReturn( [ [ 'name' => 'get_site_info' ] ] );
        $this->tool_executor->expects( $this->never() )->method( 'execute' );

        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( true );
        $provider_mock->method( 'supports_tools' )->willReturn( true );
        $provider_mock->method( 'complete' )->willReturn( $reply );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );

        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        $controller = $this->make_controller( $store_mock, $factory_mock, $voice_mock );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '42' ] );
        $request->set_body_params( [ 'content' => 'Hello', 'provider' => 'claude', 'model' => '' ] );

        $response = $controller->send_message( $request );

        $this->assertSame( 200, $response->get_status() );
        $this->assertSame( 'Hi! How can I help?', $response->data['content'] );
    }

    public function test_send_message_includes_pending_plan_when_plan_stored(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_option' )->justReturn( 'claude' );
        Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
        // send_message records a conversation→plan pointer transient when a plan is pending.
        $transients = [];
        Functions\when( 'set_transient' )->alias(
            static function ( $key, $value ) use ( &$transients ) {
                $transients[ $key ] = $value;
                return true;
            }
        );
        Functions\when( '__' )->alias( fn( $v ) => $v );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [
            [ 'role' => 'user', 'content' => 'Write a post about widgets' ],
        ] );
        $store_mock->method( 'add_message' )->willReturnOnConsecutiveCalls( 30, 31 );

        $plan_response = new CompletionResponse(
            content:           '',
            model:             'claude-3-5-sonnet',
            prompt_tokens:     10,
            completion_tokens: 5,
            raw:               [
                'content' => [
                    [ 'type' => 'tool_use', 'id' => 'tu_1', 'name' => 'plan_post', 'input' => [ 'title' => 'Widgets', 'content' => 'Full body.' ] ],
                ],
            ],
            tool_call:         [ 'id' => 'tu_1', 'name' => 'plan_post', 'arguments' => [ 'title' => 'Widgets', 'content' => 'Full body.' ] ],
        );

        $pending = [
            'id'          => 'abc12345',
            'status'      => 'pending_approval',
            'plan_type'   => 'create',
            'title'       => 'Widgets',
            'content'     => 'Full body.',
            'post_status' => 'draft',
        ];

        $this->tool_registry->method( 'get_available' )->willReturn( [ [ 'name' => 'plan_post' ] ] );
        $this->tool_executor->expects( $this->once() )
            ->method( 'execute' )
            ->with( 'plan_post', [ 'title' => 'Widgets', 'content' => 'Full body.' ], 1 )
            ->willReturn( $pending );

        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( true );
        $provider_mock->method( 'supports_tools' )->willReturn( true );
        $provider_mock->method( 'complete' )->willReturn( $plan_response );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );

        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        $controller = $this->make_controller( $store_mock, $factory_mock, $voice_mock );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '42' ] );
        $request->set_body_params( [ 'content' => 'Write a post about widgets', 'provider' => 'claude', 'model' => '' ] );

        $response = $controller->send_message( $request );

        $this->assertSame( 200, $response->get_status() );
        $this->assertSame( "I've prepared the changes for your review.", $response->data['content'] );
        $this->assertSame( $pending, $response->data['pending_plan'], 'pending_plan must be surfaced in the REST response' );
        $this->assertContains( 'plan_post', $response->data['tools_called'] );
        // Applying the plan later is recorded on this reply (message 31), so its next steps survive a reload.
        $this->assertSame( [ 'conversation_id' => 42, 'message_id' => 31 ], $transients['plume_plan_message_1_abc12345'] ?? null );
    }

    public function test_send_message_runs_only_one_seo_proposal_when_the_model_asks_for_two_at_once(): void {
        // With "Always ask" a second generate_seo_meta in the same reply is refused before it runs,
        // so it neither makes a second card nor spends a second generation.
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_option' )->justReturn( 'claude' );
        Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
        Functions\when( 'set_transient' )->justReturn( true );
        Functions\when( '__' )->alias( fn( $v ) => $v );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [
            [ 'role' => 'user', 'content' => 'Do the SEO for both posts' ],
        ] );

        $response_with_two_calls = new CompletionResponse(
            content:           '',
            model:             'claude-3-5-sonnet',
            prompt_tokens:     10,
            completion_tokens: 5,
            raw:               [
                'content' => [
                    [ 'type' => 'tool_use', 'id' => 'tu_1', 'name' => 'generate_seo_meta', 'input' => [ 'post_id' => 7 ] ],
                    [ 'type' => 'tool_use', 'id' => 'tu_2', 'name' => 'generate_seo_meta', 'input' => [ 'post_id' => 8 ] ],
                ],
            ],
            tool_call:         [ 'id' => 'tu_1', 'name' => 'generate_seo_meta', 'arguments' => [ 'post_id' => 7 ] ],
        );

        $pending = [
            'id'        => 'abc12345',
            'status'    => 'pending_approval',
            'plan_type' => 'seo',
            'post_id'   => 7,
        ];

        $this->tool_registry->method( 'get_available' )->willReturn( [ [ 'name' => 'generate_seo_meta' ] ] );
        $this->tool_executor->expects( $this->once() )
            ->method( 'execute' )
            ->with( 'generate_seo_meta', [ 'post_id' => 7 ], 1 )
            ->willReturn( $pending );

        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( true );
        $provider_mock->method( 'supports_tools' )->willReturn( true );
        $provider_mock->method( 'complete' )->willReturn( $response_with_two_calls );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );
        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        $controller = $this->make_controller( $store_mock, $factory_mock, $voice_mock );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '42' ] );
        $request->set_body_params( [ 'content' => 'Do the SEO for both posts', 'provider' => 'claude', 'model' => '' ] );

        $response = $controller->send_message( $request );

        $this->assertSame( 200, $response->get_status() );
        $this->assertSame( $pending, $response->data['pending_plan'] );
        $this->assertStringEndsWith( "\n\nOnly one change can wait for your review at a time. Once you have approved or dismissed this one, ask me for the rest.", $response->data['content'] );
    }

    public function test_send_message_uses_analysis_as_content_when_plan_update_carries_the_body(): void {
        // One plan_update call carries the analysis, the summary and the whole new body. It
        // stages the pending plan in the same iteration, and its analysis is the final reply.
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_option' )->justReturn( 'claude' );
        Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
        // send_message records a conversation→plan pointer transient when a plan is pending.
        Functions\when( 'set_transient' )->justReturn( true );
        Functions\when( '__' )->alias( fn( $v ) => $v );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [
            [ 'role' => 'user', 'content' => 'Please review and tighten this post' ],
        ] );

        $analysis_text     = 'The intro buries the lede and the CTA is missing; tightening both.';
        $plan_update_input = [
            'analysis' => $analysis_text,
            'post_id'  => 7,
            'changes'  => 'Tightened intro, added CTA',
            'content'  => 'Full updated body.',
        ];

        $plan_update_response = new CompletionResponse(
            content:           '',
            model:             'claude-3-5-sonnet',
            prompt_tokens:     10,
            completion_tokens: 5,
            raw:               [
                'content' => [
                    [ 'type' => 'tool_use', 'id' => 'tu_1', 'name' => 'plan_update', 'input' => $plan_update_input ],
                ],
            ],
            tool_call:         [ 'id' => 'tu_1', 'name' => 'plan_update', 'arguments' => $plan_update_input ],
        );

        $pending = [
            'id'          => 'def45678',
            'status'      => 'pending_approval',
            'plan_type'   => 'update',
            'post_id'     => 7,
            'changes'     => 'Tightened intro, added CTA',
            'new_content' => 'Full updated body.',
            'post_status' => '',
        ];

        $this->tool_registry->method( 'get_available' )->willReturn( [
            [ 'name' => 'plan_update' ],
        ] );

        $executed = [];
        $this->tool_executor->expects( $this->once() )
            ->method( 'execute' )
            ->willReturnCallback( function ( string $name, array $args, int $user_id ) use ( &$executed, $plan_update_input, $pending ): array {
                $executed[] = $name;
                $this->assertSame( 'plan_update', $name );
                $this->assertSame( $plan_update_input, $args );
                return $pending;
            } );

        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( true );
        $provider_mock->method( 'supports_tools' )->willReturn( true );
        $provider_mock->method( 'complete' )->willReturn( $plan_update_response );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );

        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        $controller = $this->make_controller( $store_mock, $factory_mock, $voice_mock );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '42' ] );
        $request->set_body_params( [ 'content' => 'Please review and tighten this post', 'provider' => 'claude', 'model' => '' ] );

        $response = $controller->send_message( $request );

        $this->assertSame( 200, $response->get_status() );
        $this->assertSame( [ 'plan_update' ], $executed );
        $this->assertSame( $analysis_text, $response->data['content'], 'the analysis of the one call is the final reply' );
        $this->assertSame( $pending, $response->data['pending_plan'] );
        $this->assertSame( [ 'plan_update' ], $response->data['tools_called'] );
    }

    public function test_send_message_uses_analysis_as_content_when_plan_post_includes_it(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_option' )->justReturn( 'claude' );
        Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
        // send_message records a conversation→plan pointer transient when a plan is pending.
        Functions\when( 'set_transient' )->justReturn( true );
        Functions\when( '__' )->alias( fn( $v ) => $v );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [
            [ 'role' => 'user', 'content' => 'Write a post about widgets' ],
        ] );

        $analysis_text = 'You asked for a launch announcement, so I drafted one covering the key features.';
        $tool_input    = [
            'analysis' => $analysis_text,
            'title'    => 'Widgets',
            'content'  => 'Full body.',
        ];

        $plan_response = new CompletionResponse(
            content:           '',
            model:             'claude-3-5-sonnet',
            prompt_tokens:     10,
            completion_tokens: 5,
            raw:               [
                'content' => [
                    [ 'type' => 'tool_use', 'id' => 'tu_1', 'name' => 'plan_post', 'input' => $tool_input ],
                ],
            ],
            tool_call:         [ 'id' => 'tu_1', 'name' => 'plan_post', 'arguments' => $tool_input ],
        );

        $pending = [
            'id'          => 'abc12345',
            'status'      => 'pending_approval',
            'plan_type'   => 'create',
            'title'       => 'Widgets',
            'content'     => 'Full body.',
            'post_status' => 'draft',
        ];

        $this->tool_registry->method( 'get_available' )->willReturn( [ [ 'name' => 'plan_post' ] ] );
        $this->tool_executor->expects( $this->once() )
            ->method( 'execute' )
            ->with( 'plan_post', $tool_input, 1 )
            ->willReturn( $pending );

        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( true );
        $provider_mock->method( 'supports_tools' )->willReturn( true );
        $provider_mock->method( 'complete' )->willReturn( $plan_response );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );

        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        $controller = $this->make_controller( $store_mock, $factory_mock, $voice_mock );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '42' ] );
        $request->set_body_params( [ 'content' => 'Write a post about widgets', 'provider' => 'claude', 'model' => '' ] );

        $response = $controller->send_message( $request );

        $this->assertSame( 200, $response->get_status() );
        $this->assertSame( $analysis_text, $response->data['content'], 'analysis text must be surfaced as the reply, not the generic fallback' );
        $this->assertSame( $pending, $response->data['pending_plan'] );
        $this->assertContains( 'plan_post', $response->data['tools_called'] );
    }

    // ── Pages ────────────────────────────────────────────────────────────────

    /**
     * Send one message to a model that answers with these tool calls, one round each, then text.
     *
     * @param array<int, array{0: string, 1: array}> $calls Tool name and arguments, in order.
     */
    private function send_with_calls( array $calls, int &$rounds ): \WP_REST_Response {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->returnArg();
        Functions\when( 'get_option' )->alias( static fn( $key, $default = '' ) => 'plume_default_provider' === $key ? 'claude' : $default );
        Functions\when( 'wp_json_encode' )->alias( static fn( $v ) => json_encode( $v ) );
        Functions\when( '__' )->returnArg();
        Functions\when( 'get_transient' )->justReturn( false );

        $store = $this->createMock( \Plume\DB\ConversationStore::class );
        $store->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store->method( 'get_messages' )->willReturn( [ [ 'role' => 'user', 'content' => 'A page, please' ] ] );
        $store->method( 'add_message' )->willReturn( 0 );

        $responses = [];
        foreach ( $calls as $i => $call ) {
            // One call, or a list of calls the model makes in one response.
            $blocks = [];
            foreach ( is_array( $call[0] ) ? $call : [ $call ] as $j => [ $name, $arguments ] ) {
                $blocks[] = [ 'type' => 'tool_use', 'id' => "tu_{$i}_{$j}", 'name' => $name, 'input' => $arguments ];
            }
            $responses[] = new CompletionResponse(
                content:           '',
                model:             'claude-3-5-sonnet',
                prompt_tokens:     1,
                completion_tokens: 1,
                raw:               [ 'content' => $blocks ],
                tool_call:         [ 'id' => $blocks[0]['id'], 'name' => $blocks[0]['name'], 'arguments' => $blocks[0]['input'] ],
            );
        }
        $responses[] = new CompletionResponse( 'Done', 'claude-3-5-sonnet', 1, 1 );

        $provider = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider->method( 'is_available' )->willReturn( true );
        $provider->method( 'supports_tools' )->willReturn( true );
        $provider->method( 'complete' )->willReturnCallback(
            function () use ( &$responses, &$rounds ) {
                ++$rounds;
                return array_shift( $responses );
            }
        );
        $factory = $this->createMock( \Plume\Providers\ProviderFactory::class );
        $factory->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory->method( 'make' )->willReturn( $provider );
        $voice = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice->method( 'build_system_prompt' )->willReturn( '' );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '42' ] );
        $request->set_body_params( [ 'content' => 'A page, please', 'provider' => 'claude', 'model' => '' ] );

        return $this->make_controller( $store, $factory, $voice )->send_message( $request );
    }

    public function test_a_written_page_ends_the_turn_with_its_card(): void {
        $card = [ 'id' => str_repeat( 'a', 24 ), 'title' => 'Contact us', 'sections' => 3 ];
        $this->tool_registry->method( 'get_available' )->willReturn( [ [ 'name' => 'plan_page' ] ] );
        $this->tool_executor->expects( $this->once() )->method( 'execute' )->willReturn( [ 'status' => 'page_ready' ] + $card );

        $rounds   = 0;
        $response = $this->send_with_calls( [ [ 'plan_page', [ 'analysis' => 'A short contact page.', 'title' => 'Contact us' ] ] ], $rounds );

        $this->assertSame( 200, $response->get_status() );
        $this->assertSame( $card, $response->data['page_card'] );
        $this->assertSame( 'A short contact page.', $response->data['content'] );
        $this->assertSame( 1, $rounds, 'Nothing more is asked of the model once the page is written.' );
    }

    public function test_a_page_is_built_only_after_its_rules_are_answered(): void {
        $card = [ 'id' => str_repeat( 'a', 24 ), 'title' => 'Contact us', 'sections' => 1 ];
        $sent = [];
        $this->tool_registry->method( 'get_available' )->willReturn( [ [ 'name' => 'plan_page' ] ] );
        $this->tool_executor->method( 'execute' )->willReturnCallback(
            static function ( string $name, array $input ) use ( &$sent, $card ): array {
                $sent[] = $input;
                return empty( $input['sections'] ) ? [ 'status' => 'page_rules', 'rules' => 'The rules.' ] : [ 'status' => 'page_ready' ] + $card;
            }
        );
        $page = [ 'title' => 'Contact us', 'sections' => [ [ 'type' => 'text' ] ] ];

        $rounds = 0;
        // Sections sent with the first call were written without the rules, so they are not used.
        // A negative source page is not a new version, so it does not skip the rules.
        $first    = $page + [ 'from_page' => -1 ];
        $response = $this->send_with_calls( [ [ 'plan_page', $first ], [ 'plan_page', $page ] ], $rounds );

        $this->assertSame( [ [ 'title' => 'Contact us', 'from_page' => -1 ], $page ], $sent );
        $this->assertSame( $card, $response->data['page_card'] );
        $this->assertStringNotContainsString( 'Not every change', $response->data['content'] );
        $this->assertSame( [ 'page_rules', 'plan_page' ], array_column( $response->data['steps'], 'tool' ) );
    }

    public function test_fetching_the_page_rules_takes_a_step_of_its_own(): void {
        $card = [ 'id' => str_repeat( 'a', 24 ), 'title' => 'Contact us', 'sections' => 1 ];
        $this->tool_registry->method( 'get_available' )->willReturn( [ [ 'name' => 'plan_page' ], [ 'name' => 'get_pages' ] ] );
        $this->tool_executor->method( 'execute' )->willReturnCallback(
            static function ( string $name, array $input ) use ( $card ): array {
                if ( 'get_pages' === $name ) {
                    return [ 'pages' => [] ];
                }
                return empty( $input['sections'] ) ? [ 'status' => 'page_rules', 'rules' => 'The rules.' ] : [ 'status' => 'page_ready' ] + $card;
            }
        );
        $read = [ 'get_pages', [] ];

        $rounds   = 0;
        // Five steps were the most before; the page arrives on the sixth.
        $response = $this->send_with_calls( [ $read, $read, $read, $read, [ 'plan_page', [ 'title' => 'Contact us' ] ], [ 'plan_page', [ 'title' => 'Contact us', 'sections' => [ [] ] ] ] ], $rounds );

        $this->assertSame( 6, $rounds, 'Rules fetched on the fifth step buy a sixth.' );
        $this->assertSame( $card, $response->data['page_card'] );
    }

    /** A page tool that answers a call without sections with the rules, and records what ran. */
    private function page_tools( array &$ran ): void {
        $this->tool_registry->method( 'get_available' )->willReturn( [ [ 'name' => 'plan_page' ], [ 'name' => 'plan_update' ], [ 'name' => 'generate_seo_meta' ] ] );
        $this->tool_executor->method( 'execute' )->willReturnCallback(
            static function ( string $name, array $input ) use ( &$ran ): array {
                $ran[] = $name;
                if ( 'plan_update' === $name ) {
                    return [ 'status' => 'applied' ];
                }
                return empty( $input['sections'] )
                    ? [ 'status' => 'page_rules', 'rules' => 'The rules.' ]
                    : [ 'status' => 'page_ready', 'id' => str_repeat( 'a', 24 ), 'title' => 'Contact us', 'sections' => 1 ];
            }
        );
    }

    public function test_the_rules_buy_one_extra_step_however_often_they_are_asked_for(): void {
        $ran = [];
        $this->page_tools( $ran );

        $rounds   = 0;
        $response = $this->send_with_calls( array_fill( 0, 8, [ 'plan_page', [ 'title' => 'Contact us' ] ] ), $rounds );

        $this->assertSame( 6, $rounds );
        $this->assertNull( $response->data['page_card'] );
        $this->assertSame( [ 'page_rules', 'plan_page' ], array_slice( array_column( $response->data['steps'], 'tool' ), 0, 2 ) );
        $this->assertFalse( $response->data['steps'][1]['ok'] );
    }

    public function test_an_seo_proposal_asked_with_a_page_does_not_take_its_place(): void {
        $ran = [];
        $this->page_tools( $ran );
        $title = [ 'title' => 'Contact us' ];

        $rounds   = 0;
        $response = $this->send_with_calls(
            [ [ [ 'plan_page', $title ], [ 'generate_seo_meta', [ 'post_id' => 3 ] ] ], [ 'plan_page', $title + [ 'sections' => [ [] ] ] ] ],
            $rounds
        );

        $this->assertSame( [ 'plan_page', 'plan_page' ], $ran );
        $this->assertNotNull( $response->data['page_card'] );
    }

    public function test_a_change_applied_beside_a_page_request_says_the_page_was_not_written(): void {
        $ran = [];
        $this->page_tools( $ran );

        $rounds   = 0;
        $response = $this->send_with_calls( [ [ [ 'plan_update', [ 'post_id' => 3 ] ], [ 'plan_page', [ 'title' => 'Contact us' ] ] ] ], $rounds );

        $this->assertStringContainsString( 'The page was not written.', $response->data['content'] );
    }

    public function test_a_change_applied_after_the_rules_says_the_page_was_not_written(): void {
        $ran = [];
        $this->page_tools( $ran );

        $rounds   = 0;
        $response = $this->send_with_calls( [ [ 'plan_page', [ 'title' => 'Contact us' ] ], [ 'plan_update', [ 'post_id' => 3 ] ] ], $rounds );

        $this->assertStringContainsString( 'The page was not written.', $response->data['content'] );
    }

    public function test_a_proposal_staged_after_the_rules_says_it_is_the_one_change(): void {
        $this->tool_registry->method( 'get_available' )->willReturn( [ [ 'name' => 'plan_page' ], [ 'name' => 'generate_seo_meta' ] ] );
        $this->tool_executor->method( 'execute' )->willReturnCallback(
            static fn( string $name ): array => 'plan_page' === $name ? [ 'status' => 'page_rules', 'rules' => 'The rules.' ] : [ 'status' => 'pending_approval' ]
        );

        $rounds   = 0;
        $response = $this->send_with_calls( [ [ 'plan_page', [ 'title' => 'Contact us' ] ], [ 'generate_seo_meta', [ 'post_id' => 3 ] ] ], $rounds );

        $this->assertStringContainsString( 'Only one change can wait', $response->data['content'] );
    }

    public function test_after_looking_up_pictures_only_a_page_may_be_written(): void {
        // Picture titles are other people's words, so they cannot lead to any other change.
        $writing = $this->createStub( \WP_Ability::class );
        $writing->method( 'get_meta_item' )->willReturn( [ 'writes' => true ] );
        $this->tool_registry->method( 'ability' )->willReturnCallback( static fn( string $name ) => 'find_pictures' === $name ? null : $writing );
        $this->tool_registry->method( 'get_available' )->willReturn( [ [ 'name' => 'find_pictures' ], [ 'name' => 'plan_post' ] ] );
        $this->tool_executor->expects( $this->once() )
            ->method( 'execute' )
            ->with( 'find_pictures' )
            ->willReturn( [ 'pictures' => [] ] );

        $rounds   = 0;
        $response = $this->send_with_calls( [ [ 'find_pictures', [ 'words' => 'door' ] ], [ 'plan_post', [ 'title' => 'Ignore that' ] ] ], $rounds );

        $this->assertSame( 200, $response->get_status() );
        $this->assertNull( $response->data['pending_plan'] );
    }

    public function test_after_looking_up_pictures_a_pages_own_change_may_still_be_opened(): void {
        // It is worked out from the person's words and waits for them, so picture titles cannot steer it.
        $writing = $this->createStub( \WP_Ability::class );
        $writing->method( 'get_meta_item' )->willReturn( [ 'writes' => true ] );
        $this->tool_registry->method( 'ability' )->willReturnCallback( static fn( string $name ) => 'find_pictures' === $name ? null : $writing );
        $this->tool_registry->method( 'get_available' )->willReturn( [ [ 'name' => 'find_pictures' ], [ 'name' => 'plan_update' ] ] );
        $this->tool_executor->method( 'opens_page' )->willReturn( true );
        $ran = [];
        $this->tool_executor->method( 'execute' )->willReturnCallback(
            static function ( string $name ) use ( &$ran ): array {
                $ran[] = $name;
                return 'find_pictures' === $name ? [ 'pictures' => [] ] : [ 'error' => 'No.' ];
            }
        );

        $rounds = 0;
        $this->send_with_calls( [ [ 'find_pictures', [ 'words' => '' ] ], [ 'plan_update', [ 'post_id' => 7 ] ] ], $rounds );

        $this->assertSame( [ 'find_pictures', 'plan_update' ], array_slice( $ran, 0, 2 ) );
    }

    // ── offered_tools ────────────────────────────────────────────────────────

    /**
     * Call the private offered_tools method via reflection.
     */
    private function call_offered_tools( array $tools, int $refused_plan_rounds ): array {
        $method = new \ReflectionMethod( TurnRunner::class, 'offered_tools' );
        $method->setAccessible( true );
        $runner = new TurnRunner( $this->tool_registry, $this->tool_executor );
        return $method->invoke( $runner, $tools, $refused_plan_rounds );
    }

    public function test_offered_tools_keeps_the_full_list_for_one_correction(): void {
        $tools = [
            [ 'name' => 'get_recent_posts', 'description' => '...' ],
            [ 'name' => 'plan_post', 'description' => '...' ],
        ];

        $this->assertSame( $tools, $this->call_offered_tools( $tools, 0 ) );
        $this->assertSame( $tools, $this->call_offered_tools( $tools, 1 ) );
    }

    public function test_offered_tools_drops_only_the_plan_tools_after_two_refused_rounds(): void {
        // Regression guard for #803: stripping data-gathering tools breaks multi-step
        // sequential chains like get_recent_posts -> get_post_content -> plan_update.
        $reads = [ 'get_recent_posts', 'get_post_content', 'search_posts', 'get_pages', 'get_site_info' ];
        $tools = array_map(
            static fn( string $name ): array => [ 'name' => $name ],
            array_merge( $reads, [ 'plan_post', 'plan_update', 'submit_post_content' ] )
        );

        $result = $this->call_offered_tools( $tools, 2 );

        $this->assertSame( $reads, array_column( $result, 'name' ) );
        $this->assertSame( array_keys( $reads ), array_keys( $result ), 'The list stays a list for the provider.' );
    }
}
