<?php
/**
 * Where a change of a detail is kept.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteWords;

use Plume\Pro\Core\OptionLock;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One open review a site, and the records of the last changes, so that they can be put back.
 *
 * Both are options that are not autoloaded, read past the options cache because a request can wait
 * for the AI while others change them. Every change is made inside locked(). The lock is not
 * reentrant.
 *
 * @since NEXT_VERSION
 */
final class WordsStore {

	/**
	 * The option holding the open review. The `plume_pro_` prefix puts it in the uninstall sweep.
	 *
	 * @since NEXT_VERSION
	 */
	public const REVIEW = 'plume_pro_site_words';

	/**
	 * The option holding the records, the newest first.
	 *
	 * @since NEXT_VERSION
	 */
	public const RECORDS = 'plume_pro_site_words_records';

	/**
	 * Name of the lock.
	 *
	 * @since NEXT_VERSION
	 */
	public const LOCK = 'plume_pro_site_words_lock';

	/**
	 * Days a review is kept.
	 *
	 * @since NEXT_VERSION
	 */
	public const REVIEW_DAYS = 30;

	/**
	 * Days a record is kept, and how many.
	 *
	 * @since NEXT_VERSION
	 */
	public const RECORD_DAYS = 90;

	/**
	 * How many records are kept.
	 *
	 * @since NEXT_VERSION
	 */
	public const RECORDS_KEPT = 5;

	/**
	 * Daily event that removes what is too old, while anything is kept.
	 *
	 * @since NEXT_VERSION
	 */
	public const PRUNE_HOOK = 'plume_pro_site_words_prune';

	/**
	 * Remove a review and records that are past their time, so that they do not stay in the
	 * database until somebody next opens the screen.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function prune(): void {
		self::locked(
			static function (): void {
				$review = self::review();
				if ( null === $review ) {
					self::delete_review();
				}
				$records = self::records();
				self::replace_records( $records );
				if ( null === $review && [] === $records ) {
					\wp_unschedule_hook( self::PRUNE_HOOK );
				}
			}
		);
	}

	/**
	 * Arrange for prune() to run.
	 *
	 * @return void
	 */
	private static function schedule_prune(): void {
		if ( ! \wp_next_scheduled( self::PRUNE_HOOK ) ) {
			\wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::PRUNE_HOOK );
		}
	}

	/**
	 * The open review.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, mixed>|null Null when there is none, or it is too old.
	 */
	public static function review(): ?array {
		OptionLock::forget( self::REVIEW );
		$review = \get_option( self::REVIEW );

		return is_array( $review ) && (int) $review['created'] > time() - self::REVIEW_DAYS * DAY_IN_SECONDS ? $review : null;
	}

	/**
	 * Keep the review. Call only inside locked().
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $review Review.
	 * @return void
	 */
	public static function save_review( array $review ): void {
		\update_option( self::REVIEW, $review, false );
		self::schedule_prune();
	}

	/**
	 * Forget the review. Call only inside locked().
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function delete_review(): void {
		\delete_option( self::REVIEW );
	}

	/**
	 * The records, the newest first, without the ones that are too old.
	 *
	 * @since NEXT_VERSION
	 * @return array<int, array<string, mixed>>
	 */
	public static function records(): array {
		OptionLock::forget( self::RECORDS );
		$records = \get_option( self::RECORDS );
		$since   = time() - self::RECORD_DAYS * DAY_IN_SECONDS;

		return array_values( array_filter( is_array( $records ) ? $records : [], static fn( array $record ): bool => (int) $record['created'] > $since ) );
	}

	/**
	 * The record of the last change.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, mixed>|null
	 */
	public static function last_record(): ?array {
		return self::records()[0] ?? null;
	}

	/**
	 * Keep a record, in place of the one with its ID or as the newest. Call only inside locked().
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $record Record.
	 * @return bool Whether it reads back as given. Nothing may be changed on the site otherwise.
	 */
	public static function save_record( array $record ): bool {
		$records = self::records();
		$at      = array_search( $record['id'], array_column( $records, 'id' ), true );
		if ( false === $at ) {
			array_unshift( $records, $record );
		} else {
			$records[ $at ] = $record;
		}
		$records = array_slice( $records, 0, self::RECORDS_KEPT );
		\update_option( self::RECORDS, $records, false );
		OptionLock::forget( self::RECORDS );
		self::schedule_prune();

		return \get_option( self::RECORDS ) === $records;
	}

	/**
	 * Keep these records in place of all of them. Call only inside locked().
	 *
	 * @since NEXT_VERSION
	 * @param array<int, array<string, mixed>> $records Records.
	 * @return void
	 */
	public static function replace_records( array $records ): void {
		if ( [] === $records ) {
			\delete_option( self::RECORDS );
			return;
		}
		\update_option( self::RECORDS, array_values( $records ), false );
	}

	/**
	 * Do something while no other request can change the review or the records.
	 *
	 * @since NEXT_VERSION
	 * @param callable $work What to do. Its result is returned.
	 * @param bool     $wait Whether to wait for the lock, for work that must not be lost.
	 * @return mixed What `$work` returned, or a WP_Error `plume_words_busy`.
	 */
	public static function locked( callable $work, bool $wait = false ): mixed {
		return OptionLock::run(
			self::LOCK,
			$work,
			$wait,
			new WP_Error( 'plume_words_busy', \__( 'This is still busy. Try again in a moment.', 'plume-pro' ), [ 'status' => 409 ] )
		);
	}

	/**
	 * The error for a review that is not there.
	 *
	 * @since NEXT_VERSION
	 * @return WP_Error
	 */
	public static function none(): WP_Error {
		return new WP_Error( 'plume_words_none', \__( 'There is no change under way.', 'plume-pro' ), [ 'status' => 404 ] );
	}

	/**
	 * The error for someone else's review.
	 *
	 * @since NEXT_VERSION
	 * @return WP_Error
	 */
	public static function someone_else(): WP_Error {
		return new WP_Error( 'plume_words_other', \__( 'Somebody else is changing this on your site.', 'plume-pro' ), [ 'status' => 403 ] );
	}

	/**
	 * The error for a change made from an old view.
	 *
	 * @since NEXT_VERSION
	 * @return WP_Error
	 */
	public static function stale(): WP_Error {
		return new WP_Error( 'plume_words_stale', \__( 'This has changed since the screen showed it. Here it is as it is now.', 'plume-pro' ), [ 'status' => 409 ] );
	}

	/**
	 * The review a button was pressed on. Call only inside locked().
	 *
	 * @since NEXT_VERSION
	 * @param int $version Version the person saw.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function review_for_change( int $version ): array|WP_Error {
		$review = self::review();
		if ( null === $review ) {
			return self::none();
		}
		if ( \get_current_user_id() !== (int) $review['user'] ) {
			return self::someone_else();
		}

		return (int) $review['version'] === $version ? $review : self::stale();
	}
}
