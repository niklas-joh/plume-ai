import { useId } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Check } from 'lucide-react';
import { isSafeHref, recordHomeClick } from './homeLinks';
import './home-setup.css';

/**
 * "Get set up": the steps that make Plume work for the site, ticked from site state.
 *
 * Nothing here asks the person to tick anything. A step is done when Plume can see that
 * it is, so the card is also the proof. It shows only while a step remains and until the
 * person hides it, and it can be hidden at any time.
 *
 * @param {Object}   props
 * @param {Object[]} props.steps   From buildSteps(): `id`, `label`, `done`, `url`, `step`, `actionId`.
 * @param {boolean}  props.hidden  Whether the person has hidden the card.
 * @param {Function} props.onHide  Called when Hide is pressed.
 * @param {Function} props.onOpen  Called with a step when its link is followed.
 * @return {ReactElement|null} The card, or nothing when there is nothing left to do.
 *
 * @example
 * <SetupSteps steps={ steps } hidden={ prefs.setupHidden } onHide={ hide } onOpen={ open } />
 */
export default function SetupSteps( { steps, hidden, onHide, onOpen } ) {
	const headingId = useId();
	const done = steps.filter( ( step ) => step.done ).length;

	if ( hidden || steps.length === 0 || done === steps.length ) {
		return null;
	}

	return (
		<section className="plume-home-setup" aria-labelledby={ headingId }>
			<div className="plume-home-setup__head">
				<h2
					id={ headingId }
					className="plume-dash-section-title plume-home-setup__title"
				>
					{ __( 'Get set up', 'plume' ) }
				</h2>
				<p className="plume-home-setup__count">
					{ sprintf(
						/* translators: 1: steps done, 2: total steps. */
						__( '%1$s of %2$s done', 'plume' ),
						done.toLocaleString(),
						steps.length.toLocaleString()
					) }
				</p>
				<button
					type="button"
					className="plume-home-setup__hide"
					onClick={ onHide }
				>
					{ __( 'Hide', 'plume' ) }
				</button>
			</div>
			<p className="plume-home-setup__hint">
				{ __(
					'Plume checks your site as you go and ticks steps off for you.',
					'plume'
				) }
			</p>
			<ol className="plume-home-setup__list">
				{ steps.map( ( step ) => (
					<li
						key={ step.id }
						className={ `plume-home-setup__step${
							step.done ? ' plume-home-setup__step--done' : ''
						}` }
					>
						<span
							className="plume-home-setup__mark"
							aria-hidden="true"
						>
							{ step.done && <Check size={ 12 } /> }
						</span>
						{ ! step.done && isSafeHref( step.url ) ? (
							<a
								href={ step.url }
								className="plume-home-setup__label"
								onClick={ () => {
									recordHomeClick( step.step );
									onOpen( step );
								} }
							>
								{ step.label }
							</a>
						) : (
							<span className="plume-home-setup__label">
								{ step.label }
							</span>
						) }
						{ step.done && (
							<span className="screen-reader-text">
								{ __( 'Done', 'plume' ) }
							</span>
						) }
					</li>
				) ) }
			</ol>
		</section>
	);
}
