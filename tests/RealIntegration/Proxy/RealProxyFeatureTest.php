<?php
/**
 * Real integration tests for the proxy (Trial/Pro-Managed) path.
 *
 * Routes AI calls through the real Cloudflare Worker. Tests chat, post drafting
 * and SEO features to verify the full proxy pipeline works for all features
 * that require the proxy tier, not just chat. These use the CI site's credits, so only the chat
 * check runs on a pull request.
 *
 * CI points them at the test service (the dev Worker), where the credits are reset first.
 *
 * SKIPPED when PLUME_CI_SITE_TOKEN is absent.
 *
 * @package Plume\Tests\RealIntegration\Proxy
 */

declare( strict_types=1 );

namespace Plume\Tests\RealIntegration\Proxy;

use Plume\Tests\RealIntegration\RealIntegrationTestCase;
use Plume\Tests\RealTasks\WorkerAllowance;
use Plume\Proxy\SiteRegistration;
use Plume\Tiers\TierConfig;

/**
 * @since 1.8.0
 */
class RealProxyFeatureTest extends RealIntegrationTestCase {

	/** @since 1.8.0 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		self::skip_without_proxy_token();
		self::reset_site_credits();
	}

	/**
	 * Start from zero, so a run never stops because earlier runs used the month's credits.
	 *
	 * Only the test service can do this. Anywhere else, or if it fails, the run says so and
	 * goes on with what is left.
	 *
	 * @since NEXT_VERSION
	 */
	private static function reset_site_credits(): void {
		$url = self::proxy_url();
		// set_aside() is never paired with restore() here: the count is meant to stay at zero.
		$problem = ( new WorkerAllowance( $url, (string) getenv( 'PLUME_CI_SITE_TOKEN' ) ) )->set_aside();
		if ( '' !== $problem ) {
			fwrite( STDOUT, "::warning::The test site's credits were not reset: {$problem}.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI test output.
		}
	}

	/**
	 * The Worker address with no trailing slash, or '' when PLUME_PROXY_URL is unset.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	private static function proxy_url(): string {
		return rtrim( (string) getenv( 'PLUME_PROXY_URL' ), '/' );
	}

	/**
	 * Address of every request the site sent during one test.
	 *
	 * @var string[]
	 */
	private array $requests = [];

	/** @since 1.8.0 */
	public function setUp(): void {
		parent::setUp();

		// Inject the real CI site token so ProxyClient sends valid Bearer auth.
		update_option( SiteRegistration::OPTION_TOKEN, getenv( 'PLUME_CI_SITE_TOKEN' ) ?: '' );

		$proxy_url = self::proxy_url();
		if ( '' !== $proxy_url ) {
			update_option( 'plume_proxy_url', $proxy_url );
		}

		// Plume credits, with no provider key of the run's in reach, so every call goes to the Worker.
		$this->activate_plume_credits( self::$editor_user_id );

		$this->requests = [];
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) {
				$this->requests[] = (string) $url;
				return $preempt;
			},
			10,
			3
		);
	}

	/**
	 * A reply alone does not show the route, because a key in reach would answer too.
	 */
	private function assert_went_through_the_worker(): void {
		$to_worker = array_filter(
			$this->requests,
			static fn( string $url ): bool => str_starts_with( $url, TierConfig::get_proxy_url() . '/v1/chat' )
		);
		$this->assertNotEmpty( $to_worker, 'No request reached the Worker. Sent to: ' . implode( ', ', $this->requests ) );
		$this->assertStringNotContainsString( 'api.anthropic.com', implode( ' ', $this->requests ) );
	}

	/**
	 * Chat via proxy (trial tier) returns real AI response.
	 *
	 * @since 1.8.0
	 */
	public function test_proxy_chat_returns_real_response(): void {
		wp_set_current_user( self::$editor_user_id );

		$create  = $this->rest_do( 'POST', '/plume/v1/conversations', [ 'title' => 'Proxy Chat Test' ] );
		$conv_id = $create->get_data()['id'];

		$response = $this->rest_do(
			'POST',
			"/plume/v1/conversations/{$conv_id}/messages",
			[
				'content'  => 'Reply with only the word "pong".',
				'provider' => 'claude',
				'model'    => self::CHEAP_MODEL,
			]
		);

		$data = $response->get_data();
		$this->assertSame(
			200,
			$response->get_status(),
			sprintf( 'Expected 200 from proxy, got %d. Body: %s', $response->get_status(), wp_json_encode( $data ) )
		);
		$this->assertNotEmpty( $data['content'] ?? '' );
		$this->assert_went_through_the_worker();
	}

	/**
	 * The "Write a post" starter via the proxy stages a draft for review. The starter ignores
	 * a requested model, so the brief asks for a short post to keep the call small.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_proxy_write_a_post_starter_stages_a_draft(): void {
		self::skip_in_core_set();
		wp_set_current_user( self::$editor_user_id );

		$create  = $this->rest_do( 'POST', '/plume/v1/conversations', [ 'title' => 'Starter Test' ] );
		$conv_id = $create->get_data()['id'];

		$response = $this->rest_do(
			'POST',
			"/plume/v1/conversations/{$conv_id}/messages",
			[
				'content' => 'Write a post about why automated tests matter, about 100 words.',
				'starter' => 'write_post',
			]
		);

		$data = $response->get_data();
		$this->assertSame(
			200,
			$response->get_status(),
			sprintf( 'Expected 200 from proxy, got %d. Body: %s', $response->get_status(), wp_json_encode( $data ) )
		);
		$this->assertSame( 'create', $data['pending_plan']['plan_type'] ?? '' );
		$this->assertNotEmpty( $data['pending_plan']['content'] ?? '' );
		$this->assert_went_through_the_worker();
	}

	/**
	 * SEO generator via proxy (trial tier) returns real meta content.
	 *
	 * @since 1.8.0
	 */
	public function test_proxy_seo_returns_real_meta(): void {
		self::skip_in_core_set();
		wp_set_current_user( self::$editor_user_id );

		$post_id = self::factory()->post->create(
			[
				'post_title'   => 'Proxy SEO test post',
				'post_content' => 'Content for SEO meta generation via the Plume proxy.',
				'post_status'  => 'draft',
				'post_author'  => self::$editor_user_id,
			]
		);

		$response = $this->rest_do(
			'POST',
			'/plume/v1/seo/generate',
			[ 'post_id' => $post_id ]
		);

		$this->assertNotSame( 403, $response->get_status(), 'Proxy trial tier must not block SEO.' );
		$this->assertSame(
			200,
			$response->get_status(),
			sprintf( 'SEO must return 200 via proxy, got %d.', $response->get_status() )
		);

		$data        = $response->get_data();
		$has_content = ! empty( $data['meta_title'] ?? '' )
			|| ! empty( $data['og_description'] ?? '' )
			|| ! empty( $data['excerpt'] ?? '' );
		$this->assertTrue( $has_content, 'Proxy SEO generate must return at least one non-empty SEO field.' );
		$this->assert_went_through_the_worker();
	}
}
