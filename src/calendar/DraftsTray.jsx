import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Notice, Spinner } from '@wordpress/components';
import PostStatusBadge from '../shared/PostStatusBadge';
import { buildEditUrl } from '../shared/flowLinks';
import { getErrorMessage } from '../shared/errors';
import { relativeDay } from './dateMath';

/** Drafts listed before "Show more", and how many each press adds. */
export const TRAY_STEP = 20;

/**
 * Drafts and pending posts with no date, below the calendar.
 *
 * They have no day to sit on, so they are listed here, most recently edited
 * first. Read-only: nothing here changes a post (moving is a later slice).
 *
 * @param {Object}   props
 * @param {Object[]} props.drafts   Undated drafts, newest edit first.
 * @param {boolean}  props.loading  Whether the tray is loading.
 * @param {?Object}  props.error    Fetch error, if any.
 * @param {boolean}  props.capped   True when more drafts exist than were read.
 * @param {string}   props.today    Today's civil date (site zone).
 * @param {string}   props.allUrl   Posts > Drafts, offered when `capped`.
 * @param {Function} props.onRetry  Reload after an error.
 * @return {ReactElement} The tray section.
 */
export default function DraftsTray( {
	drafts,
	loading,
	error,
	capped,
	today,
	allUrl,
	onRetry,
} ) {
	const [ shown, setShown ] = useState( TRAY_STEP );
	const headingId = 'plume-calendar-tray-heading';
	// A lower bound when capped, so the count would mislead.
	const heading =
		capped || loading
			? __( 'Drafts with no date', 'plume' )
			: sprintf(
					/* translators: %d: number of drafts with no date. */
					__( 'Drafts with no date (%d)', 'plume' ),
					drafts.length
				);

	return (
		<section
			className="plume-calendar__tray"
			aria-labelledby={ headingId }
			aria-busy={ loading }
		>
			<h2 id={ headingId }>{ heading }</h2>
			{ loading && <Spinner /> }
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ getErrorMessage(
						error,
						__( 'Could not load your drafts.', 'plume' )
					) }{ ' ' }
					<Button variant="link" onClick={ onRetry }>
						{ __( 'Try again', 'plume' ) }
					</Button>
				</Notice>
			) }
			{ ! loading && ! error && ! drafts.length && (
				<p className="plume-calendar__empty">
					{ __( 'No drafts are waiting for a date.', 'plume' ) }
				</p>
			) }
			{ drafts.length > 0 && (
				<ul className="plume-calendar__posts">
					{ drafts.slice( 0, shown ).map( ( draft ) => (
						<li
							key={ draft.id }
							className="plume-calendar__post plume-calendar__draft"
						>
							<a
								className="plume-post-title-link"
								href={ buildEditUrl( draft.id ) }
							>
								{ draft.title?.raw ||
									__( '(no title)', 'plume' ) }
							</a>
							<PostStatusBadge status={ draft.status } />
							<span className="plume-calendar__note">
								{ sprintf(
									/* translators: %s: when the draft was last edited: today, yesterday, or a date. */
									__( 'edited %s', 'plume' ),
									relativeDay(
										draft.modified.slice( 0, 10 ),
										today
									)
								) }
							</span>
						</li>
					) ) }
				</ul>
			) }
			{ drafts.length > shown && (
				<Button
					variant="tertiary"
					onClick={ () => setShown( ( n ) => n + TRAY_STEP ) }
				>
					{ __( 'Show more', 'plume' ) }
				</Button>
			) }
			{ capped && allUrl && (
				<p className="plume-calendar__note">
					<a href={ allUrl }>{ __( 'View all drafts', 'plume' ) }</a>
				</p>
			) }
		</section>
	);
}
