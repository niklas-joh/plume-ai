<?php
/**
 * Where the set-up of a new site is kept.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteSetup;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one set-up of a site, kept in an option that is not autoloaded, and the lock that guards it.
 *
 * Every read goes past the options cache, because a request can wait two minutes for the AI while
 * others change the set-up. Every change is made inside locked(). The lock is not reentrant.
 *
 * `version` goes up only when the person changes something. Claims and stored pages leave it alone,
 * so that a page arriving never blocks the person's own buttons.
 *
 * @since NEXT_VERSION
 */
final class SetupStore {

	/**
	 * The option holding the set-up. The `plume_pro_` prefix puts it in the uninstall sweep.
	 *
	 * @since NEXT_VERSION
	 */
	public const OPTION = 'plume_pro_site_setup';

	/**
	 * The option holding the put back record.
	 *
	 * @since NEXT_VERSION
	 */
	public const UNDO = 'plume_pro_site_setup_undo';

	/**
	 * Name of the lock. WordPress adds `.lock` to the option it makes.
	 *
	 * @since NEXT_VERSION
	 */
	public const LOCK = 'plume_pro_site_setup_lock';

	/**
	 * Seconds after which a lock left by a request that died is taken over.
	 *
	 * @since NEXT_VERSION
	 */
	public const RELEASE = 300;

	/**
	 * Seconds after which a claim on a request to the AI counts as left behind. Longer than the
	 * three calls of two minutes that one request can make.
	 *
	 * @since NEXT_VERSION
	 */
	public const CLAIM_LIFE = 600;

	/**
	 * What a page of the set-up holds since a set-up can write new versions of pages that exist.
	 * A set-up stored before has none of it, and reads as a set-up of new pages.
	 *
	 * `mode` is `new` or `replace`. A `replace` page never gets a draft: `post_id` stays 0 and
	 * `from` is the page it writes again.
	 *
	 * @since NEXT_VERSION
	 */
	public const PAGE_EXISTING = [
		'mode'       => 'new',
		'from'       => 0,
		'seen'       => '',
		'paths'      => [],
		'links_left' => [],
		'figures'    => [],
		'loses'      => [],
		// Label of a missing detail => what the person typed for it.
		'typed'      => [],
		// Why it could not be written or drawn, to say on its row.
		'problem'    => '',
	];

	/**
	 * The same for the set-up itself.
	 */
	private const SETUP_EXISTING = [
		'kind'       => 'new',
		'read'       => false,
		'understood' => false,
		// Question or contact field => the page its answer was found on.
		'found'      => [],
		'lead'       => '',
		'others'     => [],
	];

	/**
	 * Whether this request holds the lock.
	 *
	 * @var bool
	 */
	private static bool $held = false;

	/**
	 * Whether the lock will be let go if this request dies.
	 *
	 * @var bool
	 */
	private static bool $guarded = false;

	/**
	 * The set-up as it is now.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, mixed>|null Null when there is none.
	 */
	public static function read(): ?array {
		self::forget( self::OPTION );
		$setup = \get_option( self::OPTION );
		if ( ! \is_array( $setup ) ) {
			return null;
		}
		$setup += self::SETUP_EXISTING;
		foreach ( (array) ( $setup['pages'] ?? [] ) as $name => $page ) {
			$setup['pages'][ $name ] = $page + self::PAGE_EXISTING;
		}

		return $setup;
	}

	/**
	 * The set-up, for a change the signed-in person asked for. Call only inside locked().
	 *
	 * @since NEXT_VERSION
	 * @param int $version Version of the set-up the person saw.
	 * @return array<string, mixed>|WP_Error `plume_setup_none`, `plume_setup_other` or `plume_setup_stale`.
	 */
	public static function read_for_change( int $version ): array|WP_Error {
		$setup = self::read();
		if ( null === $setup ) {
			return self::none();
		}
		if ( \get_current_user_id() !== (int) $setup['user'] ) {
			return self::someone_else();
		}

		return (int) $setup['version'] === $version ? $setup : self::stale();
	}

	/**
	 * The error for a set-up that is not there.
	 *
	 * @since NEXT_VERSION
	 * @return WP_Error
	 */
	public static function none(): WP_Error {
		return new WP_Error( 'plume_setup_none', \__( 'There is no set-up under way.', 'plume-pro' ), [ 'status' => 404 ] );
	}

	/**
	 * The error for someone else's set-up.
	 *
	 * @since NEXT_VERSION
	 * @return WP_Error
	 */
	public static function someone_else(): WP_Error {
		return new WP_Error( 'plume_setup_other', \__( 'Somebody else is setting up this site.', 'plume-pro' ), [ 'status' => 403 ] );
	}

	/**
	 * The error for a change made from an old view.
	 *
	 * @since NEXT_VERSION
	 * @return WP_Error
	 */
	public static function stale(): WP_Error {
		return new WP_Error( 'plume_setup_stale', \__( 'Your set-up has changed since this screen showed it. Here it is as it is now.', 'plume-pro' ), [ 'status' => 409 ] );
	}

	/**
	 * Keep the set-up. Call only inside locked().
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $setup Set-up.
	 * @return void
	 */
	public static function save( array $setup ): void {
		\update_option( self::OPTION, $setup, false );
	}

