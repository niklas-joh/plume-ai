import NextSteps from '../../../shared/NextSteps';
import { SURFACE_ADMIN_CHAT } from '../../../shared/surfaces';
import { recordNextStepClick } from '../../../shared/telemetry';
import { stepsForAction } from './chatPostActions';

/**
 * Next steps under a Chat reply, one group per post the reply changed.
 *
 * Each group's status line names the post, so repeated labels such as
 * "Open in editor" can be told apart. Not a live region: the steps arrive
 * with the reply, which MessageList already announces. A click is recorded as
 * a `next_step_click` with the action name as its trigger (CHAT_ACTIONS values
 * equal the trigger values).
 *
 * @param {Object} props
 * @param {Array}  [props.actions] Post actions (`{ action, post_id, post_type?, title?, edit_url? }`).
 * @param {string} [props.surface] Screen reported with a click.
 * @return {ReactElement|null} null when there is nothing to offer.
 */
export default function ChatNextSteps( {
	actions,
	surface = SURFACE_ADMIN_CHAT,
} ) {
	const groups = ( Array.isArray( actions ) ? actions : [] )
		.map( ( action ) => ( {
			key: `${ action.action }:${ action.post_id }`,
			trigger: action.action,
			...stepsForAction( action ),
		} ) )
		.filter( ( group ) => group.steps.some( ( step ) => step.href ) );

	if ( ! groups.length ) {
		return null;
	}

	return (
		<div className="plume-bubble__next-steps">
			{ groups.map( ( group ) => (
				<NextSteps
					key={ group.key }
					message={ group.message }
					steps={ group.steps }
					buttonClassName="plume-btn plume-btn--ghost plume-btn--sm"
					onStepClick={ ( step ) =>
						recordNextStepClick( surface, step.key, group.trigger )
					}
				/>
			) ) }
		</div>
	);
}
