import { useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Notice, Spinner } from '@wordpress/components';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import Screen from '../shared/Screen';
import PageHeader from '../shared/PageHeader';
import { getErrorMessage } from '../shared/errors';
import DraftsTray from './DraftsTray';
import ListView from './ListView';
import MonthGrid from './MonthGrid';
import ProBox from './ProBox';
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
import { useDraftsTray } from './useDraftsTray';

const HEADING_ID = 'plume-calendar-heading';
// WordPress's own tablet breakpoint; the month table needs room.
const WIDE_QUERY = '(min-width: 783px)';

const anchorFromIso = ( iso ) => ( {
	year: Number( iso.slice( 0, 4 ) ),
	month0: Number( iso.slice( 5, 7 ) ) - 1,
} );

const VIEW_MONTH = 'month';
const VIEW_LIST = 'list';

/**
 * Move a month anchor by whole months.
 *
 * @param {{year: number, month0: number}} anchor Current month.
 * @param {number}                         step   Months to move.
 * @return {{year: number, month0: number}} New month.
 */
const shift = ( { year, month0 }, step ) => {
	const d = new Date( Date.UTC( year, month0 + step, 1 ) );
	return { year: d.getUTCFullYear(), month0: d.getUTCMonth() };
};

/**
 * Calendar screen: scheduled, published and draft posts by day.
 *
 * Read-only. The month opens on today in the site's time zone, as a table from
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
	} = window.plumeData?.calendar ?? {};
	const today = todayIso();
	const nowMs = Date.now();
	const [ view, setView ] = useState( () =>
		window.matchMedia?.( WIDE_QUERY ).matches === false
			? VIEW_LIST
			: VIEW_MONTH
	);
	const [ anchor, setAnchor ] = useState( () => anchorFromIso( today ) );
	const [ focusDay, setFocusDay ] = useState( '' );

	const startOfWeek = getStartOfWeek();
	const weeks = useMemo(
		() => buildMonthGrid( anchor.year, anchor.month0, startOfWeek ),
		[ anchor, startOfWeek ]
	);
	const { first, last } = gridRange( weeks );
	const { posts, loading, error, truncated, reload } = useCalendarPosts(
		first,
		last,
		{ canEditOthers, userId }
	);
	// An undated draft has no day: it belongs to the tray, not the grid.
	const byDay = useMemo(
		() => bucketByDay( posts.filter( ( p ) => ! isUndatedDraft( p ) ) ),
		[ posts ]
	);
	const tray = useDraftsTray( { canEditOthers, userId } );
	const allDraftsUrl = `${
		window.plumeData?.adminUrl ?? '/wp-admin/'
	}edit.php?post_status=draft&post_type=post`;

	const monthFirst = `${ anchor.year }-${ String( anchor.month0 + 1 ).padStart( 2, '0' ) }-01`;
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

	const viewButton = ( id, label ) => (
		<button
			type="button"
			className={ `plume-tab${ view === id ? ' is-active' : '' }` }
			aria-pressed={ view === id }
			onClick={ () => setView( id ) }
		>
			{ label }
		</button>
	);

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
							{ viewButton( VIEW_MONTH, __( 'Month', 'plume' ) ) }
							{ viewButton( VIEW_LIST, __( 'List', 'plume' ) ) }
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
						onClick={ () => setAnchor( shift( anchor, -1 ) ) }
					/>
					<Button
						variant="secondary"
						icon={ <ChevronRight size={ 16 } /> }
						label={ __( 'Next month', 'plume' ) }
						onClick={ () => setAnchor( shift( anchor, 1 ) ) }
					/>
					<h2 id={ HEADING_ID } aria-live="polite">
						{ monthLabel }
					</h2>
					<Button
						variant="tertiary"
						onClick={ () => setAnchor( anchorFromIso( today ) ) }
					>
						{ __( 'Today', 'plume' ) }
					</Button>
					{ loading && <Spinner /> }
				</div>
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
					/>
				) : (
					<ListView
						byDay={ byDay }
						monthPrefix={ monthFirst.slice( 0, 7 ) }
						monthLabel={ monthLabel }
						nowMs={ nowMs }
						writeUrl={ writeUrl }
					/>
				) }
			</section>
			<div className="plume-calendar__below">
				<DraftsTray
					drafts={ tray.drafts }
					loading={ tray.loading }
					error={ tray.error }
					capped={ tray.capped }
					today={ today }
					allUrl={ allDraftsUrl }
					onRetry={ tray.reload }
				/>
				<ProBox proBox={ proBox } />
			</div>
		</Screen>
	);
}
