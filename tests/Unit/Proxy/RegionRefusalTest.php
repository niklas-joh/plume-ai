<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Proxy;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Admin\RegionUnsupportedNotice;
use Plume\Proxy\ProxyClient;
use Plume\Proxy\RegionRefusal;
use Plume\Providers\ProviderException;
use Plume\Proxy\SiteRegistration;
use Plume\Telemetry\ErrorCodes;

/**
 * A provider refused the site's region: what the plugin records, says and shows.
 */
class RegionRefusalTest extends TestCase {

	/**
	 * The stored refusal time, as get_transient() should report it; 0 for none.
	 *
	 * @var int
	 */
	private int $flag = 0;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->flag = 0;

		Functions\when( 'get_option' )->alias(
			fn( $key, $fallback = false ) => SiteRegistration::OPTION_TOKEN === $key ? 'test-token' : $fallback
		);
		Functions\when( 'get_transient' )->alias(
			fn( $key ) => RegionRefusal::TRANSIENT === $key && $this->flag > 0 ? $this->flag : false
		);
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'admin_url' )->alias( fn( $path = '' ) => 'https://example.test/wp-admin/' . $path );
		Functions\when( 'get_bloginfo' )->justReturn( '7.0' );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'wp_json_encode' )->alias( fn( $v ) => json_encode( $v ) );
		Functions\when( 'is_wp_error' )->alias( fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'wp_remote_post' )->justReturn( [] );
	}

	protected function tearDown(): void {
		unset( $_GET['page'] );
		putenv( 'CLAUDE_API_KEY' );
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Make the Worker answer with a status and a JSON body.
	 *
	 * @param int                  $status HTTP status.
	 * @param array<string, mixed> $body   Decoded body.
	 * @return void
	 */
	private function worker_answers( int $status, array $body ): void {
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( $status );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( json_encode( $body ) );
	}

	public function test_a_region_refusal_becomes_the_plugins_own_error_and_is_flagged(): void {
		$this->worker_answers( 403, [ 'error' => 'Worker text that must never be shown', 'code' => 'region_unsupported' ] );
		Functions\expect( 'set_transient' )
			->once()
			->with( RegionRefusal::TRANSIENT, \Mockery::type( 'int' ), DAY_IN_SECONDS );

		$result = ProxyClient::chat( [ [ 'role' => 'user', 'content' => 'hi' ] ], 'chat' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'region_unsupported', $result->get_error_code() );
		$this->assertSame( RegionRefusal::message(), $result->get_error_message() );
		$this->assertStringNotContainsString( 'Worker text', $result->get_error_message() );
		$this->assertStringContainsString( 'your own API key', $result->get_error_message() );
	}

	public function test_a_403_without_the_region_code_is_not_a_region_refusal(): void {
		$this->worker_answers( 403, [ 'error' => 'BYOK tier must call Anthropic directly' ] );
		Functions\expect( 'set_transient' )->never();

		$result = ProxyClient::chat( [ [ 'role' => 'user', 'content' => 'hi' ] ], 'chat' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'service_error', $result->get_error_code() );
	}

	public function test_the_region_code_on_another_status_is_not_a_region_refusal(): void {
		$this->worker_answers( 500, [ 'code' => 'region_unsupported' ] );
		Functions\expect( 'set_transient' )->never();

		$result = ProxyClient::chat( [ [ 'role' => 'user', 'content' => 'hi' ] ], 'chat' );

		$this->assertNotSame( 'region_unsupported', $result->get_error_code() );
	}

	public function test_a_successful_call_clears_a_refusal_on_record(): void {
		$this->flag = 1700000000;
		$this->worker_answers( 200, [ 'content' => 'hello' ] );
		Functions\expect( 'delete_transient' )->once()->with( RegionRefusal::TRANSIENT );

		$this->assertIsArray( ProxyClient::chat( [ [ 'role' => 'user', 'content' => 'hi' ] ], 'chat' ) );
	}

	public function test_a_successful_call_with_nothing_on_record_writes_nothing(): void {
		$this->worker_answers( 200, [ 'content' => 'hello' ] );
		Functions\expect( 'set_transient' )->never();
		Functions\expect( 'delete_transient' )->never();

		$this->assertIsArray( ProxyClient::chat( [ [ 'role' => 'user', 'content' => 'hi' ] ], 'chat' ) );
	}

	public function test_a_refused_call_is_sent_once_and_never_retried(): void {
		$this->worker_answers( 403, [ 'code' => 'region_unsupported' ] );
		Functions\when( 'set_transient' )->justReturn( true );
		$sent = 0;
		Functions\when( 'wp_remote_post' )->alias(
			function () use ( &$sent ): array {
				++$sent;
				return [];
			}
		);

		$error = ProxyClient::chat( [ [ 'role' => 'user', 'content' => 'hi' ] ], 'chat' );

		$this->assertSame( 1, $sent );

		// Providers build their exception from this error with status 0, which is not retryable.
		$exception = new ProviderException( $error->get_error_message(), 'claude', 0, [], null, $error->get_error_code() );
		$this->assertFalse( $exception->is_retryable() );
		$this->assertSame( 'region_unsupported', $exception->get_error_code() );
	}

	public function test_an_unrelated_stored_value_is_not_a_refusal(): void {
		Functions\when( 'get_transient' )->justReturn( [ 'available' => true ] );
		$this->assertFalse( RegionRefusal::is_flagged() );
	}

	public function test_the_flag_is_read_back_as_a_boolean(): void {
		$this->assertFalse( RegionRefusal::is_flagged() );
		$this->flag = 1700000000;
		$this->assertTrue( RegionRefusal::is_flagged() );
	}

	public function test_the_connectors_sentence_appears_only_from_wordpress_7(): void {
		Functions\when( 'get_bloginfo' )->justReturn( '6.9.4' );
		$this->assertStringNotContainsString( 'Connectors', RegionRefusal::message() );
		$this->assertSame( '', RegionRefusal::connectors_url() );

		Functions\when( 'get_bloginfo' )->justReturn( '7.0' );
		$this->assertStringContainsString( 'Connectors', RegionRefusal::message() );
		$this->assertSame( 'https://example.test/wp-admin/options-connectors.php', RegionRefusal::connectors_url() );

		foreach ( [ '7.1-beta2', '7.0-RC1', '7.0.1', '8.0' ] as $version ) {
			Functions\when( 'get_bloginfo' )->justReturn( $version );
			$this->assertStringContainsString( 'Connectors', RegionRefusal::message(), $version );
		}
	}

	public function test_the_message_names_no_country_or_provider_beyond_the_one_connectors_offers(): void {
		$message = RegionRefusal::message();
		// Claude is the one provider Plume writes through WordPress with, so it has to be named there.
		foreach ( [ 'Anthropic', 'OpenAI', 'Google', 'Iran', 'Russia' ] as $word ) {
			$this->assertStringNotContainsString( $word, $message );
		}
	}

	public function test_usage_statistics_call_it_unsupported(): void {
		$e = new ProviderException( 'x', 'claude', 0, [], null, 'region_unsupported' );
		$this->assertSame( 'unsupported', ErrorCodes::normalise( $e ) );
	}

	public function test_the_notice_shows_to_an_administrator_on_a_plume_page_while_flagged(): void {
		$this->flag = 1700000000;
		$_GET['page'] = 'plume-chat';
		$this->stub_notice_environment( true );

		$html = $this->render_notice();

		$this->assertStringContainsString( 'not available for this site', $html );
		$this->assertStringContainsString( 'admin.php?page=plume-settings', $html );
		$this->assertStringContainsString( 'options-connectors.php', $html );
		$this->assertStringNotContainsString( 'Retry', $html );
	}

	public function test_the_notice_is_silent_on_the_home_which_shows_the_message_itself(): void {
		$this->flag   = 1700000000;
		$_GET['page'] = 'plume';
		$this->stub_notice_environment( true );

		$this->assertSame( '', $this->render_notice() );
	}

	public function test_the_notice_leaves_out_the_connectors_button_before_wordpress_7(): void {
		$this->flag = 1700000000;
		$_GET['page'] = 'plume-chat';
		$this->stub_notice_environment( true );
		Functions\when( 'get_bloginfo' )->justReturn( '6.9' );

		$html = $this->render_notice();

		$this->assertStringContainsString( 'admin.php?page=plume-settings', $html );
		$this->assertStringNotContainsString( 'options-connectors.php', $html );
	}

	public function test_the_notice_is_silent_once_the_site_has_an_own_key(): void {
		$this->flag   = 1700000000;
		$_GET['page'] = 'plume-chat';
		$this->stub_notice_environment( true );
		putenv( 'CLAUDE_API_KEY=sk-test-own-key' );

		$this->assertSame( '', $this->render_notice() );
	}

	public function test_the_notice_is_silent_without_a_flag(): void {
		$_GET['page'] = 'plume-chat';
		$this->stub_notice_environment( true );

		$this->assertSame( '', $this->render_notice() );
	}

	public function test_the_notice_is_silent_off_plume_pages(): void {
		$this->flag   = 1700000000;
		$_GET['page'] = 'options-general';
		$this->stub_notice_environment( true );

		$this->assertSame( '', $this->render_notice() );
	}

	public function test_the_notice_is_silent_for_a_user_who_cannot_manage_options(): void {
		$this->flag   = 1700000000;
		$_GET['page'] = 'plume-chat';
		$this->stub_notice_environment( false );

		$this->assertSame( '', $this->render_notice() );
	}

	/**
	 * Stub the escaping, capability and page helpers the notice uses.
	 *
	 * @param bool $can_manage Whether the user has manage_options.
	 * @return void
	 */
	private function stub_notice_environment( bool $can_manage ): void {
		Functions\when( 'sanitize_key' )->alias( fn( $v ) => strtolower( (string) $v ) );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'esc_html_e' )->alias( function ( $text ) { echo $text; } );
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'current_user_can' )->justReturn( $can_manage );
	}

	/**
	 * Capture what the notice prints.
	 *
	 * @return string
	 */
	private function render_notice(): string {
		ob_start();
		RegionUnsupportedNotice::maybe_display();
		return (string) ob_get_clean();
	}
}
