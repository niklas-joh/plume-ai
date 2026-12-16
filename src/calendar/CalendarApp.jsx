import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';
import { getSettings } from '@wordpress/date';
import { Button, Notice, Spinner } from '@wordpress/components';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import Screen from '../shared/Screen';
import PageHeader from '../shared/PageHeader';
import { getErrorMessage } from '../shared/errors';
import DraftsTray from './DraftsTray';
import ListView from './ListView';
import ProposalDialog from './ProposalDialog';
import MonthGrid from './MonthGrid';
import ProBox from './ProBox';
import SuggestPanel from './SuggestPanel';
import { useSuggestions } from './useSuggestions';
import { canDropOn, canMovePosts, targetDateTime } from './moves';
import { usePostMoves } from './usePostMoves';
import {
	bucketByDay,
	buildMonthGrid,
	formatCivil,
	getStartOfWeek,
	gridRange,
	isUndatedDraft,
	MAX_PAGES,
	todayIso,
} from './dateMath';
import { useCalendarPosts } from './useCalendarPosts';
import { useInbox } from '../inbox/useInbox';
import { useDraftsTray } from './useDraftsTray';

const HEADING_ID = 'plume-calendar-heading';
// WordPress's own tablet breakpoint; the month table needs room.
const WIDE_QUERY = '(min-width: 783px)';

const visibleMonthFromIso = ( iso ) => ( {
	year: Number( iso.slice( 0, 4 ) ),
	month0: Number( iso.slice( 5, 7 ) ) - 1,
} );

/**
 * The sentence spoken and shown after a successful write.
 *
 * Read from the server's saved copy, so the date is the one WordPress kept, even
 * when it moved a time that does not exist on the site clock.
 *
 * @param {{action: string, post: Object, record: ?Object}} result Latest success.
 * @return {string} A whole translatable sentence.
 */
function resultMessage( { action, post, record } ) {
	const title = post.title?.raw || __( '(no title)', 'plume' );
	if ( 'publishNow' === action ) {
		return sprintf(
			/* translators: %s: post title. */
			__( '"%s" is published.', 'plume' ),
			title
		);
	}
	const { formats } = getSettings();
	const day = formatCivil( post.date, formats.date );
	function time() {
		return formatCivil( post.date, formats.time );
	}
	function undoNote() {
		return record ? ' ' + __( 'Undo is available.', 'plume' ) : '';
	}
	switch ( action ) {
		case 'toDraft':
			return (
				sprintf(
					/* translators: 1: post title, 2: date it keeps. */
					__( '"%1$s" is back in drafts and keeps %2$s.', 'plume' ),
					title,
					day
				) + undoNote()
			);
		case 'saveDate':
			return (
				sprintf(
					/* translators: 1: post title, 2: date, 3: time. */
					__(
						'Saved %2$s at %3$s as the date for "%1$s". It is still a draft.',
						'plume'
					),
					title,
					day,
					time()
				) + undoNote()
			);
		case 'undo':
			if ( isUndatedDraft( post ) ) {
				return sprintf(
					/* translators: %s: post title. */
					__(
						'Undone. "%s" is back in the drafts with no date.',
						'plume'
					),
					title
				);
			}
			return sprintf(
				/* translators: 1: post title, 2: date, 3: time. */
				__( 'Undone. "%1$s" is back to %2$s at %3$s.', 'plume' ),
				title,
				day,
				time()
			);
		case 'schedule':
			return (
				sprintf(
					/* translators: 1: post title, 2: date, 3: time. */
					__( '"%1$s" is scheduled for %2$s at %3$s.', 'plume' ),
					title,
					day,
					time()
				) + undoNote()
			);
		default:
			return (
				sprintf(
					/* translators: 1: post title, 2: date, 3: time. */
					__( 'Moved "%1$s" to %2$s at %3$s.', 'plume' ),
					title,
					day,
					time()
				) + undoNote()
			);
	}
}

const VIEW_MONTH = 'month';
const VIEW_LIST = 'list';

