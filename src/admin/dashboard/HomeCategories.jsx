import { useId } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	CalendarDays,
	ChevronRight,
	ImagePlus,
	ListChecks,
	PenLine,
	RefreshCw,
	Search,
	Sparkles,
	Star,
} from 'lucide-react';
import { isSafeHref, recordHomeClick } from './homeLinks';
import './home-categories.css';

// Icon key (as sent by the server) to icon. A Map, so a key such as "constructor"
// cannot resolve to something that is not a component.
const ICONS = new Map( [
	[ 'pen-line', PenLine ],
	[ 'refresh-cw', RefreshCw ],
	[ 'search', Search ],
	[ 'list-checks', ListChecks ],
	[ 'image-plus', ImagePlus ],
	[ 'calendar-days', CalendarDays ],
] );

/**
 * One link row. The name is the title alone and the description is the link
 * description; a name from content would include the description.
 *
 * @param {Object} props
 * @param {Object}   props.action Action record from the server. The caller must have checked its `url` with isSafeHref.
 * @param {Function} [props.onOpen] Called with the action when its link is followed.
 * @return {ReactElement} The row.
 */
function HomeAction( { action, onOpen } ) {
	const titleId = useId();
	const descId = useId();
	const Icon = ICONS.get( action.icon ) ?? Sparkles;

	return (
		<a
			className="plume-home-action"
			href={ action.url }
			aria-labelledby={ titleId }
			aria-describedby={ action.description ? descId : undefined }
			onClick={ () => {
				// Same trigger as the briefing: a new value would be a Worker schema change.
				// Clicks with step "seo" or "generator" cannot be told from briefing clicks;
				// a "directory" trigger is a follow up for the next Worker schema change.
				recordHomeClick( action.step );
				onOpen?.( action );
			} }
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
 * Star button that pins an action to the person's favourites.
 *
 * @param {Object}   props
 * @param {Object}   props.action   The action the button belongs to.
 * @param {boolean}  props.pinned   Whether it is pinned now.
 * @param {Function} props.onToggle Called with the action id.
 * @return {ReactElement} The button.
 */
function PinButton( { action, pinned, onToggle } ) {
	const label = pinned
		? sprintf(
				/* translators: %s: name of an action, e.g. "Write a new post". */
				__( 'Unpin %s', 'plume' ),
				action.title
			)
		: sprintf(
				/* translators: %s: name of an action, e.g. "Write a new post". */
				__( 'Pin %s', 'plume' ),
				action.title
			);

	return (
		<button
			type="button"
			className="plume-home-pin"
			aria-pressed={ pinned }
			aria-label={ label }
			onClick={ () => onToggle( action.id ) }
		>
			<Star
				size={ 16 }
				aria-hidden="true"
				fill={ pinned ? 'currentColor' : 'none' }
			/>
		</button>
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
 * @param {string[]} [props.pinned]     Ids of the actions the person pinned. Pin buttons show only with `onTogglePin`.
 * @param {Function} [props.onTogglePin] Called with an action id to pin or unpin it.
 * @param {Function} [props.onOpen]     Called with an action when its link is followed.
 * @return {ReactElement|null} The directory, or null when there is nothing to show.
 *
 * @example
 * <HomeCategories
 *     categories={ window.plumeDashboard.homeActions.categories }
 *     actions={ window.plumeDashboard.homeActions.actions }
 * />
 */
export default function HomeCategories( {
	categories,
	actions,
	pinned = [],
	onTogglePin,
	onOpen,
} ) {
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
									<HomeAction
										action={ action }
										onOpen={ onOpen }
									/>
									{ onTogglePin && (
										<PinButton
											action={ action }
											pinned={ pinned.includes(
												action.id
											) }
											onToggle={ onTogglePin }
										/>
									) }
								</li>
							) ) }
						</ul>
					</div>
				) ) }
			</div>
		</section>
	);
}
