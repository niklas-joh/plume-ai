/**
 * Whether Plume still works beside the active plugins. Compared with the same plugins on the base
 * version, so a fault another plugin has by itself never fails.
 */
import {
	SCREENS,
	context,
	goto,
	shot,
	firstLine,
	blockedRequest,
} from './browser.mjs';
import { normalise } from './compare.mjs';

const PLUME_SCREENS = [
	[ 'plume', 'plume-chat', 'Chat' ],
	[ 'plume-seo', 'plume-seo', 'SEO' ],
	[ 'plume-images', 'plume-images', 'Images' ],
	[ 'plume-settings', 'plume-settings', 'Settings' ],
];

/** Every place a plugin finding can be, so that the weekly report prints only its own words. */
export const STEPS = [
	...PLUME_SCREENS.map( ( [ , , name ] ) => `${ name } screen` ),
	'Saving a setting',
	'REST reads',
	'Editor',
	'Ordinary public page',
	'SEO on the public page',
	'Contact form, phone',
	'Elementor page',
	'Changing an Elementor page',
	// Added by run.mjs.
	'PHP log',
	'setting up',
];

const VOICE = 'Friendly and plain, checked for compatibility.';
const SAVE_POLL_TRIES = 20;
const SETUP_WIZARD_PASSES = 3;

/**
 * Sign in as the site owner.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          url  The site.
 */
async function signIn( page, url ) {
	await goto( page, `${ url }/wp-login.php` );
	// WordPress moves focus to the user name box shortly after load. Typing before that can put
	// the password in the wrong box.
	await page
		.waitForFunction(
			() => document.activeElement?.id === 'user_login',
			undefined,
			{ timeout: 5000 }
		)
		.catch( () => {} );
	await page.fill( '#user_login', 'admin' );
	await page.fill( '#user_pass', 'password' );
	await Promise.all( [
		page.waitForURL( /wp-admin/ ),
		page.click( '#wp-submit' ),
	] );
	// Set-up wizards take over the first few admin pages, once.
	for ( let i = 0; i < SETUP_WIZARD_PASSES; i++ ) {
		await goto( page, `${ url }/wp-admin/index.php` ).catch( () => {} );
	}
}

/**
 * Save a post in whichever editor the site has.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string}                          url  The site.
 * @return {Promise<Array<[string, string]>>} Faults as check and words.
 */
async function saveAPost( page, url ) {
	await goto( page, `${ url }/wp-admin/post-new.php` );
	const editor = await page.waitForFunction( () => {
		if ( document.querySelector( '#post #title' ) ) {
			return 'classic';
		}
		return (
			window.wp?.data?.select( 'core/editor' )?.getCurrentPostId?.() &&
			'block'
		);
	} );
	if ( ( await editor.jsonValue() ) === 'classic' ) {
		await page.fill( '#title', 'Compat post' );
		await Promise.all( [
			page.waitForURL( /post\.php\?post=\d+&action=edit/ ),
			page.click( '#save-post' ),
		] );
		return [];
	}
	const { saved, plume } = await page.evaluate( async () => {
		const { data, blocks, plugins } = window.wp;
		data.dispatch( 'core/editor' ).editPost( { title: 'Compat post' } );
		data.dispatch( 'core/block-editor' ).insertBlocks(
			blocks.createBlock( 'core/paragraph', {
				content: 'Hello from the check.',
			} )
		);
		await data.dispatch( 'core/editor' ).savePost();
		return {
			saved: data.select( 'core/editor' ).didPostSaveRequestSucceed(),
			plume: plugins
				.getPlugins()
				.filter( ( p ) => /plume/i.test( p.name ) ).length,
		};
	} );
	const faults = [];
	if ( ! saved ) {
		faults.push( [ 'save', 'The editor could not save a post' ] );
	}
	if ( ! plume ) {
		faults.push( [ 'sidebar', "Plume's editor panel is not there" ] );
	}
	if ( ! ( await chatBesideThePost( page ) ) ) {
		faults.push( [ 'chat', 'The chat does not open beside the post' ] );
	}
	return faults;
}

