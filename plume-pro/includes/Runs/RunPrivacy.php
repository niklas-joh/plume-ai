<?php
/**
 * Plugs background runs into WordPress's personal data export and erasure tools.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Runs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exports and erases the background runs that touch a person.
 *
 * A run touches a person when it acts as their account, or when its stored text (the run's state and
 * summary, a proposal's arguments, summary and result) contains their email address. Proposal text can
 * be copied from other people's writing, so the second case is how someone who has no account is covered.
 * Erasing deletes the whole run with its proposals, even a proposal somebody else has not decided yet:
 * a privacy request wins over a pending suggestion, and the eraser says so.
 *
 * @since 2.5.0
 */
final class RunPrivacy {

	/**
	 * Runs an exporter or eraser page handles.
	 *
	 * @since 2.5.0
	 * @var int
	 */
	private const PER_PAGE = 50;

	/**
	 * Hook the exporter and the eraser. Called while the plugin boots.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public static function register(): void {
		\add_filter( 'wp_privacy_personal_data_exporters', [ self::class, 'add_exporter' ] );
		\add_filter( 'wp_privacy_personal_data_erasers', [ self::class, 'add_eraser' ] );
	}

	/**
	 * Add the exporter.
	 *
	 * @since 2.5.0
	 * @param mixed $exporters Registered exporters.
	 * @return array<string,mixed>
	 */
	public static function add_exporter( $exporters ): array {
		$exporters                          = (array) $exporters;
		// Nothing was ever stored on a site that has no run tables.
		if ( ! Schema::exists() ) {
			return $exporters;
		}
		$exporters['plume-background-runs'] = [
			'exporter_friendly_name' => \__( 'Plume background runs', 'plume-pro' ),
			'callback'               => [ self::class, 'export' ],
		];
		return $exporters;
	}

	/**
	 * Add the eraser.
	 *
	 * @since 2.5.0
	 * @param mixed $erasers Registered erasers.
	 * @return array<string,mixed>
	 */
	public static function add_eraser( $erasers ): array {
		$erasers                          = (array) $erasers;
		// Nothing was ever stored on a site that has no run tables.
		if ( ! Schema::exists() ) {
			return $erasers;
		}
		$erasers['plume-background-runs'] = [
			'eraser_friendly_name' => \__( 'Plume background runs', 'plume-pro' ),
			'callback'             => [ self::class, 'erase' ],
		];
		return $erasers;
	}

	/**
	 * Export one page of the runs that touch an email address.
	 *
	 * Lists what a person would recognise (skill, status, dates, credits, the proposals' summaries),
	 * not a run's saved state, which can hold other people's text.
	 *
	 * @since 2.5.0
	 * @param string $email Email address.
	 * @param int    $page  Page, from 1.
	 * @return array{data: array<int,array<string,mixed>>, done: bool}
	 */
	public static function export( string $email, int $page = 1 ): array {
		$store = new RunStore();
		$ids   = self::ids( $store, $email, max( 0, $page - 1 ) * self::PER_PAGE );
		$own   = self::account_id( $email );

		$data = [];
		foreach ( $store->export_rows( $ids ) as $run ) {
			$fields = [
				[
					'name'  => \__( 'Skill', 'plume-pro' ),
					'value' => $run['skill'],
				],
				[
					'name'  => \__( 'Status', 'plume-pro' ),
					'value' => $run['status'],
				],
				[
					'name'  => \__( 'Started', 'plume-pro' ),
					'value' => $run['created_at'],
				],
				[
					'name'  => \__( 'Credits spent', 'plume-pro' ),
					'value' => (string) $run['spent'],
				],
			];
			// A run of someone else only mentions this address. Its text may quote other people, so it stays out.
			if ( $own > 0 && $run['user_id'] === $own ) {
				$fields[] = [
					'name'  => \__( 'Result', 'plume-pro' ),
					'value' => $run['summary'],
				];
				foreach ( $run['proposals'] as $proposal ) {
					$fields[] = [
						'name'  => \__( 'Proposed change', 'plume-pro' ),
						'value' => $proposal['summary'] . ' (' . $proposal['status'] . ')',
					];
				}
			}
			$data[] = [
				'group_id'    => 'plume-background-runs',
				'group_label' => \__( 'Plume background runs', 'plume-pro' ),
				'item_id'     => 'plume-run-' . $run['id'],
				'data'        => $fields,
			];
		}

		return [
			'data' => $data,
			'done' => count( $ids ) < self::PER_PAGE,
		];
	}

	/**
	 * Erase one page of the runs that touch an email address.
	 *
	 * Always reads the first page, because what was erased on the last page is gone.
	 *
	 * @since 2.5.0
	 * @param string $email Email address.
	 * @param int    $page  Page, from 1 (unused: see above).
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public static function erase( string $email, int $page = 1 ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Fixed signature of an eraser callback.
		$store   = new RunStore();
		$ids     = self::ids( $store, $email, 0 );
		$removed = array() === $ids ? 0 : $store->erase_runs( $ids );
		$own     = self::account_id( $email );
		if ( $own > 0 && 1 === $page ) {
			$store->forget_decider( $own );
		}

		return [
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => $removed > 0
				? [ \__( 'Plume removed the background runs that act as this account or mention this address, together with the changes they proposed, including any not yet decided.', 'plume-pro' ) ]
				: [],
			// Stops when a page removes nothing, so a row that cannot be deleted does not loop for ever.
			'done'           => 0 === $removed || count( $ids ) < self::PER_PAGE,
		];
	}

	/**
	 * Ids of the runs that touch an address, one page.
	 *
	 * @since 2.5.0
	 * @param RunStore $store  Run store.
	 * @param string   $email  Email address.
	 * @param int      $offset Rows to skip.
	 * @return int[]
	 */
	private static function ids( RunStore $store, string $email, int $offset ): array {
		$email = \sanitize_email( $email );
		if ( '' === $email ) {
			return [];
		}
		return $store->run_ids_for_person( self::account_id( $email ), $email, self::PER_PAGE, $offset );
	}

	/**
	 * The id of the account that has an email address, or 0 when there is none.
	 *
	 * @since 2.5.0
	 * @param string $email Email address.
	 * @return int
	 */
	private static function account_id( string $email ): int {
		$email = \sanitize_email( $email );
		if ( '' === $email ) {
			return 0;
		}
		$user = \get_user_by( 'email', $email );
		return false === $user ? 0 : (int) $user->ID;
	}
}
