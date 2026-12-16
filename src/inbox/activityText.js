import { __, _n, sprintf } from '@wordpress/i18n';
import { dateI18n, getSettings } from '@wordpress/date';

/**
 * A moment in the site's own time zone, in the site's date and time formats.
 *
 * Built from `formats.date` and `formats.time`, the settings a site owner chooses, and joined the
 * way the Calendar joins them. `formats.datetime` is not used: it is a fixed, translated constant
 * that ignores those settings.
 *
 * @param {string} iso A UTC time such as `2026-12-16T09:30:00Z`.
 * @return {string} For example "16 December 2026 at 09:30", or '' when there is no time.
 *
 * @example
 * dateTimeText( '2026-12-16T09:30:00Z' ); // "16 December 2026 at 09:30" on a UTC site.
 */
export function dateTimeText( iso ) {
	if ( ! iso ) {
		return '';
	}
	const { formats } = getSettings();
	return sprintf(
		/* translators: 1: date, 2: time, both in the site's formats. */
		__( '%1$s at %2$s', 'plume' ),
		dateI18n( formats.date, iso ),
		dateI18n( formats.time, iso )
	);
}

/**
 * When an upcoming run will start, with the weekday.
 *
 * @param {string} iso A UTC time.
 * @return {string} For example "Runs on Wednesday 16 December 2026 at 09:30".
 */
export function runsOnText( iso ) {
	return sprintf(
		/* translators: 1: weekday, 2: date and time the run starts, in the site's format. */
		__( 'Runs on %1$s %2$s', 'plume' ),
		dateI18n( 'l', iso ),
		dateTimeText( iso )
	);
}

/**
 * The most credits an upcoming run may spend.
 *
 * A limit of zero is a limit, not "no limit": the run stops as soon as it spends anything.
 *
 * @param {number} budget The run's credit limit.
 * @return {string} "Credit limit: 20". It says what the limit is and promises nothing about what the run spends.
 */
export function limitText( budget ) {
	return sprintf(
		/* translators: %d: the credit limit set for the run. */
		__( 'Credit limit: %d', 'plume' ),
		budget
	);
}

/**
 * Where a run that is under way has got to.
 *
 * @param {{status: string, steps: number}} run A run from the activity route.
 * @return {string} "Step 3", "Waiting for step 3" or "Waiting to start".
 */
export function stepText( run ) {
	if ( 'running' === run.status ) {
		return sprintf(
			/* translators: %d: the step the run is on. */
			__( 'Step %d', 'plume' ),
			run.steps + 1
		);
	}
	if ( run.steps > 0 ) {
		return sprintf(
			/* translators: %d: the step the run is waiting to take. */
			__( 'Waiting for step %d', 'plume' ),
			run.steps + 1
		);
	}
	return __( 'Waiting to start', 'plume' );
}

/**
 * Credits a run that is under way has spent, against its limit.
 *
 * @param {{spent: number, budget: number}} run A run from the activity route.
 * @return {string} "7 of 20 credits", or "7 credits used" when the run has no credit limit.
 */
export function creditsText( run ) {
	if ( 0 === run.budget ) {
		return usedText( run.spent );
	}
	return sprintf(
		/* translators: 1: credits spent so far, 2: the run's credit limit. */
		_n(
			'%1$d of %2$d credit',
			'%1$d of %2$d credits',
			run.budget,
			'plume'
		),
		run.spent,
		run.budget
	);
}

/**
 * Credits a finished run used.
 *
 * @param {number} spent Credits spent.
 * @return {string} "7 credits used" or "No credits used".
 */
export function usedText( spent ) {
	if ( 0 === spent ) {
		return __( 'No credits used', 'plume' );
	}
	return sprintf(
		/* translators: %d: credits the run used. */
		_n( '%d credit used', '%d credits used', spent, 'plume' ),
		spent
	);
}
