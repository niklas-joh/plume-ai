<?php

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Chat;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Modules\Chat\ChatRestController;
use Plume\Tools\ToolRegistry;
use Plume\Tools\ToolExecutor;
use Plume\Providers\CompletionRequest;
use Plume\Providers\CompletionResponse;
use Plume\Tests\Helpers\TelemetryHarness;
use Plume\Tests\Helpers\WpdbStubFactory;
use Plume\Telemetry\Telemetry;
use PHPUnit\Framework\TestCase;

class ChatRestControllerTest extends TestCase {

    protected ToolRegistry $tool_registry;
    protected ToolExecutor $tool_executor;

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        // Reply rows get a display name for their model id (ModelLabels).
        Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
        // A successful turn returns credit_status (CreditStatus::for_user()), which reads
        // this month's counter and the cached credit limit. Tests override as needed.
        Functions\when( 'get_user_meta' )->justReturn( '' );
        Functions\when( 'get_transient' )->alias(
            static fn( $key ) => str_starts_with( (string) $key, 'plume_credit_limit_' ) ? 100 : false
        );
        Functions\when( 'set_transient' )->justReturn( true );
        $this->tool_registry = $this->createMock( ToolRegistry::class );
        $this->tool_executor = $this->createMock( ToolExecutor::class );
        // Ensure a valid $wpdb stub is always present — other test classes (e.g.
        // AbstractProviderTest) replace it with a bare stdClass without restoring it.
        global $wpdb;
        $wpdb = WpdbStubFactory::create(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
    }

    protected function tearDown(): void {
        global $wpdb;
        $wpdb = WpdbStubFactory::create(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
        Telemetry::reset();
        Monkey\tearDown();
        parent::tearDown();
    }

    // ── update_conversation ───────────────────────────────────────────────────

    /**
     * Helper: build an anonymous ChatRestController subclass with an injected store mock.
     *
     * @param \Plume\DB\ConversationStore $store_mock
     * @return ChatRestController
     */
    private function make_controller_with_store( \Plume\DB\ConversationStore $store_mock ): ChatRestController {
        return new class( $this->tool_registry, $this->tool_executor, $store_mock ) extends ChatRestController {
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
    }

    public function test_update_conversation_returns_404_when_not_found(): void {
        Functions\when( '__' )->alias( fn( $s ) => $s );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( null );

        $controller = $this->make_controller_with_store( $store_mock );

        $request = new \WP_REST_Request( 'PATCH' );
        $request->set_url_params( [ 'id' => '42' ] );
        $request->set_body_params( [ 'title' => 'New title' ] );

        $response = $controller->update_conversation( $request );

        $this->assertInstanceOf( \WP_Error::class, $response );
        $this->assertSame( 404, $response->get_error_data()['status'] );
    }

    public function test_update_conversation_returns_403_when_not_owned(): void {
        Functions\when( '__' )->alias( fn( $s ) => $s );
        Functions\when( 'get_current_user_id' )->justReturn( 1 );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => '999' ] );

        $controller = $this->make_controller_with_store( $store_mock );

        $request = new \WP_REST_Request( 'PATCH' );
        $request->set_url_params( [ 'id' => '42' ] );
        $request->set_body_params( [ 'title' => 'Hijacked title' ] );

        $response = $controller->update_conversation( $request );

        $this->assertInstanceOf( \WP_Error::class, $response );
        $this->assertSame( 403, $response->get_error_data()['status'] );
    }

    public function test_update_conversation_happy_path_calls_update_title_and_returns_updated(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 5 );
        Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->with( 7 )->willReturn( [ 'user_id' => '5' ] );
        $store_mock->expects( $this->once() )
            ->method( 'update_title' )
            ->with( 7, 'My updated title' )
            ->willReturn( true );

        $controller = $this->make_controller_with_store( $store_mock );

        $request = new \WP_REST_Request( 'PATCH' );
        $request->set_url_params( [ 'id' => '7' ] );
        $request->set_body_params( [ 'title' => 'My updated title' ] );

        $response = $controller->update_conversation( $request );

