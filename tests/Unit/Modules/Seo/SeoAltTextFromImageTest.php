<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Seo;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Plume\Modules\Seo\SeoModule;
use Plume\Telemetry\Telemetry;
use Plume\Tests\Helpers\WpdbStubFactory;
use Plume\Tests\Helpers\WorkerAnswers;
use PHPUnit\Framework\TestCase;

/**
 * SeoModule::generate_for_post() with the featured image sent for alt text (#1155).
 *
 * Option A: when the default provider can see images, the image goes with the one
 * SEO request. Otherwise the image provider gets a second, small alt text request.
 */
class SeoAltTextFromImageTest extends TestCase {

	private const THUMB_ID = 42;

	/**
	 * The featured image: the smallest JPEG around a text to look for.
	 */
	private const JPEG = "\xFF\xD8\xFF\xDA\x00\x02JPEGBYTES\xFF\xD9";

	private const SEO_JSON = [
		'meta_title'     => 'Herons of the Thames',
		'og_description' => 'Where to see herons.',
		'excerpt'        => 'A short walk.',
		'alt_text'       => 'Alt text guessed from the post',
	];

	/**
	 * How often the featured image's sizes were looked up, that is, a copy was started.
	 *
	 * @var int
	 */
	private int $image_reads = 0;

	/**
	 * Temporary uploads folder holding the featured image.
	 *
	 * @var string
	 */
	private string $uploads;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		\Plume\Tiers\WorkerConfig::reset_memo();
		WorkerAnswers::unreachable();
		// A successful managed call asks whether a region refusal is on record (RegionRefusal::clear_if_flagged()).
		Functions\when( 'get_transient' )->justReturn( false );
		global $wpdb;
		$wpdb = WpdbStubFactory::create(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Intentional test stub.
		$this->uploads = sys_get_temp_dir() . '/plume-alt-uploads-' . uniqid();
		mkdir( $this->uploads . '/2026/11', 0777, true );
		file_put_contents( $this->uploads . '/2026/11/heron-768x512.jpg', self::JPEG );
	}

