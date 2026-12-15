import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Notice, Spinner } from '@wordpress/components';
import PostStatusBadge from '../shared/PostStatusBadge';
import { buildEditUrl } from '../shared/flowLinks';
import { getErrorMessage } from '../shared/errors';
import { editedLabel } from './dateMath';
import PostActions from './PostActions';

/** Drafts listed before "Show more", and how many each press adds. */
export const TRAY_STEP = 20;

/**
 * Drafts and pending posts with no date, below the calendar.
 *
 * They have no day to sit on, so they are listed here, most recently edited
 * first. With move controls, a draft can be dragged onto a day or given a date
 * from its "Change date" popover.
 *
 * @param {Object}   props
 * @param {Object[]} props.drafts   Undated drafts, newest edit first.
 * @param {boolean}  props.loading  Whether the tray is loading.
 * @param {?Object}  props.error    Fetch error, if any.
 * @param {boolean}  props.capped   True when more drafts exist than were read.
 * @param {string}   props.today    Today's civil date (site zone).
 * @param {string}   props.allUrl   Posts > Drafts, offered when `capped`.
 * @param {Function} props.onRetry  Reload after an error.
 * @param {?Object}  props.moves    Move controls, or null when the user cannot move posts
 *                                  (`{ busy, minLeadMinutes, dragId, canDrag, onAction, onDragStart, onDragEnd }`).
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
	moves = null,
} ) {
	const [ shown, setShown ] = useState( TRAY_STEP );
	const list = useRef( null );
	const focusFrom = useRef( -1 );

	// "Show more" disappears when the last drafts appear, so move focus to the
	// first newly revealed one instead of dropping it on the page.
	useEffect( () => {
		if ( focusFrom.current >= 0 ) {
			list.current
				?.querySelectorAll( 'li a' )
				[ focusFrom.current ]?.focus();
			focusFrom.current = -1;
		}
	}, [ shown ] );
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
				<ul className="plume-calendar__posts" ref={ list }>
					{ drafts.slice( 0, shown ).map( ( draft ) => (
						<li
							key={ draft.id }
							className={ `plume-calendar__post plume-calendar__draft${
								moves?.dragId === draft.id ? ' is-dragging' : ''
							}` }
							data-plume-post-id={ draft.id }
							draggable={
								moves?.canDrag && 'draft' === draft.status
									? true
									: undefined
							}
							onDragStart={
								moves?.canDrag && 'draft' === draft.status
									? ( event ) =>
											moves.onDragStart( event, draft )
									: undefined
							}
							onDragEnd={ moves?.onDragEnd }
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
								{ editedLabel(
									draft.modified.slice( 0, 10 ),
									today
								) }
							</span>
							{ moves && 'draft' === draft.status && (
								<PostActions
									post={ draft }
									missed={ false }
									busy={ moves.busy }
									minLeadMinutes={ moves.minLeadMinutes }
									onAction={ ( action, local ) =>
										moves.onAction( draft, action, local )
									}
								/>
							) }
						</li>
					) ) }
				</ul>
			) }
			{ drafts.length > shown && (
				<Button
					variant="tertiary"
					onClick={ () => {
						focusFrom.current = shown;
						setShown( ( n ) => n + TRAY_STEP );
					} }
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
