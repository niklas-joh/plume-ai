import { useId } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { X } from 'lucide-react';
import { proBoxCopy } from '../../shared/proBoxCopy';
import { isSafeHref } from './homeLinks';
import './home-pro.css';

/**
 * A quiet pointer to Plume Pro, at the foot of the home screen.
 *
 * It is information, not a feature with a lock on it: the free plugin carries none of
 * the Pro code, and nothing above it on the screen mentions Pro. The server sends the box
 * only to administrators on the free plan, so a site that has Pro never sees it. It can be
 * dismissed, and the choice is kept per person.
 *
 * @param {Object}   props
 * @param {?Object}  props.proBox    `{ upgradeUrl }`, or null when the box must not show.
 * @param {boolean}  props.dismissed Whether the person closed it.
 * @param {Function} props.onDismiss Called when Dismiss is pressed.
 * @return {ReactElement|null} The box, or nothing.
 *
 * @example
 * <HomeProBox proBox={ signals.proBox } dismissed={ prefs.proDismissed } onDismiss={ close } />
 */
export default function HomeProBox( { proBox, dismissed, onDismiss } ) {
	const headingId = useId();
	if ( dismissed || ! isSafeHref( proBox?.upgradeUrl ) ) {
		return null;
	}

	const copy = proBoxCopy();

	return (
		<aside className="plume-home-pro" aria-labelledby={ headingId }>
			<h2 id={ headingId } className="plume-home-pro__heading">
				{ copy.heading }
			</h2>
			<p className="plume-home-pro__text">{ copy.body }</p>
			<a href={ proBox.upgradeUrl } className="plume-home-pro__link">
				{ copy.link }
			</a>
			<button
				type="button"
				className="plume-home-pro__dismiss"
				aria-label={ __( 'Dismiss', 'plume' ) }
				onClick={ onDismiss }
			>
				<X size={ 16 } aria-hidden="true" />
			</button>
		</aside>
	);
}
