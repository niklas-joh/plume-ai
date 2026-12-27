import { useCallback, useEffect, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { PATH } from './useSetup';

// Small pictures that may load at the same time: each is a page of the site.
const AT_ONCE = 2;

let loading = 0;
const waiting = [];

const next = () => {
	while ( loading < AT_ONCE && waiting.length ) {
		loading++;
		waiting.shift()();
	}
};

/**
 * A turn to load a picture of a page.
 *
 * @param {boolean} wanted Whether it is in view.
 * @return {{granted: boolean, release: Function}} `release` gives the turn back once loaded.
 */
export function useTurn( wanted ) {
	const [ granted, setGranted ] = useState( false );
	const [ done, setDone ] = useState( false );

	useEffect( () => {
		if ( ! wanted || done ) {
			return undefined;
		}
		let has = false;
		const take = () => {
			has = true;
			setGranted( true );
		};
		waiting.push( take );
		next();
		return () => {
			const place = waiting.indexOf( take );
			if ( place >= 0 ) {
				waiting.splice( place, 1 );
			}
			if ( has ) {
				loading--;
				next();
			}
		};
	}, [ wanted, done ] );

	// The frame stays once it is loaded, without holding its turn.
	const release = useCallback( () => setDone( true ), [] );

	return { granted: granted || done, release };
}

/**
 * The request for a page as a document of its own, from its frame's address.
 *
 * @param {string} name Page name.
 * @param {string} url  Address of its frame.
 * @return {string} REST path.
 */
export function previewPath( name, url ) {
	const from = new URL( url, window.location.href ).searchParams;
	const query = [ 'look', 'colour', 'corners', 'spacing', 'headings' ]
		.filter( ( key ) => from.get( `plume_${ key }` ) )
		.map(
			( key ) =>
				`${ key }=${ encodeURIComponent( from.get( `plume_${ key }` ) ) }`
		)
		.concat( from.get( 'plume_today' ) ? [ 'today=1' ] : [] )
		.join( '&' );
	return `${ PATH }/preview/${ name }${ query ? `?${ query }` : '' }`;
}

/**
 * The document of a page without the site around it, fetched when the frame of
 * the site cannot be shown or read.
 *
 * @param {string}  name   Page name.
 * @param {string}  url    Address of its frame.
 * @param {boolean} needed Whether to fetch it.
 * @return {?string} The HTML, '' when there is none to be had, null until then.
 */
export function usePreview( name, url, needed ) {
	const [ html, setHtml ] = useState( null );

	useEffect( () => {
		if ( ! needed ) {
			return undefined;
		}
		let gone = false;
		apiFetch( { path: previewPath( name, url ) } ).then(
			( answer ) => ! gone && setHtml( answer.html ),
			() => ! gone && setHtml( '' )
		);
		return () => {
			gone = true;
		};
	}, [ name, url, needed ] );

	return html;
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
