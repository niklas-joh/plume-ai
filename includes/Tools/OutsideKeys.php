<?php
/**
 * The codes and tokens an app signed in through the site holds.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Tools;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A connection is an application password nobody sees, so WordPress lists it, dates it and
 * removes it like any other, and Plume's allowed-apps list knows it. Beside it, one user meta
 * row holds the site and the hashes of the two current tokens. The `plume_` prefix means
 * removing Plume removes it.
 *
 * A refresh makes the next pair from the token that was presented, so an app that asks twice
 * in quick succession gets the same pair and never two chains. A refresh token used again after
 * that ends the connection, as someone else may hold it.
 *
 * @since NEXT_VERSION
 */
final class OutsideKeys {

	/**
	 * Marks the application passwords made here. `uninstall.php` holds the same value.
	 *
	 * @since NEXT_VERSION
	 */
	public const APP_ID = '3f0b7c9e-6a52-4d8b-9c1f-2e7a5b4d8c63';

	/**
	 * How long an access token works, in seconds.
	 */
	private const ACCESS_TTL = 3600;

	/**
	 * A connection not refreshed for this long ends, in seconds.
	 */
	private const IDLE_TTL = 2592000;

	/**
	 * How long the token just replaced still gets the same answer, in seconds.
	 */
	private const GRACE = 60;

	/**
	 * How long a code from the Allow screen works, in seconds.
	 */
	private const CODE_TTL = 300;

	/**
	 * User meta, followed by the application password's UUID.
	 */
	private const ROW = 'plume_key_';

	/**
	 * Transient, followed by the hash of a code.
	 */
	private const CODE = 'plume_oauth_code_';

	/**
	 * A token: its kind, whose it is, which password, a secret and, on a refresh token, Plume's
	 * mark that it issued it.
	 */
	private const TOKEN = '/^p([ar])\.(\d{1,20})\.([0-9a-f-]{36})\.([A-Za-z0-9_-]{43})(?:\.([A-Za-z0-9_-]{43}))?$/D';

	/**
	 * Forget a connection when its password is deleted.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_hooks(): void {
		\add_action( 'wp_delete_application_password', [ self::class, 'forget' ], 10, 2 );
	}

	/**
	 * Remove what was kept beside a deleted password.
	 *
	 * @since NEXT_VERSION
	 * @param int                  $user_id Whose password.
	 * @param array<string, mixed> $item    The deleted password.
	 * @return void
	 */
	public static function forget( int $user_id, array $item ): void {
		\delete_user_meta( $user_id, self::ROW . ( $item['uuid'] ?? '' ) );
	}

	/**
	 * Whether a person may have an app signed in as them, now.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id The person.
	 * @return bool
	 */
	public static function may_connect( int $user_id ): bool {
		return OutsideServer::is_on()
			&& OutsideServer::allows_user( $user_id )
			&& \user_can( $user_id, 'create_app_password', $user_id )
			&& \wp_is_application_passwords_available_for_user( $user_id );
	}

	/**
	 * Make the code the Allow screen sends back to the app.
	 *
	 * @since NEXT_VERSION
	 * @param int    $user_id   Who pressed Allow.
	 * @param string $challenge The app's PKCE challenge.
	 * @return string
	 */
	public static function code( int $user_id, string $challenge ): string {
		$code = \wp_generate_password( 43, false );
		\set_transient(
			self::CODE . \hash( 'sha256', $code ),
			[
				'user'      => $user_id,
				'site'      => \get_current_blog_id(),
				'challenge' => $challenge,
			],
			self::CODE_TTL
		);

		return $code;
	}

