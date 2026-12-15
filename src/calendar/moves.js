/**
 * Pure rules for moving posts on the calendar.
 *
 * Nothing here reads the clock, the DOM or the network: the caller passes the
 * current time and the server's lead time, so every rule can be tested alone.
 * Dates are site-local civil strings (`YYYY-MM-DDTHH:mm:ss`), never converted.
 */
import { DEFAULT_WRITE_TIME, isAheadEnough, isUndatedDraft } from './dateMath';

/** Statuses that can be moved: a published post is already out. */
const MOVABLE = [ 'future', 'draft' ];

/**
 * Whether the screen may offer move controls at all.
 *
 * Fails closed: without a finite lead time from the server the five minute rule
 * cannot be applied, so nothing is offered rather than guessing.
 *
 * @param {?Object} calendar `window.plumeData.calendar`.
 * @return {boolean} True only when the server allowed moving and gave the lead time.
 */
export const canMovePosts = ( calendar ) =>
	true === calendar?.canMove && Number.isFinite( calendar?.minLeadMinutes );

/**
 * Whether a post can be dragged or given a new date from the calendar.
 *
 * @param {Object} post REST post.
 * @return {boolean} True for a scheduled post or a draft.
 */
export const isMovable = ( post ) => MOVABLE.includes( post.status );

/**
 * The date and time a post gets when it is dropped on a day.
 *
 * A dated post keeps its time of day. An undated draft has none, so it gets the
 * same 09:00 as "Write a post".
 *
 * @param {Object} post   REST post.
 * @param {string} dayIso Target day, `YYYY-MM-DD`.
 * @return {string} `YYYY-MM-DDTHH:mm:ss`.
 */
export function targetDateTime( post, dayIso ) {
	const time = isUndatedDraft( post )
		? `${ DEFAULT_WRITE_TIME }:00`
		: post.date.slice( 11, 19 );
	return `${ dayIso }T${ time }`;
}

/**
 * Whether dropping a post on a day is allowed.
 *
 * A scheduled post must stay at least `leadMinutes` ahead, so past days and
 * already passed times today are refused. A draft only gets a date, so it may
 * go on any day. Dropping on the day it already sits on does nothing.
 *
 * @param {Object} post        REST post.
 * @param {string} dayIso      Target day.
 * @param {number} nowMs       Current time in milliseconds.
 * @param {number} leadMinutes Minimum minutes ahead for a scheduled post.
 * @return {boolean} True when the drop should move the post.
 */
export function canDropOn( post, dayIso, nowMs, leadMinutes ) {
	if ( ! isMovable( post ) ) {
		return false;
	}
	if ( ! isUndatedDraft( post ) && post.date.slice( 0, 10 ) === dayIso ) {
		return false;
	}
	if ( 'future' === post.status ) {
		return isAheadEnough(
			targetDateTime( post, dayIso ),
			nowMs,
			leadMinutes
		);
	}
	return true;
}

/**
 * The REST body for each action the popover and the drag offer.
 *
 * - `reschedule`: a scheduled post gets a new time.
 * - `schedule`: a draft is scheduled for a time.
 * - `saveDate`: a draft gets a date and stays a draft.
 * - `toDraft`: a scheduled post goes back to drafts. Core keeps its date.
 * - `publishNow`: `date: null` lets the server's clock decide, so a wrong browser
 *   clock can neither schedule it nor back-date it.
 *
 * @param {string} action One of the names above.
 * @param {string} local  Site-local date and time, for the actions that need one.
 * @return {Object} Body for `POST /wp/v2/posts/{id}`.
 */
export function buildPatch( action, local ) {
	switch ( action ) {
		case 'reschedule':
		case 'saveDate':
			return { date: local };
		case 'schedule':
			return { status: 'future', date: local };
		case 'toDraft':
			return { status: 'draft' };
		case 'publishNow':
			return { status: 'publish', date: null };
		default:
			throw new Error( `Unknown calendar action: ${ action }` );
	}
}

/**
 * What to remember so a move can be undone.
 *
 * @param {Object} before The post as it was on screen.
 * @param {Object} after  The post as the server returned it.
 * @return {{id: number, status: string, date: ?string, statusAfter: string, modifiedAfter: string}} Undo record.
 */
export const undoRecord = ( before, after ) => ( {
	id: before.id,
	status: before.status,
	// An undated draft had no date of its own, so undoing clears the date again.
	date: isUndatedDraft( before ) ? null : before.date,
	statusAfter: after.status,
	modifiedAfter: after.modified,
} );

/**
 * The REST body that puts a post back as the record says.
 *
 * @param {Object} record Result of undoRecord().
 * @return {Object} Body for `POST /wp/v2/posts/{id}`.
 */
export function undoPatch( record ) {
	const patch = { date: record.date };
	if ( record.status !== record.statusAfter ) {
		patch.status = record.status;
	}
	return patch;
}

/**
 * Whether an undo would put a post back to a scheduled time that has now passed.
 *
 * @param {Object} record      Result of undoRecord().
 * @param {number} nowMs       Current time in milliseconds.
 * @param {number} leadMinutes Minimum minutes ahead for a scheduled post.
 * @return {boolean} True when the undo must be refused.
 */
export const undoTooLate = ( record, nowMs, leadMinutes ) =>
	'future' === record.status &&
	! isAheadEnough( record.date, nowMs, leadMinutes );

/**
 * Props for a draggable post element: `draggable`, `onDragStart`, `onDragEnd`.
 *
 * Returns all three as `undefined` when `enabled` is false, so the caller
 * can spread or assign them without branching.
 *
 * @param {Object}  post    REST post.
 * @param {?Object} moves   Move controls (`{ onDragStart, onDragEnd }`), or null.
 * @param {boolean} enabled Whether dragging is offered for this element.
 * @return {{draggable: (true|undefined), onDragStart: (Function|undefined), onDragEnd: (Function|undefined)}} Drag props.
 */
export function getDragProps( post, moves, enabled ) {
	if ( ! enabled || ! moves ) {
		return {
			draggable: undefined,
			onDragStart: undefined,
			onDragEnd: undefined,
		};
	}
	return {
		draggable: true,
		onDragStart: ( event ) => moves.onDragStart( event, post ),
		onDragEnd: moves.onDragEnd,
	};
}
