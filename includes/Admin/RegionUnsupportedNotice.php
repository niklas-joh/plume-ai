<?php
/**
 * Admin notice shown when the managed service refused the site's region.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Admin;

use Plume\Admin\Concerns\DetectsPlumeAdminPage;
use Plume\Core\Connection;
use Plume\Proxy\RegionRefusal;
use Plume\Settings\ProviderSettings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tells the site owner, on Plume screens only, that the managed service does not serve the
 * region the site is hosted in, and where to add a key of their own.
 *
 * Unlike SiteUnreachableNotice there is no retry button: a retry cannot change where the site
 * is hosted. It disappears by itself after the next successful managed call, or once the site
 * has an own API key, which is what it asks for.
 *
 * @since 2.5.0
 */
class RegionUnsupportedNotice {

	use DetectsPlumeAdminPage;

	/**
	 * Register the notice.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public static function register(): void {
		\add_action( 'admin_notices', [ self::class, 'maybe_display' ] );
	}

	/**
	 * Render the notice for an administrator on a Plume admin page while a refusal is on record.
	 *
	 * Not on the home, which shows the same message above the chat box.
	 *
	 * @since 2.5.0
	 * @since NEXT_VERSION Left off the home.
	 * @return void
	 */
	public static function maybe_display(): void {
		if ( ! \current_user_can( 'manage_options' ) || ! self::is_plume_admin_page() || self::is_plume_home() ) {
			return;
		}
		// On the WordPress AI provider route the service's regions do not matter.
		if ( ! RegionRefusal::is_flagged() || Connection::CONNECTED === Connection::get() ) {
			return;
		}
		// The person has done what the notice asks.
		if ( ( new ProviderSettings() )->has_any_key() ) {
			return;
		}

		$connectors = RegionRefusal::connectors_url();
		?>
		<div class="notice notice-warning">
			<p>
				<strong><?php \esc_html_e( 'The managed service is not available for this site', 'plume' ); ?></strong>
			</p>
			<p><?php echo \esc_html( RegionRefusal::message() ); ?></p>
			<p>
				<a class="button button-primary" href="<?php echo \esc_url( RegionRefusal::settings_url() ); ?>">
					<?php \esc_html_e( 'Add your own API key', 'plume' ); ?>
				</a>
				<?php if ( '' !== $connectors ) : ?>
					<a class="button" href="<?php echo \esc_url( $connectors ); ?>">
						<?php \esc_html_e( 'Open Connectors', 'plume' ); ?>
					</a>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}
}
