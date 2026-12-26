import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Search, X, Loader2 } from 'lucide-react';
import NextSteps from '../../../shared/NextSteps';
import { CHAT_ACTIONS, stepsForAction } from './chatPostActions';
import executePlan from './executePlan';
import { SURFACE_ADMIN_CHAT } from '../../../shared/surfaces';
import { recordNextStepClick } from '../../../shared/telemetry';

/** The four fields of a proposal, in the order the card shows them. */
const FIELDS = [
	{ key: 'meta_title', label: __( 'Meta title', 'plume' ), rows: 1 },
	{ key: 'og_description', label: __( 'Description', 'plume' ), rows: 3 },
	{ key: 'excerpt', label: __( 'Excerpt', 'plume' ), rows: 3 },
	{ key: 'alt_text', label: __( 'Image alt text', 'plume' ), rows: 2 },
];

/**
 * Why a field was not saved, in words a site owner understands. Keys match the
 * reason codes of SeoModule::apply_for_post().
 */
const SKIPPED_REASONS = {
	image_missing: __( 'the featured image could not be found', 'plume' ),
	cannot_edit_image: __( 'you are not allowed to edit the image', 'plume' ),
	cannot_edit_field: __( 'you are not allowed to edit this field', 'plume' ),
	save_failed: __( 'it could not be saved', 'plume' ),
};

/**
 * Inline approval card for SEO details the assistant proposes for a post.
 *
 * Shown when the site's permission list says the assistant asks before writing SEO
 * details. The four fields can be edited before applying. Applying writes them to the
 * post; dismissing discards the proposal. Administrators also get Always allow, which
 * approves this proposal and lets the assistant write SEO details without asking.
 *
 * @param {Object}   props
 * @param {Object}   props.plan                    Pending plan from the REST response.
 * @param {string}   props.plan.id                 Plan identifier, used to call the execute endpoint.
 * @param {number}   props.plan.post_id            Post the details are for.
 * @param {string}   [props.plan.post_type]        Post type.
 * @param {string}   [props.plan.post_title]       Post title shown on the card.
 * @param {string}   [props.plan.meta_title]       Proposed meta title.
 * @param {string}   [props.plan.og_description]   Proposed description.
 * @param {string}   [props.plan.excerpt]          Proposed excerpt.
 * @param {string}   [props.plan.alt_text]         Proposed featured image alt text.
 * @param {boolean}  [props.plan.can_always_allow] Whether the signed-in user may change what the assistant does without asking. Shows the Always allow button.
 * @param {Function} props.onDismiss               Called when the user dismisses the card; the parent discards the plan on the server.
 * @param {Function} [props.execute]               Applies the plan, `( plan, data )`; resolves with the server's answer.
 * @param {string}   [props.surface]               Screen reported with a next-step click.
 * @param {?string}  [props.blockedReason]         Why the plan cannot be applied yet. Turns the apply buttons off and is shown.
 * @param {?string}  [props.note]                  Extra line shown under the post title.
 * @param {Function} [props.onApplied]             Called with the reply after the details are saved.
 * @param {Function} [props.onPrompt]              Fills the message box, for the next steps that need it.
 * @return {ReactElement}
 *
 * @example
 * <SeoPlanCard plan={ pending_plan } onDismiss={ () => clearPlan() } />
 */
