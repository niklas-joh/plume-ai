import { createContext, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';

/**
 * The Elementor changes of a chat with a page beside it, `{of, beside}`. Null
 * where there is no room beside the chat, as in the editor.
 */
export const PageChangeContext = createContext( null );

/**
 * Where each Elementor change stands: the lines switched off and what has been
 * done with it. Kept for the whole chat, so that a card in it and the page
 * beside it agree, and nothing is forgotten when another change arrives.
 *
 * @return {Function} Given a reply's `edit_card` with `elementor`,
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
			state: own.state ?? card.elementor,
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
					path: `/plume/v1/elementor-changes/${ card.id }/${ action }`,
					method: 'POST',
					data,
				} ),
		};
	};
}

/**
 * The change to show beside the chat: the newest one that still waits and has
 * something in it. One that came before a change published to the same page is
 * left where it is, since the page has moved on from it, and so is one that a
 * newer change took the place of.
 *
 * @param {Array}    messages Messages of the chat, oldest first.
 * @param {Function} of       From usePageChanges().
 * @return {?Object} As `of` gives it, or null.
 */
export function waitingChange( messages, of ) {
	const movedOn = new Set();
	for ( let at = messages.length - 1; at >= 0; at-- ) {
		const card = messages[ at ].edit_card;
		if ( ! card?.elementor ) {
			continue;
		}
		const page = of( card );
		const { state } = page.state;
		if ( 'published' === state || 'restored' === state ) {
			movedOn.add( card.id );
		} else if (
			'waiting' === state &&
			card.preview.lines.length &&
			! movedOn.has( card.id )
		) {
			return page;
		}
		if ( card.preview?.replaces ) {
			movedOn.add( card.id );
		}
	}
	return null;
}