        $this->assertInstanceOf( \WP_REST_Response::class, $response );
        $this->assertSame( 200, $response->get_status() );
        $this->assertSame( [ 'updated' => true ], $response->data );
    }

    public function test_update_conversation_sanitises_html_in_title(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 3 );
        Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => strip_tags( $v ) );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => '3' ] );
        $store_mock->expects( $this->once() )
            ->method( 'update_title' )
            ->with( $this->anything(), 'bold' ) // HTML stripped by sanitize_text_field.
            ->willReturn( true );

        $controller = $this->make_controller_with_store( $store_mock );

        $request = new \WP_REST_Request( 'PATCH' );
        $request->set_url_params( [ 'id' => '10' ] );
        $request->set_body_params( [ 'title' => '<b>bold</b>' ] );

        $response = $controller->update_conversation( $request );
        $this->assertInstanceOf( \WP_REST_Response::class, $response );
    }

    public function test_update_conversation_returns_500_when_db_update_fails(): void {
        Functions\when( '__' )->alias( fn( $s ) => $s );
        Functions\when( 'get_current_user_id' )->justReturn( 5 );
        Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => '5' ] );
        $store_mock->method( 'update_title' )->willReturn( false );

        $controller = $this->make_controller_with_store( $store_mock );

        $request = new \WP_REST_Request( 'PATCH' );
        $request->set_url_params( [ 'id' => '7' ] );
        $request->set_body_params( [ 'title' => 'Some title' ] );

        $response = $controller->update_conversation( $request );

        $this->assertInstanceOf( \WP_Error::class, $response );
        $this->assertSame( 500, $response->get_error_data()['status'] );
    }

    // ── list_conversations ────────────────────────────────────────────────────

    public function test_list_conversations_returns_only_expected_keys(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );

        // Store returns rows with extra internal columns that must not be exposed.
        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'list_for_user' )->with( 1 )->willReturn( [
            [
                'id'         => '5',
                'title'      => 'Hello',
                'updated_at' => '2026-01-10 12:00:00',
                'user_id'    => '1',
                'post_id'    => '42',
            ],
        ] );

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

        $request  = new \WP_REST_Request( 'GET' );
        $response = $controller->list_conversations( $request );

        $this->assertInstanceOf( \WP_REST_Response::class, $response );
        $this->assertSame( 200, $response->get_status() );
        $this->assertIsArray( $response->data );
        $this->assertCount( 1, $response->data );

        $item = $response->data[0];
        $this->assertArrayHasKey( 'id', $item );
        $this->assertArrayHasKey( 'title', $item );
        $this->assertArrayHasKey( 'updated_at', $item );
        $this->assertArrayNotHasKey( 'user_id', $item, 'user_id must not be exposed in the response.' );
        $this->assertArrayNotHasKey( 'post_id', $item, 'post_id must not be exposed in the response.' );
    }

    public function test_list_conversations_casts_id_to_int(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'list_for_user' )->willReturn( [
            [ 'id' => '99', 'title' => 'Test', 'updated_at' => '2026-02-01 00:00:00', 'user_id' => '1' ],
        ] );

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

        $request  = new \WP_REST_Request( 'GET' );
        $response = $controller->list_conversations( $request );

        $this->assertSame( 99, $response->data[0]['id'], 'id must be cast to int, not returned as a string.' );
    }

    public function test_list_conversations_returns_empty_array_when_no_conversations(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'list_for_user' )->willReturn( [] );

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

        $request  = new \WP_REST_Request( 'GET' );
        $response = $controller->list_conversations( $request );

        $this->assertInstanceOf( \WP_REST_Response::class, $response );
        $this->assertSame( 200, $response->get_status() );
        $this->assertSame( [], $response->data );
    }

    /**
     * The editor sidebar asks for one post's conversations to resume its chat.
     */
    public function test_list_conversations_passes_post_id_to_the_store(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->expects( $this->once() )->method( 'list_for_user' )->with( 1, 50, 12 )->willReturn( [] );

        $request = new \WP_REST_Request( 'GET' );
        $request->set_param( 'post_id', 12 );
        $this->make_controller_with_store( $store_mock )->list_conversations( $request );
    }

    /**
     * Without post_id (the Chat screen) every conversation is listed, as before.
     */
    public function test_list_conversations_defaults_to_all_posts(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->expects( $this->once() )->method( 'list_for_user' )->with( 1, 50, 0 )->willReturn( [] );

        $this->make_controller_with_store( $store_mock )->list_conversations( new \WP_REST_Request( 'GET' ) );
    }

    // ── create_conversation ───────────────────────────────────────────────────

    public function test_create_conversation_returns_201_with_conversation_data(): void {
        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'create' )->willReturn( 7 );
        $store_mock->method( 'get_conversation' )->with( 7 )->willReturn(
            [ 'id' => 7, 'title' => 'My convo', 'updated_at' => '2026-01-01 00:00:00' ]
        );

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

        $request = new \WP_REST_Request( 'POST' );
        $request->set_body_params( [ 'title' => 'My convo', 'post_id' => 0 ] );

        $response = $controller->create_conversation( $request );

        $this->assertInstanceOf( \WP_REST_Response::class, $response );
        $this->assertSame( 201, $response->get_status() );
        $this->assertArrayHasKey( 'id', $response->data );
        $this->assertArrayHasKey( 'title', $response->data );
        $this->assertArrayHasKey( 'updated_at', $response->data );
    }

    public function test_create_conversation_returns_500_when_db_insert_fails(): void {
        Functions\when( '__' )->alias( fn( $s ) => $s );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'create' )->willReturn( 0 );
        $store_mock->method( 'get_conversation' )->willReturn( null );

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

        $request = new \WP_REST_Request( 'POST' );
        $request->set_body_params( [ 'title' => '', 'post_id' => 0 ] );

        $response = $controller->create_conversation( $request );

        $this->assertInstanceOf( \WP_REST_Response::class, $response );
        $this->assertSame( 500, $response->get_status() );
        $this->assertIsArray( $response->data );
        $this->assertArrayHasKey( 'message', $response->data );
    }

    public function test_create_conversation_returns_500_when_get_conversation_returns_null(): void {
        Functions\when( '__' )->alias( fn( $s ) => $s );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'create' )->willReturn( 7 );
        $store_mock->method( 'get_conversation' )->with( 7 )->willReturn( null );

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

        $request = new \WP_REST_Request( 'POST' );
        $request->set_body_params( [ 'title' => 'My convo', 'post_id' => 0 ] );

        $response = $controller->create_conversation( $request );

        $this->assertInstanceOf( \WP_REST_Response::class, $response );
        $this->assertSame( 500, $response->get_status() );
        $this->assertIsArray( $response->data );
        $this->assertArrayHasKey( 'message', $response->data );
    }

    // ── Route registration ─────────────────────────────────────────────────────

    public function test_register_routes_registers_expected_endpoints(): void {
        $registered = [];
        Functions\when( 'register_rest_route' )->alias(
            function( $ns, $route ) use ( &$registered ) {
                $registered[] = $ns . $route;
            }
        );
        Functions\when( 'get_option' )->justReturn( [] );

        $controller = new ChatRestController( $this->tool_registry, $this->tool_executor );
        $controller->register_routes();

        $this->assertContains( 'plume/v1/conversations', $registered );
        $this->assertContains( 'plume/v1/conversations/(?P<id>\\d+)', $registered, 'PATCH /conversations/{id} route must be registered.' );
        $this->assertContains( 'plume/v1/conversations/(?P<id>\\d+)/messages', $registered );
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

    /**
     * Core validates post_id (400 on bad input) only while the arg has no
     * sanitize_callback of its own.
     */
    public function test_list_conversations_route_declares_post_id_arg(): void {
        $args = null;
        Functions\when( 'register_rest_route' )->alias(
            function( $ns, $route, $options ) use ( &$args ) {
                if ( '/conversations' === $route ) {
                    foreach ( $options as $endpoint ) {
                        if ( \WP_REST_Server::READABLE === $endpoint['methods'] ) {
                            $args = $endpoint['args'] ?? [];
                        }
                    }
                }
            }
        );
        Functions\when( 'get_option' )->justReturn( [] );
        Functions\when( '__' )->returnArg();

        ( new ChatRestController( $this->tool_registry, $this->tool_executor ) )->register_routes();

        $this->assertSame( 'integer', $args['post_id']['type'] ?? null );
        $this->assertSame( 0, $args['post_id']['minimum'] ?? null );
        $this->assertArrayNotHasKey( 'sanitize_callback', $args['post_id'] );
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

    public function test_get_messages_returns_403_when_conversation_not_owned(): void {
        // Arrange: conversation belongs to user 999, but current user is 1.
        Functions\when( '__' )->alias( fn( $s ) => $s );
        Functions\when( 'get_current_user_id' )->justReturn( 1 );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 999 ] );
        $store_mock->expects( $this->never() )->method( 'get_messages' );

        $controller = $this->make_controller_with_store( $store_mock );

        $request = new \WP_REST_Request( 'GET' );
        $request->set_url_params( [ 'id' => '42' ] );

        $response = $controller->get_messages( $request );

        $this->assertInstanceOf( \WP_REST_Response::class, $response );
        $this->assertSame( 403, $response->get_status() );
    }

    public function test_get_messages_returns_messages_when_owned(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [ [ 'content' => 'Hi' ] ] );

        $controller = $this->make_controller_with_store( $store_mock );

        $request = new \WP_REST_Request( 'GET' );
        $request->set_url_params( [ 'id' => '42' ] );

        $response = $controller->get_messages( $request );

        $this->assertInstanceOf( \WP_REST_Response::class, $response );
        $this->assertSame( 200, $response->get_status() );
        $this->assertSame( [ [ 'content' => 'Hi' ] ], $response->data );
    }

    /**
     * The usage columns reach the conversation owner untouched, as numeric strings (or null on a
     * user row), exactly like `tokens` does. This is deliberate and unstable until the totals
     * follow-up defines the surface: a later change to cast or strip them should be a decision,
     * and fail here first.
     *
     * @since NEXT_VERSION
     */
    public function test_get_messages_passes_the_usage_columns_through_untouched(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );

        $user_row  = [
            'role'               => 'user',
            'content'            => 'Hi',
            'tokens'             => '0',
            'prompt_tokens'      => null,
            'completion_tokens'  => null,
            'cache_read_tokens'  => null,
            'cache_write_tokens' => null,
            'credits_charged'    => null,
        ];
        $reply_row = [
            'role'               => 'assistant',
            'content'            => 'Hello',
            'tokens'             => '150',
            'prompt_tokens'      => '120',
            'completion_tokens'  => '30',
            'cache_read_tokens'  => '400',
            'cache_write_tokens' => '0',
            'credits_charged'    => '10',
        ];

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [ $user_row, $reply_row ] );

        $request = new \WP_REST_Request( 'GET' );
        $request->set_url_params( [ 'id' => '42' ] );

        $rows = $this->make_controller_with_store( $store_mock )->get_messages( $request )->data;

        $this->assertSame( [ $user_row, $reply_row ], $rows );
    }

    public function test_get_messages_adds_model_label_to_assistant_rows(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [
            [ 'role' => 'user', 'content' => 'Hi', 'model' => null ],
            [ 'role' => 'assistant', 'content' => 'Hello', 'model' => 'gpt-6-luna-2026-04-14' ],
        ] );

        $controller = $this->make_controller_with_store( $store_mock );

        $request = new \WP_REST_Request( 'GET' );
        $request->set_url_params( [ 'id' => '42' ] );

        $rows = $controller->get_messages( $request )->data;

        $this->assertArrayNotHasKey( 'model_label', $rows[0], 'User rows have no model.' );
        $this->assertSame( 'GPT-6 Luna', $rows[1]['model_label'] );
        $this->assertSame( 'gpt-6-luna-2026-04-14', $rows[1]['model'], 'The raw id stays for compatibility.' );
    }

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

    /**
     * Reloaded replies get their post actions rebuilt for the reader; the raw
     * meta column never leaves the server.
     *
     * @since NEXT_VERSION
     */
    public function test_get_messages_rebuilds_post_actions_from_the_stored_meta(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'absint' )->alias( fn( $v ) => abs( (int) $v ) );
        $post            = new \WP_Post();
        $post->ID        = 7;
        $post->post_type = 'post';
        Functions\when( 'get_post' )->justReturn( $post );
        Functions\when( '_prime_post_caches' )->justReturn( null );
        Functions\expect( 'user_can' )->once()->with( 1, 'edit_post', 7 )->andReturn( true );
        Functions\when( 'get_the_title' )->justReturn( 'Launch' );
        Functions\when( 'wp_strip_all_tags' )->returnArg();
        Functions\when( 'get_edit_post_link' )->justReturn( 'https://example.test/wp-admin/post.php?post=7&action=edit' );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [
            [ 'role' => 'user', 'content' => 'Hi', 'model' => null, 'meta' => null ],
            [ 'role' => 'assistant', 'content' => 'Done', 'model' => null, 'meta' => '{"post_actions":[{"action":"seo_applied","post_id":7}]}' ],
            [ 'role' => 'assistant', 'content' => 'Plain', 'model' => null, 'meta' => null ],
        ] );

        $request = new \WP_REST_Request( 'GET' );
        $request->set_url_params( [ 'id' => '42' ] );

        $rows = $this->make_controller_with_store( $store_mock )->get_messages( $request )->data;

        foreach ( $rows as $row ) {
            $this->assertArrayNotHasKey( 'meta', $row );
        }
        $this->assertArrayNotHasKey( 'post_actions', $rows[0], 'User rows carry no actions.' );
        $this->assertSame( 'seo_applied', $rows[1]['post_actions'][0]['action'] );
        $this->assertSame( 'Launch', $rows[1]['post_actions'][0]['title'] );
        $this->assertSame( [], $rows[2]['post_actions'] );
    }

    public function test_get_messages_rebuilds_steps_with_labels_from_the_stored_meta(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( '_prime_post_caches' )->justReturn( null );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [
            [ 'role' => 'user', 'content' => 'Hi', 'model' => null, 'meta' => null ],
            [ 'role' => 'assistant', 'content' => 'Done', 'model' => null, 'meta' => '{"steps":[{"tool":"search_posts","ok":true,"subject":"tea"}]}' ],
            [ 'role' => 'assistant', 'content' => 'Older reply', 'model' => null, 'meta' => null ],
        ] );

        $request = new \WP_REST_Request( 'GET' );
        $request->set_url_params( [ 'id' => '42' ] );

        $rows = $this->make_controller_with_store( $store_mock )->get_messages( $request )->data;

        $this->assertArrayNotHasKey( 'steps', $rows[0], 'User rows carry no steps.' );
        $this->assertSame( [ [ 'tool' => 'search_posts', 'label' => 'Searching your posts for “tea”', 'ok' => true ] ], $rows[1]['steps'] );
        $this->assertSame( [], $rows[2]['steps'], 'A reply stored before steps existed has none.' );
        $this->assertArrayNotHasKey( 'meta', $rows[1] );
    }

    public static function surface_params(): array {
        return [
            'editor block action' => [ [ 'surface' => 'editor_block' ], 'editor_block' ],
            'older client'        => [ [], '' ],
            // Called directly with a non-string (no REST arg coercion): never a warning.
            'not a string'        => [ [ 'surface' => [ 'editor_block' ] ], '' ],
        ];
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

    private function make_controller(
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

    // ── append_tool_exchange: Gemini multi-tool ───────────────────────────────

    /**
     * Call the private append_tool_exchange method via reflection.
     */
    private function call_append_tool_exchange(
        array $messages,
        string $provider_slug,
        CompletionResponse $response,
        array $tool_results
    ): array {
        $method = new \ReflectionMethod( ChatRestController::class, 'append_tool_exchange' );
        $method->setAccessible( true );
        $controller = new ChatRestController( $this->tool_registry, $this->tool_executor );
        return $method->invoke( $controller, $messages, $provider_slug, $response, $tool_results );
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
     * Call the private extract_tool_calls method via reflection.
     */
    private function call_extract_tool_calls( CompletionResponse $response, string $provider_slug ): array {
        $method = new \ReflectionMethod( ChatRestController::class, 'extract_tool_calls' );
        $method->setAccessible( true );
        $controller = new ChatRestController( $this->tool_registry, $this->tool_executor );
        return $method->invoke( $controller, $response, $provider_slug );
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

    // ── search_posts ──────────────────────────────────────────────────────────

    /**
     * Helper: build a controller subclass with a stub post list for search_posts.
     *
     * @param object[] $posts
     * @return ChatRestController
     */
    private function make_searchable_controller( array $posts ): ChatRestController {
        return new class( $this->tool_registry, $this->tool_executor, $posts ) extends ChatRestController {
            private array $stub_posts;
            public function __construct( ToolRegistry $tr, ToolExecutor $te, array $posts ) {
                parent::__construct( $tr, $te );
                $this->stub_posts = $posts;
            }
            protected function run_post_query( array $args ): array {
                return $this->stub_posts;
            }
        };
    }

    public function test_search_posts_includes_edit_link_for_editor(): void {
        $post            = new \stdClass();
        $post->ID        = 42;
        $post->post_type = 'post';

        Functions\when( 'get_post_types' )->justReturn( [ 'post', 'page' ] );
        Functions\when( 'get_post_type_object' )->justReturn(
            (object) [ 'labels' => (object) [ 'singular_name' => 'Post' ] ]
        );
        Functions\when( 'get_the_title' )->justReturn( 'My Post' );
        Functions\when( 'get_edit_post_link' )->justReturn( 'https://example.com/wp-admin/post.php?post=42&action=edit' );

        $controller = $this->make_searchable_controller( [ $post ] );

        $request = new \WP_REST_Request( 'GET' );
        $request->set_param( 'q', 'my' );

        $response = $controller->search_posts( $request );

        $this->assertInstanceOf( \WP_REST_Response::class, $response );
        $this->assertCount( 1, $response->data );
        $item = $response->data[0];
        $this->assertArrayHasKey( 'edit_link', $item );
        $this->assertSame(
            'https://example.com/wp-admin/post.php?post=42&action=edit',
            $item['edit_link'],
            'edit_link must contain the edit URL when the current user can edit the post.'
        );
    }

    public function test_search_posts_edit_link_empty_for_subscriber(): void {
        $post            = new \stdClass();
        $post->ID        = 99;
        $post->post_type = 'post';

        Functions\when( 'get_post_types' )->justReturn( [ 'post', 'page' ] );
        Functions\when( 'get_post_type_object' )->justReturn(
            (object) [ 'labels' => (object) [ 'singular_name' => 'Post' ] ]
        );
        Functions\when( 'get_the_title' )->justReturn( 'Subscriber Post' );
        // get_edit_post_link() returns null when the user has no edit permission.
        Functions\when( 'get_edit_post_link' )->justReturn( null );

        $controller = $this->make_searchable_controller( [ $post ] );

        $request = new \WP_REST_Request( 'GET' );
        $request->set_param( 'q', 'post' );

        $response = $controller->search_posts( $request );

        $item = $response->data[0];
        $this->assertArrayHasKey( 'edit_link', $item );
        $this->assertSame( '', $item['edit_link'], 'edit_link must fall back to empty string when the user cannot edit the post.' );
    }

    // ── get_pending_plan ──────────────────────────────────────────────────────

    private function make_pending_plan_request( int $conv_id ): \WP_REST_Request {
        $request = new \WP_REST_Request( 'GET' );
        $request->set_url_params( [ 'id' => (string) $conv_id ] );
        return $request;
    }

    public function test_get_pending_plan_returns_403_when_conversation_not_owned(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 5 );
        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => '999' ] );

        $controller = $this->make_controller_with_store( $store_mock );
        $response   = $controller->get_pending_plan( $this->make_pending_plan_request( 7 ) );

        $this->assertSame( 403, $response->get_status() );
        $this->assertNull( $response->data['pending_plan'] );
    }

    public function test_get_pending_plan_returns_null_when_no_pointer(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 5 );
        Functions\when( 'get_transient' )->justReturn( false );
        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => '5' ] );

        $controller = $this->make_controller_with_store( $store_mock );
        $response   = $controller->get_pending_plan( $this->make_pending_plan_request( 7 ) );

        $this->assertNull( $response->data['pending_plan'] );
    }

    public function test_get_pending_plan_returns_plan_when_pointer_and_transient_live(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 5 );
        $plan = [ 'id' => 'abc12345', 'plan_type' => 'update', 'post_id' => 7 ];
        // Pointer transient resolves to the plan id; the plan transient resolves to the plan.
        Functions\when( 'get_transient' )->alias( static function ( string $key ) use ( $plan ) {
            if ( 'plume_conv_pending_plan_5_7' === $key ) {
                return 'abc12345';
            }
            if ( 'plume_plan_5_abc12345' === $key ) {
                return $plan;
            }
            return false;
        } );
        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => '5' ] );

        $controller = $this->make_controller_with_store( $store_mock );
        $response   = $controller->get_pending_plan( $this->make_pending_plan_request( 7 ) );

        $this->assertSame( $plan, $response->data['pending_plan'] );
    }

    public function test_get_pending_plan_self_heals_stale_pointer(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 5 );
        // Pointer exists but the plan transient is gone (executed/dismissed/expired).
        Functions\when( 'get_transient' )->alias( static function ( string $key ) {
            return 'plume_conv_pending_plan_5_7' === $key ? 'abc12345' : false;
        } );
        Functions\expect( 'delete_transient' )->once()->with( 'plume_conv_pending_plan_5_7' );
        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => '5' ] );

        $controller = $this->make_controller_with_store( $store_mock );
        $response   = $controller->get_pending_plan( $this->make_pending_plan_request( 7 ) );

        $this->assertNull( $response->data['pending_plan'] );
    }

    // ── strip_single_use_tools ───────────────────────────────────────────────

    /**
     * Call the private strip_single_use_tools method via reflection.
     */
    private function call_strip_single_use_tools( array $tools, array $tools_called ): array {
        $method = new \ReflectionMethod( ChatRestController::class, 'strip_single_use_tools' );
        $method->setAccessible( true );
        $controller = new ChatRestController( $this->tool_registry, $this->tool_executor );
        return $method->invoke( $controller, $tools, $tools_called );
    }

    public function test_strip_single_use_tools_removes_a_called_single_use_tool(): void {
        $tools = [
            [ 'name' => 'get_recent_posts', 'description' => '...' ],
            [ 'name' => 'plan_post', 'description' => '...' ],
        ];

        $result = $this->call_strip_single_use_tools( $tools, [ 'plan_post' ] );

        $this->assertCount( 1, $result );
        $this->assertSame( 'get_recent_posts', $result[0]['name'] );
    }

    public function test_strip_single_use_tools_never_removes_data_gathering_tools(): void {
        // Regression guard for #803: stripping data-gathering tools breaks multi-step
        // sequential chains like get_recent_posts -> get_post_content -> plan_update.
        $tools = [
            [ 'name' => 'get_recent_posts', 'description' => '...' ],
            [ 'name' => 'get_post_content', 'description' => '...' ],
            [ 'name' => 'search_posts', 'description' => '...' ],
            [ 'name' => 'get_pages', 'description' => '...' ],
            [ 'name' => 'get_site_info', 'description' => '...' ],
            [ 'name' => 'plan_post', 'description' => '...' ],
        ];

        $result = $this->call_strip_single_use_tools( $tools, [ 'get_recent_posts', 'get_post_content', 'plan_post' ] );

        $names = array_column( $result, 'name' );
        $this->assertContains( 'get_recent_posts', $names );
        $this->assertContains( 'get_post_content', $names );
        $this->assertContains( 'search_posts', $names );
        $this->assertContains( 'get_pages', $names );
        $this->assertContains( 'get_site_info', $names );
        $this->assertNotContains( 'plan_post', $names );
    }

    public function test_strip_single_use_tools_returns_unchanged_when_nothing_called(): void {
        $tools = [
            [ 'name' => 'get_recent_posts', 'description' => '...' ],
            [ 'name' => 'plan_post', 'description' => '...' ],
        ];

        $result = $this->call_strip_single_use_tools( $tools, [ 'get_recent_posts' ] );

        $this->assertCount( 2, $result );
    }

    // ── Managed provider catalogue (#1020) ────────────────────────────────────

    /**
     * Build a ProviderSettings double that reports own keys for the given providers.
     *
     * @param string[] $keys Providers with an own API key.
     * @return \Plume\Settings\ProviderSettings
     */
    private function fake_settings( array $keys ): \Plume\Settings\ProviderSettings {
        return new class( $keys ) extends \Plume\Settings\ProviderSettings {
            /** @param string[] $keys */
            public function __construct( private array $keys ) {}
            public function has_key( string $provider ): bool {
                return in_array( $provider, $this->keys, true );
            }
            public function has_any_key(): bool {
                return [] !== $this->keys;
            }
            public function get_api_key( string $provider ): string {
                return $this->has_key( $provider ) ? 'key' : '';
            }
        };
    }

    /**
     * Stub the options and catalogue transient for a free-tier site.
     *
     * @param string[]                           $enabled Providers the Worker enables.
     * @param array<string, string[]>            $models  Worker allow-lists per provider.
     */
    private function stub_catalogue( array $enabled, array $models = [] ): void {
        Functions\when( 'get_option' )->alias(
            fn( $key, $default = '' ) => match ( $key ) {
                'plume_site_tier'        => 'free',
                'plume_default_provider' => 'claude',
                default                  => $default,
            }
        );
        Functions\when( 'get_transient' )->justReturn(
            [
                'enabled_providers' => $enabled,
                'models'            => $models,
                'default_models'    => [],
            ]
        );
        Functions\when( '__' )->returnArg();
    }

    /**
     * Run list_providers() against a real factory and return the slug => entry map.
     *
     * @param string[] $keys Own keys.
     * @return array<string, array<string, mixed>>
     */
    private function listed_providers( array $keys ): array {
        $factory    = new \Plume\Providers\ProviderFactory( $this->fake_settings( $keys ) );
        $controller = $this->make_controller_with_tier(
            $this->createMock( \Plume\DB\ConversationStore::class ),
            $factory,
            $this->createMock( \Plume\Voice\VoiceInjector::class )
        );
        $data = $controller->list_providers( new \WP_REST_Request( 'GET' ) )->data;
        return array_column( $data, null, 'slug' );
    }

    public function test_list_providers_on_a_managed_free_site_lists_only_claude_and_ollama(): void {
        $this->stub_catalogue( [ 'claude' ], [ 'claude' => [ 'claude-haiku-4-5-20251001' ] ] );

        $listed = $this->listed_providers( [] );

        $this->assertSame( [ 'claude', 'ollama' ], array_keys( $listed ) );
        $this->assertSame( [ 'claude-haiku-4-5-20251001' => 'Claude Haiku 4.5' ], $listed['claude']['models'] );
    }

    public function test_list_providers_gives_ollama_a_readable_model_name_not_the_raw_tag(): void {
        $this->stub_catalogue( [ 'claude' ], [ 'claude' => [ 'claude-haiku-4-5-20251001' ] ] );

        $listed = $this->listed_providers( [] );

        $tag = ( new \Plume\Providers\OllamaProvider() )->get_default_model();
        $this->assertSame( [ $tag ], array_keys( $listed['ollama']['models'] ) );
        $this->assertSame( \Plume\Providers\ModelLabels::for_id( $tag ), $listed['ollama']['models'][ $tag ] );
        $this->assertNotSame( $tag, $listed['ollama']['models'][ $tag ] );
    }

    public function test_list_providers_includes_a_provider_with_an_own_key_and_its_own_models(): void {
        $this->stub_catalogue( [ 'claude' ], [ 'claude' => [ 'claude-haiku-4-5-20251001' ] ] );

        $listed = $this->listed_providers( [ 'openai' ] );

        $this->assertArrayHasKey( 'openai', $listed );
        $this->assertSame( ( new \Plume\Providers\OpenAIProvider( 'k' ) )->get_models(), $listed['openai']['models'] );
        $this->assertArrayNotHasKey( 'gemini', $listed );
    }

    public function test_list_providers_with_an_old_worker_lists_every_provider(): void {
        $this->stub_catalogue( [ 'claude', 'openai', 'gemini' ], [] );

        $listed = $this->listed_providers( [] );

        $this->assertSame( [ 'claude', 'openai', 'gemini', 'ollama' ], array_keys( $listed ) );
        $this->assertSame( ( new \Plume\Providers\ClaudeProvider( 'k' ) )->get_models(), $listed['claude']['models'] );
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

    // TEMPORARY(#1020): the `$model` reset when the provider was substituted.
    // On removal: delete this test with the substitution in send_message().
    public function test_temporary_1020_send_message_substitutes_claude_and_clears_the_model(): void {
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
            'You have not added an API key for OpenAI. Add one under Settings → Providers, or choose a different model.',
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
