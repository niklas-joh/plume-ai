<?php

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Chat;

use Brain\Monkey\Functions;
use Plume\Modules\Chat\ConversationsRestController;

class ConversationsRestControllerTest extends ChatControllerTestCase {

    protected function setUp(): void {
        parent::setUp();
        Functions\when( '_prime_post_caches' )->justReturn( null );
    }

    // ── update_conversation ───────────────────────────────────────────────────

    /**
     * Helper: build an anonymous ConversationsRestController subclass with an injected store mock.
     *
     * @param \Plume\DB\ConversationStore $store_mock
     * @return ConversationsRestController
     */
    private function make_controller_with_store( \Plume\DB\ConversationStore $store_mock ): ConversationsRestController {
        return new class( $store_mock ) extends ConversationsRestController {
            private \Plume\DB\ConversationStore $store_override;
            public function __construct( \Plume\DB\ConversationStore $store ) {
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

        $controller = new class( $store_mock ) extends ConversationsRestController {
            private \Plume\DB\ConversationStore $store_override;
            public function __construct( \Plume\DB\ConversationStore $store ) {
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
        $this->assertSame( 42, $item['post_id'], 'The history groups chats by the post they are about.' );
    }

    public function test_list_conversations_casts_id_to_int(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'list_for_user' )->willReturn( [
            [ 'id' => '99', 'title' => 'Test', 'updated_at' => '2026-02-01 00:00:00', 'user_id' => '1' ],
        ] );

        $controller = new class( $store_mock ) extends ConversationsRestController {
            private \Plume\DB\ConversationStore $store_override;
            public function __construct( \Plume\DB\ConversationStore $store ) {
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

        $controller = new class( $store_mock ) extends ConversationsRestController {
            private \Plume\DB\ConversationStore $store_override;
            public function __construct( \Plume\DB\ConversationStore $store ) {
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

        $controller = new class( $store_mock ) extends ConversationsRestController {
            private \Plume\DB\ConversationStore $store_override;
            public function __construct( \Plume\DB\ConversationStore $store ) {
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

        $controller = new class( $store_mock ) extends ConversationsRestController {
            private \Plume\DB\ConversationStore $store_override;
            public function __construct( \Plume\DB\ConversationStore $store ) {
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

        $controller = new class( $store_mock ) extends ConversationsRestController {
            private \Plume\DB\ConversationStore $store_override;
            public function __construct( \Plume\DB\ConversationStore $store ) {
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

        ( new ConversationsRestController() )->register_routes();

        $this->assertSame( 'integer', $args['post_id']['type'] ?? null );
        $this->assertSame( 0, $args['post_id']['minimum'] ?? null );
        $this->assertArrayNotHasKey( 'sanitize_callback', $args['post_id'] );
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

    public function test_get_messages_marks_a_reply_that_stopped_short(): void {
        Functions\when( 'get_current_user_id' )->justReturn( 1 );

        $store_mock = $this->createMock( \Plume\DB\ConversationStore::class );
        $store_mock->method( 'get_conversation' )->willReturn( [ 'user_id' => 1 ] );
        $store_mock->method( 'get_messages' )->willReturn( [
            [ 'role' => 'assistant', 'content' => 'Half a', 'meta' => '{"unfinished":true}' ],
            [ 'role' => 'assistant', 'content' => 'A whole one.', 'meta' => null ],
        ] );

        $request = new \WP_REST_Request( 'GET' );
        $request->set_url_params( [ 'id' => '42' ] );

        $rows = $this->make_controller_with_store( $store_mock )->get_messages( $request )->data;

        $this->assertTrue( $rows[0]['unfinished'] );
        $this->assertArrayNotHasKey( 'unfinished', $rows[1] );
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
}
