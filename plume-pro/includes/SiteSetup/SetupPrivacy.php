<?php
/**
 * The set-up of a new site and WordPress's personal data tools.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteSetup;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exports and erases what a set-up holds about a person, and drops it with their account.
 *
 * A set-up touches a person when it is theirs, or when an answer in it, typed or found on the
 * site, holds their email address. The pages made from it are the site's and stay.
 *
 * @since NEXT_VERSION
 */
final class SetupPrivacy {

	/**
	 * Hook the exporter, the eraser and account removal. Called while the plugin boots, because a
	 * set-up holds personal data whatever Plume AI is doing.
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
		$exporters                         = (array) $exporters;
		$exporters['plume-pro-site-setup'] = [
			'exporter_friendly_name' => \__( 'Plume new site set-up', 'plume-pro' ),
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
		$erasers                         = (array) $erasers;
		$erasers['plume-pro-site-setup'] = [
			'eraser_friendly_name' => \__( 'Plume new site set-up', 'plume-pro' ),
			'callback'             => [ self::class, 'erase' ],
		];

		return $erasers;
	}

	/**
	 * Export the set-up if it touches an email address.
	 *
	 * @since NEXT_VERSION
	 * @param string $email Email address.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public static function export( string $email ): array {
		$items  = [];
		$setup  = SetupStore::read();
		$record = SetupStore::read_record();
		if ( null !== $setup && self::touches( $setup, $email ) ) {
			$fields = [
				[
					'name'  => \__( 'About the business', 'plume-pro' ),
					'value' => $setup['sentence'],
				],
			];
			foreach ( SetupQuestions::said( $setup['answers'] ) as $said ) {
				$fields[] = [
					'name'  => $said['question'],
					'value' => $said['answer'],
				];
			}
			foreach ( $setup['pages'] as $page ) {
				$fields[] = [
					'name'  => \__( 'Page', 'plume-pro' ),
					'value' => $page['title'],
				];
				foreach ( $page['typed'] as $label => $words ) {
					$fields[] = [
						'name'  => (string) $label,
						'value' => $words,
					];
				}
			}
			$items[] = self::item( 'plume-pro-site-setup', $fields );
		}
		$user = \get_user_by( 'email', $email );
		if ( $record && $user && $user->ID === (int) $record['user'] ) {
			$items[] = self::item(
				'plume-pro-site-setup-published',
				array_values(
					array_map(
						static fn( array $page ): array => [
							'name'  => \__( 'Page you published', 'plume-pro' ),
							'value' => $page['title'],
						],
						$record['pages']
					)
				)
			);
		}

		return [
			'data' => $items,
			'done' => true,
		];
	}

	/**
	 * One exported item.
	 *
	 * @param string                                         $id     Item.
	 * @param array<int, array{name: string, value: string}> $fields Its fields.
	 * @return array<string, mixed>
	 */
	private static function item( string $id, array $fields ): array {
		return [
			'group_id'    => 'plume-pro-site-setup',
			'group_label' => \__( 'Plume new site set-up', 'plume-pro' ),
			'item_id'     => $id,
			'data'        => $fields,
		];
	}

	/**
	 * Erase the set-up if it touches an email address.
	 *
	 * @since NEXT_VERSION
	 * @param string $email Email address.
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public static function erase( string $email ): array {
		$removed = self::forget( static fn( array $setup ): bool => self::touches( $setup, $email ) );
		$user    = \get_user_by( 'email', $email );
		$removed = ( $user && self::anonymise( $user->ID ) ) || $removed;

		return [
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => $removed
				? [ \__( 'Plume removed the set-up of a new site, with what was typed into it. Pages already made from it stay.', 'plume-pro' ) ]
				: [],
			'done'           => true,
		];
	}

	/**
	 * Keep the put back record and take the person out of it. It is what lets the site be put back,
	 * and their ID is all it holds about them.
	 *
	 * @param int $user_id Person.
	 * @return bool Whether the record named them.
	 */
	private static function anonymise( int $user_id ): bool {
		if ( ! $user_id || (int) ( SetupStore::read_record()['user'] ?? 0 ) !== $user_id ) {
			return false;
		}

		return true === SetupStore::locked(
			static function (): bool {
				$record = SetupStore::read_record();
				if ( null === $record ) {
					return false;
				}
				SetupStore::save_record( [ 'user' => 0 ] + $record );

				return true;
			},
			true
		);
	}

	/**
	 * Drop a person's set-up with their account.
	 *
	 * @since NEXT_VERSION
	 * @param int|string $user_id The person being deleted.
	 * @return void
	 */
	public static function on_delete_user( $user_id ): void {
		self::forget( static fn( array $setup ): bool => (int) $setup['user'] === (int) $user_id );
		self::anonymise( (int) $user_id );
	}

	/**
	 * Delete the set-up when it is one to go, and stop writing for it.
	 *
	 * @param callable $goes Takes the set-up.
	 * @return bool Whether it was deleted.
	 */
	private static function forget( callable $goes ): bool {
		// Without the lock when there is nothing to remove, which is nearly every site.
		if ( null === SetupStore::read() ) {
			return false;
		}

		return true === SetupStore::locked(
			static function () use ( $goes ): bool {
				$setup = SetupStore::read();
				if ( null === $setup || ! $goes( $setup ) ) {
					return false;
				}
				PageWriter::cancel();
				SetupStore::delete();

				return true;
			},
			true
		);
	}

	/**
	 * Whether a set-up is a person's, or holds their address.
	 *
	 * @param array<string, mixed> $setup Set-up.
	 * @param string               $email Email address.
	 * @return bool
	 */
	private static function touches( array $setup, string $email ): bool {
		$email = \sanitize_email( $email );
		if ( '' === $email ) {
			return false;
		}
		$user = \get_user_by( 'email', $email );
		// Also what was found on the site and not confirmed, which may be an address of theirs.
		$typed = $setup['sentence'] . "\n" . \implode( "\n", \array_column( SetupQuestions::said( $setup['answers'] ), 'answer' ) );
		foreach ( $setup['pages'] as $page ) {
			$typed .= "\n" . \implode( "\n", $page['typed'] );
		}

		// The whole address: not the end or the start of somebody else's.
		$whole = '/(?<![A-Za-z0-9._%+-])' . preg_quote( $email, '/' ) . '(?![A-Za-z0-9-]|\.[A-Za-z0-9])/i';

		return ( $user && $user->ID === (int) $setup['user'] ) || 1 === preg_match( $whole, $typed );
	}
}
