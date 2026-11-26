import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Gauge, X } from 'lucide-react';
import CreditActions from './CreditActions';
import { formatCreditsReset } from './credits';
import { DEFAULT_WEBSITE_URL } from './constants';
import './low-credits-hint.css';

const STORAGE_KEY = 'plume_low_credits_dismissed';

// Used when sessionStorage is unavailable (privacy mode, blocked storage), so a
// dismissal still holds for the rest of the page session.
let dismissedInMemory = '';

/**
 * Read the reset moment the hint was last dismissed for.
 *
 * @return {string} Stored reset moment, or `''`.
 */
function readDismissed() {
	try {
		return (
			window.sessionStorage.getItem( STORAGE_KEY ) ?? dismissedInMemory
		);
	} catch {
		return dismissedInMemory;
	}
}

/**
 * Remember that the hint was dismissed for this reset moment.
 *
 * @param {string} resetAt Reset moment the dismissal applies to.
 * @return {void}
 */
function writeDismissed( resetAt ) {
	dismissedInMemory = resetAt;
	try {
		window.sessionStorage.setItem( STORAGE_KEY, resetAt );
	} catch {
		// The in-memory copy above is enough for this page session.
	}
}

/**
 * Quiet, session-dismissible line warning that this month's credits are nearly used.
 *
 * Renders nothing unless `status.is_low`. Dismissal is stored per browser tab session
 * (sessionStorage) keyed by the reset moment, so it returns next month and in a new
 * session, but not on every page change. Storage failures fall back to memory.
 *
 * @param {Object}      props
 * @param {Object|null} props.status        `{ percent_used, is_low, reset_at }` from creditStatus / credit_status.
 * @param {string}      props.screen        UTM medium: `'chat'`, `'generator'` or `'editor'`.
 * @param {string}      [props.websiteUrl]  Defaults to `plumeData.websiteUrl` ?? DEFAULT_WEBSITE_URL.
 * @param {string}      [props.settingsUrl] Defaults to `plumeData.settingsUrl` ?? `''`.
 * @return {ReactElement|null}
 *
 * @example
 * <LowCreditsHint status={ creditStatus } screen="chat" />
 */
export default function LowCreditsHint( {
	status,
	screen,
	websiteUrl = window.plumeData?.websiteUrl ?? DEFAULT_WEBSITE_URL,
	settingsUrl = window.plumeData?.settingsUrl ?? '',
} ) {
	const resetAt = status?.reset_at ?? '';
	const [ dismissedFor, setDismissedFor ] = useState( readDismissed );

	if ( ! status?.is_low || ( resetAt && dismissedFor === resetAt ) ) {
		return null;
	}

	function dismiss() {
		writeDismissed( resetAt );
		setDismissedFor( resetAt );
	}

	const resetSentence = formatCreditsReset( resetAt );

	return (
		<div className="plume-low-credits" role="status">
			<Gauge
				size={ 16 }
				className="plume-low-credits__icon"
				aria-hidden="true"
			/>
			<span className="plume-low-credits__text">
				{ sprintf(
					/* translators: %d: percentage of this month's credits used. */
					__( 'You’ve used %d%% of this month’s credits.', 'plume' ),
					status.percent_used
				) }
				{ resetSentence && ` ${ resetSentence }` }
			</span>
			<CreditActions
				websiteUrl={ websiteUrl }
				screen={ screen }
				settingsUrl={ settingsUrl }
				placement="low_credits"
				utmContent="low_credits"
				compact
			/>
			<button
				type="button"
				className="plume-low-credits__dismiss"
				aria-label={ __( 'Dismiss for this session', 'plume' ) }
				onClick={ dismiss }
			>
				<X size={ 16 } aria-hidden="true" />
			</button>
		</div>
	);
}