/**
 * Move the shown month by whole months.
 *
 * @param {{year: number, month0: number}} visibleMonth Current month.
 * @param {number}                         step   Months to move.
 * @return {{year: number, month0: number}} New month.
 */
const shift = ( { year, month0 }, step ) => {
	const d = new Date( Date.UTC( year, month0 + step, 1 ) );
	return { year: d.getUTCFullYear(), month0: d.getUTCMonth() };
};

/**
 * The sentence shown next to the "Get ideas" button that tells the user what the press costs.
 *
 * @param {{ estimatedCredits: number, connected: boolean }} suggest The suggest data object.
 * @return {string} A complete translatable sentence, or an empty string when no cost applies.
 */
function costNote( suggest ) {
	if ( suggest.estimatedCredits > 0 ) {
		return sprintf(
			/* translators: %d: roughly the most credits one press uses. */
			__( 'Uses up to about %d credits.', 'plume' ),
			suggest.estimatedCredits
		);
	}
	if ( suggest.connected === true ) {
		return __(
			'Written through the AI provider connected in WordPress, so no credits.',
			'plume'
		);
	}
	return __( 'Free with your own API key.', 'plume' );
}

/**
 * Calendar screen: scheduled, published and draft posts by day.
 *
 * Posts can be moved when the server allows it (`canMove`): drag a scheduled post
 * or draft to another day, or use its "Change date" popover, which is also the
 * keyboard and touch route. The month opens on today in the site's time zone, as a table from
 * 783px and as a list below it; the user's choice wins afterwards.
 *
 * @return {ReactElement} The screen.
 */
