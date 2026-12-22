<?php
/**
 * Unit tests for the connection choice.
 *
 * @package Plume\Tests\Unit\Core
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Core;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Plume\Core\Connection;
use Plume\Payments\TierUpdateWebhookController;
use Plume\Proxy\SiteRegistration;

/**
 * Covers reading, storing and adopting the choice of how Plume reaches a model.
 */
class ConnectionTest extends TestCase {

	/**
	 * Option store behind the get_option() and update_option() stubs.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->options = [];
		Functions\when( 'get_option' )->alias( fn( $key, $fallback = false ) => $this->options[ $key ] ?? $fallback );
		Functions\when( 'update_option' )->alias(
			function ( $key, $value ) {
				$this->options[ $key ] = $value;
				return true;
			}
		);
		Functions\when( '__' )->returnArg();
		Functions\expect( 'wp_remote_get' )->never();
		Functions\expect( 'wp_remote_post' )->never();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Store an API key the way ProviderSettings reads it back.
	 *
	 * @param string $provider Provider slug.
	 */
	private function store_key( string $provider ): void {
		if ( ! defined( 'AUTH_KEY' ) ) {
			define( 'AUTH_KEY', 'test-auth-key' );
		}
		if ( ! defined( 'SECURE_AUTH_KEY' ) ) {
			define( 'SECURE_AUTH_KEY', 'test-secure-auth-key' );
		}
		( new \Plume\Settings\ProviderSettings() )->set_api_key( $provider, 'sk-test-123456' );
	}

	public function test_get_is_empty_when_nothing_is_chosen(): void {
		$this->assertSame( '', Connection::get() );
		$this->assertFalse( Connection::allows_managed() );
	}

	public function test_get_returns_managed(): void {
		$this->options[ Connection::OPTION ] = 'managed';

		$this->assertSame( 'managed', Connection::get() );
		$this->assertTrue( Connection::allows_managed() );
	}

	public function test_a_junk_value_reads_as_unset(): void {
		$this->options[ Connection::OPTION ] = 'something';

		$this->assertSame( '', Connection::get() );
		$this->assertFalse( Connection::allows_managed() );
	}

	public function test_set_stores_a_known_route(): void {
		$this->assertTrue( Connection::set( Connection::MANAGED ) );
		$this->assertSame( 'managed', $this->options[ Connection::OPTION ] );
	}

	public function test_set_refuses_an_unknown_route(): void {
		$this->assertFalse( Connection::set( 'wordpress' ) );
		$this->assertArrayNotHasKey( Connection::OPTION, $this->options );
	}

	public function test_refusal_names_the_reason(): void {
		$refusal = Connection::refusal();

		$this->assertSame( 'connection_not_chosen', $refusal->get_error_code() );
		$this->assertStringContainsString( 'administrator', $refusal->get_error_message() );
	}

	public function test_adopt_existing_keeps_a_site_with_a_token_connected(): void {
		$this->options[ SiteRegistration::OPTION_TOKEN ] = 'tok';

		Connection::adopt_existing();

		$this->assertSame( 'managed', Connection::get() );
	}

	public function test_adopt_existing_keeps_a_site_with_only_the_secret_connected(): void {
		// A 401 deletes the token and leaves the secret.
		$this->options[ TierUpdateWebhookController::OPTION_SECRET ] = 'secret';

		Connection::adopt_existing();

		$this->assertSame( 'managed', Connection::get() );
	}

	public function test_adopt_existing_stores_nothing_for_a_new_site(): void {
		Connection::adopt_existing();

		$this->assertArrayNotHasKey( Connection::OPTION, $this->options );
	}

	public function test_needs_choice_on_a_new_site_without_a_key(): void {
		$this->assertTrue( Connection::needs_choice() );
	}

	public function test_needs_choice_reads_an_empty_default_as_claude(): void {
		$this->options['plume_default_provider'] = '';

		$this->assertTrue( Connection::needs_choice() );
	}

	public function test_no_choice_needed_once_chosen(): void {
		$this->options[ Connection::OPTION ] = 'managed';

		$this->assertFalse( Connection::needs_choice() );
	}

	public function test_no_choice_needed_with_an_own_key_on_the_default_provider(): void {
		$this->store_key( 'claude' );

		$this->assertFalse( Connection::needs_choice() );
	}

	public function test_choice_needed_with_an_own_key_on_another_provider(): void {
		$this->store_key( 'openai' );

		$this->assertTrue( Connection::needs_choice() );
	}

	public function test_no_choice_needed_when_ollama_is_the_default(): void {
		$this->options['plume_default_provider'] = 'ollama';

		$this->assertFalse( Connection::needs_choice() );
	}
}
