<?php
/**
 * Unit tests for what a site is told, and what it can no longer add, while own keys are ending.
 *
 * @package Plume\Tests\Unit\Core
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Core;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Admin\OwnKeyNotice;
use Plume\Core\OwnKeyEnding;
use Plume\Modules\Chat\SettingsRestController;

/**
 * Covers which notice a site gets, what may still be saved, and dismissal.
 */
class OwnKeyEndingTest extends TestCase {

	/**
	 * Option store behind the get_option stub.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = [];

	/**
	 * Saved keys, as provider => 'stored' or 'env'.
	 *
	 * @var array<string, string>
	 */
	public array $keys = [];

	public bool $ai_client = true;

	public bool $pro = false;

	private bool $new_wordpress = true;

	private bool $can_manage = true;

	public string $tier = 'free';

	private string $dismissed = '';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->options       = [];
		$this->keys          = [];
		$this->ai_client     = true;
		$this->pro           = false;
		$this->new_wordpress = true;
		$this->can_manage    = true;
		$this->tier          = 'free';
		$this->dismissed     = '';

		Functions\when( 'get_option' )->alias( fn( $key, $fallback = false ) => $this->options[ $key ] ?? $fallback );
		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_date' )->alias( fn( $format, $timestamp ) => gmdate( $format, $timestamp ) );
		Functions\when( 'is_wp_version_compatible' )->alias( fn() => $this->new_wordpress );
		Functions\when( 'current_user_can' )->alias( fn() => $this->can_manage );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'get_user_meta' )->alias( fn() => $this->dismissed );
		Functions\when( 'update_user_meta' )->alias(
			function ( $user, $key, $value ) {
				$this->dismissed = $value;
				return true;
			}
		);
		Functions\when( 'sanitize_key' )->alias( fn( $v ) => strtolower( (string) $v ) );
		Functions\when( 'esc_url_raw' )->returnArg();

		// Patchwork binds a closure to the object whose method it replaces, so these read the test by name.
		$test = $this;
		\Patchwork\redefine( 'Plume\Settings\ProviderSettings::key_source', fn( string $provider ) => $test->keys[ $provider ] ?? '' );
		\Patchwork\redefine( 'Plume\Settings\ProviderSettings::has_key', fn( string $provider ) => isset( $test->keys[ $provider ] ) );
		\Patchwork\redefine( 'Plume\Providers\ProviderFactory::ai_client_present', fn() => $test->ai_client );
		\Patchwork\redefine( 'Plume\Admin\LicencePanel::pro_is_active', fn() => $test->pro );
		\Patchwork\redefine( 'Plume\Tiers\TierManager::get_user_tier', fn() => $test->tier );
	}

	protected function tearDown(): void {
		unset( $_GET['page'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A site writing with its own Claude key, stored in Plume or set on the server.
	 */
	private function writes_with_claude( string $source = 'stored' ): void {
		$this->keys['claude']              = $source;
		$this->options['plume_own_writer'] = 1;
	}

	private function writes_with_ollama(): void {
		$this->options['plume_default_provider'] = 'ollama';
		$this->options['plume_ollama_url']       = 'http://box:11434';
		$this->options['plume_own_writer']       = 1;
	}

	private function writes_with_openai(): void {
		$this->keys['openai']                    = 'stored';
		$this->options['plume_default_provider'] = 'openai';
		$this->options['plume_own_writer']       = 1;
	}

	public function test_each_site_gets_the_notice_that_fits_it(): void {
		$this->assertSame( '', OwnKeyEnding::notice_kind(), 'a site on Plume credits' );

		$this->writes_with_claude();
		$this->assertSame( 'claude', OwnKeyEnding::notice_kind() );

		$this->writes_with_claude( 'env' );
		$this->assertSame( 'claude-server', OwnKeyEnding::notice_kind() );

		$this->pro = true;
		$this->assertSame( 'claude-server-pro', OwnKeyEnding::notice_kind() );

		$this->pro  = false;
		$this->keys = [];
		$this->writes_with_ollama();
		$this->assertSame( 'ollama', OwnKeyEnding::notice_kind() );

		$this->keys = [];
		$this->writes_with_openai();
		$this->assertSame( '', OwnKeyEnding::notice_kind(), 'an OpenAI writer on a current WordPress' );
	}

	public function test_an_old_wordpress_is_told_whatever_it_writes_with(): void {
		$this->new_wordpress = false;
		$this->assertSame( 'old-wp', OwnKeyEnding::notice_kind() );

		$this->writes_with_claude();
		$this->assertSame( 'claude-old-wp', OwnKeyEnding::notice_kind() );
		$this->assertStringContainsString( 'Update WordPress before then to keep getting Plume updates', OwnKeyEnding::notice_text( 'claude-old-wp' ) );
		$this->assertFalse( OwnKeyEnding::has_choice( 'claude-old-wp' ) );

		$this->keys = [];
		$this->writes_with_ollama();
		$this->assertSame( 'ollama-old-wp', OwnKeyEnding::notice_kind() );
	}

	public function test_the_claude_notice_names_only_the_ways_out_the_site_has(): void {
		$this->assertStringContainsString( 'Connect Claude in WordPress (recommended) or use Plume credits.', OwnKeyEnding::notice_text( 'claude' ) );
		$this->assertStringNotContainsString( 'ANTHROPIC_API_KEY', OwnKeyEnding::notice_text( 'claude' ) );
		$this->assertStringNotContainsString( 'Plan my week', OwnKeyEnding::notice_text( 'claude' ) );
		$this->assertStringContainsString( 'ANTHROPIC_API_KEY', OwnKeyEnding::notice_text( 'claude-server' ) );
		$this->assertStringContainsString( 'Plan my week pauses', OwnKeyEnding::notice_text( 'claude-pro' ) );

		$this->tier = 'pro_byok';
		$this->assertStringNotContainsString( 'credits', OwnKeyEnding::notice_text( 'claude' ) );

		$this->tier      = 'free';
		$this->ai_client = false;
		$this->assertStringContainsString( 'Use Plume credits.', OwnKeyEnding::notice_text( 'claude' ) );
		$this->assertStringNotContainsString( 'Connect Claude', OwnKeyEnding::notice_text( 'claude' ) );
	}

	public function test_no_first_claude_key_or_ollama_address_is_taken(): void {
		$this->assertFalse( OwnKeyEnding::accepts( 'claude' ) );
		$this->assertFalse( OwnKeyEnding::accepts( 'ollama' ) );
	}

	public function test_a_saved_one_can_be_replaced_even_when_it_writes_nothing(): void {
		$this->writes_with_openai();
		$this->keys['claude']              = 'stored';
		$this->options['plume_ollama_url'] = 'http://box:11434';

		$this->assertTrue( OwnKeyEnding::accepts( 'claude' ) );
		$this->assertTrue( OwnKeyEnding::accepts( 'ollama' ) );
	}

	public function test_the_one_a_waiting_site_wrote_with_can_be_put_back_and_no_other(): void {
		$this->options['plume_own_writer'] = 1;
		$this->assertTrue( OwnKeyEnding::accepts( 'claude' ), 'the removed Claude key' );
		$this->assertFalse( OwnKeyEnding::accepts( 'ollama' ) );

		$this->options['plume_default_provider']  = 'openai';
		$this->options['plume_own_writer_slug'] = 'openai';
		$this->assertFalse( OwnKeyEnding::accepts( 'claude' ), 'the site waits for its OpenAI key, not a Claude one' );
		$this->options['plume_default_provider'] = 'claude';
		$this->assertFalse( OwnKeyEnding::accepts( 'claude' ), 'picking Claude while waiting opens nothing' );
		unset( $this->options['plume_own_writer_slug'] );

		$this->options['plume_default_provider'] = 'ollama';
		$this->options['plume_ollama_url']       = '';
		$this->assertTrue( OwnKeyEnding::accepts( 'ollama' ), 'the emptied address' );
	}

	/**
	 * @dataProvider sites_that_keep_taking_them
	 *
	 * @param string $reason Which part of the site differs.
	 */
	public function test_new_ones_are_still_taken_where_claude_cannot_be_connected_or_it_is_switched_off( string $reason ): void {
		match ( $reason ) {
			'old WordPress' => $this->new_wordpress = false,
			'no AI Client'  => $this->ai_client = false,
			'switched off'  => $this->options['plume_own_key_ending'] = 'off',
		};

		$this->assertTrue( OwnKeyEnding::accepts( 'claude' ) );
		$this->assertTrue( OwnKeyEnding::accepts( 'ollama' ) );
		$this->assertFalse( OwnKeyEnding::for_credit_actions()['useConnector'] );
	}

	public static function sites_that_keep_taking_them(): array {
		return [ [ 'old WordPress' ], [ 'no AI Client' ], [ 'switched off' ] ];
	}

	public function test_switching_it_off_removes_every_word_of_it(): void {
		$this->options['plume_own_key_ending'] = 'off';
		$this->writes_with_claude();
		$this->new_wordpress = false;

		$this->assertSame( '', OwnKeyEnding::notice_kind() );
		$this->assertSame( '', OwnKeyEnding::settings_line( 'claude' ) );
		$this->assertSame( '', OwnKeyEnding::for_credit_actions()['needsUpdate'] );
	}

	public function test_every_notice_says_version_three_is_still_to_come_and_the_month_it_is_planned_for(): void {
		foreach ( [ 'old-wp', 'claude-old-wp', 'ollama-old-wp', 'claude', 'claude-server', 'ollama', 'claude-pro', 'claude-server-pro', 'ollama-pro' ] as $kind ) {
			$this->assertStringContainsString( 'ersion 3.0, which is still to come and planned for the end of January 2027', OwnKeyEnding::notice_text( $kind ), $kind );
		}
	}

	public function test_an_old_wordpress_is_told_the_version_beside_get_more_credits(): void {
		$this->assertSame( '', OwnKeyEnding::for_credit_actions()['needsUpdate'] );
		$this->new_wordpress = false;
		$this->assertSame( 'Version 3.0, which is still to come and planned for the end of January 2027, will need WordPress 7.0.', OwnKeyEnding::for_credit_actions()['needsUpdate'] );
	}

	public function test_settings_says_it_beside_every_saved_key_also_one_not_in_use(): void {
		$this->assertSame( '', OwnKeyEnding::settings_line( 'claude' ) );
		$this->assertSame( '', OwnKeyEnding::settings_line( 'ollama' ), 'the default address alone is not a saved one' );

		$this->writes_with_openai();
		$this->keys['claude']              = 'stored';
		$this->options['plume_ollama_url'] = 'http://box:11434';
		$this->assertSame( 'Claude keys saved in Plume keep working in this version, and stop only in version 3.0, which is still to come and planned for the end of January 2027.', OwnKeyEnding::settings_line( 'claude' ) );
		$this->assertSame( 'Ollama keeps working in this version, and stops only in version 3.0, which is still to come and planned for the end of January 2027.', OwnKeyEnding::settings_line( 'ollama' ) );
	}

	public function test_a_dismissed_notice_stays_away_until_the_site_changes(): void {
		$this->writes_with_claude();
		$notice = OwnKeyEnding::notice_for_current_user();
		$this->assertSame( 'claude', $notice['kind'] );
		$this->assertTrue( $notice['choose'] );

		OwnKeyEnding::dismiss( 'claude' );
		$this->assertNull( OwnKeyEnding::notice_for_current_user() );

		$this->pro = true;
		$this->assertSame( 'claude-pro', OwnKeyEnding::notice_for_current_user()['kind'] );
	}

	public function test_a_notice_dismissed_before_it_named_the_month_shows_once_more(): void {
		$this->writes_with_claude();
		// What the dismissal stored before the month was part of it.
		$this->dismissed = 'claude';
		$notice          = OwnKeyEnding::notice_for_current_user();
		$this->assertSame( 'claude', $notice['kind'] );

		OwnKeyEnding::dismiss( $notice['kind'] );
		$this->assertNull( OwnKeyEnding::notice_for_current_user() );
	}

	public function test_only_administrators_are_told(): void {
		$this->writes_with_claude();
		$this->can_manage = false;

		$this->assertNull( OwnKeyEnding::notice_for_current_user() );
	}

	public function test_the_notice_shows_on_plume_screens_other_than_the_home(): void {
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'esc_html_e' )->alias( function ( $text ) { echo $text; } );
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'admin_url' )->alias( fn( $path = '' ) => 'https://example.test/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias( fn( $args, $url ) => $url . '?' . http_build_query( $args ) );
		Functions\when( 'wp_nonce_url' )->alias( fn( $url ) => $url . '&_wpnonce=n' );
		$this->writes_with_claude();
		$render = function ( string $page ): string {
			$_GET['page'] = $page;
			ob_start();
			OwnKeyNotice::maybe_display();
			return (string) ob_get_clean();
		};

		$html = $render( 'plume-usage' );
		$this->assertStringContainsString( 'Claude keys saved in Plume keep working in this version', $html );
		$this->assertStringContainsString( 'Choose in Settings', $html );
		$this->assertStringContainsString( 'action=plume_dismiss_own_key_notice&kind=claude&_wpnonce=n', $html );
		$this->assertStringNotContainsString( 'Choose in Settings', $render( 'plume-settings' ), 'already there' );
		$this->assertSame( '', $render( 'plume' ) );
		$this->assertSame( '', $render( 'woocommerce' ) );
	}

	public function test_a_user_who_is_not_an_administrator_hears_nothing_about_saved_keys(): void {
		$this->writes_with_claude( 'env' );
		$this->can_manage = false;

		$this->assertSame( '', OwnKeyEnding::settings_line( 'claude' ) );
	}

	/**
	 * @dataProvider refused_requests
	 *
	 * @param array<string, mixed> $params Request body.
	 */
	public function test_a_request_past_the_screen_is_refused_and_saves_nothing( array $params ): void {
		Functions\expect( 'update_option' )->never();
		Functions\expect( 'delete_option' )->never();
		$request = new \WP_REST_Request();
		$request->set_body_params( $params );

		$result = ( new SettingsRestController() )->save_settings( $request );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'own_key_closed', $result->get_error_code() );
		$this->assertSame( [ 'status' => 400 ], $result->get_error_data() );
	}

	public static function refused_requests(): array {
		return [
			'a first Claude key'               => [ [ 'api_keys' => [ 'claude' => 'sk-ant-new' ] ] ],
			'a first Ollama address'           => [ [ 'api_keys' => [ 'ollama_url' => 'http://box:11434' ] ] ],
			'Ollama picked with no address'    => [ [ 'default_provider' => 'ollama' ] ],
			'Ollama picked with padding'       => [ [ 'default_provider' => ' ollama' ] ],
			'a first key among other settings' => [ [ 'site_voice' => 'x', 'api_keys' => [ 'claude' => 'sk-ant-new' ] ] ],
		];
	}

	public function test_the_dismiss_link_records_the_notice_and_goes_back(): void {
		$_GET['kind'] = 'CLAUDE';
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_get_referer' )->justReturn( 'http://example.test/back' );
		Functions\expect( 'check_admin_referer' )->once()->with( OwnKeyNotice::ACTION );
		// Thrown to stop before the exit that follows the redirect.
		Functions\expect( 'wp_safe_redirect' )->once()->with( 'http://example.test/back' )->andThrow( new \RuntimeException( 'redirected' ) );

		try {
			OwnKeyNotice::handle_dismiss();
			$this->fail( 'Expected a redirect.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		}

		$this->assertSame( 'claude_2027-01', $this->dismissed );
		unset( $_GET['kind'] );
	}

	public function test_the_dismiss_link_refuses_anyone_but_an_administrator(): void {
		$this->can_manage = false;
		Functions\when( 'esc_html__' )->returnArg();
		Functions\expect( 'wp_die' )->once()->andThrow( new \RuntimeException( 'refused' ) );

		try {
			OwnKeyNotice::handle_dismiss();
			$this->fail( 'Expected a refusal.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'refused', $e->getMessage() );
		}

		$this->assertSame( '', $this->dismissed );
	}
}
