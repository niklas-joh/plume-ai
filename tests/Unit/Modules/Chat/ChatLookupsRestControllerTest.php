<?php

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Chat;

use Brain\Monkey\Functions;
use Plume\Tests\Helpers\WorkerAnswers;
use Plume\Modules\Chat\ChatLookupsRestController;

class ChatLookupsRestControllerTest extends ChatControllerTestCase {

    // ── search_posts ──────────────────────────────────────────────────────────

    /**
     * Helper: build a controller subclass with a stub post list for search_posts.
     *
     * @param object[] $posts
     * @return ChatLookupsRestController
     */
    private function make_searchable_controller( array $posts ): ChatLookupsRestController {
        Functions\when( 'current_user_can' )->justReturn( true );
        return new class( $posts ) extends ChatLookupsRestController {
            private array $stub_posts;
            public function __construct( array $posts ) {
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
        Functions\when( 'get_option' )->justReturn( [ 'post', 'page' ] );
        Functions\when( 'get_post_type_object' )->justReturn(
            (object) [ 'labels' => (object) [ 'singular_name' => 'Post' ] ]
        );
        Functions\when( 'get_the_title' )->justReturn( 'Tom &#038; Jo&#8217;s post' );
        Functions\when( 'get_edit_post_link' )->justReturn( 'https://example.com/wp-admin/post.php?post=42&action=edit' );

        $controller = $this->make_searchable_controller( [ $post ] );

        $request = new \WP_REST_Request( 'GET' );
        $request->set_param( 'q', 'my' );

        $response = $controller->search_posts( $request );

        $this->assertInstanceOf( \WP_REST_Response::class, $response );
        $this->assertCount( 1, $response->data );
        $item = $response->data[0];
        $this->assertSame( "Tom & Jo\u{2019}s post", $item['title'], 'The title is plain text, without HTML codes.' );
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
        Functions\when( 'get_option' )->justReturn( [ 'post', 'page' ] );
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

    public function test_search_posts_looks_only_at_post_types_chat_may_read(): void {
        $queried = null;
        Functions\when( 'get_post_types' )->justReturn( [ 'post' => 'post', 'page' => 'page', 'product' => 'product' ] );
        Functions\when( 'get_option' )->justReturn( [ 'page' ] );
        $this->allowed_post_types = [ 'page' ];
        Functions\when( 'current_user_can' )->justReturn( true );

        $controller = new class( $queried ) extends ChatLookupsRestController {
            public function __construct( private ?array &$queried ) {}
            protected function run_post_query( array $args ): array {
                $this->queried = $args['post_type'];
                return [];
            }
        };

        $controller->search_posts( new \WP_REST_Request( 'GET' ) );

        $this->assertSame( [ 'page' ], $queried );
    }

    public function test_search_posts_runs_no_query_when_no_post_type_is_allowed(): void {
        Functions\when( 'get_post_types' )->justReturn( [ 'post' => 'post', 'page' => 'page' ] );
        Functions\when( 'get_option' )->justReturn( [] );
        $this->allowed_post_types = [];

        $controller = new class() extends ChatLookupsRestController {
            public function __construct() {}
            protected function run_post_query( array $args ): array {
                throw new \LogicException( 'An empty post type list makes WP_Query search posts.' );
            }
        };

        $this->assertSame( [], $controller->search_posts( new \WP_REST_Request( 'GET' ) )->data );
    }

    // ── Managed provider catalogue (#1020) ────────────────────────────────────

    /**
     * Run list_providers() against a real factory and return the slug => entry map.
     *
     * @param string[] $keys Own keys.
     * @return array<string, array<string, mixed>>
     */
    private function listed_providers( array $keys ): array {
        $factory    = new \Plume\Providers\ProviderFactory( $this->fake_settings( $keys ) );
        $controller = new class( $factory ) extends ChatLookupsRestController {
            public function __construct( private \Plume\Providers\ProviderFactory $factory_override ) {}
            protected function make_provider_factory(): \Plume\Providers\ProviderFactory {
                return $this->factory_override;
            }
        };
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

    public function test_list_providers_offers_the_two_claude_models_on_a_connected_account(): void {
        Functions\when( '__' )->returnArg();
        $factory = new class( $this->fake_settings( [] ) ) extends \Plume\Providers\ProviderFactory {
            public function uses_connected_provider(): bool {
                return true;
            }
        };
        $controller = new class( $factory ) extends ChatLookupsRestController {
            public function __construct( private \Plume\Providers\ProviderFactory $factory_override ) {}
            protected function make_provider_factory(): \Plume\Providers\ProviderFactory {
                return $this->factory_override;
            }
        };
        $this->stub_catalogue( [ 'claude' ], [ 'claude' => [ 'claude-haiku-4-5-20251001' ] ] );

        $listed = array_column( $controller->list_providers( new \WP_REST_Request( 'GET' ) )->data, null, 'slug' );

        $this->assertSame( [ 'claude-sonnet-5-6', 'claude-haiku-5-5' ], array_keys( $listed['claude']['models'] ) );
    }

    public function test_list_providers_with_no_answer_offers_the_plans_own_models(): void {
        Functions\when( 'get_option' )->alias(
            fn( $key, $default = '' ) => 'plume_default_provider' === $key ? 'claude' : $default
        );
        Functions\when( '__' )->returnArg();

        $listed = $this->listed_providers( [] );

        $this->assertSame( [ 'claude', 'ollama' ], array_keys( $listed ) );
        $this->assertSame( WorkerAnswers::contract( 'free' )['models']['claude'], array_keys( $listed['claude']['models'] ) );
    }
}
