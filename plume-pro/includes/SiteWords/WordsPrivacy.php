<?php
/**
 * A change of a detail and WordPress's personal data tools.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteWords;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exports and erases what a review and its records hold about a person, and takes them out when
 * their account goes. The site's own words stay as they are.
 *
 * @since NEXT_VERSION
 */
final class WordsPrivacy {

	private const ID = 'plume-pro-site-words';

	/**
	 * Hook the exporter, the eraser and account removal. Called while the plugin boots, because a
	 * review holds personal data whatever Plume AI is doing.
	 *
	 * @since NEXT_VERSION
	 * @return void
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
	 * @param mixed $exporters Registered exporters.
	 * @return array<string, mixed>
	 */
	public static function add_exporter( $exporters ): array {
		$exporters             = (array) $exporters;
		$exporters[ self::ID ] = [
			'exporter_friendly_name' => \__( 'Plume changes across the site', 'plume-pro' ),
			'callback'               => [ self::class, 'export' ],
		];

		return $exporters;
	}

	/**
	 * Add the eraser.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $erasers Registered erasers.
	 * @return array<string, mixed>
	 */
	public static function add_eraser( $erasers ): array {
		$erasers             = (array) $erasers;
		$erasers[ self::ID ] = [
			'eraser_friendly_name' => \__( 'Plume changes across the site', 'plume-pro' ),
			'callback'             => [ self::class, 'erase' ],
		];

		return $erasers;
	}

	/**
	 * Export the old and new details of what touches an email address.
	 *
	 * @since NEXT_VERSION
	 * @param string $email Email address.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public static function export( string $email ): array {
		$items   = [];
		$review  = WordsStore::review();
		$changes = WordsStore::records();
		if ( null !== $review ) {
			$changes[] = $review;
		}
		foreach ( $changes as $index => $change ) {
			if ( ! self::touches( $change, $email ) ) {
				continue;
			}
			$items[] = [
				'group_id'    => self::ID,
				'group_label' => \__( 'Plume changes across the site', 'plume-pro' ),
				'item_id'     => self::ID . '-' . $index,
				'data'        => [
					[
						'name'  => \__( 'Old detail', 'plume-pro' ),
						'value' => $change['from'],
					],
					[
						'name'  => \__( 'New detail', 'plume-pro' ),
						'value' => $change['to'],
					],
					[
						'name'  => \__( 'When', 'plume-pro' ),
						'value' => (string) \wp_date( 'Y-m-d H:i', (int) $change['created'] ),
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
	 * Erase what touches an email address.
	 *
	 * @since NEXT_VERSION
	 * @param string $email Email address.
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public static function erase( string $email ): array {
		$user    = \get_user_by( 'email', $email );
		$removed = self::remove( $user ? (int) $user->ID : 0, $email );

		return [
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => $removed
				? [ \__( 'Plume removed what it kept about changes across the site. The changes themselves stay.', 'plume-pro' ) ]
				: [],
			'done'           => true,
		];
	}

	/**
	 * Take a person out with their account.
	 *
	 * @since NEXT_VERSION
	 * @param int|string $user_id The person being deleted.
	 * @return void
	 */
	public static function on_delete_user( $user_id ): void {
		self::remove( (int) $user_id, '' );
	}

	/**
	 * Delete the person's review and anything holding their address, and take their ID off records.
	 *
	 * @param int    $user_id Person, 0 when the address has no account.
	 * @param string $email   Their address, '' for none.
	 * @return bool Whether anything was removed.
	 */
	private static function remove( int $user_id, string $email ): bool {
		// Without the lock when there is nothing kept, which is nearly every site.
		if ( null === WordsStore::review() && [] === WordsStore::records() ) {
			return false;
		}

		return true === WordsStore::locked(
			static function () use ( $user_id, $email ): bool {
				$removed = false;
				$review  = WordsStore::review();
				if ( null !== $review && ( ( $user_id && (int) $review['user'] === $user_id ) || self::holds( $review, $email ) ) ) {
					WordsStore::delete_review();
					$removed = true;
				}
				$records = [];
				foreach ( WordsStore::records() as $record ) {
					if ( self::holds( $record, $email ) ) {
						$removed = true;
						continue;
					}
					if ( $user_id && (int) $record['user'] === $user_id ) {
						$record['user'] = 0;
						$removed        = true;
					}
					$records[] = $record;
				}
				WordsStore::replace_records( $records );

				return $removed;
			},
			true
		);
	}

	/**
	 * Whether a change is a person's, or is about their email address.
	 *
	 * @param array<string, mixed> $change Review or record.
	 * @param string               $email  Email address.
	 * @return bool
	 */
	private static function touches( array $change, string $email ): bool {
		$user = \get_user_by( 'email', $email );

		return ( $user && (int) $change['user'] === (int) $user->ID ) || self::holds( $change, $email );
	}

	/**
	 * Whether the old or new detail is this email address.
	 *
	 * @param array<string, mixed> $change Review or record.
	 * @param string               $email  Email address.
	 * @return bool
	 */
	private static function holds( array $change, string $email ): bool {
		return '' !== $email && ( 0 === strcasecmp( (string) $change['from'], $email ) || 0 === strcasecmp( (string) $change['to'], $email ) );
	}
}
