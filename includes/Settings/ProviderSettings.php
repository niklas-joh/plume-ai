<?php
/**
 * Encrypted storage and retrieval of AI provider API keys.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Settings;

use Plume\Core\Connection;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores and retrieves encrypted API keys for AI providers.
 *
 * Keys are AES-256-CBC encrypted using WordPress's AUTH_KEY and
 * SECURE_AUTH_KEY constants as the secret. If a matching environment
 * variable is set, it takes precedence over the database-stored key.
 */
class ProviderSettings {

	private const OPTION_KEY      = 'plume_provider_keys';
	private const CIPHER          = 'AES-256-CBC';
	private const VALID_PROVIDERS = [ 'claude', 'openai', 'gemini', 'ollama' ];
	private const ENV_VARS        = [
		'claude' => 'CLAUDE_API_KEY',
		'openai' => 'OPENAI_API_KEY',
		'gemini' => 'GEMINI_API_KEY',
	];

	/**
	 * Decrypted API keys keyed by provider slug.
	 *
	 * @var array<string, string>
	 */
	private array $keys;

	/**
	 * Load stored encrypted keys from the database on construction.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$raw        = get_option( self::OPTION_KEY, [] );
		$this->keys = is_array( $raw ) ? $raw : [];
	}

	/**
	 * Return the plaintext API key for a provider.
	 *
	 * Environment variable takes precedence over the database value so
	 * server-level secrets can override per-site settings without touching the DB.
	 *
	 * A Claude key that a choice of connection set aside reads as not set, so every caller
	 * that would send with it follows from here. key_source() still reports it.
	 *
	 * @since 1.0.0
	 * @since NEXT_VERSION Empty for a Claude key that was set aside.
	 * @param string $provider Provider slug: 'claude', 'openai', 'gemini', or 'ollama'.
	 * @return string Decrypted API key, or empty string if none is set or in use.
	 */
	public function get_api_key( string $provider ): string {
		if ( 'claude' === $provider && '' !== Connection::unused_key() ) {
			return '';
		}

		$env_value = $this->env_key( $provider );
		if ( '' !== $env_value ) {
			return $env_value;
		}

		if ( ! isset( $this->keys[ $provider ] ) ) {
			return '';
		}
		return self::decrypt( $this->keys[ $provider ] );
	}

	/**
	 * Encrypt and persist an API key for a provider.
	 *
	 * Silently ignores unknown provider slugs. An empty key removes the stored
	 * entry rather than storing an encrypted empty string.
	 *
	 * @since 1.0.0
	 * @since 2.4.0 An empty key deletes the stored entry.
	 * @param string $provider Provider slug.
	 * @param string $key      Plaintext API key to store.
	 * @return void
	 */
	public function set_api_key( string $provider, string $key ): void {
		if ( ! in_array( $provider, self::VALID_PROVIDERS, true ) ) {
			return;
		}
		if ( '' === $key ) {
			$this->delete_api_key( $provider );
			return;
		}
		// A first Claude key added after Ollama was set aside is meant to be used. A spare one
		// that was already saved stays set aside, also when it is replaced.
		if ( 'claude' === $provider && 'ollama' === get_option( Connection::UNUSED_KEY_OPTION, '' )
			&& '' === $this->key_source( 'claude' ) ) {
			delete_option( Connection::UNUSED_KEY_OPTION );
		}

		$this->keys[ $provider ] = self::encrypt( $key );
		update_option( self::OPTION_KEY, $this->keys );
	}

	/**
	 * Remove the stored API key for a provider.
	 *
	 * Silently ignores unknown provider slugs, and skips the database write when
	 * nothing is stored for the provider. An environment-variable key is not
	 * affected: it lives outside WordPress.
	 *
	 * @since 2.4.0
	 * @param string $provider Provider slug.
	 * @return void
	 */
	public function delete_api_key( string $provider ): void {
		if ( ! in_array( $provider, self::VALID_PROVIDERS, true ) ) {
			return;
		}
		if ( ! array_key_exists( $provider, $this->keys ) ) {
			return;
		}
		unset( $this->keys[ $provider ] );
		update_option( self::OPTION_KEY, $this->keys );

		// With no Claude key left there is nothing to use again.
		if ( 'claude' === $provider && 'claude' === Connection::unused_key() && '' === $this->key_source( 'claude' ) ) {
			delete_option( Connection::UNUSED_KEY_OPTION );
		}
	}

