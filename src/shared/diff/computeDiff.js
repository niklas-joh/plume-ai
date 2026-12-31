import { __, sprintf } from '@wordpress/i18n';
import { marked } from 'marked';
import DOMPurify from 'dompurify';
import { loadsNothing, siteAddress } from './siteAddress';

// Match MarkdownContent's marked config so the plan summary and the diff parse
// the same Markdown identically (GFM tables). The proposed content itself is
// parsed with `breaks` off, see parseProposed().
marked.setOptions( { breaks: true, gfm: true } );

// A sanitiser of its own, so its hook affects nothing else on the page.
const sanitiser = DOMPurify( window );

// The schemes WordPress saves (wp_allowed_protocols). An address with any other
// is kept as inert "unsafe:" text, so that it can still be named to the person
// reviewing and can never run or open anything.
const SAVED_SCHEMES = new Set(
	'http https ftp ftps mailto news irc irc6 ircs gopher nntp feed telnet mms rtsp sms svn tel fax xmpp webcal urn'.split(
		' '
	)
);

sanitiser.addHook( 'uponSanitizeAttribute', ( node, data ) => {
	if ( data.attrName !== 'href' ) {
		return;
	}
	const scheme = data.attrValue
		.replace( /\s/g, '' )
		.match( /^([a-z][a-z0-9+.-]*):/i );
	if ( scheme && ! SAVED_SCHEMES.has( scheme[ 1 ].toLowerCase() ) ) {
		data.attrValue = `unsafe:${ data.attrValue }`;
	}
} );

// Other schemes are kept because WordPress saves them. A style element or attribute,
// or a drawing, could hide text or cover the review's own notes, and form fields,
// dialogs and popovers could pose as part of wp-admin. The text comes from a model,
// so none of them is shown. SVG is left out altogether, and so are attributes that
// paint over or load things the review's notes would not name. MathML stays, for
// formulas.
const SANITISE = {
	USE_PROFILES: { html: true, mathMl: true },
	ALLOW_UNKNOWN_PROTOCOLS: true,
	FORBID_TAGS: [
		'style',
		'form',
		'input',
		'select',
		'textarea',
		'option',
		'button',
		'dialog',
	],
	FORBID_ATTR: [
		'style',
		'popover',
		'popovertarget',
		'background',
		'srcset',
		'mathbackground',
		'mathcolor',
		'xlink:href',
	],
};

/**
 * The proposed content as HTML, read the way saving reads it: block markup is
 * kept as it is, and in Markdown a single newline is not a line break.
 *
 * @param {string} text Proposed content.
 * @return {string} HTML.
 */
function parseProposed( text ) {
	return text.includes( '<!-- wp:' )
		? stripBlockMarkup( text )
		: marked.parse( text, { breaks: false } );
}

// Attributes that load something, by element.
const MEDIA_ATTRIBUTES = {
	img: [ 'src' ],
	video: [ 'src', 'poster' ],
	audio: [ 'src' ],
	source: [ 'src' ],
	track: [ 'src' ],
};

/**
 * Paragraph-level diff between two text strings.
 *
 * Normalises both sides to a common HTML representation before diffing:
 * the old text (WordPress block markup) has block comment delimiters stripped;
 * the new text (Markdown from the AI plan) is converted to HTML via `marked`
 * and sanitised with DOMPurify. Each top-level block element becomes one unit
 * in the LCS comparison. Blocks are aligned on their words; links, images,
 * formatting and line breaks are then compared and listed in `details`.
 *
 * @param {string} oldText  Current post content (raw WordPress block markup).
 * @param {string} newText  Proposed post content from the AI plan (Markdown).
 * @return {Array<{id: string, unchanged: string[], removedText: string|null, addedText: string|null, inlineHtml: string|null, details: Array<Object>, sameText?: boolean}>}
 */
export function computeDiff( oldText, newText ) {
	// Sanitise both sides: every block string flows untouched into DiffView's
	// and InlineDiff's dangerouslySetInnerHTML. The old (post-content) side can
	// carry markup authored by a lower-privileged contributor, and marked
	// passes raw HTML in the AI plan through unescaped — either could relay a
	// stored XSS payload into wp-admin without this.
	const oldRaw = stripBlockMarkup( oldText );
	const newRaw = parseProposed( newText );
	const oldHtml = sanitiser.sanitize( oldRaw, SANITISE );
	const newHtml = sanitiser.sanitize( newRaw, SANITISE );
	const oldBlocks = htmlToBlocks( oldHtml );
	const newBlocks = htmlToBlocks( newHtml );
	const ops = lcs( oldBlocks, newBlocks );
	const blocks = holdRemoteMedia( groupOps( ops ), mediaSources( oldHtml ) );
	return [ ...blocks, ...unshownChanges( oldRaw, newRaw ) ];
}

// ---------------------------------------------------------------------------
// What the view must not load, and what it cannot show
// ---------------------------------------------------------------------------

/**
 * @param {string} html HTML.
 * @return {DocumentFragment} The HTML parsed where nothing in it loads or runs.
 */
function inertFragment( html ) {
	const template = document.createElement( 'template' );
	template.innerHTML = html;
	return template.content;
}

/**
 * @param {string} html Sanitised HTML.
 * @return {Set<string>} Every file address it loads.
 */
