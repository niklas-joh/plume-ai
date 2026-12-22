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
		wp_add_privacy_policy_content( 'Plume AI - Write and Design', wp_kses_post( wpautop( self::text(), false ) ) );
	}

	/**
	 * The suggested text, one translatable string per paragraph.
	 *
	 * The IP address sentence mirrors readme.txt, External services, but speaks of the site's
	 * server rather than "your" IP address, because this text is read by the site's visitors.
	 *
	 * @since 2.3.0
	 * @since 2.4.0 Usage statistics no longer include the site address. The IP sentence also mentions the network.
	 * @since 2.4.0 Names the image route through the AI provider connected in WordPress.
	 * @since NEXT_VERSION Names chat through the AI provider connected in WordPress.
	 * @return string Paragraphs separated by blank lines.
	 */
	public static function text(): string {
		$link = '<a href="' . esc_url( self::POLICY_URL ) . '">' . esc_html__( 'Plume privacy policy', 'plume' ) . '</a>';

		$paragraphs = [
			__( 'This site uses the Plume AI plugin. Content you submit to its AI features is sent to the AI provider chosen by the site owner and, when the site has no own API key, through the Plume managed service, which records usage statistics including this site\'s address unless the site owner turns off "Share managed-service request statistics". When the site owner has chosen to use Claude through the connection set up in WordPress, messages and the site content they need are sent to Anthropic with the credentials WordPress holds, and not through Plume. When the site owner has chosen to generate images through the AI provider connected in WordPress, the image description is sent to that provider with the credentials WordPress holds, and not through Plume.', 'plume' ),
			__( 'If the site owner has turned on "Share usage statistics with Plume", the plugin also sends Plume usage statistics with a random install ID and without this site\'s address: versions, language and plan, which AI features and providers are used, and from which plugin screens, which suggested next steps and upgrade links are clicked, whether AI requests succeed, and timings and token counts. No content, prompts, names, email addresses or other personal data of visitors or users are sent. The statistics are kept with Cloudflare for up to 90 days and copied daily to Plume\'s Google Cloud project in the EU, where they are kept for up to 2 years.', 'plume' ),
			__( 'When Plume runs a task in the background, it keeps the task, and any change it proposes (such as the text of a new post) for you to approve, on this site. A change nobody decides is dropped after 30 days, and decided changes and finished tasks are deleted after 90 days. They are also removed when the user they ran for is deleted, and are covered by WordPress\'s personal data export and erase tools. These records are kept only on this site. If the site has no AI key of its own, a task that writes text uses the Plume managed service, which keeps a monthly total and short run records for the last three months to apply its background allowance, and never the content.', 'plume' ),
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
