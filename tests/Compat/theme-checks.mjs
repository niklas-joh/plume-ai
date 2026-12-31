/**
 * How the pages Plume makes look on the active theme. Every number is compared with the same page
 * on the base version, so a fault the theme has by itself never fails.
 */
import fs from 'node:fs';
import { createRequire } from 'node:module';
import {
	context,
	goto,
	shot,
	firstLine,
	blockedRequest,
	SCREENS,
} from './browser.mjs';
import { normalise } from './compare.mjs';

const require = createRequire( import.meta.url );
let axeSource;

// Narrower than this on a laptop, the opening heading has been squeezed into a column.
const SQUEEZED = 450;
// Below this, neither a field's border nor its own colour can be told from what is behind it.
const UNSEEN = 1.1;

/**
 * Measure the page. Runs in the browser.
 *
 * @param {Object} expected `hero`, `sections` and `title` the page should show.
 * @return {Object} What was measured.
 */
/* c8 ignore start */
function measure( expected ) {
	const numbers = ( colour ) =>
		( colour.match( /[\d.]+/g ) || [ 0, 0, 0, 0 ] ).map( Number );
	const light = ( colour ) => {
		const [ r, g, b ] = colour.slice( 0, 3 ).map( ( value ) => {
			const v = value / 255;
			return v <= 0.03928 ? v / 12.92 : ( ( v + 0.055 ) / 1.055 ) ** 2.4;
		} );
		return 0.2126 * r + 0.7152 * g + 0.0722 * b;
	};
	const ratio = ( a, b ) => {
		const x = light( a );
		const y = light( b );
		return ( Math.max( x, y ) + 0.05 ) / ( Math.min( x, y ) + 0.05 );
	};
	const over = ( top, under ) => {
		const alpha = top[ 3 ] === undefined ? 1 : top[ 3 ];
		return [ 0, 1, 2 ].map(
			( i ) => top[ i ] * alpha + under[ i ] * ( 1 - alpha )
		);
	};
	const behind = ( element ) => {
		const layers = [];
		for ( let e = element; e; e = e.parentElement ) {
			layers.push(
				numbers( window.getComputedStyle( e ).backgroundColor )
			);
		}
		return layers
			.reverse()
			.reduce(
				( colour, layer ) => over( layer, colour ),
				[ 255, 255, 255 ]
			);
	};
	const visible = ( element ) => {
		const box = element.getBoundingClientRect();
		const style = window.getComputedStyle( element );
		return (
			box.width > 1 &&
			box.height > 1 &&
			style.visibility !== 'hidden' &&
			style.display !== 'none'
		);
	};
	const text = ( element ) =>
		element.textContent.replace( /\s+/g, ' ' ).trim();
	const headings = [
		...document.querySelectorAll(
			'h1, h2, h3, h4, .entry-title, .page-title'
		),
	].filter( visible );
	const fields = [
		...document.querySelectorAll(
			'.wpcf7 input:not([type=hidden]):not([type=submit]), .wpcf7 textarea'
		),
	].filter( visible );
	const unseen = fields.filter( ( field ) => {
		const style = window.getComputedStyle( field );
		const back = behind( field.parentElement );
		const width = Math.max(
			parseFloat( style.borderBottomWidth ),
			parseFloat( style.borderTopWidth )
		);
		const border =
			width > 0 && style.borderBottomStyle !== 'none'
				? ratio(
						over( numbers( style.borderBottomColor ), back ),
						back
					)
				: 1;
		const fill = ratio(
			over( numbers( style.backgroundColor ), back ),
			back
		);
		return Math.max( border, fill ) < UNSEEN_RATIO;
	} );
	const outside = fields.filter( ( field ) => {
		const box = field.getBoundingClientRect();
		return box.right > window.innerWidth + 1 || box.left < -1;
	} );
	const opening = headings.filter( ( h ) => text( h ) === expected.hero );
	// Sidebar keeps its headings in a narrow rail on purpose, so there the column beside it is measured.
	const beside = opening[ 0 ]
		?.closest( '.plume-sidebar' )
		?.querySelector( '.wp-block-column + .wp-block-column' );
	return {
		titles: headings.filter( ( h ) => text( h ) === expected.title ).length,
		openings: opening.length,
		openingWidth: opening.length
			? Math.round(
					( beside || opening[ 0 ] ).getBoundingClientRect().width
				)
			: 0,
		missing: ( expected.sections || [] ).filter(
			( title ) => ! headings.some( ( h ) => text( h ) === title )
		),
		sideways: document.documentElement.scrollWidth - window.innerWidth,
		fields: fields.length,
		unseen: unseen.length,
		outside: outside.length,
	};
}
/* c8 ignore stop */

const measureSource = `(${ measure
	.toString()
	.replace( 'UNSEEN_RATIO', String( UNSEEN ) ) })`;

/**
 * The accessibility rules the page's own content breaks, with how often.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {Promise<Array<{id: string, help: string, nodes: number}>>} Broken rules.
 */
