import { useId } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, Spinner } from '@wordpress/components';
import {
	getContentGapsState,
	mapContentGapItems,
	useContentGaps,
} from '../../shared/contentGaps';
import { SURFACE_ADMIN_DASHBOARD } from '../../shared/surfaces';
import {
	NEXT_STEP,
	NEXT_STEP_TRIGGER,
	recordNextStepClick,
} from '../../shared/telemetry';
import './content-briefing.css';

/**
 * Gap keys the briefing shows. SEO only until image generation is set up
 * (#996); contentGaps.js itself stays generic.
 */
const BRIEFING_KEYS = Object.freeze( [ 'seo_fields' ] );

/**
 * Opening card of the dashboard: what the site's content still needs, with a
 * link that starts on the first post needing it.
 *
 * Short status text goes in a live region that is mounted from the first
 * render, so it is announced; with gaps it holds a visually hidden summary.
 * The list of links sits outside it, so screen readers do not re-read
 * interactive rows. When counts exist but no screen
 * can be linked, the card renders nothing rather than claim all is clear.
 * Clicks on Start and "Write your first post" are recorded as `next_step_click`.
 *
 * @param {Object} props
 * @param {Object} props.flowUrls Screen URLs `{ seo, images }` from `plumeDashboard.flowUrls`.
 * @param {Object} props.urls     Dashboard URL map; `generator` is used for the no-posts link.
 * @return {?ReactElement} The briefing card, or null when there is nothing honest to show.
 */
export default function ContentBriefing( { flowUrls = {}, urls = {} } ) {
	const headingId = useId();
	const { status, data, retry } = useContentGaps();

	const state =
		'ready' === status
			? getContentGapsState( data, { keys: BRIEFING_KEYS } )
			: null;
	const items =
		'has_gaps' === state
			? mapContentGapItems( data, flowUrls, { keys: BRIEFING_KEYS } )
			: [];

	if ( 'has_gaps' === state && ! items.length ) {
		return null;
	}

	let message = '';
	if ( 'loading' === status ) {
		message = __( 'Checking your posts…', 'plume' );
	} else if ( 'error' === status ) {
		message = __( 'We couldn’t check your posts just now.', 'plume' );
	} else if ( 'no_posts' === state ) {
		message = __(
			'You haven’t published or drafted any posts yet.',
			'plume'
		);
	} else if ( 'all_clear' === state ) {
		message = __(
			'You’re all caught up. Every post has SEO fields.',
			'plume'
		);
	}

	return (
		<section className="plume-briefing" aria-labelledby={ headingId }>
			<div className="plume-briefing__head">
				<h2
					id={ headingId }
					className="plume-dash-section-title plume-briefing__title"
				>
					{ __( 'Your content', 'plume' ) }
				</h2>
				{ 'own' === data?.scope && (
					<p className="plume-briefing__scope">
						{ __(
							'Counts cover the posts you can edit.',
							'plume'
						) }
					</p>
				) }
			</div>

			<div
				className={ `plume-briefing__status${
					message ? '' : ' plume-briefing__status--hidden'
				}` }
				aria-live="polite"
				aria-busy={ 'loading' === status }
			>
				{ 'loading' === status && <Spinner /> }
				{ message && (
					<p className="plume-briefing__message">{ message }</p>
				) }
				{ ! message && items.map( ( item ) => item.label ).join( ' ' ) }
			</div>

			{ 'error' === status && (
				<Button
					variant="secondary"
					className="plume-briefing__retry"
					onClick={ retry }
				>
					{ __( 'Try again', 'plume' ) }
				</Button>
			) }

			{ 'no_posts' === state && urls.generator && (
				<a
					href={ urls.generator }
					className="plume-dash-btn plume-dash-btn--primary plume-briefing__start"
					onClick={ () =>
						recordNextStepClick(
							SURFACE_ADMIN_DASHBOARD,
							NEXT_STEP.GENERATOR,
							NEXT_STEP_TRIGGER.BRIEFING
						)
					}
				>
					{ __( 'Write your first post', 'plume' ) }
				</a>
			) }

			{ items.length > 0 && (
				<ul className="plume-briefing__list">
					{ items.map( ( item ) => (
						<li key={ item.key } className="plume-briefing__item">
							<span
								className="plume-briefing__count"
								aria-hidden="true"
							>
								{ item.count.toLocaleString() }
							</span>
							<span
								className="plume-briefing__label"
								aria-hidden="true"
							>
								{ item.label }
							</span>
							<a
								href={ item.href }
								className="plume-dash-btn plume-dash-btn--primary plume-briefing__start"
								aria-label={ item.actionLabel }
								// BRIEFING_KEYS is seo_fields only; map gap keys to steps once images return (#996).
								onClick={ () =>
									recordNextStepClick(
										SURFACE_ADMIN_DASHBOARD,
										NEXT_STEP.SEO,
										NEXT_STEP_TRIGGER.BRIEFING
									)
								}
							>
								{ __( 'Start', 'plume' ) }
							</a>
						</li>
					) ) }
				</ul>
			) }
		</section>
	);
}
