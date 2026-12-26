import { useCallback, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';
import { Button, Notice, Spinner } from '@wordpress/components';
import { getErrorMessage } from '../../../src/shared/errors';
import RunRow from './RunRow';
import ScheduleRow from './ScheduleRow';
import { undoProposal } from './useInbox';
import { PER_PAGE, useRuns } from './useRuns';

const TITLES = {
	upcoming: () => __( 'Upcoming', 'plume-pro' ),
	running: () => __( 'Running now', 'plume-pro' ),
	history: () => __( 'History', 'plume-pro' ),
};

const DONE = {
	plan_now: () => __( 'Planning has started.', 'plume-pro' ),
	plan_overnight: () => __( 'Planning has started.', 'plume-pro' ),
	skip: () => __( 'Skipped.', 'plume-pro' ),
	unskip: () => __( 'No longer skipped.', 'plume-pro' ),
	pause: () => __( 'Paused.', 'plume-pro' ),
	resume: () => __( 'Resumed.', 'plume-pro' ),
};

const EMPTY = {
	upcoming: () =>
		__(
			'Nothing is scheduled. When Plume has work planned for later, it appears here with the time it will start.',
			'plume-pro'
		),
	running: () =>
		__(
			'Nothing is running right now. Work Plume does in the background shows here while it runs.',
			'plume-pro'
		),
	history: () =>
		__(
			'No finished work yet. When Plume finishes background work, you can see what it did here.',
			'plume-pro'
		),
};

/**
 * One of the run tabs of Activity: Upcoming, Running now or History.
 *
 * The runs are read-only except for Stop (Cancel on Upcoming) and, in History, Undo on an applied change.
 * Upcoming also has the weekly plan's row. Every button asks the server, which checks who is asking again;
 * a button here decides nothing. Afterwards focus moves to the tab's heading and the result is announced.
 * A step that was already running may still finish.
 *
 * @param {Object}   props
 * @param {string}   props.view     upcoming, running or history.
 * @param {boolean}  props.active   Whether this tab is on screen. When false nothing is requested and nothing is timed.
 * @param {Function} [props.onUndo] Called after an approval is undone, so the review tab can reload.
 * @return {ReactElement} The tab's content.
 */
export default function RunsTab( { view, active, onUndo } ) {
	const runs = useRuns( view, active );
	const [ notice, setNotice ] = useState( null );
	const [ undoing, setUndoing ] = useState( 0 );
	const headingId = `plume-activity-heading-${ view }`;

	const tell = useCallback( ( status, message ) => {
		setNotice( { status, message } );
		speak( message, 'error' === status ? 'assertive' : 'polite' );
	}, [] );

	const stop = async ( run ) => {
		try {
			if ( null === ( await runs.stop( run.id ) ) ) {
				return;
			}
			document.getElementById( headingId )?.focus();
			tell(
				'success',
				'upcoming' === view
					? __( 'Cancelled.', 'plume-pro' )
					: __(
							'Stopped. A step already in progress may still finish.',
							'plume-pro'
						)
			);
		} catch ( error ) {
			// The run ended before the click arrived: show where things stand.
			if ( 'plume_run_ended' === error?.code ) {
				runs.reload( true );
			}
			tell(
				'error',
				getErrorMessage(
					error,
					__( 'Could not stop that run.', 'plume-pro' )
				)
			);
		}
	};

	const act = async ( action ) => {
		try {
			if ( null === ( await runs.act( action ) ) ) {
				return;
			}
			document.getElementById( headingId )?.focus();
			tell( 'success', DONE[ action ]() );
		} catch ( error ) {
			// The plan was changed elsewhere, or cannot do this now: show where things stand.
			runs.reload( true );
			tell(
				'error',
				getErrorMessage(
					error,
					__( 'Could not change the weekly plan.', 'plume-pro' )
				)
			);
		}
	};

	const undo = async ( link ) => {
		setUndoing( link.proposalId );
		try {
			await undoProposal( link.proposalId );
			document.getElementById( headingId )?.focus();
			tell(
				'success',
				__(
					'Undone. The post is in the Trash and the change is waiting for your review again.',
					'plume-pro'
				)
			);
			onUndo?.();
		} catch ( error ) {
			tell(
				'error',
				getErrorMessage(
					error,
					__( 'Could not undo that change.', 'plume-pro' )
				)
			);
		}
		await runs.reload( true );
		setUndoing( 0 );
	};

	const schedule = 'upcoming' === view ? runs.schedule : null;
	const empty =
		! runs.loading && ! runs.error && 0 === runs.items.length && ! schedule;
	const more = runs.items.length < runs.total;
	const retention = window.plumeData?.activity?.retentionDays ?? 0;

	return (
		<section className="plume-activity" aria-labelledby={ headingId }>
			<h2 id={ headingId } tabIndex={ -1 }>
				{ TITLES[ view ]() }
			</h2>
			{ 'history' === view && retention > 0 && (
				<p className="plume-activity__note">
					{ sprintf(
						/* translators: %d: days finished runs are kept. */
						_n(
							'Finished runs are kept for about %d day.',
							'Finished runs are kept for about %d days.',
							retention,
							'plume-pro'
						),
						retention
					) }
				</p>
			) }
			{ 'upcoming' === view && ! runs.queueAvailable && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'The job queue is not available, so Plume cannot tell when these will run.',
						'plume-pro'
					) }
				</Notice>
			) }
			{ notice && (
				<Notice
					status={ notice.status }
					spokenMessage={ null }
					onRemove={ () => setNotice( null ) }
				>
					{ notice.message }
				</Notice>
			) }
			{ runs.refreshFailed && (
				<Notice
					status="warning"
					spokenMessage={ null }
					isDismissible={ false }
				>
					{ __(
						'Could not refresh. Showing the last result.',
						'plume-pro'
					) }
				</Notice>
			) }
			{ runs.error && (
				<Notice status="error" isDismissible={ false }>
					{ getErrorMessage(
						runs.error,
						__( 'Could not load the runs.', 'plume-pro' )
					) }{ ' ' }
					<Button variant="link" onClick={ () => runs.reload() }>
						{ __( 'Try again', 'plume-pro' ) }
					</Button>
				</Notice>
			) }
			{ runs.loading && (
				<>
					<Spinner />
					<span className="screen-reader-text">
						{ __( 'Loading', 'plume-pro' ) }
					</span>
				</>
			) }
			{ empty && (
				<p className="plume-activity__empty">{ EMPTY[ view ]() }</p>
			) }
			{ ( runs.items.length > 0 || schedule ) && (
				<ul
					className="plume-activity__list"
					aria-labelledby={ headingId }
				>
					{ schedule && (
						<ScheduleRow
							schedule={ schedule }
							busy={ runs.scheduling }
							onAction={ act }
						/>
					) }
					{ runs.items.map( ( run ) => (
						<RunRow
							key={ run.id }
							view={ view }
							run={ run }
							busy={ Boolean( runs.busy[ run.id ] ) }
							onStop={ stop }
							undoing={ undoing }
							onUndo={ undo }
						/>
					) ) }
				</ul>
			) }
			{ more && 'running' !== view && (
				<Button
					variant="secondary"
					isBusy={ runs.loadingMore }
					disabled={ runs.loadingMore }
					accessibleWhenDisabled
					onClick={ runs.loadMore }
				>
					{ __( 'Load more', 'plume-pro' ) }
				</Button>
			) }
			{ more && 'running' === view && runs.total > PER_PAGE && (
				<p className="plume-activity__note">
					{ sprintf(
						/* translators: 1: runs shown, 2: all runs. */
						__( 'Showing %1$d of %2$d runs.', 'plume-pro' ),
						runs.items.length,
						runs.total
					) }{ ' ' }
					<Button
						variant="link"
						onClick={ () => runs.reload( true ) }
					>
						{ __( 'Refresh', 'plume-pro' ) }
					</Button>
				</p>
			) }
		</section>
	);
}
