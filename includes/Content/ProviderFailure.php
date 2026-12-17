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
 * Shared by the calendar ideas route and the weekly briefing skill, so a background run does not
 * depend on a REST controller for the same mapping.
 *
 * @since NEXT_VERSION
 */
final class ProviderFailure {

	/**
	 * Background lane codes that mean an allowance or a limit is used up.
	 *
	 * @since NEXT_VERSION
	 * @var string[]
	 */
	private const BACKGROUND_LIMIT_CODES = [ 'background_budget_exhausted', 'background_run_limit', 'background_runs_limit' ];

	/**
	 * Describe a failure for the person: timeout, credit exhaustion, background-lane refusal,
	 * and any other provider error.
	 *
	 * @since NEXT_VERSION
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
			if ( 'provider_key_missing' === $e->get_error_code() ) {
				return [ $message, 'provider_key_missing', 422 ];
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
