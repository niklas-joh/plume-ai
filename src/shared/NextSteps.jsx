import { __ } from '@wordpress/i18n';
import './next-steps.css';

/**
 * Row of follow-up actions shown after a result, so a flow never dead-ends.
 *
 * Steps without an `href` or `onClick` are dropped. That lets callers pass
 * buildFlowUrl() results straight in, and a link to an unavailable screen
 * disappears instead of rendering as a dead button.
 *
 * Purely visual: it is not a live region. A message that must be announced
 * goes through a status region that is already mounted (see PostListTable),
 * because a live region inserted together with its text is often not read.
 *
 * @param {Object} props
 * @param {string} [props.message]          Short visible status line (no role).
 * @param {Array}  props.steps              `[{ key, label, href?, onClick?, primary?, newTab? }]`.
 * @param {string} [props.buttonClassName]  Class for non-primary steps. Default 'button'.
 * @param {string} [props.primaryClassName] Class for the primary step. Default 'button button-primary'.
 * @param {string} [props.className]        Extra wrapper class.
 * @return {ReactElement|null} null when no step survives filtering and there is no message.
 *
 * @example
 * <NextSteps
 *     steps={ [
 *         { key: 'seo', label: __( 'Write SEO fields', 'plume' ), href: buildFlowUrl( 'seo', id ) },
 *     ] }
 * />
 */
export default function NextSteps( {
	message,
	steps,
	buttonClassName = 'button',
	primaryClassName = 'button button-primary',
	className = '',
} ) {
	const shown = steps.filter( ( step ) => step.href || step.onClick );

	if ( ! shown.length && ! message ) {
		return null;
	}

	return (
		<div
			className={ `plume-next-steps${ className ? ` ${ className }` : '' }` }
			role="group"
			aria-label={ __( 'Next steps', 'plume' ) }
		>
			{ message && (
				<p className="plume-next-steps__message">{ message }</p>
			) }
			{ shown.length > 0 && (
				<div className="plume-next-steps__actions">
					{ shown.map( ( step ) => {
						const stepClass = step.primary
							? primaryClassName
							: buttonClassName;
						if ( step.href ) {
							return (
								<a
									key={ step.key }
									className={ stepClass }
									href={ step.href }
									{ ...( step.newTab
										? {
												target: '_blank',
												rel: 'noreferrer',
											}
										: {} ) }
								>
									{ step.label }
									{ step.newTab && ' ' }
									{ step.newTab && (
										<span className="screen-reader-text">
											{ __(
												'(opens in a new tab)',
												'plume'
											) }
										</span>
									) }
								</a>
							);
						}
						return (
							<button
								key={ step.key }
								type="button"
								className={ stepClass }
								onClick={ step.onClick }
							>
								{ step.label }
							</button>
						);
					} ) }
				</div>
			) }
		</div>
	);
}
