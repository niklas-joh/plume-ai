<?php
/**
 * Suggested privacy policy text for Plume Pro.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Licensing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds Plume Pro's section to Settings, Privacy, "Policy guide".
 *
 * The same facts are in the External services section of Plume Pro's readme.txt.
 *
 * @since 2.4.0
 */
final class PrivacyPolicy {

	/**
	 * Hook the policy text.
	 *
	 * @since 2.4.0
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_init', [ self::class, 'add_content' ] );
	}

	/**
	 * Register the suggested policy text with WordPress.
	 *
	 * @since 2.4.0
	 * @return void
	 */
	public static function add_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content( 'Plume Pro', wp_kses_post( wpautop( self::text(), false ) ) );
	}

	/**
	 * The policy text, as plain paragraphs separated by blank lines.
	 *
	 * @since 2.4.0
	 * @return string
	 */
	public static function text(): string {
		$freemius = sprintf(
			'<a href="%1$s">%2$s</a>, <a href="%3$s">%4$s</a>',
			esc_url( 'https://freemius.com/terms/' ),
			esc_html__( 'Freemius terms', 'plume-pro' ),
			esc_url( 'https://freemius.com/privacy/' ),
			esc_html__( 'Freemius privacy policy', 'plume-pro' )
		);

		$paragraphs = [
			__( 'This site uses Plume Pro, which is sold and licensed through Freemius (api.freemius.com, wp.freemius.com). When a licence is activated, Plume Pro sends Freemius the first name, last name and email address of the WordPress user who activates it (this may be someone other than the buyer, for example an agency), a random site identifier, the site address, whether the site looks like a local or staging site, and the Plume Pro and Freemius software versions. Afterwards it reports whether Plume Pro is active, deactivated or uninstalled. About once a day, the Freemius software in Plume Pro also checks the licence, using WordPress\'s scheduled tasks, and sends the site address, the site identifier and the Plume Pro and Freemius software versions again. It also looks for updates when WordPress checks for plugin updates. This lets the licence owner manage where the licence is used and makes sure updates only go to authorised sites.', 'plume-pro' ),
			__( '"Diagnostic info" (WordPress and PHP versions, site title and language) and the list of plugins and themes are off by default and are only sent if they are turned on during activation. Plume Pro does not sign anyone up for Freemius newsletters.', 'plume-pro' ),
			__( 'After activation, Plume Pro sends the Plume managed service (plume-proxy.plumewp.workers.dev) the site\'s Plume token with the Freemius install and licence numbers, so the service can confirm the licence with Freemius and apply the Pro allowance. It checks again when an administrator changes the licence, and when an administrator opens a Plume screen: at most once a day after a check that applied the Pro allowance, and at most once an hour otherwise. A change of licence or AI connection ends that wait.', 'plume-pro' ),
			__( 'When an administrator presses "Plan now" or "Plan overnight" under "Plan my week", and once a week if the weekly plan is switched on, Plume Pro asks Plume AI to suggest and write posts for the free days on the calendar. Plume AI sends the site\'s category names, recent post titles and writing voice settings, then each chosen title, to the text provider the site already uses, which is the Plume managed service, an API key the site owner added, or Claude connected in WordPress. This is the same information Plume AI sends when a post is written by hand. Every post it writes is saved as a draft, and nothing is published until a person schedules or publishes it.', 'plume-pro' ),
			__( 'When you set up your site, Plume Pro asks Plume AI to send, to the connection your site uses: what you wrote about your business, your answers (with any contact details you type), your site\'s name, tagline and language, whether WooCommerce is active, your writing voice settings, the names of your contact forms, the titles and descriptions of up to 20 pictures from your media library, and the pages already planned or written in this set-up. This happens when you press the button that starts each part. Once you have asked for your pages, Plume carries on writing the ones you ticked if you leave the screen, until they are written, it cannot go on, or you press Stop here.', 'plume-pro' ),
			__( 'When you press Read my site: words from up to 12 published pages (if your site is closed to visitors, this can include a page meant for members only), the titles of other pages in your menus and whether WooCommerce is active. When you tell Plume in a sentence instead: that sentence, the titles of the pages it can write again and whether WooCommerce is active. When a new version of a page is written, whether or not your site was read: that page\'s text (the same goes for a closed site), the words of its links, the descriptions of its pictures and the names of its forms.', 'plume-pro' ),
			__( 'What you typed and the planned pages are kept on your site until you start again, put a published site back or delete Plume Pro. Once you publish, Plume Pro also keeps a record of what it changed, so that you can put it back. The set-up is covered by WordPress\'s personal data export and erase tools.', 'plume-pro' ),
			__( 'When you change an address, phone number or email address across your site: for an address, when you press Check the sentences, Plume Pro asks Plume AI to send, to the connection your site uses, the old and new address and the title, date and nearby sentences of each place found, including drafts, scheduled and private posts. Password protected posts are left out. For a phone number or email address, nothing is sent beyond your chat message. Plume Pro keeps the places found for up to 30 days, and a record of the last five changes for up to 90 days so that you can put them back. Both are covered by WordPress\'s personal data export and erase tools.', 'plume-pro' ),
			__( 'When you run a site check, and once a month while Every month is on (with a second look a day later at any new link that seems dead), this site opens the web addresses its pages, posts, menus and footer link to, to see whether they still work. Those sites see this server\'s address, as with any visit. The check itself sends nothing to Plume. While Email me is on, this site emails the administrator who switched it on, at most once a month, through its own mail. Plume Pro keeps what the check found for up to 90 days, and which user switched it on.', 'plume-pro' ),
			__( 'Plume Pro keeps its settings (on or off, how many posts to plan, and which user switched it on) on the site. Planned posts are ordinary drafts. They stay until someone deletes them, including after Plume Pro is removed, and Plume Pro\'s own export and erase do not cover them. Plume Pro also keeps a record of each background run, including the user it acted as. While Plume Pro is active, finished run records are deleted after 90 days, are removed when that user is deleted, and are covered by WordPress\'s personal data export and erase tools. When the Plume managed service writes the posts, it keeps a monthly total and short run records for the last three months to apply its background allowance, and never the content.', 'plume-pro' ),
			sprintf(
				/* translators: %s: links to the Freemius terms and privacy policy. */
				__( 'Freemius terms and privacy: %s', 'plume-pro' ),
				$freemius
			),
		];

		return implode( "\n\n", $paragraphs );
	}
}
