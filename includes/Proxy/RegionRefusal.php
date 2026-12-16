<?php
/**
 * What the plugin does when the managed service refuses a site's region.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Proxy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Modules\Images\ProviderPrompt;

/**
 * Remembers that the managed service refused this site because of where it is hosted, and
 * holds the one translatable message and the links that go with it.
 *
 * The AI providers do not serve every country. When one refuses a call for that reason the
 * Worker answers 403 with the code `region_unsupported` and charges nothing. The plugin shows
 * its own copy, never the Worker's, and points the person at a key of their own. The flag is
 * a transient holding the time of the refusal, so the admin notice can say so on any Plume
 * screen. The next successful managed call clears it, so a site that moves host recovers by
 * itself. It also expires after a day, and every new refusal renews it.
 *
 * @since NEXT_VERSION
 */
final class RegionRefusal {

	/**
	 * Error code, shared with the Worker's response `code` and the chat's no-retry list.
	 *
	 * @since NEXT_VERSION
	 */
	public const CODE = 'region_unsupported';

	/**
	 * Transient holding the Unix time of the latest refusal. Absent when there is none.
	 * Removed by `uninstall.php`, which cannot load this class, so keep the literal there in step.
	 *
	 * @since NEXT_VERSION
	 */
	public const TRANSIENT = 'plume_region_unsupported';

	/**
	 * How long a refusal is remembered without a new one.
	 *
	 * @since NEXT_VERSION
	 */
	public const REMEMBER_FOR = DAY_IN_SECONDS;

	/**
	 * Record a refusal, or renew the last one.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function flag(): void {
		set_transient( self::TRANSIENT, time(), self::REMEMBER_FOR );
	}

	/**
	 * Forget a refusal after a managed call went through.
	 *
	 * Reads before it writes, so the calls that succeed cost one transient read and nothing else.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function clear_if_flagged(): void {
		if ( self::is_flagged() ) {
			delete_transient( self::TRANSIENT );
		}
	}

	/**
	 * Whether the latest managed call was refused because of the site's region.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function is_flagged(): bool {
		$stored = get_transient( self::TRANSIENT );
		return is_numeric( $stored ) && (int) $stored > 0;
	}

	/**
	 * The plugin's own message for a refused region.
	 *
	 * The Connectors sentence is added only from WordPress 7.0, where that screen exists.
	 *
	 * @since NEXT_VERSION
	 * @return string Translatable, user-facing message.
	 */
	public static function message(): string {
		$message = __( 'The managed service is not available in the region this site is hosted in. You can still use Plume with your own API key: add one under Plume, Settings, Providers.', 'plume' );
		if ( self::has_connectors() ) {
			$message .= ' ' . __( 'On WordPress 7 you can also connect a provider under Settings, Connectors.', 'plume' );
		}
		return $message;
	}

	/**
	 * Where to add an own key.
	 *
	 * @since NEXT_VERSION
	 * @return string Admin URL of Plume's settings screen.
	 */
	public static function settings_url(): string {
		return admin_url( 'admin.php?page=plume-settings' );
	}

	/**
	 * Core's Connectors screen, or '' on a WordPress that has none.
	 *
	 * @since NEXT_VERSION
	 * @return string Admin URL, or ''.
	 */
	public static function connectors_url(): string {
		return self::has_connectors() ? admin_url( ProviderPrompt::CONNECTORS_PAGE ) : '';
	}

	/**
	 * Whether this WordPress ships the Connectors screen.
	 *
	 * @return bool
	 */
	private static function has_connectors(): bool {
		// Without the suffix, so that 7.0-RC1 and 7.1-beta2 count as WordPress 7.
		$version = (string) preg_replace( '/-.*$/', '', (string) get_bloginfo( 'version' ) );
		return version_compare( $version, '7.0', '>=' );
	}
}