function mediaSources( html ) {
	const sources = new Set();
	const fragment = inertFragment( html );
	for ( const [ tag, attributes ] of Object.entries( MEDIA_ATTRIBUTES ) ) {
		for ( const el of fragment.querySelectorAll( tag ) ) {
			attributes.forEach( ( name ) => {
				if ( el.hasAttribute( name ) ) {
					sources.add( fullAddress( el.getAttribute( name ) ) );
				}
			} );
		}
	}
	return sources;
}

/**
 * The address a browser would request. Unlike urlKey(), nothing is decoded,
 * so two different requests never count as one.
 *
 * @param {string} src Address as written.
 * @return {string} The full address, or the text itself when it is not one.
 */
function fullAddress( src ) {
	try {
		return new URL( src, siteAddress() ).href;
	} catch {
		return src;
	}
}

/**
 * @param {string}      src   File address as written.
 * @param {Set<string>} known Addresses the post already loads, as fullAddress() gives them.
 * @return {boolean} Whether loading it would reach a new address on another site.
 */
function isElsewhere( src, known ) {
	if ( known.has( fullAddress( src ) ) ) {
		return false;
	}
	try {
		const url = new URL( src, siteAddress() );
		return (
			url.protocol !== 'data:' &&
			url.origin !== new URL( siteAddress() ).origin
		);
	} catch {
		return true;
	}
}

/**
 * @param {Element} whole Picture or file that is not loaded.
 * @return {string} What to show in its place.
 */
function standInFor( whole ) {
	const image =
		whole.localName === 'img' ? whole : whole.querySelector?.( 'img' );
	if ( ! loadsNothing() ) {
		return image
			? __( '[Picture from another site, not loaded]', 'plume' )
			: __( '[File from another site, not loaded]', 'plume' );
	}
	if ( ! image ) {
		return __( '[File]', 'plume' );
	}
	const alt = ( image.getAttribute( 'alt' ) ?? '' ).trim();
	return alt
		? /* translators: %s: description of a picture. */
			sprintf( __( '[Picture: %s]', 'plume' ), alt )
		: __( '[Picture]', 'plume' );
}

/**
 * Puts words in place of pictures and other files from another site. A proposal
 * is only a suggestion until applied, so drawing it fetches nothing new from
 * elsewhere. The notes under the row name each address.
 *
 * @param {string}      html  Sanitised HTML of one row.
 * @param {Set<string>} known Addresses the post already loads.
 * @return {string} The HTML, safe to draw.
 */
function holdElsewhere( html, known ) {
	const fragment = inertFragment( html );
	const elsewhere = Array.from(
		fragment.querySelectorAll( Object.keys( MEDIA_ATTRIBUTES ).join() )
	).filter( ( el ) =>
		MEDIA_ATTRIBUTES[ el.localName ].some(
			( name ) =>
				el.hasAttribute( name ) &&
				( loadsNothing() ||
					isElsewhere( el.getAttribute( name ), known ) )
		)
	);
	if ( ! elsewhere.length ) {
		return html;
	}
	for ( const el of elsewhere ) {
		const whole = el.closest( 'video, audio, picture' ) ?? el;
		if ( ! fragment.contains( whole ) ) {
			continue;
		}
		const stand = document.createElement( 'em' );
		stand.textContent = standInFor( whole );
		whole.replaceWith( stand );
	}
	const box = document.createElement( 'template' );
	box.content.append( fragment );
	return box.innerHTML;
}

/**
 * @param {Array}       blocks computeDiff blocks.
 * @param {Set<string>} known  Addresses the post already loads.
 * @return {Array} The blocks with nothing in them that reaches a new address.
 */
function holdRemoteMedia( blocks, known ) {
	const hold = ( html ) => ( html ? holdElsewhere( html, known ) : html );
	return blocks.map( ( block ) => ( {
		...block,
		unchanged: block.unchanged.map( hold ),
		removedText: hold( block.removedText ),
		addedText: hold( block.addedText ),
		inlineHtml: hold( block.inlineHtml ),
	} ) );
}

// Elements the view leaves out, by what to call them.
const UNSHOWN = {
	iframe: 'frame',
	embed: 'file',
	object: 'file',
	script: 'code',
	style: 'code',
	svg: 'drawing',
	form: 'form',
	input: 'form',
	select: 'form',
	textarea: 'form',
	button: 'form',
};

/**
 * @param {string} html HTML as saved or as proposed, before sanitising.
 * @return {Array<{what: string, src: string, key: string}>} What the view leaves out of it.
 */
function unshownParts( html ) {
	const fragment = inertFragment( html );
	const selector = Object.keys( UNSHOWN ).join();
	const parts = Array.from( fragment.querySelectorAll( selector ) )
		.filter( ( el ) => ! el.parentElement?.closest( selector ) )
		.map( ( el ) => {
			const what = UNSHOWN[ el.localName ];
			const src =
				el.getAttribute( 'src' ) ?? el.getAttribute( 'data' ) ?? '';
			// One with an address is the same thing however it is written, unless
			// its content is written inline.
			const byAddress = src && ! el.hasAttribute( 'srcdoc' );
			const key = `${ what } ${ byAddress ? urlKey( src ) : el.outerHTML }`;
			return { what, src, key };
		} );
	const walker = document.createTreeWalker(
		fragment,
		window.NodeFilter.SHOW_COMMENT
	);
	while ( walker.nextNode() ) {
		const [ , what ] =
			walker.currentNode.data.match( /^(more|nextpage)\b/ ) ?? [];
		if ( what ) {
			parts.push( { what, src: '', key: what } );
		}
	}
	return parts;
}

