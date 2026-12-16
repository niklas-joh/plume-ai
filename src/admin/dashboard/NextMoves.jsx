import { useId } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { X } from 'lucide-react';
import { formatCreditsReset } from '../../shared/credits';
import { isSafeHref, recordHomeClick } from './homeLinks';
import './home-moves.css';

/**
 * The words of the credit chip on a move.
 *
 * @param {{kind: string, credits?: number}} cost From costOf().
 * @return {string} Chip text.
 */
function chipText( cost ) {
	switch ( cost.kind ) {
		case 'estimate':
			return sprintf(
				/* translators: %s: number of credits, e.g. "14". */
				__( 'about %s credits', 'plume' ),
				cost.credits.toLocaleString()
			);
		case 'unknown':
			return __( 'uses credits', 'plume' );
		case 'own':
			return __( 'your own key', 'plume' );
		case 'connected':
			return __( 'your connected provider', 'plume' );
		default:
			return __( 'no credits', 'plume' );
	}
}

/**
 * Ranked next moves: what would move the site forward, with what it costs.
 *
 * Each card has one button and a Not now control that hides it for a while. A card whose
 * cost is more than the credits left says so and offers the site's own key instead. With
 * nothing to do, and the counts known, it says so rather than invent a task.
 *
 * @param {Object}   props
 * @param {Object[]} props.moves     From buildMoves().
 * @param {boolean}  props.settled   True once the content counts are known, so an empty list can say "all caught up".
 * @param {string}   props.resetAt   ISO moment credits reset, '' when none.
 * @param {Function} props.onOpen    Called with a move when its button is followed.
 * @param {Function} props.onDismiss Called with a move when Not now is pressed.
 * @return {ReactElement|null} The section, or nothing.
 *
 * @example
 * <NextMoves moves={ moves } settled resetAt="" onOpen={ open } onDismiss={ hide } />
 */
export default function NextMoves( {
	moves,
	settled,
	resetAt,
	onOpen,
	onDismiss,
} ) {
	const headingId = useId();
	const visible = moves.filter( ( move ) => isSafeHref( move.url ) );

	if ( visible.length === 0 && ! settled ) {
		return null;
	}

	return (
		<section className="plume-home-moves" aria-labelledby={ headingId }>
			<h2
				id={ headingId }
				className="plume-dash-section-title plume-home-moves__title"
			>
				{ __( 'Next moves', 'plume' ) }
			</h2>
			{ visible.length === 0 ? (
				<p className="plume-home-moves__empty">
					{ __(
						'You are all caught up. Nothing needs doing right now.',
						'plume'
					) }
				</p>
			) : (
				<ol className="plume-home-moves__list">
					{ visible.map( ( move, index ) => (
						<li
							key={ move.id }
							className={ `plume-home-move${
								index === 0 ? ' plume-home-move--first' : ''
							}` }
						>
							<div className="plume-home-move__body">
								<h3 className="plume-home-move__heading">
									{ move.title }
								</h3>
								<p className="plume-home-move__text">
									{ move.body }
								</p>
								{ move.short && (
									<p className="plume-home-move__warn">
										{ sprintf(
											/* translators: 1: credits needed, 2: credits left. */
											__(
												'Needs about %1$s credits. You have %2$s left.',
												'plume'
											),
											move.short.needs.toLocaleString(),
											move.short.left.toLocaleString()
										) }{ ' ' }
										{ formatCreditsReset( resetAt ) }
									</p>
								) }
								<p className="plume-home-move__chips">
									<span className="plume-home-move__chip">
										{ chipText( move.cost ) }
									</span>
								</p>
							</div>
							<div className="plume-home-move__actions">
								<a
									href={ move.url }
									className="plume-dash-btn plume-dash-btn--primary"
									onClick={ () => {
										recordHomeClick( move.step );
										onOpen( move );
									} }
								>
									{ move.button }
								</a>
								<button
									type="button"
									className="plume-home-move__dismiss"
									aria-label={ sprintf(
										/* translators: %s: title of the next move. */
										__( 'Not now: %s', 'plume' ),
										move.title
									) }
									onClick={ () => onDismiss( move ) }
								>
									<X size={ 14 } aria-hidden="true" />
								</button>
							</div>
						</li>
					) ) }
				</ol>
			) }
		</section>
	);
}
