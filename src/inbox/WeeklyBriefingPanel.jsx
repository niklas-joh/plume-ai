import { __, sprintf } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';
import { Button, Notice, ToggleControl } from '@wordpress/components';
import { dateI18n } from '@wordpress/date';
import { dateTimeText } from './activityText';
import { useWeeklyBriefing } from './useWeeklyBriefing';

/**
 * The weekly briefing card at the top of Activity.
 *
 * Off by default. Switching it on asks the server whether the text would be written on an AI key of the
 * site's own or a provider connected in WordPress, and the server answers with a plain sentence when it would not.
 * The switch is never disabled from a guess: the site's route can change without anyone visiting this
 * screen, so the server decides, and the notice here is only a hint. There is no upgrade text on this card.
 *
 * @param {Object}  props
 * @param {?Object} props.initial The state the page was given, or null (the card is then not shown).
 * @return {?ReactElement} The card, or nothing for someone who may not change the switch.
 */
export default function WeeklyBriefingPanel( { initial } ) {
	const { state, busy, error, started, setEnabled, runNow } =
		useWeeklyBriefing( initial );

	if ( ! state ) {
		return null;
	}

	const change = async ( enabled ) => {
		const accepted = await setEnabled( enabled );
		if ( ! accepted ) {
			return;
		}
		speak(
			enabled
				? __( 'Weekly briefing switched on.', 'plume' )
				: __( 'Weekly briefing switched off.', 'plume' ),
			'polite'
		);
	};

	let status = '';
	if ( state.enabled && state.running ) {
		status = __( 'A briefing is being prepared.', 'plume' );
	} else if ( state.enabled && state.nextRunAt ) {
		status = sprintf(
			/* translators: 1: weekday, 2: date and time of the next briefing. */
			__( 'Next briefing: %1$s %2$s.', 'plume' ),
			dateI18n( 'l', state.nextRunAt ),
			dateTimeText( state.nextRunAt )
		);
	} else if ( state.enabled && state.stopped ) {
		status = __( 'Stopped. Switch off and on to schedule again.', 'plume' );
	}

	return (
		<section
			className="plume-weekly-briefing"
			aria-labelledby="plume-weekly-briefing-title"
		>
			<h2 id="plume-weekly-briefing-title">
				{ __( 'Weekly briefing', 'plume' ) }
			</h2>
			<p>
				{ __(
					'Every Monday morning Plume looks over your site and proposes one post for your calendar. Nothing is scheduled or published until you approve it.',
					'plume'
				) }
			</p>
			<p className="plume-weekly-briefing__disclosure">
				{ __(
					'Each week Plume sends your category names, the titles of your recent public posts and your writing voice settings to your AI provider, then the title it chose to write the post. That is two requests a week, billed to your own provider account, and "Run it now" makes the same two.',
					'plume'
				) }
			</p>
			<ToggleControl
				__nextHasNoMarginBottom
				label={ __( 'Weekly briefing', 'plume' ) }
				checked={ state.enabled }
				disabled={ busy }
				onChange={ change }
			/>
			{ ! state.enabled && 'managed' === state.route && (
				<Notice status="info" isDismissible={ false }>
					{ __(
						"This needs an AI key of your own, or a provider connected in WordPress. Plume's included credits are not used for background work yet.",
						'plume'
					) }
				</Notice>
			) }
			{ ! state.enabled && state.offReason && (
				<Notice status="warning" isDismissible={ false }>
					{ state.offReason }
				</Notice>
			) }
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ status && (
				<p className="plume-weekly-briefing__status">{ status }</p>
			) }
			{ state.enabled && (
				<Button
					variant="secondary"
					onClick={ runNow }
					disabled={ busy || state.running }
					isBusy={ busy }
				>
					{ __( 'Run it now', 'plume' ) }
				</Button>
			) }
			{ started && (
				<p className="plume-weekly-briefing__status" role="status">
					{ __(
						'Started. It shows under Running now, and the post it proposes appears under Needs your review.',
						'plume'
					) }
				</p>
			) }
		</section>
	);
}
