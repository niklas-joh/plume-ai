import { __, sprintf } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import Badge from '../../../src/shared/Badge';
import { isSafeHref } from '../../../src/shared/safeHref';
import {
	creditsText,
	dateTimeText,
	runsOnText,
	stepText,
	usedText,
	waitingText,
} from './activityText';

const STATUS_LABELS = {
	done: () => __( 'Finished', 'plume-pro' ),
	failed: () => __( 'Failed', 'plume-pro' ),
	stopped: () => __( 'Reached its limit', 'plume-pro' ),
	cancelled: () => __( 'Cancelled', 'plume-pro' ),
	paused: () => __( 'Paused', 'plume-pro' ),
};

/**
 * The visible text of the Stop button. A run that has not started is cancelled, not stopped.
 *
 * @param {string} view upcoming, running or history.
 * @return {string} "Cancel" or "Stop".
 */
function stopText( view ) {
	return 'upcoming' === view
		? __( 'Cancel', 'plume-pro' )
		: __( 'Stop', 'plume-pro' );
}

/**
 * The accessible name of the Stop button. It starts with the visible text, so voice control works.
 *
 * @param {string} view upcoming, running or history.
 * @param {string} name The run's label.
 * @return {string} For example "Stop Weekly briefing".
 */
function stopLabel( view, name ) {
	return 'upcoming' === view
		? sprintf(
				/* translators: %s: name of the skill, e.g. "Weekly briefing". */
				__( 'Cancel %s', 'plume-pro' ),
				name
			)
		: sprintf(
				/* translators: %s: name of the skill, e.g. "Weekly briefing". */
				__( 'Stop %s', 'plume-pro' ),
				name
			);
}

/**
 * A time inside a `<time>` element, so it is machine readable and read out as one thing.
 *
 * @param {Object} props
 * @param {string} props.iso  A UTC time.
 * @param {string} props.text What to show.
 * @return {ReactElement} The element.
 */
function When( { iso, text } ) {
	return <time dateTime={ iso }>{ text }</time>;
}

/**
 * The short facts under a run's name, as spans so they can wrap on a narrow screen.
 *
 * @param {{view: string, run: Object}} props View and run.
 * @return {Array} The facts, never empty strings.
 */
function facts( { view, run } ) {
	const out = [];
	if ( 'upcoming' === view ) {
		if ( run.due ) {
			out.push( __( 'Due now', 'plume-pro' ) );
		} else if ( run.nextRunAt ) {
			out.push(
				<When
					key="when"
					iso={ run.nextRunAt }
					text={ runsOnText( run.nextRunAt ) }
				/>
			);
		} else {
			out.push( __( 'Time not available', 'plume-pro' ) );
		}
	} else if ( 'running' === view ) {
		if ( run.startedAt ) {
			out.push(
				<When
					key="when"
					iso={ run.startedAt }
					text={ sprintf(
						/* translators: %s: date and time the run started, in the site's format. */
						__( 'Started %s', 'plume-pro' ),
						dateTimeText( run.startedAt )
					) }
				/>
			);
		}
		out.push(
			run.waiting ? waitingText() : stepText( run ),
			creditsText( run )
		);
	} else {
		if ( run.finishedAt ) {
			out.push(
				<When
					key="when"
					iso={ run.finishedAt }
					text={ sprintf(
						/* translators: %s: date and time the run finished, in the site's format. */
						__( 'Finished %s', 'plume-pro' ),
						dateTimeText( run.finishedAt )
					) }
				/>
			);
		}
		out.push( usedText( run.spent ) );
	}
	if ( run.ownerName ) {
		out.push(
			sprintf(
				/* translators: %s: name of the person the run acts as. */
				__( 'For %s', 'plume-pro' ),
				run.ownerName
			)
		);
	}
	return out;
}

