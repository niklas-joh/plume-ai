<?php
/**
 * REST routes of the review inbox.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Runs;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lists, shows, approves and rejects the changes background runs have proposed.
 *
 * Every route needs `edit_posts` and the inbox switched on. A person sees the proposals of the runs
 * that act as them, and a user who manages the site sees all of them. A proposal someone may not see
 * answers 404, as if it did not exist, because the ids can be counted. Approving applies the change
 * as the person approving, through ProposalApplier, which checks everything again.
 *
 * @since 2.5.0
 */
final class InboxRestController {

	/**
	 * REST namespace of Plume Pro's routes.
	 *
	 * @since 2.6.0
	 */
	public const API_NAMESPACE = 'plume-pro/v1';

	/**
	 * Most proposals one bulk request decides: each approval writes a post.
	 *
	 * @since 2.5.0
	 * @var int
	 */
	public const BULK_LIMIT = 10;

	/**
	 * Register the routes.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public static function register_routes(): void {
		\register_rest_route(
			self::API_NAMESPACE,
			'/inbox/proposals',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ self::class, 'index' ],
				'permission_callback' => [ self::class, 'check_permission' ],
				'args'                => [
					'status'   => [
						'type'    => 'string',
						'enum'    => [ 'waiting', 'decided' ],
						'default' => 'waiting',
					],
					'page'     => [
						'type'    => 'integer',
						'default' => 1,
						'minimum' => 1,
					],
					'per_page' => [
						'type'    => 'integer',
						'default' => 20,
						'minimum' => 1,
						'maximum' => 50,
					],
				],
			]
		);

		\register_rest_route(
			self::API_NAMESPACE,
			'/inbox/proposals/bulk',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ self::class, 'bulk' ],
				'permission_callback' => [ self::class, 'check_permission' ],
				'args'                => [
					'action' => [
						'type'     => 'string',
						'enum'     => [ 'approve', 'reject' ],
						'required' => true,
					],
					'ids'    => [
						'type'     => 'array',
						'items'    => [ 'type' => 'integer' ],
						'maxItems' => self::BULK_LIMIT,
						'minItems' => 1,
						'required' => true,
					],
				],
			]
		);

		\register_rest_route(
			self::API_NAMESPACE,
			'/inbox/proposals/(?P<id>\d+)',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ self::class, 'show' ],
				'permission_callback' => [ self::class, 'check_permission' ],
			]
		);

		\register_rest_route(
			self::API_NAMESPACE,
			'/inbox/proposals/(?P<id>\d+)/reschedule',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ self::class, 'reschedule' ],
				'permission_callback' => [ self::class, 'check_permission' ],
				'args'                => [
					'scheduledFor' => [
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					],
				],
			]
		);

		foreach ( [ 'approve', 'reject', 'undo' ] as $action ) {
			\register_rest_route(
				self::API_NAMESPACE,
				'/inbox/proposals/(?P<id>\d+)/' . $action,
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ self::class, $action ],
					'permission_callback' => [ self::class, 'check_permission' ],
					'args'                => 'approve' === $action
						? [
							// The date the person was shown for a scheduled post. When it is sent and has changed, nothing is applied.
							'scheduledFor' => [
								'type'              => 'string',
								'required'          => false,
								'sanitize_callback' => 'sanitize_text_field',
							],
						]
						: [],
				]
			);
		}
	}

	/**
	 * Whether the inbox is on and the person may write posts.
	 *
	 * @since 2.5.0
	 * @return true|WP_Error
	 */
	public static function check_permission(): bool|WP_Error {
		if ( ! Inbox::enabled() ) {
			return new WP_Error( 'plume_inbox_off', \__( 'The review inbox is switched off on this site.', 'plume-pro' ), [ 'status' => 404 ] );
		}
		if ( ! \current_user_can( 'edit_posts' ) ) {
			return new WP_Error( 'rest_forbidden', \__( 'You are not allowed to review changes.', 'plume-pro' ), [ 'status' => \rest_authorization_required_code() ] );
		}
		return true;
	}

