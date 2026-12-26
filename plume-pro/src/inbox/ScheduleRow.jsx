import { __ } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import Badge from '../../../src/shared/Badge';
import { isSafeHref } from '../../../src/shared/safeHref';
import { runsOnText } from './activityText';

/**
 * When the weekly plan runs next.
 *
 * @param {Object} props
 * @param {string} props.iso A UTC time, or '' when there is none.
 * @return {ReactElement} The fact.
 */
function NextRun( { iso } ) {
	if ( ! iso ) {
		return __( 'Time not available', 'plume-pro' );
	}
	if ( Date.parse( iso ) <= Date.now() ) {
		return __( 'Due now', 'plume-pro' );
	}
	return <time dateTime={ iso }>{ runsOnText( iso ) }</time>;
}

/**
 * The weekly plan at the top of Upcoming, with its buttons.
 *
 * The server says which buttons fit: `planChoices` for planning straight away, `canResume` for a paused
 * plan. Skip and Pause need only the plan to be on. Every button is checked again on the server.
 *
 * @param {Object}   props
 * @param {Object}   props.schedule The `schedule` of the upcoming route.
 * @param {string}   props.busy     The action being sent, or ''.
 * @param {Function} props.onAction Called with an action name.
 * @return {ReactElement} The row.
 *
 * @example
 * <ScheduleRow schedule={ runs.schedule } busy={ runs.scheduling } onAction={ act } />
 */
export default function ScheduleRow( { schedule, busy, onAction } ) {
	const on = 'on' === schedule.state;
	const choices = schedule.planChoices ?? [];

	const button = ( action, label, variant = 'secondary' ) => (
		<Button
			key={ action }
			variant={ variant }
			size="small"
			isBusy={ busy === action }
			disabled={ Boolean( busy ) }
			accessibleWhenDisabled
			onClick={ () => onAction( action ) }
		>
			{ label }
		</Button>
	);

	return (
		<li className="plume-activity__row plume-activity__row--schedule">
			<div className="plume-activity__main">
				<p className="plume-activity__title">
					<strong>{ schedule.label }</strong>
					{ ! on && (
						<>
							{ ' ' }
							<Badge variant="muted">
								{ __( 'Paused', 'plume-pro' ) }
							</Badge>
						</>
					) }
				</p>
				<p className="plume-activity__facts">
					{ on && (
						<span>
							<NextRun iso={ schedule.nextRunAt } />{ ' ' }
						</span>
					) }
					{ schedule.running && (
						<span>{ __( 'Running now', 'plume-pro' ) }</span>
					) }
				</p>
				{ schedule.notice && (
					<p className="plume-activity__text plume-activity__error">
						{ schedule.notice }
					</p>
				) }
			</div>
			<div className="plume-activity__actions">
				{ choices.includes( 'overnight' ) &&
					button(
						'plan_overnight',
						__( 'Plan overnight', 'plume-pro' )
					) }
				{ choices.includes( 'now' ) &&
					button( 'plan_now', __( 'Plan now', 'plume-pro' ) ) }
				{ on &&
					( schedule.skipped
						? button(
								'unskip',
								__( 'Undo skip', 'plume-pro' ),
								'tertiary'
							)
						: button(
								'skip',
								__( 'Skip next', 'plume-pro' ),
								'tertiary'
							) ) }
				{ on &&
					button( 'pause', __( 'Pause', 'plume-pro' ), 'tertiary' ) }
				{ ! on &&
					schedule.canResume &&
					button( 'resume', __( 'Resume', 'plume-pro' ) ) }
				{ isSafeHref( schedule.editUrl ) && (
					<Button
						variant="tertiary"
						size="small"
						href={ schedule.editUrl }
					>
						{ __( 'Edit schedule', 'plume-pro' ) }
					</Button>
				) }
			</div>
		</li>
	);
}
