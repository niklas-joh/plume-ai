import { __, sprintf } from '@wordpress/i18n';
import { getSettings } from '@wordpress/date';
import Badge from '../shared/Badge';
import PostStatusBadge from '../shared/PostStatusBadge';
import { buildEditUrl } from '../shared/flowLinks';
import { formatCivil, isMissed } from './dateMath';

/**
 * One post in the calendar: time, title link, status and missed mark.
 *
 * The time is read from the site-local `date`, so it matches the day the post
 * sits on. Status is always text, never colour alone.
 *
 * @param {Object} props
 * @param {Object} props.post  REST post (`context=edit`).
 * @param {number} props.nowMs Current time in milliseconds.
 * @return {ReactElement} A list item.
 */
export default function CalendarPost( { post, nowMs } ) {
	const time = formatCivil( post.date, getSettings().formats.time );
	const missed = isMissed( post, nowMs );

	return (
		<li className="plume-calendar__post">
			<span className="plume-calendar__time">{ time }</span>
			<a
				className="plume-post-title-link"
				href={ buildEditUrl( post.id ) }
			>
				{ post.title?.raw || __( '(no title)', 'plume' ) }
			</a>
			<span className="plume-calendar__marks">
				<PostStatusBadge status={ post.status } />
				{ missed && (
					<Badge variant="missing">
						{ __( 'Missed its time', 'plume' ) }
					</Badge>
				) }
			</span>
			{ missed && (
				<span className="plume-calendar__note">
					{ sprintf(
						/* translators: %s: the time the post was due, e.g. 09:00. */
						__( 'Scheduled for %s', 'plume' ),
						time
					) }
				</span>
			) }
		</li>
	);
}