	/**
	 * Swap a code for a connection and its first tokens.
	 *
	 * @since NEXT_VERSION
	 * @param string $code     The code.
	 * @param string $verifier The app's PKCE verifier.
	 * @param string $redirect Where the app says the code was sent.
	 * @return array<string, mixed>|null The tokens, or null for a code that does not count.
	 */
	public static function exchange( string $code, string $verifier, string $redirect ): ?array {
		$key  = self::CODE . \hash( 'sha256', $code );
		$kept = \get_transient( $key );
		// Used up before anything is checked, and only whoever deleted it goes on.
		if ( ! \is_array( $kept ) || ! \delete_transient( $key ) ) {
			return null;
		}

		$user_id = (int) $kept['user'];
		if ( \get_current_blog_id() !== (int) $kept['site']
			|| OutsideSignIn::REDIRECT !== $redirect
			|| ! \preg_match( '/^[A-Za-z0-9._~-]{43,128}$/D', $verifier )
			|| ! \hash_equals( (string) $kept['challenge'], self::encode( \hash( 'sha256', $verifier, true ) ) )
			|| ! self::may_connect( $user_id ) ) {
			return null;
		}

		// Connecting again replaces this person's earlier connection to this site.
		foreach ( \WP_Application_Passwords::get_user_application_passwords( $user_id ) as $item ) {
			$row = self::APP_ID === $item['app_id'] ? self::row( $user_id, $item['uuid'] ) : null;
			if ( $row && \get_current_blog_id() === $row['site'] ) {
				\WP_Application_Passwords::delete_application_password( $user_id, $item['uuid'] );
			}
		}

		// The password itself is never shown or used.
		$created = \WP_Application_Passwords::create_new_application_password(
			$user_id,
			[
				'name'   => 'Claude',
				'app_id' => self::APP_ID,
			]
		);
		if ( \is_wp_error( $created ) ) {
			return null;
		}
		$uuid = $created[1]['uuid'];

		if ( self::objection( \get_userdata( $user_id ), $created[1] ) ) {
			\WP_Application_Passwords::delete_application_password( $user_id, $uuid );
			return null;
		}

		$access  = self::token( 'a', $user_id, $uuid, \wp_generate_password( 43, false ) );
		$refresh = self::token( 'r', $user_id, $uuid, \wp_generate_password( 43, false ) );
		\add_user_meta(
			$user_id,
			self::ROW . $uuid,
			self::fresh_row( $access, $refresh, '' ),
			true
		);

		return self::answer( $access, $refresh, self::ACCESS_TTL );
	}

	/**
	 * Swap a refresh token for the next pair.
	 *
	 * @since NEXT_VERSION
	 * @param string $token The refresh token.
	 * @return array<string, mixed>|null The tokens, or null for a token that does not count.
	 */
	public static function refresh( string $token ): ?array {
		$parts = self::parts( $token, 'r' );
		if ( ! $parts ) {
			return null;
		}
		[ $user_id, $uuid, $secret, $mark ] = $parts;

		$row = self::row( $user_id, $uuid );
		if ( ! $row || \get_current_blog_id() !== $row['site'] ) {
			return null;
		}

		$hash = \hash( 'sha256', $token );
		if ( ! \hash_equals( $row['refresh'], $hash ) ) {
			if ( self::just_replaced( $row, $hash ) ) {
				return self::repeated( $row, $token, $user_id, $uuid );
			}
			// An older token that Plume did issue: someone else may hold this connection.
			if ( \hash_equals( self::mark( $user_id, $uuid, $secret ), $mark ) ) {
				\WP_Application_Passwords::delete_application_password( $user_id, $uuid );
			}
			return null;
		}

		if ( \time() - $row['used'] > self::IDLE_TTL ) {
			\WP_Application_Passwords::delete_application_password( $user_id, $uuid );
			return null;
		}

		if ( ! self::may_refresh( $user_id, $uuid ) ) {
			return null;
		}

		[ $access, $next ] = self::next_pair( $token, $user_id, $uuid );

		// Written only over the row that was read, so of two refreshes one wins.
		if ( ! \update_user_meta( $user_id, self::ROW . $uuid, self::fresh_row( $access, $next, $hash ), $row ) ) {
			\wp_cache_delete( $user_id, 'user_meta' );
			$row = self::row( $user_id, $uuid );
			return $row && self::just_replaced( $row, $hash ) ? self::repeated( $row, $token, $user_id, $uuid ) : null;
		}
		// WordPress adds the row again if the connection was removed meanwhile.
		\wp_cache_delete( $user_id, 'user_meta' );
		if ( ! \WP_Application_Passwords::get_user_application_password( $user_id, $uuid ) ) {
			\delete_user_meta( $user_id, self::ROW . $uuid );
			return null;
		}

		return self::answer( $access, $next, self::ACCESS_TTL );
	}

