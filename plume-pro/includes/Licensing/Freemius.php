<?php
/**
 * Freemius SDK set-up for Plume Pro.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Licensing;

use Plume\Pro\Core\Plugin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Starts and configures the Freemius SDK.
 *
 * Plume Pro is its own premium-only Freemius product (not a Freemius add-on, which
 * would need the SDK in the free plugin). The free plugin never loads Freemius; it
 * only links to the hosted checkout.
 *
 * The product id and public key are empty in the repository on purpose, so that no
 * test or development site starts the SDK. bin/build-pro.sh fills them in the copy
 * that goes into the release zip and never in this file. Both values are public by
 * design. To try the licence flow from source, define them in your own wp-config.php:
 *
 *     define( 'PLUME_PRO_FS_ID', '12345' );
 *     define( 'PLUME_PRO_FS_PUBLIC_KEY', 'your public key' );
 *
 * Secrets never go into the repository, a test or a release zip.
 *
 * @since 2.4.0
 */
final class Freemius {

	/**
	 * Live Freemius product id. Empty here on purpose: bin/build-pro.sh stamps it into
	 * the release zip only.
	 *
	 * A PLUME_PRO_FS_ID constant overrides it, so a development site can point at a
	 * sandbox product without changing code.
	 *
	 * @since 2.4.0
	 */
	public const PRODUCT_ID = '';

	/**
	 * Live Freemius public key (public by design). Empty here on purpose: bin/build-pro.sh
	 * stamps it into the release zip only.
	 *
	 * @since 2.4.0
	 */
	public const PUBLIC_KEY = '';

	/**
	 * Slug of the Plume AI top-level menu that holds the Account page.
	 *
	 * @since 2.4.0
	 */
	public const PARENT_MENU = 'plume';

	/**
	 * Slug of the Account page the SDK adds once a licence is active.
	 *
	 * @since 2.7.0
	 */
	private const ACCOUNT_PAGE = 'plume-pro-account';

	/**
	 * The started SDK instance.
	 *
	 * @var \Freemius|null
	 */
	private static ?\Freemius $instance = null;

	/**
	 * Start the SDK on first call and return it.
	 *
	 * @since 2.4.0
	 * @return \Freemius|null Null while the product id or public key is missing.
	 */
	public static function instance(): ?\Freemius {
		if ( null === self::$instance && self::is_configured() && function_exists( 'fs_dynamic_init' ) ) {
			self::expose_secret_key();
			// The settings are written directly in this call, never passed in as a variable:
			// Freemius reads the call when the zip is deployed and rejects anything else
			// ("fs_dynamic_init must be used with associative array with SDK params").
			// Only the Account page is shown (no Contact, Support, Pricing or Add-ons pages),
			// and the SDK's own menu items sit under the Plume AI menu.
			self::$instance = fs_dynamic_init(
				[
					'id'               => self::product_id(),
					'slug'             => 'plume-pro',
					'premium_slug'     => 'plume-pro',
					'type'             => 'plugin',
					'public_key'       => self::public_key(),
					'is_premium'       => true,
					'is_premium_only'  => true,
					'has_addons'       => false,
					'has_paid_plans'   => true,
					'is_org_compliant' => false,
					'has_affiliation'  => false,
					'menu'             => [
						// No 'slug' in this sub-array: Plume Pro has no settings page of its own. Before
						// activation the SDK adds a hidden page (admin.php?page=plume-pro) for the licence
						// screen; afterwards its Account page sits under the Plume AI menu ('parent').
						'account'     => true,
						'contact'     => false,
						'support'     => false,
						'pricing'     => false,
						'addons'      => false,
						'affiliation' => false,
						'parent'      => [
							'slug' => self::PARENT_MENU,
						],
					],
				]
			);
			self::configure( self::$instance );
		}
		return self::$instance;
	}

	/**
	 * Where this site's licence page is, for Plume AI's "Already bought Plume Pro?" card.
	 *
	 * Answers the filter Plume AI offers (Compat::LICENCE_ACCOUNT_URL_HOOK). Before the
	 * licence is activated there is no Account page yet, so the address is the activation
	 * screen where the key is entered; afterwards it is the Account page. Never empty while
	 * the SDK runs, which is how Plume AI knows that Plume Pro is active.
	 *
	 * @since 2.5.0
	 * @param mixed $url The address another callback already gave, or ''. Returned unchanged when the SDK is not running.
	 * @return string The licence page address, or '' while the SDK is not started.
	 */
	public static function licence_page_url( $url = '' ): string {
		$fs = self::instance();
		if ( null === $fs ) {
			return is_string( $url ) ? $url : '';
		}
		return $fs->is_activation_mode() ? $fs->get_activation_url() : $fs->get_account_url();
	}

	/**
	 * Whether this site has the Freemius product id and public key.
	 *
	 * @since 2.4.0
	 * @return bool
	 */
	public static function is_configured(): bool {
		return '' !== self::product_id() && '' !== self::public_key();
	}

	/**
	 * Freemius product id, from PLUME_PRO_FS_ID or the built-in live id.
	 *
	 * @since 2.4.0
	 * @return string
	 */
	public static function product_id(): string {
		return self::setting( 'PLUME_PRO_FS_ID', self::PRODUCT_ID );
	}

	/**
	 * Freemius public key, from PLUME_PRO_FS_PUBLIC_KEY or the built-in live key.
	 *
	 * @since 2.4.0
	 * @return string
	 */
	public static function public_key(): string {
		return self::setting( 'PLUME_PRO_FS_PUBLIC_KEY', self::PUBLIC_KEY );
	}

