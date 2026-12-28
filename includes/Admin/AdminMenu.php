<?php
/**
 * Registers the Plume admin menu and sub-menu pages.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Core\Access;
use Plume\Core\ModuleRegistry;
use Plume\Extension\Hooks;

/**
 * Registers the top-level Plume admin menu and all sub-menu pages.
 *
 * Four entries at most: Chat, SEO, Images and Settings. Old addresses still work,
 * and lead to one of them.
 */
class AdminMenu {

	/**
	 * Old addresses that now redirect to another screen.
	 */
	private const REDIRECTS = [ 'plume-chat', 'plume-generator', 'plume-usage', 'plume-upgrade' ];

	/**
	 * Most links an add-on may put on the chat home.
	 */
	private const MAX_HOME_LINKS = 4;

	/**
	 * Rows an add-on may add to the chat home's lists.
	 */
	private const MAX_HOME_STARTERS = 3;

	/**
	 * The home's lists, as `src/admin/home/starters.js` names them.
	 */
	private const STARTER_LISTS = [ 'write', 'improve', 'check' ];

	/**
	 * Register all admin menu and sub-menu pages via WordPress hooks.
	 *
	 * @since 1.0.0
	 * @since 2.3.0 Upgrade needs `manage_options`; SEO and Images are listed only while enabled.
	 * @since 2.6.0 Chat is the top-level screen; Dashboard is gone; Usage and Upgrade are one page.
	 * @since NEXT_VERSION Plan and usage is a tab of Settings.
	 * @return void
	 */
	public static function register(): void {
		$modules = new ModuleRegistry();

		add_menu_page(
			__( 'Plume AI', 'plume' ),
			__( 'Plume AI', 'plume' ),
			'edit_posts',
			'plume',
			[ ChatPage::class, 'render' ],
			self::get_menu_icon(),
			30
		);

		// First submenu entry must share parent slug — WordPress uses it to rename
		// the parent item in the submenu list. Label it "Chat".
		add_submenu_page( 'plume', __( 'Chat', 'plume' ), __( 'Chat', 'plume' ), 'edit_posts', 'plume', [ ChatPage::class, 'render' ] );

		// A disabled module loads no assets or REST routes, so its screen is not listed.
		if ( $modules->is_enabled( 'seo' ) ) {
			add_submenu_page( 'plume', __( 'SEO', 'plume' ), __( 'SEO', 'plume' ), 'edit_posts', 'plume-seo', [ SeoPage::class, 'render' ] );
		}
		if ( $modules->is_enabled( 'images' ) ) {
			add_submenu_page( 'plume', __( 'Images', 'plume' ), __( 'Images', 'plume' ), 'upload_files', 'plume-images', [ ImagesPage::class, 'render' ] );
		}
		add_submenu_page( 'plume', __( 'Settings', 'plume' ), __( 'Settings', 'plume' ), 'manage_options', 'plume-settings', [ SettingsPage::class, 'render' ] );

		// Old addresses. Their `load-` hook redirects before anything is printed; the
		// hook name is the one WordPress returns, because it holds the translated menu title.
		$chat = add_submenu_page( 'plume', __( 'Chat', 'plume' ), __( 'Chat', 'plume' ), 'edit_posts', 'plume-chat', [ ChatPage::class, 'render' ] );
		add_action( 'load-' . $chat, [ self::class, 'redirect_chat' ] );
		$write = add_submenu_page( 'plume', __( 'Chat', 'plume' ), __( 'Chat', 'plume' ), 'edit_posts', 'plume-generator', [ ChatPage::class, 'render' ] );
		add_action( 'load-' . $write, [ self::class, 'redirect_write_post' ] );
		$usage = add_submenu_page( 'plume', __( 'Settings', 'plume' ), __( 'Settings', 'plume' ), 'manage_options', 'plume-usage', [ SettingsPage::class, 'render' ] );
		add_action( 'load-' . $usage, [ self::class, 'redirect_usage' ] );
		$upgrade = add_submenu_page( 'plume', __( 'Settings', 'plume' ), __( 'Settings', 'plume' ), 'manage_options', 'plume-upgrade', [ SettingsPage::class, 'render' ] );
		add_action( 'load-' . $upgrade, [ self::class, 'redirect_upgrade' ] );

		add_action( 'admin_enqueue_scripts', [ self::class, 'hide_redirects' ], 1 );
	}

