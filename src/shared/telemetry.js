import apiFetch from '@wordpress/api-fetch';
import { DEFAULT_WEBSITE_URL } from './constants';

/**
 * Helpers for opt-in usage events and UTM-tagged website links.
 *
 * Client events are only ever posted to the site's own REST API
 * (`/plume/v1/telemetry/event`). The server queues them only when the site
 * owner has opted in, and sends them later from WP-Cron, so a click never
 * waits on, or talks to, an outside service.
 *
 * @example
 * import { withUtm, recordUpgradeClick } from '../shared/telemetry';
 *
 * <a
 *     href={ withUtm( `${ websiteUrl }/pricing`, 'chat', 'out_of_credits' ) }
 *     onClick={ () => recordUpgradeClick( 'out_of_credits', 'chat' ) }
 * >
 *     Get more credits
 * </a>
 */

const UTM_KEYS = [ 'utm_source', 'utm_medium', 'utm_content' ];

/**
 * Add `utm_source=plugin`, `utm_medium` and (optionally) `utm_content` to a
 * link to the Plume website. Links to any other host are returned unchanged.
 *
 * Existing UTM values are replaced; other query parameters are kept.
 *
 * @param {string} url       Link URL.
 * @param {string} medium    Placement, for example `'dashboard'`.
 * @param {string} [content] Optional link identifier within the placement.
 * @return {string} Tagged URL, or `url` unchanged.
 */
export function withUtm( url, medium, content = '' ) {
	let parsed;
	try {
		parsed = new URL( url );
	} catch {
		return url;
	}
	const siteHost = new URL( DEFAULT_WEBSITE_URL ).hostname;
	if ( parsed.hostname.toLowerCase() !== siteHost ) {
		return url;
	}
	UTM_KEYS.forEach( ( key ) => parsed.searchParams.delete( key ) );
	parsed.searchParams.set( 'utm_source', 'plugin' );
	parsed.searchParams.set( 'utm_medium', medium );
	if ( content ) {
		parsed.searchParams.set( 'utm_content', content );
	}
	return parsed.toString();
}

/**
 * Post a client-originated usage event to the site's REST API.
 *
 * Fire and forget: `keepalive` lets the request finish when the click also
 * navigates away, and every failure is swallowed.
 *
 * @param {string} event   `'onboarding_step'`, `'upgrade_click'` or `'next_step_click'`.
 * @param {Object} [props] Event properties (see the event allowlist).
 * @return {void}
 */
export function recordClientEvent( event, props = {} ) {
	try {
		const request = apiFetch( {
			path: '/plume/v1/telemetry/event',
			method: 'POST',
			data: { event, props },
			keepalive: true,
		} );
		if ( request && typeof request.catch === 'function' ) {
			request.catch( () => {} );
		}
	} catch {
		// Usage events must never break the screen.
	}
}

/**
 * Record a click on an upgrade or pricing link.
 *
 * @param {string} placement `'onboarding'`, `'dashboard_banner'`, `'out_of_credits'`,
 *                           `'upgrade_page'`, `'low_credits'`, `'chat_pages'`,
 *                           `'chat_contact'` or `'seo_site_check'`.
 * @param {string} screen    Screen the link is on, for example `'chat'`.
 * @param {string} [plan]    Plan the link leads to (default `'pricing'`).
 * @return {void}
 */
export function recordUpgradeClick( placement, screen, plan = 'pricing' ) {
	recordClientEvent( 'upgrade_click', { placement, screen, plan } );
}

/**
 * Record that a suggested change to an Elementor page was opened in Elementor.
 *
 * @return {void}
 */
export function recordOpenedInElementor() {
	recordClientEvent( 'page_change', { outcome: 'opened' } );
}

/**
 * Steps a `next_step_click` may report. Mirrors the `step` enum of
 * `EventSchema::SPEC['next_step_click']` (and plume-proxy/src/event-schema.json).
 */
export const NEXT_STEP = Object.freeze( {
	OPEN_EDITOR: 'open_editor',
	SEO: 'seo',
	SEO_LIST: 'seo_list',
	IMAGES: 'images',
	GENERATOR: 'generator',
	CHAT: 'chat',
	SETTINGS: 'settings',
	DASHBOARD: 'dashboard',
	GENERIC: 'generic',
} );

/**
 * What led to a `next_step_click`. Mirrors the `trigger` enum of
 * `EventSchema::SPEC['next_step_click']` (and plume-proxy/src/event-schema.json).
 */
export const NEXT_STEP_TRIGGER = Object.freeze( {
	SEO_APPLIED: 'seo_applied',
	POST_CREATED: 'post_created',
	POST_UPDATED: 'post_updated',
	BRIEFING: 'briefing',
	FIRST_RESULT: 'first_result',
	COMMAND: 'command',
	CHAT_STARTER: 'chat_starter',
	POST_READ: 'post_read',
	CHAT_REPLY: 'chat_reply',
} );

/**
 * Record a click on a suggested next step, a content summary link or a Plume
 * command. Only fixed labels are sent, never post IDs, titles or URLs.
 *
 * @param {string} surface Screen the click happened on (see shared/surfaces.js).
 * @param {string} step    One of NEXT_STEP.
 * @param {string} trigger One of NEXT_STEP_TRIGGER.
 * @return {void}
 *
 * @example
 * recordNextStepClick( SURFACE_ADMIN_CHAT, NEXT_STEP.SEO, NEXT_STEP_TRIGGER.SEO_APPLIED );
 */
export function recordNextStepClick( surface, step, trigger ) {
	recordClientEvent( 'next_step_click', { surface, step, trigger } );
}
