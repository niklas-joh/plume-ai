<?php
/**
 * Changing an address, phone number or email address across a site: who may, when, and why not.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteWords;

use Plume\Extension\Content;
use Plume\Pro\Admin\SiteWordsPage;
use Plume\Pro\Licensing\Freemius;
use Plume\Pro\Skills\PlanMyWeek;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The rules of the feature and what it adds to WordPress.
 *
 * A reason against is `{code, message, url}`. The codes are those of Plume's Content, and besides
 * them `licence` and `switched_off`. Putting a change back stays available whatever the reason.
 *
 * @since NEXT_VERSION
 */
final class SiteWords {

	/**
	 * The licence check in place of Freemius's, for tests.
	 *
	 * @var callable|null
	 */
	private static $licence_check = null;

	/**
	 * Hook the routes, the preview, the screen and the chat tool. Call once Plume AI has loaded and
	 * offers 'content.words'.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register(): void {
		\add_action( 'rest_api_init', [ WordsRestController::class, 'register_routes' ] );
		\add_action( 'parse_request', [ WordsPreview::class, 'serve' ] );
		\add_action( 'wp_abilities_api_init', [ ChatTool::class, 'register' ] );
		SiteWordsPage::register();
	}

	/**
	 * Replace the licence check. For tests only.
	 *
	 * @internal
	 * @since NEXT_VERSION
	 * @param callable|null $check Returns whether the licence is paid and active. Null restores Freemius's.
	 * @return void
	 */
	public static function check_licence_with( ?callable $check ): void {
		self::$licence_check = $check;
	}

	/**
	 * Whether the feature is switched on.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function enabled(): bool {
		/**
		 * Filters whether an address, phone number or email address can be changed across the site.
		 *
		 * Return false to switch off the chat tool, the home card and new changes. Putting a change
		 * back stays.
		 *
		 * @since NEXT_VERSION
		 * @param bool $enabled Default true.
		 */
		return (bool) \apply_filters( 'plume_pro_site_words_enabled', true );
	}

	/**
	 * Whether the Plume Pro licence is paid and active.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function licensed(): bool {
		return null !== self::$licence_check ? (bool) ( self::$licence_check )() : PlanMyWeek::has_licence();
	}

	/**
	 * Whether this person may change words across the site: an editor or an administrator.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function may_use(): bool {
		return \current_user_can( 'edit_others_posts' ) && \current_user_can( 'publish_posts' )
			&& \current_user_can( 'edit_others_pages' ) && \current_user_can( 'publish_pages' );
	}

	/**
	 * Why nothing new can be looked for or changed now.
	 *
	 * @since NEXT_VERSION
	 * @return array{code: string, message: string, url: string}|null Null when it can.
	 */
	public static function blocked(): ?array {
		$reason = static fn( string $code, string $message, string $url = '' ): array => [
			'code'    => $code,
			'message' => $message,
			'url'     => $url,
		];
		if ( ! self::enabled() ) {
			return $reason( 'switched_off', \__( 'Changing details across your site is switched off.', 'plume-pro' ) );
		}
		if ( ! self::licensed() ) {
			return $reason( 'licence', \__( 'Your Plume Pro licence has ended. You can still put a change back.', 'plume-pro' ), Freemius::licence_page_url() );
		}
		$refusal = Content::refusal();

		return null === $refusal ? null : $reason(
			$refusal['code'],
			$refusal['message'],
			'writes_off' === $refusal['code'] && \current_user_can( 'manage_options' ) ? \admin_url( 'admin.php?page=plume-settings' ) : ''
		);
	}

	/**
	 * Address of the screen.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public static function url(): string {
		return \admin_url( 'admin.php?page=' . SiteWordsPage::SLUG );
	}

	/**
	 * The card for the chat home, while a change is open.
	 *
	 * @since NEXT_VERSION
	 * @return array{title: string, text: string, url: string}|null
	 */
	public static function card(): ?array {
		if ( ! self::enabled() || ! self::may_use() ) {
			return null;
		}
		$card = WordsState::card();

		return null === $card ? null : $card + [ 'url' => self::url() ];
	}

	/**
	 * The row on the chat home that starts a change.
	 *
	 * @since NEXT_VERSION
	 * @return array<int, array{list: string, label: string, text: string}>
	 */
	public static function starters(): array {
		if ( ! self::enabled() || ! self::may_use() || ! self::licensed() ) {
			return [];
		}

		return [
			[
				'list'  => 'improve',
				'label' => \__( 'Change my address, phone or email across the site', 'plume-pro' ),
				'text'  => \__( 'Change across the site: our new address, phone number or email is', 'plume-pro' ) . ' ',
			],
		];
	}
}
