<?php
/**
 * Tests: a provider the factory cannot build must not become a 500 or a fatal.
 *
 * @package Plume\Tests\Unit\Modules\Images
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Images;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Modules\Images\ImagesModule;
use Plume\Providers\ProviderException;

/**
 * `make_image_provider()` is called in two places that cannot take a throw:
 * `handle_generate()` calls it outside any try, above the key gate, and
 * `image_provider_status()` calls it while the Images screen's assets are enqueued,
 * where a throw is a fatal rather than a REST error.
 *
 * Both cases are reachable without the WordPress AI Client. A stored slug the factory
 * does not recognise can be left in the option by an earlier version or by other code;
 * the settings route validates what it writes. A stored `wp_ai`
 * reaches the adapter seam's own refusal. Once the adapter lands, the second case
 * becomes the normal answer for a site with no AI provider configured, so these tests
 * pin the behaviour it depends on.
 *
 * @since NEXT_VERSION
 */
class ImagesProviderSeamTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubs(
			[
				'get_current_user_id' => 7,
				'__'                  => null,
				'esc_html__'          => null,
				// image_provider_status() also asks whether to offer the Connectors link.
				// Not reached on a site without the AI Client, but a test run in a process
				// that defines `wp_ai_client_prompt` would reach it.
				'current_user_can'    => false,
				'admin_url'           => static fn( string $path = '' ) => 'https://example.test/wp-admin/' . $path,
			]
		);
	}

	protected function tearDown(): void {
		putenv( 'OPENAI_API_KEY' );
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Stub get_option() so only the image provider option has a value.
	 *
	 * @param string $slug Value stored in `plume_image_provider`.
	 */
	private function store_image_provider( string $slug ): void {
		Functions\when( 'get_option' )->alias(
			static fn( string $name, $default = false ) => 'plume_image_provider' === $name ? $slug : $default
		);
	}

	/**
	 * Build a minimal generate request.
	 *
	 * @return \WP_REST_Request
	 */
	private function request(): \WP_REST_Request {
		$request = new \WP_REST_Request( 'POST', '/plume/v1/images/generate' );
		$request->set_body_params(
			[
				'prompt'       => 'a lighthouse at dusk',
				'aspect_ratio' => '1:1',
				'count'        => 1,
			]
		);
		return $request;
	}

	/**
	 * Map a seam exception through the private helper under test.
	 *
	 * @param ProviderException $e Exception to map.
	 * @return \WP_REST_Response
	 */
	private function map_seam_error( ProviderException $e ): \WP_REST_Response {
		$method = new \ReflectionMethod( ImagesModule::class, 'provider_seam_error' );

		return $method->invoke( null, $e );
	}

	/**
	 * A stored slug the factory does not recognise answers 422, not a 500.
	 *
	 * `make()` throws \InvalidArgumentException for it, whose message names the slug
	 * and is a developer string, so the owner gets the generic sentence instead.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_unknown_stored_provider_answers_422(): void {
		$this->store_image_provider( 'not-a-provider' );

		$response = ImagesModule::handle_generate( $this->request() );

		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'image_provider_unknown', $response->data['code'] );
		$this->assertStringNotContainsString( 'not-a-provider', (string) $response->data['message'] );
	}

	/**
	 * The adapter seam's own refusal is surfaced with its message, code and status.
	 *
	 * A chosen AI that is no longer connected reaches `make_ai_client_provider()`, which
	 * throws a ProviderException written for the site owner to read.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_ai_client_refusal_is_surfaced(): void {
		$this->store_image_provider( 'wp:openrouter' );

		$response = ImagesModule::handle_generate( $this->request() );

		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'ai_client_unavailable', $response->data['code'] );
		$this->assertNotSame( '', (string) $response->data['message'] );
	}

	/**
	 * With nothing chosen the owner is told to choose, and no AI is asked.
	 */
	public function test_nothing_chosen_answers_422(): void {
		putenv( 'GEMINI_API_KEY' );
		$this->store_image_provider( '' );

		$response = ImagesModule::handle_generate( $this->request() );

		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'image_ai_not_chosen', $response->data['code'] );
		$this->assertStringContainsString( 'Choose one', $response->data['message'] );
	}

	/**
	 * A provider that does build still reaches the key gate below the guard.
	 *
	 * Without this the guard could swallow the happy path and every site would get
	 * the same error, which the two tests above would not notice.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_a_buildable_provider_reaches_the_key_gate(): void {
		putenv( 'OPENAI_API_KEY' );
		$this->store_image_provider( 'openai' );

		$response = ImagesModule::handle_generate( $this->request() );

		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'image_key_missing', $response->data['code'] );
	}

	/**
	 * An unexpected factory error answers 500, not a PHP fatal.
	 *
	 * The \Throwable arm is a defensive safety net — exercised here by making
	 * get_option() throw from resolve_image_slug() with an unexpected exception.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_unexpected_factory_error_answers_500(): void {
		Functions\when( 'get_option' )->alias(
			static function ( string $name, $default = false ) {
				if ( 'plume_image_provider' === $name ) {
					throw new \RuntimeException( 'DB connection lost' );
				}
				return $default;
			}
		);

		$response = ImagesModule::handle_generate( $this->request() );

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'unexpected_error', $response->data['code'] );
	}

	/**
	 * A seam error whose code is on the allow-list keeps its own message.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_an_allowed_code_keeps_its_message(): void {
		$response = $this->map_seam_error(
			new ProviderException( 'The WordPress AI Client is not available on this site.', 'wp_ai', 422, [], null, 'ai_client_unavailable' )
		);

		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'ai_client_unavailable', $response->data['code'] );
		$this->assertSame( 'The WordPress AI Client is not available on this site.', $response->data['message'] );
	}

	/**
	 * A seam error whose code is not on the allow-list loses its message.
	 *
	 * This is what stops a future provider passing an upstream API's words to a REST
	 * caller. The code is still returned, because the screen switches on it.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_an_unlisted_code_gets_the_generic_message(): void {
		$response = $this->map_seam_error(
			new ProviderException( 'Upstream said: invalid organisation 12345', 'wp_ai', 500, [], null, 'some_future_code' )
		);

		$this->assertSame( 'some_future_code', $response->data['code'] );
		$this->assertStringNotContainsString( 'Upstream', $response->data['message'] );
		$this->assertStringContainsString( 'Plume AI', $response->data['message'] );
	}

	/**
	 * A status the constructor never set is clamped to 422, not returned as 0.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_an_invalid_status_is_clamped(): void {
		$this->assertSame(
			422,
			$this->map_seam_error( new ProviderException( 'x', 'wp_ai', 0, [], null, 'ai_client_unavailable' ) )->get_status()
		);
		$this->assertSame(
			422,
			$this->map_seam_error( new ProviderException( 'x', 'wp_ai', 302, [], null, 'ai_client_unavailable' ) )->get_status()
		);
		$this->assertSame(
			503,
			$this->map_seam_error( new ProviderException( 'x', 'wp_ai', 503, [], null, 'ai_client_unavailable' ) )->get_status()
		);
	}

	/**
	 * An exception with no code at all still gets a code the screen can switch on.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_a_missing_code_falls_back(): void {
		$this->assertSame(
			'image_provider_unavailable',
			$this->map_seam_error( new ProviderException( 'x', 'wp_ai', 422 ) )->data['code']
		);
	}

	/**
	 * The enqueue-time status survives a slug the factory cannot build.
	 *
	 * This ran through make_image_provider()->get_slug() before, so the same stored
	 * value was a fatal while the Images screen's assets were enqueued.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_status_survives_an_unbuildable_slug(): void {
		$this->store_image_provider( 'not-a-provider' );

		$method = new \ReflectionMethod( ImagesModule::class, 'image_provider_status' );
		$status = $method->invoke( null );

		$this->assertSame( 'Not-a-provider', $status['label'] );
		$this->assertFalse( $status['ready'] );
	}

	/**
	 * The Images screen is told which AI will make pictures and that it is not the recommended one.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_status_says_which_ai_makes_pictures(): void {
		putenv( 'OPENAI_API_KEY=sk-test' );
		$this->store_image_provider( 'openai' );

		$method = new \ReflectionMethod( ImagesModule::class, 'image_provider_status' );
		$status = $method->invoke( null );

		$this->assertSame( 'OpenAI', $status['label'] );
		$this->assertTrue( $status['ready'] );
		$this->assertFalse( $status['viaWordPress'] );
		$this->assertFalse( $status['recommended'] );
	}

	/**
	 * The status carries what the Images screen needs to offer the Connectors link, and
	 * says nothing is on offer on a site without the AI Client.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_status_carries_the_provider_prompt(): void {
		$this->store_image_provider( 'gemini' );

		$method = new \ReflectionMethod( ImagesModule::class, 'image_provider_status' );
		$status = $method->invoke( null );

		$this->assertArrayHasKey( 'providerPrompt', $status );
		$this->assertSame( [ 'show', 'url' ], array_keys( $status['providerPrompt'] ) );
	}
}
