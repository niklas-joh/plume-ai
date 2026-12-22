/**
 * Reads the starter that a "Write a post" link puts in the address.
 *
 * A link only chooses a starter and, for a Calendar day, a date. It never sends
 * anything and never supplies the brief, so opening a crafted address cannot
 * spend credits or put words in the person's mouth.
 */

import {
	readScheduleParam,
	SCHEDULE_PARAM,
} from '../../../shared/scheduleLink';
import { PROMPT_PARAM } from './promptFromUrl';

/** Query argument that names the starter. */
export const STARTER_PARAM = 'plume_starter';

/** The only starter a link may choose. */
export const WRITE_POST = 'write_post';

/**
 * Take the starter and its date out of the current address, once.
 *
 * With an accepted starter any `plume_prompt` is removed as well, so call this
 * before consumePromptFromUrl().
 *
 * @param {boolean} canDraft Whether the person may have a post drafted.
 * @return {?{date: string}} The accepted starter with its date (`YYYY-MM-DDTHH:mm`
 *                           or ''), or null when the address names none.
 *
 * @example
 * // admin.php?page=plume&plume_starter=write_post&schedule_at=2026-12-24T09:00
 * consumeStarterFromUrl( true ); // { date: '2026-12-24T09:00' }
 */
export function consumeStarterFromUrl( canDraft ) {
	try {
		const url = new URL( window.location.href );
		const asked = url.searchParams.get( STARTER_PARAM );
		const date = readScheduleParam( url.search );
		const accepted = canDraft && WRITE_POST === asked;

		if ( accepted ) {
			url.searchParams.delete( PROMPT_PARAM );
		}
		url.searchParams.delete( STARTER_PARAM );
		url.searchParams.delete( SCHEDULE_PARAM );
		window.history.replaceState( window.history.state, '', url.toString() );

		return accepted ? { date } : null;
	} catch {
		return null;
	}
}
