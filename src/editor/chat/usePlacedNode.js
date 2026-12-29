/**
 * An element of our own inside the editor's frame.
 *
 * WordPress offers no slot on the left or beside the settings button, so the
 * element is put there and put back whenever the editor rebuilds that part.
 */
import { useEffect, useState } from '@wordpress/element';

/**
 * @param {string}  selector  Editor element that holds ours.
 * @param {Object}  props
 * @param {string}  props.className Class of our element.
 * @param {?string} [props.before]  Child of the holder to stand before.
 * @return {{node: HTMLDivElement, isPlaced: boolean}} The element, and whether
 *                                                    the editor has a place for it.
 */
export default function usePlacedNode(
	selector,
	{ className, before = null }
) {
	const [ node ] = useState( () => {
		const element = document.createElement( 'div' );
		element.className = className;
		return element;
	} );
	const [ isPlaced, setIsPlaced ] = useState( false );

	useEffect( () => {
		const place = () => {
			if ( node.isConnected ) {
				return;
			}
			const holder = document.querySelector( selector );
			if ( holder ) {
				holder.insertBefore(
					node,
					before
						? holder.querySelector( `:scope > ${ before }` )
						: null
				);
			}
			setIsPlaced( Boolean( holder ) );
		};
		place();
		const observer = new window.MutationObserver( place );
		observer.observe( document.body, { childList: true, subtree: true } );
		return () => {
			observer.disconnect();
			node.remove();
		};
	}, [ node, selector, before ] );

	return { node, isPlaced };
}
