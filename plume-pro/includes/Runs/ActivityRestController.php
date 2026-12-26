<?php
/**
 * REST routes of the Activity tabs Upcoming, Running now and History.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\Runs;

use Plume\Pro\Skills\PlanMyWeekControls;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lists background runs for the Activity screen, stops one and works the weekly plan's buttons.
 *
 * The run routes use the inbox's permission check: the inbox switched on and `edit_posts`. The weekly
 * plan's route also asks for `manage_options`, as the Plan my week tab does. A person sees
 * the runs that act as them, and a user who manages the site sees every run. A run someone may not see
 * answers 404, as if it did not exist, because run ids can be counted.
 *
 * Stopping needs only that: `edit_posts`, and being the run's owner or managing the site, both checked on
 * the current user when the request arrives. It does not need the capability of the skill that is running.
 * Stopping only reduces activity, and an administrator must be able to stop a runaway run of a skill they
 * could not start themselves. A step that is already running may still finish and add proposals, which the
 * applier refuses for a cancelled run.
 *
 * @since 2.5.0
 */
final class ActivityRestController {

	/**
	 * Most runs one page holds.
	 *
	 * @since 2.5.0
	 * @var int
	 */
	public const MAX_PER_PAGE = 20;

	/**
	 * The three tabs this route serves.
	 *
	 * @since 2.5.0
	 * @var string[]
	 */
	public const VIEWS = [ 'upcoming', 'running', 'history' ];

