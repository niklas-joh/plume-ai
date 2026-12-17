<?php
/**
 * REST routes of the weekly briefing switch on the Activity screen.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Skills;

use Plume\Core\RestApi;
use Plume\Modules\Concerns\BuildsRestErrorResponse;
use Plume\Runs\Inbox;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the switch, turns it on or off, and starts one briefing now.
 *
 * Only a person who manages the site may use these routes, because the switch is site wide and its runs
 * act as the person who turned it on.
 *
 * @since NEXT_VERSION
 */
final class WeeklyBriefingRestController {

	use BuildsRestErrorResponse;

	/**
	 * Register the routes.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_routes(): void {
		\register_rest_route(
			RestApi::API_NAMESPACE,
			'/weekly-briefing',
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ self::class, 'show' ],
					'permission_callback' => [ self::class, 'check_permission' ],
				],
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ self::class, 'update' ],
					'permission_callback' => [ self::class, 'check_permission' ],
					'args'                => [
						'enabled' => [
							'type'     => 'boolean',
							'required' => true,
						],
					],
				],
			]
		);
		\register_rest_route(
			RestApi::API_NAMESPACE,
			'/weekly-briefing/run',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ self::class, 'run' ],
				'permission_callback' => [ self::class, 'check_permission' ],
			]
		);
	}

	/**
	 * Whether the current user may use the routes.
	 *
	 * @since NEXT_VERSION
	 * @return true|\WP_Error
	 */
	public static function check_permission(): bool|\WP_Error {
		if ( Inbox::enabled() && \current_user_can( 'manage_options' ) ) {
			return true;
		}

		return new \WP_Error(
			'rest_forbidden',
			\__( 'You are not allowed to change the weekly briefing.', 'plume' ),
			[ 'status' => \rest_authorization_required_code() ]
		);
	}

	/**
	 * The state the panel shows.
	 *
	 * @since NEXT_VERSION
	 * @return WP_REST_Response
	 */
	public static function show(): WP_REST_Response {
		return new WP_REST_Response( ( new WeeklyBriefingSchedule() )->state(), 200 );
	}

	/**
	 * Switch the briefing on or off.
	 *
	 * Switching on asks the real question, whether the text would be written on an AI key of the site's own, a
	 * provider connected in WordPress or Plume's included service, which can cost one round trip to that provider. It is a person's own
	 * action, so that is fine here, and not on the page load.
	 *
	 * @since NEXT_VERSION
	 * @param WP_REST_Request $request Request with `enabled`.
	 * @return WP_REST_Response
	 */
	public static function update( WP_REST_Request $request ): WP_REST_Response {
		$schedule = new WeeklyBriefingSchedule();

		if ( true !== $request->get_param( 'enabled' ) ) {
			$schedule->disable();
			return new WP_REST_Response( $schedule->state(), 200 );
		}

		$route = ( new WeeklyBriefing() )->resolve();
		if ( null === $route['provider'] ) {
			// Nothing runs when the switch is refused, so the sentence must not say a week was skipped.
			$message = WeeklyBriefing::lane_unavailable_message() === $route['skip'] ? WeeklyBriefing::lane_off_message() : $route['skip'];
			return self::error_response( $message, 'weekly_briefing_no_provider', 422 );
		}

		$enabled = $schedule->enable( \get_current_user_id() );
		if ( $enabled instanceof \WP_Error ) {
			return self::error_response( $enabled->get_error_message(), $enabled->get_error_code(), 503 );
		}

		return new WP_REST_Response( $schedule->state(), 200 );
	}

	/**
	 * Start one briefing now.
	 *
	 * @since NEXT_VERSION
	 * @return WP_REST_Response
	 */
	public static function run(): WP_REST_Response {
		$schedule = new WeeklyBriefingSchedule();
		$started  = $schedule->run_now( \get_current_user_id() );
		if ( $started instanceof \WP_Error ) {
			$busy = in_array( $started->get_error_code(), [ 'weekly_briefing_busy', 'weekly_briefing_off' ], true );
			return self::error_response( $started->get_error_message(), $started->get_error_code(), $busy ? 409 : 503 );
		}

		return new WP_REST_Response( $schedule->state(), 202 );
	}
}
