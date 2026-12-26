<?php
/**
 * Connects Claude in WordPress on the test site for real-api-chat.spec.js, and takes it
 * away again. Run it with `wp eval`, with PLUME_E2E_STAGE defined as one of:
 *
 * - load: load the provider plugin from .artifacts/ on every request, and note the settings.
 * - connect: store the key read from .artifacts/live-e2e-key and choose the connected route.
 * - restore: remove the key, the loader and the choice, and put the noted settings back.
 *
 * The loader takes effect from the next PHP process, so load and connect are two runs.
 * For a throwaway test site only.
 *
 * @package Plume
 */

declare( strict_types=1 );

if ( ! defined( 'ABSPATH' ) || ! defined( 'PLUME_E2E_STAGE' ) ) {
	exit;
}

( static function ( string $stage ): void {
	$loader   = WPMU_PLUGIN_DIR . '/plume-e2e-connected-claude.php';
	$key_file = PLUME_DIR . '.artifacts/live-e2e-key';
	$noted    = 'plume_e2e_before_connecting';
	$options  = [ 'plume_connection', 'plume_default_provider', 'plume_chat_model' ];
	$key_name = 'connectors_ai_anthropic_api_key';

	if ( 'load' === $stage ) {
		$plugin = PLUME_DIR . '.artifacts/connected-provider/ai-provider-for-anthropic/plugin.php';
		if ( ! file_exists( $plugin ) ) {
			WP_CLI::error( 'The provider plugin is missing. Run .github/actions/live-tests/get-anthropic-provider.sh first.' );
		}
		wp_mkdir_p( WPMU_PLUGIN_DIR );
		file_put_contents( $loader, '<?php require_once ' . var_export( $plugin, true ) . ";\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.DevelopmentFunctions
		if ( false === get_option( $noted ) ) {
			$before = [];
			foreach ( $options as $option ) {
				$before[ $option ] = get_option( $option, null );
			}
			update_option( $noted, $before );
		}
		return;
	}

	if ( 'connect' === $stage ) {
		$key = file_exists( $key_file ) ? trim( (string) file_get_contents( $key_file ) ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( file_exists( $key_file ) ) {
			wp_delete_file( $key_file );
		}
		if ( '' === $key ) {
			WP_CLI::error( 'No key was handed over.' );
		}
		update_option( $key_name, $key );
		// WordPress empties a key it cannot validate.
		if ( get_option( $key_name ) !== $key ) {
			WP_CLI::error( 'WordPress did not keep the key.' );
		}
		update_option( 'plume_default_provider', 'claude' );
		update_option( 'plume_chat_model', 'claude-haiku-5-5' );
		update_option( 'plume_connection', 'connected' );
		// This process started before the key was stored, so ask with it directly.
		$registry = WordPress\AiClient\AiClient::defaultRegistry();
		$registry->setProviderRequestAuthentication( 'anthropic', new WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication( $key ) );
		$factory = new Plume\Providers\ProviderFactory( new Plume\Settings\ProviderSettings() );
		// Both, so that a key left in Plume on a local site cannot answer instead.
		if ( ! $factory->uses_connected_provider() || ! $factory->check_connected_provider() ) {
			WP_CLI::error( 'Claude, connected in WordPress, cannot write text on this site.' );
		}
		return;
	}

	if ( 'restore' === $stage ) {
		delete_option( $key_name );
		wp_delete_file( $key_file );
		wp_delete_file( $loader );
		delete_option( Plume\Providers\ProviderFactory::AI_CLIENT_TEXT_OPTION );
		$before = get_option( $noted );
		if ( is_array( $before ) ) {
			foreach ( $before as $option => $value ) {
				null === $value ? delete_option( $option ) : update_option( $option, $value );
			}
			delete_option( $noted );
		}
	}
} )( (string) PLUME_E2E_STAGE );