	/**
	 * Register the routes.
	 *
	 * @since 2.5.0
	 * @return void
	 */
	public static function register_routes(): void {
		\register_rest_route(
			InboxRestController::API_NAMESPACE,
			'/activity/runs',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ self::class, 'index' ],
				'permission_callback' => [ InboxRestController::class, 'check_permission' ],
				'args'                => [
					'view'     => [
						'type'     => 'string',
						'enum'     => self::VIEWS,
						'required' => true,
					],
					'page'     => [
						'type'    => 'integer',
						'default' => 1,
						'minimum' => 1,
					],
					'per_page' => [
						'type'    => 'integer',
						'default' => self::MAX_PER_PAGE,
						'minimum' => 1,
						'maximum' => self::MAX_PER_PAGE,
					],
				],
			]
		);

		\register_rest_route(
			InboxRestController::API_NAMESPACE,
			'/activity/schedule',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ self::class, 'schedule' ],
				'permission_callback' => [ self::class, 'check_schedule_permission' ],
				'args'                => [
					'action' => [
						'type'     => 'string',
						'enum'     => PlanMyWeekControls::ACTIONS,
						'required' => true,
					],
				],
			]
		);

		\register_rest_route(
			InboxRestController::API_NAMESPACE,
			'/activity/runs/(?P<id>\d+)/stop',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ self::class, 'stop' ],
				'permission_callback' => [ InboxRestController::class, 'check_permission' ],
			]
		);
	}

	/**
	 * Whether the person may work the weekly plan.
	 *
	 * @since NEXT_VERSION
	 * @return true|WP_Error
	 */
	public static function check_schedule_permission(): bool|WP_Error {
		$allowed = InboxRestController::check_permission();
		if ( true !== $allowed ) {
			return $allowed;
		}
		if ( ! \current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'rest_forbidden', \__( 'You are not allowed to change the weekly plan.', 'plume-pro' ), [ 'status' => \rest_authorization_required_code() ] );
		}
		return true;
	}

	/**
	 * POST /activity/schedule: one button of the weekly plan.
	 *
	 * @since NEXT_VERSION
	 * @param WP_REST_Request $request Request with `action`, one of PlanMyWeekControls::ACTIONS.
	 * @return WP_REST_Response|WP_Error `{ schedule }`, the plan as it now stands.
	 */
	public static function schedule( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$user  = \get_current_user_id();
		$error = PlanMyWeekControls::perform( (string) $request->get_param( 'action' ), $user );
		if ( null !== $error ) {
			return $error;
		}

		return new WP_REST_Response( [ 'schedule' => PlanMyWeekControls::overview( $user ) ] );
	}

	/**
	 * GET /activity/runs.
	 *
	 * Read only: unlike the inbox list it does not expire proposals, so a count of proposals here can lag
	 * the expiry by up to a day.
	 *
	 * @since 2.5.0
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response `{ view, items, total, totalPages, queueAvailable, schedule }`, the last on Upcoming only.
	 */
	public static function index( WP_REST_Request $request ): WP_REST_Response {
		$user     = \get_current_user_id();
		$view     = (string) $request->get_param( 'view' );
		$page     = (int) $request->get_param( 'page' );
		$per_page = (int) $request->get_param( 'per_page' );
		$store    = new RunStore();
		$found    = $store->runs_for_activity( $view, Inbox::owner_filter( $user ), $page, $per_page );
		$rows     = $found['items'];
		$ids      = array_column( $rows, 'id' );

		$history = 'history' === $view;
		$tallies = $history ? $store->proposal_tallies( $ids ) : [];
		$applied = [];
		foreach ( $history ? $store->applied_proposals( $ids ) : [] as $proposal ) {
			$applied[ $proposal['run_id'] ][] = $proposal;
		}

		// One query for the names of the other people whose runs an administrator sees, not one a row.
		$others = array_values( array_diff( array_unique( array_column( $rows, 'user_id' ) ), [ $user ] ) );
		if ( array() !== $others ) {
			\cache_users( $others );
		}

		$presenter = new RunPresenter();
		$items     = [];
		foreach ( $rows as $row ) {
			$items[] = $presenter->present(
				$row,
				$view,
				$user,
				$tallies[ $row['id'] ] ?? [
					'counts' => [],
					'codes'  => [],
				],
				$applied[ $row['id'] ] ?? [],
				Inbox::can_see_run( $row, $user )
			);
		}
		if ( 'upcoming' === $view ) {
			// The table keeps no run time, so the page is ordered by it here. A run with no known time goes last.
			usort(
				$items,
				static function ( array $a, array $b ): int {
					$a_blank = '' === $a['nextRunAt'];
					$b_blank = '' === $b['nextRunAt'];
					if ( $a_blank || $b_blank ) {
						return (int) $a_blank <=> (int) $b_blank;
					}
					return strcmp( $a['nextRunAt'], $b['nextRunAt'] );
				}
			);
		}

		return new WP_REST_Response(
			[
				'view'           => $view,
				'items'          => $items,
				'total'          => $found['total'],
				'totalPages'     => (int) ceil( $found['total'] / max( 1, $per_page ) ),
				'queueAvailable' => RunPresenter::queue_available(),
				'schedule'       => 'upcoming' === $view ? PlanMyWeekControls::overview( $user ) : null,
			]
		);
	}

	/**
	 * POST /activity/runs/{id}/stop: stop a run that is queued or running.
	 *
	 * 404 for a run that does not exist or that the person may not see, with the same answer for both.
	 * 409 for a run that has ended, including a paused one, which stopping would wrongly turn into cancelled.
	 *
	 * @since 2.5.0
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error `{ stopped, id }`.
	 */
	public static function stop( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id  = (int) $request->get_param( 'id' );
		$run = ( new RunStore() )->get( $id );
		if ( null === $run || ! Inbox::can_see_run( $run, \get_current_user_id() ) ) {
			return new WP_Error( 'plume_run_not_found', \__( 'That run does not exist.', 'plume-pro' ), [ 'status' => 404 ] );
		}

		// Checked first because cancel() would also end a paused run, and a paused run is over for good.
		if ( \in_array( $run['status'], RunStore::RUN_ENDED, true ) || ! ( new RunEngine() )->cancel( $id ) ) {
			return new WP_Error( 'plume_run_ended', \__( 'This run has already finished.', 'plume-pro' ), [ 'status' => 409 ] );
		}

		return new WP_REST_Response(
			[
				'stopped' => true,
				'id'      => $id,
			]
		);
	}
}
