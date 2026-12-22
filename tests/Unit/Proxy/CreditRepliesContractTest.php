<?php
/**
 * The plugin reads the monthly credit count from the replies the service really sends.
 *
 * The replies come from plume-proxy/test/contract/credit-replies.json, which a
 * Worker test writes from the real handlers. A renamed or retyped credit field on
 * either side fails here or there.
 *
 * A unit test on purpose, although it fakes several WordPress functions: the
 * integration job does not run for a change to the Worker alone, which is when
 * this has to run.
 *
 * @package Plume\Tests\Unit\Proxy
 * @since NEXT_VERSION
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Proxy;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Providers\ClaudeProvider;
use Plume\Providers\CompletionRequest;
use Plume\Proxy\ProxyClient;
use Plume\Proxy\SiteRegistration;
use Plume\Tiers\UsageBreakdown;
use Plume\Tiers\UsageTracker;

final class CreditRepliesContractTest extends TestCase {

	/** @var mixed What the plugin has stored as the site's count. */
	private mixed $stored = false;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->stored = false;
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v ) => json_encode( $v ) );
		Functions\when( 'is_wp_error' )->alias( static fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'get_option' )->alias(
			function ( $key, $fallback = false ) {
				if ( SiteRegistration::OPTION_TOKEN === $key ) {
					return 'test-token';
				}
				return UsageTracker::SITE_USED_OPTION === $key ? $this->stored : $fallback;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( $key, $value ) {
				if ( UsageTracker::SITE_USED_OPTION === $key ) {
					$this->stored = $value;
				}
				return true;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * The service's replies, moved from the month they were written in to this one.
	 *
	 * @return array<string, mixed>
	 */
	private static function replies(): array {
		$json  = (string) file_get_contents( dirname( __DIR__, 3 ) . '/plume-proxy/test/contract/credit-replies.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- test fixture.
		$month = json_decode( $json, true, 512, JSON_THROW_ON_ERROR )['month'];

		return json_decode( str_replace( $month, gmdate( 'Y-m' ), $json ), true, 512, JSON_THROW_ON_ERROR );
	}

	/**
	 * Answer the next request with a status and body.
	 *
	 * @param int                  $status HTTP status.
	 * @param array<string, mixed> $body   Reply body.
	 */
	private function answer( int $status, array $body ): void {
		Functions\when( 'wp_remote_post' )->justReturn( [] );
		Functions\when( 'wp_remote_get' )->justReturn( [] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( $status );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( (string) json_encode( $body ) );
	}

	private function count_now(): int {
		return UsageTracker::get_usage()['used'];
	}

	public function test_the_count_is_read_from_a_chat_reply(): void {
		$chat = self::replies()['chat'];
		$this->answer( 200, $chat + [ 'content' => 'Hi' ] );

		$response = ( new ClaudeProvider( '' ) )->complete(
			new CompletionRequest( messages: [ [ 'role' => 'user', 'content' => 'hi' ] ] )
		);

		$this->assertGreaterThan( 0, $chat['credits_used'] );
		$this->assertSame( $chat['credits_used'], $this->count_now() );
		// What this reply cost, shown under the message.
		$this->assertGreaterThan( 0, $response->credits_charged );
		$this->assertSame( $chat['credits_charged'], $response->credits_charged );
	}

	public function test_the_count_is_read_from_a_refusal_at_the_limit(): void {
		$refusal = self::replies()['limit_reached'];
		$this->answer( 429, $refusal );

		ProxyClient::chat( [ [ 'role' => 'user', 'content' => 'hi' ] ], 'chat' );

		$this->assertGreaterThan( 0, $refusal['used'] );
		$this->assertSame( $refusal['used'], $this->count_now() );
	}

	public function test_the_count_is_read_from_the_usage_breakdown(): void {
		$breakdown = self::replies()['breakdown'];
		$this->answer( 200, $breakdown );

		$this->assertNotNull( UsageBreakdown::get() );
		$this->assertGreaterThan( 0, $breakdown['months'][0]['used'] );
		$this->assertSame( $breakdown['months'][0]['used'], $this->count_now() );
	}
}