/**
 * Open the chat beside the post in the block editor, then close it.
 *
 * @param {import('@playwright/test').Page} page Page showing the block editor.
 * @return {Promise<boolean>} Whether the column opened with the post still shown beside it.
 */
async function chatBesideThePost( page ) {
	const button = page.getByRole( 'button', {
		name: 'Chat with Plume',
		exact: true,
	} );
	const column = page.locator( '#plume-chat-column' );
	try {
		// A welcome guide from another plugin or WordPress would cover the button.
		await page.evaluate( () =>
			window.wp.data
				.dispatch( 'core/preferences' )
				.set( 'core/edit-post', 'welcomeGuide', false )
		);
		// An earlier step may have left it open, and the button then closes it.
		if ( ( await button.getAttribute( 'aria-expanded' ) ) !== 'true' ) {
			await button.click();
		}
		await column.waitFor();
		const chat = await column.boundingBox();
		const post = await page
			.locator( '.interface-interface-skeleton__content' )
			.boundingBox();
		await button.click();
		return (
			chat.width > 0 &&
			post.width > 0 &&
			post.x >= chat.x + chat.width - 1
		);
	} catch {
		return false;
	}
}

/**
 * Every plain read of Plume's REST routes, from a Plume screen.
 *
 * @param {import('@playwright/test').Page} page Page showing a screen with wp.apiFetch.
 * @return {Promise<Array<[string, string]>>} Faults as check and words.
 */
async function readRoutes( page ) {
	return page.evaluate( async () => {
		const read = async ( path ) => {
			let response;
			try {
				response = await window.wp.apiFetch( { path, parse: false } );
			} catch ( error ) {
				response = error;
			}
			try {
				return [ response.status, await response.json() ];
			} catch {
				return [ response.status || 'no answer', null ];
			}
		};
		const [ status, index ] = await read( '/plume/v1' );
		if ( ! index?.routes ) {
			return [
				[
					`index/${ status }`,
					`Plume's REST routes cannot be listed (${ status })`,
					true,
				],
			];
		}
		const faults = [];
		for ( const [ route, details ] of Object.entries( index.routes ) ) {
			// Routes with a part to fill in are left out, and so is the one that only answers
			// the Plume service's own question.
			// Nor is a read that cannot be made without being told what to read.
			const reads = details.endpoints.filter(
				( endpoint ) =>
					endpoint.methods.includes( 'GET' ) &&
					! Object.values( endpoint.args ).some(
						( arg ) => arg.required
					)
			);
			if (
				route.includes( '(' ) ||
				route.endsWith( '/activation-verify' ) ||
				! reads.length
			) {
				continue;
			}
			const [ code, body ] = await read( route );
			if ( code !== 200 || body === null ) {
				faults.push( [
					`${ route }/${ code }${ body === null ? '/not-json' : '' }`,
					`Reading ${ route } answers ${ code }${ body === null ? ' with something that is not data' : '' }`,
				] );
			}
		}
		return faults;
	} );
}

/**
 * Go through Plume beside the active plugins.
 *
 * @param {Object}                             options         Options.
 * @param {import('@playwright/test').Browser} options.browser Browser.
 * @param {string}                             options.url     The site.
 * @param {Function}                           options.seed    Makes the content, once signed in.
 * @param {string}                             options.dir     Where pictures go.
 * @param {string[]}                           options.folders Folders to leave out of messages.
 * @param {string[]}                           [options.ran]   Filled with the steps that ran.
 * @return {Promise<Array<Object>>} Findings.
 */