	/**
	 * Forget the set-up. Call only inside locked().
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function delete(): void {
		\delete_option( self::OPTION );
	}

	/**
	 * The record of what publishing changed, so that it can be put back.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, mixed>|null Null when there is none.
	 */
	public static function read_record(): ?array {
		self::forget( self::UNDO );
		$record = \get_option( self::UNDO );
		if ( ! \is_array( $record ) ) {
			return null;
		}
		foreach ( (array) ( $record['pages'] ?? [] ) as $name => $page ) {
			$record['pages'][ $name ] = $page + [
				'mode'   => 'new',
				'before' => null,
				'begun'  => false,
			];
		}

		return $record + [ 'kind' => 'new' ];
	}

	/**
	 * Keep the put back record. Call only inside locked().
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $record Record.
	 * @return void
	 */
	public static function save_record( array $record ): void {
		\update_option( self::UNDO, $record, false );
	}

	/**
	 * Forget the put back record. Call only inside locked().
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function delete_record(): void {
		\delete_option( self::UNDO );
	}

	/**
	 * Whether publishing this set-up has begun. From then on nothing is written or filled.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $setup Set-up.
	 * @return bool
	 */
	public static function publishing( array $setup ): bool {
		return ( self::read_record()['setup'] ?? '' ) === $setup['id'];
	}

	/**
	 * The error for work that publishing has closed.
	 *
	 * @since NEXT_VERSION
	 * @return WP_Error
	 */
	public static function published(): WP_Error {
		return new WP_Error( 'plume_setup_publishing', \__( 'These pages are being published, so they can no longer be changed here.', 'plume-pro' ), [ 'status' => 409 ] );
	}

	/**
	 * A set-up with nothing in it yet.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id The person it belongs to.
	 * @return array<string, mixed>
	 */
	public static function blank( int $user_id ): array {
		return [
			'id'              => \wp_generate_uuid4(),
			'version'         => 0,
			'user'            => $user_id,
			'step'            => 'business',
			'sentence'        => '',
			'business'        => '',
			'summary'         => '',
			'questions'       => [],
			'answers'         => [],
			'design'          => '',
			'asked'           => [],
			'spent'           => 0,
			// A request was cut off, so `spent` may be too low.
			'cut'             => false,
			'plan_claim'      => '',
			'plan_claimed_at' => 0,
			'pages'           => [],
			'menu'            => null,
			'front'           => null,
			'sample_page'     => null,
			// What the drafts were drawn from.
			'drawn'           => '',
		] + self::SETUP_EXISTING;
	}

	/**
	 * Do something while no other request can change the set-up.
	 *
	 * @since NEXT_VERSION
	 * @param callable $work What to do. Its result is returned.
	 * @param bool     $wait Whether to wait for the lock, for work that must not be lost: a page that
	 *                       has been paid for, and Stop here. A button does not wait.
	 * @return mixed What `$work` returned, or a WP_Error `plume_setup_busy` when the lock was not free.
	 */
	public static function locked( callable $work, bool $wait = false ): mixed {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		// Past the release time the lock is taken over, so a waiting request cannot fail before that.
		$give_up = \time() + self::RELEASE + 30;
		while ( true ) {
			self::forget( self::LOCK . '.lock' );
			if ( \WP_Upgrader::create_lock( self::LOCK, self::RELEASE ) ) {
				break;
			}
			if ( ! $wait || \time() >= $give_up ) {
				return new WP_Error( 'plume_setup_busy', \__( 'Your set-up is still busy. Try again in a few minutes.', 'plume-pro' ), [ 'status' => 409 ] );
			}
			\sleep( 1 );
		}

		self::$held = true;
		// A fatal error skips `finally`, but not shutdown functions. A killed process runs neither,
		// and its lock then runs out.
		if ( ! self::$guarded ) {
			self::$guarded = true;
			\register_shutdown_function( [ self::class, 'let_go' ] );
		}

		try {
			return $work();
		} finally {
			self::let_go();
		}
	}

	/**
	 * Release the lock, if this request holds it.
	 *
	 * @internal
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function let_go(): void {
		if ( self::$held ) {
			self::$held = false;
			\WP_Upgrader::release_lock( self::LOCK );
		}
	}

	/**
	 * Whether a request holds the lock now.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function busy(): bool {
		self::forget( self::LOCK . '.lock' );

		return (int) \get_option( self::LOCK . '.lock' ) > \time() - self::RELEASE;
	}

	/**
	 * Whether a request to the AI is still under way.
	 *
	 * @since NEXT_VERSION
	 * @param string $claim Claim, '' when there is none.
	 * @param int    $at    When it was made.
	 * @return bool
	 */
	public static function is_live( string $claim, int $at ): bool {
		return '' !== $claim && $at > \time() - self::CLAIM_LIFE;
	}

	/**
	 * Drop what this request has cached about an option.
	 *
	 * @param string $option Option.
	 * @return void
	 */
	private static function forget( string $option ): void {
		\wp_cache_delete( $option, 'options' );
		\wp_cache_delete( 'notoptions', 'options' );
	}
}
