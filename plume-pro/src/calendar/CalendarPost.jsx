import { __, sprintf } from '@wordpress/i18n';
import { getSettings } from '@wordpress/date';
import Badge from '../../../src/shared/Badge';
import PostStatusBadge from '../../../src/shared/PostStatusBadge';
import { buildEditUrl } from '../../../src/shared/flowLinks';

function buildEditUrlWithChat( postId ) {
	const base = buildEditUrl( postId );
	if ( ! base ) return base;
	const url = new URL( base, window.location.href );
	url.searchParams.set( 'plume_chat', '1' );
	return url.href;
}
import { formatCivil, isMissed } from './dateMath';
import { getDragProps, isMovable } from './moves';
import PostActions from './PostActions';

/**
 * One post in the calendar: time, title link, status and missed mark.
 *
 * The time is read from the site-local `date`, so it matches the day the post
 * sits on. Status is always text, never colour alone. A planned draft is marked
 * "To review", and its link also opens the chat beside it.
 *
 * @param {Object} props
 * @param {Object}    props.post      REST post (`context=edit`).
 * @param {number}    props.nowMs     Current time in milliseconds.
 * @param {?Object}   props.moves     Move controls, or null when the user cannot move posts:
 *                                    `{ busy, minLeadMinutes, dragId, onAction, onDragStart, onDragEnd }`.
 *                                    A scheduled post or draft gets the "Change date" popover.
 * @param {boolean}   props.draggable Whether the row can also be dragged (month grid only).
 * @return {ReactElement} A list item.
 */
export default function CalendarPost( {
	post,
	nowMs,
	moves = null,
	draggable = false,
} ) {
	const time = formatCivil( post.date, getSettings().formats.time );
	const missed = isMissed( post, nowMs );
	const toReview = 'draft' === post.status && post.plume_planned;

	const movable = null !== moves && isMovable( post );
	const dragging = movable && moves.dragId === post.id;
	const dragProps = getDragProps( post, moves, movable && draggable );

	return (
		<li
			className={ `plume-calendar__post${ dragging ? ' is-dragging' : '' }` }
			data-plume-post-id={ post.id }
			draggable={ dragProps.draggable }
			onDragStart={ dragProps.onDragStart }
			onDragEnd={ dragProps.onDragEnd }
		>
			<span className="plume-calendar__time">{ time }</span>
			<a
				className="plume-post-title-link"
				href={ toReview ? buildEditUrlWithChat( post.id ) : buildEditUrl( post.id ) }
			>
				{ post.title?.raw || __( '(no title)', 'plume-pro' ) }
			</a>
			<span className="plume-calendar__marks">
				<PostStatusBadge status={ post.status } />
				{ toReview && (
					<Badge variant="partial">
						{ __( 'To review', 'plume-pro' ) }
					</Badge>
				) }
				{ missed && (
					<Badge variant="missing">
						{ __( 'Missed its time', 'plume-pro' ) }
					</Badge>
				) }
			</span>
			{ movable && (
				<PostActions
					key={ `${ post.status }|${ post.date }` }
					post={ post }
					missed={ missed }
					busy={ moves.busy }
					minLeadMinutes={ moves.minLeadMinutes }
					onAction={ ( action, local ) =>
						moves.onAction( post, action, local )
					}
				/>
			) }
			{ missed && (
				<span className="plume-calendar__note">
					{ sprintf(
						/* translators: %s: the time the post was due, e.g. 09:00. */
						__( 'Scheduled for %s', 'plume-pro' ),
						time
					) }
				</span>
			) }
		</li>
	);
}
