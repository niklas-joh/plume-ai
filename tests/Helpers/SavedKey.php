<?php
/**
 * A provider key as an existing site holds it.
 *
 * @package Plume\Tests\Helpers
 */

declare( strict_types=1 );

namespace Plume\Tests\Helpers;

use Plume\Settings\ProviderSettings;

/**
 * Puts a key straight into the stored option, encrypted as ProviderSettings encrypts it.
 *
 * For tests about a site that already has a key. Going through set_api_key() would tie them to
 * what the settings screen still accepts.
 *
 * @since NEXT_VERSION
 */
final class SavedKey {

	/**
	 * Store a key for a provider.
	 *
	 * @since NEXT_VERSION
	 * @param string $provider Provider slug.
	 * @param string $key      Plaintext key.
	 * @return void
	 */
	public static function store( string $provider, string $key ): void {
		// tests/InstallCheck/probe.php carries its own copy of this logic because that file runs
		// inside the installed plugin where this class is not autoloaded.
		$encrypt           = new \ReflectionMethod( ProviderSettings::class, 'encrypt' );
		$keys              = get_option( 'plume_provider_keys', [] );
		$keys              = is_array( $keys ) ? $keys : [];
		$keys[ $provider ] = $encrypt->invoke( null, $key );
		update_option( 'plume_provider_keys', $keys );
	}
}