	/**
	 * Put "Open Plume" first on Plume's row of the Plugins screen.
	 *
	 * @since NEXT_VERSION
	 * @param array<int|string, string> $links The row's links.
	 * @return array<int|string, string>
	 */
	public static function action_links( array $links ): array {
		if ( ! current_user_can( 'edit_posts' ) || ! Access::allows() ) {
			return $links;
		}
		$open = sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'admin.php?page=plume' ) ),
			esc_html__( 'Open Plume', 'plume' )
		);

		return array_merge( [ 'plume_open' => $open ], $links );
	}

	/**
	 * Take the redirect-only addresses out of the menu.
	 *
	 * Here, at priority 1, because core builds its command palette from the menu at
	 * priority 10 of the same hook. Earlier (`admin_init`) makes the old addresses
	 * fail, and later (`submenu_file`) leaves them in the palette.
	 *
	 * @since 2.6.0
	 * @return void
	 */
	public static function hide_redirects(): void {
		foreach ( self::REDIRECTS as $slug ) {
			remove_submenu_page( 'plume', $slug );
		}
	}

	/**
	 * Send the old Chat address to the home, keeping a prompt that was in the link.
	 *
	 * @since 2.6.0
	 * @return void
	 */
	public static function redirect_chat(): void {
		$url = admin_url( 'admin.php?page=plume' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only: the text is passed on to the box and never sent.
		if ( isset( $_GET['plume_prompt'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- as above.
			$url .= '&plume_prompt=' . rawurlencode( sanitize_textarea_field( wp_unslash( $_GET['plume_prompt'] ) ) );
		}
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Send the address of the former post form to the "Write a post" starter in chat,
	 * or to the home where drafting is not offered. A date in the link is kept.
	 *
	 * @since 2.6.0
	 * @return void
	 */
	public static function redirect_write_post(): void {
		$url = ChatPage::write_url();
		if ( '' === $url ) {
			$url = admin_url( 'admin.php?page=plume' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only: it fills a date field and saves nothing.
		} elseif ( isset( $_GET['schedule_at'] ) && is_string( $_GET['schedule_at'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- used only when it is exactly a date and time.
			$when = wp_unslash( $_GET['schedule_at'] );
			if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D', $when ) ) {
				$url .= '&schedule_at=' . rawurlencode( $when );
			}
		}
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Send the old Plan and usage address to its tab in Settings, keeping the result
	 * of a connection retry that was started there.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function redirect_usage(): void {
		$url = self::plan_url();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- read only, and used only when it is exactly one of two words.
		$retry = $_GET['plume_retry_verification'] ?? '';
		if ( in_array( $retry, [ 'success', 'fail' ], true ) ) {
			$url .= '&plume_retry_verification=' . $retry;
		}
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Send the old Upgrade address to the plan section of Plan and usage.
	 *
	 * @since 2.6.0
	 * @return void
	 */
	public static function redirect_upgrade(): void {
		wp_safe_redirect( self::plan_url() . '#plume-plan' );
		exit;
	}

	/**
	 * Address of the Plan and usage tab in Settings. Only administrators can open it.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public static function plan_url(): string {
		return admin_url( 'admin.php?page=plume-settings&tab=' . SettingsPage::PLAN_TAB );
	}

	/**
	 * URL of the Plume settings screen for the current user.
	 *
	 * The settings page needs `manage_options`, while most Plume screens need only
	 * `edit_posts`. Screens that link to Settings use this so that Authors and
	 * Editors are not sent to a "not allowed" page.
	 *
	 * @since 2.2.0
	 * @return string Settings URL, or an empty string when the user cannot open it.
	 */
	public static function settings_url(): string {
		if ( ! current_user_can( 'manage_options' ) ) {
			return '';
		}
		return esc_url_raw( admin_url( 'admin.php?page=plume-settings' ) );
	}

	/**
	 * What the chat home links to: Plume's own screens, and the links and notice add-ons offer.
	 *
	 * Uses esc_url_raw() for the same reason as flow_urls(). A screen the current
	 * user cannot open maps to an empty string.
	 *
	 * @since 2.6.0
	 * @since NEXT_VERSION Adds `card`.
	 * @return array{usage: string, extra: array<int,array{label: string, url: string}>, notice: array{text: string, url: string}|null, card: array{title: string, text: string, url: string, image: string}|null}
	 */
	public static function home_links(): array {
		/**
		 * Links, one notice and one card an add-on puts on the chat home. See Hooks::HOME_LINKS.
		 *
		 * @since 2.6.0
		 * @param mixed $added `[ 'links' => [], 'notice' => null, 'card' => null, 'starters' => [] ]`: nothing, to start with.
		 */
		$added = apply_filters(
			Hooks::HOME_LINKS, // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- It is 'plume_home_links'.
			[
				'links'    => [],
				'notice'   => null,
				'card'     => null,
				'starters' => [],
			]
		);
		$added = is_array( $added ) ? $added : [];

		$extra = [];
		foreach ( is_array( $added['links'] ?? null ) ? $added['links'] : [] as $link ) {
			$clean = self::home_link( $link, 'label' );
			if ( null !== $clean && count( $extra ) < self::MAX_HOME_LINKS ) {
				$extra[] = $clean;
			}
		}

		return [
			'usage'    => current_user_can( 'manage_options' ) ? esc_url_raw( self::plan_url() ) : '',
			'extra'    => $extra,
			'notice'   => self::home_link( $added['notice'] ?? null, 'text' ),
			'card'     => self::home_card( $added['card'] ?? null ),
			'starters' => self::home_starters( $added['starters'] ?? null ),
		];
	}

	/**
	 * The rows an add-on offered for the home's lists, as plain words.
	 *
	 * A row carries `text` for the box, or, with 'content.descriptions', the `url` of an admin screen
	 * it opens instead.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $rows What the filter returned.
	 * @return array<int, array<string, string>> Each with `list`, `label` and `text` or `url`.
	 */
	private static function home_starters( mixed $rows ): array {
		$kept = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			if ( ! is_array( $row ) || ! in_array( $row['list'] ?? null, self::STARTER_LISTS, true ) || ! is_string( $row['label'] ?? null ) ) {
				continue;
			}
			$label = sanitize_text_field( $row['label'] );
			if ( is_string( $row['url'] ?? null ) ) {
				$key   = 'url';
				$value = (string) self::admin_address( $row['url'] );
			} else {
				$key   = 'text';
				$typed = is_string( $row['text'] ?? null ) ? $row['text'] : '';
				$value = sanitize_text_field( $typed );
				// A space at the end is where the person types on.
				$value .= '' !== $value && str_ends_with( $typed, ' ' ) ? ' ' : '';
			}
			if ( '' === $label || '' === $value || count( $kept ) >= self::MAX_HOME_STARTERS ) {
				continue;
			}
			$kept[] = [
				'list'  => $row['list'],
				'label' => $label,
				$key    => $value,
			];
		}

		return $kept;
	}

	/**
	 * The card an add-on offered, checked like a link, with its words and its picture.
	 *
	 * @param mixed $card What the filter returned.
	 * @return array{title: string, text: string, url: string, image: string}|null Null when the title or
	 *         address is unusable, or the text is not a string. `text` may be ''. `image` is '' when the picture is not one of this site's plugins'.
	 */
	private static function home_card( mixed $card ): ?array {
		$clean = self::home_link( $card, 'title' );
		if ( null === $clean || ! is_string( $card['text'] ?? null ) ) {
			return null;
		}

		return [
			'title' => $clean['title'],
			'text'  => sanitize_text_field( $card['text'] ),
			'url'   => $clean['url'],
			'image' => self::plugin_picture( $card['image'] ?? null ),
		];
	}

	/**
	 * A picture's address, only when it is a picture file inside this site's plugins folder.
	 *
	 * The scheme is not compared, as a site behind a proxy can give its own plugins either one.
	 *
	 * @param mixed $image What the filter returned.
	 * @return string The address, or '' for anything else.
	 */
	private static function plugin_picture( mixed $image ): string {
		if ( ! is_string( $image ) ) {
			return '';
		}
		$escaped = esc_url_raw( $image, [ 'http', 'https' ] );
		$url     = wp_parse_url( $escaped );
		$plugins = wp_parse_url( plugins_url() );
		if ( ! is_array( $url ) || ! is_array( $plugins ) ) {
			return '';
		}
		foreach ( [ 'host', 'port' ] as $part ) {
			if ( ( $url[ $part ] ?? '' ) !== ( $plugins[ $part ] ?? '' ) ) {
				return '';
			}
		}
		$path = $url['path'] ?? '';
		if (
			! str_starts_with( $path, trailingslashit( $plugins['path'] ?? '' ) )
			|| str_contains( rawurldecode( $path ), '..' )
			|| ! preg_match( '/\.(?:avif|gif|jpe?g|png|svg|webp)$/i', $path )
		) {
			return '';
		}

		return $escaped;
	}

	/**
	 * One link an add-on offered, checked: plain text, and an address inside this site's admin.
	 *
	 * @since 2.6.0
	 * @param mixed  $link What the filter returned.
	 * @param string $key  The key of the text: `label` or `text`.
	 * @return array<string,string>|null The text under `$key` and the `url`, or null when either is unusable.
	 */
	private static function home_link( mixed $link, string $key ): ?array {
		if ( ! is_array( $link ) || ! is_string( $link[ $key ] ?? null ) || ! is_string( $link['url'] ?? null ) ) {
			return null;
		}
		$text = sanitize_text_field( $link[ $key ] );
		$url  = self::admin_address( $link['url'] );

		return '' === $text || null === $url ? null : [
			$key  => $text,
			'url' => $url,
		];
	}

	/**
	 * An address, cleaned, only when it is inside this site's admin.
	 *
	 * @param string $address Address.
	 * @return string|null
	 */
	private static function admin_address( string $address ): ?string {
		$admin   = wp_parse_url( admin_url() );
		$escaped = esc_url_raw( $address );
		$url     = wp_parse_url( $escaped );
		if ( ! is_array( $admin ) || ! is_array( $url ) || str_contains( rawurldecode( $url['path'] ?? '' ), '..' ) ) {
			return null;
		}
		foreach ( [ 'scheme', 'host', 'port' ] as $part ) {
			if ( ( $url[ $part ] ?? '' ) !== ( $admin[ $part ] ?? '' ) ) {
				return null;
			}
		}

		return str_starts_with( $url['path'] ?? '', $admin['path'] ?? '/' ) ? $escaped : null;
	}

	/**
	 * An address, cleaned, only when it opens a Plume screen of this site.
	 *
	 * @since NEXT_VERSION
	 * @param string $address Address.
	 * @return string|null
	 */
	public static function plume_screen_url( string $address ): ?string {
		$url = self::admin_address( $address );
		if ( null === $url || wp_parse_url( $url, PHP_URL_PATH ) !== wp_parse_url( admin_url( 'admin.php' ), PHP_URL_PATH ) ) {
			return null;
		}
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		return is_string( $query['page'] ?? null ) && str_starts_with( $query['page'], 'plume' ) ? $url : null;
	}

	/**
	 * Admin URLs of the Plume screens that a result can hand off to.
	 *
	 * Shared by every screen that offers a "next step" for a post, so page slugs
	 * live in PHP only. A screen the current user cannot open maps to an empty
	 * string, and the JS omits that link.
	 *
	 * The URLs are nested inside the localised data, and wp_localize_script()
	 * only decodes top-level scalars, so they use esc_url_raw(): esc_url() would
	 * leave `&#038;` in the URL for JS to use as-is.
	 *
	 * A disabled module's screen is not registered, so it maps to '' as well.
	 *
	 * @since 2.3.0
	 * @return array{seo: string, images: string} Screen key => admin URL, or '' when unavailable.
	 */
	public static function flow_urls(): array {
		// The same checks as the menu: both screens need the writing capability, Images also
		// needs uploading, and a disabled module's screen is not registered.
		$can     = current_user_can( 'edit_posts' ) && Access::allows();
		$images  = $can && current_user_can( 'upload_files' );
		$modules = new ModuleRegistry();

		return [
			'seo'    => ( $can && $modules->is_enabled( 'seo' ) ) ? esc_url_raw( admin_url( 'admin.php?page=plume-seo' ) ) : '',
			'images' => ( $images && $modules->is_enabled( 'images' ) ) ? esc_url_raw( admin_url( 'admin.php?page=plume-images' ) ) : '',
		];
	}

	/**
	 * Build the base64-encoded SVG data URI used as the menu icon.
	 *
	 * Inline SVG — Lucide `feather` icon, zinc-400 (#a1a1aa).
	 *
	 * @since 1.0.0
	 * @return string Data URI string suitable for the $icon_url parameter of add_menu_page().
	 */
	private static function get_menu_icon(): string {
		return 'data:image/svg+xml;base64,' . base64_encode( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encoding SVG menu icon for WordPress admin, not obfuscation.
			'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="#a1a1aa" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20.24 12.24a6 6 0 0 0-8.49-8.49L5 10.5V19h8.5z"/><path d="M16 8L2 22"/><path d="M17.5 15H9"/></svg>'
		);
	}
}
