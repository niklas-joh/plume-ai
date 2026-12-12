/**
 * Source-level guards for things that live in two places or that no component
 * test can see: the editor's mirrored design tokens, the PHP twin of the page
 * header, mobile tap targets and dead CSS.
 *
 * @see src/styles/tokens-editor.css
 * @see includes/Admin/PageHeader.php
 */
const fs = require( 'fs' );
const path = require( 'path' );

const ROOT = path.resolve( __dirname, '../..' );
const read = ( ...parts ) =>
	fs.readFileSync( path.join( ROOT, ...parts ), 'utf8' );
const stripComments = ( css ) => css.replace( /\/\*[\s\S]*?\*\//g, '' );

/**
 * Body of the first top-level rule for `selector` (between its braces).
 *
 * @param {string} css      Stylesheet, comments stripped.
 * @param {string} selector Exact selector at the start of a line.
 * @return {string} The declarations.
 */
const topLevelRule = ( css, selector ) => {
	const escaped = selector.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' );
	const match = css.match( new RegExp( `^${ escaped } \\{([^}]*)\\}`, 'm' ) );
	expect( match ).not.toBeNull();
	return match[ 1 ];
};

/**
 * Inner text of every at-rule block whose prelude matches `prelude`, found by
 * counting braces so nested rules stay inside.
 *
 * @param {string} css     Stylesheet, comments stripped.
 * @param {string} prelude For example `@media (min-width: 783px)`.
 * @return {string[]} The block bodies.
 */
const atBlocks = ( css, prelude ) => {
	const blocks = [];
	let from = 0;
	let start;
	while ( ( start = css.indexOf( prelude + ' {', from ) ) !== -1 ) {
		let depth = 0;
		let i = css.indexOf( '{', start );
		const open = i;
		for ( ; i < css.length; i++ ) {
			if ( css[ i ] === '{' ) {
				depth++;
			} else if ( css[ i ] === '}' && --depth === 0 ) {
				break;
			}
		}
		blocks.push( css.slice( open + 1, i ) );
		from = i;
	}
	return blocks;
};

/**
 * Custom property declarations of a rule body as a name → value map.
 *
 * @param {string} body Declarations.
 * @return {Object<string, string>} The map.
 */
const declarations = ( body ) =>
	Object.fromEntries(
		[ ...body.matchAll( /(--[\w-]+)\s*:\s*([^;]+);/g ) ].map( ( m ) => [
			m[ 1 ],
			m[ 2 ].trim(),
		] )
	);

/**
 * All CSS files under a directory, recursively.
 *
 * @param {string} dir Absolute directory.
 * @return {string[]} Absolute file paths.
 */
const cssFiles = ( dir ) =>
	fs.readdirSync( dir, { withFileTypes: true } ).flatMap( ( entry ) => {
		const full = path.join( dir, entry.name );
		if ( entry.isDirectory() ) {
			return cssFiles( full );
		}
		return entry.name.endsWith( '.css' ) ? [ full ] : [];
	} );

describe( 'editor design tokens', () => {
	const tokens = stripComments( read( 'src/styles/tokens.css' ) );
	const editorTokens = stripComments(
		read( 'src/styles/tokens-editor.css' )
	);

	it( 'mirrors the base :root block of tokens.css exactly', () => {
		const rootMap = declarations( topLevelRule( tokens, ':root' ) );
		const editorMap = declarations(
			topLevelRule( editorTokens, '.plume-editor-sidebar' )
		);
		expect( Object.keys( rootMap ).length ).toBeGreaterThan( 40 );
		expect( editorMap ).toEqual( rootMap );
	} );

	it( 'never declares tokens on :root, only on the sidebar', () => {
		expect( editorTokens ).not.toMatch( /:root/ );
		const selectors = [ ...editorTokens.matchAll( /([^{};]+)\{/g ) ]
			.map( ( m ) => m[ 1 ].trim() )
			.filter( ( s ) => ! s.startsWith( '@' ) );
		expect( selectors.length ).toBeGreaterThan( 0 );
		selectors.forEach( ( selector ) => {
			expect( selector ).toBe( '.plume-editor-sidebar' );
		} );
	} );

	it( 'zeroes the motion duration for reduced motion on the sidebar', () => {
		const [ block ] = atBlocks(
			editorTokens,
			'@media (prefers-reduced-motion: reduce)'
		);
		expect( block ).toBeDefined();
		expect( block ).toMatch(
			/\.plume-editor-sidebar\s*\{\s*--plume-duration:\s*0ms;/
		);
	} );

	it( 'loads the scoped tokens, not tokens.css, in the editor bundle', () => {
		const sidebar = read( 'src/editor/components/EditorSidebar.jsx' );
		const editorCss = read( 'src/editor/editor.css' );
		expect( sidebar ).not.toMatch( /styles\/tokens\.css/ );
		expect( editorCss ).not.toMatch( /styles\/tokens\.css/ );
		expect( editorCss ).toMatch(
			/@import "\.\.\/styles\/tokens-editor\.css";/
		);
	} );

	it( 'uses tokens instead of the old hard-coded greys in editor.css', () => {
		const editorCss = read( 'src/editor/editor.css' );
		[ '#f0f0f1', '#1d2327', '#dcdcde' ].forEach( ( hex ) => {
			expect( editorCss ).not.toContain( hex );
		} );
	} );

	it( 'sizes the sidebar icon with a fallback, since it renders outside the token scope', () => {
		const block = topLevelRule(
			stripComments( read( 'src/editor/editor.css' ) ),
			'.plume-logo.plume-editor-sidebar__icon'
		);
		expect( block ).toMatch( /width:\s*var\(--[\w-]+,\s*24px\)/ );
		expect( block ).toMatch( /height:\s*var\(--[\w-]+,\s*24px\)/ );
	} );
} );

describe( 'mobile tap targets', () => {
	const TAP = 'min-height: var(--plume-tap-target)';

	it( 'defines the tap-target token in tokens.css and its editor mirror', () => {
		expect( read( 'src/styles/tokens.css' ) ).toMatch(
			/--plume-tap-target:\s*44px;/
		);
		expect( read( 'src/styles/tokens-editor.css' ) ).toMatch(
			/--plume-tap-target:\s*44px;/
		);
	} );

	it.each( [
		[ 'src/shared/shared.css', '.plume-tab' ],
		[ 'src/admin/admin.css', '.plume-btn' ],
		[ 'src/editor/editor.css', '.plume-block-actions__btn' ],
		[ 'src/images/images.css', '.plume-look-swatch' ],
		[ 'src/admin/dashboard/home-categories.css', '.plume-home-action' ],
	] )(
		'%s gives %s 44px on a phone and resets it from 783px',
		( file, selector ) => {
			const css = stripComments( read( file ) );
			expect( topLevelRule( css, selector ) ).toContain( TAP );

			const resets = atBlocks( css, '@media (min-width: 783px)' ).filter(
				( block ) =>
					new RegExp(
						`(^|[\\s,])${ selector.replace( '.', '\\.' ) }[\\s,{]`
					).test( block )
			);
			expect( resets.join( '\n' ) ).toMatch( /min-height:\s*auto;/ );
		}
	);

	it( 'gates WordPress buttons in Plume screens on a coarse pointer', () => {
		const [ block ] = atBlocks(
			stripComments( read( 'src/shared/page-header.css' ) ),
			'@media (pointer: coarse)'
		);
		expect( block ).toBeDefined();
		expect( block ).toContain( '.plume-screen .components-button' );
		expect( block ).toContain( '.plume-screen .button' );
		expect( block ).toContain( TAP );
	} );

	it( 'gates WordPress buttons in the editor sidebar on a coarse pointer', () => {
		const blocks = atBlocks(
			stripComments( read( 'src/editor/editor.css' ) ),
			'@media (pointer: coarse)'
		);
		// Merged into the one existing block, not added as a second one.
		expect( blocks ).toHaveLength( 1 );
		expect( blocks[ 0 ] ).toContain(
			'.plume-editor-sidebar .components-button'
		);
		expect( blocks[ 0 ] ).toContain( TAP );
	} );

	it( 'uses no max-width media query anywhere under src/ (min-width only)', () => {
		const offenders = cssFiles( path.join( ROOT, 'src' ) ).flatMap(
			( file ) =>
				[
					...stripComments( fs.readFileSync( file, 'utf8' ) ).matchAll(
						/@media[^{]*/g
					),
				]
					.map( ( m ) => m[ 0 ] )
					.filter( ( query ) => /max-width\s*:/.test( query ) )
					.map( ( query ) => `${ path.relative( ROOT, file ) }: ${ query }` )
		);
		expect( offenders ).toEqual( [] );
	} );
} );

describe( 'dead CSS', () => {
	it( 'has no stepper rules left in generator.css', () => {
		expect( read( 'src/generator/generator.css' ) ).not.toMatch(
			/plume-generator__step/
		);
	} );

	it( 'has no shortcut tile rules left in dashboard.css', () => {
		expect( read( 'src/admin/dashboard/dashboard.css' ) ).not.toMatch(
			/plume-dash-tile/
		);
	} );
} );

describe( 'PHP page header twin', () => {
	const php = read( 'includes/Admin/PageHeader.php' );
	const paths = read( 'src/shared/plume-logo-paths.js' );
	const logo = read( 'src/shared/PlumeLogo.jsx' );
	const header = read( 'src/shared/PageHeader.jsx' );

	// The colour variant only: everything after the mono early return.
	const colourLogo = logo.slice( logo.indexOf( '<defs>' ) );

	it.each( [ 'BODY_PATH', 'FACET_PATH' ] )(
		'copies %s byte for byte',
		( name ) => {
			const match = paths.match(
				new RegExp( `export const ${ name } =\\s*'([^']+)'` )
			);
			expect( match ).not.toBeNull();
			expect( php ).toContain( `const ${ name } = '${ match[ 1 ] }';` );
		}
	);

	it( 'has the same gradient stops, in the same order', () => {
		const phpStops = [
			...php.matchAll(
				/<stop offset="([^"]+)" stop-color="([^"]+)"(?: stop-opacity="([^"]+)")? \/>/g
			),
		].map( ( m ) => [ m[ 1 ], m[ 2 ], m[ 3 ] ?? null ] );
		const jsxStops = [
			...colourLogo.matchAll(
				/<stop offset="([^"]+)" stopColor="([^"]+)"(?: stopOpacity="([^"]+)")? \/>/g
			),
		].map( ( m ) => [ m[ 1 ], m[ 2 ], m[ 3 ] ?? null ] );
		expect( jsxStops ).toHaveLength( 7 );
		expect( phpStops ).toEqual( jsxStops );
	} );

	it( 'has the same gradient geometry and viewBox', () => {
		const coords = ( src ) =>
			[
				...src.matchAll(
					/gradientUnits="([^"]+)"\s+x1="([^"]+)"\s+y1="([^"]+)"\s+x2="([^"]+)"\s+y2="([^"]+)"/g
				),
			].map( ( m ) => m.slice( 1 ) );
		expect( coords( colourLogo ) ).toHaveLength( 2 );
		expect( coords( php ) ).toEqual( coords( colourLogo ) );
		expect( php ).toContain( 'viewBox="0 0 866 866"' );
		expect( logo ).toContain( 'viewBox="0 0 866 866"' );
	} );

	it( 'prints only class names the React header and logo use', () => {
		const phpClasses = [ ...php.matchAll( /class="([^"]+)"/g ) ].flatMap(
			( m ) => m[ 1 ].split( /\s+/ )
		);
		const reactClasses = new Set(
			[ ...( header + logo ).matchAll( /plume-[a-z0-9_-]+/g ) ].map(
				( m ) => m[ 0 ]
			)
		);
		expect( phpClasses ).toEqual(
			expect.arrayContaining( [
				'plume-page-header',
				'plume-logo',
				'plume-page-header__text',
				'plume-page-header__brand',
				'plume-page-header__title',
				'plume-page-header__description',
			] )
		);
		phpClasses.forEach( ( cls ) => {
			expect( reactClasses ).toContain( cls );
		} );
	} );
} );
