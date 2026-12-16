<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Settings;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Settings\ProviderSettings;
use PHPUnit\Framework\TestCase;

class ProviderSettingsTest extends TestCase {

    protected function setUp(): void    { parent::setUp(); Monkey\setUp(); }
    protected function tearDown(): void { Monkey\tearDown(); parent::tearDown(); }

    public function test_get_api_key_returns_empty_string_when_not_set(): void {
        Functions\when( 'get_option' )->justReturn( [] );
        $settings = new ProviderSettings();
        $this->assertSame( '', $settings->get_api_key( 'claude' ) );
    }

    public function test_set_and_get_api_key_roundtrip(): void {
        $stored = [];
        Functions\when( 'get_option' )->alias( function( $k, $d = null ) use ( &$stored ) { return $stored[ $k ] ?? $d; } );
        Functions\when( 'update_option' )->alias( function( $k, $v ) use ( &$stored ) {
            $stored[ $k ] = $v;
            return true;
        } );
        if ( ! defined( 'AUTH_KEY' ) )         define( 'AUTH_KEY',         'test-auth-key-32-chars-exactly!!' );
        if ( ! defined( 'SECURE_AUTH_KEY' ) )  define( 'SECURE_AUTH_KEY',  'test-secure-auth-32-chars!!!!!!' );

        $settings = new ProviderSettings();
        $settings->set_api_key( 'claude', 'sk-ant-test-key' );

        // Reload from "stored" option.
        $settings2 = new ProviderSettings();
        $this->assertSame( 'sk-ant-test-key', $settings2->get_api_key( 'claude' ) );
    }

    public function test_env_var_takes_priority_over_db_value(): void {
        $stored = [];
        Functions\when( 'get_option' )->alias( function( $k, $d = null ) use ( &$stored ) { return $stored[ $k ] ?? $d; } );
        Functions\when( 'update_option' )->alias( function( $k, $v ) use ( &$stored ) {
            $stored[ $k ] = $v;
            return true;
        } );

        $settings = new ProviderSettings();
        $settings->set_api_key( 'claude', 'sk-ant-from-db' );

        putenv( 'CLAUDE_API_KEY=sk-ant-from-env' );
        try {
            $settings2 = new ProviderSettings();
            $this->assertSame( 'sk-ant-from-env', $settings2->get_api_key( 'claude' ) );
        } finally {
            putenv( 'CLAUDE_API_KEY' ); // clean up even if assertion fails.
        }
    }

    public function test_falls_back_to_db_when_env_var_not_set(): void {
        $stored = [];
        Functions\when( 'get_option' )->alias( function( $k, $d = null ) use ( &$stored ) { return $stored[ $k ] ?? $d; } );
        Functions\when( 'update_option' )->alias( function( $k, $v ) use ( &$stored ) {
            $stored[ $k ] = $v;
            return true;
        } );

        putenv( 'CLAUDE_API_KEY' ); // ensure unset.
        $settings = new ProviderSettings();
        $settings->set_api_key( 'claude', 'sk-ant-from-db' );

        $settings2 = new ProviderSettings();
        $this->assertSame( 'sk-ant-from-db', $settings2->get_api_key( 'claude' ) );
    }

    public function test_api_key_is_not_stored_in_plaintext(): void {
        $stored = [];
        Functions\when( 'get_option' )->alias( function( $k, $d = null ) use ( &$stored ) { return $stored[ $k ] ?? $d; } );
        Functions\when( 'update_option' )->alias( function( $k, $v ) use ( &$stored ) {
            $stored[ $k ] = $v;
        } );
        // AUTH_KEY / SECURE_AUTH_KEY already defined in previous test if run in sequence.

        $settings = new ProviderSettings();
        $settings->set_api_key( 'openai', 'sk-proj-plaintext' );

        $option_value = $stored['plume_provider_keys'] ?? [];
        $this->assertNotContains( 'sk-proj-plaintext', $option_value );
    }

    // ── delete_api_key() / key_source() (#1151) ───────────────────────────────

    /**
     * Back get_option()/update_option() with an in-memory store.
     *
     * @param array $stored Option store, passed by reference so tests can inspect it.
     * @return void
     */
    private function stub_option_store( array &$stored ): void {
        Functions\when( 'get_option' )->alias( function( $k, $d = null ) use ( &$stored ) { return $stored[ $k ] ?? $d; } );
        Functions\when( 'update_option' )->alias( function( $k, $v ) use ( &$stored ) {
            $stored[ $k ] = $v;
            return true;
        } );
        if ( ! defined( 'AUTH_KEY' ) )         define( 'AUTH_KEY',         'test-auth-key-32-chars-exactly!!' );
        if ( ! defined( 'SECURE_AUTH_KEY' ) )  define( 'SECURE_AUTH_KEY',  'test-secure-auth-32-chars!!!!!!' );
    }

    public function test_delete_api_key_unsets_the_option_entry(): void {
        $stored = [];
        $this->stub_option_store( $stored );
        putenv( 'OPENAI_API_KEY' );

        $settings = new ProviderSettings();
        $settings->set_api_key( 'openai', 'sk-proj-remove-me' );
        $settings->set_api_key( 'claude', 'sk-ant-keep-me' );

        ( new ProviderSettings() )->delete_api_key( 'openai' );

        $this->assertArrayNotHasKey( 'openai', $stored['plume_provider_keys'] );
        $this->assertArrayHasKey( 'claude', $stored['plume_provider_keys'] );
        $reloaded = new ProviderSettings();
        $this->assertSame( '', $reloaded->get_api_key( 'openai' ) );
        $this->assertSame( 'sk-ant-keep-me', $reloaded->get_api_key( 'claude' ) );
    }

