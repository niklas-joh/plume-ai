<?php
/**
 * The "Already bought Plume Pro?" card on the Plan and usage tab of Settings.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Admin;

use Plume\Extension\Hooks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tells a buyer where the licence key goes and where to manage the subscription.
 *
 * Plume AI carries no Freemius software and installs nothing, so this card is plain
 * text and links. It never locks a feature and never shows a notice. Whether Plume Pro is
 * active is learned from the `plume_licence_account_url` filter, which Plume Pro answers
 * with the address of its own licence page. Nothing is requested from PHP: the links
 * open only when an administrator follows them, and carry nothing about the site.
 *
 * @since 2.5.0
 */
final class LicencePanel {

	/**
	 * The Freemius customer portal for Plume Pro buyers (subscription, downloads, invoices).
	 *
	 * @since 2.5.0
	 */
	private const PORTAL_URL = 'https://customers.freemius.com/store/23302/';

	/**
	 * The Freemius licence recovery page: a buyer enters their email address and is sent the key.
	 *
	 * @since 2.5.0
	 */
	private const RECOVERY_URL = 'https://dashboard.freemius.com/license-recovery/47394/plume-pro/';

	/**
	 * The query-string slug that identifies Plume Pro's account page inside the admin.
	 *
	 * Mirrors `Plume\Licensing\Freemius::ACCOUNT_PAGE` on the Pro side, which the free plugin
	 * cannot reference directly (Extension-API contract forbids free→Pro dependencies).
	 *
	 * @since NEXT_VERSION
	 */
	private const PRO_ACCOUNT_SLUG = 'plume-pro-account';

	/**
	 * Print the card.
	 *
	 * Before Plume Pro has a licence its address is the screen that asks for the key. After
	 * that it is the account page, where the licence is renewed or changed.
	 *
	 * @since 2.5.0
	 * @since NEXT_VERSION The button says which of the two pages it opens.
	 * @return void
	 */
	public static function render(): void {
		$account_url = self::account_url();
		?>
		<div class="card plume-upgrade-card plume-licence-card">
			<?php if ( '' !== $account_url ) : ?>
				<h2><?php esc_html_e( 'Your Plume Pro licence', 'plume' ); ?></h2>
				<p><?php esc_html_e( 'Plume Pro is active on this site.', 'plume' ); ?></p>
				<div class="plume-upgrade-actions">
					<a href="<?php echo esc_url( $account_url ); ?>" class="button">
						<?php
						// The Account page of Plume Pro (its Licensing\Freemius::ACCOUNT_PAGE), which only opens once a licence is active.
						echo esc_html(
							str_contains( $account_url, 'page=' . self::PRO_ACCOUNT_SLUG )
								? __( 'Manage your licence and renewal', 'plume' )
								: __( 'Enter your licence key', 'plume' )
						);
						?>
					</a>
				</div>
			<?php else : ?>
				<h2><?php esc_html_e( 'Already bought Plume Pro?', 'plume' ); ?></h2>
				<ol>
					<li>
						<?php esc_html_e( 'Find your download and licence key in your purchase email.', 'plume' ); ?>
						<?php echo self::external_link( self::RECOVERY_URL, __( 'Lost it? Get your key by email', 'plume' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					</li>
					<li><?php esc_html_e( 'Install the download under Plugins, Add New Plugin, Upload Plugin, then activate it.', 'plume' ); ?></li>
					<li><?php esc_html_e( 'Plume Pro asks for your licence key after you activate it.', 'plume' ); ?></li>
				</ol>
			<?php endif; ?>
			<p>
				<?php echo self::external_link( self::PORTAL_URL, __( 'Manage your subscription, downloads and invoices', 'plume' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Whether Plume Pro is active on this site.
	 *
	 * The plan cannot tell: a site still counts as free until the licence is linked.
	 *
	 * @since 2.6.0
	 * @return bool
	 */
	public static function pro_is_active(): bool {
		return '' !== self::account_url();
	}

	/**
	 * Where Plume Pro's own licence page is, or '' when Plume Pro is not active.
	 *
	 * Only an address inside this site's admin is accepted, so a stray filter callback can
	 * never turn the button into a link to another site.
	 *
	 * @since 2.5.0
	 * @return string
	 */
	private static function account_url(): string {
		$url = apply_filters( Hooks::LICENCE_ACCOUNT_URL, '' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- It is 'plume_licence_account_url'.
		if ( ! is_string( $url ) || '' === $url ) {
			return '';
		}
		return str_starts_with( $url, admin_url() ) ? $url : '';
	}

	/**
	 * A link to another site, opened in a new tab and announced as such.
	 *
	 * @since 2.5.0
	 * @param string $url   Address to open.
	 * @param string $label Visible text, already translated.
	 * @return string Escaped HTML.
	 */
	private static function external_link( string $url, string $label ): string {
		return sprintf(
			'<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s<span class="screen-reader-text"> %3$s</span></a>',
			esc_url( $url ),
			esc_html( $label ),
			esc_html__( '(opens in a new tab)', 'plume' )
		);
	}
}