export default function SeoPlanCard( {
	plan,
	onDismiss,
	execute = executePlan,
	surface = SURFACE_ADMIN_CHAT,
	blockedReason = null,
	note = null,
	onApplied,
	onPrompt,
} ) {
	const [ values, setValues ] = useState( () =>
		Object.fromEntries(
			FIELDS.map( ( { key } ) => [ key, plan[ key ] ?? '' ] )
		)
	);
	const [ isExecuting, setIsExecuting ] = useState( false );
	const [ result, setResult ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ allowedAlways, setAllowedAlways ] = useState( false );

	/**
	 * Apply the proposal, and optionally let the assistant write SEO details without asking.
	 *
	 * @param {boolean} alwaysAllow Also switch this kind of change to approve all.
	 */
	async function handleConfirm( alwaysAllow = false ) {
		setIsExecuting( true );
		setError( null );
		try {
			const response = await execute( plan, {
				...values,
				always_allow: alwaysAllow || undefined,
			} );
			setResult( response );
			onApplied?.( response );
			// Only say so when the server confirms it changed the list.
			setAllowedAlways( alwaysAllow && !! response.permissions );
		} catch ( err ) {
			setError(
				err?.message ??
					__( 'Something went wrong. Please try again.', 'plume' )
			);
		} finally {
			setIsExecuting( false );
		}
	}

	if ( result ) {
		const done = stepsForAction(
			result.post_action ?? {
				action: CHAT_ACTIONS.SEO_APPLIED,
				post_id: result.post_id,
				post_type: plan.post_type ?? 'post',
				title: plan.post_title,
				edit_url: result.edit_url,
			}
		);
		const skipped = Object.entries( result.skipped ?? {} );
		// Nothing was written, so neither a success line nor next steps apply.
		const nothingSaved = skipped.length > 0 && result.updated?.length === 0;
		return (
			<div className="plume-plan-card plume-plan-card--done">
				{ ! nothingSaved && (
					<span className="plume-plan-card__done-text">
						{ done.message }
					</span>
				) }
				{ skipped.map( ( [ field, reason ] ) => (
					<span key={ field } className="plume-plan-card__done-text">
						{ sprintf(
							/* translators: 1: field name such as "Image alt text", 2: the reason it was not saved. */
							__( '%1$s was not saved: %2$s.', 'plume' ),
							FIELDS.find( ( f ) => f.key === field )?.label ??
								field,
							SKIPPED_REASONS[ reason ] ??
								SKIPPED_REASONS.save_failed
						) }
					</span>
				) ) }
				{ allowedAlways && (
					<span className="plume-plan-card__done-text">
						{ __(
							'From now on the assistant makes this kind of change without asking. You can change that in Settings.',
							'plume'
						) }
					</span>
				) }
				{ ! nothingSaved && (
					<NextSteps
						className="plume-next-steps--inline"
						buttonClassName="plume-btn plume-btn--ghost plume-btn--sm"
						steps={ done.steps.map( ( step ) =>
							step.prompt && onPrompt
								? {
										...step,
										onClick: () => onPrompt( step.prompt ),
									}
								: step
						) }
						onStepClick={ ( step ) =>
							recordNextStepClick(
								surface,
								step.track ?? step.key,
								CHAT_ACTIONS.SEO_APPLIED
							)
						}
					/>
				) }
			</div>
		);
	}

	return (
		<div className="plume-plan-card">
			<div className="plume-plan-card__header">
				<Search size={ 13 } strokeWidth={ 1.5 } />
				<span className="plume-plan-card__label">
					{ __( 'Proposed SEO details', 'plume' ) }
				</span>
				<button
					className="plume-btn plume-btn--ghost plume-btn--icon plume-plan-card__dismiss"
					onClick={ onDismiss }
					aria-label={ __( 'Dismiss plan', 'plume' ) }
					type="button"
				>
					<X size={ 12 } strokeWidth={ 1.5 } />
				</button>
			</div>

			<div className="plume-plan-card__body">
				{ plan.post_title && (
					<p className="plume-plan-card__title">
						{ plan.post_title }
					</p>
				) }
				{ note && <p className="plume-plan-card__note">{ note }</p> }
				{ FIELDS.map( ( { key, label, rows } ) => (
					<label
						key={ key }
						htmlFor={ `plume-seo-plan-${ plan.id }-${ key }` }
						className="plume-plan-card__field"
					>
						<span>{ label }</span>
						<textarea
							id={ `plume-seo-plan-${ plan.id }-${ key }` }
							value={ values[ key ] }
							onChange={ ( e ) =>
								setValues( ( current ) => ( {
									...current,
									[ key ]: e.target.value,
								} ) )
							}
							rows={ rows }
							className="plume-input"
						/>
					</label>
				) ) }
			</div>

			{ error && <p className="plume-plan-card__error">{ error }</p> }
			{ blockedReason && (
				<p className="plume-plan-card__note">{ blockedReason }</p>
			) }

			<div className="plume-plan-card__actions">
				<button
					className="plume-btn plume-btn--primary plume-btn--sm"
					onClick={ () => handleConfirm( false ) }
					disabled={ isExecuting || !! blockedReason }
					type="button"
				>
					{ isExecuting ? (
						<Loader2
							size={ 12 }
							strokeWidth={ 1.5 }
							className="plume-spinner"
						/>
					) : (
						__( 'Apply SEO details', 'plume' )
					) }
				</button>
				{ plan.can_always_allow && (
					<button
						className="plume-btn plume-btn--ghost plume-btn--sm"
						onClick={ () => handleConfirm( true ) }
						disabled={ isExecuting || !! blockedReason }
						title={ __(
							'Approve this and let the assistant write SEO details without asking from now on.',
							'plume'
						) }
						type="button"
					>
						{ __( 'Always allow', 'plume' ) }
					</button>
				) }
			</div>
		</div>
	);
}
