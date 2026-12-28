import NextSteps from '../../../shared/NextSteps';
import { SURFACE_ADMIN_CHAT } from '../../../shared/surfaces';
import {
	NEXT_STEP_TRIGGER,
	recordNextStepClick,
} from '../../../shared/telemetry';
import { CHAT_ACTIONS, stepsForAction } from './chatPostActions';
import { useChatHost } from './ChatHost';

/**
 * Next steps under a Chat reply, one group per post the reply was about, then
 * the follow-ups that are about no post in particular.
 *
 * Each group's status line names the post, so repeated labels such as
 * "Open in editor" can be told apart. Not a live region: the steps arrive
 * with the reply, which MessageList already announces. A click is recorded as
 * a `next_step_click` with the action name as its trigger (CHAT_ACTIONS values
 * equal the trigger values).
 *
 * @param {Object}   props
 * @param {Array}    [props.actions]   Post actions (see chatPostActions.js).
 * @param {Array}    [props.followUps] Steps from followUpsForReply().
 * @param {boolean}  [props.isNewest]  Shows the steps for a post that was only read.
 * @param {Function} [props.onPrompt]  Fills the message box with `{ text, post? }`. Without it
 *                                     the steps that need the box are left out.
 * @param {string}   [props.surface]   Screen reported with a click.
 * @return {ReactElement|null} null when there is nothing to offer.
 */
export default function ChatNextSteps( {
	actions,
	followUps = [],
	isNewest = false,
	onPrompt,
	surface = SURFACE_ADMIN_CHAT,
} ) {
	const { isOpenPost } = useChatHost();
	const clickable = ( steps ) =>
		steps.flatMap( ( step ) => {
			if ( ! step.prompt ) {
				return step.href ? [ step ] : [];
			}
			return onPrompt
				? [ { ...step, onClick: () => onPrompt( step.prompt ) } ]
				: [];
		} );

	const groups = ( Array.isArray( actions ) ? actions : [] )
		.filter(
			( action ) => isNewest || CHAT_ACTIONS.POST_READ !== action.action
		)
		.map( ( action ) => {
			const { message, steps } = stepsForAction( action );
			return {
				key: `${ action.action }:${ action.post_id }`,
				trigger: action.action,
				message,
				// Beside a post there is no editor to open for it.
				steps: clickable( steps ).filter(
					( { key } ) =>
						'open_editor' !== key || ! isOpenPost( action.post_id )
				),
			};
		} );
	groups.push( {
		key: 'follow-ups',
		trigger: NEXT_STEP_TRIGGER.CHAT_REPLY,
		steps: clickable( followUps ),
	} );
	const shown = groups.filter( ( group ) => group.steps.length );

	if ( ! shown.length ) {
		return null;
	}

	return (
		<div className="plume-bubble__next-steps">
			{ shown.map( ( group ) => (
				<NextSteps
					key={ group.key }
					message={ group.message }
					steps={ group.steps }
					buttonClassName="plume-next-step-chip"
					onStepClick={ ( step ) =>
						recordNextStepClick(
							surface,
							step.track ?? step.key,
							group.trigger
						)
					}
				/>
			) ) }
		</div>
	);
}