	/**
	 * Report where the active API key for a provider comes from.
	 *
	 * When both an environment variable and a stored key exist, the environment
	 * variable wins (as in get_api_key()) and the stored ciphertext stays in the
	 * option; it cannot be removed from the settings screen until the server
	 * variable is gone. Providers without an API key (Ollama) always report ''.
	 *
	 * @since 2.4.0
	 * @param string $provider Provider slug.
	 * @return string 'env' for an environment-variable key, 'stored' for a
	 *                database key, or '' when no key is set.
	 */
	public function key_source( string $provider ): string {
		// Only key-based providers have a source; Ollama is configured by URL.
		if ( ! isset( self::ENV_VARS[ $provider ] ) ) {
			return '';
		}
		$env = $this->env_key( $provider );
		if ( '' !== $env ) {
			return 'env';
		}
		// A legacy entry that decrypts to '' counts as no key, as in has_key().
		if ( ! isset( $this->keys[ $provider ] ) ) {
			return '';
		}
		return '' !== self::decrypt( $this->keys[ $provider ] ) ? 'stored' : '';
	}

	/**
	 * Check whether a non-empty key is available for a provider.
	 *
	 * @since 1.0.0
	 * @param string $provider Provider slug.
	 * @return bool True if a key is set via environment variable or database.
	 */
	public function has_key( string $provider ): bool {
		return '' !== $this->get_api_key( $provider );
	}

	/**
	 * Check whether the site has its own key for any proxy-capable provider.
	 *
	 * Counts claude, openai and gemini only (Ollama needs no key), and includes
	 * environment-variable keys, like has_key().
	 *
	 * Used to tell a keyless site (served by Claude) from an own-key site (told which
	 * key is missing). ProviderFactory::use_ai_client_for_text() also calls it, to keep
	 * an own-key site's prompts off the WordPress AI Client.
	 *
	 * @since 2.1.0
	 * @return bool True if any of claude, openai or gemini has a key.
	 */
	public function has_any_key(): bool {
		foreach ( array_keys( self::ENV_VARS ) as $provider ) {
			if ( $this->has_key( $provider ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Return the API key set by the provider's environment variable.
	 *
	 * @since 2.4.0
	 * @param string $provider Provider slug.
	 * @return string The environment value, or empty string if unset or the
	 *                provider has no environment variable.
	 */
	private function env_key( string $provider ): string {
		$env_var = self::ENV_VARS[ $provider ] ?? null;
		if ( null === $env_var ) {
			return '';
		}
		$env_value = getenv( $env_var );
		return false === $env_value ? '' : $env_value;
	}

	// ── Encryption helpers ─────────────────────────────────────────────────────

	/**
	 * Derive the 256-bit encryption secret from WordPress salt constants.
	 *
	 * @since 1.0.0
	 * @return string Binary 32-byte key.
	 */
	private static function secret(): string {
		return hash( 'sha256', AUTH_KEY . SECURE_AUTH_KEY, true );
	}

	/**
	 * Encrypt a plaintext string with AES-256-CBC and base64-encode the result.
	 *
	 * IV is prepended as raw bytes (fixed length) rather than using a '::' separator,
	 * avoiding any ambiguity when binary IV bytes contain the separator sequence.
	 *
	 * @since 1.0.0
	 * @param string $plain Plaintext to encrypt.
	 * @return string Base64-encoded IV-prefixed ciphertext, or empty string on failure.
	 */
	private static function encrypt( string $plain ): string {
		$iv_len     = openssl_cipher_iv_length( self::CIPHER );
		$iv         = random_bytes( $iv_len );
		$ciphertext = openssl_encrypt( $plain, self::CIPHER, self::secret(), OPENSSL_RAW_DATA, $iv );
		if ( false === $ciphertext ) {
			return '';
		}
		return base64_encode( $iv . $ciphertext ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encoding encrypted API key, not obfuscation.
	}

	/**
	 * Decrypt a base64-encoded IV-prefixed ciphertext produced by encrypt().
	 *
	 * @since 1.0.0
	 * @param string $encoded Base64-encoded encrypted value.
	 * @return string Decrypted plaintext, or empty string on failure.
	 */
	private static function decrypt( string $encoded ): string {
		$iv_len  = openssl_cipher_iv_length( self::CIPHER );
		$decoded = base64_decode( $encoded, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding encrypted API key, not obfuscation.
		if ( false === $decoded || strlen( $decoded ) <= $iv_len ) {
			return '';
		}
		$iv         = substr( $decoded, 0, $iv_len );
		$ciphertext = substr( $decoded, $iv_len );
		$plain      = openssl_decrypt( $ciphertext, self::CIPHER, self::secret(), OPENSSL_RAW_DATA, $iv );
		return false === $plain ? '' : $plain;
	}
}