	/**
	 * Sign in the person behind an access token.
	 *
	 * @since NEXT_VERSION
	 * @param string $token The access token.
	 * @return int The person's ID, or 0.
	 */
	public static function user_for( string $token ): int {
		$parts = self::parts( $token, 'a' );
		if ( ! $parts || ! OutsideServer::is_on() ) {
			return 0;
		}
		[ $user_id, $uuid ] = $parts;

		$row = self::row( $user_id, $uuid );
		if ( ! $row || \get_current_blog_id() !== $row['site'] || \time() >= $row['expires']
			|| ! \hash_equals( $row['access'], \hash( 'sha256', $token ) ) ) {
			return 0;
		}

		$user = \get_userdata( $user_id );
		$item = \WP_Application_Passwords::get_user_application_password( $user_id, $uuid );
		if ( ! $user || ! $item || ! \wp_is_application_passwords_available_for_user( $user ) ) {
			return 0;
		}

		// The same actions as a sign-in with the password itself, so that other plugins' limits
		// apply and Plume knows which app is asking.
		$error = self::objection( $user, $item );
		if ( $error ) {
			\do_action( 'application_password_failed_authentication', $error ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own action.
			return 0;
		}
		\WP_Application_Passwords::record_application_password_usage( $user_id, $uuid );
		\do_action( 'application_password_did_authenticate', $user, $item ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own action.

		return $user_id;
	}

	/**
	 * What another plugin has against this password being used, asked as WordPress asks it.
	 *
	 * @param \WP_User             $user The person.
	 * @param array<string, mixed> $item The password.
	 * @return \WP_Error|null
	 */
	private static function objection( \WP_User $user, array $item ): ?\WP_Error {
		$error = new \WP_Error();
		\do_action( 'wp_authenticate_application_password_errors', $error, $user, $item, '' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own action.

		return $error->has_errors() ? $error : null;
	}

	/**
	 * Whether a connection may be given new tokens.
	 *
	 * @param int    $user_id Whose connection.
	 * @param string $uuid    Its password.
	 * @return bool
	 */
	private static function may_refresh( int $user_id, string $uuid ): bool {
		$item = \WP_Application_Passwords::get_user_application_password( $user_id, $uuid );

		return $item && self::may_connect( $user_id ) && ! self::objection( \get_userdata( $user_id ), $item );
	}

	/**
	 * Whether a refresh token is the one replaced a moment ago.
	 *
	 * @param array<string, mixed> $row  The connection.
	 * @param string               $hash Hash of the token presented.
	 * @return bool
	 */
	private static function just_replaced( array $row, string $hash ): bool {
		return '' !== $row['previous'] && \time() - $row['used'] <= self::GRACE && \hash_equals( $row['previous'], $hash );
	}

	/**
	 * The same pair again, for the token replaced a moment ago.
	 *
	 * @param array<string, mixed> $row     The connection.
	 * @param string               $token   The token presented.
	 * @param int                  $user_id Whose connection.
	 * @param string               $uuid    Its password.
	 * @return array<string, mixed>|null
	 */
	private static function repeated( array $row, string $token, int $user_id, string $uuid ): ?array {
		[ $access, $next ] = self::next_pair( $token, $user_id, $uuid );

		return \hash_equals( $row['refresh'], \hash( 'sha256', $next ) ) && self::may_refresh( $user_id, $uuid )
			? self::answer( $access, $next, \max( 0, $row['expires'] - \time() ) )
			: null;
	}

	/**
	 * The pair that follows a refresh token. Only someone who holds both the token and the
	 * site's secret can work it out.
	 *
	 * @param string $token   The refresh token.
	 * @param int    $user_id Whose connection.
	 * @param string $uuid    Its password.
	 * @return array{0: string, 1: string} The access token and the refresh token.
	 */
	private static function next_pair( string $token, int $user_id, string $uuid ): array {
		return [
			self::token( 'a', $user_id, $uuid, self::sign( 'access|' . $token ) ),
			self::token( 'r', $user_id, $uuid, self::sign( 'refresh|' . $token ) ),
		];
	}

	/**
	 * Put a token together.
	 *
	 * @param string $kind    `a` for access, `r` for refresh.
	 * @param int    $user_id Whose.
	 * @param string $uuid    Which password.
	 * @param string $secret  The secret part.
	 * @return string
	 */
	private static function token( string $kind, int $user_id, string $uuid, string $secret ): string {
		$token = "p{$kind}.{$user_id}.{$uuid}.{$secret}";

		return 'r' === $kind ? $token . '.' . self::mark( $user_id, $uuid, $secret ) : $token;
	}

	/**
	 * Take a token apart.
	 *
	 * @param string $token The token.
	 * @param string $kind  The kind expected.
	 * @return array{0: int, 1: string, 2: string, 3: string}|null Person, password, secret, mark.
	 */
	private static function parts( string $token, string $kind ): ?array {
		if ( ! \preg_match( self::TOKEN, $token, $match ) || $match[1] !== $kind ) {
			return null;
		}

		return [ (int) $match[2], $match[3], $match[4], $match[5] ?? '' ];
	}

	/**
	 * Plume's mark on a refresh token it issued.
	 *
	 * @param int    $user_id Whose.
	 * @param string $uuid    Which password.
	 * @param string $secret  The secret part.
	 * @return string
	 */
	private static function mark( int $user_id, string $uuid, string $secret ): string {
		return self::sign( "mark|{$user_id}|{$uuid}|{$secret}" );
	}

	/**
	 * Sign a value with the site's secret.
	 *
	 * @param string $value The value.
	 * @return string 43 characters.
	 */
	private static function sign( string $value ): string {
		return self::encode( \hash_hmac( 'sha256', 'plume|' . $value, \wp_salt( 'auth' ), true ) );
	}

	/**
	 * Base64 as used in addresses, without padding.
	 *
	 * @param string $bytes Raw bytes.
	 * @return string
	 */
	private static function encode( string $bytes ): string {
		return \rtrim( \strtr( \base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE and token encoding.
	}

	/**
	 * The row for a pair just issued.
	 *
	 * @param string $access   The access token.
	 * @param string $refresh  The refresh token.
	 * @param string $previous Hash of the refresh token it replaces, or ''.
	 * @return array{site: int, access: string, expires: int, refresh: string, previous: string, used: int}
	 */
	private static function fresh_row( string $access, string $refresh, string $previous ): array {
		return [
			'site'     => \get_current_blog_id(),
			'access'   => \hash( 'sha256', $access ),
			'expires'  => \time() + self::ACCESS_TTL,
			'refresh'  => \hash( 'sha256', $refresh ),
			'previous' => $previous,
			'used'     => \time(),
		];
	}

	/**
	 * A connection's row.
	 *
	 * @param int    $user_id Whose.
	 * @param string $uuid    Which password.
	 * @return array{site: int, access: string, expires: int, refresh: string, previous: string, used: int}|null
	 */
	private static function row( int $user_id, string $uuid ): ?array {
		$row = \get_user_meta( $user_id, self::ROW . $uuid, true );

		return \is_array( $row ) ? $row : null;
	}

	/**
	 * The tokens, as OAuth names them.
	 *
	 * @param string $access  The access token.
	 * @param string $refresh The refresh token.
	 * @param int    $expires Seconds the access token still works.
	 * @return array<string, mixed>
	 */
	private static function answer( string $access, string $refresh, int $expires ): array {
		return [
			'access_token'  => $access,
			'token_type'    => 'Bearer',
			'expires_in'    => $expires,
			'refresh_token' => $refresh,
		];
	}
}
