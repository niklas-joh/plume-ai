<?php

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Chat;

use Brain\Monkey\Functions;
use Plume\Modules\Chat\ChatRestController;
use Plume\Tools\ToolRegistry;
use Plume\Tools\ToolExecutor;
use Plume\Providers\CompletionRequest;
use Plume\Providers\CompletionResponse;
use Plume\Modules\Chat\ConversationsRestController;
use Plume\Modules\Chat\ChatLookupsRestController;

class ChatRestControllerTest extends ChatControllerTestCase {

    // ── Route registration ─────────────────────────────────────────────────────

    public function test_register_routes_registers_expected_endpoints(): void {
        $registered = [];
        Functions\when( 'register_rest_route' )->alias(
            function( $ns, $route ) use ( &$registered ) {
                $registered[] = $ns . $route;
            }
        );
        Functions\when( 'get_option' )->justReturn( [] );

        ( new ConversationsRestController() )->register_routes();
        ( new ChatRestController( $this->tool_registry, $this->tool_executor ) )->register_routes();
        ( new ChatLookupsRestController() )->register_routes();

        $this->assertContains( 'plume/v1/conversations', $registered );
        $this->assertContains( 'plume/v1/conversations/(?P<id>\\d+)', $registered, 'PATCH /conversations/{id} route must be registered.' );
        $this->assertContains( 'plume/v1/conversations/(?P<id>\\d+)/messages', $registered );
        $this->assertContains( 'plume/v1/conversations/(?P<id>\\d+)/pending-plan', $registered );
        $this->assertContains( 'plume/v1/providers', $registered );
    }

    public function test_send_message_route_accepts_a_coerced_surface_arg(): void {
        $args = [];
        Functions\when( 'register_rest_route' )->alias(
            function( $ns, $route, $options ) use ( &$args ) {
                if ( '/conversations/(?P<id>\\d+)/messages' === $route ) {
                    foreach ( $options as $endpoint ) {
                        if ( \WP_REST_Server::CREATABLE === $endpoint['methods'] ) {
                            $args = $endpoint['args'];
                        }
                    }
                }
            }
        );
        Functions\when( 'get_option' )->justReturn( [] );
        Functions\when( '__' )->returnArg();

        ( new ChatRestController( $this->tool_registry, $this->tool_executor ) )->register_routes();

        $this->assertSame( \Plume\Telemetry\Surface::rest_arg(), $args['surface'] ?? null );
    }

    // ── Permission check ───────────────────────────────────────────────────────
    //
    // check_permission() no longer checks tier or quota — credit enforcement
    // happens entirely on the Worker side. It now collapses to a single
    // current_user_can('edit_posts') check, identical across every tier.
    // user_can_chat()/user_within_quota() were deleted entirely (not left as
    // dead code) to prevent a future regression re-wiring them back in.

    public function test_permission_check_returns_true_for_editors(): void {
        Functions\when( 'current_user_can' )->justReturn( true );
        $controller = new ChatRestController( $this->tool_registry, $this->tool_executor );

        $result = $controller->check_permission();
        $this->assertTrue( $result );
    }

    public function test_permission_check_fails_for_non_editors(): void {
        Functions\when( 'current_user_can' )->justReturn( false );
        Functions\when( '__' )->alias( fn( $s ) => $s );
        $controller = new ChatRestController( $this->tool_registry, $this->tool_executor );

        $result = $controller->check_permission();
        $this->assertInstanceOf( \WP_Error::class, $result );
    }

    public function test_permission_check_error_has_403_status(): void {
        Functions\when( 'current_user_can' )->justReturn( false );
        Functions\when( '__' )->alias( fn( $s ) => $s );
        $controller = new ChatRestController( $this->tool_registry, $this->tool_executor );

        $result = $controller->check_permission();
        $this->assertInstanceOf( \WP_Error::class, $result );
        $this->assertSame( 403, $result->get_error_data()['status'] );
    }

    public function test_permission_check_ignores_tier_entirely(): void {
        Functions\when( 'current_user_can' )->justReturn( true );
        $controller = new ChatRestController( $this->tool_registry, $this->tool_executor );

        foreach ( [ 'free', 'pro_managed', 'pro_byok' ] as $tier ) {
            Functions\when( 'get_option' )->justReturn( $tier );
            $this->assertTrue( $controller->check_permission(), "check_permission() must return true for tier '{$tier}'." );
        }
    }

    public function test_user_can_chat_method_does_not_exist(): void {
        $this->assertFalse(
            method_exists( ChatRestController::class, 'user_can_chat' ),
            'user_can_chat() must be deleted entirely, not left as dead code.'
        );
    }

    public function test_user_within_quota_method_does_not_exist(): void {
        $this->assertFalse(
            method_exists( ChatRestController::class, 'user_within_quota' ),
            'user_within_quota() must be deleted entirely, not left as dead code.'
        );
    }

    // ── Ownership guard ────────────────────────────────────────────────────────

