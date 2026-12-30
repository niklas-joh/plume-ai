/**
 * What is done to the framed draft once it has loaded: the page the theme drew
 * is made something to read, and the changed parts are marked.
 *
 * The frame runs no scripts, so all of it is done from here.
 */
import { isShown } from '../Design/SampleFrame';

/** Attribute the server puts on each top level part of the draft. */
const PART = 'data-plume-part';
const MARK = 'plume-draft-outline';
// Room between a changed part and the line drawn round it.
const GAP = 10;
// Left above the first changed part when it is scrolled to.
const LEAD = 64;

/**
 * Whether the frame holds a draft worth showing: the draft itself, no wider than
 * its frame, with a first part that can be seen.
 *
 * @param {?Document} doc   The frame's document, null when it cannot be read.
 * @param {number}    width Width of the frame.
 * @return {boolean} False to show the draft as plain writing instead.
 */
export function isGoodDraft( doc, width ) {
	if ( ! doc?.querySelector( 'meta[name="plume-draft"]' ) ) {
		return false;
	}
	const first = doc.querySelector( `[${ PART }="0"]` );
	return (
		doc.documentElement.scrollWidth <= width + 1 &&
		Boolean( first ) &&
		isShown( first )
	);
}

/**
 * Whether the frame shows a changed post as it has to: no wider than its frame,
 * with each changed part there once, where it can be seen.
 *
 * @param {?Document} doc   The frame's document, null when it cannot be read.
 * @param {number}    width Width of the frame.
 * @param {number}    count How many parts the server marked, numbered from 0.
 * @return {boolean} False to show the changes as a list only.
 */
export function isGoodChange( doc, width, count ) {
	if (
		! doc?.querySelector( 'meta[name="plume-draft"]' ) ||
		doc.documentElement.scrollWidth > width + 1
	) {
		return false;
	}
	for ( let number = 0; number < count; number++ ) {
		// The post's own content may carry the same attribute.
		const found = doc.querySelectorAll( `[${ PART }="${ number }"]` );
		if (
			found.length !== 1 ||
			! isShown( found[ 0 ] ) ||
			! isUncut( found[ 0 ], width )
		) {
			return false;
		}
	}
	return true;
}

// Whether an element takes up room on the page that nothing around it cuts off.
function isUncut( element, width ) {
	const box = element.getBoundingClientRect();
	if (
		// One pixel is how text kept for screen readers is hidden.
		box.width <= 1 ||
		box.height <= 1 ||
		box.right <= 0 ||
		box.left >= width
	) {
		return false;
	}
	const doc = element.ownerDocument;
	for (
		let node = element.parentElement;
		node && node !== doc.body;
		node = node.parentElement
	) {
		const { overflowX, overflowY } =
			doc.defaultView.getComputedStyle( node );
		if (
			[ overflowX, overflowY ].every( ( v ) => ! v || v === 'visible' )
		) {
			continue;
		}
		const frame = node.getBoundingClientRect();
		if (
			box.top < frame.top - 1 ||
			box.bottom > frame.bottom + 1 ||
			box.left < frame.left - 1 ||
			box.right > frame.right + 1
		) {
			return false;
		}
	}
	return true;
}

// Themes turn quotes and dashes into their typeset forms, so only letters and figures are compared.
const bare = ( text ) =>
	text.replace( /[^\p{L}\p{N}]/gu, '' ).toLowerCase() || text.trim();

/**
 * Put out of use everything that is not the draft: the theme's menu, forms and
 * links, and every link in the draft itself. Its title stays readable.
 *
 * @param {Document} doc   The frame's document.
 * @param {string}   title The draft's title.
 */
function onlyForReading( doc, title ) {
	const draft = new Set( doc.querySelectorAll( `[${ PART }]` ) );
	doc.querySelectorAll( 'h1, h2' ).forEach( ( heading ) => {
		if ( bare( heading.textContent ) === bare( title ) ) {
			draft.add( heading );
		}
	} );

	const ancestors = new Set();
	draft.forEach( ( element ) => {
		for (
			let node = element.parentElement;
			node && node !== doc.documentElement;
			node = node.parentElement
		) {
			ancestors.add( node );
		}
	} );
	ancestors.forEach( ( node ) => {
		Array.from( node.children ).forEach( ( child ) => {
			if ( ! ancestors.has( child ) && ! draft.has( child ) ) {
				child.setAttribute( 'inert', '' );
			}
		} );
	} );

	still( doc );
}

/**
 * Stop everything on the framed page from being pressed or reached by keyboard.
 *
 * @param {Document} doc The frame's document.
 */
export function still( doc ) {
	doc.querySelectorAll(
		'a[href], area[href], button, input, select, textarea, summary, [tabindex]'
	).forEach( ( element ) => {
		element.setAttribute( 'tabindex', '-1' );
		element.style.pointerEvents = 'none';
	} );
}

/**
 * Stop things the theme pins to the window from covering the text. A bar across
 * the top stays where the page starts; anything else that floats is hidden.
 *
 * @param {Document} doc The frame's document.
 */
export function unpin( doc ) {
	const view = doc.defaultView;
	doc.body.querySelectorAll( '*' ).forEach( ( element ) => {
		const { position } = view.getComputedStyle( element );
		if ( position === 'sticky' ) {
			element.style.setProperty( 'position', 'relative', 'important' );
			element.style.setProperty( 'inset', 'auto', 'important' );
			return;
		}
		if ( position !== 'fixed' || element.querySelector( `[${ PART }]` ) ) {
			return;
		}
		const box = element.getBoundingClientRect();
		const isTopBar =
			box.top <= 1 &&
			box.width >= view.innerWidth * 0.9 &&
			box.height < view.innerHeight / 2;
		if ( isTopBar ) {
			element.style.setProperty( 'position', 'absolute', 'important' );
		} else {
			element.style.setProperty( 'visibility', 'hidden', 'important' );
		}
	} );
}