/**
 * @param {Array<{key: string}>} parts Parts of one version.
 * @param {Array<{key: string}>} other Parts of the other.
 * @return {Array} Those in the first with no partner in the second.
 */
function onlyIn( parts, other ) {
	const left = other.map( ( part ) => part.key );
	return parts.filter( ( part ) => {
		const at = left.indexOf( part.key );
		if ( at === -1 ) {
			return true;
		}
		left.splice( at, 1 );
		return false;
	} );
}

/**
 * A closing row naming what the change removes or adds that the view cannot
 * draw, such as an embedded frame. Without it, Apply would do so unseen.
 *
 * @param {string} oldText Current post content.
 * @param {string} newRaw  Proposed content as HTML, before sanitising.
 * @return {Array} No blocks, or one.
 */
function unshownChanges( oldText, newRaw ) {
	const before = unshownParts( oldText );
	const after = unshownParts( newRaw );
	const removed = onlyIn( before, after );
	const added = onlyIn( after, before );
	if ( ! removed.length && ! added.length ) {
		return [];
	}
	const label = `<p>${ escapeHtml(
		__( 'Content this view cannot show', 'plume' )
	) }</p>`;
	return [
		{
			id: 'diff-unshown',
			unchanged: [],
			removedText: removed.length ? label : null,
			addedText: added.length ? label : null,
			inlineHtml: null,
			details: [
				...removed.map( ( { what, src } ) => ( {
					type: `${ what }-removed`,
					from: src,
				} ) ),
				...added.map( ( { what, src } ) => ( {
					type: `${ what }-added`,
					to: src,
				} ) ),
			],
		},
	];
}

// ---------------------------------------------------------------------------
// Word-level (intra-block) diff
// ---------------------------------------------------------------------------

// Below this similarity the two blocks are effectively unrelated (a genuine
// rewrite), so an inline word diff would be noise — fall back to before/after.
const INLINE_SIMILARITY_THRESHOLD = 0.4;

// Everything else is a block element: it ends a run of loose text and a line.
const INLINE_TAGS = new Set(
	'a abbr b bdi bdo big br cite code del dfn em font i img input ins kbd mark math q s samp small span strike strong sub sup time u var wbr'.split(
		' '
	)
);

// Tags whose presence on words is compared, mapped to one name per look.
const FORMAT_TAGS = {
	b: 'strong',
	strong: 'strong',
	i: 'em',
	em: 'em',
	strike: 's',
	del: 's',
	s: 's',
	code: 'code',
	u: 'u',
	sub: 'sub',
	sup: 'sup',
	mark: 'mark',
};

// Block tags whose text is prose enough to word-diff meaningfully. Lists,
// tables, quotes and preformatted blocks are left to the before/after layout.
const INLINE_DIFF_TAGS = [ 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ];

/**
 * HTML-escape a plain-text token before it is wrapped in del/ins markup.
 *
 * @param {string} text
 * @return {string}
 */
function escapeHtml( text ) {
	return text
		.replace( /&/g, '&amp;' )
		.replace( /</g, '&lt;' )
		.replace( />/g, '&gt;' );
}

/**
 * Word-level comparison of two described blocks.
 *
 * @param {Object} before Description of the old block.
 * @param {Object} after  Description of the new block.
 * @return {{ops: Array<{type: string, text: string}>, similarity: number}} Edit ops and the share of words kept (0 to 1).
 */
function compareWords( before, after ) {
	const oldTokens = before.text.split( ' ' ).filter( Boolean );
	const newTokens = after.text.split( ' ' ).filter( Boolean );
	if ( oldTokens.length === 0 || newTokens.length === 0 ) {
		return { ops: [], similarity: 0 };
	}

	const ops = lcsTokens( oldTokens, newTokens );
	const equalCount = ops.filter( ( op ) => op.type === 'equal' ).length;
	return {
		ops,
		similarity:
			( 2 * equalCount ) / ( oldTokens.length + newTokens.length ),
	};
}

/**
 * Build a word-level inline diff between a removed and an added block.
 *
 * Returns a single sanitised HTML string in which unchanged words render
 * plainly, deleted words are wrapped in `<del>` and inserted words in `<ins>`,
 * so a one-word edit reads as one struck word plus one new word rather than two
 * whole paragraphs. Returns `null` when an inline diff would not be meaningful:
 * non-prose blocks (lists, tables…), mismatched block tags, or a similarity
 * below the threshold (a genuine rewrite), leaving the before/after layout.
 *
 * @param {Object} before Description of the removed block.
 * @param {Object} after  Description of the added block.
 * @param {Object} words  Result of compareWords() for the two.
 * @return {string|null}
 */
function computeInlineDiff( before, after, words ) {
	const { ops, similarity } = words;
	const oldTag = before.tag;
	const newTag = after.tag;

	// Only inline-diff prose blocks, and only when both sides are the same kind
	// of block: a paragraph turning into a heading would show no word marks.
	if ( oldTag !== newTag || ! INLINE_DIFF_TAGS.includes( newTag ) ) {
		return null;
	}
	if ( similarity < INLINE_SIMILARITY_THRESHOLD ) {
		return null;
	}

	// Coalesce consecutive same-type ops so runs of changed words share one
	// del/ins wrapper rather than one per word.
	const parts = [];
	let run = null;
	const flush = () => {
		if ( ! run ) {
			return;
		}
		const text = escapeHtml( run.words.join( ' ' ) );
		if ( run.type === 'equal' ) {
			parts.push( text );
		} else if ( run.type === 'remove' ) {
			parts.push( `<del class="plume-diff-del">${ text }</del>` );
		} else {
			parts.push( `<ins class="plume-diff-ins">${ text }</ins>` );
		}
		run = null;
	};
	for ( const op of ops ) {
		if ( ! run || run.type !== op.type ) {
			flush();
			run = { type: op.type, words: [] };
		}
		run.words.push( op.text );
	}
	flush();

	const inner = parts.join( ' ' );
	const html = `<${ newTag }>${ inner }</${ newTag }>`;

	return DOMPurify.sanitize( html, {
		ALLOWED_TAGS: [ ...INLINE_DIFF_TAGS, 'del', 'ins' ],
		ALLOWED_ATTR: [ 'class' ],
	} );
}

