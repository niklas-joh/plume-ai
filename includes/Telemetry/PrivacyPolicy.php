<?php
/**
 * Suggested privacy policy text for sites using Plume.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Telemetry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds Plume's paragraph to the Settings > Privacy policy guide.
 *
 * @since 2.3.0
 */
final class PrivacyPolicy {

	/**
	 * Plume's privacy policy. Not UTM-tagged: this text is copied into the site's own
	 * public privacy policy, not shown on a plugin screen.
	 *
	 * @since 2.3.0
	 */
	public const POLICY_URL = PLUME_WEBSITE_URL . '/privacy-policy';

	/**
	 * Hook the privacy policy content.
	 *
	 * @since 2.3.0
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_init', [ self::class, 'add_content' ] );
	}

	/**
	 * Register the suggested text with WordPress.
	 *
	 * @since 2.3.0
	 * @return void
	 */
	public static function add_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content( 'Plume AI', wp_kses_post( wpautop( self::text(), false ) ) );
	}

	/**
	 * The suggested text, one translatable string per paragraph.
	 *
	 * The IP address sentence speaks of the site's server rather than "your" IP address,
	 * because this text is read by the site's visitors.
	 *
	 * @since 2.3.0
	 * @since 2.4.0 Usage statistics no longer include the site address. The IP sentence also mentions the network.
	 * @since 2.4.0 Names the image route through the AI provider connected in WordPress.
	 * @since 2.6.0 Background runs are described by Plume Pro, which now keeps them.
	 * @since 2.7.0 Names chat through the AI provider connected in WordPress, and the
	 *                     picture sent there for alt text. A saved key no longer keeps content off
	 *                     the managed service once the site has switched to Plume credits.
	 * @since NEXT_VERSION Says what asking for a change to a page or a post sends, a picture made with Plume credits,
	 *                     removing a photo's background, fonts downloaded for a designed page, and a page
	 *                     opened on another website.
	 * @return string Paragraphs separated by blank lines.
	 */
	public static function text(): string {
		$link = '<a href="' . esc_url( self::POLICY_URL ) . '">' . esc_html__( 'Plume privacy policy', 'plume' ) . '</a>';

		$paragraphs = [
			__( 'This site uses the Plume AI plugin. Content you submit to its AI features is sent to the AI provider chosen by the site owner and, when the site uses Plume credits and does not write with its own API key or Ollama, through the Plume managed service, which records usage statistics including this site\'s address unless the site owner turns off "Share managed-service request statistics". When the site owner has chosen to use Claude through the connection set up in WordPress, messages and the site content they need, including a small copy of a featured image when its alt text is written, are sent to Anthropic with the credentials WordPress holds, and not through Plume. When the site owner has chosen to generate images through the AI provider connected in WordPress, the image description is sent to that provider with the credentials WordPress holds, and not through Plume.', 'plume' ),
			__( 'When someone asks Plume to change a page or a post in the editor, its title, excerpt and text as they are on screen, or the selected part, the request and up to two earlier ones are sent in the same way, and the titles and descriptions of matching pictures in the media library may be sent too. While part of a post is selected, its first words go with each chat message and are kept with it.', 'plume' ),
			__( 'When a picture is made with Plume credits, where Plume offers this, its description is sent through the Plume managed service to Cloudflare, whose AI checks the words and makes the picture. Neither service keeps either of them afterwards, except where the law requires it.', 'plume' ),
			__( 'When someone removes the background of a photo, a copy of the photo without its hidden details, such as where it was taken, is sent through the Plume managed service to Cloudflare, which removes the background, whichever AI the site writes with. Plume keeps neither the photo nor the result. The service counts how many backgrounds the site removes, to apply a monthly limit, and records usage statistics including this site\'s address unless the site owner turns off "Share managed-service request statistics". A site that does not otherwise use the service connects to it first, when an administrator chooses to, and sends its address.', 'plume' ),
			__( 'When someone asks Plume to design a page with new fonts, the site\'s server reads the list of fonts from WordPress.org and downloads the chosen ones from Google Fonts. Both receive this site\'s address. The files are kept on this site, so visitors of this site do not contact Google for them.', 'plume' ),
			__( 'When someone gives Plume the address of a page on another website and asks for a new page from it, the site\'s server opens that one page. The other website receives the server\'s IP address and a request naming Plume and its version. The page\'s words are then sent to the AI the site writes with.', 'plume' ),
			__( 'If the site owner has turned on "Share usage statistics with Plume", the plugin also sends Plume usage statistics with a random install ID and without this site\'s address: versions, language and plan, which AI features and providers are used, and from which plugin screens, which suggested next steps and upgrade links are clicked, whether AI requests succeed, and timings and token counts. No content, prompts, names, email addresses or other personal data of visitors or users are sent. The statistics are kept with Cloudflare for up to 90 days and copied daily to Plume\'s Google Cloud project in the EU, where they are kept for up to 2 years.', 'plume' ),
			__( 'Chats with Plume are kept in this site\'s database. They are included when a person\'s data is exported or erased with WordPress\'s privacy tools, and deleted when their account is deleted.', 'plume' ),
			__( 'The site\'s IP address, and the network it belongs to, is processed by Cloudflare to deliver each request and to limit abuse, and may appear in Cloudflare\'s short-lived request logs, but neither is recorded in the usage statistics.', 'plume' ),
			sprintf(
				/* translators: %s: link to the Plume privacy policy. */
				__( 'More information: %s', 'plume' ),
				$link
			),
		];
		return implode( "\n\n", $paragraphs );
	}
}
