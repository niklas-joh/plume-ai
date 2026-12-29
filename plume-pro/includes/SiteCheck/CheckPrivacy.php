<?php
/**
 * The site check and personal data.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteCheck;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A check keeps who started it, who made each change and who switched the month on, so all three are
 * exported and erased with them.
 *
 * @since NEXT_VERSION
 */
final class CheckPrivacy {

	private const ID = 'plume-pro-site-check';

	/**
	 * Hook the exporter, the eraser and user deletion.
	 *
	 * @since NEXT_VERSION
	 */
	public static function register(): void {
		\add_filter( 'wp_privacy_personal_data_exporters', [ self::class, 'add_exporter' ] );
		\add_filter( 'wp_privacy_personal_data_erasers', [ self::class, 'add_eraser' ] );
		\add_action( 'delete_user', [ self::class, 'on_delete_user' ] );
	}

	/**
	 * Add the exporter.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param mixed $exporters Exporters so far.
	 */
	public static function add_exporter( $exporters ): array {
		$exporters             = (array) $exporters;
		$exporters[ self::ID ] = [
			'exporter_friendly_name' => \__( 'Plume site check', 'plume-pro' ),
			'callback'               => [ self::class, 'export' ],
		];

		return $exporters;
	}

	/**
	 * Add the eraser.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param mixed $erasers Erasers so far.
	 */
	public static function add_eraser( $erasers ): array {
		$erasers             = (array) $erasers;
		$erasers[ self::ID ] = [
			'eraser_friendly_name' => \__( 'Plume site check', 'plume-pro' ),
			'callback'             => [ self::class, 'erase' ],
		];

		return $erasers;
	}

	/**
	 * When this person made changes from a check.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param string $email Their email address.
	 * @return array{data: array<int,array<string,mixed>>, done: bool}
	 */
	public static function export( string $email ): array {
		$user  = \get_user_by( 'email', $email );
		$items = [];
		foreach ( $user ? CheckStore::records() : [] as $index => $record ) {
			if ( (int) $record['user'] !== (int) $user->ID ) {
				continue;
			}
			$items[] = [
				'group_id'    => self::ID,
				'group_label' => \__( 'Plume site check', 'plume-pro' ),
				'item_id'     => self::ID . '-' . $index,
				'data'        => [
					[
						'name'  => \__( 'Changed', 'plume-pro' ),
						'value' => implode( ', ', array_column( $record['entries'], 'title' ) ),
					],
					[
						'name'  => \__( 'When', 'plume-pro' ),
						'value' => (string) \wp_date( 'Y-m-d H:i', (int) $record['created'] ),
					],
				],
			];
		}

		$check = CheckStore::get();
		if ( $user && (int) $check['user'] === (int) $user->ID && $check['started'] ) {
			$items[] = [
				'group_id'    => self::ID,
				'group_label' => \__( 'Plume site check', 'plume-pro' ),
				'item_id'     => self::ID . '-last',
				'data'        => [
					[
						'name'  => \__( 'Last check started', 'plume-pro' ),
						'value' => (string) \wp_date( 'Y-m-d H:i', (int) $check['started'] ),
					],
				],
			];
		}

		$switches = CheckSchedule::switches();
		if ( $user && $switches['user'] === (int) $user->ID ) {
			$items[] = [
				'group_id'    => self::ID,
				'group_label' => \__( 'Plume site check', 'plume-pro' ),
				'item_id'     => self::ID . '-month',
				'data'        => [
					[
						'name'  => \__( 'Every month', 'plume-pro' ),
						'value' => $switches['monthly'] ? \__( 'On', 'plume-pro' ) : \__( 'Off', 'plume-pro' ),
					],
					[
						'name'  => \__( 'Email me', 'plume-pro' ),
						'value' => $switches['monthly'] && $switches['email'] ? \__( 'On', 'plume-pro' ) : \__( 'Off', 'plume-pro' ),
					],
				],
			];
		}

		return [
			'data' => $items,
			'done' => true,
		];
	}

	/**
	 * Take this person's name off the check. The changes stay, so they can still be put back.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param string $email Their email address.
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public static function erase( string $email ): array {
		$user = \get_user_by( 'email', $email );

		return [
			'items_removed'  => $user ? self::forget( (int) $user->ID ) : false,
			'items_retained' => false,
			'messages'       => [],
			'done'           => true,
		];
	}

	/**
	 * Forget a deleted user.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param mixed $user_id The user.
	 */
	public static function on_delete_user( $user_id ): void {
		self::forget( (int) $user_id );
	}

	/**
	 * Remove a user's id from the check and its records.
	 *
	 * @param int $user_id The user.
	 * @return bool Whether anything named them.
	 */
	private static function forget( int $user_id ): bool {
		$found   = false;
		$records = CheckStore::records();
		foreach ( $records as &$record ) {
			if ( (int) $record['user'] === $user_id ) {
				$record['user'] = 0;
				$found          = true;
			}
		}
		unset( $record );
		if ( $found ) {
			CheckStore::replace_records( $records );
		}
		if ( CheckStore::get()['user'] === $user_id ) {
			CheckStore::update(
				static function ( array $check ): array {
					$check['user'] = 0;

					return $check;
				}
			);
			$found = true;
		}
		// The month runs as a person, so without them it stops.
		if ( CheckSchedule::switches()['user'] === $user_id && $user_id > 0 ) {
			CheckSchedule::turn_off();
			CheckSchedule::change(
				static function ( array $switches ): array {
					$switches['user']  = 0;
					$switches['email'] = false;

					return $switches;
				}
			);
			$found = true;
		}

		return $found;
	}
}
