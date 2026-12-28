/* Marking the dead link on the page in the frame. */

const bare = ( address ) => {
	try {
		const url = new URL( address );
		url.hash = '';
		return url.href;
	} catch {
		return address;
	}
};

/**
 * Marks every link to an address.
 *
 * @param {?Document} doc     The frame's document.
 * @param {string}    address The address.
 * @return {?Element} The first one, the one in the page's own words where there is one.
 */
export function markLink( doc, address ) {
	const wanted = bare( address );
	const links = [ ...( doc?.querySelectorAll( 'a[href]' ) ?? [] ) ].filter(
		( link ) => bare( link.href ) === wanted
	);
	if ( ! links.length ) {
		return null;
	}
	const style = doc.createElement( 'style' );
	style.textContent =
		'a.plume-dead{background:#fde2dd!important;color:#3b0d06!important;-webkit-text-fill-color:#3b0d06!important;text-shadow:none!important;box-shadow:0 0 0 3px #fde2dd,0 3px 0 3px #c8432b;border-radius:2px}';
	doc.body.appendChild( style );
	links.forEach( ( link ) => link.classList.add( 'plume-dead' ) );

	return (
		links.find( ( link ) =>
			link.closest( '.wp-block-post-content, .entry-content' )
		) ?? links[ 0 ]
	);
}
