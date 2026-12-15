import {
	NEXT_STEP,
	NEXT_STEP_TRIGGER,
	recordNextStepClick,
} from '../../shared/telemetry';
import { SURFACE_ADMIN_DASHBOARD } from '../../shared/surfaces';

const VALID_STEPS = new Set( Object.values( NEXT_STEP ) );

/**
 * Whether a link may be rendered. Server data is trusted today; this guards a
 * later feed of actions. Script and data URLs and scheme relative forms (`//host`,
 * `/\host`, and the same with a tab or newline, which browsers strip) are dropped.
 * The host is not checked.
 *
 * @param {string|undefined} url Value of an action `url`.
 * @return {boolean} True when the link is safe to render.
 *
 * @example
 * isSafeHref( '/wp-admin/admin.php?page=plume-seo' ); // true
 * isSafeHref( '//evil.test' ); // false
 */
export function isSafeHref( url ) {
	return (
		typeof url === 'string' && /^(https?:\/\/|\/(?![/\\\s]))/i.test( url )
	);
}

/**
 * Record a click on a home screen link.
 *
 * Uses the existing `briefing` trigger: a new trigger value would be a Worker
 * schema change, and clicks from here cannot yet be told from briefing clicks.
 * An unknown step is sent as `generic`.
 *
 * @param {string} step One of NEXT_STEP, or anything else for `generic`.
 * @return {void}
 */
export function recordHomeClick( step ) {
	recordNextStepClick(
		SURFACE_ADMIN_DASHBOARD,
		VALID_STEPS.has( step ) ? step : NEXT_STEP.GENERIC,
		NEXT_STEP_TRIGGER.BRIEFING
	);
}