/**
 * One run in a tab of Activity.
 *
 * Everything shown is text: the label, the summary and the sentences were cut to plain text on the
 * server, and React prints them as text, so nothing a run read can become markup here. A link is
 * drawn only when the server sent a URL, which it does only to someone who may edit that post.
 * Stop (Cancel, for a run that has not started) is drawn only when the server says the person may.
 *
 * @param {Object}   props
 * @param {string}   props.view    upcoming, running or history.
 * @param {Object}   props.run     A run from the activity route.
 * @param {boolean}  props.busy    Whether Stop is being sent.
 * @param {Function} props.onStop  Called with the run.
 * @param {number}   props.undoing The proposal being undone, or 0.
 * @param {Function} props.onUndo  Called with an applied change.
 * @return {ReactElement} The row.
 */
export default function RunRow( { view, run, busy, onStop, undoing, onUndo } ) {
	const history = 'history' === view;
	const name = run.label;
	const shown = facts( { view, run } );
	const statusLabel = ( STATUS_LABELS[ run.status ] ?? ( () => '' ) )();

	return (
		<li className={ `plume-activity__row plume-activity__row--${ view }` }>
			<div className="plume-activity__main">
				<p className="plume-activity__title">
					<strong>{ name }</strong>
					{ history && (
						<>
							{ ' ' }
							<Badge
								variant={
									'done' === run.status ? 'complete' : 'muted'
								}
							>
								{ statusLabel }
							</Badge>
						</>
					) }
				</p>
				<p className="plume-activity__facts">
					{ shown.map( ( fact, index ) => (
						<span key={ index }>{ fact } </span>
					) ) }
				</p>
				{ history && run.summary && (
					<p className="plume-activity__text">{ run.summary }</p>
				) }
				{ history && run.outcome && (
					<p className="plume-activity__text">{ run.outcome }</p>
				) }
				{ history &&
					run.errors.map( ( error, index ) => (
						<p
							key={ `${ index }-${ error.code }` }
							className="plume-activity__text plume-activity__error"
						>
							{ error.message } { error.next }
						</p>
					) ) }
				{ history && ( run.links.length > 0 || run.moreLinks > 0 ) && (
					<div className="plume-activity__applied">
						<p className="plume-activity__applied-title">
							{ __( 'Applied changes', 'plume-pro' ) }
						</p>
						<ul>
							{ run.links.map( ( link ) => (
								<li key={ link.proposalId }>
									{ link.summary }
									{ isSafeHref( link.url ) && (
										<>
											{ ' ' }
											<a
												href={ link.url }
												aria-label={ sprintf(
													/* translators: %s: what the change was. */
													__(
														'Open the post: %s',
														'plume-pro'
													),
													link.summary
												) }
											>
												{ __(
													'Open the post',
													'plume-pro'
												) }
											</a>
										</>
									) }
									{ link.canUndo && (
										<>
											{ ' ' }
											<Button
												variant="link"
												isDestructive
												isBusy={
													undoing === link.proposalId
												}
												disabled={ Boolean( undoing ) }
												accessibleWhenDisabled
												aria-label={ sprintf(
													/* translators: %s: what the change was. */
													__(
														'Undo: %s',
														'plume-pro'
													),
													link.summary
												) }
												onClick={ () => onUndo( link ) }
											>
												{ __( 'Undo', 'plume-pro' ) }
											</Button>
										</>
									) }
								</li>
							) ) }
							{ run.moreLinks > 0 && (
								<li>
									{ sprintf(
										/* translators: %d: number of further applied changes not listed. */
										__( 'and %d more', 'plume-pro' ),
										run.moreLinks
									) }
								</li>
							) }
						</ul>
					</div>
				) }
			</div>
			{ run.canStop && (
				<div className="plume-activity__actions">
					<Button
						variant="secondary"
						size="small"
						isDestructive
						isBusy={ busy }
						disabled={ busy }
						accessibleWhenDisabled
						aria-label={
							busy ? undefined : stopLabel( view, name )
						}
						onClick={ () => onStop( run ) }
					>
						{ busy
							? __( 'Stopping…', 'plume-pro' )
							: stopText( view ) }
					</Button>
				</div>
			) }
		</li>
	);
}
