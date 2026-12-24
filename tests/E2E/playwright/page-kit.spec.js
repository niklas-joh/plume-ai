// @ts-check
/**
 * Pages built from a section list, in the browser: they open cleanly in the block editor,
 * and on the front end they pass the automatic accessibility checks and fit a phone.
 *
 * Uses the default block theme of the test site. The kit is not used by anything yet, so
 * the pages are made with WP-CLI from the example lists.
 */

const { test, expect } = require( '@playwright/test' );
const { execFileSync } = require( 'child_process' );
const path = require( 'path' );
const { wpLogin } = require( './helpers/login' );

const baseURL = process.env.WP_BASE_URL || 'http://localhost:8888';
const AXE = require.resolve( 'axe-core/axe.min.js' );

// The fixtures are made with wp-env's WP-CLI, so this runs on wp-env only.
test.skip( ! /:888[89]/.test( baseURL ), 'Needs wp-env.' );

/** @type {Record<string, number>} */
let pages = {};

// Arguments are passed as a list, so no shell reads the folder name.
const runFixture = ( ...args ) =>
	execFileSync( 'npx', [
		'wp-env',
		'run',
		'cli',
		'wp',
		'eval-file',
		`wp-content/plugins/${ path.basename(
			process.cwd()
		) }/tests/E2E/playwright/fixtures/page-kit-pages.php`,
		...args,
	] ).toString();

test.beforeAll( () => {
	const output = runFixture();
	pages = JSON.parse( output.match( /PAGE_KIT_IDS=(\{.*\})/ )[ 1 ] );
} );

// Published pages show in the theme's menu, so leave none for the specs that follow.
test.afterAll( () => {
	runFixture( 'clean' );
} );

test( 'built pages open in the block editor with every block valid and unchanged', async ( {
	page,
} ) => {
	test.setTimeout( 180_000 );
	await wpLogin( page );
	await page.goto( '/wp-admin/post-new.php?post_type=page' );
	await page.waitForFunction(
		() =>
			window.wp?.blocks?.getBlockTypes().length > 60 && window.wp.apiFetch,
		undefined,
		{ timeout: 90_000 }
	);

	for ( const [ name, id ] of Object.entries( pages ) ) {
		const faults = await page.evaluate( async ( pageId ) => {
			const { content } = await window.wp.apiFetch( {
				path: `/wp/v2/pages/${ pageId }?context=edit`,
			} );
			const blocks = window.wp.blocks.parse( content.raw );
			const found = [];
			const walk = ( list ) =>
				list.forEach( ( block ) => {
					if (
						! block.isValid ||
						[ 'core/missing', 'core/freeform' ].includes(
							block.name
						)
					) {
						found.push( block.name );
					}
					walk( block.innerBlocks );
				} );
			walk( blocks );

			// A block the editor quietly upgrades would save with other settings.
			const settings = ( markup ) => {
				const sorted = ( value ) => {
					if ( Array.isArray( value ) ) {
						return value.map( sorted );
					}
					if ( value && typeof value === 'object' ) {
						return Object.fromEntries(
							Object.keys( value )
								.sort()
								.map( ( key ) => [ key, sorted( value[ key ] ) ] )
						);
					}
					return value;
				};
				const flat = [];
				const read = ( list ) =>
					list.forEach( ( block ) => {
						if ( block.blockName ) {
							flat.push( [ block.blockName, sorted( block.attrs ) ] );
							read( block.innerBlocks );
						}
					} );
				read( window.wp.blockSerializationDefaultParser.parse( markup ) );
				return JSON.stringify( flat );
			};
			if (
				settings( content.raw ) !==
				settings( window.wp.blocks.serialize( blocks ) )
			) {
				found.push( 'settings changed on save' );
			}
			return found;
		}, id );

		expect( faults, name ).toEqual( [] );
	}
} );

for ( const [ device, width, height ] of [
	[ 'laptop', 1280, 900 ],
	[ 'phone', 390, 844 ],
] ) {
	test( `built pages are accessible and fit a ${ device } screen`, async ( {
		page,
	} ) => {
		test.setTimeout( 180_000 );
		await page.setViewportSize( { width, height } );

		for ( const [ name, id ] of Object.entries( pages ) ) {
			await page.goto( `/?page_id=${ id }` );
			await page.addScriptTag( { path: AXE } );
			const faults = await page.evaluate( async () => {
				const result = await window.axe.run(
					document.querySelector( '.entry-content' ),
					{
						runOnly: [
							'wcag2a',
							'wcag2aa',
							'wcag21aa',
							'best-practice',
						],
					}
				);
				return result.violations
					.filter( ( fault ) => ! /^(region|landmark)/.test( fault.id ) )
					.map(
						( fault ) =>
							`${ fault.id }: ${ fault.nodes
								.map( ( node ) => node.target.join( ' ' ) )
								.join( ', ' ) }`
					);
			} );

			expect( faults, name ).toEqual( [] );
			expect(
				await page.evaluate(
					() =>
						document.documentElement.scrollWidth - window.innerWidth
				),
				`${ name } scrolls sideways`
			).toBeLessThanOrEqual( 0 );
			await expect( page.locator( 'h1' ), name ).toHaveCount( 1 );
		}
	} );
}
