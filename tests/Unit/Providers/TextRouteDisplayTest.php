<?php
/**
 * Unit tests for the screens that say whether a one-shot text request spends credits.
 *
 * @package Plume\Tests\Unit\Providers
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Providers;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Content\CalendarSuggestionsRestController;
use Plume\Tiers\CreditStatus;
use Plume\Tiers\WorkerConfig;

/**
 * Covers the credit status for one-shot text screens (the Generator) and the Calendar's cost line
 * on a site with a provider connected in WordPress, and that chat is left as it was.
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

	/**
	 * Stub a keyless free site with 85 of 100 credits used.
	 *
	 * @param array<string, mixed>|null $kept Stored text availability answer, or null for none.
	 * @param string                    $tier Site tier.
	 */
	private function stub_site( ?array $kept, string $tier = 'free' ): void {
		Functions\when( 'wp_ai_client_prompt' )->justReturn( null );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_user_meta' )->justReturn( '85' );
		Functions\when( 'get_transient' )->justReturn( 100 );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'get_option' )->alias(
			static function ( $key, $default = false ) use ( $kept, $tier ) {
				if ( 'plume_site_tier' === $key ) {
					return $tier;
				}
				if ( 'plume_wp_ai_text_available' === $key && null !== $kept ) {
					return $kept;
				}
				return $default;
			}
		);
	}

	/**
	 * @return array{at: int, ok: bool}
	 */
	private function recent_yes(): array {
		return [
			'at' => time() - 60,
			'ok' => true,
		];
	}

	public function test_a_one_shot_text_screen_is_not_low_when_a_connected_provider_writes_the_text(): void {
		$this->stub_site( $this->recent_yes() );

		$this->assertFalse( CreditStatus::for_one_shot_text()['is_low'] );
		$this->assertSame( 85, CreditStatus::for_one_shot_text()['percent_used'], 'the figure is the real counter' );
	}

	public function test_chat_is_still_low_on_the_same_site_because_chat_never_uses_the_connected_provider(): void {
		$this->stub_site( $this->recent_yes() );

		$this->assertTrue( CreditStatus::for_user()['is_low'] );
		$this->assertTrue( CreditStatus::from_usage( [ 'used' => 85, 'limit' => 100 ] )['is_low'] );
	}

	public function test_a_one_shot_text_screen_is_low_when_nothing_is_connected_or_the_answer_is_old(): void {
		foreach ( [ null, [ 'at' => time() - 2 * DAY_IN_SECONDS, 'ok' => true ], [ 'at' => time() - 60, 'ok' => false ] ] as $kept ) {
			$this->stub_site( $kept );
			$this->assertTrue( CreditStatus::for_one_shot_text()['is_low'] );
		}
	}

	public function test_the_calendar_says_no_credits_when_a_connected_provider_writes_the_ideas(): void {
		$this->stub_site( $this->recent_yes() );

		$this->assertSame( 0, CalendarSuggestionsRestController::estimated_credits() );
		$this->assertTrue( CalendarSuggestionsRestController::writes_through_connected_provider() );
	}

	public function test_the_calendar_keeps_the_credit_estimate_when_nothing_is_connected(): void {
		$this->stub_site( null );

		$this->assertSame( 3, CalendarSuggestionsRestController::estimated_credits() );
		$this->assertFalse( CalendarSuggestionsRestController::writes_through_connected_provider() );
	}

	public function test_an_own_key_site_reads_as_own_and_not_connected(): void {
		putenv( 'CLAUDE_API_KEY=sk-test' );
		$this->stub_site( $this->recent_yes() );

		$this->assertSame( 0, CalendarSuggestionsRestController::estimated_credits() );
		$this->assertFalse( CalendarSuggestionsRestController::writes_through_connected_provider() );
	}
}