    public function test_delete_api_key_does_not_write_when_nothing_is_stored(): void {
        Functions\when( 'get_option' )->justReturn( [] );
        Functions\expect( 'update_option' )->never();

        ( new ProviderSettings() )->delete_api_key( 'gemini' );

        $this->addToAssertionCount( 1 ); // Brain Monkey verifies never() on tearDown.
    }

    public function test_delete_api_key_ignores_unknown_provider(): void {
        Functions\when( 'get_option' )->justReturn( [ 'unknown' => 'x' ] );
        Functions\expect( 'update_option' )->never();

        ( new ProviderSettings() )->delete_api_key( 'unknown' );

        $this->addToAssertionCount( 1 );
    }

    public function test_set_api_key_with_empty_value_deletes_the_entry(): void {
        $stored = [];
        $this->stub_option_store( $stored );

        $settings = new ProviderSettings();
        $settings->set_api_key( 'gemini', 'g-key' );
        $settings->set_api_key( 'gemini', '' );

        // No encrypted empty string is left behind.
        $this->assertArrayNotHasKey( 'gemini', $stored['plume_provider_keys'] );
    }

    public function test_key_source_is_env_when_environment_variable_is_set(): void {
        $stored = [];
        $this->stub_option_store( $stored );
        ( new ProviderSettings() )->set_api_key( 'openai', 'sk-proj-from-db' );

        putenv( 'OPENAI_API_KEY=sk-from-env' );
        try {
            // The environment wins even when a stored key exists.
            $this->assertSame( 'env', ( new ProviderSettings() )->key_source( 'openai' ) );
        } finally {
            putenv( 'OPENAI_API_KEY' );
        }
    }

    public function test_key_source_is_stored_for_a_database_key(): void {
        $stored = [];
        $this->stub_option_store( $stored );
        putenv( 'CLAUDE_API_KEY' );
        ( new ProviderSettings() )->set_api_key( 'claude', 'sk-ant-from-db' );

        $this->assertSame( 'stored', ( new ProviderSettings() )->key_source( 'claude' ) );
    }

    public function test_key_source_is_empty_when_no_key_is_set(): void {
        Functions\when( 'get_option' )->justReturn( [] );
        putenv( 'GEMINI_API_KEY' );

        $this->assertSame( '', ( new ProviderSettings() )->key_source( 'gemini' ) );
    }

    public function test_key_source_is_empty_for_ollama(): void {
        Functions\when( 'get_option' )->justReturn( [ 'ollama' => 'x' ] );

        $this->assertSame( '', ( new ProviderSettings() )->key_source( 'ollama' ) );
    }

    public function test_key_source_is_empty_for_a_legacy_encrypted_empty_string(): void {
        $stored = [];
        $this->stub_option_store( $stored );
        putenv( 'CLAUDE_API_KEY' );

        // Older versions stored an encrypted '' when a key was cleared.
        $encrypt = new \ReflectionMethod( ProviderSettings::class, 'encrypt' );
        $stored['plume_provider_keys'] = [ 'claude' => $encrypt->invoke( null, '' ) ];

        $this->assertSame( '', ( new ProviderSettings() )->key_source( 'claude' ) );
    }

    // ── TEMPORARY(#1020): has_any_key() ───────────────────────────────────────
    // Keep this block: ProviderFactory::use_ai_client_for_text() also calls has_any_key(), so it outlives #1020.

    public function test_has_any_key_false_when_no_key_anywhere(): void {
        Functions\when( 'get_option' )->justReturn( [] );
        $this->assertFalse( ( new ProviderSettings() )->has_any_key() );
    }

    public function test_has_any_key_true_for_a_database_key(): void {
        $stored = [];
        Functions\when( 'get_option' )->alias( function( $k, $d = null ) use ( &$stored ) { return $stored[ $k ] ?? $d; } );
        Functions\when( 'update_option' )->alias( function( $k, $v ) use ( &$stored ) {
            $stored[ $k ] = $v;
            return true;
        } );
        if ( ! defined( 'AUTH_KEY' ) )         define( 'AUTH_KEY',         'test-auth-key-32-chars-exactly!!' );
        if ( ! defined( 'SECURE_AUTH_KEY' ) )  define( 'SECURE_AUTH_KEY',  'test-secure-auth-32-chars!!!!!!' );

        $settings = new ProviderSettings();
        $settings->set_api_key( 'gemini', 'g-key' );

        $this->assertTrue( ( new ProviderSettings() )->has_any_key() );
    }

    public function test_has_any_key_true_for_an_environment_variable(): void {
        Functions\when( 'get_option' )->justReturn( [] );
        putenv( 'OPENAI_API_KEY=sk-from-env' );
        try {
            $this->assertTrue( ( new ProviderSettings() )->has_any_key() );
        } finally {
            putenv( 'OPENAI_API_KEY' );
        }
    }

    public function test_has_any_key_ignores_ollama(): void {
        Functions\when( 'get_option' )->alias( fn( $k, $d = null ) => 'plume_provider_keys' === $k ? [ 'ollama' => 'x' ] : $d );
        $this->assertFalse( ( new ProviderSettings() )->has_any_key() );
    }
}
