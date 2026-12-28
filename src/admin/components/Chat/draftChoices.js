/**
 * The ways a new post draft can be saved, and which one the main button offers.
 */
import { __, sprintf } from '@wordpress/i18n';
import { dateI18n, getSettings } from '@wordpress/date';

// ScheduleDate::MIN_LEAD_SECONDS on the server, which has the last word.
const MIN_LEAD = 5 * 60 * 1000;

/** The post status each way saves with. */
export const STATUSES = {
	draft: 'draft',
	publish: 'publish',
	review: 'pending',
	schedule: 'future',
};

const siteOffset = () =>
	( Number( getSettings().timezone?.offset ) || 0 ) * 3600000;

/**
 * Whether a date in the site's time is far enough ahead to schedule for.
 *
 * @param {string} [local] `YYYY-MM-DDTHH:mm` in the site's time zone.
 * @return {boolean} False for no date, or one that has passed.
 */
function isAhead( local ) {
	const at = Date.parse( `${ String( local ?? '' ).slice( 0, 16 ) }:00Z` );
	return at - siteOffset() > Date.now() + MIN_LEAD;
}

/**
 * The date a schedule picker starts on: the one asked for while it is still
 * ahead, else tomorrow morning.
 *
 * @param {string} [suggested] `YYYY-MM-DDTHH:mm` in the site's time zone.
 * @return {string} `YYYY-MM-DDTHH:mm:ss` in the site's time zone.
 */
export function pickerStart( suggested ) {
	if ( isAhead( suggested ) ) {
		return `${ suggested.slice( 0, 16 ) }:00`;
	}
	const tomorrow = new Date( Date.now() + siteOffset() + 86400000 );
	return `${ tomorrow.toISOString().slice( 0, 10 ) }T09:00:00`;
}

/**
 * A date in the site's time, written the way the site writes dates.
 *
 * @param {string} local `YYYY-MM-DDTHH:mm` in the site's time zone.
 * @return {string} For example "24 December 2026 9:30 am".
 */
function written( local ) {
	const { formats } = getSettings();
	// Read and written in the same zone, so the clock time stays as it is.
	return dateI18n(
		formats.datetime ?? `${ formats.date } ${ formats.time }`,
		`${ local.slice( 0, 16 ) }:00+00:00`,
		'+00:00'
	);
}

/**
 * The main button and the menu beside it for one draft.
 *
 * The main button follows what was asked for: the day chosen on the Calendar,
 * then the status the draft was proposed with. Only what the person may do is
 * offered.
 *
 * @param {Object}  plan                  The waiting plan.
 * @param {string}  [plan.post_status]    Status it was proposed with.
 * @param {string}  [plan.suggested_date] Day it was asked for.
 * @param {boolean} canPublish            Whether Publish and Schedule are open to the person.
 * @return {{main: {id: string, label: string, date: string}, others: Array<{id: string, label: string}>}} `id` is one of the keys of STATUSES.
 */
export default function draftChoices( plan, canPublish ) {
	const date =
		canPublish && isAhead( plan.suggested_date ) ? plan.suggested_date : '';
	let main = 'draft';
	if ( date ) {
		main = 'schedule';
	} else if ( plan.post_status === 'publish' && canPublish ) {
		main = 'publish';
	} else if ( plan.post_status === 'pending' ) {
		main = 'review';
	}

	const labels = {
		draft: __( 'Save as draft', 'plume' ),
		publish: __( 'Publish now', 'plume' ),
		schedule: __( 'Schedule', 'plume' ),
		review: __( 'Send for review', 'plume' ),
	};
	let mainLabel =
		main === 'publish' ? __( 'Publish', 'plume' ) : labels[ main ];
	if ( date ) {
		mainLabel = sprintf(
			/* translators: %s: date and time the post would be published. */
			__( 'Schedule for %s', 'plume' ),
			written( date )
		);
	}

	const open = canPublish
		? [ 'draft', 'publish', 'schedule', 'review' ]
		: [ 'draft', 'review' ];

	return {
		main: { id: main, label: mainLabel, date },
		// With a date on the main button, Schedule stays in the menu to pick another.
		others: open
			.filter( ( id ) => id !== main || date )
			.map( ( id ) => ( { id, label: labels[ id ] } ) ),
	};
}
