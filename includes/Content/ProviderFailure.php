<?php
/**
 * How a failed provider call is described to a person.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Content;

use Plume\Providers\HttpTimeout;
use Plume\Providers\ProviderException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Turns a failed provider call into a message, an error code and an HTTP status.
 *
 * Shared by the SEO and Images screens and by background drafting, so the same failure has the
 * same code and status in each.
 *
 * @since 2.5.0
 */
final class ProviderFailure {

	/**
	 * Background lane codes that mean an allowance or a limit is used up.
	 *
	 * @since 2.5.0
	 * @var string[]
	 */
	private const BACKGROUND_LIMIT_CODES = [ 'background_budget_exhausted', 'background_run_limit', 'background_runs_limit', 'background_jobs_limit', 'background_unbilled_limit' ];

	/**
	 * Describe a failure for the person: timeout, credit exhaustion, background-lane refusal,
	 * and any other provider error.
	 *
	 * @since 2.5.0
	 * @since NEXT_VERSION 'connection_not_chosen' keeps its code, as a 422.
	 * @param \Throwable $e What went wrong.
	 * @return array{0: string, 1: string, 2: int} Message, error code and HTTP status.
	 */
	public static function describe( \Throwable $e ): array {
		if ( $e instanceof ProviderException ) {
			if ( HttpTimeout::ERROR_CODE === $e->get_error_code() ) {
				return [ HttpTimeout::message(), HttpTimeout::ERROR_CODE, 502 ];
			}

			$message = '' !== $e->getMessage() ? $e->getMessage() : __( 'Provider error. Please try again later.', 'plume' );
			if ( 'rate_limit_exceeded' === $e->get_error_code() ) {
				return [ $message, 'rate_limit_exceeded', 429 ];
			}
			// Both are for the site to put right, so trying again changes nothing.
			if ( in_array( $e->get_error_code(), [ 'provider_key_missing', 'connection_not_chosen' ], true ) ) {
				return [ $message, $e->get_error_code(), 422 ];
			}
			// The Worker's background lane refused the call. Its code is kept so a run can word it.
			// An allowance that is used up is a 429, anything else a 503: the lane is not available.
			if ( 0 === strpos( (string) $e->get_error_code(), 'background_' ) ) {
				$code = (string) $e->get_error_code();
				return [ $message, $code, in_array( $code, self::BACKGROUND_LIMIT_CODES, true ) ? 429 : 503 ];
			}

			return [ $message, 'provider_error', 502 ];
		}

		return [ __( 'An unexpected error occurred. Please try again later.', 'plume' ), 'unexpected_error', 500 ];
	}
}
