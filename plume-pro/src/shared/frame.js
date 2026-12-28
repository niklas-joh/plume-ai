/* What the screens that show the site in a frame share: site set-up and the
   change of a detail across the site. */

import { useEffect, useLayoutEffect, useState } from '@wordpress/element';

export const DESKTOP = 1280;
export const PHONE = 390;

/**
 * The width of an element, kept up to date.
 *
 * @param {Object} ref Ref to the element.
 * @return {number} 0 until measured.
 */
export function useWidth( ref ) {
	const [ width, setWidth ] = useState( 0 );
	useLayoutEffect( () => {
		const element = ref.current;
		const measure = () => setWidth( element.clientWidth );
		measure();
		if ( ! window.ResizeObserver ) {
			return undefined;
		}
		const observer = new window.ResizeObserver( measure );
		observer.observe( element );
		return () => observer.disconnect();
	}, [ ref ] );
	return width;
}

/**
 * Takes the admin bar out of a framed page: a visitor has none.
 *
 * @param {?Document} doc The frame's document.
 */
export function withoutAdminBar( doc ) {
	const bar = doc?.getElementById( 'wpadminbar' );
	if ( bar ) {
		bar.remove();
		doc.documentElement.style.setProperty( 'margin-top', '0', 'important' );
	}
}

/**
 * The frame's address, laid out as on a computer where the width asks for it.
 *
 * @param {string} url   Address of the frame.
 * @param {number} width Width the page is laid out at.
 * @return {string} The address to load.
 */
export const frameSrc = ( url, width ) =>
	width > 600 ? `${ url }&plume_wide=1` : url;

/**
 * The frame's document, where the browser lets it be read.
 *
 * @param {HTMLIFrameElement} frame The frame.
 * @return {?Document} Null when it cannot be read.
 */
export function documentOf( frame ) {
	try {
		return frame.contentDocument;
	} catch {
		return null;
	}
}

/**
 * Keeps an app-style screen as tall as the room under what WordPress puts above
 * it: the admin bar and any notices, which come and go.
 *
 * @param {Object}  ref      Ref to the screen.
 * @param {boolean} shown    Whether the screen is drawn.
 * @param {string}  property Custom property that receives the space above, in px.
 */
export function useFillScreen( ref, shown, property ) {
	useEffect( () => {
		const element = ref.current;
		if ( ! shown || ! element ) {
			return undefined;
		}
		const fit = () => {
			const top = element.getBoundingClientRect().top + window.scrollY;
			element.style.setProperty( property, `${ Math.round( top ) }px` );
		};
		fit();
		window.addEventListener( 'resize', fit );
		const around = element.closest( '#wpbody-content' ) ?? document.body;
		const sizes = window.ResizeObserver
			? new window.ResizeObserver( fit )
			: null;
		sizes?.observe( around );
		const notices = new window.MutationObserver( fit );
		notices.observe( around, { childList: true, subtree: true } );
		return () => {
			window.removeEventListener( 'resize', fit );
			sizes?.disconnect();
			notices.disconnect();
		};
	}, [ ref, shown, property ] );
}
