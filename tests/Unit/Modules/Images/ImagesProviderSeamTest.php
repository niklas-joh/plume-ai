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

/**
 * `make_image_provider()` is called in two places that cannot take a throw:
 * `handle_generate()` calls it outside any try, above the key gate, and
 * `image_provider_status()` calls it while the Images screen's assets are enqueued,
 * where a throw is a fatal rather than a REST error.
 *
 * Both cases are reachable without the WordPress AI Client: a stored slug the factory
 * does not recognise gets there today, because both write paths for
 * `plume_image_provider` only sanitise the value, and a stored `wp_ai` reaches the
 * adapter seam's own refusal. The adapter turns the second case into the normal
 * answer for a site with no AI provider configured, so these tests pin the behaviour
 * the adapter depends on.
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
		$this->assertSame( 'image_provider_unknown', $response->get_data()['code'] );
		$this->assertStringNotContainsString( 'not-a-provider', (string) $response->get_data()['message'] );
	}

	/**
	 * The adapter seam's own refusal is surfaced with its message, code and status.
	 *
	 * A stored `wp_ai` resolves to the AI Client slug unchanged, so this exercises
	 * `make_ai_client_provider()`, which throws a ProviderException written for the
	 * site owner to read.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_ai_client_refusal_is_surfaced(): void {
		$this->store_image_provider( 'wp_ai' );

		$response = ImagesModule::handle_generate( $this->request() );

		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'ai_client_unavailable', $response->get_data()['code'] );
		$this->assertNotSame( '', (string) $response->get_data()['message'] );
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
		$this->assertSame( 'image_key_missing', $response->get_data()['code'] );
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
		$this->assertFalse( $status['hasKey'] );
	}

	/**
	 * The status for a normal configuration is unchanged by the switch of method.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_status_is_unchanged_for_a_normal_configuration(): void {
		putenv( 'OPENAI_API_KEY=sk-test' );
		$this->store_image_provider( 'openai' );

		$method = new \ReflectionMethod( ImagesModule::class, 'image_provider_status' );
		$status = $method->invoke( null );

		$this->assertSame( 'OpenAI', $status['label'] );
		$this->assertTrue( $status['hasKey'] );
	}
}
