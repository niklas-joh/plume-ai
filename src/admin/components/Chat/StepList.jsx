import { __, _n, sprintf } from '@wordpress/i18n';
import { Check, ChevronRight, Loader2, X } from 'lucide-react';
import { STEP_STATUS } from '../../../shared/stream/useStreamingRun';

/**
 * One row of the list: an icon for its state, then its label.
 *
 * @param {Object} props
 * @param {string} props.label  What the step does.
 * @param {string} props.status `running`, `done` or `error`.
 * @return {ReactElement} The row.
 */
function StepRow( { label, status } ) {
	let icon = (
		<Check
			size={ 14 }
			strokeWidth={ 2 }
			className="plume-steps__icon"
			aria-hidden="true"
		/>
	);
	if ( status === STEP_STATUS.RUNNING ) {
		icon = (
			<Loader2
				size={ 14 }
				strokeWidth={ 1.5 }
				className="plume-steps__icon plume-spinner"
				aria-hidden="true"
			/>
		);
	} else if ( status === STEP_STATUS.ERROR ) {
		icon = (
			<X
				size={ 14 }
				strokeWidth={ 2 }
				className="plume-steps__icon"
				aria-hidden="true"
			/>
		);
	}
	return (
		<li className={ `plume-steps__step is-${ status }` }>
			{ icon }
			<span className="plume-steps__label">{ label }</span>
			{ status === STEP_STATUS.ERROR && (
				<span className="screen-reader-text">
					{ __( '(did not work)', 'plume' ) }
				</span>
			) }
		</li>
	);
}

/**
 * The steps the assistant took, one row per tool call.
 *
 * While a reply is on its way (`live`), the rows show as an open list that grows
 * as each step starts and gets a tick or a cross when it ends. On a finished
 * reply they fold into a native disclosure, "Finished 3 steps", which the
 * browser makes keyboard and screen reader friendly. The live list is not a
 * live region: MessageList's status region already announces each step.
 *
 * @param {Object}  props
 * @param {Array<{key: string, label: string, status: string}|{tool: string, label: string, ok: boolean}>} props.steps
 *   Steps in order. Live shape (`key`, `label`, `status`) is used while a reply streams;
 *   stored shape (`tool`, `label`, `ok`) is used when rendering a finished reply from history.
 * @param {boolean} [props.live] Whether the reply is still being worked on.
 * @return {?ReactElement} The list, or null when there are no steps.
 *
 * @example
 * <StepList steps={ message.steps } />
 * <StepList live steps={ run.steps } />
 */
export default function StepList( { steps, live = false } ) {
	if ( ! Array.isArray( steps ) || steps.length === 0 ) {
		return null;
	}
	const rows = steps.map( ( step, i ) => (
		<StepRow
			key={ step.key ?? i }
			label={ step.label }
			status={
				step.status ??
				( step.ok === false ? STEP_STATUS.ERROR : STEP_STATUS.DONE )
			}
		/>
	) );

	if ( live ) {
		return <ul className="plume-steps plume-steps--live">{ rows }</ul>;
	}

	return (
		<details className="plume-steps">
			<summary className="plume-steps__summary">
				<ChevronRight
					size={ 14 }
					strokeWidth={ 1.5 }
					className="plume-steps__chevron"
					aria-hidden="true"
				/>
				{ sprintf(
					/* translators: %d: number of steps the assistant took. */
					_n(
						'Finished %d step',
						'Finished %d steps',
						steps.length,
						'plume'
					),
					steps.length
				) }
			</summary>
			<ul className="plume-steps__list">{ rows }</ul>
		</details>
	);
}
