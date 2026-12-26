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
 * @since 2.5.0
 */
final class RegionRefusal {

	/**
	 * Error code, shared with the Worker's response `code` and the chat's no-retry list.
	 *
	 * @since 2.5.0
	 */
	public const CODE = 'region_unsupported';

	/**
	 * Transient holding the Unix time of the latest refusal. Absent when there is none.
	 * Removed by `uninstall.php`, which cannot load this class, so keep the literal there in step.
	 *
	 * @since 2.5.0
	 */
	public const TRANSIENT = 'plume_region_unsupported';

	/**
	 * How long a refusal is remembered without a new one.
	 *
	 * @since 2.5.0
	 */
	public const REMEMBER_FOR = DAY_IN_SECONDS;

	/**
	 * Record a refusal, or renew the last one.
	 *
	 * @since 2.5.0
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
	 * @since 2.5.0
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
	 * @since 2.5.0
	 * @return bool
	 */
	public static function is_flagged(): bool {
		$stored = get_transient( self::TRANSIENT );
		return is_numeric( $stored ) && (int) $stored > 0;
	}

	/**
	 * The plugin's own message for a refused region.
	 *
	 * It does not send the person to Claude through WordPress: Claude is the provider that
	 * refused, and no other connected provider writes for Plume.
	 *
	 * @since 2.5.0
	 * @since NEXT_VERSION No longer suggests connecting a provider in WordPress.
	 * @return string Translatable, user-facing message.
	 */
	public static function message(): string {
		return __( 'The managed service is not available in the region this site is hosted in. You can still use Plume with your own API key: add one under Plume, Settings, Providers.', 'plume' );
	}

	/**
	 * Where to add an own key.
	 *
	 * @since 2.5.0
	 * @return string Admin URL of Plume's settings screen.
	 */
	public static function settings_url(): string {
		return admin_url( 'admin.php?page=plume-settings' );
	}
}
