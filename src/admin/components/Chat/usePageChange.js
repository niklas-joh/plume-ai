import { createContext, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';

/**
 * The Elementor change beside the chat, `{page}`. Null where there is no room
 * beside the chat, as in the editor.
 */
export const PageChangeContext = createContext( null );

/**
 * Where one Elementor change stands: the lines switched off and what has been
 * done with it. The card in the chat and the page beside it share one.
 *
 * @param {?Object} card A reply's `edit_card` with `elementor`, or null.
 * @return {?Object} `{card, off, state, toggle, done, call}`.
 */
export default function usePageChange( card ) {
	const [ kept, setKept ] = useState( {} );
	if ( ! card ) {
		return null;
	}
	const own = kept.card === card ? kept : { card };
	const off =
		own.off ??
		( card.preview?.lines ?? [] ).flatMap( ( line, index ) =>
			line.off ? [ index ] : []
		);

	return {
		card,
		off,
		state: own.state ?? card.elementor,
		toggle: ( index ) =>
			setKept( {
				...own,
				off: off.includes( index )
					? off.filter( ( other ) => other !== index )
					: [ ...off, index ],
			} ),
		// The server's answer to an action, over what the card came with.
		done: ( answer ) =>
			setKept( { ...own, state: { ...card.elementor, ...answer } } ),
		call: ( action, data ) =>
			apiFetch( {
				path: `/plume/v1/elementor-changes/${ card.id }/${ action }`,
				method: 'POST',
				data,
			} ),
	};
}