export async function checkPlugins( {
	browser,
	url,
	seed,
	dir,
	folders,
	ran = [],
} ) {
	const findings = [];
	const ctx = await context( browser, url, 'laptop' );
	const page = await ctx.newPage();
	let errors = [];
	page.on( 'pageerror', ( error ) => {
		if ( ! blockedRequest( error.message ) ) {
			errors.push( [
				'script',
				`Script error: ${ normalise( error.message, folders ) }`,
			] );
		}
	} );
	page.on( 'response', ( response ) => {
		const target = response.url().replace( url, '' );
		if (
			response.status() >= 400 &&
			/\/plugins\/plume|\/plume\/v1|rest_route=%2Fplume/.test( target )
		) {
			errors.push( [
				'request',
				`Request failed: ${ response.status() } ${ normalise( target.split( '?' )[ 0 ], folders ) }`,
			] );
		}
	} );
	page.on( 'dialog', ( dialog ) => dialog.accept() );

	// One part of Plume. A part that cannot be run at all is itself a finding.
	const step = async ( where, run ) => {
		if ( ! STEPS.includes( where ) ) {
			throw new Error( `${ where } is not in STEPS` );
		}
		ran.push( where );
		errors = [];
		const faults = [];
		try {
			faults.push( ...( ( await run() ) || [] ) );
		} catch ( error ) {
			faults.push( [
				`run/${ error.name }`,
				`Could not be done: ${ normalise( firstLine( error ), folders ) }`,
				true,
			] );
		}
		faults.push( ...errors );
		// How often an error repeats depends on timing, so only whether it happens counts.
		const once = new Map(
			faults.map( ( fault ) => [
				`${ fault[ 0 ] } ${ fault[ 1 ] }`,
				fault,
			] )
		);
		faults.splice( 0, faults.length, ...once.values() );
		// Taken even with no fault, so that a new one has a picture from the base beside it.
		const picture = await shot(
			page,
			dir,
			where.replace( /[^a-z]+/gi, '-' )
		);
		for ( const [ check, text, blocked, count ] of faults ) {
			const key =
				check === 'script' || check === 'request'
					? `${ check }/${ text }`
					: check;
			findings.push( {
				key: `${ where }/${ key }`,
				where,
				text,
				picture,
				blocked,
				count,
			} );
		}
	};

	await signIn( page, url );
	// After the sign-in, so plugins that finish installing on the first admin page have done so.
	const seeded = await seed();

	for ( const [ slug, root, name ] of PLUME_SCREENS ) {
		await step( `${ name } screen`, async () => {
			const status = await goto(
				page,
				`${ url }/wp-admin/admin.php?page=${ slug }`
			);
			if ( status >= 400 ) {
				return [
					[
						`status-${ status }`,
						`The screen answers ${ status }`,
						true,
					],
				];
			}
			await page.locator( `#${ root } > *` ).first().waitFor();
			await page.waitForTimeout( 1500 );
			const over = await page.evaluate( () => {
				// Other plugins' notices can stick out by themselves, which is not Plume's doing.
				for ( const notice of document.querySelectorAll(
					'#wpbody-content > :is(.notice, .update-nag, .updated, .error)'
				) ) {
					notice.style.display = 'none';
				}
				return document.documentElement.scrollWidth - window.innerWidth;
			} );
			return over > 1
				? [ [ 'sideways', 'The screen scrolls sideways' ] ]
				: [];
		} );
	}

	await step( 'Saving a setting', async () => {
		await goto(
			page,
			`${ url }/wp-admin/admin.php?page=plume-settings&tab=voice`
		);
		await page.locator( '#plume-settings textarea' ).first().fill( VOICE );
		await page.getByRole( 'button', { name: 'Save changes' } ).click();
		// Asked again from here: waitForFunction does not wait for an answer that comes later.
		for ( let tries = 0; tries < SAVE_POLL_TRIES; tries++ ) {
			const saved = await page.evaluate(
				async () =>
					(
						await window.wp.apiFetch( {
							path: '/plume/v1/settings',
						} )
					).site_voice
			);
			if ( saved === VOICE ) {
				return [];
			}
			await page.waitForTimeout( 500 );
		}
		return [ [ 'not-saved', 'A setting does not save' ] ];
	} );

	await step( 'REST reads', async () => {
		await goto( page, `${ url }/wp-admin/admin.php?page=plume-settings` );
		const faults = await readRoutes( page );
		// A failed read is one of the faults above, so do not report it twice.
		errors = errors.filter( ( [ check ] ) => check !== 'request' );
		return faults;
	} );

	await step( 'Editor', () => saveAPost( page, url ) );

	const visit = async ( where, id, check ) => {
		await step( where, async () => {
			const status = await goto( page, `${ url }/?p=${ id }` );
			return status >= 400
				? [
						[
							`status-${ status }`,
							`The page answers ${ status }`,
							true,
						],
					]
				: check();
		} );
	};

	await step( 'Ordinary public page', async () => {
		const status = await goto( page, `${ url }/about-us/` );
		if ( status >= 400 ) {
			return [
				[ `status-${ status }`, `The page answers ${ status }`, true ],
			];
		}
		const added = await page.evaluate(
			() =>
				document.querySelectorAll(
					'script[src*="plugins/plume"], link[href*="plugins/plume"], [id^="plume"], [class*="plume-"]'
				).length
		);
		return added
			? [
					[
						'plume-added',
						`Plume adds ${ added } thing(s) to an ordinary page`,
						false,
						added,
					],
				]
			: [];
	} );

	await visit( 'SEO on the public page', seeded.post, () =>
		page.evaluate( () => {
			const faults = [];
			if ( ! document.title.includes( 'PlumeSeoTitle' ) ) {
				faults.push( [
					'title',
					'The saved SEO title does not reach the page',
				] );
			}
			if (
				! document.querySelector(
					'meta[name="description"][content*="PlumeSeoDescription"]'
				)
			) {
				faults.push( [
					'description',
					'The saved SEO description does not reach the page',
				] );
			}
			return faults;
		} )
	);

	if ( seeded.form_page ) {
		await page.setViewportSize( SCREENS.phone );
		await visit( 'Contact form, phone', seeded.form_page, () =>
			page.evaluate( () => {
				const fields = [
					...document.querySelectorAll(
						'.wpcf7 input:not([type=hidden]), .wpcf7 textarea'
					),
				];
				if ( ! fields.length ) {
					return [ [ 'missing', 'The contact form does not show' ] ];
				}
				return fields.some(
					( f ) =>
						f.getBoundingClientRect().right > window.innerWidth + 1
				)
					? [ [ 'outside', 'Form fields run off the screen' ] ]
					: [];
			} )
		);
		await page.setViewportSize( SCREENS.laptop );
	}

	if ( seeded.built_page ) {
		await visit( 'Elementor page', seeded.built_page, async () => {
			const faults = [];
			if ( seeded.built_changed ) {
				faults.push( [
					'changed',
					"Saving SEO details changed an Elementor page's content",
				] );
			}
			if (
				! ( await page.locator( 'body' ).innerText() ).includes(
					'Words from Elementor'
				)
			) {
				faults.push( [
					'hidden',
					'The Elementor page no longer shows what was built',
				] );
			}
			return faults;
		} );
	}

	if ( seeded.change ) {
		await step( 'Changing an Elementor page', async () => {
			const id = seeded.change_page;
			// The routes the card in chat calls, from a signed-in admin screen.
			const call = async ( name, data ) => {
				await goto( page, `${ url }/wp-admin/admin.php?page=plume` );
				return page.evaluate(
					( [ path, body ] ) =>
						window.wp.apiFetch( {
							path,
							method: 'POST',
							data: body,
						} ),
					[ `/plume/v1/elementor-changes/${ id }/${ name }`, data ]
				);
			};
			const words = async ( address ) => {
				await goto( page, address );
				return page.locator( 'body' ).innerText();
			};
			const publicPage = `${ url }/?page_id=${ id }`;
			const faults = [];
			const expect = ( holds, key, message ) => {
				if ( ! holds ) {
					faults.push( [ key, message ] );
				}
			};
			const change = { change: seeded.change, off: [] };

			const shown = await call( 'show', change );
			expect(
				( await words( shown.url ) ).includes( 'Words changed by Plume' ),
				'preview',
				'The preview of a change to an Elementor page does not show it'
			);
			expect(
				( await words( publicPage ) ).includes( 'Words from Elementor' ),
				'early',
				'A change to an Elementor page shows to visitors before it is published'
			);
			await call( 'publish', change );
			expect(
				( await words( publicPage ) ).includes( 'Words changed by Plume' ),
				'publish',
				'Publishing a change to an Elementor page does not change it'
			);
			await call( 'put-back', { change: seeded.change } );
			expect(
				( await words( publicPage ) ).includes( 'Words from Elementor' ),
				'put-back',
				'An Elementor page cannot be put back after a change'
			);
			return faults;
		} );
	}

	await ctx.close();
	return findings;
}