/**
 * Word-level LCS over two token arrays.
 *
 * Tokens must match exactly: a change of capitals is an edit and shows as one.
 *
 * @param {string[]} oldTokens
 * @param {string[]} newTokens
 * @return {Array<{type: string, text: string}>}
 */
export function lcsTokens( oldTokens, newTokens ) {
	const m = oldTokens.length;
	const n = newTokens.length;

	const dp = Array.from( { length: m + 1 }, () =>
		new Array( n + 1 ).fill( 0 )
	);
	for ( let i = 1; i <= m; i++ ) {
		for ( let j = 1; j <= n; j++ ) {
			dp[ i ][ j ] =
				oldTokens[ i - 1 ] === newTokens[ j - 1 ]
					? dp[ i - 1 ][ j - 1 ] + 1
					: Math.max( dp[ i - 1 ][ j ], dp[ i ][ j - 1 ] );
		}
	}

	const ops = [];
	let i = m;
	let j = n;
	while ( i > 0 || j > 0 ) {
		if ( i > 0 && j > 0 && oldTokens[ i - 1 ] === newTokens[ j - 1 ] ) {
			ops.unshift( { type: 'equal', text: oldTokens[ i - 1 ] } );
			i--;
			j--;
		} else if (
			j > 0 &&
			( i === 0 || dp[ i ][ j - 1 ] >= dp[ i - 1 ][ j ] )
		) {
			ops.unshift( { type: 'add', text: newTokens[ j - 1 ] } );
			j--;
		} else {
			ops.unshift( { type: 'remove', text: oldTokens[ i - 1 ] } );
			i--;
		}
	}
	return ops;
}

// ---------------------------------------------------------------------------
// Normalisation helpers
// ---------------------------------------------------------------------------

/**
 * Strips WordPress block comment delimiters, leaving clean inner HTML.
 *
 * @param {string} raw  Raw WordPress post content.
 * @return {string}
 */
function stripBlockMarkup( raw ) {
	// `[^>]*?` stops at the first `>`, so a delimiter whose JSON attributes
	// contain a literal `>` (rare for core blocks) would not be fully stripped.
	return raw.replace( /<!--\s*\/?wp:[^>]*?-->/g, '' ).trim();
}

/**
 * Splits an HTML string into blocks, each one diffable unit.
 *
 * A block element is one block. Loose text and inline elements between block
 * elements (classic content, or a block's inline HTML) are gathered into one
 * block per paragraph, ended by a blank line. A single newline in loose text
 * becomes `<br>`, as WordPress shows it. Falls back to double-newline splitting
 * where there is no DOM.
 *
 * @param {string} html  Sanitised HTML string to split.
 * @return {string[]}    Block `outerHTML` strings, or the inner HTML of a loose run.
 */
function htmlToBlocks( html ) {
	if ( typeof document === 'undefined' ) {
		return html
			.split( /\n\n+/ )
			.map( ( p ) => p.trim() )
			.filter( Boolean );
	}
	// A template is inert: nothing in it loads or runs while it is read.
	const template = document.createElement( 'template' );
	template.innerHTML = html;
	const doc = template.content.ownerDocument;
	const blocks = [];
	let run = [];
	const flush = () => {
		const block = serialiseRun( run, doc );
		if ( block ) {
			blocks.push( block );
		}
		run = [];
	};

	for ( const node of template.content.childNodes ) {
		if ( node.nodeType === node.TEXT_NODE ) {
			node.textContent.split( /\n\s*\n/ ).forEach( ( part, i ) => {
				if ( i > 0 ) {
					flush();
				}
				run.push( doc.createTextNode( part ) );
			} );
		} else if ( node.nodeType === node.ELEMENT_NODE ) {
			if ( INLINE_TAGS.has( node.localName ) ) {
				run.push( node.cloneNode( true ) );
			} else {
				flush();
				blocks.push( node.outerHTML );
			}
		}
	}
	flush();
	return blocks;
}

/**
 * Turns a run of loose nodes into the HTML of one block.
 *
 * @param {Node[]}   nodes Text nodes and inline elements, in order.
 * @param {Document} doc   Inert document that owns the nodes.
 * @return {string} Inner HTML, or '' when the run shows neither text nor an image.
 */
