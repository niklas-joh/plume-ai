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
 * A set-up touches a person when it is theirs, or when something typed into it holds their email
 * address. The pages made from it are the site's and stay.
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
		$setup = SetupStore::read();
		if ( null === $setup || ! self::touches( $setup, $email ) ) {
			return [
				'data' => [],
				'done' => true,
			];
		}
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
		}

		return [
			'data' => [
				[
					'group_id'    => 'plume-pro-site-setup',
					'group_label' => \__( 'Plume new site set-up', 'plume-pro' ),
					'item_id'     => 'plume-pro-site-setup',
					'data'        => $fields,
				],
			],
			'done' => true,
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
	 * Drop a person's set-up with their account.
	 *
	 * @since NEXT_VERSION
	 * @param int|string $user_id The person being deleted.
	 * @return void
	 */
	public static function on_delete_user( $user_id ): void {
		self::forget( static fn( array $setup ): bool => (int) $setup['user'] === (int) $user_id );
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
		$user  = \get_user_by( 'email', $email );
		$typed = $setup['sentence'] . "\n" . \implode( "\n", SetupQuestions::typed( $setup['answers'] ) );

		return ( $user && $user->ID === (int) $setup['user'] ) || false !== \stripos( $typed, $email );
	}
}
