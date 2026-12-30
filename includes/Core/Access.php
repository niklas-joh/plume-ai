<?php
/**
 * Who may use Plume on this site.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Core;

use Plume\Tools\OutsideServer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The site's "Who can use Plume" setting, as one WordPress capability.
 *
 * `use_plume` is never enough on its own. Every screen, route and tool keeps its own capability
 * check, and this one only takes access away. Until an administrator changes the setting, every
 * signed in person holds it, so nothing differs from a site without it. A role editor plugin may
 * set it on a role, either way, and that wins over the setting. Administrators (`manage_options`)
 * are always allowed, so the setting can always be changed back.
 *
 * @since NEXT_VERSION
 */
final class Access {

	public const CAPABILITY = 'use_plume';

	public const OPTION = 'plume_who_can_use';

	/**
	 * Every signed in person. The default.
	 *
	 * The value is a role name so that it reads like the other levels. No capability
	 * is asked for at this level, and each screen still checks WordPress's own.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	public const EVERYONE = 'contributor';

	/**
	 * The levels, each with the capability it takes on top of `edit_posts`. '' takes none.
	 */
	private const LEVEL_CAPS = [
		self::EVERYONE  => '',
		'author'        => 'publish_posts',
		'editor'        => 'edit_others_posts',
		'administrator' => 'manage_options',
	];

	/**
	 * Plume's own REST namespace.
	 */
	private const ROUTE_PREFIX = '/plume/v1/';

	/**
	 * Every level an administrator can choose.
	 *
	 * @since NEXT_VERSION
	 * @return string[]
	 */
	public static function levels(): array {
		return \array_keys( self::LEVEL_CAPS );
	}

	/**
	 * The chosen level.
	 *
	 * @since NEXT_VERSION
	 * @return string One of levels(). A stored value that is not a level gives the default.
	 */
	public static function level(): string {
		$stored = \get_option( self::OPTION, self::EVERYONE );

		return \is_string( $stored ) && isset( self::LEVEL_CAPS[ $stored ] ) ? $stored : self::EVERYONE;
	}

	/**
	 * Choose a level.
	 *
	 * @since NEXT_VERSION
	 * @param string $level One of levels().
	 * @return bool False for an unknown level, which is ignored.
	 */
	public static function set( string $level ): bool {
		if ( ! isset( self::LEVEL_CAPS[ $level ] ) ) {
			return false;
		}

		\update_option( self::OPTION, $level );
		return true;
	}

	/**
	 * Whether a person may use Plume. Says nothing about what they may do with it.
	 *
	 * @since NEXT_VERSION
	 * @param int|null $user_id The person, or null for the person making the request.
	 * @return bool
	 */
	public static function allows( ?int $user_id = null ): bool {
		if ( null === $user_id ) {
			return \current_user_can( self::CAPABILITY ) || \current_user_can( 'manage_options' );
		}

		return \user_can( $user_id, self::CAPABILITY ) || \user_can( $user_id, 'manage_options' );
	}

	/**
	 * Hook the capability, the REST routes and the menu.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_hooks(): void {
		\add_filter( 'user_has_cap', [ self::class, 'grant' ], 10, 4 );
		\add_filter( 'rest_request_before_callbacks', [ self::class, 'check_route' ], 10, 3 );
		// Last, so that screens an add-on lists are covered too.
		\add_action( 'admin_menu', [ self::class, 'lock_menu' ], PHP_INT_MAX );
		\add_action( 'admin_init', [ self::class, 'hide_menu' ] );
	}

	/**
	 * Give `use_plume` to the people the setting lets in.
	 *
	 * @since NEXT_VERSION
	 * @param array<string,bool> $allcaps Capabilities the person holds.
	 * @param string[]           $caps    Capabilities being asked about.
	 * @param array<int,mixed>   $args    Arguments of the check.
	 * @param mixed              $user    The person, a WP_User.
	 * @return array<string,bool>
	 */
	public static function grant( $allcaps, $caps, $args, $user ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- Fixed signature of the user_has_cap filter.
		$allcaps = (array) $allcaps;

		// A role that has the capability set, true or false, has already decided.
		if ( ! \in_array( self::CAPABILITY, (array) $caps, true ) || isset( $allcaps[ self::CAPABILITY ] )
			|| ! $user instanceof \WP_User || ! $user->exists() ) {
			return $allcaps;
		}

		$needs = self::LEVEL_CAPS[ self::level() ];
		if ( '' === $needs || ( ! empty( $allcaps['edit_posts'] ) && ! empty( $allcaps[ $needs ] ) ) ) {
			$allcaps[ self::CAPABILITY ] = true;
		}

		return $allcaps;
	}