	/**
	 * GET /inbox/proposals.
	 *
	 * @since 2.5.0
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response `{ items, total, totalPages }`.
	 */
	public static function index( WP_REST_Request $request ): WP_REST_Response {
		// A read that writes, on purpose: expire and fail what is overdue now, so the list never shows a
		// proposal that has lapsed. Both updates are idempotent and use the status and date keys.
		RunRetention::settle();

		$user      = \get_current_user_id();
		$page      = (int) $request->get_param( 'page' );
		$per_page  = (int) $request->get_param( 'per_page' );
		$found     = ( new RunStore() )->proposals_for_review( Inbox::owner_filter( $user ), 'waiting' === $request->get_param( 'status' ), $page, $per_page );
		$presenter = new ProposalPresenter();

		return new WP_REST_Response(
			[
				'items'      => array_map( static fn( array $proposal ): array => $presenter->present( $proposal, $user, false ), $found['items'] ),
				'total'      => $found['total'],
				'totalPages' => (int) ceil( $found['total'] / max( 1, $per_page ) ),
			]
		);
	}

	/**
	 * GET /inbox/proposals/{id}: one proposal with its full preview.
	 *
	 * @since 2.5.0
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function show( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$proposal = self::visible( (int) $request->get_param( 'id' ) );
		if ( $proposal instanceof WP_Error ) {
			return $proposal;
		}
		return new WP_REST_Response( [ 'item' => ( new ProposalPresenter() )->present( $proposal, \get_current_user_id(), true ) ] );
	}

	/**
	 * POST /inbox/proposals/{id}/approve.
	 *
	 * @since 2.5.0
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error `{ item, postId, editUrl }`.
	 */
	public static function approve( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id       = (int) $request->get_param( 'id' );
		$proposal = self::visible( $id );
		if ( $proposal instanceof WP_Error ) {
			return $proposal;
		}

		// Reading a tainted or publishing proposal first is a screen convention, enforced only for bulk.
		// A person who calls this route directly is still the approver, and the tool gate runs as them.
		$user     = \get_current_user_id();
		$expected = $request->get_param( 'scheduledFor' );
		$applied  = ( new ProposalApplier() )->apply( $id, $user, is_string( $expected ) ? $expected : null );
		if ( isset( $applied['error'] ) ) {
			return new WP_Error( $applied['code'], $applied['error'], [ 'status' => self::status_for( $applied['code'] ) ] );
		}

		$fresh = ( new RunStore() )->proposal( $id );
		return new WP_REST_Response(
			[
				'item'    => null === $fresh ? null : ( new ProposalPresenter() )->present( $fresh, $user, false ),
				'postId'  => $applied['post_id'],
				'editUrl' => \esc_url_raw( $applied['edit_url'] ),
				'canUndo' => null !== $fresh && null === ( new ProposalApplier() )->undo_blocker( $fresh, $user ),
			]
		);
	}

	/**
	 * POST /inbox/proposals/{id}/undo: take back an approval, moving the post it made to the Trash.
	 *
	 * @since NEXT_VERSION
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error `{ undone, id }`.
	 */
	public static function undo( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id       = (int) $request->get_param( 'id' );
		$proposal = self::visible( $id );
		if ( $proposal instanceof WP_Error ) {
			return $proposal;
		}

		$undone = ( new ProposalApplier() )->undo( $id, \get_current_user_id() );
		if ( isset( $undone['error'] ) ) {
			return new WP_Error( $undone['code'], $undone['error'], [ 'status' => self::status_for( $undone['code'] ) ] );
		}

		return new WP_REST_Response(
			[
				'undone' => true,
				'id'     => $id,
			]
		);
	}

	/**
	 * POST /inbox/proposals/{id}/reject.
	 *
	 * @since 2.5.0
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error `{ item }`.
	 */
	public static function reject( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id       = (int) $request->get_param( 'id' );
		$proposal = self::visible( $id );
		if ( $proposal instanceof WP_Error ) {
			return $proposal;
		}

		$user  = \get_current_user_id();
		$store = new RunStore();
		if ( ! $store->reject_proposal( $id, $user ) ) {
			return new WP_Error( ProposalApplier::CODE_NOT_WAITING, \__( 'This change has already been decided.', 'plume-pro' ), [ 'status' => 409 ] );
		}

		$fresh = $store->proposal( $id );
		return new WP_REST_Response( [ 'item' => null === $fresh ? null : ( new ProposalPresenter() )->present( $fresh, $user, false ) ] );
	}

