import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import CreditActions from '../../shared/CreditActions';
import { DEFAULT_WEBSITE_URL } from '../../shared/constants';
import { useContentGaps } from '../../shared/contentGaps';
import { formatCreditsReset } from '../../shared/credits';
import { NEXT_STEP } from '../../shared/telemetry';
import { pickFirstResult } from './firstResultState';

// Written in describeResult()'s chat action and on the render's secondary link.
const OPEN_CHAT_LABEL = __( 'Open Chat →', 'plume' );

/**
 * Heading, facts and actions for each first-result state.
 *
 * @param {Object} result pickFirstResult() output.
 * @param {Object} urls   `{ chat, generator }`.
 * @return {{heading: string, facts: Array<ReactNode>, action: ?{href: string, label: string, step: string}, chat: boolean}} Copy.
 *         `action.step` is the NEXT_STEP value the link is recorded as.
 */
function describeResult( result, urls ) {
	const generator = urls.generator
		? { href: urls.generator, label: '', step: NEXT_STEP.GENERATOR }
		: null;
	const chat = urls.chat
		? { href: urls.chat, label: OPEN_CHAT_LABEL, step: NEXT_STEP.CHAT }
		: null;

	switch ( result.kind ) {
		case 'seo':
			return {
				heading: __( "Here's a first quick win", 'plume' ),
				facts: [
					sprintf(
						/* translators: %s: number of posts, e.g. "14". */
						_n(
							'%s of your posts is missing an SEO title or meta description.',
							'%s of your posts are missing an SEO title or meta description.',
							result.count,
							'plume'
						),
						result.count.toLocaleString()
					),
					<span key="start" className="plume-ob-result__post">
						{ sprintf(
							/* translators: %s: post title. */
							__( 'Start with “%s”.', 'plume' ),
							result.title || __( '(no title)', 'plume' )
						) }
					</span>,
					// Generating needs credits, so the promise waits until there are some.
					result.outOfCredits
						? null
						: __(
								'Plume suggests a title and description for you to review. Nothing changes until you apply it.',
								'plume'
							),
				].filter( Boolean ),
				action: {
					href: result.href,
					label: __( 'Write SEO fields for this post →', 'plume' ),
					step: NEXT_STEP.SEO,
				},
				chat: false,
			};
		case 'no_gaps':
			return {
				heading: result.allClear
					? __( 'Your posts are in good shape', 'plume' )
					: __( "Let's write something new", 'plume' ),
				facts: [
					result.allClear && 1 === result.total
						? __(
								'Your post already has an SEO title and meta description.',
								'plume'
							)
						: null,
					result.allClear && 1 !== result.total
						? sprintf(
								/* translators: %s: number of posts, e.g. "14". */
								_n(
									'All %s post already has an SEO title and meta description.',
									'All %s posts already have an SEO title and meta description.',
									result.total,
									'plume'
								),
								result.total.toLocaleString()
							)
						: null,
					__(
						'Give Plume a topic and it drafts a post for you to edit.',
						'plume'
					),
				].filter( Boolean ),
				action: generator && {
					...generator,
					label: __( 'Draft a new post →', 'plume' ),
				},
				chat: true,
			};
		case 'no_posts':
			return {
				heading: __( "Let's write your first post", 'plume' ),
				facts: [
					__(
						'Your site has no posts yet. Give Plume a topic and it drafts one for you to edit.',
						'plume'
					),
				],
				action: generator && {
					...generator,
					label: __( 'Write your first post →', 'plume' ),
				},
				chat: true,
			};
		default:
			// 'loading' and 'unavailable'. While loading the heading is neutral:
			// it already has focus, and a later text change is not announced.
			return {
				heading:
					result.kind === 'unavailable'
						? __( "You're all set", 'plume' )
						: __( 'Your next step', 'plume' ),
				facts:
					result.kind === 'unavailable'
						? [
								__(
									'Plume - Write and Design is ready to use.',
									'plume'
								),
							]
						: [],
				action: result.kind === 'unavailable' ? chat : null,
				chat: false,
			};
	}
}