	protected function tearDown(): void {
		foreach ( [ 'CLAUDE_API_KEY', 'OPENAI_API_KEY', 'GEMINI_API_KEY' ] as $env ) {
			putenv( $env . '=' );
		}
		unlink( $this->uploads . '/2026/11/heron-768x512.jpg' );
		rmdir( $this->uploads . '/2026/11' );
		rmdir( $this->uploads . '/2026' );
		rmdir( $this->uploads );
		Telemetry::reset();
		global $wpdb;
		$wpdb = WpdbStubFactory::create(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Intentional test stub.
		Monkey\tearDown();
		parent::tearDown();
	}

	// ── Replies ───────────────────────────────────────────────────────────────

	private static function claude_reply( string $text, int $in = 100, int $out = 50 ): array {
		return [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode(
				[
					'content' => [ [ 'type' => 'text', 'text' => $text ] ],
					'model'   => 'claude-sonnet-4-6',
					'usage'   => [ 'input_tokens' => $in, 'output_tokens' => $out ],
				]
			),
		];
	}

	private static function gemini_reply( string $text, int $in = 30, int $out = 10 ): array {
		return [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode(
				[
					'candidates'    => [ [ 'content' => [ 'parts' => [ [ 'text' => $text ] ] ] ] ],
					'usageMetadata' => [ 'promptTokenCount' => $in, 'candidatesTokenCount' => $out ],
				]
			),
		];
	}

	private static function ollama_reply( string $text, int $in = 80, int $out = 40 ): array {
		return [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode(
				[
					'message'           => [ 'content' => $text ],
					'prompt_eval_count' => $in,
					'eval_count'        => $out,
				]
			),
		];
	}

	private static function proxy_reply( string $text, int $in = 100, int $out = 50 ): array {
		return [
			'response' => [ 'code' => 200 ],
			'body'     => json_encode(
				[
					'content' => $text,
					'usage'   => [ 'input_tokens' => $in, 'output_tokens' => $out ],
				]
			),
		];
	}

	private static function http_error( int $code, array $body ): array {
		return [
			'response' => [ 'code' => $code ],
			'body'     => json_encode( $body ),
		];
	}

	// ── Site set-up ───────────────────────────────────────────────────────────

	/**
	 * Stub a post with a featured image and a site whose providers answer from a queue.
	 *
	 * @param array<string, mixed>                   $o        Options (see defaults below).
	 * @param array<int, array{url: string, body: array<string, mixed>}> $requests Receives each request sent.
	 * @return void
	 */
	private function stub_site( array $o, ?array &$requests ): void {
		$o = array_merge(
			[
				'default'        => 'claude',
				'image_provider' => 'gemini',
				'tier'           => 'pro_byok',
				'keys'           => [ 'claude' ],
				'site_token'     => '',
				'enabled'        => [ 'claude', 'openai', 'gemini' ],
				'thumb'          => self::THUMB_ID,
				'can_edit_image' => true,
				'image_mime'     => 'image/jpeg',
				'voice'          => [],
				'replies'        => [],
			],
			$o
		);

		$post               = new \stdClass();
		$post->ID           = 1;
		$post->post_title   = 'Herons of the Thames';
		$post->post_excerpt = '';
		$post->post_content = 'Grey herons fish along the river.';

		$env = [
			'claude' => 'CLAUDE_API_KEY',
			'openai' => 'OPENAI_API_KEY',
			'gemini' => 'GEMINI_API_KEY',
		];
		foreach ( $o['keys'] as $slug ) {
			putenv( $env[ $slug ] . '=test-key-' . $slug );
		}

		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'get_post_thumbnail_id' )->justReturn( $o['thumb'] );
		Functions\when( 'get_post_type' )->justReturn( 'attachment' );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'user_can' )->alias(
			fn( $user, $cap, $object_id ) => self::THUMB_ID === (int) $object_id ? $o['can_edit_image'] : true
		);
		Functions\when( 'get_locale' )->justReturn( 'en_GB' );
		Functions\when( 'wp_strip_all_tags' )->alias( fn( $s ) => $s );
		Functions\when( '__' )->alias( fn( $s ) => $s );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'sanitize_key' )->alias( fn( $v ) => $v );
		Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => trim( (string) $v ) );
		Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		$stored = WorkerAnswers::remembered( 'pro_managed' === $o['tier'] ? $o['tier'] : 'free', [], [ 'enabled_providers' => $o['enabled'] ] );
		Functions\when( 'get_option' )->alias(
			static function ( $key, $default = false ) use ( $o, $stored ) {
				return match ( $key ) {
					'plume_worker_config'    => $stored,
					'plume_default_provider' => $o['default'],
					'plume_image_provider'   => $o['image_provider'],
					'plume_site_tier'        => $o['tier'],
					'plume_site_token'       => $o['site_token'],
					'plume_provider_settings' => [],
					'plume_site_voice'       => $o['voice'],
					default                  => $default,
				};
			}
		);
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		// ProxyClient clears a stale site token on a 401.
		Functions\when( 'delete_option' )->justReturn( true );
		Functions\when( 'wp_remote_get' )->justReturn( new \WP_Error( 'http_request_failed', 'unreachable' ) );

		// The featured image: a medium_large JPEG small enough to send as it is.
		Functions\when( 'wp_get_upload_dir' )->justReturn( [ 'basedir' => $this->uploads ] );
		$this->image_reads = 0;
		Functions\when( 'image_get_intermediate_size' )->alias(
			function ( $id, $size ) {
				++$this->image_reads;
				return 'medium_large' === $size ? [ 'path' => '2026/11/heron-768x512.jpg' ] : false;
			}
		);
		Functions\when( 'get_attached_file' )->justReturn( false );
		Functions\when( 'wp_get_image_mime' )->justReturn( $o['image_mime'] );

		$requests = [];
		$replies  = $o['replies'];
		Functions\when( 'wp_remote_post' )->alias(
			static function ( $url, $args ) use ( &$requests, &$replies ) {
				$requests[] = [
					'url'  => $url,
					'body' => json_decode( $args['body'], true ),
				];
				$next = array_shift( $replies );
				return null === $next ? self::http_error( 500, [ 'error' => 'no reply queued' ] ) : $next;
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( fn( $r ) => $r['response']['code'] );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
	}

	private static function seo_json( array $overrides = [] ): string {
		return json_encode( array_merge( self::SEO_JSON, $overrides ) );
	}

	/**
	 * Whether any part of a request body carries the image bytes.
	 */
	private static function has_image( array $request ): bool {
		return str_contains( json_encode( $request['body'], JSON_UNESCAPED_SLASHES ), base64_encode( self::JPEG ) );
	}

	// ── When no image is sent ────────────────────────────────────────────────

	public function test_post_without_featured_image_sends_no_image(): void {
		$this->stub_site(
			[
				'thumb'   => 0,
				'replies' => [ self::claude_reply( self::seo_json() ) ],
			],
			$requests
		);

		$result = SeoModule::generate_for_post( 1, 1, 'admin_seo', true );

		$this->assertCount( 1, $requests );
		$this->assertFalse( self::has_image( $requests[0] ) );
		$this->assertSame( 'post', $result['alt_text_source'] );
		$this->assertFalse( $result['has_featured_image'] );
	}

	public function test_the_text_keys_carry_the_locale_code_for_an_unmapped_locale(): void {
		$this->stub_site( [ 'thumb' => 0, 'replies' => [ self::claude_reply( self::seo_json() ) ] ], $requests );
		Functions\when( 'get_locale' )->justReturn( 'ckb' );

		SeoModule::generate_for_post( 1, 1, 'admin_seo', true );

		$this->assertStringContainsString(
			'Write all four values in the language with the locale code ckb.',
			$requests[0]['body']['messages'][0]['content']
		);
	}

	public function test_no_image_is_sent_unless_asked_to_describe_it(): void {
		$this->stub_site( [ 'replies' => [ self::claude_reply( self::seo_json() ) ] ], $requests );

		$result = SeoModule::generate_for_post( 1, 1, 'editor_chat' );

		$this->assertCount( 1, $requests );
		$this->assertFalse( self::has_image( $requests[0] ) );
		$this->assertSame( 'post', $result['alt_text_source'] );
		$this->assertTrue( $result['has_featured_image'] );
	}

	public function test_no_image_is_sent_when_the_user_cannot_edit_the_image(): void {
		$this->stub_site(
			[
				'can_edit_image' => false,
				'replies'        => [ self::claude_reply( self::seo_json() ) ],
			],
			$requests
		);

		$result = SeoModule::generate_for_post( 1, 1, 'admin_seo', true );

		$this->assertCount( 1, $requests );
		$this->assertFalse( self::has_image( $requests[0] ) );
		$this->assertSame( 'post', $result['alt_text_source'] );
	}

	public function test_no_image_is_sent_when_no_usable_copy_can_be_made(): void {
		$this->stub_site(
			[
				'image_mime' => false,
				'replies'    => [ self::claude_reply( self::seo_json() ) ],
			],
			$requests
		);

		$result = SeoModule::generate_for_post( 1, 1, 'admin_seo', true );

		$this->assertCount( 1, $requests );
		$this->assertFalse( self::has_image( $requests[0] ) );
		$this->assertSame( 'post', $result['alt_text_source'] );
		$this->assertSame( 'Alt text guessed from the post', $result['alt_text'] );
	}

	// ── Option A: the image goes with the one SEO request ────────────────────

	public function test_default_provider_that_sees_images_gets_the_image_in_the_one_request(): void {
		$this->stub_site(
			[ 'replies' => [ self::claude_reply( self::seo_json( [ 'alt_text' => 'A grey heron standing in shallow water.' ] ) ) ] ],
			$requests
		);

		$result = SeoModule::generate_for_post( 1, 1, 'admin_seo', true );

		$this->assertCount( 1, $requests );
		$content = $requests[0]['body']['messages'][0]['content'];
		$this->assertSame( 'image', $content[0]['type'] );
		$this->assertSame( base64_encode( self::JPEG ), $content[0]['source']['data'] );
		$this->assertSame( 'image/jpeg', $content[0]['source']['media_type'] );
		$this->assertStringContainsString( 'About 125 characters', $content[1]['text'] );
		$this->assertStringContainsString( 'British English', $content[1]['text'] );
		$this->assertSame( 'image', $result['alt_text_source'] );
		$this->assertTrue( $result['has_featured_image'] );
		$this->assertSame( 'A grey heron standing in shallow water.', $result['alt_text'] );
		$this->assertSame( 150, $result['tokens_used'] );
	}

	public function test_the_post_locale_filter_sets_the_language_in_the_prompt(): void {
		Filters\expectApplied( 'plume_seo_post_locale' )->once()->with( 'en_GB', 1 )->andReturn( 'fr_FR' );
		$this->stub_site( [ 'replies' => [ self::claude_reply( self::seo_json() ) ] ], $requests );

		SeoModule::generate_for_post( 1, 1, 'admin_seo', true );

		$this->assertStringContainsString( 'French', $requests[0]['body']['messages'][0]['content'][1]['text'] );
	}

	public function test_a_site_voice_language_reaches_the_alt_text_instruction(): void {
		$this->stub_site(
			[
				'voice'   => [ 'language' => 'French' ],
				'replies' => [ self::claude_reply( self::seo_json() ) ],
			],
			$requests
		);

		SeoModule::generate_for_post( 1, 1, 'admin_seo', true );

		$text = $requests[0]['body']['messages'][0]['content'][1]['text'];
		$this->assertStringContainsString( 'Write in French.', $text );
		$this->assertStringNotContainsString( 'British English', $text );
	}

	public function test_the_text_keys_carry_the_language_with_no_image_sent(): void {
		$this->stub_site(
			[
				'thumb'   => 0,
				'replies' => [ self::claude_reply( self::seo_json() ) ],
			],
			$requests
		);
		Filters\expectApplied( 'plume_seo_post_locale' )->once()->with( 'en_GB', 1 );

		SeoModule::generate_for_post( 1, 1, 'admin_seo', true );

		$this->assertFalse( self::has_image( $requests[0] ) );
		$this->assertStringContainsString( 'Write all four values in British English.', $requests[0]['body']['messages'][0]['content'] );
	}

	public function test_the_text_keys_carry_the_language_when_the_image_is_not_described(): void {
		// The path every provider that cannot be sent an image takes, the WordPress
		// AI Client included: no image, so before this change nothing carried a language.
		$this->stub_site( [ 'replies' => [ self::claude_reply( self::seo_json() ) ] ], $requests );

		SeoModule::generate_for_post( 1, 1, 'editor_chat' );

		$this->assertFalse( self::has_image( $requests[0] ) );
		$this->assertStringContainsString( 'Write all four values in British English.', $requests[0]['body']['messages'][0]['content'] );
	}

	public function test_direct_http_400_retries_once_without_the_image(): void {
		$this->stub_site(
			[
				'replies' => [
					self::http_error( 400, [ 'error' => [ 'message' => 'Could not process image' ] ] ),
					self::claude_reply( self::seo_json() ),
				],
			],
			$requests
		);

		$result = SeoModule::generate_for_post( 1, 1, 'admin_seo', true );

		$this->assertCount( 2, $requests );
		$this->assertTrue( self::has_image( $requests[0] ) );
		$this->assertFalse( self::has_image( $requests[1] ) );
		$this->assertIsArray( $result );
		$this->assertSame( 'post', $result['alt_text_source'] );
		$this->assertSame( 'Alt text guessed from the post', $result['alt_text'] );
	}

	public function test_managed_provider_unavailable_retries_once_without_the_image(): void {
		$this->stub_site(
			[
				'tier'       => 'free',
				'keys'       => [],
				'site_token' => 'site-token',
				'replies'    => [
					self::http_error( 503, [ 'code' => 'provider_unavailable' ] ),
					self::proxy_reply( self::seo_json() ),
				],
			],
			$requests
		);

		$result = SeoModule::generate_for_post( 1, 1, 'admin_seo', true );

		$this->assertCount( 2, $requests );
		$this->assertTrue( self::has_image( $requests[0] ) );
		$this->assertFalse( self::has_image( $requests[1] ) );
		$this->assertSame( 'post', $result['alt_text_source'] );
	}

	/**
	 * Failures that have nothing to do with the image are never retried.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: array<int, mixed>, 2: string}>
	 */
	public static function errors_that_are_not_retried(): array {
		$managed = [
			'tier'       => 'free',
			'keys'       => [],
			'site_token' => 'site-token',
		];
		return [
			'managed, out of credits' => [ $managed, [ self::http_error( 429, [ 'error' => 'Monthly limit reached' ] ) ], 'rate_limit_exceeded' ],
			'managed, auth failed'    => [ $managed, [ self::http_error( 401, [ 'error' => 'Unauthorised' ] ) ], 'provider_error' ],
			'managed, other 503'      => [ $managed, [ self::http_error( 503, [ 'error' => 'Down' ] ) ], 'provider_error' ],
			'direct, auth failed'     => [ [], [ self::http_error( 401, [ 'error' => [ 'message' => 'Bad key' ] ] ) ], 'provider_error' ],
			'direct, timeout'         => [ [], [ new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) ], 'request_timeout' ],
		];
	}

	/**
	 * @dataProvider errors_that_are_not_retried
	 */
	public function test_other_failures_are_not_retried( array $site, array $replies, string $code ): void {
		$this->stub_site( array_merge( $site, [ 'replies' => $replies ] ), $requests );

		$result = SeoModule::generate_for_post( 1, 1, 'admin_seo', true );

		$this->assertCount( 1, $requests );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
	}

	public function test_a_site_that_is_not_registered_is_not_retried(): void {
		$this->stub_site(
			[
				'tier'    => 'free',
				'keys'    => [],
				'replies' => [],
			],
			$requests
		);

		$result = SeoModule::generate_for_post( 1, 1, 'admin_seo', true );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertLessThanOrEqual( 1, count( array_filter( $requests, fn( $r ) => str_contains( $r['url'], '/v1/chat' ) ) ) );
	}

	// ── Fallback: the image provider describes the image ─────────────────────

	public function test_image_provider_describes_the_image_when_the_default_provider_cannot(): void {
		$this->stub_site(
			[
				'default' => 'ollama',
				'keys'    => [ 'gemini' ],
				'replies' => [
					self::ollama_reply( self::seo_json(), 80, 40 ),
					self::gemini_reply( 'A grey heron standing in shallow water.', 30, 10 ),
				],
			],
			$requests
		);

		$result = SeoModule::generate_for_post( 1, 1, 'admin_seo', true );

		$this->assertCount( 2, $requests );
		$this->assertFalse( self::has_image( $requests[0] ) );
		$this->assertStringContainsString( 'generativelanguage.googleapis.com', $requests[1]['url'] );
		$parts = $requests[1]['body']['contents'][0]['parts'];
		$this->assertSame( base64_encode( self::JPEG ), $parts[0]['inline_data']['data'] );
		$this->assertStringContainsString( 'Herons of the Thames', $parts[1]['text'] );
		$this->assertSame( 'image', $result['alt_text_source'] );
		$this->assertSame( 'A grey heron standing in shallow water.', $result['alt_text'] );
		$this->assertSame( 160, $result['tokens_used'] );
	}

	public function test_managed_image_provider_call_is_an_seo_call_with_the_surface(): void {
		$this->stub_site(
			[
				'default'    => 'ollama',
				'tier'       => 'free',
				'keys'       => [],
				'site_token' => 'site-token',
				'replies'    => [
					self::ollama_reply( self::seo_json() ),
					self::proxy_reply( 'A grey heron.' ),
				],
			],
			$requests
		);

		$result = SeoModule::generate_for_post( 1, 1, 'admin_seo', true );

		$this->assertCount( 2, $requests );
		$this->assertSame( 'seo', $requests[1]['body']['feature'] );
		$this->assertSame( 'gemini', $requests[1]['body']['provider'] );
		$this->assertSame( 'admin_seo', $requests[1]['body']['surface'] ?? null );
		$this->assertTrue( self::has_image( $requests[1] ) );
		$this->assertSame( 'image', $result['alt_text_source'] );
	}

	public function test_both_calls_share_one_turn_id(): void {
		$active = new \ReflectionProperty( Telemetry::class, 'active' );
		$active->setValue( null, true );
		$ids = [ '11111111-2222-4333-8444-555555555555', '66666666-7777-4888-9999-aaaaaaaaaaaa' ];
		Functions\when( 'wp_generate_uuid4' )->alias( function () use ( &$ids ) {
			return array_shift( $ids ) ?? '00000000-0000-4000-8000-000000000000';
		} );
		$this->stub_site(
			[
				'default' => 'ollama',
				'keys'    => [ 'gemini' ],
				'replies' => [
					self::ollama_reply( self::seo_json() ),
					self::gemini_reply( 'A grey heron.' ),
				],
			],
			$requests
		);

		SeoModule::generate_for_post( 1, 1, 'admin_seo', true );

		$buffer = ( new \ReflectionProperty( Telemetry::class, 'buffer' ) )->getValue();
		$events = array_values( array_filter( $buffer, fn( $e ) => 'ai_request' === $e['name'] ) );
		$this->assertCount( 2, $events );
		$this->assertSame( '11111111-2222-4333-8444-555555555555', $events[0]['turn_id'] );
		$this->assertSame( $events[0]['turn_id'], $events[1]['turn_id'] );
		$this->assertSame( 'seo', $events[1]['feature'] );
	}

	public function test_disabled_managed_image_provider_is_not_used(): void {
		$this->stub_site(
			[
				'default'    => 'ollama',
				'tier'       => 'free',
				'keys'       => [],
				'site_token' => 'site-token',
				'enabled'    => [ 'claude' ],
				'replies'    => [ self::ollama_reply( self::seo_json() ) ],
			],
			$requests
		);

		$result = SeoModule::generate_for_post( 1, 1, 'admin_seo', true );

		$this->assertCount( 1, $requests );
		$this->assertSame( 'post', $result['alt_text_source'] );
	}

	/**
	 * With nowhere to send the image, it is not read or resized at all.
	 *
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function sites_with_no_vision_provider(): array {
		return [
			'image provider disabled on the managed service' => [
				[
					'tier'       => 'free',
					'keys'       => [],
					'site_token' => 'site-token',
					'enabled'    => [ 'claude' ],
				],
			],
			'unknown image provider setting'                 => [ [ 'image_provider' => 'bogus' ] ],
		];
	}

	/**
	 * @dataProvider sites_with_no_vision_provider
	 */
	public function test_no_image_copy_is_made_without_a_provider_that_can_take_it( array $site ): void {
		$this->stub_site(
			array_merge(
				$site,
				[
					'default' => 'ollama',
					'replies' => [ self::ollama_reply( self::seo_json() ) ],
				]
			),
			$requests
		);

		$result = SeoModule::generate_for_post( 1, 1, 'admin_seo', true );

		$this->assertSame( 0, $this->image_reads );
		$this->assertSame( 'post', $result['alt_text_source'] );
	}

	public function test_failed_image_provider_call_keeps_the_post_based_alt_text(): void {
		$this->stub_site(
			[
				'default' => 'ollama',
				'keys'    => [ 'gemini' ],
				'replies' => [
					self::ollama_reply( self::seo_json() ),
					self::http_error( 400, [ 'error' => [ 'message' => 'Bad image' ] ] ),
				],
			],
			$requests
		);

		$result = SeoModule::generate_for_post( 1, 1, 'admin_seo', true );

		$this->assertIsArray( $result );
		$this->assertSame( 'post', $result['alt_text_source'] );
		$this->assertSame( 'Alt text guessed from the post', $result['alt_text'] );
	}

	public function test_unknown_image_provider_setting_does_not_fail_generate(): void {
		$this->stub_site(
			[
				'default'        => 'ollama',
				'image_provider' => 'bogus',
				'replies'        => [ self::ollama_reply( self::seo_json() ) ],
			],
			$requests
		);

		$result = SeoModule::generate_for_post( 1, 1, 'admin_seo', true );

		$this->assertIsArray( $result );
		$this->assertSame( 'post', $result['alt_text_source'] );
	}

	// ── What the generate route answers ──────────────────────────────────────

	/**
	 * @return array<string, array{0: array<string, mixed>, 1: int, 2: string}>
	 */
	public static function failures_on_the_route(): array {
		return [
			'timeout'    => [ [ 'replies' => [ new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) ] ], 502, 'request_timeout' ],
			'no own key' => [ [ 'default' => 'openai', 'tier' => 'free', 'enabled' => [ 'claude' ] ], 422, 'provider_key_missing' ],
			'refused'    => [ [ 'replies' => [ self::http_error( 401, [ 'error' => [ 'message' => 'Bad key' ] ] ) ] ], 502, 'provider_error' ],
		];
	}

	/**
	 * @dataProvider failures_on_the_route
	 */
	public function test_a_failed_generate_answers_with_its_own_status_and_code( array $site, int $status, string $code ): void {
		$this->stub_site( $site, $requests );
		$request = new \WP_REST_Request( 'POST', '/plume/v1/seo/generate' );
		$request->set_param( 'post_id', 1 );

		$response = SeoModule::handle_generate( $request );

		$this->assertSame( $status, $response->get_status() );
		$this->assertSame( $code, $response->data['code'] );
		$this->assertNotSame( '', $response->data['message'] );
	}

	// ── Clean-up of the alt text ─────────────────────────────────────────────

	public function test_long_alt_text_is_cut_on_a_word_boundary(): void {
		$long = str_repeat( 'heron wading ', 15 ) . 'end.';
		$this->stub_site( [ 'replies' => [ self::claude_reply( self::seo_json( [ 'alt_text' => $long ] ) ) ] ], $requests );

		$alt = SeoModule::generate_for_post( 1, 1, 'admin_seo', true )['alt_text'];

		$this->assertLessThanOrEqual( 125, mb_strlen( $alt ) );
		$this->assertStringStartsWith( 'heron wading heron', $alt );
		$this->assertMatchesRegularExpression( '/(heron|wading)$/', $alt );
	}

	public function test_alt_text_up_to_150_characters_is_kept_whole(): void {
		$text = str_repeat( 'a', 139 ) . ' heron.';
		$this->stub_site( [ 'replies' => [ self::claude_reply( self::seo_json( [ 'alt_text' => $text ] ) ) ] ], $requests );

		$this->assertSame( $text, SeoModule::generate_for_post( 1, 1, 'admin_seo', true )['alt_text'] );
	}

	public function test_wrapping_quotes_and_a_leading_image_of_are_removed_and_the_full_stop_kept(): void {
		$this->stub_site(
			[
				'default' => 'ollama',
				'keys'    => [ 'gemini' ],
				'replies' => [
					self::ollama_reply( self::seo_json() ),
					self::gemini_reply( "```\n\"Image of a grey heron in the reeds.\"\n```" ),
				],
			],
			$requests
		);

		$this->assertSame( 'A grey heron in the reeds.', SeoModule::generate_for_post( 1, 1, 'admin_seo', true )['alt_text'] );
	}

	// ── One field at a time ──────────────────────────────────────────────────

	public function test_one_field_asks_for_and_returns_that_field_only(): void {
		$this->stub_site( [ 'replies' => [ self::claude_reply( self::seo_json() ) ] ], $requests );

		$result = SeoModule::generate_for_post( 1, 1, 'admin_seo', true, 'meta_title' );

		$this->assertCount( 1, $requests );
		$this->assertFalse( self::has_image( $requests[0] ), 'A title needs no picture.' );
		$prompt = $requests[0]['body']['messages'][0]['content'];
		$this->assertStringContainsString( 'exactly this one key', $prompt );
		$this->assertStringContainsString( 'Write the value in British English.', $prompt );
		$this->assertStringNotContainsString( '"og_description"', $prompt );
		$this->assertSame( [ 'meta_title', 'tokens_used' ], array_keys( $result ) );
		$this->assertSame( 'Herons of the Thames', $result['meta_title'] );
	}

	public function test_one_alt_text_goes_with_the_image_in_one_request(): void {
		$this->stub_site(
			[ 'replies' => [ self::claude_reply( '{"alt_text":"A grey heron in shallow water."}' ) ] ],
			$requests
		);

		$result = SeoModule::generate_for_post( 1, 1, 'admin_seo', true, 'alt_text' );

		$this->assertCount( 1, $requests );
		$this->assertTrue( self::has_image( $requests[0] ) );
		$this->assertSame( 'A grey heron in shallow water.', $result['alt_text'] );
		$this->assertSame( 'image', $result['alt_text_source'] );
		$this->assertArrayNotHasKey( 'meta_title', $result );
	}

	public function test_one_alt_text_from_the_image_provider_makes_no_seo_request(): void {
		$this->stub_site(
			[
				'default'  => 'ollama',
				'keys'     => [ 'gemini' ],
				'replies'  => [ self::gemini_reply( 'A grey heron in shallow water.' ) ],
			],
			$requests
		);

		$result = SeoModule::generate_for_post( 1, 1, 'admin_seo', true, 'alt_text' );

		$this->assertCount( 1, $requests );
		$this->assertTrue( self::has_image( $requests[0] ) );
		$this->assertSame( 'A grey heron in shallow water.', $result['alt_text'] );
		$this->assertSame( 'image', $result['alt_text_source'] );
	}

	public function test_one_alt_text_is_written_from_the_post_when_the_image_provider_fails(): void {
		$this->stub_site(
			[
				'default' => 'ollama',
				'keys'    => [ 'gemini' ],
				'replies' => [
					self::http_error( 400, [ 'error' => [ 'message' => 'Could not process image' ] ] ),
					self::ollama_reply( '{"alt_text":"Alt text guessed from the post"}' ),
				],
			],
			$requests
		);

		$result = SeoModule::generate_for_post( 1, 1, 'admin_seo', true, 'alt_text' );

		$this->assertCount( 2, $requests, 'The image provider is asked once, then the post is used.' );
		$this->assertFalse( self::has_image( $requests[1] ) );
		$this->assertSame( 'Alt text guessed from the post', $result['alt_text'] );
		$this->assertSame( 'post', $result['alt_text_source'] );
	}

	public function test_one_alt_text_uses_seo_request_when_there_is_no_featured_image(): void {
		$this->stub_site(
			[
				'thumb'   => 0,
				'replies' => [ self::claude_reply( '{"alt_text":"Alt text from post"}' ) ],
			],
			$requests
		);

		$result = SeoModule::generate_for_post( 1, 1, 'admin_seo', true, 'alt_text' );

		$this->assertCount( 1, $requests );
		$this->assertFalse( self::has_image( $requests[0] ) );
		$this->assertSame( 'Alt text from post', $result['alt_text'] );
		$this->assertSame( 'post', $result['alt_text_source'] );
		$this->assertFalse( $result['has_featured_image'] );
	}

	public function test_a_direct_call_for_an_unknown_field_sends_nothing(): void {
		$this->stub_site( [ 'replies' => [] ], $requests );

		$result = SeoModule::generate_for_post( 1, 1, 'admin_seo', true, 'slug' );

		$this->assertSame( 'invalid_field', $result->get_error_code() );
		$this->assertEmpty( $requests );
	}

	public function test_one_field_the_model_left_out_is_an_error_not_a_blank(): void {
		$this->stub_site( [ 'replies' => [ self::claude_reply( '{"meta_title":"   "}' ) ] ], $requests );

		$result = SeoModule::generate_for_post( 1, 1, 'admin_seo', true, 'meta_title' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'empty_suggestion', $result->get_error_code() );
	}
}
