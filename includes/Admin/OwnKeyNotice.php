<?php
/**
 * Admin notice saying that keys saved in Plume and Ollama are ending.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Admin;

use Plume\Admin\Concerns\DetectsPlumeAdminPage;
use Plume\Core\OwnKeyEnding;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shows OwnKeyEnding's notice to administrators on Plume screens, and records a dismissal.
 *
 * The home draws the same notice itself, from ChatPage::connection_data().
 *
 * @since NEXT_VERSION
 */
class OwnKeyNotice {

	use DetectsPlumeAdminPage;

	/**
	 * The admin-post action, and nonce action, of the Dismiss link.
	 *
	 * @since NEXT_VERSION
	 */
	public const ACTION = 'plume_dismiss_own_key_notice';

	/**
	 * Register the notice and its dismissal.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register(): void {
		\add_action( 'admin_notices', [ self::class, 'maybe_display' ] );
		\add_action( 'admin_post_' . self::ACTION, [ self::class, 'handle_dismiss' ] );
	}

	/**
	 * Render the notice on a Plume admin page other than the home.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function maybe_display(): void {
		if ( ! self::is_plume_admin_page() || self::is_plume_home() ) {
			return;
		}
		$notice = OwnKeyEnding::notice_for_current_user();
		if ( null === $notice ) {
			return;
		}

		$dismiss = \wp_nonce_url(
			\add_query_arg(
				[
					'action' => self::ACTION,
					'kind'   => $notice['kind'],
				],
				\admin_url( 'admin-post.php' )
			),
			self::ACTION
		);
		?>
		<div class="notice notice-warning">
			<p><?php echo \esc_html( $notice['message'] ); ?></p>
			<p>
				<?php if ( $notice['choose'] && ! self::is_settings_page() ) : ?>
					<a class="button button-primary" href="<?php echo \esc_url( AdminMenu::settings_url() ); ?>">
						<?php \esc_html_e( 'Choose in Settings', 'plume' ); ?>
					</a>
				<?php endif; ?>
				<a class="button-link" href="<?php echo \esc_url( $dismiss ); ?>">
					<?php \esc_html_e( 'Dismiss this notice', 'plume' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * Whether this is Settings, where a button leading to Settings would do nothing.
	 *
	 * @return bool
	 */
	private static function is_settings_page(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page detection, no state change.
		return isset( $_GET['page'] ) && 'plume-settings' === \sanitize_key( \wp_unslash( $_GET['page'] ) );
	}

	/**
	 * Record a dismissal and go back to the screen it came from.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function handle_dismiss(): void {
		if ( ! \current_user_can( 'manage_options' ) ) {
			\wp_die( \esc_html__( 'You do not have permission to manage plugin settings.', 'plume' ), '', [ 'response' => 403 ] );
		}
		\check_admin_referer( self::ACTION );

		OwnKeyEnding::dismiss( isset( $_GET['kind'] ) ? \sanitize_key( \wp_unslash( $_GET['kind'] ) ) : '' );

		$back = \wp_get_referer();
		\wp_safe_redirect( $back ? $back : AdminMenu::settings_url() );
		exit;
	}
}
