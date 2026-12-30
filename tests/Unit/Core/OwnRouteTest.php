<?php
/**
 * Unit tests for a site that writes with its own key or Ollama, and what happens when that goes.
 *
 * @package Plume\Tests\Unit\Core
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Core;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Core\Connection;
use Plume\Providers\ProviderException;
use Plume\Providers\ProviderFactory;
use Plume\Proxy\SiteRegistration;
use Plume\Settings\ProviderSettings;

/**
 * Covers the remembered own route, the wait, and the key a choice sets aside.
 */
class OwnRouteTest extends TestCase {

	/**
	 * Option store behind the option stubs.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->options = [];
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_option' )->alias( fn( $key, $fallback = false ) => $this->options[ $key ] ?? $fallback );
		Functions\when( 'update_option' )->alias(
			function ( $key, $value ) {
				$this->options[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( $key ) {
				unset( $this->options[ $key ] );
				return true;
			}
		);
	}

	protected function tearDown(): void {
		foreach ( [ 'CLAUDE_API_KEY', 'OPENAI_API_KEY', 'GEMINI_API_KEY' ] as $name ) {
			putenv( $name );
		}
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_a_visitors_page_view_reads_and_writes_nothing(): void {
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\expect( 'get_option' )->never();
		Functions\expect( 'update_option' )->never();

		Connection::catch_up_on_init();

		$this->assertSame( [], $this->options );
	}

	public function test_an_admin_screen_notes_how_the_site_writes(): void {
		Functions\when( 'is_admin' )->justReturn( true );
		putenv( 'CLAUDE_API_KEY=k' );

		Connection::catch_up_on_init();

		$this->assertSame( 1, $this->options['plume_own_writer'] );
	}

	public function test_a_cron_request_notes_how_the_site_writes(): void {
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wp_doing_cron' )->justReturn( true );
		putenv( 'CLAUDE_API_KEY=k' );

		Connection::catch_up_on_init();

		$this->assertSame( 1, $this->options['plume_own_writer'] );
	}

	/**
	 * WP_CLI is a PHP constant, not a function, so Brain\Monkey cannot stub it.
	 * Running in a separate process lets us define it safely without polluting other tests.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_wp_cli_request_notes_how_the_site_writes(): void {
		define( 'WP_CLI', true );
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		putenv( 'CLAUDE_API_KEY=k' );

		Connection::catch_up_on_init();

		$this->assertSame( 1, $this->options['plume_own_writer'] );
	}

	public function test_a_site_writing_with_its_own_key_is_remembered(): void {
		putenv( 'CLAUDE_API_KEY=k' );

		Connection::remember_own_route();

		$this->assertSame( 1, $this->options['plume_own_writer'] );
		$this->assertFalse( Connection::must_choose() );
	}

	public function test_an_ollama_site_is_remembered(): void {
		$this->options['plume_default_provider'] = 'ollama';

		Connection::remember_own_route();

		$this->assertSame( 1, $this->options['plume_own_writer'] );
		$this->assertSame( 'ollama', Connection::own_writer_slug() );
		// Kept, so that picking another provider does not lose Ollama.
		$this->assertSame( 'http://localhost:11434', $this->options['plume_ollama_url'] );
	}

	public function test_the_provider_that_wrote_is_kept_when_another_one_is_picked_without_a_key(): void {
		putenv( 'OPENAI_API_KEY=k' );
		$this->options['plume_default_provider'] = 'openai';
		Connection::remember_own_route();

		putenv( 'OPENAI_API_KEY' );
		$this->options['plume_default_provider'] = 'claude';
		Connection::remember_own_route();

		$this->assertTrue( Connection::must_choose() );
		$this->assertSame( 'openai', Connection::own_writer_slug() );
	}

	public function test_going_back_to_a_spare_key_leaves_the_provider_that_writes(): void {
		putenv( 'CLAUDE_API_KEY=k' );
		putenv( 'OPENAI_API_KEY=k' );
		$this->options['plume_default_provider'] = 'openai';
		$this->options['plume_own_key_unused']   = 'claude';

		$this->assertTrue( Connection::use_saved_key() );

		$this->assertSame( 'openai', $this->options['plume_default_provider'] );
	}

	public function test_an_ollama_site_waits_once_its_address_is_emptied(): void {
		$this->options['plume_default_provider'] = 'ollama';
		Connection::remember_own_route();

		$this->options['plume_ollama_url'] = '';

		$this->assertTrue( Connection::must_choose() );
	}

	public function test_an_emptied_ollama_address_is_not_gone_back_to(): void {
		$this->options['plume_own_key_unused'] = 'ollama';
		$this->options['plume_ollama_url']     = '';

		$this->assertFalse( Connection::use_saved_key() );
	}

	public function test_a_key_for_images_only_is_not_an_own_route(): void {
		putenv( 'OPENAI_API_KEY=k' );
		$this->options['plume_connection'] = 'managed';

		Connection::remember_own_route();

		$this->assertArrayNotHasKey( 'plume_own_writer', $this->options );
	}

	public function test_the_site_waits_when_the_writing_key_goes_and_stops_when_it_is_back(): void {
		putenv( 'CLAUDE_API_KEY=k' );
		$this->options['plume_connection']                 = 'managed';
		$this->options[ SiteRegistration::OPTION_TOKEN ]   = 'tok';
		Connection::remember_own_route();

		putenv( 'CLAUDE_API_KEY' );

		$this->assertTrue( Connection::must_choose() );
		$this->assertTrue( Connection::needs_choice() );
		$this->assertFalse( Connection::allows_managed() );
		$this->assertSame( '', SiteRegistration::get_site_token() );
		$this->assertSame( 'An administrator needs to choose how Plume connects.', Connection::refusal()->get_error_message() );

		putenv( 'CLAUDE_API_KEY=k' );

		$this->assertFalse( Connection::must_choose() );
		$this->assertSame( 'tok', SiteRegistration::get_site_token() );
	}

	public function test_another_provider_with_its_own_key_also_ends_the_wait(): void {
		$this->options['plume_own_writer']       = 1;
		$this->options['plume_default_provider'] = 'gemini';
		$this->assertTrue( Connection::must_choose() );

		putenv( 'GEMINI_API_KEY=k' );

		$this->assertFalse( Connection::must_choose() );
	}

	public function test_a_waiting_site_is_not_taken_for_one_that_chose_plume_credits(): void {
		$this->options['plume_own_writer']               = 1;
		$this->options[ SiteRegistration::OPTION_TOKEN ] = 'tok';

		Connection::adopt_existing();

		$this->assertArrayNotHasKey( 'plume_connection', $this->options );
	}

	public function test_text_goes_nowhere_while_the_site_waits(): void {
		$this->options['plume_own_writer'] = 1;
		$this->options['plume_connection'] = 'connected';
		$factory                           = new ProviderFactory( new ProviderSettings() );

		$this->assertFalse( $factory->uses_connected_provider() );
		try {
			$factory->make_default();
			$this->fail( 'A waiting site must not be given a provider.' );
		} catch ( ProviderException $e ) {
			$this->assertSame( 'connection_not_chosen', $e->get_error_code() );
		}
	}

	public function test_a_key_set_aside_is_not_used_and_still_counts_as_saved(): void {
		putenv( 'CLAUDE_API_KEY=k' );
		$this->options['plume_own_key_unused'] = 'claude';
		$settings                              = new ProviderSettings();

		$this->assertFalse( $settings->has_key( 'claude' ) );
		$this->assertFalse( $settings->has_any_key() );
		$this->assertSame( 'env', $settings->key_source( 'claude' ) );
	}

	public function test_setting_ollama_aside_also_silences_a_spare_claude_key(): void {
		putenv( 'CLAUDE_API_KEY=k' );
		$this->options['plume_own_key_unused'] = 'ollama';

		$this->assertSame( '', ( new ProviderSettings() )->get_api_key( 'claude' ) );
	}

	public function test_the_saved_key_can_be_used_again(): void {
		putenv( 'CLAUDE_API_KEY=k' );
		$this->options['plume_own_key_unused'] = 'claude';

		$this->assertTrue( Connection::use_saved_key() );

		$this->assertTrue( ( new ProviderSettings() )->has_key( 'claude' ) );
		$this->assertSame( 1, $this->options['plume_own_writer'] );
	}

	public function test_using_ollama_again_makes_it_the_default_provider_and_drops_the_model(): void {
		$this->options['plume_own_key_unused']   = 'ollama';
		$this->options['plume_default_provider'] = 'claude';
		$this->options['plume_chat_model']       = 'claude-haiku-5-5';

		$this->assertTrue( Connection::use_saved_key() );

		$this->assertSame( 'ollama', $this->options['plume_default_provider'] );
		$this->assertSame( '', $this->options['plume_chat_model'] );
		$this->assertArrayNotHasKey( 'plume_own_key_unused', $this->options );
	}

	public function test_there_is_nothing_to_use_again_without_a_saved_key(): void {
		$this->assertFalse( Connection::use_saved_key() );

		$this->options['plume_own_key_unused'] = 'claude';

		$this->assertFalse( Connection::use_saved_key() );
	}

	public function test_removing_the_last_claude_key_forgets_that_it_was_set_aside(): void {
		if ( ! defined( 'AUTH_KEY' ) ) {
			define( 'AUTH_KEY', 'unit-auth-key' );
		}
		if ( ! defined( 'SECURE_AUTH_KEY' ) ) {
			define( 'SECURE_AUTH_KEY', 'unit-secure-auth-key' );
		}
		( new ProviderSettings() )->set_api_key( 'claude', 'first' );
		$this->options['plume_own_key_unused'] = 'claude';

		( new ProviderSettings() )->set_api_key( 'claude', 'second' );
		$this->assertSame( 'claude', $this->options['plume_own_key_unused'] );

		( new ProviderSettings() )->delete_api_key( 'claude' );
		$this->assertArrayNotHasKey( 'plume_own_key_unused', $this->options );
	}
}