/**
 * Make a loaded draft ready to be read.
 *
 * @param {Document} doc   The frame's document.
 * @param {string}   title The draft's title.
 */
export function prepareDraft( doc, title ) {
	onlyForReading( doc, title );
	unpin( doc );
}

/**
 * Draw the line round each changed area, in place of any drawn before. It goes
 * over the page from outside and is never part of it.
 *
 * @param {Document} doc     The frame's document.
 * @param {Object[]} areas   `{left, top, right, bottom}` of each, as seen in the frame.
 * @param {number}   [scale] How much the frame is shrunk, so the line keeps its thickness.
 * @return {?number} Where the first line starts, from the top of the page; null when nothing is marked.
 */
export function drawLines( doc, areas, scale = 1 ) {
	doc.querySelectorAll( `.${ MARK }` ).forEach( ( old ) => old.remove() );
	const view = doc.defaultView;
	let first = null;

	areas.forEach( ( area ) => {
		const left = Math.max( 4, area.left - GAP );
		const right = Math.min(
			doc.documentElement.clientWidth - 4,
			area.right + GAP
		);
		const top = area.top + view.scrollY - GAP;

		const mark = doc.createElement( 'div' );
		mark.className = MARK;
		mark.setAttribute( 'aria-hidden', 'true' );
		// The white edge keeps it visible on a dark photo.
		mark.style.cssText = `all:initial;position:absolute;box-sizing:border-box;pointer-events:none;z-index:2147483647;border:${
			2 / scale
		}px solid #d9552b;border-radius:${ 8 / scale }px;outline:${
			1.5 / scale
		}px solid #fff;`;
		mark.style.left = `${ left + view.scrollX }px`;
		mark.style.top = `${ top }px`;
		mark.style.width = `${ right - left }px`;
		mark.style.height = `${ area.bottom - area.top + 2 * GAP }px`;
		// Outside the body, so no theme rule or offset moves it.
		doc.documentElement.appendChild( mark );
		first = first ?? top;
	} );

	return first;
}

/**
 * The area that holds all of some boxes.
 *
 * @param {Object[]} boxes `{left, top, right, bottom}` of each.
 * @return {Object} The same shape.
 */
export function around( boxes ) {
	return {
		left: Math.min( ...boxes.map( ( box ) => box.left ) ),
		top: Math.min( ...boxes.map( ( box ) => box.top ) ),
		right: Math.max( ...boxes.map( ( box ) => box.right ) ),
		bottom: Math.max( ...boxes.map( ( box ) => box.bottom ) ),
	};
}

/**
 * Draw one line round each run of changed parts of a draft.
 *
 * @param {Document}          doc     The frame's document.
 * @param {Array<number[]>}   runs    From changedRuns().
 * @param {HTMLIFrameElement} [frame] The frame, which may be shown shrunk.
 * @return {?number} As drawLines().
 */
export function markChanges( doc, runs, frame ) {
	const areas = [];
	runs.forEach( ( [ from, to ] ) => {
		const boxes = [];
		for ( let number = from; number <= to; number++ ) {
			const part = doc.querySelector( `[${ PART }="${ number }"]` );
			if ( part ) {
				boxes.push( part.getBoundingClientRect() );
			}
		}
		if ( boxes.length ) {
			areas.push( around( boxes ) );
		}
	} );

	return drawLines( doc, areas, scaleOf( frame ) );
}

/**
 * How much a frame is shown shrunk.
 *
 * @param {HTMLIFrameElement} [frame] The frame.
 * @return {number} 1 when it is shown as it is.
 */
export function scaleOf( frame ) {
	return frame?.getBoundingClientRect().width / frame?.clientWidth || 1;
}

/**
 * The parts the server marked as changed, each a run of its own.
 *
 * @param {number} count How many there are, numbered from 0.
 * @return {Array<number[]>} As markChanges() takes them.
 */
export function eachPart( count ) {
	return Array.from( { length: count }, ( _, i ) => [ i, i ] );
}

/**
 * How DraftFrame checks, stills and marks a saved post or page with a change in it.
 *
 * @param {string} label The frame's name.
 * @param {number} count How many parts the server marked.
 * @return {Object} `{label, isGood, prepare, mark}`.
 */
export function changeKind( label, count ) {
	return {
		label,
		isGood: ( doc, frame ) => {
			// Nothing new may wait behind a folded section, so all are opened before the
			// check. Sections that share a name would close each other.
			doc?.querySelectorAll( 'details' ).forEach( ( section ) => {
				section.removeAttribute( 'name' );
				section.open = true;
			} );
			return isGoodChange( doc, frame.clientWidth, count );
		},
		prepare: ( doc ) => {
			still( doc );
			unpin( doc );
		},
		mark: markChanges,
	};
}

/**
 * Bring the first changed part into view. One that is already there is left, so
 * the title above it stays on screen.
 *
 * @param {Document} doc The frame's document.
 * @param {number}   top Where its line starts.
 */
export function scrollToChange( doc, top ) {
	const first = doc.querySelector( `.${ MARK }` );
	if ( first?.getBoundingClientRect().bottom < doc.defaultView.innerHeight ) {
		return;
	}
	const isStill = window.matchMedia?.(
		'(prefers-reduced-motion: reduce)'
	).matches;
	doc.defaultView.scrollTo?.( {
		top: Math.max( 0, top - LEAD ),
		behavior: isStill ? 'instant' : 'smooth',
	} );
}