	/**
	 * Pass the optional sandbox secret key to the SDK through its own constant.
	 *
	 * The SDK reads WP_FS__{slug}_SECRET_KEY when the settings carry no secret_key, so a
	 * developer's PLUME_PRO_FS_SECRET_KEY still works without the settings array holding it.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	private static function expose_secret_key(): void {
		$secret = self::setting( 'PLUME_PRO_FS_SECRET_KEY', '' );
		if ( '' !== $secret && ! defined( 'WP_FS__plume-pro_SECRET_KEY' ) ) {
			define( 'WP_FS__plume-pro_SECRET_KEY', $secret ); // phpcs:ignore Generic.NamingConventions.UpperCaseConstantName.ConstantNotUpperCase,WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the SDK reads exactly this name.
		}
	}

	/**
	 * Apply Plume Pro's privacy defaults and lifecycle hooks to the SDK.
	 *
	 * Optional permissions (diagnostic info, plugins and themes list, newsletter) are
	 * off unless the person activating the licence turns them on. The deactivation
	 * survey is not shown.
	 *
	 * @since 2.4.0
	 * @param \Freemius $fs The SDK instance.
	 * @return void
	 */
	public static function configure( \Freemius $fs ): void {
		foreach ( [ 'diagnostic', 'extensions', 'newsletter' ] as $permission ) {
			$fs->add_filter( "permission_{$permission}_default", '__return_false' );
		}
		$fs->add_filter( 'show_deactivation_feedback_form', '__return_false' );
		// Without a bundled icon the SDK copies or downloads one into its own folder.
		$fs->add_filter( 'plugin_icon', [ self::class, 'icon_path' ] );
		$fs->add_action( 'after_uninstall', [ Plugin::class, 'uninstall' ] );
		$fs->add_filter(
			'templates/account.php',
			static function ( $html ) use ( $fs ): string {
				return UpdateGuard::explain( (string) $html, $fs->get_update( false, false ) );
			}
		);
		add_action( 'load-admin_page_plume-pro', [ self::class, 'set_activation_page_title' ] );
		// After Plume AI has built its menu, and before the SDK adds the Account page.
		add_action( 'admin_menu', [ self::class, 'keep_account_page_reachable' ], 100 );
		// Last, so the SDK has built its own pages (it does that at priority 999999999).
		add_action( 'admin_menu', [ self::class, 'add_account_link' ], PHP_INT_MAX );
	}

	/**
	 * Let the Account page open when Plume AI did not load.
	 *
	 * The SDK adds that page only under a parent menu that already has an item. Without Plume AI,
	 * inactive or stopped on an old WordPress, there is none and WordPress would refuse the page.
	 * The item added here is never shown, because it has no menu to show under.
	 *
	 * Looks at the menu itself, after Plume AI has had its turn: an older Plume AI has the menu
	 * without announcing that it loaded, and an item added there would show in it.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function keep_account_page_reachable(): void {
		if ( empty( $GLOBALS['submenu'][ self::PARENT_MENU ] ) ) {
			add_submenu_page( self::PARENT_MENU, __( 'Plume Pro', 'plume-pro' ), __( 'Plume Pro', 'plume-pro' ), 'manage_options', 'plume-pro-placeholder', '__return_null' ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- this file ships only in Plume Pro.
		}
	}

	/**
	 * List the Account page in the Plume AI menu.
	 *
	 * The SDK registers the page, but lists it only while it is already open, because Plume Pro
	 * has no settings page of its own to hang it from.
	 *
	 * @since 2.7.0
	 * @return void
	 */
	public static function add_account_link(): void {
		global $submenu;
		// Empty while there is no Account page (no active licence) or this person may not open it.
		if ( '' === menu_page_url( self::ACCOUNT_PAGE, false ) ) {
			return;
		}
		// On the Account page itself the SDK lists its own item.
		if ( in_array( self::ACCOUNT_PAGE, array_column( $submenu[ self::PARENT_MENU ] ?? [], 2 ), true ) ) {
			return;
		}
		$title = __( 'Account', 'plume-pro' );
		// The SDK registers the Account page under manage_options, with no filter to change it.
		add_submenu_page( self::PARENT_MENU, $title, $title, 'manage_options', 'admin.php?page=' . self::ACCOUNT_PAGE );
	}

	/**
	 * Local path of the icon shown on the SDK's licence screens.
	 *
	 * @since 2.4.0
	 * @return string
	 */
	public static function icon_path(): string {
		return PLUME_PRO_DIR . 'assets/img/plume-pro-icon.png';
	}

	/**
	 * Give the SDK's hidden licence activation page a title.
	 *
	 * WordPress leaves `$title` empty for pages without a menu item, and the admin
	 * header then passes null to strip_tags(), which PHP 8.1 reports as deprecated.
	 *
	 * @since 2.4.0
	 * @return void
	 */
	public static function set_activation_page_title(): void {
		global $title;
		if ( empty( $title ) ) {
			$title = __( 'Plume Pro', 'plume-pro' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress reads the page title from this global.
		}
	}

	/**
	 * Read a string setting from a wp-config.php constant, falling back to a default.
	 *
	 * @param string $constant Constant name.
	 * @param string $fallback Value when the constant is undefined or empty.
	 * @return string
	 */
	private static function setting( string $constant, string $fallback ): string {
		$value = defined( $constant ) ? trim( (string) constant( $constant ) ) : '';
		return '' !== $value ? $value : $fallback;
	}
}
