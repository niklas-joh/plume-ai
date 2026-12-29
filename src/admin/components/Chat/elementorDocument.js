/**
 * What is done to the framed preview of an Elementor page. The frame runs no
 * scripts, so what the page's scripts would have shown is set from here.
 */
import { isShown } from '../Design/SampleFrame';
import { around, drawLines, still, unpin } from './draftDocument';

// Changed areas closer together than this share one line.
const NEAR = 28;
// Taken off a whole element's box, so that its line runs closer than one round words.
const WHOLE = 4;

// Entrance animations, closed tabs and accordions, and the toolbar.
const SHOWN = `
html { margin-top: 0 !important; }
#wpadminbar { display: none !important; }
.elementor-invisible { visibility: visible !important; }
.elementor-tab-content { display: block !important; }
.plume-page-before .plume-draft-outline { visibility: hidden !important; }
`;

/**
 * Whether the frame holds the page itself.
 *
 * @param {?Document} doc The frame's document, null when it cannot be read.
 * @param {number}    id  The page.
 * @return {boolean}
 */
export function isGoodPage( doc, id ) {
	const page = doc?.querySelector( `[data-elementor-id="${ id }"]` );
	return Boolean( page ) && isShown( page );
}

/**
 * Show everything on the page and stop it from being pressed.
 *
 * @param {Document} doc The frame's document.
 */
export function preparePage( doc ) {
	const style = doc.createElement( 'style' );
	style.textContent = SHOWN;
	doc.head.appendChild( style );
	// Background pictures wait for this class, which a script would add.
	doc.querySelectorAll( '.e-con' ).forEach( ( container ) =>
		container.classList.add( 'e-lazyloaded' )
	);
	doc.querySelectorAll( 'details' ).forEach( ( details ) => {
		details.open = true;
	} );
	still( doc );
	unpin( doc );
}

/**
 * The area an element's words and pictures take up, which for a heading is far
 * narrower than the element itself.
 *
 * @param {Element} element The element.
 * @return {?Object} `{left, top, right, bottom}`, or null when it takes no room.
 */
function extent( element ) {
	const doc = element.ownerDocument;
	const words = doc.createTreeWalker( element, 4 /* Text nodes. */ );
	const boxes = [];
	while ( words.nextNode() ) {
		if ( words.currentNode.textContent.trim() ) {
			const range = doc.createRange();
			range.selectNodeContents( words.currentNode );
			boxes.push( ...( range.getClientRects?.() ?? [] ) );
		}
	}
	element
		.querySelectorAll( 'img, svg, i, .elementor-button' )
		.forEach( ( item ) => boxes.push( item.getBoundingClientRect() ) );
	const seen = boxes.filter( ( box ) => box.width && box.height );
	if ( seen.length ) {
		return around( seen );
	}
	const box = element.getBoundingClientRect();
	return box.width && box.height ? around( [ box ] ) : null;
}

/**
 * The area of a changed element, or of one line in its list, tabs or accordion.
 *
 * @param {Document} doc The frame's document.
 * @param {string}   key Elementor's ID, with `:2` after it for the third line, and `+`
 *                       before it for one that is new or has moved.
 * @return {?Object} As extent().
 */
function areaOf( doc, key ) {
	const [ id ] = key.replace( /^\+/, '' ).split( ':' );
	// Newer elements name themselves in another attribute.
	const element = doc.querySelector(
		`[data-id="${ id }"], [data-interaction-id="${ id }"]`
	);
	if ( ! element ) {
		return null;
	}
	if ( key.startsWith( '+' ) ) {
		// The line goes round all of it, a little outside its own edge.
		const box = element.getBoundingClientRect();
		return box.width && box.height
			? {
					left: box.left + WHOLE,
					top: box.top + WHOLE,
					right: box.right - WHOLE,
					bottom: box.bottom - WHOLE,
				}
			: null;
	}
	const line = key.split( ':' )[ 1 ];
	const rows = line
		? element.querySelectorAll(
				`[data-tab="${ Number( line ) + 1 }"], .elementor-icon-list-item:nth-child(${
					Number( line ) + 1
				})`
			)
		: [];
	const boxes = ( rows.length ? [ ...rows ] : [ element ] )
		.map( extent )
		.filter( Boolean );
	return boxes.length ? around( boxes ) : null;
}

/**
 * Draw the line round what changed. Neighbours share one.
 *
 * @param {Document}          doc     The frame's document.
 * @param {string[]}          keys    What changed, as areaOf() takes it.
 * @param {HTMLIFrameElement} [frame] The frame, which may be shown shrunk.
 * @return {?number} As drawLines().
 */
export function markElements( doc, keys, frame ) {
	const areas = [];
	keys.map( ( key ) => areaOf( doc, key ) )
		.filter( Boolean )
		.sort( ( a, b ) => a.top - b.top )
		.forEach( ( area ) => {
			const near = areas.findIndex(
				( other ) =>
					other.left < area.right &&
					area.left < other.right &&
					area.top - other.bottom < NEAR
			);
			if ( near < 0 ) {
				areas.push( area );
			} else {
				areas[ near ] = around( [ areas[ near ], area ] );
			}
		} );
	const scale =
		frame?.getBoundingClientRect().width / frame?.clientWidth || 1;

	return drawLines( doc, areas, scale );
}