    public function test_send_message_returns_403_when_conversation_not_owned(): void {
        // Arrange: conversation belongs to user 999, but current user is 1.
        Functions\when( '__' )->alias( fn( $s ) => $s );
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_option' )->justReturn( 'claude' );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 999 ] );

        // Use an anonymous subclass to inject the store mock.
        $controller = new class( $this->tool_registry, $this->tool_executor, $store_mock ) extends ChatRestController {
            private \Plume\DB\ConversationStore $store_override;
            public function __construct(
                ToolRegistry $tr,
                ToolExecutor $te,
                \Plume\DB\ConversationStore $store
            ) {
                parent::__construct( $tr, $te );
                $this->store_override = $store;
            }
            protected function make_store(): \Plume\DB\ConversationStore {
                return $this->store_override;
            }
        };

        // Build request.
        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '42' ] );
        $request->set_body_params( [ 'content' => 'Hello', 'provider' => '', 'model' => '' ] );

        $response = $controller->send_message( $request );

        $this->assertInstanceOf( \WP_REST_Response::class, $response );
        $this->assertSame( 403, $response->get_status() );
    }

    public function test_send_message_returns_429_with_retry_after_header_on_rate_limit(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_option' )->justReturn( 'claude' );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [] );

        $this->tool_registry->method( 'get_available' )->willReturn( [] );

        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( true );
        $provider_mock->method( 'supports_tools' )->willReturn( false );
        $provider_mock->method( 'complete' )->willThrowException(
            new \Plume\Providers\ProviderException( 'Rate limit exceeded', 'claude', 429 )
        );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );

        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        $controller = $this->make_controller( $store_mock, $factory_mock, $voice_mock );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '10' ] );
        $request->set_body_params( [ 'content' => 'Hi', 'provider' => 'claude', 'model' => '' ] );

        $response = $controller->send_message( $request );

        $this->assertInstanceOf( \WP_REST_Response::class, $response );
        $this->assertSame( 429, $response->get_status() );
        $headers = $response->get_headers();
        $this->assertArrayHasKey( 'Retry-After', $headers, 'Retry-After header must be present on 429 responses.' );
        $this->assertGreaterThanOrEqual( 0, (int) $headers['Retry-After'], 'Retry-After must be a non-negative number of seconds.' );
        // One rule for the reset moment: the header counts down to UsageTracker::get_reset_at().
        $expected = max( 0, \Plume\Tiers\UsageTracker::get_reset_at()->getTimestamp() - time() );
        $this->assertEqualsWithDelta( $expected, (int) $headers['Retry-After'], 2 );
    }

    /**
     * The post in context, and the surface, reach the voice injector, which is what
     * lets a per-post language override and the Ask Plume wording work (#1588).
     *
     * @dataProvider language_context_params
     * @since NEXT_VERSION
     * @param array<string, mixed> $params           Body params for the request.
     * @param int                  $expected_post    Post ID the injector must be given.
     * @param string               $expected_surface Surface the injector must be given.
     * @param bool                 $can_read         Whether the caller may read that post.
     */
    public function test_send_message_passes_the_post_and_surface_to_the_voice_injector(
        array $params,
        int $expected_post,
        string $expected_surface,
        bool $can_read = true
    ): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_option' )->alias(
            static fn( $key, $default = '' ) => 'plume_default_provider' === $key ? 'claude' : $default
        );
        Functions\when( 'absint' )->alias( fn( $v ) => abs( (int) $v ) );
        Functions\when( 'esc_attr' )->alias( fn( $v ) => $v );
        Functions\when( 'current_user_can' )->justReturn( $can_read );

        $post            = new \WP_Post();
        $post->ID        = 7;
        $post->post_title = 'In context';
        Functions\when( 'get_post' )->justReturn( $post );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [] );
        $store_mock->method( 'add_message' )->willReturn( 1 );

        $this->tool_registry->method( 'get_available' )->willReturn( [] );

        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( true );
        $provider_mock->method( 'supports_tools' )->willReturn( false );
        $provider_mock->method( 'complete' )->willReturn(
            new CompletionResponse( 'Hello.', 'claude-3-5-sonnet', 10, 5 )
        );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );
        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->expects( $this->once() )
            ->method( 'build_system_prompt' )
            ->with( $this->anything(), 1, $expected_post, $expected_surface )
            ->willReturn( '' );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '42' ] );
        $request->set_body_params(
            [ 'content' => 'Hello', 'provider' => 'claude', 'model' => 'claude-3-5-sonnet' ] + $params
        );

        $response = $this->make_controller( $store_mock, $factory_mock, $voice_mock )->send_message( $request );

        $this->assertSame( 200, $response->get_status() );
    }

    /**
     * The chat with a post in context, Ask Plume, which never has one, and a post the
     * caller may not read, whose ID must not reach the language filter either.
     *
     * @return array<string, array{0: array<string, mixed>, 1: int, 2: string, 3: bool}>
     */
    public static function language_context_params(): array {
        return [
            'chat with a post in context' => [ [ 'context_post_id' => 7 ], 7, '', true ],
            'Ask Plume has no post'       => [ [ 'context_post_id' => 7, 'surface' => 'editor_block' ], 0, 'editor_block', true ],
            'a post the caller cannot read is not named' => [ [ 'context_post_id' => 7 ], 0, '', false ],
        ];
    }

    /**
     * A successful turn returns the credit status so Chat and the editor sidebar can
     * refresh the low-credits hint without another request.
     *
     * @since NEXT_VERSION
     */
    public function test_send_message_returns_credit_status_after_logging_the_turn(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_option' )->alias(
            static fn( $key, $default = '' ) => 'plume_default_provider' === $key ? 'claude' : $default
        );
        Functions\when( 'get_user_meta' )->justReturn( '85' );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [] );

        $this->tool_registry->method( 'get_available' )->willReturn( [] );

        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( true );
        $provider_mock->method( 'supports_tools' )->willReturn( false );
        $provider_mock->method( 'complete' )->willReturn(
            new CompletionResponse(
                content:           'Hello.',
                model:             'claude-3-5-sonnet',
                prompt_tokens:     10,
                completion_tokens: 5,
                credits_charged:   2,
            )
        );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );
        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        $controller = $this->make_controller( $store_mock, $factory_mock, $voice_mock );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '10' ] );
        $request->set_body_params( [ 'content' => 'Hi', 'provider' => 'claude', 'model' => '' ] );

        $response = $controller->send_message( $request );

        $this->assertSame( 200, $response->get_status() );
        $status = $response->data['credit_status'];
        $this->assertSame( [ 'percent_used', 'is_low', 'reset_at' ], array_keys( $status ), 'Only the three editor-safe keys.' );
        $this->assertSame( 85, $status['percent_used'] );
        $this->assertTrue( $status['is_low'] );
        $this->assertSame( \Plume\Tiers\UsageTracker::get_reset_at_iso(), $status['reset_at'] );
    }

    /**
     * A failed turn removes the user message it stored, so a retry does not
     * duplicate it and a reload does not show a question with no answer.
     *
     * @since NEXT_VERSION
     */
    public function test_send_message_removes_the_stored_user_message_when_the_provider_fails(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_option' )->justReturn( 'claude' );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [] );
        $store_mock->method( 'add_message' )->willReturn( 77 );
        $store_mock->expects( $this->once() )->method( 'delete_message' )->with( 10, 77 );

        $this->tool_registry->method( 'get_available' )->willReturn( [] );

        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( true );
        $provider_mock->method( 'supports_tools' )->willReturn( false );
        $provider_mock->method( 'complete' )->willThrowException(
            new \Plume\Providers\ProviderException( 'Upstream unavailable', 'claude', 503 )
        );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );
        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        $controller = $this->make_controller( $store_mock, $factory_mock, $voice_mock );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '10' ] );
        $request->set_body_params( [ 'content' => 'Hi', 'provider' => 'claude', 'model' => '' ] );

        $response = $controller->send_message( $request );

        $this->assertSame( 503, $response->get_status() );
    }

    public function test_send_message_maps_provider_403_to_502(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_option' )->justReturn( 'claude' );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [] );

        $this->tool_registry->method( 'get_available' )->willReturn( [] );

        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( true );
        $provider_mock->method( 'supports_tools' )->willReturn( false );
        $provider_mock->method( 'complete' )->willThrowException(
            new \Plume\Providers\ProviderException( 'Forbidden', 'claude', 403 )
        );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );

        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        $controller = $this->make_controller( $store_mock, $factory_mock, $voice_mock );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '11' ] );
        $request->set_body_params( [ 'content' => 'Hi', 'provider' => 'claude', 'model' => '' ] );

        $response = $controller->send_message( $request );

        $this->assertInstanceOf( \WP_REST_Response::class, $response );
        $this->assertSame( 502, $response->get_status(), 'Provider 403 must be masked as 502.' );
        $this->assertSame( 'provider_error', $response->data['code'], 'Falls back to a generic code when the exception carries none.' );
    }

    /**
     * A ProviderException carrying a WP_Error code (as ClaudeProvider now attaches for
     * proxy failures) must surface that code so the client can distinguish a
     * still-registering site from a genuine failure and retry accordingly.
     */
    public function test_send_message_propagates_provider_exception_error_code(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_option' )->justReturn( 'claude' );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [] );

        $this->tool_registry->method( 'get_available' )->willReturn( [] );

        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( true );
        $provider_mock->method( 'supports_tools' )->willReturn( false );
        $provider_mock->method( 'complete' )->willThrowException(
            new \Plume\Providers\ProviderException( 'Reconnecting…', 'claude', 0, [], null, 'auth_failed' )
        );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );

        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        $controller = $this->make_controller( $store_mock, $factory_mock, $voice_mock );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '12' ] );
        $request->set_body_params( [ 'content' => 'Hi', 'provider' => 'claude', 'model' => '' ] );

        $response = $controller->send_message( $request );

        $this->assertInstanceOf( \WP_REST_Response::class, $response );
        $this->assertSame( 'auth_failed', $response->data['code'] );
    }

    // ── Provider unavailability — 503 / 422 branching ─────────────────────────

    /**
     * Helper: extend make_controller() for the unavailability branch.
     *
     * The 503/422 split is decided by the provider slug alone: proxy-capable
     * providers (claude/openai/gemini) get a 503 plus a scheduled registration,
     * Ollama gets a 422 (needs a URL, has no proxy path).
     *
     * @param \Plume\DB\ConversationStore    $store
     * @param \Plume\Providers\ProviderFactory $factory
     * @param \Plume\Voice\VoiceInjector      $voice
     * @return ChatRestController
     */
    private function make_controller_with_tier(
        \Plume\DB\ConversationStore $store,
        \Plume\Providers\ProviderFactory $factory,
        \Plume\Voice\VoiceInjector $voice
    ): ChatRestController {
        return new class(
            $this->tool_registry,
            $this->tool_executor,
            $store,
            $factory,
            $voice
        ) extends ChatRestController {
            private \Plume\DB\ConversationStore $store_override;
            private \Plume\Providers\ProviderFactory $factory_override;
            private \Plume\Voice\VoiceInjector $voice_override;

            public function __construct(
                ToolRegistry $tr,
                ToolExecutor $te,
                \Plume\DB\ConversationStore $store,
                \Plume\Providers\ProviderFactory $factory,
                \Plume\Voice\VoiceInjector $voice
            ) {
                parent::__construct( $tr, $te );
                $this->store_override   = $store;
                $this->factory_override = $factory;
                $this->voice_override   = $voice;
            }
            protected function make_store(): \Plume\DB\ConversationStore {
                return $this->store_override;
            }
            protected function make_provider_factory(): \Plume\Providers\ProviderFactory {
                return $this->factory_override;
            }
            protected function make_voice_injector(): \Plume\Voice\VoiceInjector {
                return $this->voice_override;
            }
        };
    }

    /**
     * A proxy-capable provider that is unavailable must produce a 503.
     */
    public function test_send_message_returns_503_for_proxy_capable_provider_when_unavailable(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( '__' )->alias( fn( $s ) => $s );
        Functions\when( 'has_action' )->justReturn( false );
        Functions\when( 'add_action' )->justReturn( null );
        Functions\when( 'get_option' )->alias(
            function ( $key, $default = false ) {
                if ( \Plume\Core\Connection::OPTION === $key ) {
                    return 'managed';
                }
                if ( 'plume_site_tier' === $key ) {
                    return 'free';
                }
                if ( \Plume\Payments\TierUpdateWebhookController::OPTION_SECRET === $key ) {
                    return ''; // No sync secret — is_site_tier_verified() short-circuits to true.
                }
                return 'claude' === $default ? 'claude' : $default;
            }
        );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [] );
        // The client silently retries this exact request once the site finishes registering —
        // the user turn must not be persisted until a provider is actually available to answer it,
        // otherwise every such retry duplicates the message row.
        $store_mock->expects( $this->never() )->method( 'add_message' );

        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( false );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );

        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        $controller = $this->make_controller_with_tier( $store_mock, $factory_mock, $voice_mock );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '1' ] );
        $request->set_body_params( [ 'content' => 'Hi', 'provider' => 'claude', 'model' => '' ] );

        $response = $controller->send_message( $request );

        $this->assertInstanceOf( \WP_REST_Response::class, $response );
        $this->assertSame( 503, $response->get_status(), 'Proxy-capable providers must produce 503 when unavailable.' );
        $this->assertArrayHasKey( 'message', $response->data );
        $this->assertStringContainsString( 'Connecting this site', $response->data['message'] );
        $this->assertSame( 'not_registered', $response->data['code'], 'Client needs a stable code to distinguish this from a genuine failure and retry.' );
    }

    /**
     * The re-registration shutdown hook must be scheduled exactly once when a
     * proxy-capable provider is unavailable.
     */
    public function test_send_message_schedules_registration_on_shutdown_for_proxy_capable_provider(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( '__' )->alias( fn( $s ) => $s );
        // has_action returns false — hook has not been registered yet this request.
        Functions\when( 'has_action' )->justReturn( false );
        Functions\when( 'get_option' )->alias(
            function ( $key, $default = false ) {
                if ( 'plume_site_tier' === $key ) {
                    return 'free';
                }
                if ( \Plume\Payments\TierUpdateWebhookController::OPTION_SECRET === $key ) {
                    return '';
                }
                return 'claude' === $default ? 'claude' : $default;
            }
        );

        $add_action_calls = 0;
        Functions\when( 'add_action' )->alias(
            function ( $hook, $callback ) use ( &$add_action_calls ) {
                if ( 'shutdown' === $hook ) {
                    ++$add_action_calls;
                }
            }
        );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [] );

        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( false );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );

        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        $controller = $this->make_controller_with_tier( $store_mock, $factory_mock, $voice_mock );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '1' ] );
        $request->set_body_params( [ 'content' => 'Hi', 'provider' => 'claude', 'model' => '' ] );

        $controller->send_message( $request );

        $this->assertSame( 1, $add_action_calls, 'Shutdown hook must be registered exactly once.' );
    }

    /**
     * A proxy-capable provider that is unavailable AND has a permanent
     * site-verification failure on record must produce a 422 with code
     * 'site_unreachable' instead of the generic 503 'not_registered' — 503
     * conventionally implies "temporary, retry later", the opposite of what
     * a permanent failure represents.
     */
    public function test_send_message_returns_422_site_unreachable_when_permanent_failure_stored(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( '__' )->alias( fn( $s ) => $s );
        Functions\when( 'has_action' )->justReturn( false );
        Functions\when( 'add_action' )->justReturn( null );
        Functions\when( 'get_option' )->alias(
            function ( $key, $default = false ) {
                if ( \Plume\Core\Connection::OPTION === $key ) {
                    return 'managed';
                }
                if ( 'plume_site_tier' === $key ) {
                    return 'free';
                }
                if ( \Plume\Payments\TierUpdateWebhookController::OPTION_SECRET === $key ) {
                    return ''; // No sync secret — is_site_tier_verified() short-circuits to true.
                }
                if ( \Plume\Proxy\SiteRegistration::OPTION_PERMANENT_FAILURE === $key ) {
                    return [
                        'reason'  => 'network_error',
                        'message' => 'Could not reach this site from the internet.',
                    ];
                }
                return 'claude' === $default ? 'claude' : $default;
            }
        );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [] );
        $store_mock->expects( $this->never() )->method( 'add_message' );

        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( false );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );

        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        $controller = $this->make_controller_with_tier( $store_mock, $factory_mock, $voice_mock );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '1' ] );
        $request->set_body_params( [ 'content' => 'Hi', 'provider' => 'claude', 'model' => '' ] );

        $response = $controller->send_message( $request );

        $this->assertInstanceOf( \WP_REST_Response::class, $response );
        $this->assertSame( 422, $response->get_status(), 'A permanent verification failure must produce 422, not 503.' );
        $this->assertSame( 'site_unreachable', $response->data['code'] );
        $this->assertSame( 'Could not reach this site from the internet.', $response->data['message'] );
    }

    /**
     * Ollama has no proxy path, so an unavailable Ollama provider must receive
     * 422 (configure a URL), not 503.
     */
    public function test_send_message_returns_422_for_ollama_when_provider_unavailable(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( '__' )->alias( fn( $s ) => $s );
        Functions\when( 'get_option' )->alias( fn( $key, $default = false ) => $default );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [] );
        $store_mock->expects( $this->never() )->method( 'add_message' );

        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( false );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );

        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        $controller = $this->make_controller_with_tier( $store_mock, $factory_mock, $voice_mock );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '1' ] );
        $request->set_body_params( [ 'content' => 'Hi', 'provider' => 'ollama', 'model' => '' ] );

        $response = $controller->send_message( $request );

        $this->assertInstanceOf( \WP_REST_Response::class, $response );
        $this->assertSame( 422, $response->get_status(), 'Ollama must receive 422 (missing URL/key), not 503.' );
    }

    // ── context_post_id system-prompt injection ───────────────────────────────

    /**
     * @covers \Plume\Modules\Chat\ChatRestController::send_message
     */
    public function test_send_message_augments_system_prompt_with_post_title_when_authorised(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_option' )->justReturn( 'claude' );
        Functions\when( '__' )->alias( fn( $s ) => $s );
        Functions\when( 'absint' )->alias( fn( $v ) => abs( (int) $v ) );
        Functions\when( 'esc_attr' )->alias( fn( $v ) => $v );

        $post           = new \WP_Post();
        $post->ID       = 5;
        $post->post_title = 'My Test Post';
        Functions\when( 'get_post' )->justReturn( $post );
        Functions\when( 'current_user_can' )->justReturn( true );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [] );

        $this->tool_registry->method( 'get_available' )->willReturn( [] );

        $captured_system = null;
        $provider_mock   = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( true );
        $provider_mock->method( 'supports_tools' )->willReturn( false );
        $provider_mock->method( 'complete' )->willReturnCallback(
            function ( $req ) use ( &$captured_system ) {
                $captured_system = $req->system;
                return new CompletionResponse(
                    content:           'done',
                    model:             'claude',
                    prompt_tokens:     1,
                    completion_tokens: 1,
                );
            }
        );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );

        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        $controller = $this->make_controller( $store_mock, $factory_mock, $voice_mock );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '10' ] );
        $request->set_body_params( [ 'content' => 'Finish it', 'provider' => 'claude', 'model' => '', 'context_post_id' => '5' ] );

        $controller->send_message( $request );

        $this->assertNotNull( $captured_system );
        $this->assertStringContainsString( 'My Test Post', $captured_system );
        $this->assertStringContainsString( '5', $captured_system );
        $this->assertStringContainsString( 'MUST call get_post_content', $captured_system );
        $this->assertStringContainsString( 'post_id=5', $captured_system );
    }

    /**
     * @covers \Plume\Modules\Chat\ChatRestController::send_message
     */
    public function test_send_message_does_not_augment_system_prompt_when_user_lacks_read_post(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_option' )->justReturn( 'claude' );
        Functions\when( '__' )->alias( fn( $s ) => $s );
        Functions\when( 'absint' )->alias( fn( $v ) => abs( (int) $v ) );

        $post           = new \WP_Post();
        $post->ID       = 5;
        $post->post_title = 'Private Post';
        Functions\when( 'get_post' )->justReturn( $post );
        // User lacks read_post capability — prompt must not be augmented.
        Functions\when( 'current_user_can' )->justReturn( false );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [] );

        $this->tool_registry->method( 'get_available' )->willReturn( [] );

        $captured_system = null;
        $provider_mock   = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( true );
        $provider_mock->method( 'supports_tools' )->willReturn( false );
        $provider_mock->method( 'complete' )->willReturnCallback(
            function ( $req ) use ( &$captured_system ) {
                $captured_system = $req->system;
                return new CompletionResponse(
                    content:           'done',
                    model:             'claude',
                    prompt_tokens:     1,
                    completion_tokens: 1,
                );
            }
        );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );

        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        $controller = $this->make_controller( $store_mock, $factory_mock, $voice_mock );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '10' ] );
        $request->set_body_params( [ 'content' => 'Finish it', 'provider' => 'claude', 'model' => '', 'context_post_id' => '5' ] );

        $controller->send_message( $request );

        // System prompt must not contain post title — no privilege escalation.
        $this->assertStringNotContainsString( 'Private Post', $captured_system ?? '' );
    }

    // ── system prompt and site brief ─────────────────────────────────────────

    private const EDITOR_BLOCK_INSTRUCTION = 'You are a text editor inside the WordPress block editor. You only change the text the user gives you. You have no tools and no access to posts, images or settings: never ask which post it is, never mention post IDs, tools or images, and never act as a chat assistant.';

    /**
     * Send one message through a controller whose site_brief() is overridden.
     *
     * The injector double writes the arguments it was given into its return value, so
     * the whole system string can be compared character for character.
     *
     * @since NEXT_VERSION
     * @param array<string, mixed> $params         Body params added to the request.
     * @param bool                 $supports_tools What the provider double reports.
     * @param array<int, mixed>    $log            Receives the injector and site brief calls, in order.
     * @return string System string sent to the provider.
     */
    private function system_sent( array $params, bool $supports_tools, array &$log ): string {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_option' )->justReturn( 'claude' );
        Functions\when( '__' )->alias( fn( $s ) => $s );
        Functions\when( 'absint' )->alias( fn( $v ) => abs( (int) $v ) );
        Functions\when( 'esc_attr' )->alias( fn( $v ) => $v );
        Functions\when( 'current_user_can' )->justReturn( true );

        $post             = new \WP_Post();
        $post->ID         = 5;
        $post->post_title = 'My Test Post';
        Functions\when( 'get_post' )->justReturn( $post );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [] );

        $this->tool_registry->method( 'get_available' )->willReturn( [] );

        $system        = null;
        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( true );
        $provider_mock->method( 'supports_tools' )->willReturn( $supports_tools );
        $provider_mock->method( 'complete' )->willReturnCallback(
            function ( $req ) use ( &$system ) {
                $system = $req->system;
                return new CompletionResponse( 'done', 'claude', 1, 1 );
            }
        );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );
        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturnCallback(
            function ( string $instruction, int $user_id, int $post_id, string $surface ) use ( &$log ): string {
                $log[] = 'build_system_prompt';
                return sprintf( 'VOICE(%d,%d,%s)', $user_id, $post_id, $surface )
                    . ( '' !== $instruction ? "\n\n" . $instruction : '' );
            }
        );

        $controller = new class(
            $this->tool_registry,
            $this->tool_executor,
            $store_mock,
            $factory_mock,
            $voice_mock,
            $log
        ) extends ChatRestController {
            /** @var array<int, mixed> */
            private array $log;

            public function __construct(
                ToolRegistry $tr,
                ToolExecutor $te,
                private \Plume\DB\ConversationStore $store_override,
                private \Plume\Providers\ProviderFactory $factory_override,
                private \Plume\Voice\VoiceInjector $voice_override,
                array &$log
            ) {
                parent::__construct( $tr, $te );
                $this->log = &$log;
            }
            protected function make_store(): \Plume\DB\ConversationStore {
                return $this->store_override;
            }
            protected function make_provider_factory(): \Plume\Providers\ProviderFactory {
                return $this->factory_override;
            }
            protected function make_voice_injector(): \Plume\Voice\VoiceInjector {
                return $this->voice_override;
            }
            protected function site_brief( bool $tools_offered ): string {
                $this->log[] = [ 'site_brief', $tools_offered ];
                return 'SITE BRIEF';
            }
        };

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '10' ] );
        $request->set_body_params( [ 'content' => 'Hello', 'provider' => 'claude', 'model' => '' ] + $params );

        $this->assertSame( 200, $controller->send_message( $request )->get_status() );
        $this->assertNotNull( $system );

        return $system;
    }

    /**
     * @since NEXT_VERSION
     */
    public function test_send_message_asks_an_overridden_site_brief_once_after_the_voice_prompt(): void {
        $log    = [];
        $system = $this->system_sent( [], true, $log );

        $this->assertSame( [ 'build_system_prompt', [ 'site_brief', true ] ], $log );
        $this->assertStringContainsString( 'SITE BRIEF', $system );
    }

    /**
     * @since NEXT_VERSION
     */
    public function test_send_message_does_not_ask_for_the_site_brief_on_editor_block(): void {
        $log    = [];
        $system = $this->system_sent( [ 'surface' => 'editor_block' ], true, $log );

        $this->assertSame( [ 'build_system_prompt' ], $log );
        $this->assertStringNotContainsString( 'SITE BRIEF', $system );
    }

    /**
     * @since NEXT_VERSION
     */
    public function test_send_message_sends_the_whole_chat_system_prompt_with_brief_and_context_post(): void {
        $log    = [];
        $system = $this->system_sent( [ 'context_post_id' => '5' ], false, $log );

        $this->assertSame(
            "VOICE(1,5,)\n\nSITE BRIEF\n\nCurrent context: You are working on a WordPress post titled 'My Test Post' (ID: 5). You MUST call get_post_content with post_id=5 to retrieve the full content before answering any question about this post's body, text, or details beyond its title.",
            $system
        );
    }

    /**
     * @since NEXT_VERSION
     */
    public function test_send_message_sends_the_whole_editor_block_system_prompt(): void {
        $log    = [];
        $system = $this->system_sent( [ 'surface' => 'editor_block', 'context_post_id' => '5' ], false, $log );

        $this->assertSame( "VOICE(1,0,editor_block)\n\n" . self::EDITOR_BLOCK_INSTRUCTION, $system );
    }

    public function test_send_message_returns_the_wp_error_code_for_a_network_failure(): void {
        // S11: own-key network failures now carry the WP HTTP API code instead of
        // falling back to the generic provider_error.
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_option' )->justReturn( 'claude' );
        Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
        Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
        Functions\when( 'wp_remote_post' )->justReturn( new \WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' ) );
        Functions\when( '__' )->returnArg();
        Functions\when( 'esc_html__' )->returnArg();

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [] );
        $this->tool_registry->method( 'get_available' )->willReturn( [] );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );
        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( new \Plume\Providers\ClaudeProvider( 'sk-ant-test' ) );
        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '12' ] );
        $request->set_body_params( [ 'content' => 'Hi', 'provider' => 'claude', 'model' => '' ] );
        $response = $this->make_controller( $store_mock, $factory_mock, $voice_mock )->send_message( $request );

        $this->assertInstanceOf( \WP_REST_Response::class, $response );
        $this->assertSame( 'http_request_failed', $response->data['code'] );
    }

    // ── Credit logging ────────────────────────────────────────────────────────

    public function test_send_message_logs_credits_once_after_loop(): void {
        // Verifies the single UsageTracker::log_usage() call added after the while loop.
        // A two-iteration exchange (tool call → final answer) must produce exactly one
        // DB write for credits, reflecting the SUM of every iteration's credits_charged —
        // every successful Worker call this turn is billed on its own usage (#927), so
        // the local dashboard-mirror counter must match the real total, not just the
        // final call's amount.
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_option' )->alias( fn( $key, $default = '' ) => match ( $key ) {
            'plume_default_provider' => 'claude',
            default                  => $default,
        } );
        Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [
            [ 'role' => 'user', 'content' => 'Hello' ],
        ] );

        // Iteration 1: tool call (3 credits from Worker, but ProxyClient skips logging).
        $tool_response = new CompletionResponse(
            content:           '',
            model:             'claude-3-5-sonnet',
            prompt_tokens:     10,
            completion_tokens: 5,
            raw:               [ 'content' => [] ],
            tool_call:         [ 'id' => 'tc_1', 'name' => 'get_recent_posts', 'arguments' => [ 'count' => 3 ] ],
            credits_charged:   3,
        );

        // Iteration 2: final answer (3 more credits — controller logs this value once).
        $final_response = new CompletionResponse(
            content:           'Final answer',
            model:             'claude-3-5-sonnet',
            prompt_tokens:     20,
            completion_tokens: 15,
            credits_charged:   3,
        );

        $this->tool_registry->method( 'get_available' )->willReturn( [] );
        $this->tool_executor->method( 'execute' )->willReturn( [ 'posts' => [] ] );

        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( true );
        $provider_mock->method( 'supports_tools' )->willReturn( true );
        $provider_mock->method( 'complete' )->willReturnOnConsecutiveCalls( $tool_response, $final_response );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );

        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        // Use a Mockery $wpdb to assert exactly one DB write for credits and capture the value.
        global $wpdb;
        $original_wpdb       = $wpdb;
        $captured_credits    = null;
        $wpdb                = \Mockery::mock( 'wpdb' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
        $wpdb->usermeta      = 'wp_usermeta';
        $wpdb->rows_affected = 1;
        // Capture the first prepared argument (the credit amount) so the test pins the
        // actual value written, not merely that a single query was issued.
        $wpdb->shouldReceive( 'prepare' )->once()->andReturnUsing(
            function ( $sql, $credits ) use ( &$captured_credits ) {
                $captured_credits = $credits;
                return $sql;
            }
        );
        $wpdb->shouldReceive( 'query' )->once()->andReturn( 1 );

        $controller = $this->make_controller( $store_mock, $factory_mock, $voice_mock );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '42' ] );
        $request->set_body_params( [ 'content' => 'Hello', 'provider' => 'claude', 'model' => '' ] );

        $response = $controller->send_message( $request );

        $wpdb = $original_wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

        $this->assertSame( 200, $response->get_status() );
        $this->assertSame( 6, $response->data['credits'], 'credits field must reflect the sum of every iteration\'s credits_charged (3 + 3).' );
        $this->assertSame( 6, $captured_credits, 'log_usage must write the summed total (6) to usermeta, not just the final iteration\'s 3.' );
    }

    public function test_send_message_logs_sum_of_all_iteration_credits_when_amounts_differ(): void {
        // Locks down the accounting rule (relates to #880, revised for #927): every
        // successful iteration is billed by the Worker on its own usage, so when
        // intermediate and final iterations charge different amounts, the controller
        // must log their SUM once — never just the final value, the intermediate
        // value alone, or 0.
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_option' )->alias( fn( $key, $default = '' ) => match ( $key ) {
            'plume_default_provider' => 'claude',
            default                  => $default,
        } );
        Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [
            [ 'role' => 'user', 'content' => 'Hello' ],
        ] );

        // Iteration 1: tool call charging 3 credits — ProxyClient skips logging for chat.
        $tool_response = new CompletionResponse(
            content:           '',
            model:             'claude-3-5-sonnet',
            prompt_tokens:     10,
            completion_tokens: 5,
            raw:               [ 'content' => [] ],
            tool_call:         [ 'id' => 'tc_1', 'name' => 'get_recent_posts', 'arguments' => [ 'count' => 3 ] ],
            credits_charged:   3,
        );

        // Iteration 2: final answer charging a DIFFERENT amount (7) — the two amounts sum to 10.
        $final_response = new CompletionResponse(
            content:           'Final answer',
            model:             'claude-3-5-sonnet',
            prompt_tokens:     20,
            completion_tokens: 15,
            credits_charged:   7,
        );

        $this->tool_registry->method( 'get_available' )->willReturn( [] );
        $this->tool_executor->method( 'execute' )->willReturn( [ 'posts' => [] ] );

        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( true );
        $provider_mock->method( 'supports_tools' )->willReturn( true );
        $provider_mock->method( 'complete' )->willReturnOnConsecutiveCalls( $tool_response, $final_response );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );

        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        global $wpdb;
        $original_wpdb       = $wpdb;
        $wpdb                = \Mockery::mock( 'wpdb' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
        $wpdb->usermeta      = 'wp_usermeta';
        $wpdb->rows_affected = 1;
        $logged_credits      = null;
        $wpdb->shouldReceive( 'prepare' )->once()->andReturnUsing(
            function ( $sql, $credits = null ) use ( &$logged_credits ) {
                $logged_credits = $credits;
                return $sql;
            }
        );
        $wpdb->shouldReceive( 'query' )->once()->andReturn( 1 );

        $controller = $this->make_controller( $store_mock, $factory_mock, $voice_mock );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '42' ] );
        $request->set_body_params( [ 'content' => 'Hello', 'provider' => 'claude', 'model' => '' ] );

        $response = $controller->send_message( $request );

        $wpdb = $original_wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

        $this->assertSame( 200, $response->get_status() );
        $this->assertSame( 10, $response->data['credits'], 'credits field must reflect the sum of all iterations (3 + 7), not just the final 7.' );
        $this->assertSame( 10, $logged_credits, 'usermeta must record the summed total (10), not just the final iteration (7), the intermediate alone (3), or 0.' );
    }

    public function test_send_message_sums_credits_across_three_or_more_iterations(): void {
        // Extends the two-iteration coverage above to three, confirming the accumulator
        // isn't accidentally limited to a single addition.
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_option' )->alias( fn( $key, $default = '' ) => match ( $key ) {
            'plume_default_provider' => 'claude',
            default                  => $default,
        } );
        Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [
            [ 'role' => 'user', 'content' => 'Hello' ],
        ] );

        $response_1 = new CompletionResponse(
            content:           '',
            model:             'claude-3-5-sonnet',
            prompt_tokens:     10,
            completion_tokens: 5,
            raw:               [ 'content' => [] ],
            tool_call:         [ 'id' => 'tc_1', 'name' => 'get_recent_posts', 'arguments' => [ 'count' => 3 ] ],
            credits_charged:   2,
        );
        $response_2 = new CompletionResponse(
            content:           '',
            model:             'claude-3-5-sonnet',
            prompt_tokens:     15,
            completion_tokens: 8,
            raw:               [ 'content' => [] ],
            tool_call:         [ 'id' => 'tc_2', 'name' => 'get_post_content', 'arguments' => [ 'post_id' => 1 ] ],
            credits_charged:   4,
        );
        $final_response = new CompletionResponse(
            content:           'Final answer',
            model:             'claude-3-5-sonnet',
            prompt_tokens:     20,
            completion_tokens: 15,
            credits_charged:   1,
        );

        $this->tool_registry->method( 'get_available' )->willReturn( [] );
        $this->tool_executor->method( 'execute' )->willReturn( [ 'posts' => [] ] );

        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( true );
        $provider_mock->method( 'supports_tools' )->willReturn( true );
        $provider_mock->method( 'complete' )->willReturnOnConsecutiveCalls( $response_1, $response_2, $final_response );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );

        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        global $wpdb;
        $original_wpdb       = $wpdb;
        $logged_credits      = null;
        $wpdb                = \Mockery::mock( 'wpdb' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
        $wpdb->usermeta      = 'wp_usermeta';
        $wpdb->rows_affected = 1;
        $wpdb->shouldReceive( 'prepare' )->once()->andReturnUsing(
            function ( $sql, $credits = null ) use ( &$logged_credits ) {
                $logged_credits = $credits;
                return $sql;
            }
        );
        $wpdb->shouldReceive( 'query' )->once()->andReturn( 1 );

        $controller = $this->make_controller( $store_mock, $factory_mock, $voice_mock );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '42' ] );
        $request->set_body_params( [ 'content' => 'Hello', 'provider' => 'claude', 'model' => '' ] );

        $response = $controller->send_message( $request );

        $wpdb = $original_wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

        $this->assertSame( 200, $response->get_status() );
        $this->assertSame( 7, $response->data['credits'], '2 + 4 + 1 across three iterations, not just the final 1.' );
        $this->assertSame( 7, $logged_credits );
    }

    public function test_send_message_sums_credits_across_all_iterations_when_max_iterations_exhausted(): void {
        // The MAX_TOOL_ITERATIONS-exhaustion fallback (loop never gets a clean exit) still
        // must not lose any iteration's billed credits — each of the 5 forced Worker calls
        // was already billed individually, so the accumulator must include all of them,
        // not just the last one reused for the fallback message.
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_option' )->alias( fn( $key, $default = '' ) => match ( $key ) {
            'plume_default_provider' => 'claude',
            default                  => $default,
        } );
        Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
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
            credits_charged:   2,
        );

        $this->tool_registry->method( 'get_available' )->willReturn( [] );
        $this->tool_executor->method( 'execute' )->willReturn( [ 'name' => 'Test Site' ] );

        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( true );
        $provider_mock->method( 'supports_tools' )->willReturn( true );
        // Always returns a (billed) tool-call response — loop exhausts MAX_TOOL_ITERATIONS (5).
        $provider_mock->method( 'complete' )->willReturn( $tool_response );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );

        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        global $wpdb;
        $original_wpdb       = $wpdb;
        $logged_credits      = null;
        $wpdb                = \Mockery::mock( 'wpdb' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
        $wpdb->usermeta      = 'wp_usermeta';
        $wpdb->rows_affected = 1;
        $wpdb->shouldReceive( 'prepare' )->once()->andReturnUsing(
            function ( $sql, $credits = null ) use ( &$logged_credits ) {
                $logged_credits = $credits;
                return $sql;
            }
        );
        $wpdb->shouldReceive( 'query' )->once()->andReturn( 1 );

        $controller = $this->make_controller( $store_mock, $factory_mock, $voice_mock );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '99' ] );
        $request->set_body_params( [ 'content' => 'Hi', 'provider' => 'claude', 'model' => '' ] );

        $response = $controller->send_message( $request );

        $wpdb = $original_wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

        $this->assertSame( 200, $response->get_status() );
        $this->assertStringContainsString( 'maximum number of steps', $response->data['content'] );
        // 5 iterations (MAX_TOOL_ITERATIONS) x 2 credits each = 10, not just the last call's 2.
        $this->assertSame( 10, $response->data['credits'] );
        $this->assertSame( 10, $logged_credits );
    }

    public function test_send_message_finishes_gracefully_when_rate_limit_hit_mid_loop_after_prior_success(): void {
        // #927 design decision: a Worker 429 (monthly credit quota exhausted) mid-loop,
        // after at least one earlier iteration already succeeded, must not surface as a
        // hard error — the turn finishes gracefully with what was already done, and the
        // already-billed partial total is still logged (not silently dropped).
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_option' )->alias( fn( $key, $default = '' ) => match ( $key ) {
            'plume_default_provider' => 'claude',
            default                  => $default,
        } );
        Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
        Functions\when( '__' )->returnArg();

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [
            [ 'role' => 'user', 'content' => 'Hello' ],
        ] );

        // Iteration 1 succeeds and is billed 3 credits.
        $tool_response = new CompletionResponse(
            content:           '',
            model:             'claude-3-5-sonnet',
            prompt_tokens:     10,
            completion_tokens: 5,
            raw:               [ 'content' => [] ],
            tool_call:         [ 'id' => 'tc_1', 'name' => 'get_recent_posts', 'arguments' => [ 'count' => 3 ] ],
            credits_charged:   3,
        );

        $this->tool_registry->method( 'get_available' )->willReturn( [] );
        $this->tool_executor->method( 'execute' )->willReturn( [ 'posts' => [] ] );

        // Iteration 2 hits the Worker's exhausted quota — propagates as a ProviderException
        // carrying ProxyClient's 'rate_limit_exceeded' code (complete()'s CompletionResponse
        // return type means this can never come back as is_wp_error() instead).
        $call_count    = 0;
        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( true );
        $provider_mock->method( 'supports_tools' )->willReturn( true );
        $provider_mock->method( 'complete' )->willReturnCallback(
            function () use ( &$call_count, $tool_response ) {
                ++$call_count;
                if ( 1 === $call_count ) {
                    return $tool_response;
                }
                throw new \Plume\Providers\ProviderException(
                    'Monthly usage limit reached.',
                    'claude',
                    0,
                    [],
                    null,
                    'rate_limit_exceeded'
                );
            }
        );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );

        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        global $wpdb;
        $original_wpdb       = $wpdb;
        $logged_credits      = null;
        $wpdb                = \Mockery::mock( 'wpdb' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
        $wpdb->usermeta      = 'wp_usermeta';
        $wpdb->rows_affected = 1;
        $wpdb->shouldReceive( 'prepare' )->once()->andReturnUsing(
            function ( $sql, $credits = null ) use ( &$logged_credits ) {
                $logged_credits = $credits;
                return $sql;
            }
        );
        $wpdb->shouldReceive( 'query' )->once()->andReturn( 1 );

        $controller = $this->make_controller( $store_mock, $factory_mock, $voice_mock );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '42' ] );
        $request->set_body_params( [ 'content' => 'Hello', 'provider' => 'claude', 'model' => '' ] );

        $response = $controller->send_message( $request );

        $wpdb = $original_wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

        // Normal 200 with a graceful message, not a 502.
        $this->assertSame( 200, $response->get_status() );
        $this->assertStringContainsString( "usage limit", $response->data['content'] );
        // Only iteration 1's already-billed 3 credits — no charge for the rejected iteration 2.
        $this->assertSame( 3, $response->data['credits'] );
        $this->assertSame( 3, $logged_credits, 'the partial-turn total must still be logged, not dropped, on the graceful mid-loop exit.' );
    }

    public function test_send_message_returns_hard_error_when_rate_limit_hit_on_first_iteration(): void {
        // With no prior progress this turn, there is nothing to gracefully finish with —
        // the existing hard-error behavior (mapped through the outer ProviderException
        // catch block, unchanged by #927) is still correct.
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'get_option' )->justReturn( 'claude' );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [] );

        $this->tool_registry->method( 'get_available' )->willReturn( [] );

        $provider_mock = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider_mock->method( 'is_available' )->willReturn( true );
        $provider_mock->method( 'supports_tools' )->willReturn( false );
        $provider_mock->method( 'complete' )->willThrowException(
            new \Plume\Providers\ProviderException(
                'Monthly usage limit reached.',
                'claude',
                0,
                [],
                null,
                'rate_limit_exceeded'
            )
        );

        $factory_mock = $this->createMock( \Plume\Providers\ProviderFactory::class );

        $factory_mock->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory_mock->method( 'make' )->willReturn( $provider_mock );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );

        $controller = $this->make_controller( $store_mock, $factory_mock, $voice_mock );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '12' ] );
        $request->set_body_params( [ 'content' => 'Hi', 'provider' => 'claude', 'model' => '' ] );

        $response = $controller->send_message( $request );

        $this->assertInstanceOf( \WP_REST_Response::class, $response );
        $this->assertSame( 502, $response->get_status() );
        $this->assertSame( 'rate_limit_exceeded', $response->data['code'] );
    }

    /**
     * Build a request/store/provider scenario for send_message() and return the response.
     *
     * @param \Plume\Providers\ProviderFactory $factory Factory (mock or real).
     * @param \Plume\DB\ConversationStore      $store   Store mock.
     * @param string                           $provider Requested provider slug.
     * @param string                           $model   Requested model.
     */
    private function send_with( \Plume\Providers\ProviderFactory $factory, \Plume\DB\ConversationStore $store, string $provider, string $model ): \WP_REST_Response {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
        Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );

        $voice_mock = $this->createMock( \Plume\Voice\VoiceInjector::class );
        $voice_mock->method( 'build_system_prompt' )->willReturn( '' );
        $this->tool_registry->method( 'get_available' )->willReturn( [] );

        $controller = $this->make_controller_with_tier( $store, $factory, $voice_mock );

        $request = new \WP_REST_Request( 'POST' );
        $request->set_url_params( [ 'id' => '42' ] );
        $request->set_body_params( [ 'content' => 'Hello', 'provider' => $provider, 'model' => $model ] );
        return $controller->send_message( $request );
    }

    /**
     * Provider double that records the CompletionRequest it receives.
     *
     * @param \Plume\Providers\CompletionRequest|null $captured Receives the request.
     */
    private function recording_provider( ?\Plume\Providers\CompletionRequest &$captured ): \Plume\Providers\ProviderInterface {
        $provider = $this->createMock( \Plume\Providers\ProviderInterface::class );
        $provider->method( 'is_available' )->willReturn( true );
        $provider->method( 'supports_tools' )->willReturn( false );
        $provider->method( 'complete' )->willReturnCallback(
            function ( $req ) use ( &$captured ) {
                $captured = $req;
                return new CompletionResponse( content: 'ok', model: 'm', prompt_tokens: 1, completion_tokens: 1, raw: [], tool_call: null );
            }
        );
        return $provider;
    }

    // A keyless site with another provider stored is answered by Claude, without its model id.
    public function test_send_message_switches_a_keyless_site_to_claude_and_clears_the_model(): void {
        $this->stub_catalogue( [ 'claude' ] );
        $store = $this->createMock( \Plume\DB\ConversationStore::class );
        $store->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store->method( 'get_messages' )->willReturn( [ [ 'role' => 'user', 'content' => 'Hello' ] ] );

        $captured = null;
        $factory  = $this->createMock( \Plume\Providers\ProviderFactory::class );
        $factory->method( 'missing_key_for' )->willReturn( false );
        $factory->expects( $this->once() )->method( 'resolve_text_slug' )->with( 'openai', 'free' )->willReturn( 'claude' );
        $factory->expects( $this->once() )->method( 'make' )->with( 'claude' )->willReturn( $this->recording_provider( $captured ) );

        $response = $this->send_with( $factory, $store, 'openai', 'gpt-6-sol' );

        $this->assertSame( 200, $response->get_status() );
        $this->assertSame( '', $captured->model, 'A model of another provider must not be sent to Claude.' );
    }

    public function test_send_message_keeps_provider_and_model_when_the_site_has_an_own_key(): void {
        $this->stub_catalogue( [ 'claude' ] );
        $store = $this->createMock( \Plume\DB\ConversationStore::class );
        $store->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store->method( 'get_messages' )->willReturn( [ [ 'role' => 'user', 'content' => 'Hello' ] ] );

        $captured = null;
        $factory  = $this->createMock( \Plume\Providers\ProviderFactory::class );
        $factory->method( 'missing_key_for' )->willReturn( false );
        $factory->method( 'resolve_text_slug' )->willReturnArgument( 0 );
        $factory->expects( $this->once() )->method( 'make' )->with( 'openai' )->willReturn( $this->recording_provider( $captured ) );

        $this->send_with( $factory, $store, 'openai', 'gpt-6-sol' );

        $this->assertSame( 'gpt-6-sol', $captured->model );
    }

    public function test_send_message_with_only_a_claude_key_and_openai_returns_422_provider_key_missing(): void {
        $this->stub_catalogue( [ 'claude' ] );
        $store = $this->createMock( \Plume\DB\ConversationStore::class );
        $store->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store->expects( $this->never() )->method( 'add_message' );

        // Real factory over a Claude-key-only site: nothing may reach a provider.
        $factory = new \Plume\Providers\ProviderFactory( $this->fake_settings( [ 'claude' ] ) );

        $response = $this->send_with( $factory, $store, 'openai', 'gpt-6-sol' );

        $this->assertSame( 422, $response->get_status() );
        $this->assertSame( 'provider_key_missing', $response->data['code'] );
        $this->assertSame(
            'You have not added an API key for OpenAI. Add one under Settings → Providers, or choose another model or provider there.',
            $response->data['message']
        );
    }

    public function test_message_content_uses_the_surface_aware_sanitiser(): void {
        $args = [];
        Functions\when( 'register_rest_route' )->alias(
            function( $ns, $route, $options ) use ( &$args ) {
                if ( '/conversations/(?P<id>\\d+)/messages' === $route ) {
                    foreach ( $options as $endpoint ) {
                        if ( \WP_REST_Server::CREATABLE === $endpoint['methods'] ) {
                            $args = $endpoint['args'];
                        }
                    }
                }
            }
        );
        Functions\when( 'get_option' )->justReturn( [] );
        Functions\when( '__' )->returnArg();

        ( new ChatRestController( $this->tool_registry, $this->tool_executor ) )->register_routes();

        $this->assertSame(
            [ ChatRestController::class, 'sanitise_message_content' ],
            $args['content']['sanitize_callback'] ?? null
        );
    }

    /** @return array<string, array{0: mixed, 1: string}> */
    public static function message_surfaces(): array {
        return [
            'editor_block'    => [ 'editor_block', 'kses' ],
            'editor_chat'     => [ 'editor_chat', 'textarea' ],
            'admin_chat'      => [ 'admin_chat', 'textarea' ],
            'no surface'      => [ null, 'textarea' ],
            'empty surface'   => [ '', 'textarea' ],
            'unknown surface' => [ 'editor_block ', 'textarea' ],
        ];
    }

    /**
     * @dataProvider message_surfaces
     */
    public function test_message_content_filter_depends_on_the_raw_surface( mixed $surface, string $expected ): void {
        $ran = [];
        Functions\when( 'wp_kses_post' )->alias(
            static function ( $v ) use ( &$ran ) {
                $ran[] = 'kses';
                return $v;
            }
        );
        Functions\when( 'sanitize_textarea_field' )->alias(
            static function ( $v ) use ( &$ran ) {
                $ran[] = 'textarea';
                return $v;
            }
        );

        $request = new \WP_REST_Request( 'POST' );
        $params  = [ 'content' => '[plume-rewrite]x[/plume-rewrite]' ];
        if ( null !== $surface ) {
            $params['surface'] = $surface;
        }
        $request->set_body_params( $params );

        $out = ChatRestController::sanitise_message_content( $params['content'], $request );

        $this->assertSame( [ $expected ], $ran );
        $this->assertSame( '[plume-rewrite]x[/plume-rewrite]', $out );
    }

    public function test_editor_block_content_that_is_not_a_string_becomes_empty(): void {
        Functions\expect( 'wp_kses_post' )->never();
        $request = new \WP_REST_Request( 'POST' );
        $request->set_body_params( [ 'surface' => 'editor_block' ] );

        $this->assertSame( '', ChatRestController::sanitise_message_content( [ 'a' ], $request ) );
    }
}
