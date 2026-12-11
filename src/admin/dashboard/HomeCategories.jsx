import { useId } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	ChevronRight,
	ImagePlus,
	ListChecks,
	PenLine,
	RefreshCw,
	Search,
	Sparkles,
} from 'lucide-react';
import {
	NEXT_STEP,
	NEXT_STEP_TRIGGER,
	recordNextStepClick,
} from '../../shared/telemetry';
import { SURFACE_ADMIN_DASHBOARD } from '../../shared/surfaces';
import './home-categories.css';

// Icon key (as sent by the server) to icon. A Map, so a key such as "constructor"
// cannot resolve to something that is not a component.
const ICONS = new Map( [
	[ 'pen-line', PenLine ],
	[ 'refresh-cw', RefreshCw ],
	[ 'search', Search ],
	[ 'list-checks', ListChecks ],
	[ 'image-plus', ImagePlus ],
] );

const VALID_STEPS = new Set( Object.values( NEXT_STEP ) );

/**
 * Whether a link may be rendered. Server data is trusted today; this guards a
 * later feed of actions. Script and data URLs and scheme relative forms (`//host`,
 * `/\host`, and the same with a tab or newline, which browsers strip) are dropped.
 * The host is not checked.
 *
 * @param {string|undefined} url Value of the action `url`.
 * @return {boolean} True when the link is safe to render.
 */
function isSafeHref( url ) {
	return (
		typeof url === 'string' && /^(https?:\/\/|\/(?![/\\\s]))/i.test( url )
	);
}

/**
 * One link row. The name is the title alone and the description is the link
 * description; a name from content would include the description.
 *
 * @param {Object} props
 * @param {Object} props.action Action record from the server. The caller must have checked its `url` with isSafeHref.
 * @return {ReactElement} The row.
 */
function HomeAction( { action } ) {
	const titleId = useId();
	const descId = useId();
	const Icon = ICONS.get( action.icon ) ?? Sparkles;
	const step = VALID_STEPS.has( action.step )
		? action.step
		: NEXT_STEP.GENERIC;

	return (
		<a
			className="plume-home-action"
			href={ action.url }
			aria-labelledby={ titleId }
			aria-describedby={ action.description ? descId : undefined }
			onClick={ () =>
				// Same trigger as the briefing: a new value would be a Worker schema change.
				// Clicks with step "seo" or "generator" cannot be told from briefing clicks;
				// a "directory" trigger is a follow up for the next Worker schema change.
				recordNextStepClick(
					SURFACE_ADMIN_DASHBOARD,
					step,
					NEXT_STEP_TRIGGER.BRIEFING
				)
			}
		>
			<span className="plume-home-action__icon">
				<Icon size={ 20 } aria-hidden="true" />
			</span>
			<span className="plume-home-action__body">
				<span id={ titleId } className="plume-home-action__title">
					{ action.title }
				</span>
				{ action.description && (
					<span id={ descId } className="plume-home-action__desc">
						{ action.description }
					</span>
				) }
			</span>
			<ChevronRight
				className="plume-home-action__go"
				size={ 16 }
				aria-hidden="true"
			/>
		</a>
	);
}

/**
 * The "Browse everything" directory: the actions the server sends, grouped by
 * category. A category with no link, an action in an unlisted category and an
 * unsafe link are left out, and nothing renders when no link remains.
 *
 * @param {Object}   props
 * @param {Object[]} [props.categories] Category records (`id`, `title`, `description`), in display order.
 * @param {Object[]} [props.actions]    Action records (`id`, `category`, `title`, `description`, `url`, `icon`, `step`).
 * @return {ReactElement|null} The directory, or null when there is nothing to show.
 *
 * @example
 * <HomeCategories
 *     categories={ window.plumeDashboard.homeActions.categories }
 *     actions={ window.plumeDashboard.homeActions.actions }
 * />
 */
export default function HomeCategories( { categories, actions } ) {
	const headingId = useId();
	const groups = ( categories ?? [] )
		.map( ( category ) => ( {
			...category,
			items: ( actions ?? [] ).filter(
				( action ) =>
					action.category === category.id && isSafeHref( action.url )
			),
		} ) )
		.filter( ( group ) => group.items.length > 0 );

	if ( groups.length === 0 ) {
		return null;
	}

	return (
		<section className="plume-home-browse" aria-labelledby={ headingId }>
			<h2
				id={ headingId }
				className="plume-dash-section-title plume-home-browse__title"
			>
				{ __( 'Browse everything', 'plume' ) }
			</h2>
			<div className="plume-home-categories">
				{ groups.map( ( group ) => (
					<div key={ group.id } className="plume-home-cat">
						<h3 className="plume-home-cat__title">
							{ group.title }
						</h3>
						<p className="plume-home-cat__desc">
							{ group.description }
						</p>
						<ul className="plume-home-cat__list">
							{ group.items.map( ( action ) => (
								<li
									key={ action.id }
									className="plume-home-cat__item"
								>
									<HomeAction action={ action } />
								</li>
							) ) }
						</ul>
					</div>
				) ) }
			</div>
		</section>
	);
}
