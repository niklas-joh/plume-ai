<?php
/**
 * REST routes that support streamed runs: Stop and the streaming verdict.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Rest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Core\RestApi;

/**
 * Routes:
 *   POST /plume/v1/runs/{run_id}/stop      — stop a run the caller owns
 *   POST /plume/v1/streaming-capability    — record the browser's streaming verdict
 *
 * @since NEXT_VERSION
 */
class StreamingRestController {

	/**
	 * Lower-case UUID v4, as wp_generate_uuid4() returns it.
	 *
	 * @since NEXT_VERSION
	 */
	public const RUN_ID_PATTERN = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

	/**
	 * Register both routes.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			RestApi::API_NAMESPACE,
			'/runs/(?P<run_id>' . self::RUN_ID_PATTERN . ')/stop',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'stop_run' ],
				'permission_callback' => [ $this, 'check_permission' ],
				'args'                => [
					'run_id' => [
						'type'              => 'string',
						'required'          => true,
						'pattern'           => '^' . self::RUN_ID_PATTERN . '$',
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_key',
					],
				],
			]
		);

		register_rest_route(
			RestApi::API_NAMESPACE,
			'/streaming-capability',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'record_capability' ],
				'permission_callback' => [ $this, 'check_permission' ],
				'args'                => [
					'verdict' => [
						'type'              => 'string',
						'required'          => true,
						'enum'              => StreamingCapability::VERDICTS,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_key',
					],
				],
			]
		);
	}

	/**
	 * Logged-in users who can edit posts; Stop additionally checks the run's owner.
	 *
	 * @since NEXT_VERSION
	 * @return bool|\WP_Error
	 */
	public function check_permission(): bool|\WP_Error {
		if ( ! \is_user_logged_in() || ! \current_user_can( 'edit_posts' ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'Insufficient permissions.', 'plume' ),
				[ 'status' => \rest_authorization_required_code() ]
			);
		}
		return true;
	}

	/**
	 * Ask a running turn to stop.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Request with the `run_id` route parameter.
	 * @return \WP_REST_Response 200 `{ stopped: true }`; 403 for another user's run;
	 *                           404 for an unknown, expired or finished run.
	 */
	public function stop_run( \WP_REST_Request $request ): \WP_REST_Response {
		$run_id = (string) $request->get_param( 'run_id' );
		$result = RunControl::request_stop( $run_id, \get_current_user_id() );

		if ( RunControl::FORBIDDEN === $result ) {
			return new \WP_REST_Response(
				[
					'code'    => 'rest_forbidden',
					'message' => __( 'Forbidden.', 'plume' ),
				],
				403
			);
		}
		if ( RunControl::NOT_FOUND === $result ) {
			return new \WP_REST_Response(
				[
					'code'    => 'run_not_found',
					'message' => __( 'This reply has already finished.', 'plume' ),
				],
				404
			);
		}
		return new \WP_REST_Response( [ 'stopped' => true ], 200 );
	}

	/**
	 * Store one conclusive streaming verdict.
	 *
	 * @since NEXT_VERSION
	 * @param \WP_REST_Request $request Request with `verdict`.
	 * @return \WP_REST_Response 200 with the client view (see StreamingCapability::for_client()).
	 */
	public function record_capability( \WP_REST_Request $request ): \WP_REST_Response {
		StreamingCapability::record( (string) $request->get_param( 'verdict' ) );
		return new \WP_REST_Response( StreamingCapability::for_client(), 200 );
	}
}
