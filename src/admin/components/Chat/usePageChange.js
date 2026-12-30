import { createContext, useEffect, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';

/**
 * The page changes of a chat with a page beside it, `{of, beside}`. Null where
 * there is no room beside the chat, as in the editor.
 */
export const PageChangeContext = createContext( null );

/**
 * Where each change to a page stands: for an Elementor page the lines switched
 * off, and for any page what has been done with it. Kept for the whole chat, so
 * that a card in it and the page beside it agree, and nothing is forgotten when
 * another change arrives.
 *
 * @return {Function} Given a reply's `edit_card` with `elementor` or `page_view`,
 *                    `{card, off, state, toggle, done, call}`.
 */
export default function usePageChanges() {
	const [ kept, setKept ] = useState( () => new Map() );

	return ( card ) => {
		// Only a change that still waits has an ID.
		const key = card.change || card;
		const own = kept.get( key ) ?? {};
		const off =
			own.off ??
			( card.preview?.lines ?? [] ).flatMap( ( line, index ) =>
				line.off ? [ index ] : []
			);
		const keep = ( more ) =>
			setKept( ( all ) =>
				new Map( all ).set( key, { ...all.get( key ), ...more } )
			);

		return {
			card,
			off,
			// A change to a page made with blocks waits until something is done with it.
			state: own.state ?? card.elementor ?? { state: 'waiting' },
			toggle: ( index ) =>
				keep( {
					off: off.includes( index )
						? off.filter( ( other ) => other !== index )
						: [ ...off, index ],
				} ),
			// The server's answer to an action, over what the card came with.
			done: ( answer ) =>
				keep( { state: { ...card.elementor, ...answer } } ),
			call: ( action, data ) =>
				apiFetch( {
					path: `/plume/v1/${
						card.elementor ? 'elementor' : 'page'
					}-changes/${ card.id }/${ action }`,
					method: 'POST',
					data,
				} ),
		};
	};
}

/**
 * A change applied in the editor, in another tab, is no longer kept, so the
 * cards that still wait are read again on the way back to the chat. A card this
 * visit has applied or discarded keeps saying so.
 *
 * @example
 * useReadOnReturn( waitsOnBlocks, pageChangeOf, refreshCards, activeConvId );
 *
 * @param {boolean}  waits        Whether a change to a page made with blocks waits.
 * @param {Function} of           From usePageChanges().
 * @param {Function} refreshCards From useOpenConversation().
 * @param {number}   convId       The open chat.
 */
export function useReadOnReturn( waits, of, refreshCards, convId ) {
	useEffect( () => {
		if ( ! waits ) {
			return undefined;
		}
		const again = () =>
			refreshCards(
				convId,
				( card ) =>
					!! card.page_view && 'waiting' === of( card ).state.state
			);
		window.addEventListener( 'focus', again );
		return () => window.removeEventListener( 'focus', again );
	} );
}

/**
 * The change to show beside the chat: the newest one that still waits and has
 * something in it. One that came before a change saved to the same page is left
 * where it is, since the page has moved on from it, and so is one that a newer
 * change took the place of.
 *
 * @param {Array}    messages Messages of the chat, oldest first.
 * @param {Function} of       From usePageChanges().
 * @return {?Object} As `of` gives it, or null.
 */
export function waitingChange( messages, of ) {
	const movedOn = new Set();
	for ( let at = messages.length - 1; at >= 0; at-- ) {
		const card = messages[ at ].edit_card;
		if ( card?.elementor || card?.page_view ) {
			const page = of( card );
			const { state } = page.state;
			const { lines, changes } = card.preview ?? {};
			if ( [ 'published', 'restored', 'applied' ].includes( state ) ) {
				movedOn.add( card.id );
			} else if (
				'waiting' === state &&
				( lines ?? changes ).length &&
				! movedOn.has( card.id )
			) {
				return page;
			}
		}
		// Also said by a reply that dropped the change and has nothing to show.
		if ( card?.preview?.replaces ) {
			movedOn.add( card.id );
		}
	}
	return null;
}