export default function CalendarApp() {
	const {
		canEditOthers,
		userId,
		writeUrl = '',
		proBox = null,
		minLeadMinutes,
		suggest = null,
		proposals = null,
	} = window.plumeData?.calendar ?? {};
	const canMove = canMovePosts( window.plumeData?.calendar );
	const today = todayIso();
	const nowMs = Date.now();
	const [ view, setView ] = useState( () =>
		window.matchMedia?.( WIDE_QUERY ).matches === false
			? VIEW_LIST
			: VIEW_MONTH
	);
	const [ visibleMonth, setAnchor ] = useState( () =>
		visibleMonthFromIso( today )
	);
	const [ focusDay, setFocusDay ] = useState( '' );
	// The post being dragged, and the one whose control should get focus back.
	const [ dragged, setDragged ] = useState( null );
	const [ focusPostId, setFocusPostId ] = useState( 0 );

	const startOfWeek = getStartOfWeek();
	const weeks = useMemo(
		() =>
			buildMonthGrid(
				visibleMonth.year,
				visibleMonth.month0,
				startOfWeek
			),
		[ visibleMonth, startOfWeek ]
	);
	const { first, last } = gridRange( weeks );
	const calendarPosts = useCalendarPosts( first, last, {
		canEditOthers,
		userId,
	} );
	const { posts, loading, error, truncated, reload } = calendarPosts;
	// What background runs propose to schedule. Only asked for when the server says to, so a site
	// with no such runs makes no extra request.
	const inbox = useInbox( { enabled: null !== proposals } );
	const [ reviewId, setReviewId ] = useState( null );
	// Set after a decision; focus moves once the dialog has gone, or the dialog's own focus return wins.
	const [ refocus, setRefocus ] = useState( false );
	const [ rescheduleBusy, setRescheduleBusy ] = useState( false );
	const [ rescheduleError, setRescheduleError ] = useState( null );
	// A proposal is placed by the text the server sent, which is the site's own clock: never
	// converted through the browser's zone. Ones already being applied are left out until they land as posts.
	const proposalEntries = useMemo(
		() =>
			null === proposals
				? []
				: inbox.items
						.filter(
							( item ) =>
								'waiting' === item.status &&
								item.scheduledFor &&
								// Not what this person could not approve anyway.
								false !== item.canSchedule
						)
						.map( ( proposal ) => ( {
							id: `proposal-${ proposal.id }`,
							date: `${ proposal.scheduledFor }:00`,
							proposal,
						} ) ),
		[ proposals, inbox.items ]
	);
	// An undated draft has no day: it belongs to the tray, not the grid.
	const byDay = useMemo(
		() =>
			bucketByDay( [
				...posts.filter( ( p ) => ! isUndatedDraft( p ) ),
				...proposalEntries,
			] ),
		[ posts, proposalEntries ]
	);
	const tray = useDraftsTray( { canEditOthers, userId } );
	const applyGrid = calendarPosts.applyUpdate;
	const applyTray = tray.applyUpdate;
	const applyUpdate = useCallback(
		( saved ) => {
			applyGrid( saved );
			applyTray( saved );
		},
		[ applyGrid, applyTray ]
	);
	const suggestions = useSuggestions();
	const moves = usePostMoves( { minLeadMinutes, applyUpdate } );
	const allDraftsUrl = `${
		window.plumeData?.adminUrl ?? '/wp-admin/'
	}edit.php?post_status=draft&post_type=post`;

	const monthFirst = `${ visibleMonth.year }-${ String( visibleMonth.month0 + 1 ).padStart( 2, '0' ) }-01`;
	const monthLabel = formatCivil( monthFirst, 'F Y' );

	// Land on the day whose "+N more" was pressed, once the list is on screen.
	useEffect( () => {
		if ( focusDay && VIEW_LIST === view ) {
			const heading = document.getElementById(
				`plume-calendar-day-${ focusDay }`
			);
			heading?.scrollIntoView?.();
			// The "+N more" button is gone, so move focus with the reader.
			heading?.focus();
		}
	}, [ focusDay, view ] );

	// Announce each outcome once, and give focus back to the post that moved (or to
	// the month heading when it left this view).
	const { result, clearResult } = moves;
	useEffect( () => {
		if ( result ) {
			speak( resultMessage( result ) );
			setFocusPostId( result.post.id );
		}
	}, [ result ] );
	useEffect( () => {
		if ( focusPostId ) {
			const control = document.querySelector(
				`[data-plume-post-id="${ focusPostId }"] .plume-calendar__change`
			);
			( control ?? document.getElementById( HEADING_ID ) )?.focus();
			setFocusPostId( 0 );
		}
	}, [ focusPostId, posts, tray.drafts ] );
	// Undo is for the saved state it was made from. If a copy of the post shows a
	// different `modified` (someone edited it, a reload read a newer one), drop it.
	useEffect( () => {
		const record = result?.record;
		if ( ! record ) {
			return;
		}
		const seen = [ ...posts, ...tray.drafts ].find(
			( p ) => p.id === record.id
		);
		if ( seen && seen.modified !== record.modifiedAfter ) {
			clearResult();
		}
	}, [ result, posts, tray.drafts, clearResult ] );

	const rescheduleProposal = useCallback(
		async ( id, local ) => {
			setRescheduleBusy( true );
			setRescheduleError( null );
			try {
				const saved = await inbox.reschedule(
					id,
					local.slice( 0, 16 )
				);
				if ( saved?.scheduledFor ) {
					// The entry moves to another day, so its own controls are gone: land on the heading.
					setRefocus( true );
					const { formats } = getSettings();
					speak(
						sprintf(
							/* translators: 1: post title, 2: date, 3: time. */
							__( 'Moved "%1$s" to %2$s at %3$s.', 'plume' ),
							saved.title || saved.summary,
							formatCivil( saved.scheduledFor, formats.date ),
							formatCivil( saved.scheduledFor, formats.time )
						)
					);
				}
			} catch ( thrown ) {
				setRescheduleError( thrown );
			} finally {
				setRescheduleBusy( false );
			}
		},
		[ inbox ]
	);
	const proposalControls = {
		busy: rescheduleBusy,
		minLeadMinutes,
		onReview: setReviewId,
		onReschedule: rescheduleProposal,
	};

	useEffect( () => {
		if ( refocus && null === reviewId ) {
			document.getElementById( HEADING_ID )?.focus();
			setRefocus( false );
		}
	}, [ refocus, reviewId ] );

	const movePost = useCallback(
		( post, action, local ) => moves.run( post, action, local ),
		[ moves ]
	);
	const moveControls = canMove
		? {
				busy: moves.busy,
				minLeadMinutes,
				dragId: dragged?.id ?? 0,
				// Dropping needs the month grid; the list has no day cells.
				canDrag: VIEW_MONTH === view,
				onAction: movePost,
				onDragStart: ( event, post ) => {
					event.dataTransfer?.setData(
						'text/plain',
						String( post.id )
					);
					if ( event.dataTransfer ) {
						event.dataTransfer.effectAllowed = 'move';
					}
					setDragged( post );
				},
				onDragEnd: () => setDragged( null ),
			}
		: null;
	const canDrop = ( iso ) =>
		null !== dragged &&
		! moves.busy &&
		canDropOn( dragged, iso, Date.now(), minLeadMinutes );
	const onDrop = ( iso ) => {
		const post = dragged;
		setDragged( null );
		if ( post ) {
			const local = targetDateTime( post, iso );
			movePost(
				post,
				'future' === post.status ? 'reschedule' : 'saveDate',
				local
			);
		}
	};

	return (
		<Screen
			className="plume-screen--calendar"
			header={
				<PageHeader
					title={ __( 'Calendar', 'plume' ) }
					description={ __(
						'See what is scheduled, published and still a draft. Prefer a list? Switch to List view.',
						'plume'
					) }
					actions={
						<div className="plume-list-tabs">
							<button
								type="button"
								className={ `plume-tab${ view === VIEW_MONTH ? ' is-active' : '' }` }
								aria-pressed={ view === VIEW_MONTH }
								onClick={ () => setView( VIEW_MONTH ) }
							>
								{ __( 'Month', 'plume' ) }
							</button>
							<button
								type="button"
								className={ `plume-tab${ view === VIEW_LIST ? ' is-active' : '' }` }
								aria-pressed={ view === VIEW_LIST }
								onClick={ () => setView( VIEW_LIST ) }
							>
								{ __( 'List', 'plume' ) }
							</button>
						</div>
					}
				/>
			}
		>
			<section aria-busy={ loading }>
				<div className="plume-calendar__nav">
					<Button
						variant="secondary"
						icon={ <ChevronLeft size={ 16 } /> }
						label={ __( 'Previous month', 'plume' ) }
						disabled={ moves.busy }
						onClick={ () => setAnchor( shift( visibleMonth, -1 ) ) }
					/>
					<Button
						variant="secondary"
						icon={ <ChevronRight size={ 16 } /> }
						label={ __( 'Next month', 'plume' ) }
						disabled={ moves.busy }
						onClick={ () => setAnchor( shift( visibleMonth, 1 ) ) }
					/>
					<h2 id={ HEADING_ID } aria-live="polite" tabIndex={ -1 }>
						{ monthLabel }
					</h2>
					<Button
						variant="tertiary"
						onClick={ () =>
							setAnchor( visibleMonthFromIso( today ) )
						}
					>
						{ __( 'Today', 'plume' ) }
					</Button>
					{ loading && <Spinner /> }
					{ null !== suggest && writeUrl && (
						<span className="plume-calendar__suggest-action">
							<Button
								variant="secondary"
								id="plume-calendar-suggest-button"
								onClick={ suggestions.request }
								disabled={ suggestions.loading }
								accessibleWhenDisabled
								aria-describedby="plume-calendar-suggest-cost"
							>
								{ __(
									'Suggest posts for empty days',
									'plume'
								) }
							</Button>
							<span
								id="plume-calendar-suggest-cost"
								className="plume-calendar__note"
							>
								{ costNote( suggest ) }
							</span>
						</span>
					) }
				</div>
				{ null !== suggest && writeUrl && (
					<SuggestPanel
						ideas={ suggestions.ideas }
						loading={ suggestions.loading }
						error={ suggestions.error }
						asked={ suggestions.asked }
						writeUrl={ writeUrl }
						onSkip={ suggestions.skip }
						onClose={ () => {
							suggestions.close();
							// The panel is gone, so hand focus back to the button that opened it.
							document
								.getElementById(
									'plume-calendar-suggest-button'
								)
								?.focus();
						} }
					/>
				) }
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ getErrorMessage(
							error,
							__( 'Could not load your posts.', 'plume' )
						) }{ ' ' }
						<Button variant="link" onClick={ reload }>
							{ __( 'Try again', 'plume' ) }
						</Button>
					</Notice>
				) }
				{ rescheduleError && (
					<Notice
						status="error"
						onRemove={ () => setRescheduleError( null ) }
					>
						{ getErrorMessage(
							rescheduleError,
							__( 'Could not change that date.', 'plume' )
						) }
					</Notice>
				) }
				{ null !== proposals && inbox.error && (
					<Notice status="warning" isDismissible={ false }>
						{ __(
							'Could not load the posts waiting for your review.',
							'plume'
						) }{ ' ' }
						<Button variant="link" onClick={ inbox.reload }>
							{ __( 'Try again', 'plume' ) }
						</Button>
					</Notice>
				) }
				{ null !== proposals && inbox.total > inbox.items.length && (
					<Notice status="info" isDismissible={ false }>
						{ __(
							'More changes are waiting for you than fit here.',
							'plume'
						) }{ ' ' }
						<a href={ proposals.activityUrl }>
							{ __( 'Open Activity', 'plume' ) }
						</a>
					</Notice>
				) }
				{ moves.error && (
					<Notice status="error" onRemove={ moves.clearError }>
						{ getErrorMessage(
							moves.error,
							__( 'Could not change that post.', 'plume' )
						) }
					</Notice>
				) }
				{ result && (
					<Notice
						status="success"
						spokenMessage={ null }
						onRemove={ clearResult }
						actions={ [
							...( result.record
								? [
										{
											label: __( 'Undo', 'plume' ),
											onClick: moves.undo,
										},
									]
								: [] ),
							...( 'publishNow' === result.action &&
							/^https?:\/\//i.test( result.post.link ?? '' )
								? [
										{
											label: __( 'View post', 'plume' ),
											url: result.post.link,
										},
									]
								: [] ),
						] }
					>
						{ resultMessage( result ) }
					</Notice>
				) }
				{ truncated && (
					<Notice status="warning" isDismissible={ false }>
						{ sprintf(
							/* translators: %d: number of posts shown. */
							__(
								'Showing the first %d posts in this period.',
								'plume'
							),
							MAX_PAGES * 100
						) }
					</Notice>
				) }
				{ VIEW_MONTH === view ? (
					<MonthGrid
						weeks={ weeks }
						byDay={ byDay }
						startOfWeek={ startOfWeek }
						monthFirst={ monthFirst }
						today={ today }
						nowMs={ nowMs }
						labelledBy={ HEADING_ID }
						writeUrl={ writeUrl }
						onShowDay={ ( iso ) => {
							setFocusDay( iso );
							setView( VIEW_LIST );
						} }
						moves={ moveControls }
						proposals={ proposalControls }
						canDrop={ canDrop }
						onDrop={ onDrop }
					/>
				) : (
					<ListView
						byDay={ byDay }
						monthPrefix={ monthFirst.slice( 0, 7 ) }
						monthLabel={ monthLabel }
						nowMs={ nowMs }
						writeUrl={ writeUrl }
						moves={ moveControls }
						proposals={ proposalControls }
					/>
				) }
			</section>
			{ null !== reviewId && (
				<ProposalDialog
					id={ reviewId }
					inbox={ inbox }
					onClose={ () => setReviewId( null ) }
					onDecided={ ( outcome ) => {
						setReviewId( null );
						if ( 'approved' === outcome ) {
							// The proposal is now a scheduled post: read the month again to show it.
							reload();
						}
						setRefocus( true );
					} }
				/>
			) }
			<div className="plume-calendar__below">
				<DraftsTray
					drafts={ tray.drafts }
					loading={ tray.loading }
					error={ tray.error }
					capped={ tray.capped }
					today={ today }
					allUrl={ allDraftsUrl }
					onRetry={ tray.reload }
					moves={ moveControls }
				/>
				<ProBox proBox={ proBox } />
			</div>
		</Screen>
	);
}
