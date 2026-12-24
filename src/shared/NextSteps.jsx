import { Button } from '@wordpress/components';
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
 * @param {string} [props.buttonClassName]  Class for non-primary steps.
 * @param {string} [props.primaryClassName] Class for the primary step. With neither
 *                                          class the steps are WordPress `Button`s;
 *                                          with either one they are plain links and
 *                                          buttons with these classes.
 * @param {string} [props.className]        Extra wrapper class.
 * @param {Function} [props.onStepClick]    Called with the step object on click (and
 *                                          on middle-click for links). For button steps
 *                                          it runs before the step's own `onClick`; on
 *                                          the anchor (href) path a step's own `onClick`
 *                                          is ignored. Errors are swallowed, so it can
 *                                          never block navigation. "Open in new tab" from
 *                                          the context menu fires no event and is not
 *                                          reported.
 * @return {ReactElement|null} null when no step survives filtering and there is no message.
 *
 * @example
 * <NextSteps
 *     steps={ [
 *         { key: 'seo', label: __( 'Write SEO fields', 'plume' ), href: buildFlowUrl( 'seo', id ) },
 *     ] }
 * />
 *
 * @example
 * <NextSteps
 *     steps={ steps }
 *     onStepClick={ ( step ) =>
 *         recordNextStepClick( SURFACE_ADMIN_CHAT, step.key, NEXT_STEP_TRIGGER.POST_CREATED )
 *     }
 * />
 */
export default function NextSteps( {
	message,
	steps,
	buttonClassName,
	primaryClassName,
	className = '',
	onStepClick,
} ) {
	const shown = steps.filter( ( step ) => step.href || step.onClick );
	// A core Button adds classes of its own, which would change the Chat rows
	// that pass theirs in.
	const useCoreButtons = ! buttonClassName && ! primaryClassName;

	const report = ( step ) => {
		try {
			onStepClick( step );
		} catch {
			// Reporting a click must never stop the click itself.
		}
	};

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
						const look = useCoreButtons
							? {
									variant: step.primary
										? 'primary'
										: 'secondary',
									size: 'compact',
								}
							: {
									className: step.primary
										? ( primaryClassName ??
											'button button-primary' )
										: ( buttonClassName ?? 'button' ),
								};
						if ( step.href ) {
							const Link = useCoreButtons ? Button : 'a';
							return (
								<Link
									key={ step.key }
									{ ...look }
									href={ step.href }
									{ ...( onStepClick
										? {
												onClick: () => report( step ),
												// Middle-click opens a new tab; right-click (button 2) also fires auxclick.
												onAuxClick: ( event ) => {
													if ( event.button === 1 ) {
														report( step );
													}
												},
											}
										: {} ) }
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
								</Link>
							);
						}
						const Action = useCoreButtons ? Button : 'button';
						return (
							<Action
								key={ step.key }
								type="button"
								{ ...look }
								onClick={
									onStepClick
										? ( event ) => {
												report( step );
												step.onClick( event );
											}
										: step.onClick
								}
							>
								{ step.label }
							</Action>
						);
					} ) }
				</div>
			) }
		</div>
	);
}
