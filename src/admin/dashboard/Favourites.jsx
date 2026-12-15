import { useId } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { isSafeHref, recordHomeClick } from './homeLinks';
import './home-favourites.css';

/**
 * "Jump back in": the actions the person pinned or opens most.
 *
 * Until they have used or pinned anything it offers a few starting points and says
 * plainly that they are our picks. It never claims that other sites use them: Plume holds
 * no usage figures from other sites.
 *
 * @param {Object}   props
 * @param {string}   props.kind   `favourites` or `starting`, from favouriteRows().
 * @param {Object[]} props.rows   `{ action, note }` rows from favouriteRows().
 * @param {Function} props.onOpen Called with an action when its link is followed.
 * @return {ReactElement|null} The section, or nothing when there is no row.
 *
 * @example
 * <Favourites kind="starting" rows={ rows } onOpen={ open } />
 */
export default function Favourites( { kind, rows, onOpen } ) {
	const headingId = useId();
	const shown = rows.filter( ( row ) => isSafeHref( row.action.url ) );

	if ( shown.length === 0 ) {
		return null;
	}

	return (
		<section className="plume-home-fav" aria-labelledby={ headingId }>
			<h2
				id={ headingId }
				className="plume-dash-section-title plume-home-fav__title"
			>
				{ kind === 'favourites'
					? __( 'Your favourites', 'plume' )
					: __( 'Starting points', 'plume' ) }
			</h2>
			<ul className="plume-home-fav__list">
				{ shown.map( ( { action, note } ) => (
					<li key={ action.id } className="plume-home-fav__item">
						<a
							href={ action.url }
							className="plume-home-fav__link"
							onClick={ () => {
								recordHomeClick( action.step );
								onOpen( action );
							} }
						>
							{ action.title }
						</a>
						<span className="plume-home-fav__note">{ note }</span>
					</li>
				) ) }
			</ul>
			{ kind === 'starting' && (
				<p className="plume-home-fav__hint">
					{ __(
						'These are our picks, not what is popular. Your own favourites replace them as you use Plume.',
						'plume'
					) }
				</p>
			) }
		</section>
	);
}