	/**
	 * Refuse Plume's REST routes, and its add-on's, to a signed in person who may not use Plume.
	 *
	 * Signed out calls pass through to each route's own rule: the Plume service makes some.
	 *
	 * Once a site has let other AI apps in, a signed in call also has to come from someone
	 * signed in to WordPress itself: the password an app holds must not reach these routes,
	 * or it could approve its own suggestion. This stays after the switch is off again, as the
	 * passwords do.
	 *
	 * @since NEXT_VERSION
	 * @param mixed            $response Response so far, or an error.
	 * @param array            $handler  Route handler.
	 * @param \WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public static function check_route( $response, $handler, $request ) {
		if ( \is_wp_error( $response ) ) {
			return $response;
		}

		// Lower case, because core matches routes without regard to case.
		$ours = \str_starts_with( \strtolower( (string) $request->get_route() ), self::ROUTE_PREFIX );

		// An add-on keeps its own namespace, so it is known by the class that answers.
		$callback = $handler['callback'] ?? null;
		$owner    = \is_array( $callback ) ? $callback[0] : '';
		$ours     = $ours || \str_starts_with( \is_object( $owner ) ? \get_class( $owner ) : (string) $owner, 'Plume\\' );

		if ( $ours && \is_user_logged_in() && ! self::allows() ) {
			return new \WP_Error(
				'plume_no_access',
				\__( 'Your role may not use Plume on this site.', 'plume' ),
				[ 'status' => 403 ]
			);
		}

		if ( $ours && \is_user_logged_in() && OutsideServer::has_been_on()
			&& \get_current_user_id() !== (int) \wp_validate_auth_cookie( '', 'logged_in' ) ) {
			return new \WP_Error(
				'plume_needs_sign_in',
				\__( 'Sign in to WordPress to do this.', 'plume' ),
				[ 'status' => 403 ]
			);
		}

		return $response;
	}

	/**
	 * Take the Plume menu off the sidebar of someone who may not use it.
	 *
	 * `lock_menu` refuses the screens, but core keeps a top level item that has submenu entries, so
	 * it is removed once core has checked who may open what.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function hide_menu(): void {
		global $menu;

		if ( ! empty( $menu ) && ! self::allows() ) {
			\remove_menu_page( 'plume' );
		}
	}

	/**
	 * Ask for `use_plume` on Plume's menu, so someone who may not use it opens none of it.
	 *
	 * Items that already need `manage_options` are left alone.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function lock_menu(): void {
		global $menu, $submenu;

		if ( self::allows() ) {
			return;
		}

		foreach ( (array) $menu as $position => $item ) {
			if ( 'plume' === ( $item[2] ?? '' ) ) {
				$menu[ $position ][1] = self::CAPABILITY; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Core has no function that changes a menu item's capability.
			}
		}
		foreach ( (array) ( $submenu['plume'] ?? [] ) as $position => $item ) {
			if ( 'manage_options' !== ( $item[1] ?? '' ) ) {
				$submenu['plume'][ $position ][1] = self::CAPABILITY; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As above.
			}
		}
	}
}