function serialiseRun( nodes, doc ) {
	const box = doc.createElement( 'div' );
	box.append( ...nodes );
	box.normalize();
	// Newlines around the run only separate it from its neighbours.
	const { firstChild, lastChild } = box;
	if ( firstChild && firstChild.nodeType === firstChild.TEXT_NODE ) {
		firstChild.textContent = firstChild.textContent.trimStart();
	}
	if ( lastChild && lastChild.nodeType === lastChild.TEXT_NODE ) {
		lastChild.textContent = lastChild.textContent.trimEnd();
	}

	const walker = doc.createTreeWalker( box, window.NodeFilter.SHOW_TEXT );
	const textNodes = [];
	while ( walker.nextNode() ) {
		textNodes.push( walker.currentNode );
	}
	for ( const node of textNodes ) {
		let text = node.textContent;
		if ( node.previousSibling?.localName === 'br' ) {
			text = text.replace( /^\n/, '' );
		}
		const parts = text
			.split( '\n' )
			.flatMap( ( line, i ) =>
				i > 0 ? [ doc.createElement( 'br' ), line ] : [ line ]
			);
		node.replaceWith( ...parts );
	}

	if (
		! box.textContent.trim() &&
		! box.querySelector( 'img, video, audio' )
	) {
		return '';
	}
	return box.innerHTML.trim();
}

/**
 * Reads from one block everything the diff compares, so each block is parsed once.
 *
 * `text` holds the words (capitals kept), `breaks` where lines and elements such
 * as list items end (counted in non-space characters), `formats` the text each
 * formatting tag covers, and `key` what blocks are aligned on.
 *
 * @param {string} html  A block from htmlToBlocks().
 * @return {{tag: string, text: string, breaks: string, links: Array<{text: string, href: string, at: number}>, images: Array<{kind: string, src: string, alt: string}>, formats: Object<string, string>, key: string}}
 */
function describeBlock( html ) {
	const template = document.createElement( 'template' );
	template.innerHTML = html;
	const root = template.content;

	let raw = '';
	let count = 0;
	const breaks = new Set();
	const links = [];
	const images = [];
	const collect = ( el ) => {
		const name = el.localName;
		if (
			( name === 'a' || name === 'area' ) &&
			el.hasAttribute( 'href' )
		) {
			links.push( {
				text: collapse( el.textContent ),
				href: el.getAttribute( 'href' ),
				at: count,
			} );
		}
		for ( const attribute of MEDIA_ATTRIBUTES[ name ] ?? [] ) {
			if ( el.hasAttribute( attribute ) ) {
				images.push( {
					kind: name === 'img' ? 'image' : 'media',
					src: el.getAttribute( attribute ),
					alt: ( el.getAttribute( 'alt' ) ?? '' ).trim(),
				} );
			}
		}
	};
	const append = ( value ) => {
		raw += value;
		count += value.replace( /\s/g, '' ).length;
	};
	const addBreak = () => {
		breaks.add( count );
		raw += ' ';
	};
	const walk = ( parent, inPre ) => {
		for ( const node of parent.childNodes ) {
			if ( node.nodeType === node.TEXT_NODE ) {
				if ( ! inPre ) {
					append( node.textContent );
					continue;
				}
				// Inside preformatted text a newline is a line break.
				node.textContent.split( '\n' ).forEach( ( line, i ) => {
					if ( i > 0 ) {
						addBreak();
					}
					append( line );
				} );
			} else if ( node.localName === 'br' ) {
				addBreak();
			} else if ( node.nodeType === node.ELEMENT_NODE ) {
				collect( node );
				const isBlock = ! INLINE_TAGS.has( node.localName );
				if ( isBlock ) {
					addBreak();
				}
				walk( node, inPre || node.localName === 'pre' );
				if ( isBlock ) {
					addBreak();
				}
			}
		}
	};
	walk( root, false );

	const tag = blockTag( root );
	const text = collapse( raw );

	let key = `${ tag }:${ text }`;
	if ( ! text ) {
		// Without words, only the sources tell one image from another.
		key += images.map( ( img ) => urlKey( img.src ) ).join( ' ' );
	}

	return {
		tag,
		text,
		// A break at either end of the block changes nothing on screen.
		breaks: [ ...breaks ]
			.filter( ( at ) => at > 0 && at < count )
			.join( ',' ),
		links,
		images,
		formats: coveredText( root ),
		key,
	};
}

/**
 * The tag a block is compared as.
 *
 * Anything but a single block element counts as a paragraph, so loose text
 * matches Markdown's `<p>`. A figure around one element is compared as that
 * element, and an image as a paragraph, so core image and table blocks match
 * their Markdown forms.
 *
 * @param {DocumentFragment} root Parsed block.
 * @return {string} Tag name.
 */
function blockTag( root ) {
	const nodes = Array.from( root.childNodes ).filter(
		( node ) =>
			node.nodeType === node.ELEMENT_NODE ||
			( node.nodeType === node.TEXT_NODE && node.textContent.trim() )
	);
	let [ el ] = nodes;
	if (
		nodes.length !== 1 ||
		el.nodeType !== el.ELEMENT_NODE ||
		INLINE_TAGS.has( el.localName )
	) {
		return 'p';
	}
	if ( el.localName === 'figure' && el.children.length === 1 ) {
		[ el ] = el.children;
		const inner =
			el.localName === 'a' && el.children.length === 1
				? el.children[ 0 ]
				: el;
		return inner.localName === 'img' ? 'p' : el.localName;
	}
	return el.localName;
}

/**
 * The text each formatting tag covers, without spaces.
 *
 * @param {DocumentFragment} root Parsed block.
 * @return {Object<string, string>} Covered text by tag; preformatted text is left out.
 */
