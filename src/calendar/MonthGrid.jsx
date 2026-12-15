import { __, _n, sprintf } from '@wordpress/i18n';
import { getSettings } from '@wordpress/date';
import CalendarPost from './CalendarPost';
import { formatCivil, weekdayHeaders } from './dateMath';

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
 * @param {Function}               props.onShowDay  `( iso ) => void`, opens the list on a day.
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
	onShowDay,
} ) {
	const { date: dateFormat } = getSettings().formats;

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
								return (
									<td
										key={ cell.iso }
										className={
											cell.inMonth ? '' : 'is-muted'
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
																	'plume'
																)
															: __(
																	'next month',
																	'plume'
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
													.map( ( post ) => (
														<CalendarPost
															key={ post.id }
															post={ post }
															nowMs={ nowMs }
														/>
													) ) }
											</ul>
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
													_n(
														'+%d more',
														'+%d more',
														hidden,
														'plume'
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
