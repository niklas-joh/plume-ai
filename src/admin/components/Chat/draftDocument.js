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

	const around = new Set();
	draft.forEach( ( element ) => {
		for (
			let node = element.parentElement;
			node && node !== doc.documentElement;
			node = node.parentElement
		) {
			around.add( node );
		}
	} );
	around.forEach( ( node ) => {
		Array.from( node.children ).forEach( ( child ) => {
			if ( ! around.has( child ) && ! draft.has( child ) ) {
				child.setAttribute( 'inert', '' );
			}
		} );
	} );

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
function unpin( doc ) {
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
 * Draw one line round each run of changed parts, in place of any drawn before.
 *
 * @param {Document}        doc  The frame's document.
 * @param {Array<number[]>} runs From changedRuns().
 * @return {?number} Where the first line starts, from the top of the page; null when nothing is marked.
 */
export function markChanges( doc, runs ) {
	doc.querySelectorAll( `.${ MARK }` ).forEach( ( old ) => old.remove() );
	const view = doc.defaultView;
	let first = null;

	runs.forEach( ( [ from, to ] ) => {
		const boxes = [];
		for ( let number = from; number <= to; number++ ) {
			const part = doc.querySelector( `[${ PART }="${ number }"]` );
			if ( part ) {
				boxes.push( part.getBoundingClientRect() );
			}
		}
		if ( ! boxes.length ) {
			return;
		}
		const left = Math.max(
			4,
			Math.min( ...boxes.map( ( box ) => box.left ) ) - GAP
		);
		const right = Math.min(
			doc.documentElement.clientWidth - 4,
			Math.max( ...boxes.map( ( box ) => box.right ) ) + GAP
		);
		const top =
			Math.min( ...boxes.map( ( box ) => box.top ) ) + view.scrollY - GAP;
		const bottom =
			Math.max( ...boxes.map( ( box ) => box.bottom ) ) +
			view.scrollY +
			GAP;

		const mark = doc.createElement( 'div' );
		mark.className = MARK;
		mark.setAttribute( 'aria-hidden', 'true' );
		mark.style.cssText =
			'all:initial;position:absolute;box-sizing:border-box;pointer-events:none;z-index:2147483647;border:2px solid #3858e9;border-radius:8px;';
		mark.style.left = `${ left + view.scrollX }px`;
		mark.style.top = `${ top }px`;
		mark.style.width = `${ right - left }px`;
		mark.style.height = `${ bottom - top }px`;
		// Outside the body, so no theme rule or offset moves it.
		doc.documentElement.appendChild( mark );
		first = first ?? top;
	} );

	return first;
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
