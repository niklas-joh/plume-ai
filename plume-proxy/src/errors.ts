/**
 * The one shape of a refusal from the chat routes (`/v1/chat`,
 * `/v1/chat/background` and the background job poll), from `/v1/images` and from
 * `/v1/images/background`:
 * `{ error, code, ...details }`.
 *
 * The plugin reads `code` (or the status) and words the message itself, so
 * `error` is only a fallback. The list is written to
 * `test/contract/error-codes.json`, which the plugin is tested against. A code
 * may be added, never renamed: released plugins match on them.
 *
 * @since NEXT_VERSION
 */

import { jsonResponse } from './http';

/** Every code such a refusal can carry. @since NEXT_VERSION */
export const ERROR_CODES = [
	'unauthorised',
	'invalid_content_length',
	'request_too_large',
	'unknown_provider',
	'direct_key_only',
	'plugin_update_required',
	'invalid_feature',
	'model_unavailable',
	'rate_limit_exceeded',
	'requests_busy',
	'unsupported_content',
	'empty_answer_limit',
	'empty_answer',
	'region_unsupported',
	'provider_unavailable',
	'internal_error',
	'background_run_required',
	'background_feature_unsupported',
	'background_bad_request',
	'background_unavailable',
	'background_budget_exhausted',
	'background_run_limit',
	'background_runs_limit',
	'background_busy',
	'background_jobs_limit',
	'background_unbilled_limit',
	'background_batch_unavailable',
	'background_job_not_found',
	'invalid_picture_request',
	'picture_refused',
	'picture_daily_limit',
	'pictures_off',
	'invalid_cutout_request',
	'cutouts_off',
	'cutout_limit_site',
	'cutout_limit_day',
	'cutout_limit_month',
	'cutout_paused',
	'cutout_failed',
] as const;

/** One of the codes above. @since NEXT_VERSION */
export type ErrorCode = ( typeof ERROR_CODES )[ number ];

/**
 * The background lane's own codes. The plugin keeps each of these as it is.
 *
 * @since NEXT_VERSION
 */
export type BackgroundCode = Extract< ErrorCode, `background_${ string }` >;

/**
 * Build the reply that refuses a chat or picture request.
 *
 * @since NEXT_VERSION
 * @param {number}                  status  HTTP status code.
 * @param {ErrorCode}               code    What the plugin maps on.
 * @param {string}                  message Non-localised fallback text.
 * @param {Record<string, unknown>} details Further fields the code comes with.
 * @return {Response} JSON response.
 */
export function refusal(
	status: number,
	code: ErrorCode,
	message: string,
	details: Record< string, unknown > & { error?: never; code?: never } = {}
): Response {
	return jsonResponse( { error: message, code, ...details }, status );
}
