import { dateI18n, getSettings } from '@wordpress/date';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Detects whether an apiFetch rejection represents credit exhaustion.
 *
 * The Worker returns HTTP 429 on exhaustion; `ProxyClient::chat()` converts
 * this into `WP_Error( 'rate_limit_exceeded', ... )` PHP-side. Either signal
 * — `error.status` (HTTP code) or `error.code` (REST error code) — surviving
 * to this point in the REST envelope identifies the out-of-credits case, so
 * both are checked rather than relying on a single transport detail that
 * may vary between REST handlers. A 429 from a provider connected in WordPress
 * carries a `prompt_` code: that is the provider's own limit, not Plume credits.
 *
 * @param {{status?: number, code?: string}|Error|null|undefined} error apiFetch rejection value.
 * @return {boolean} True when the error represents credit exhaustion.
 */
export function isOutOfCreditsError( error ) {
	if ( ! error ) {
		return false;
	}
	return (
		error.code === 'rate_limit_exceeded' ||
		( error.status === 429 &&
			! String( error.code ?? '' ).startsWith( 'prompt_' ) )
	);
}

/**
 * The credit status localised for the current screen.
 *
 * The shape is `{ percent_used, is_low, reset_at }` (snake_case, because the
 * same object comes back as `credit_status` in the chat and generate REST
 * responses, so one reader serves both). `null` means the site has no credit
 * limit: show nothing.
 *
 * @return {{percent_used: number, is_low: boolean, reset_at: string}|null} Status, or null.
 */
export function getCreditStatus() {
	return window.plumeData?.creditStatus ?? null;
}

/**
 * The "Credits reset on …" sentence, in the site's locale and timezone.
 *
 * Mirrors `UsageTracker::format_reset_sentence()` in PHP (same rule, same
 * msgids), so PHP- and JS-rendered screens print the same sentence. The time
 * is added only when the reset is not at local midnight (site not on UTC),
 * because a site west of UTC would otherwise read "30 November" and still be
 * blocked that morning.
 *
 * @param {string} resetAt ISO 8601 UTC reset moment, e.g. `2026-12-01T00:00:00Z`.
 * @return {string} Translated sentence, or `''` when `resetAt` is empty.
 */
export function formatCreditsReset( resetAt ) {
	if ( ! resetAt ) {
		return '';
	}
	const date = dateI18n(
		/* translators: PHP date format for the day credits reset, e.g. "1 December". See https://www.php.net/manual/datetime.format.php */
		__( 'j F', 'plume' ),
		resetAt
	);
	if ( dateI18n( 'H:i', resetAt ) === '00:00' ) {
		return sprintf(
			/* translators: %s: date the monthly credits reset, e.g. "1 December". */
			__( 'Credits reset on %s.', 'plume' ),
			date
		);
	}
	return sprintf(
		/* translators: 1: date the monthly credits reset, e.g. "30 November"; 2: local time, e.g. "4:00 pm". */
		__( 'Credits reset on %1$s at %2$s.', 'plume' ),
		date,
		dateI18n( getSettings().formats.time, resetAt )
	);
}

/**
 * Credit status held in component state and refreshed from REST responses.
 *
 * Starts from the localised status and follows the `credit_status` field of
 * later chat or generate responses. The state lives in the component, so the
 * editor sidebar's MiniChat (which remounts when the sidebar is closed and
 * reopened) starts again from the page-load status; the next reply corrects it.
 *
 * @param {Object|null} [initial] Starting status; defaults to the localised one.
 * @return {{creditStatus: Object|null, updateFrom: Function, clear: Function}}
 *         `updateFrom( res )` takes a REST response and only updates when it carries
 *         `credit_status` (older responses leave the state alone); `clear()` hides the
 *         hint, for example after an out-of-credits error shows the louder notice.
 *
 * @example
 * const { creditStatus, updateFrom, clear } = useCreditStatus();
 * // After a reply: updateFrom( res ); after a 429: clear();
 * <LowCreditsHint status={ creditStatus } screen="chat" />
 */
export function useCreditStatus( initial = getCreditStatus() ) {
	const [ creditStatus, setCreditStatus ] = useState( initial );

	function updateFrom( res ) {
		if ( res && typeof res === 'object' && 'credit_status' in res ) {
			setCreditStatus( res.credit_status ?? null );
		}
	}

	function clear() {
		setCreditStatus( null );
	}

	return { creditStatus, updateFrom, clear };
}