	/**
	 * POST /inbox/proposals/{id}/reschedule: move the date of a waiting scheduled post.
	 *
	 * @since 2.5.0
	 * @param WP_REST_Request $request Request with `scheduledFor`, a local date and time such as 2026-12-24T09:30.
	 * @return WP_REST_Response|WP_Error `{ item }`.
	 */
	public static function reschedule( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id       = (int) $request->get_param( 'id' );
		$proposal = self::visible( $id );
		if ( $proposal instanceof WP_Error ) {
			return $proposal;
		}

		$user  = \get_current_user_id();
		$moved = ( new ProposalApplier() )->reschedule( $id, $user, $request->get_param( 'scheduledFor' ) );
		if ( isset( $moved['error'] ) ) {
			return new WP_Error( $moved['code'], $moved['error'], [ 'status' => self::status_for( $moved['code'] ) ] );
		}

		$fresh = ( new RunStore() )->proposal( $id );
		return new WP_REST_Response( [ 'item' => null === $fresh ? null : ( new ProposalPresenter() )->present( $fresh, $user, false ) ] );
	}

	/**
	 * POST /inbox/proposals/bulk: approve or reject up to BULK_LIMIT proposals, one result each.
	 *
	 * Approving skips a proposal that has to be read first (it came from a run that read other
	 * people's text, it makes a post public, or it changes a live post). Rejecting never skips.
	 *
	 * @since 2.5.0
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response `{ results: [ { id, outcome, message } ] }`, outcome being applied, rejected, skipped or error.
	 */
	public static function bulk( WP_REST_Request $request ): WP_REST_Response {
		$user      = \get_current_user_id();
		$approve   = 'approve' === $request->get_param( 'action' );
		$store     = new RunStore();
		$applier   = new ProposalApplier( $store );
		$presenter = new ProposalPresenter( $applier );
		$results   = [];

		foreach ( array_values( array_unique( array_map( 'intval', (array) $request->get_param( 'ids' ) ) ) ) as $id ) {
			$proposal = self::visible( $id );
			if ( $proposal instanceof WP_Error ) {
				$results[] = self::result( $id, 'error', $proposal->get_error_message() );
				continue;
			}

			if ( ! $approve ) {
				$results[] = $store->reject_proposal( $id, $user )
					? self::result( $id, 'rejected', '' )
					: self::result( $id, 'error', \__( 'This change has already been decided.', 'plume-pro' ) );
				continue;
			}

			if ( $presenter->needs_single_review( $proposal, $applier->plan( $proposal ) ) ) {
				$results[] = self::result( $id, 'skipped', \__( 'Open this one to review it first.', 'plume-pro' ) );
				continue;
			}

			$applied   = $applier->apply( $id, $user );
			$results[] = isset( $applied['error'] )
				? self::result( $id, 'error', $applied['error'] )
				: self::result( $id, 'applied', '' );
		}

		return new WP_REST_Response( [ 'results' => $results ] );
	}

	/**
	 * A proposal the current person may see, or the 404 for one they may not or that does not exist.
	 *
	 * @since 2.5.0
	 * @param int $id Proposal id.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function visible( int $id ): array|WP_Error {
		$proposal = ( new RunStore() )->proposal( $id );
		if ( null === $proposal || ! Inbox::can_see( $proposal, \get_current_user_id() ) ) {
			return new WP_Error( ProposalApplier::CODE_NOT_FOUND, \__( 'That change does not exist.', 'plume-pro' ), [ 'status' => 404 ] );
		}
		return $proposal;
	}

	/**
	 * One entry of a bulk answer.
	 *
	 * @since 2.5.0
	 * @param int    $id      Proposal id.
	 * @param string $outcome applied, rejected, skipped or error.
	 * @param string $message Plain sentence, or ''.
	 * @return array{id: int, outcome: string, message: string}
	 */
	private static function result( int $id, string $outcome, string $message ): array {
		return [
			'id'      => $id,
			'outcome' => $outcome,
			'message' => $message,
		];
	}

	/**
	 * The HTTP status for a refusal code.
	 *
	 * @since 2.5.0
	 * @param string $code A ProposalApplier code.
	 * @return int
	 */
	private static function status_for( string $code ): int {
		return match ( $code ) {
			ProposalApplier::CODE_NOT_FOUND                                       => 404,
			ProposalApplier::CODE_REFUSED,
			ProposalApplier::CODE_PUBLISHING_OFF,
			ProposalApplier::CODE_FORBIDDEN                                       => 403,
			ProposalApplier::CODE_NOT_WAITING,
			ProposalApplier::CODE_RUN_ENDED,
			ProposalApplier::CODE_STALE,
			ProposalApplier::CODE_ALREADY_TAKEN,
			ProposalApplier::CODE_NOT_APPLIED,
			ProposalApplier::CODE_CANNOT_UNDO,
			ProposalApplier::CODE_DATE_PASSED                                     => 409,
			default                                                               => 422,
		};
	}
}