function coveredText( root ) {
	const formats = {};
	const canonical = ( el ) => FORMAT_TAGS[ el.localName ];
	for ( const el of root.querySelectorAll(
		Object.keys( FORMAT_TAGS ).join( ',' )
	) ) {
		const tag = canonical( el );
		let parent = el.parentElement;
		while ( parent && canonical( parent ) !== tag ) {
			parent = parent.parentElement;
		}
		// The same formatting nested in itself must not count its text twice.
		if ( parent || el.closest( 'pre' ) ) {
			continue;
		}
		formats[ tag ] =
			( formats[ tag ] ?? '' ) + el.textContent.replace( /\s/g, '' );
	}
	return formats;
}

/**
 * @param {string} value Text.
 * @return {string} The text on one line, single spaced and trimmed.
 */
function collapse( value ) {
	return value.replace( /\s+/g, ' ' ).trim();
}

/**
 * A comparable form of a link target or image source, so two spellings of one
 * address (encoded or literal, root-relative or absolute) count as the same.
 *
 * @param {string} url Address as written.
 * @return {string}
 */
function urlKey( url ) {
	let href;
	try {
		href = new URL( url, siteAddress() ).href;
	} catch {
		return url.trim();
	}
	try {
		href = decodeURI( href );
	} catch {
		// A stray "%" cannot be decoded; compare the encoded form.
	}
	return href.replace( /%[0-9a-f]{2}/gi, ( code ) => code.toUpperCase() );
}

// ---------------------------------------------------------------------------
// Comparing what the words do not show
// ---------------------------------------------------------------------------

/**
 * Whether a link only spells out its own address. Markdown links a full
 * address, a "www." address or an email by itself, so such a link appearing or
 * going is not a change. A file name such as "readme.md" is not one of those.
 *
 * @param {{text: string, href: string}} link Link.
 * @return {boolean}
 */
function isOwnAddress( { text, href } ) {
	const forms = [];
	if ( /^www\./i.test( text ) ) {
		forms.push( `http://${ text }` );
	}
	if ( text.includes( '@' ) ) {
		forms.push( `mailto:${ text }` );
	}
	// Other words must not count as a relative address: "pricing" to /pricing is a link.
	if ( /^([a-z][a-z0-9+.-]*:|\/)/i.test( text ) ) {
		forms.push( text );
	}
	const target = urlKey( href );
	return forms.some( ( form ) => urlKey( form ) === target );
}

/**
 * Removes the first item of a list that passes a test, and returns it.
 *
 * @param {Array}    list  List to take from.
 * @param {Function} test  Predicate.
 * @return {Object|undefined} The item.
 */
function take( list, test ) {
	const index = list.findIndex( test );
	return index < 0 ? undefined : list.splice( index, 1 )[ 0 ];
}

/**
 * Matches two lists in order, so that items which swap places do not match.
 *
 * @param {Array}    before Old items.
 * @param {Array}    after  New items.
 * @param {Function} keyOf  What makes two items the same.
 * @return {{kept: Array<Array>, removed: Array, added: Array}} Matched pairs and what is left of each side.
 */
function matchInOrder( before, after, keyOf ) {
	const kept = [];
	const removed = [];
	const added = [];
	let i = 0;
	let j = 0;
	for ( const { type } of lcsTokens(
		before.map( keyOf ),
		after.map( keyOf )
	) ) {
		if ( type === 'equal' ) {
			kept.push( [ before[ i++ ], after[ j++ ] ] );
		} else if ( type === 'remove' ) {
			removed.push( before[ i++ ] );
		} else {
			added.push( after[ j++ ] );
		}
	}
	return { kept, removed, added };
}

/**
 * Pairs the links of two versions of a block.
 *
 * @param {Array}   oldLinks Links before.
 * @param {Array}   newLinks Links after.
 * @param {boolean} sameText Whether the words are the same, so positions can be compared.
 * @return {Array<Object>} Notes.
 */
function compareLinks( oldLinks, newLinks, sameText ) {
	const withKey = ( link ) => ( { ...link, key: urlKey( link.href ) } );
	const before = oldLinks.map( withKey );
	const after = newLinks.map( withKey );
	const changed = [];
	const moved = [];
	const compare = ( old, link ) => {
		if ( old.key !== link.key ) {
			changed.push( [ old, link ] );
		} else if ( sameText && old.at !== link.at ) {
			moved.push( link );
		}
	};
	let removed = [];
	let added = [];

	const aligned =
		before.length === after.length &&
		before.every( ( old, i ) => old.text === after[ i ].text );
	if ( aligned ) {
		// The same words are linked, so pair by position: this shows two links
		// with the same words swapping addresses.
		before.forEach( ( old, i ) => compare( old, after[ i ] ) );
	} else {
		const match = matchInOrder( before, after, ( link ) =>
			JSON.stringify( [ link.text, link.key ] )
		);
		match.kept.forEach( ( [ old, link ] ) => compare( old, link ) );
		added = match.added;
		removed = match.removed.filter( ( old ) => {
			const link = take( added, ( item ) => item.text === old.text );
			if ( link && link.key === old.key ) {
				// With edited words, a new order is on screen already.
				if ( sameText ) {
					moved.push( link );
				}
			} else if ( link ) {
				changed.push( [ old, link ] );
			}
			return ! link;
		} );
		removed = removed.filter( ( old ) => {
			const link = take( added, ( item ) => item.key === old.key );
			if ( link ) {
				moved.push( link );
			}
			return ! link;
		} );
		while ( removed.length && added.length ) {
			changed.push( [ removed.shift(), added.shift() ] );
		}
	}

	return [
		...changed.map( ( [ old, link ] ) => ( {
			type: 'link-changed',
			from: old.href,
			to: link.href,
		} ) ),
		...removed
			.filter( ( link ) => ! isOwnAddress( link ) )
			.map( ( link ) => ( { type: 'link-removed', from: link.href } ) ),
		...added
			.filter( ( link ) => ! isOwnAddress( link ) )
			.map( ( link ) => ( { type: 'link-added', to: link.href } ) ),
		...moved
			.filter( ( link ) => ! isOwnAddress( link ) )
			.map( ( link ) => ( { type: 'link-moved', to: link.href } ) ),
	];
}

