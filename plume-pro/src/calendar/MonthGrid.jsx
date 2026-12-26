import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { getSettings } from '@wordpress/date';
import CalendarPost from './CalendarPost';
import CalendarProposal from './CalendarProposal';
import { buildScheduleUrl } from '../../../src/shared/scheduleLink';
import { formatCivil, nextWriteTime, weekdayHeaders } from './dateMath';

/** Posts shown in a day cell before "+N more". */
const CELL_LIMIT = 3;

/**
 * Month as a data table: weekday column headers, one row per week.
 *
 * A plain table keeps reading order for Tab and gives screen readers row and
 * column context, so no arrow-key model is needed.
 *
 * @param {Object}                 props
 * @param {Array}                  props.weeks      Result of buildMonthGrid().
 * @param {Map<string, Object[]>}  props.byDay      Posts keyed by civil date.
 * @param {number}                 props.startOfWeek 0 (Sunday) to 6.
 * @param {string}                 props.monthFirst First civil day of the shown month.
 * @param {string}                 props.today      Today's civil date.
 * @param {number}                 props.nowMs      Current time in milliseconds.
 * @param {string}                 props.labelledBy Id of the month heading.
 * @param {string}                 props.writeUrl   Address of "Write a post", or '' when "Write a post" is not offered.
 * @param {Function}               props.onShowDay  `( iso ) => void`, opens the list on a day.
 * @param {?Object}                props.moves      Move controls, or null (see CalendarPost).
 * @param {?Object}                 props.proposals  Controls for proposed posts (see CalendarProposal), or null.
 * @param {Function}               props.canDrop    `( iso ) => boolean`, whether the dragged post may land on a day.
 * @param {Function}               props.onDrop     `( iso ) => void`, moves the dragged post to a day.
 * @return {ReactElement} The table.
 */
export default function MonthGrid( {
	weeks,
	byDay,
	startOfWeek,
	monthFirst,
	today,
	nowMs,
	labelledBy,
	writeUrl,
	onShowDay,
	moves,
	proposals,
	canDrop,
	onDrop,
} ) {
	const { date: dateFormat } = getSettings().formats;
	const [ overDay, setOverDay ] = useState( '' );

	return (
		<div className="plume-calendar__scroll">
			<table
				className="plume-calendar__grid"
				aria-labelledby={ labelledBy }
			>
				<thead>
					<tr>
						{ weekdayHeaders( startOfWeek ).map( ( name, i ) => (
							<th key={ i } scope="col" abbr={ name.full }>
								{ name.short }
							</th>
						) ) }
					</tr>
				</thead>
				<tbody>
					{ weeks.map( ( week ) => (
						<tr key={ week[ 0 ].iso }>
							{ week.map( ( cell ) => {
								const posts = byDay.get( cell.iso ) ?? [];
								const hidden = posts.length - CELL_LIMIT;
								// Only an empty day today or later gets a link, and only when
								// the server says the user may write and schedule.
								const writeTime =
									writeUrl && ! posts.length
										? nextWriteTime(
												cell.iso,
												today,
												nowMs
											)
										: '';
								return (
									<td
										key={ cell.iso }
										className={ [
											cell.inMonth ? '' : 'is-muted',
											overDay === cell.iso
												? 'is-drop-target'
												: '',
										]
											.filter( Boolean )
											.join( ' ' ) }
										onDragOver={
											moves
												? ( event ) => {
														// Only a day the post may land on is a drop target.
														if (
															canDrop( cell.iso )
														) {
															event.preventDefault();
															setOverDay(
																cell.iso
															);
														}
													}
												: undefined
										}
										onDragLeave={
											moves
												? ( event ) => {
														if (
															event.currentTarget.contains(
																event.relatedTarget
															)
														) {
															return;
														}
														setOverDay( '' );
													}
												: undefined
										}
										onDrop={
											moves
												? ( event ) => {
														event.preventDefault();
														setOverDay( '' );
														if (
															canDrop( cell.iso )
														) {
															onDrop( cell.iso );
														}
													}
												: undefined
										}
									>
										<time
											className="plume-calendar__day"
											dateTime={ cell.iso }
											aria-current={
												cell.iso === today
													? 'date'
													: undefined
											}
										>
											<span aria-hidden="true">
												{ cell.day }
											</span>
											<span className="screen-reader-text">
												{ formatCivil(
													cell.iso,
													dateFormat
												) }
												{ ! cell.inMonth && (
													<>
														{ ' (' }
														{ cell.iso < monthFirst
															? __(
																	'previous month',
																	'plume-pro'
																)
															: __(
																	'next month',
																	'plume-pro'
																) }
														{ ')' }
													</>
												) }
											</span>
										</time>
										{ posts.length > 0 && (
											<ul className="plume-calendar__posts">
												{ posts
													.slice( 0, CELL_LIMIT )
													.map( ( post ) =>
														post.proposal ? (
															<CalendarProposal
																key={ post.id }
																item={ post }
																controls={
																	proposals
																}
															/>
														) : (
															<CalendarPost
																key={ post.id }
																post={ post }
																nowMs={ nowMs }
																moves={ moves }
																draggable
															/>
														)
													) }
											</ul>
										) }
										{ writeTime && (
											<a
												className="plume-calendar__write"
												href={ buildScheduleUrl(
													writeUrl,
													`${ cell.iso }T${ writeTime }`
												) }
											>
												{ __(
													'Write a post',
													'plume-pro'
												) }
												<span className="screen-reader-text">
													{ ' ' }
													{ sprintf(
														/* translators: %s: the day, e.g. 24 December 2026. */
														__(
															'for %s',
															'plume-pro'
														),
														formatCivil(
															cell.iso,
															dateFormat
														)
													) }
												</span>
											</a>
										) }
										{ hidden > 0 && (
											<button
												type="button"
												className="plume-calendar__more"
												onClick={ () =>
													onShowDay( cell.iso )
												}
											>
												{ sprintf(
													/* translators: %d: number of further posts on that day. */
													__(
														'+%d more',
														'plume-pro'
													),
													hidden
												) }
											</button>
										) }
									</td>
								);
							} ) }
						</tr>
					) ) }
				</tbody>
			</table>
		</div>
	);
}
