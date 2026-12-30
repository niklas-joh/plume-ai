<?php
/**
 * Which of a person's AI apps may approve a suggestion on Plume's card.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tools;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * An app is known by the application password it signs in with. A password is listed once its
 * app has said that it draws cards, and is not allowed until the person says so in Settings.
 *
 * Kept in unregistered user meta, so no REST route can write it, and apart for each site of a
 * network. The `plume_` prefix means removing Plume removes it.
 *
 * @since NEXT_VERSION
 */
final class OutsideApps {

	/**
	 * User meta: site ID, then application password UUID, then whether it is allowed.
	 */
	private const KEY = 'plume_outside_apps';

	/**
	 * Forget a password when it is deleted.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_hooks(): void {
		\add_action( 'wp_delete_application_password', [ self::class, 'forget' ], 10, 2 );
	}

	/**
	 * Note that the app using a password draws cards. It is only ever added: an app also opens
	 * connections that declare nothing.
	 *
	 * @since NEXT_VERSION
	 * @param int    $user_id Whose password.
	 * @param string $uuid    The password.
	 * @return void
	 */
	public static function draws_cards( int $user_id, string $uuid ): void {
		$apps = self::of( $user_id );
		if ( '' !== $uuid && ! isset( $apps[ $uuid ] ) ) {
			self::save( $user_id, $apps + [ $uuid => false ] );
		}
	}

	/**
	 * Whether the person lets the app using a password approve.
	 *
	 * @since NEXT_VERSION
	 * @param int    $user_id Whose password.
	 * @param string $uuid    The password.
	 * @return bool
	 */
	public static function is_allowed( int $user_id, string $uuid ): bool {
		return true === ( self::of( $user_id )[ $uuid ] ?? false );
	}

	/**
	 * The person's apps that draw cards, for the Settings screen.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id Whose apps.
	 * @return array{apps: array<int, array{id: string, name: string, used: string}>, allowed: string[]}
	 */
	public static function listed( int $user_id ): array {
		$apps    = [];
		$allowed = [];
		foreach ( self::of( $user_id ) as $uuid => $is_allowed ) {
			$item = \WP_Application_Passwords::get_user_application_password( $user_id, $uuid );
			if ( ! $item ) {
				continue;
			}
			$format = (string) \get_option( 'date_format' );
			$used   = empty( $item['last_used'] )
				/* translators: %s: a date. */
				? \sprintf( \__( 'Created %s, not used yet', 'plume' ), \wp_date( $format, (int) $item['created'] ) )
				/* translators: 1: a date, 2: a date. */
				: \sprintf( \__( 'Created %1$s, last used %2$s', 'plume' ), \wp_date( $format, (int) $item['created'] ), \wp_date( $format, (int) $item['last_used'] ) );
			$apps[] = [
				'id'   => (string) $uuid,
				'name' => (string) $item['name'],
				'used' => $used,
			];
			if ( $is_allowed ) {
				$allowed[] = (string) $uuid;
			}
		}

		return [
			'apps'    => $apps,
			'allowed' => $allowed,
		];
	}

	/**
	 * Allow exactly these of the person's apps that draw cards.
	 *
	 * @since NEXT_VERSION
	 * @param int      $user_id Whose apps.
	 * @param string[] $uuids   Passwords to allow. Any other password is left out.
	 * @return void
	 */
	public static function allow( int $user_id, array $uuids ): void {
		$apps = self::of( $user_id );
		foreach ( $apps as $uuid => $unused ) {
			$apps[ $uuid ] = \in_array( (string) $uuid, $uuids, true );
		}
		self::save( $user_id, $apps );
	}

	/**
	 * Forget a deleted password, on every site.
	 *
	 * @since NEXT_VERSION
	 * @param int                  $user_id Whose password.
	 * @param array<string, mixed> $item    The deleted password.
	 * @return void
	 */
	public static function forget( int $user_id, array $item ): void {
		$stored = \array_filter( (array) \get_user_meta( $user_id, self::KEY, true ) );
		if ( ! $stored ) {
			return;
		}
		foreach ( $stored as &$apps ) {
			unset( $apps[ $item['uuid'] ?? '' ] );
		}
		unset( $apps );
		// Saved even when nothing is left, so that the deleted password is not kept.
		\update_user_meta( $user_id, self::KEY, \array_filter( $stored ) );
	}

	/**
	 * This site's apps of a person.
	 *
	 * @param int $user_id Whose apps.
	 * @return array<string, bool> Password UUID to whether it is allowed, on this site.
	 */
	private static function of( int $user_id ): array {
		return (array) ( ( (array) \get_user_meta( $user_id, self::KEY, true ) )[ \get_current_blog_id() ] ?? [] );
	}

	/**
	 * Keep this site's apps of a person.
	 *
	 * @param int                 $user_id Whose apps.
	 * @param array<string, bool> $apps    This site's apps.
	 * @return void
	 */
	private static function save( int $user_id, array $apps ): void {
		$stored = \array_filter( (array) \get_user_meta( $user_id, self::KEY, true ) );

		$stored[ \get_current_blog_id() ] = $apps;
		\update_user_meta( $user_id, self::KEY, $stored );
	}
}
