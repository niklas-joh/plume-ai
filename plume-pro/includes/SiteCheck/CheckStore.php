<?php
/**
 * The one site check a site keeps.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteCheck;

use Plume\Pro\Core\OptionLock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What the last check found, what somebody chose to leave, the changes made from it, and the working
 * list while one runs. None of it is loaded with every request.
 *
 * @since NEXT_VERSION
 */
final class CheckStore {

	public const OPTION = 'plume_pro_site_check';

	public const WORK = 'plume_pro_site_check_work';

	public const RECORDS = 'plume_pro_site_check_records';

	public const LOCK = 'plume_pro_site_check_lock';

	/**
	 * Findings older than this are dropped.
	 */
	public const KEEP_DAYS = 90;

	/**
	 * How many records of earlier checks are kept. Those of the check being saved are all kept, however
	 * many times Save was pressed, so that everything can be put back.
	 */
	private const KEEP_RECORDS = 10;

	private const KEEP_LEFT = 500;

	/**
	 * The check as it stands.
	 *
	 * @since NEXT_VERSION
	 *
	 * @return array{run: int, token: string, started: int, user: int, progress: array<string,mixed>, result: array<string,mixed>|null, left: array<string,true>, paths: array<int,string>, monthly: bool, news: array<string,mixed>|null}
	 */
	public static function get(): array {
		OptionLock::forget( self::OPTION );
		$stored = (array) \get_option( self::OPTION, [] );
		$check  = [
			'run'      => (int) ( $stored['run'] ?? 0 ),
			// Which check the working list belongs to. The run carries it too.
			'token'    => (string) ( $stored['token'] ?? '' ),
			'started'  => (int) ( $stored['started'] ?? 0 ),
			'user'     => (int) ( $stored['user'] ?? 0 ),
			'progress' => (array) ( $stored['progress'] ?? [] ),
			'result'   => is_array( $stored['result'] ?? null ) ? $stored['result'] : null,
			'left'     => (array) ( $stored['left'] ?? [] ),
			'paths'    => (array) ( $stored['paths'] ?? [] ),
			// Whether the run is the month's own, and what it found that was new.
			'monthly'  => (bool) ( $stored['monthly'] ?? false ),
			'news'     => is_array( $stored['news'] ?? null ) ? $stored['news'] : null,
		];
		if ( null !== $check['result'] && (int) ( $check['result']['checked'] ?? 0 ) < time() - self::KEEP_DAYS * DAY_IN_SECONDS ) {
			// The run that made it goes too, or an old finished check would read as one that failed.
			if ( (int) ( $check['result']['checked'] ?? 0 ) >= $check['started'] ) {
				$check['run'] = 0;
			}
			$check['result'] = null;
		}

		return $check;
	}

	/**
	 * Change the check, one change at a time.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param callable $change Takes the check and returns it changed, or a WP_Error to leave it.
	 * @return array<string,mixed>|\WP_Error The check as saved.
	 */
	public static function update( callable $change ) {
		return OptionLock::run(
			self::LOCK,
			static function () use ( $change ) {
				$check = $change( self::get() );
				if ( ! \is_wp_error( $check ) ) {
					self::write( $check );
				}

				return $check;
			},
			true,
			self::busy()
		);
	}

	/**
	 * Keep the check as given. For use inside update() only.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param array<string,mixed> $check The check.
	 */
	public static function write( array $check ): void {
		\update_option( self::OPTION, $check, false );
	}

	/**
	 * The working list of the check that is running.
	 *
	 * @since NEXT_VERSION
	 *
	 * @return array<string,mixed>|null
	 */
	public static function work(): ?array {
		OptionLock::forget( self::WORK );
		$work = \get_option( self::WORK );

		return is_array( $work ) ? $work : null;
	}

	/**
	 * Keep the working list, or drop it with null.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param array<string,mixed>|null $work The list.
	 * @return bool Whether it is kept as given.
	 */
	public static function save_work( ?array $work ): bool {
		if ( null === $work ) {
			\delete_option( self::WORK );
			return true;
		}
		\update_option( self::WORK, $work, false );

		return self::work() === $work;
	}

	/**
	 * The changes made, oldest first.
	 *
	 * @since NEXT_VERSION
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function records(): array {
		OptionLock::forget( self::RECORDS );

		return array_values( (array) \get_option( self::RECORDS, [] ) );
	}

	/**
	 * Keep one record of changes. Changes calls this before it writes anything, so it can be put back.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param array<string,mixed> $record The record.
	 * @return bool Whether it is kept as given.
	 */
	public static function save_record( array $record ): bool {
		$records = self::records();
		$at      = array_search( $record['id'], array_column( $records, 'id' ), true );
		if ( false === $at ) {
			$records[] = $record;
		} else {
			$records[ $at ] = $record;
		}
		$spare   = count( array_filter( $records, static fn( array $kept ): bool => $kept['review'] !== $record['review'] ) ) - self::KEEP_RECORDS;
		$records = array_filter(
			$records,
			static function ( array $kept ) use ( $record, &$spare ): bool {
				// The oldest of the earlier checks go first.
				return $kept['review'] === $record['review'] || $spare-- <= 0;
			}
		);
		\update_option( self::RECORDS, array_values( $records ), false );

		return in_array( $record, self::records(), true );
	}

	/**
	 * Replace all the records, for the privacy eraser.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param array<int,array<string,mixed>> $records The records.
	 */
	public static function replace_records( array $records ): void {
		\update_option( self::RECORDS, array_values( $records ), false );
	}

	/**
	 * Remember that these findings were left as they are.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param string $key The finding's key.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function leave( string $key ) {
		return self::update(
			static function ( array $check ) use ( $key ): array {
				$check['left'][ $key ] = true;
				$check['left']         = array_slice( $check['left'], -self::KEEP_LEFT, null, true );

				return $check;
			}
		);
	}

	/**
	 * The error for a change made while another is being saved.
	 *
	 * @since NEXT_VERSION
	 */
	public static function busy(): \WP_Error {
		return new \WP_Error( 'busy', \__( 'The site check is being saved. Try again.', 'plume-pro' ), [ 'status' => 409 ] );
	}
}
