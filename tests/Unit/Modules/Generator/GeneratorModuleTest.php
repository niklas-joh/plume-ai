<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Generator;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Content\PostDrafting;
use Plume\Modules\Generator\GeneratorModule;
use Plume\Tests\Helpers\WorkerAnswers;
use PHPUnit\Framework\TestCase;

class GeneratorModuleTest extends TestCase {

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        \Plume\Tiers\WorkerConfig::reset_memo();
        WorkerAnswers::unreachable();
    }

    protected function tearDown(): void {
        Monkey\tearDown();
        parent::tearDown();
    }

    public function test_register_hooks_admin_enqueue_scripts(): void {
        GeneratorModule::register();
        self::assertSame(
            10,
            has_action( 'admin_enqueue_scripts', [ GeneratorModule::class, 'enqueue_assets' ] )
        );
    }

    public function test_register_hooks_rest_api_init(): void {
        GeneratorModule::register();
        self::assertSame(
            10,
            has_action( 'rest_api_init', [ GeneratorModule::class, 'register_routes' ] )
        );
    }

    public function test_enqueue_assets_skips_wrong_page(): void {
        $_GET['page'] = 'some-other-page';

        Functions\expect( 'wp_enqueue_script' )->never();

        GeneratorModule::enqueue_assets( 'toplevel_page_other' );

        unset( $_GET['page'] );

        // Explicit assertion: the method must return without enqueueing anything.
        self::assertArrayNotHasKey( 'page', $_GET );
    }

    // ── handle_generate error envelope ────────────────────────────────────────

    /**
     * Build a /generate request with the parameters the wizard sends.
     *
     * @since NEXT_VERSION
     * @param string $length Length slug (short|medium|long).
     * @return \WP_REST_Request
     */
    private function make_request( string $length = 'medium' ): \WP_REST_Request {
        $request = new \WP_REST_Request( 'POST' );
        $request->set_param( 'title', 'Ten tips for better sleep' );
        $request->set_param( 'keywords', '' );
        $request->set_param( 'tone', 'professional' );
        $request->set_param( 'length', $length );
        return $request;
    }

    /**
     * Stub WordPress for a keyless, registered site whose managed-proxy call
     * answers with the given HTTP status and JSON body.
     *
     * @since NEXT_VERSION
     * @param int   $status HTTP status the proxy returns.
     * @param array $body   Decoded JSON body the proxy returns.
     * @return void
     */
    private function stub_managed_proxy( int $status, array $body ): void {
        Functions\when( '__' )->alias( fn( $s ) => $s );
        Functions\when( 'get_option' )->alias(
            static function ( string $key, $default = null ) {
                if ( 'plume_default_provider' === $key ) {
                    return 'claude';
                }
                if ( 'plume_provider_settings' === $key ) {
                    return [];
                }
                if ( 'plume_site_token' === $key ) {
                    return 'site-token';
                }
                return $default;
            }
        );
        Functions\when( 'get_current_user_id' )->justReturn( 1 );
        Functions\when( 'get_user_meta' )->justReturn( '' );
        Functions\when( 'get_bloginfo' )->justReturn( 'Test Site' );
        Functions\when( 'sanitize_key' )->alias( fn( $v ) => $v );
        Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
        Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
        Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
        Functions\when( 'get_transient' )->justReturn( false );
        Functions\when( 'set_transient' )->justReturn( true );
        Functions\when( 'wp_remote_get' )->justReturn( new \WP_Error( 'http_request_failed', 'unreachable' ) );
        Functions\when( 'wp_remote_post' )->justReturn(
            [
                'response' => [ 'code' => $status ],
                'body'     => json_encode( $body ),
            ]
        );
        Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( $status );
        Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
    }

    /**
     * Credit exhaustion is reported as 429 with the 'rate_limit_exceeded' code in
     * the body: apiFetch rejects with the parsed body only, so the wizard needs
     * the code there to show the out-of-credits notice.
     *
     * @since NEXT_VERSION
     * @return void
     */
    public function test_handle_generate_reports_credit_exhaustion_with_code_and_message(): void {
        $this->stub_managed_proxy( 429, [ 'error' => 'Monthly limit reached' ] );

        $response = GeneratorModule::handle_generate( $this->make_request() );

        self::assertSame( 429, $response->get_status() );
        self::assertSame( 'rate_limit_exceeded', $response->data['code'] );
        self::assertSame( 'Monthly usage limit reached.', $response->data['message'] );
        self::assertSame( $response->data['message'], $response->data['error'], 'The legacy `error` key must be kept.' );
    }

    /**
     * Other provider failures keep their message and are reported as 502.
     *
     * @since NEXT_VERSION
     * @return void
     */
    public function test_handle_generate_reports_provider_failure_as_502(): void {
        $this->stub_managed_proxy( 500, [ 'error' => 'Upstream provider unavailable.' ] );

        $response = GeneratorModule::handle_generate( $this->make_request() );

        self::assertSame( 502, $response->get_status() );
        self::assertSame( 'provider_error', $response->data['code'] );
        self::assertSame( 'Upstream provider unavailable.', $response->data['message'] );
        self::assertSame( 'Upstream provider unavailable.', $response->data['error'] );
    }

    /**
     * The request asks for enough output tokens to finish a long post.
     *
     * A flat 2000-token cap cut "Long (1200–1800 words)" drafts off mid-sentence.
     *
     * @since NEXT_VERSION
     * @return void
     */
    public function test_handle_generate_requests_enough_tokens_for_a_long_post(): void {
        $this->stub_managed_proxy( 429, [ 'error' => 'Monthly limit reached' ] );

        $sent = null;
        Functions\when( 'wp_remote_post' )->alias(
            static function ( string $url, array $args ) use ( &$sent ) {
                $sent = json_decode( $args['body'], true );
                return [
                    'response' => [ 'code' => 429 ],
                    'body'     => '{}',
                ];
            }
        );

        GeneratorModule::handle_generate( $this->make_request( 'long' ) );

        self::assertIsArray( $sent );
        self::assertGreaterThanOrEqual( 4096, $sent['max_tokens'] );
    }

    /**
     * The wizard's surface reaches the managed-service request; a missing one is left out.
     *
     * @return void
     */
    public function test_handle_generate_sends_the_surface_param(): void {
        $this->stub_managed_proxy( 429, [ 'error' => 'Monthly limit reached' ] );

        $sent = [];
        Functions\when( 'wp_remote_post' )->alias(
            static function ( string $url, array $args ) use ( &$sent ) {
                $sent[] = json_decode( $args['body'], true );
                return [
                    'response' => [ 'code' => 429 ],
                    'body'     => '{}',
                ];
            }
        );

        $request = $this->make_request();
        $request->set_param( 'surface', 'admin_generator' );
        GeneratorModule::handle_generate( $request );
        GeneratorModule::handle_generate( $this->make_request() );

        self::assertSame( 'generator', $sent[0]['feature'] );
        self::assertSame( 'admin_generator', $sent[0]['surface'] ?? null );
        self::assertArrayNotHasKey( 'surface', $sent[1] );
    }

    /**
     * A long draft is given 120 s on the managed route.
     *
     * @since NEXT_VERSION
     * @return void
     */
    public function test_handle_generate_gives_the_request_a_long_timeout(): void {
        $this->stub_managed_proxy( 429, [ 'error' => 'Monthly limit reached' ] );

        $timeout = null;
        Functions\when( 'wp_remote_post' )->alias(
            static function ( string $url, array $args ) use ( &$timeout ) {
                $timeout = $args['timeout'];
                return [
                    'response' => [ 'code' => 429 ],
                    'body'     => '{}',
                ];
            }
        );

        GeneratorModule::handle_generate( $this->make_request( 'long' ) );

        self::assertSame( 120, $timeout );
    }

    /**
     * A timeout is reported with its own code and a plain message, not raw cURL text.
     *
     * @since NEXT_VERSION
     * @return void
     */
    public function test_handle_generate_reports_a_timeout_clearly(): void {
        $this->stub_managed_proxy( 200, [] );
        Functions\when( 'wp_remote_post' )->justReturn(
            new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 120001 milliseconds with 0 bytes received' )
        );

        $response = GeneratorModule::handle_generate( $this->make_request( 'long' ) );

        self::assertSame( 502, $response->get_status() );
        self::assertSame( 'request_timeout', $response->data['code'] );
        self::assertSame( 'The request took too long to finish. Try again in a moment.', $response->data['message'] );
        self::assertStringNotContainsString( 'cURL', $response->data['message'] );
    }

    /**
     * Other transport failures are not mistaken for timeouts.
     *
     * @since NEXT_VERSION
     * @return void
     */
    public function test_handle_generate_keeps_other_transport_errors_as_provider_error(): void {
        $this->stub_managed_proxy( 200, [] );
        Functions\when( 'wp_remote_post' )->justReturn(
            new \WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host' )
        );

        $response = GeneratorModule::handle_generate( $this->make_request() );

        self::assertSame( 502, $response->get_status() );
        self::assertSame( 'provider_error', $response->data['code'] );
    }

    /**
     * Own-key sites get the same timeout and the same clear timeout error.
     *
     * @since NEXT_VERSION
     * @return void
     */
    public function test_handle_generate_applies_the_timeout_on_the_own_key_route(): void {
        $this->stub_managed_proxy( 200, [] );
        // An environment key is the simplest way to give the site its own key.
        putenv( 'CLAUDE_API_KEY=sk-ant-own' );
        $timeout = null;
        Functions\when( 'wp_remote_post' )->alias(
            static function ( string $url, array $args ) use ( &$timeout ) {
                $timeout = $args['timeout'];
                return new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 120001 milliseconds' );
            }
        );

        try {
            $response = GeneratorModule::handle_generate( $this->make_request( 'long' ) );
        } finally {
            putenv( 'CLAUDE_API_KEY' );
        }

        self::assertSame( 120, $timeout );
        self::assertSame( 'request_timeout', $response->data['code'] );
    }

    // ── scheduling (schedule_at) ──────────────────────────────────────────────

    /**
     * Stub the post type and the current user's publish capability.
     *
     * @param bool $can_publish Whether the user may publish posts.
     * @return void
     */
    private function stub_publish_capability( bool $can_publish ): void {
        Functions\when( 'get_post_type_object' )->justReturn(
            (object) [
                'cap' => (object) [
                    'create_posts'  => 'edit_posts',
                    'publish_posts' => 'publish_posts',
                ],
            ]
        );
        Functions\when( 'current_user_can' )->alias(
            static fn( string $capability ): bool => $can_publish && 'publish_posts' === $capability
        );
    }

    /**
     * A user who may not publish cannot schedule, and no credits are spent finding out.
     *
     * @return void
     */
    public function test_handle_generate_refuses_a_schedule_without_the_publish_capability_before_calling_the_provider(): void {
        $this->stub_managed_proxy( 200, [] );
        $this->stub_publish_capability( false );
        Functions\expect( 'wp_remote_post' )->never();

        $request = $this->make_request();
        $request->set_param( 'schedule_at', '2030-01-01T09:00' );
        $response = GeneratorModule::handle_generate( $request );

        self::assertSame( 403, $response->get_status() );
        self::assertSame( 'rest_cannot_publish', $response->data['code'] );
    }

    /**
     * A time that is in the past or not a date is refused before the provider is called.
     *
     * @return void
     */
    public function test_handle_generate_refuses_a_bad_schedule_before_calling_the_provider(): void {
        $this->stub_managed_proxy( 200, [] );
        $this->stub_publish_capability( true );
        Functions\when( '_n' )->alias( static fn( string $single, string $plural, int $number ) => 1 === $number ? $single : $plural );
        Functions\when( 'wp_timezone' )->alias( static fn(): \DateTimeZone => new \DateTimeZone( 'UTC' ) );
        Functions\expect( 'wp_remote_post' )->never();

        foreach ( [ '2020-01-01T09:00', 'next tuesday' ] as $bad ) {
            $request = $this->make_request();
            $request->set_param( 'schedule_at', $bad );
            $response = GeneratorModule::handle_generate( $request );

            self::assertSame( 400, $response->get_status(), $bad );
            self::assertSame( 'rest_invalid_param', $response->data['code'], $bad );
        }
    }

    /**
     * A time still ahead is saved as a scheduled post with both date fields.
     *
     * @return void
     */
    public function test_status_for_schedule_saves_a_future_time_as_scheduled(): void {
        Functions\when( '__' )->alias( fn( $s ) => $s );
        Functions\when( '_n' )->alias( static fn( string $single, string $plural, int $number ) => 1 === $number ? $single : $plural );
        Functions\when( 'wp_timezone' )->alias( static fn(): \DateTimeZone => new \DateTimeZone( 'UTC' ) );

        $now    = 1796904000; // 2026-12-10 12:00 UTC.
        $result = GeneratorModule::status_for_schedule( '2026-12-24T09:30', $now );

        self::assertSame( 'future', $result['status'] );
        self::assertSame( '2026-12-24 09:30:00', $result['post_dates']['post_date'] );
        self::assertSame( '2026-12-24 09:30:00', $result['post_dates']['post_date_gmt'] );
        self::assertFalse( $result['missed'] );
        self::assertSame( gmmktime( 9, 30, 0, 12, 24, 2026 ), $result['timestamp'] );
    }

    /**
     * A time that passed while the post was written becomes a draft, never an immediate publish.
     *
     * @return void
     */
    public function test_status_for_schedule_falls_back_to_a_draft_when_the_time_has_passed(): void {
        Functions\when( '__' )->alias( fn( $s ) => $s );
        Functions\when( '_n' )->alias( static fn( string $single, string $plural, int $number ) => 1 === $number ? $single : $plural );
        Functions\when( 'wp_timezone' )->alias( static fn(): \DateTimeZone => new \DateTimeZone( 'UTC' ) );

        // Chosen 10 minutes ahead, but the post took 11 minutes to write.
        $chosen = '2026-12-10T12:10';
        $later  = gmmktime( 12, 11, 0, 12, 10, 2026 );
        $result = GeneratorModule::status_for_schedule( $chosen, $later );

        self::assertSame( 'draft', $result['status'] );
        self::assertSame( [], $result['post_dates'] );
        self::assertTrue( $result['missed'] );
    }

    /**
     * No schedule requested means a plain draft and no notice.
     *
     * @return void
     */
    public function test_status_for_schedule_without_a_request_is_a_plain_draft(): void {
        $result = GeneratorModule::status_for_schedule( '' );

        self::assertSame( 'draft', $result['status'] );
        self::assertFalse( $result['missed'] );
    }

    public function test_build_prompt_keeps_the_text_the_generator_has_always_sent(): void {
        $expected = "Write a complete blog post with the following specifications:\n\n"
            . "Title: Winter\n"
            . "Keywords to include: soil, frost\n"
            . "Tone: warm\n"
            . "Length: approximately 300–500 words\n\n"
            . 'Write the post in Markdown. Use ## for main section headings and ### for sub-headings. '
            . 'Return only the post body — no title, no preamble, no code fence around the post.';

        self::assertSame( $expected, PostDrafting::build_prompt( 'Winter', 'soil, frost', 'warm', 'short' ) );
    }

    public function test_build_prompt_leaves_out_empty_keywords_and_defaults_to_medium(): void {
        $prompt = PostDrafting::build_prompt( 'Winter', '', 'warm', 'unknown' );

        self::assertStringNotContainsString( 'Keywords to include', $prompt );
        self::assertStringContainsString( 'approximately 600–900 words', $prompt );
    }

    /**
     * A German site gets a German draft without anyone setting a language (#1588).
     *
     * @since NEXT_VERSION
     * @return void
     */
    public function test_handle_generate_writes_in_the_site_language(): void {
        $this->stub_managed_proxy( 429, [ 'error' => 'Monthly limit reached' ] );
        Functions\when( 'get_locale' )->justReturn( 'de_DE' );

        $sent = null;
        Functions\when( 'wp_remote_post' )->alias(
            static function ( string $url, array $args ) use ( &$sent ) {
                $sent = json_decode( $args['body'], true );
                return [
                    'response' => [ 'code' => 429 ],
                    'body'     => '{}',
                ];
            }
        );

        GeneratorModule::handle_generate( $this->make_request() );

        self::assertIsArray( $sent );
        self::assertStringContainsString( 'Language: German', (string) json_encode( $sent ) );
    }
}
