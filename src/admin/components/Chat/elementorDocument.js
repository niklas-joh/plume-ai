/**
 * What is done to the framed preview of an Elementor page. The frame runs no
 * scripts, so what the page's scripts would have shown is set from here.
 */
import { isShown } from '../Design/SampleFrame';
import { around, drawLines, still, unpin } from './draftDocument';

// Changed areas closer together than this share one line.
const NEAR = 28;

// Entrance animations, closed tabs and accordions, and the toolbar.
const SHOWN = `
html { margin-top: 0 !important; }
#wpadminbar { display: none !important; }
.elementor-invisible { visibility: visible !important; }
.elementor-tab-content { display: block !important; }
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
 * Draw the line round the changed elements. Neighbours share one.
 *
 * @param {Document}          doc     The frame's document.
 * @param {string[]}          ids     Elementor's IDs of the changed elements.
 * @param {HTMLIFrameElement} [frame] The frame, which may be shown shrunk.
 * @return {?number} As drawLines().
 */
export function markElements( doc, ids, frame ) {
	const areas = [];
	ids.map( ( id ) => doc.querySelector( `[data-id="${ id }"]` ) )
		.map( ( element ) => element && extent( element ) )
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
