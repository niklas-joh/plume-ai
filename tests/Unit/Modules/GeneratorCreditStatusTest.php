<?php
/**
 * The Generator screen asks the one-shot text check for its credit status, not the chat one.
 *
 * @package Plume\Tests\Unit\Modules
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Modules\Generator\GeneratorModule;
use Plume\Tiers\WorkerConfig;

if ( ! defined( 'PLUME_DIR' ) ) {
	define( 'PLUME_DIR', dirname( __DIR__, 3 ) . '/' );
}
if ( ! defined( 'PLUME_URL' ) ) {
	define( 'PLUME_URL', 'http://example.test/wp-content/plugins/plume/' );
}
if ( ! defined( 'PLUME_VERSION' ) ) {
	define( 'PLUME_VERSION', '0.0.0-test' );
}

/**
 * A site that writes through a provider connected in WordPress spends no credits on the
 * Generator, so its localised credit status must not say they are running low, while the
 * same site's chat status (`CreditStatus::for_user()`) still does.
 *
 * Runs in separate processes because stubbing `wp_ai_client_prompt` makes it a real global
 * for the rest of the PHPUnit process, which would make `function_exists()` true for every
 * later test that expects the AI Client to be absent.
 *
 * @since NEXT_VERSION
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class GeneratorCreditStatusTest extends TestCase {

	/** @var array<string, mixed>|null Captured plumeData payload. */
	private ?array $localised = null;

	/** @var string|false Original CLAUDE_API_KEY environment value. */
	private string|false $original_env;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		WorkerConfig::reset_memo();
		$this->original_env = getenv( 'CLAUDE_API_KEY' );
		putenv( 'CLAUDE_API_KEY' );

		Functions\stubs(
			[
				'wp_enqueue_script'          => null,
				'wp_enqueue_style'           => null,
				'wp_set_script_translations' => true,
				'wp_create_nonce'            => 'nonce',
				'rest_url'                   => 'http://example.test/wp-json/plume/v1',
				'esc_url_raw'                => null,
				'get_bloginfo'               => 'Test site',
				'current_user_can'           => true,
				'wp_unslash'                 => null,
				'__'                         => null,
				'get_current_user_id'        => 1,
				'get_user_meta'              => '85',
				'get_transient'              => false,
				'set_transient'              => true,
				'wp_get_global_settings'     => [],
				'wp_get_registered_image_subsizes' => [],
				'wp_timezone_string'         => 'UTC',
			]
		);
		$post_type = new \WP_Post_Type();
		$post_type->cap          = (object) [
			'create_posts'  => 'edit_posts',
			'publish_posts' => 'publish_posts',
		];
		$post_type->labels       = (object) [ 'singular_name' => 'Page' ];
		$post_type->show_in_rest = true;
		$post_type->rest_base    = '';
		Functions\when( 'get_post_type_object' )->justReturn( $post_type );
		// The Generator's content type list reads this for each allowed type besides post.
		Functions\when( 'post_type_supports' )->justReturn( true );
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => strtolower( (string) $v ) );
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'admin_url' )->alias( static fn( string $path = '' ): string => 'http://example.test/wp-admin/' . $path );
		Functions\when( 'wp_ai_client_prompt' )->justReturn( null );
		Functions\when( 'get_option' )->alias(
			static fn( $key, $default = false ) => 'plume_wp_ai_text_available' === $key
				? [
					'at' => time() - 60,
					'ok' => true,
				]
				: $default
		);
		Functions\when( 'wp_localize_script' )->alias(
			function ( string $handle, string $name, array $data ): void {
				$this->localised = $data;
			}
		);
	}

	protected function tearDown(): void {
		unset( $_GET['page'] );
		if ( false === $this->original_env ) {
			putenv( 'CLAUDE_API_KEY' );
		} else {
			putenv( 'CLAUDE_API_KEY=' . $this->original_env );
		}
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_the_generator_is_not_low_on_credits_when_a_connected_provider_writes_the_text(): void {
		$_GET['page'] = 'plume-generator';

		GeneratorModule::enqueue_assets( 'hook' );

		$this->assertIsArray( $this->localised );
		$this->assertSame( 85, $this->localised['creditStatus']['percent_used'] );
		$this->assertFalse( $this->localised['creditStatus']['is_low'] );
	}
}