async function axe( page ) {
	axeSource ??= fs.readFileSync(
		require.resolve( 'axe-core/axe.min.js' ),
		'utf8'
	);
	await page.evaluate( axeSource );
	return page.evaluate( async () => {
		const root =
			document.querySelector( '.entry-content' ) ||
			document.querySelector( 'main' ) ||
			document.body;
		const { violations } = await window.axe.run( root, {
			runOnly: [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa' ],
		} );
		// Contrast failures on links are kept apart by the link's colour and how light it sits,
		// because a theme's link colour shows wherever there is a link.
		const found = new Map();
		for ( const { id, help, nodes } of violations ) {
			for ( const node of nodes ) {
				const { fgColor, bgColor } = node.any[ 0 ]?.data || {};
				let rule = id;
				if (
					'color-contrast' === id &&
					node.html.startsWith( '<a ' ) &&
					fgColor &&
					bgColor
				) {
					const hex = bgColor.match( /[0-9a-f]{2}/gi );
					const light =
						hex && hex.length === 3
							? 0.2126 * parseInt( hex[ 0 ], 16 ) +
									0.7152 * parseInt( hex[ 1 ], 16 ) +
									0.0722 * parseInt( hex[ 2 ], 16 ) >
								127
							: false;
					rule = `${ id }/link/${ fgColor }/${ light ? 'light' : 'dark' }`;
				}
				const seen = found.get( rule ) || { id: rule, help, nodes: 0 };
				seen.nodes++;
				found.set( rule, seen );
			}
		}
		return [ ...found.values() ];
	} );
}

/**
 * Turn the measurements of one page into findings.
 *
 * @param {Object}  seen     From measure().
 * @param {boolean} made     Whether Plume made the page.
 * @param {boolean} form     Whether the page has a form.
 * @param {string}  screen   Screen size.
 * @return {Array<[string, number, string]>} Check, count and words.
 */
export function faultsOn( seen, made, form, screen ) {
	const faults = [];
	const add = ( check, count, words ) =>
		count > 0 && faults.push( [ check, count, words ] );
	add( 'sideways', seen.sideways > 1 ? 1 : 0, 'The page scrolls sideways' );
	if ( form ) {
		add(
			'form-missing',
			seen.fields ? 0 : 1,
			'The contact form does not show'
		);
		add( 'form-unseen', seen.unseen, 'Form fields cannot be seen' );
		add( 'form-outside', seen.outside, 'Form fields run off the screen' );
	}
	if ( made ) {
		add(
			'title',
			seen.titles,
			"The theme prints the page title above the page's own heading"
		);
		add(
			'opening',
			seen.openings === 1 ? 0 : 1,
			'The opening heading is missing or shown more than once'
		);
		add(
			'squeezed',
			screen === 'laptop' && seen.openings && seen.openingWidth < SQUEEZED
				? 1
				: 0,
			'The opening section is squeezed into a narrow column'
		);
		for ( const title of seen.missing ) {
			add(
				`section/${ title }`,
				1,
				`The section "${ title }" does not show`
			);
		}
	}
	return faults;
}

/**
 * Check every made page and the ordinary page, at both sizes.
 *
 * @param {Object}                             options          Options.
 * @param {import('@playwright/test').Browser} options.browser  Browser.
 * @param {string}                             options.url      The site.
 * @param {Object}                             options.seeded   What seed.php made.
 * @param {string}                             options.dir      Where pictures go.
 * @param {string[]}                           options.folders  Folders to leave out of messages.
 * @return {Promise<Array<Object>>} Findings.
 */
export async function checkTheme( { browser, url, seeded, dir, folders } ) {
	const findings = [];
	const pages = [
		...Object.entries( seeded.pages ),
		[ 'ordinary page', seeded.control ],
	];
	for ( const [ look, code ] of Object.entries( seeded.refused || {} ) ) {
		findings.push( {
			key: `${ look }/make/${ code }`,
			where: `${ look } design`,
			text: `The page could not be made (${ code })`,
			blocked: true,
		} );
	}
	let loaded = 0;
	for ( const screen of Object.keys( SCREENS ) ) {
		const ctx = await context( browser, url, screen );
		for ( const [ look, { id, title } ] of pages ) {
			const made = look !== 'ordinary page';
			const where = made
				? `${ look } design, ${ screen }`
				: `ordinary page, ${ screen }`;
			const found = ( check, count, text, picture, blocked = false ) =>
				findings.push( {
					blocked,
					key: `${ look }/${ screen }/${ check }`,
					check: `${ screen }/${ check }`,
					page: look,
					where,
					count,
					text,
					picture,
				} );
			const page = await ctx.newPage();
			const errors = [];
			page.on( 'pageerror', ( error ) => {
				if ( ! blockedRequest( error.message ) ) {
					errors.push( error.message );
				}
			} );
			try {
				const status = await goto( page, `${ url }/?page_id=${ id }` );
				const picture = await shot(
					page,
					dir,
					`${ look.replace( / /g, '-' ) }-${ screen }`
				);
				if ( status >= 400 ) {
					found(
						`status-${ status }`,
						1,
						`The page answers ${ status }`,
						picture,
						true
					);
				} else {
					loaded++;
				}
				const seen = await page.evaluate(
					`${ measureSource }(${ JSON.stringify( {
						hero: seeded.hero,
						sections: made ? seeded.sections : [],
						title,
					} ) })`
				);
				for ( const [ check, count, words ] of faultsOn(
					seen,
					made,
					seeded.form,
					screen
				) ) {
					found( check, count, words, picture );
				}
				// On the ordinary page too, to tell the theme's own faults from the made page's.
				for ( const rule of await axe( page ) ) {
					found(
						`axe/${ rule.id }`,
						rule.nodes,
						`Accessibility: ${ rule.help }`,
						picture
					);
				}
				for ( const message of new Set( errors ) ) {
					const said = normalise( message, folders );
					found(
						`script/${ said }`,
						1,
						`Script error: ${ said }`,
						picture
					);
				}
			} catch ( error ) {
				found(
					`load/${ error.name }`,
					1,
					`The page could not be checked: ${ normalise( firstLine( error ), folders ) }`,
					undefined,
					true
				);
			} finally {
				await page.close();
			}
		}
		await ctx.close();
	}
	// A theme that loads nothing at all was not checked, which is not the same as passing.
	if ( ! loaded ) {
		throw new Error( 'no page would load with this theme' );
	}
	return findings;
}
