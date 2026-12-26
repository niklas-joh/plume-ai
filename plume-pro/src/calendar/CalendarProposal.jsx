import { __, sprintf } from '@wordpress/i18n';
import { getSettings } from '@wordpress/date';
import { Button } from '@wordpress/components';
import Badge from '../../../src/shared/Badge';
import { formatCivil } from './dateMath';
import ProposalDate from './ProposalDate';

/**
 * One post a background run proposes to schedule, shown on its day.
 *
 * It is dashed and says "Waiting for you" in words. Nothing is decided here: "Review" opens the same
 * review panel Activity uses, and "Change date" moves the proposal. The time is the site's own clock,
 * read straight from the string the server sent.
 *
 * @param {Object}   props
 * @param {Object}   props.item           `{ proposal }` entry built by the calendar.
 * @param {Object}   props.controls       `{ busy, minLeadMinutes, onReview, onReschedule }`.
 * @return {ReactElement} A list item.
 */
export default function CalendarProposal( { item, controls } ) {
	const { proposal } = item;
	const title = proposal.title || proposal.summary;
	const time = formatCivil(
		proposal.scheduledFor,
		getSettings().formats.time
	);

	return (
		<li
			className="plume-calendar__post plume-calendar__post--proposal"
			data-plume-proposal-id={ proposal.id }
		>
			<span className="plume-calendar__time">{ time }</span>
			<span className="plume-post-title-link">{ title }</span>
			<span className="plume-calendar__marks">
				<Badge variant={ proposal.datePassed ? 'missing' : 'partial' }>
					{ proposal.datePassed
						? __( 'Pick a new date', 'plume-pro' )
						: __( 'Waiting for you', 'plume-pro' ) }
				</Badge>
			</span>
			<span className="plume-calendar__note">
				{ sprintf(
					/* translators: %s: name of the task that proposed the post. */
					__( 'Proposed by %s', 'plume-pro' ),
					proposal.run.skill
				) }
			</span>
			<Button
				className="plume-calendar__review"
				variant="secondary"
				size="small"
				disabled={ controls.busy }
				accessibleWhenDisabled
				onClick={ () => controls.onReview( proposal.id ) }
			>
				{ __( 'Review', 'plume-pro' ) }
				<span className="screen-reader-text">
					{ ' ' }
					{ sprintf(
						/* translators: %s: post title. */
						__( 'proposed post %s', 'plume-pro' ),
						title
					) }
				</span>
			</Button>
			<ProposalDate
				key={ `${ proposal.scheduledFor }|${ proposal.datePassed }` }
				proposal={ proposal }
				busy={ controls.busy }
				minLeadMinutes={ controls.minLeadMinutes }
				onSave={ ( local ) =>
					controls.onReschedule( proposal.id, local )
				}
			/>
		</li>
	);
}