/**
 * Pairs the images, or the other media, of two versions of a block. With as
 * many on each side they pair by position, so two swapping places show.
 *
 * @param {Array} oldImages Images before.
 * @param {Array} newImages Images after.
 * @return {Array<Object>} Notes.
 */
function compareImages( oldImages, newImages ) {
	const match =
		oldImages.length === newImages.length
			? {
					kept: oldImages.map( ( old, i ) => [
						old,
						newImages[ i ],
					] ),
					removed: [],
					added: [],
				}
			: matchInOrder( oldImages, newImages, ( img ) =>
					urlKey( img.src )
				);
	const details = [];
	for ( const [ old, img ] of match.kept ) {
		if ( urlKey( old.src ) !== urlKey( img.src ) ) {
			details.push( {
				type: `${ img.kind }-changed`,
				from: old.src,
				to: img.src,
			} );
		} else if ( old.alt !== img.alt ) {
			details.push( {
				type: 'alt-changed',
				from: old.alt,
				to: img.alt,
			} );
		}
	}
	return [
		...details,
		...removedDetails( { images: match.removed } ),
		...addedDetails( { links: [], images: match.added } ),
	];
}

/**
 * Lists how two related blocks differ beyond their words.
 *
 * With the same words an empty list means the block is unchanged. With edited
 * words the edit itself is already on screen, so formatting is only noted when a
 * kind of it appears or disappears.
 *
 * @param {Object} before Description of the old block.
 * @param {Object} after  Description of the new block.
 * @return {Array<{type: string, from?: string, to?: string}>}
 */
function describeChanges( before, after ) {
	const sameText = before.text === after.text;
	const ofKind = ( block, kind ) =>
		block.images.filter( ( img ) => img.kind === kind );
	const details = [
		...compareLinks( before.links, after.links, sameText ),
		...[ 'image', 'media' ].flatMap( ( kind ) =>
			compareImages( ofKind( before, kind ), ofKind( after, kind ) )
		),
	];

	const tags = Object.keys( { ...before.formats, ...after.formats } );
	const reformatted = sameText
		? tags.some( ( tag ) => before.formats[ tag ] !== after.formats[ tag ] )
		: tags.some(
				( tag ) => ! before.formats[ tag ] !== ! after.formats[ tag ]
			);
	if ( reformatted ) {
		details.push( { type: 'formatting' } );
	}
	if ( sameText && before.breaks !== after.breaks ) {
		details.push( { type: 'breaks' } );
	}
	return details;
}

/**
 * Notes for a block with no counterpart to compare with: every address it adds.
 *
 * @param {Object} block Description of the new block.
 * @return {Array<Object>}
 */
function addedDetails( block ) {
	const { links, images } = block;
	return [
		...links
			.filter( ( link ) => ! isOwnAddress( link ) )
			.map( ( link ) => ( { type: 'link-added', to: link.href } ) ),
		...images.map( ( img ) => ( {
			type: `${ img.kind }-added`,
			to: img.src,
		} ) ),
	];
}

/**
 * Notes for a block that goes: its images, which show no strike-through.
 *
 * @param {Object} block Description of the old block.
 * @return {Array<Object>}
 */
function removedDetails( block ) {
	return block.images.map( ( img ) => ( {
		type: `${ img.kind }-removed`,
		from: img.src,
	} ) );
}

// ---------------------------------------------------------------------------
// Internal diff helpers
// ---------------------------------------------------------------------------

/**
 * Compute edit ops via LCS over the blocks' words.
 *
 * Returns ops of type `equal` (with `text` old, `newText` new and `details`),
 * `remove` or `add` (with `text` and its description, `block`). Among the ways
 * to keep the most blocks, the one with the most identical ones wins, so
 * repeated text ("Read more" twice) stays with its twin.
 *
 * @param {string[]} oldParas
 * @param {string[]} newParas
 * @return {Array<Object>}
 */