/**
 * Last onboarding screen: one quick win on the user's own posts.
 *
 * Reads the content gaps (one local GET, no AI call, so no credits are spent
 * here) and hands the user to the SEO screen opened on one post, or to the
 * Generator or Chat when there is no such post. The step's <h2> takes
 * focus on arrival (OnboardingPage); it stays mounted while the result loads.
 *
 * @param {Object}   props
 * @param {string}   props.connection      `'plugin'` or `'own_key'`.
 * @param {string}   props.apiTierLabel    "Using Plugin API (free tier)." or the own-key line.
 * @param {boolean}  props.registered      False while managed registration is still finishing.
 * @param {Object}   props.urls            `{ chat, generator }` screen URLs.
 * @param {Object}   [props.flowUrls]      `{ seo, images }` from plumeDashboard.flowUrls.
 * @param {?Object}  [props.creditStatus]  Page-load credit status `{ percent_used, reset_at }`, or null.
 * @param {string}   [props.settingsUrl]   Settings URL; empty for users without `manage_options`.
 * @param {Function} [props.onStepClick]   Called as `( step, { primary } )` before any action is
 *                                         followed: the main link passes its step and
 *                                         `{ primary: true }`, "Open Chat" passes `'chat'` and
 *                                         "Go to Dashboard" passes `'dashboard'` (NEXT_STEP values).
 * @param {Function} [props.onDashboard]   Called by "Go to Dashboard"; defaults to a page reload.
 * @return {ReactElement} The result step.
 */
export default function FirstResult( {
	connection,
	apiTierLabel,
	registered,
	urls,
	flowUrls = {},
	creditStatus = null,
	settingsUrl = '',
	onStepClick = () => {},
	onDashboard = () => window.location.reload(),
} ) {
	const gaps = useContentGaps();
	const result = pickFirstResult( gaps, {
		connection,
		creditStatus,
		flowUrls,
	} );
	const copy = describeResult( result, urls );

	// The status region is mounted empty and filled after the first paint, so
	// screen readers announce the loading line and the result that replaces it.
	const [ mounted, setMounted ] = useState( false );
	useEffect( () => setMounted( true ), [] );

	const chatHref = copy.chat ? urls.chat : '';

	return (
		<>
			<div className="plume-ob-header">
				<div className="plume-ob-pips">
					<div className="plume-ob-pip plume-ob-pip--done" />
					<div className="plume-ob-pip plume-ob-pip--done" />
				</div>
				<h2 className="plume-ob-title" tabIndex={ -1 }>
					{ copy.heading }
				</h2>
			</div>

			<div
				className={ `plume-ob-body plume-ob-result--${ result.kind }` }
			>
				<div role="status" className="plume-ob-result__status">
					{ mounted && result.kind === 'loading' && (
						<p className="plume-ob-result__fact">
							{ __( 'Looking at your posts…', 'plume' ) }
						</p>
					) }
					{ copy.facts.map( ( fact, index ) => (
						<p key={ index } className="plume-ob-result__fact">
							{ fact }
						</p>
					) ) }
				</div>

				{ result.outOfCredits && (
					<div className="plume-ob-result__credits">
						<p className="plume-ob-result__fact">
							{ __(
								"You've used this month's credits.",
								'plume'
							) }{ ' ' }
							{ formatCreditsReset( creditStatus?.reset_at ) }
						</p>
						<CreditActions
							websiteUrl={ DEFAULT_WEBSITE_URL }
							screen="dashboard"
							settingsUrl={ settingsUrl }
							placement="out_of_credits"
							utmContent="onboarding_result"
						/>
					</div>
				) }

				{ ( copy.action || chatHref ) && (
					<div className="plume-ob-result__actions">
						{ copy.action && (
							<a
								href={ copy.action.href }
								className={ `plume-dash-btn${
									result.outOfCredits
										? ''
										: ' plume-dash-btn--primary'
								}` }
								onClick={ () =>
									onStepClick( copy.action.step, {
										primary: true,
									} )
								}
							>
								{ copy.action.label }
							</a>
						) }
						{ chatHref && (
							<a
								href={ chatHref }
								className="plume-dash-btn"
								onClick={ () => onStepClick( NEXT_STEP.CHAT ) }
							>
								{ OPEN_CHAT_LABEL }
							</a>
						) }
					</div>
				) }

				<p className="plume-ob-result__small">
					{ apiTierLabel }{ ' ' }
					{ __( 'Change this anytime in Settings.', 'plume' ) }
					{ false === registered && (
						<>
							{ ' ' }
							{ __(
								'Finishing setup — this can take a few seconds.',
								'plume'
							) }
						</>
					) }
				</p>
			</div>

			<div className="plume-ob-footer plume-ob-footer--plain">
				<button
					type="button"
					className="plume-ob-skip"
					onClick={ () => {
						// Reporting must never block leaving onboarding.
						try {
							onStepClick( NEXT_STEP.DASHBOARD );
						} catch {}
						onDashboard();
					} }
				>
					{ __( 'Go to Dashboard', 'plume' ) }
				</button>
			</div>
		</>
	);
}
