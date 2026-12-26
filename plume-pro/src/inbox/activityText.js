import { __, sprintf } from '@wordpress/i18n';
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
		__( '%1$s at %2$s', 'plume-pro' ),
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
		__( 'Runs on %1$s %2$s', 'plume-pro' ),
		dateI18n( 'l', iso ),
		dateTimeText( iso )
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
			__( 'Step %d', 'plume-pro' ),
			run.steps + 1
		);
	}
	if ( run.steps > 0 ) {
		return sprintf(
			/* translators: %d: the step the run is waiting to take. */
			__( 'Waiting for step %d', 'plume-pro' ),
			run.steps + 1
		);
	}
	return __( 'Waiting to start', 'plume-pro' );
}

/**
 * What a run says while it waits for results it asked Plume's service to prepare in the background.
 *
 * Plain text with no figure, so it adds nothing to read next to the credit meters.
 *
 * @return {string} "Waiting for results, usually under an hour and at most about a day".
 */
export function waitingText() {
	return __(
		'Waiting for results, usually under an hour and at most about a day',
		'plume-pro'
	);
}

/**
 * What a run that is under way has used.
 *
 * Never a figure. A run spends from Plume's allowance for background work, which is kept apart from
 * the credits a person spends by hand, so a number here would sit next to the wrong meter.
 *
 * @param {{spent: number}} run A run from the activity route.
 * @return {string} "No credits used", or a sentence naming the background allowance.
 */
export function creditsText( run ) {
	return usedText( run.spent );
}

/**
 * Message shown after an approval is undone.
 *
 * @return {string} "Undone. The post is in the Trash."
 */
export function undoneText() {
	return __( 'Undone. The post is in the Trash.', 'plume-pro' );
}

/**
 * What a finished run used.
 *
 * @param {number} spent Credits the run reported as spent.
 * @return {string} "No credits used", or a sentence naming the background allowance. Never a figure.
 */
export function usedText( spent ) {
	if ( 0 === spent ) {
		return __( 'No credits used', 'plume-pro' );
	}
	return __( "Used Plume's background allowance", 'plume-pro' );
}
