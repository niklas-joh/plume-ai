<?php
/**
 * Tests that GeneratorModule uses CreditStatus::for_one_shot_text(), not for_user().
 *
 * Runs in separate processes because stubbing `wp_ai_client_prompt` makes it a real
 * global for the rest of the PHPUnit process.
 *
 * @package Plume\Tests\Unit\Modules\Generator
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Generator;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Modules\Generator\GeneratorModule;
use Plume\Tiers\WorkerConfig;

/**
 * Verifies that the Generator uses CreditStatus::for_one_shot_text() — not for_user() — at
 * both call sites: script_data()['creditStatus'] and the generate response's credit_status.
 *
 * The two methods only differ when a connected WordPress provider is active: for_one_shot_text()
 * returns is_low = false (the screen spends no credits), while for_user() returns is_low = true
 * at 85% usage. The setup below puts the site in that state.
 *
 * The separate-process tags must sit here, on the class: PHPUnit ignores them in the file
 * docblock above, and the stub of `wp_ai_client_prompt` would then leak into every later test.
 *
 * @since NEXT_VERSION
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class GeneratorOneShotTextTest extends TestCase {

	/** @var string|false Original CLAUDE_API_KEY environment value. */
	private string|false $original_env;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		WorkerConfig::reset_memo();
		$this->original_env = getenv( 'CLAUDE_API_KEY' );
		putenv( 'CLAUDE_API_KEY' );
	}

	protected function tearDown(): void {
		if ( false === $this->original_env ) {
			putenv( 'CLAUDE_API_KEY' );
		} else {
			putenv( 'CLAUDE_API_KEY=' . $this->original_env );
		}
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Stub a keyless free site at 85% credits with a connected display state.
	 *
	 * The stored text answer is 10 minutes old: stale for the 5-min request cache TTL
	 * (so a generate call re-probes and falls back to the managed route), but within
	 * the 1-day display TTL (so text_route() still returns 'connected' for screens).
	 * With 85% >= 80% (LOW_CREDITS_THRESHOLD), for_user() is_low = true while
	 * for_one_shot_text() is_low = false (not metered on the connected route).
	 */
	private function stub_connected_display_state(): void {
		$kept = [
			'at' => time() - 10 * MINUTE_IN_SECONDS,
			'ok' => true,
		];

		Functions\when( 'wp_ai_client_prompt' )->justReturn( null );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_user_meta' )->justReturn( '85' );
		Functions\when( 'get_transient' )->alias(
			static function ( string $key ) {
				if ( str_starts_with( $key, 'plume_credit_limit_' ) ) {
					return 100;
				}
				return false;
			}
		);
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'update_option' )->justReturn( true );
		Functions\when( 'get_option' )->alias(
			static function ( string $key, $default = null ) use ( $kept ) {
				if ( 'plume_site_tier' === $key ) {
					return 'free';
				}
				if ( 'plume_default_provider' === $key ) {
					return 'claude';
				}
				if ( 'plume_site_token' === $key ) {
					return 'site-token';
				}
				if ( 'plume_wp_ai_text_available' === $key ) {
					return $kept;
				}
				// No extra content types, so the form list holds only the post entry.
				if ( 'plume_allowed_post_types' === $key ) {
					return [];
				}
				return $default;
			}
		);
	}

	/**
	 * script_data()['creditStatus'] is not low when a connected provider writes the text.
	 *
	 * If this call site were changed to CreditStatus::for_user() it would return is_low = true,
	 * which is what this test catches.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_script_data_credit_status_is_not_low_when_a_connected_provider_writes_text(): void {
		$this->stub_connected_display_state();

		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce' );
		Functions\when( 'rest_url' )->justReturn( 'http://localhost/wp-json/plume/v1' );
		Functions\when( 'esc_url_raw' )->alias( fn( $url ) => (string) $url );
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'admin_url' )->justReturn( 'http://localhost/wp-admin/' );
		Functions\when( 'wp_timezone_string' )->justReturn( 'UTC' );
		Functions\when( 'get_post_type_object' )->justReturn( null );
		Functions\when( 'get_bloginfo' )->justReturn( 'Test Site' );

		$data = GeneratorModule::script_data();

		$this->assertIsArray( $data['creditStatus'], 'creditStatus must not be null on a metered free site' );
		$this->assertSame( 85, $data['creditStatus']['percent_used'], 'the real usage counter is preserved' );
		$this->assertFalse(
			$data['creditStatus']['is_low'],
			'is_low must be false for one-shot text written through the connected provider; for_user() would return true at 85%'
		);
	}

	/**
	 * The generate response's credit_status is not low when a connected provider writes the text.
	 *
	 * If the call sites in finalise() were changed to CreditStatus::for_user() they would return
	 * is_low = true in the response body, which is what this test catches.
	 *
	 * Setup: the managed service handles the actual request (the probe fires and returns false,
	 * since the 10-min-old answer is past the 5-min request cache TTL), while the display still
	 * reads 'connected' (the same answer is within the 1-day display TTL).
	 *
	 * @since NEXT_VERSION
	 */
	public function test_generate_response_credit_status_is_not_low_when_a_connected_provider_writes_text(): void {
		$this->stub_connected_display_state();

		Functions\when( '__' )->alias( fn( $s ) => $s );
		Functions\when( 'has_blocks' )->justReturn( false );
		Functions\when( 'sanitize_key' )->alias( fn( $v ) => $v );
		Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
		Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => $v );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'get_bloginfo' )->justReturn( 'Test Site' );
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'wp_remote_get' )->justReturn( new \WP_Error( 'http_request_failed', 'unreachable' ) );
		Functions\when( 'wp_remote_post' )->justReturn(
			[
				'response' => [ 'code' => 200 ],
				'body'     => json_encode(
					[
						'content'         => '## Test Post' . "\n\n" . 'Post body.',
						'credits_charged' => 0,
						'model'           => 'claude-sonnet-4-6',
						'usage'           => [ 'input_tokens' => 100, 'output_tokens' => 50 ],
					]
				),
			]
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] );
		Functions\when( 'wp_kses_post' )->alias( fn( $v ) => $v );
		Functions\when( 'wp_insert_post' )->justReturn( 42 );
		Functions\when( 'get_edit_post_link' )->justReturn( 'http://localhost/wp-admin/post.php?post=42' );

		$request = new \WP_REST_Request( 'POST' );
		$request->set_param( 'title', 'Test Post' );
		$request->set_param( 'keywords', '' );
		$request->set_param( 'tone', 'professional' );
		$request->set_param( 'length', 'short' );

		$response = GeneratorModule::handle_generate( $request );

		$this->assertSame( 201, $response->get_status(), 'the generation must succeed for credit_status to be in the response' );
		$this->assertIsArray( $response->data['credit_status'], 'credit_status must not be null on a metered free site' );
		$this->assertSame( 85, $response->data['credit_status']['percent_used'], 'the real usage counter is preserved' );
		$this->assertFalse(
			$response->data['credit_status']['is_low'],
			'is_low must be false for one-shot text written through the connected provider; for_user() would return true at 85%'
		);
	}
}
