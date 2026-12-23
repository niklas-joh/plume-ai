<?php
/**
 * Unit tests for the low-credits warning on a site with a provider connected in WordPress.
 *
 * @package Plume\Tests\Unit\Providers
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Providers;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Tiers\CreditStatus;
use Plume\Tiers\WorkerConfig;

/**
 * A connected provider does not quieten the warning, because chat's own messages spend credits.
 *
 * Runs in separate processes because stubbing `wp_ai_client_prompt` makes it a real global for
 * the rest of the PHPUnit process, which would make `function_exists()` true for every later test
 * that expects the AI Client to be absent.
 *
 * @since NEXT_VERSION
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class TextRouteDisplayTest extends TestCase {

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

	public function test_the_warning_stays_when_a_provider_is_connected_because_chat_messages_use_credits(): void {
		Functions\when( 'wp_ai_client_prompt' )->justReturn( null );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'get_option' )->alias(
			static fn( $key, $default = false ) => 'plume_site_used' === $key
				? [
					'month' => gmdate( 'Y-m' ),
					'used'  => 85,
				]
				: ( 'plume_wp_ai_text_available' === $key
					? [
						'at' => time() - 60,
						'ok' => true,
					]
					: $default )
		);

		$this->assertTrue( CreditStatus::for_user()['is_low'] );
		$this->assertTrue( CreditStatus::from_usage( [ 'used' => 85, 'limit' => 100 ] )['is_low'] );
	}
}
