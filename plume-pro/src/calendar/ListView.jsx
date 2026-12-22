import { __, sprintf } from '@wordpress/i18n';
import { getSettings } from '@wordpress/date';
import CalendarPost from './CalendarPost';
import CalendarProposal from './CalendarProposal';
import { formatCivil } from './dateMath';

/**
 * The shown month as a list: one heading per day that has posts.
 *
 * @param {Object}                props
 * @param {Map<string, Object[]>} props.byDay      Posts keyed by civil date.
 * @param {string}                props.monthPrefix `YYYY-MM` of the shown month.
 * @param {string}                props.monthLabel  Month and year, already formatted.
 * @param {number}                props.nowMs       Current time in milliseconds.
 * @param {string}                props.writeUrl    Address of "Write a post", or '' when "Write a post" is not offered.
 * @param {?Object}               props.moves       Move controls, or null (see CalendarPost).
 * @param {?Object}               props.proposals   Controls for proposed posts (see CalendarProposal), or null.
 * @return {ReactElement} The list, or an empty message.
 */
export default function ListView( {
	byDay,
	monthPrefix,
	monthLabel,
	nowMs,
	writeUrl,
	moves,
	proposals,
} ) {
	const days = [ ...byDay.keys() ]
		.filter( ( iso ) => iso.startsWith( monthPrefix ) )
		.sort();

	if ( ! days.length ) {
		return (
			<p className="plume-calendar__empty">
				{ sprintf(
					/* translators: %s: month and year, e.g. March 2026. */
					__( 'Nothing scheduled or published in %s.', 'plume-pro' ),
					monthLabel
				) }{ ' ' }
				{ writeUrl && (
					<a href={ writeUrl }>
						{ __( 'Write a post', 'plume-pro' ) }
					</a>
				) }
			</p>
		);
	}

	return (
		<div className="plume-calendar__list">
			{ days.map( ( iso ) => (
				<section key={ iso }>
					<h3 id={ `plume-calendar-day-${ iso }` } tabIndex={ -1 }>
						{ formatCivil( iso, getSettings().formats.date ) }
					</h3>
					<ul className="plume-calendar__posts">
						{ byDay
							.get( iso )
							.map( ( post ) =>
								post.proposal ? (
									<CalendarProposal
										key={ post.id }
										item={ post }
										controls={ proposals }
									/>
								) : (
									<CalendarPost
										key={ post.id }
										post={ post }
										nowMs={ nowMs }
										moves={ moves }
									/>
								)
							) }
					</ul>
				</section>
			) ) }
		</div>
	);
}