function lcs( oldParas, newParas ) {
	const m = oldParas.length;
	const n = newParas.length;

	const oldBlocks = oldParas.map( describeBlock );
	const newBlocks = newParas.map( describeBlock );

	// An identical pair scores one more than a same-words pair. The base is
	// large enough that bonuses never outweigh an extra matched block.
	const base = Math.min( m, n ) + 1;
	const matches = oldBlocks.map( ( before ) =>
		newBlocks.map( ( after ) => {
			if ( before.key !== after.key ) {
				return null;
			}
			const details = describeChanges( before, after );
			return { details, score: details.length ? base : base + 1 };
		} )
	);

	// Build LCS table.
	const dp = Array.from( { length: m + 1 }, () =>
		new Array( n + 1 ).fill( 0 )
	);
	for ( let i = 1; i <= m; i++ ) {
		for ( let j = 1; j <= n; j++ ) {
			const match = matches[ i - 1 ][ j - 1 ];
			dp[ i ][ j ] = Math.max(
				dp[ i - 1 ][ j ],
				dp[ i ][ j - 1 ],
				match ? dp[ i - 1 ][ j - 1 ] + match.score : 0
			);
		}
	}

	// Backtrack to extract edit sequence.
	const ops = [];
	let i = m;
	let j = n;
	while ( i > 0 || j > 0 ) {
		const match = i > 0 && j > 0 ? matches[ i - 1 ][ j - 1 ] : null;
		if ( match && dp[ i ][ j ] === dp[ i - 1 ][ j - 1 ] + match.score ) {
			ops.unshift( {
				type: 'equal',
				text: oldParas[ i - 1 ],
				newText: newParas[ j - 1 ],
				details: match.details,
			} );
			i--;
			j--;
		} else if (
			j > 0 &&
			( i === 0 || dp[ i ][ j - 1 ] >= dp[ i - 1 ][ j ] )
		) {
			ops.unshift( {
				type: 'add',
				text: newParas[ j - 1 ],
				block: newBlocks[ j - 1 ],
			} );
			j--;
		} else {
			ops.unshift( {
				type: 'remove',
				text: oldParas[ i - 1 ],
				block: oldBlocks[ i - 1 ],
			} );
			i--;
		}
	}
	return ops;
}

/**
 * Builds the changed part of a DiffBlock from a removed and/or an added block.
 *
 * @param {Object|undefined} removed Remove op.
 * @param {Object|undefined} added   Add op.
 * @return {{removedText: string|null, addedText: string|null, inlineHtml: string|null, details: Array<Object>}}
 */
function pairBlocks( removed, added ) {
	const pair = {
		removedText: removed?.text ?? null,
		addedText: added?.text ?? null,
		inlineHtml: null,
		details: [],
	};
	if ( removed && added ) {
		const before = removed.block;
		const after = added.block;
		const words = compareWords( before, after );
		// A modified (not wholly replaced) paragraph gets a word-level
		// inline diff so a small edit doesn't read as two whole paragraphs.
		pair.inlineHtml = computeInlineDiff( before, after, words );

		const isImageOnly = ( block ) => ! block.text && block.images.length;
		const related =
			pair.inlineHtml ||
			( isImageOnly( before ) && isImageOnly( after ) ) ||
			( before.tag === after.tag &&
				words.similarity >= INLINE_SIMILARITY_THRESHOLD );
		if ( related ) {
			pair.details = describeChanges( before, after );
			return pair;
		}
	}
	pair.details = [
		...( removed ? removedDetails( removed.block ) : [] ),
		...( added ? addedDetails( added.block ) : [] ),
	];
	return pair;
}

/**
 * Group a flat ops list into DiffBlock objects.
 *
 * Each change region (a maximal run of non-equal ops between two unchanged
 * anchors) is split into its removed and added paragraphs, then paired
 * positionally — removed paragraph N with added paragraph N — so a lightly
 * edited paragraph pairs with its counterpart and gets a word-level inline
 * diff, instead of a whole run of removals followed by a whole run of
 * additions (which is how the block-level LCS emits a region with no identical
 * paragraphs to anchor on). Leftover removals/additions become pure
 * deletions/insertions. A trailing run of equal ops becomes a final
 * unchanged-only block. A pair with the same words but other differences is a
 * change of its own (`sameText`), and ends the region like any equal pair.
 *
 * The block counter is scoped per call so ids are stable within a single
 * diff but never imply continuity across separate `computeDiff` invocations.
 *
 * @param {Array<Object>} ops
 * @return {Array<{id: string, unchanged: string[], removedText: string|null, addedText: string|null, inlineHtml: string|null, details: Array<Object>, sameText?: boolean}>}
 */
function groupOps( ops ) {
	const blocks = [];
	let pendingUnchanged = [];
	let blockCounter = 0;

	let idx = 0;
	while ( idx < ops.length ) {
		const op = ops[ idx ];

		if ( op.type === 'equal' ) {
			if ( op.details.length === 0 ) {
				pendingUnchanged.push( op.text );
			} else {
				blocks.push( {
					id: `diff-${ ++blockCounter }`,
					unchanged: pendingUnchanged,
					removedText: op.text,
					addedText: op.newText,
					inlineHtml: null,
					sameText: true,
					details: op.details,
				} );
				pendingUnchanged = [];
			}
			idx++;
			continue;
		}

		// Gather the whole change region (removes and adds keep document order
		// within their own list) up to the next unchanged anchor.
		const removes = [];
		const adds = [];
		while ( idx < ops.length && ops[ idx ].type !== 'equal' ) {
			if ( ops[ idx ].type === 'remove' ) {
				removes.push( ops[ idx ] );
			} else {
				adds.push( ops[ idx ] );
			}
			idx++;
		}

		// Pair removed↔added paragraphs by position; the first block of the
		// region carries the leading unchanged context, the rest carry none.
		const pairCount = Math.max( removes.length, adds.length );
		for ( let k = 0; k < pairCount; k++ ) {
			blocks.push( {
				id: `diff-${ ++blockCounter }`,
				unchanged: k === 0 ? pendingUnchanged : [],
				...pairBlocks( removes[ k ], adds[ k ] ),
			} );
		}
		pendingUnchanged = [];
	}

	// Any trailing unchanged paragraphs form a final block.
	if ( pendingUnchanged.length > 0 ) {
		blocks.push( {
			id: `diff-${ ++blockCounter }`,
			unchanged: pendingUnchanged,
			removedText: null,
			addedText: null,
			inlineHtml: null,
			details: [],
		} );
	}

	return blocks;
}
