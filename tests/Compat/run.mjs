#!/usr/bin/env node
/**
 * Does the change break Plume on a popular theme, or beside a popular plugin?
 *
 *   node tests/Compat/run.mjs themes|plugins [--base <plume> | --released] [--head <plume>]
 *                             [--out <dir>] [--only <slug,slug>] [--workers <n>] [--list <file>]
 *                             [--full] [--wordpress <zip address>]
 *
 * With --base, each theme or plugin is tried on the base version and then on the changed one, with
 * the same downloads, the same content and a fresh copy of the site's database each time, and it
 * fails only for what is new with the change. --released takes the release WordPress.org offers as
 * the base. A <plume> is a checkout, a built plugin folder or a release zip. Without a base, only
 * the head is tried and what was found is written down for weekly.mjs to compare with last week.
 * No AI calls and no secrets. See README.md beside this file.
 */
import { execFile } from 'node:child_process';
import { promisify, parseArgs } from 'node:util';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { chromium } from '@playwright/test';
import {
	judge,
	report,
	normalise,
	onOrdinaryPage,
	newerThan,
} from './compare.mjs';
import { checkTheme } from './theme-checks.mjs';
import { checkPlugins } from './plugin-checks.mjs';
import { DROPPED, firstLine } from './browser.mjs';

const HERE = import.meta.dirname;
const CHECKOUT = path.resolve( HERE, '../..' );
const TRY_SITE = '.claude/skills/plume-verify/try-site/site.sh';
const exec = promisify( execFile );

const { values, positionals } = parseArgs( {
	allowPositionals: true,
	options: {
		base: { type: 'string' },
		released: { type: 'boolean', default: false },
		head: { type: 'string', default: CHECKOUT },
		out: { type: 'string', default: '.artifacts/compat' },
		list: { type: 'string', default: path.join( HERE, 'list.json' ) },
		only: { type: 'string' },
		workers: { type: 'string', default: '3' },
		full: { type: 'boolean', default: false },
		wordpress: { type: 'string' },
	},
} );
const [ mode ] = positionals;
if (
	! [ 'themes', 'plugins' ].includes( mode ) ||
	( values.base && values.released )
) {
	console.error(
		'Usage: run.mjs themes|plugins [--base <plume> | --released]'
	);
	process.exit( 2 );
}

// Where each side's Plume is, filled in by findSides().
const sides = { base: null, head: null };
const SIDES = values.base || values.released ? [ 'base', 'head' ] : [ 'head' ];
const out = path.resolve( values.out, mode );
// Outside the checkout: a test site inside it would sit under the folder Plume is linked from, and
// WordPress would then take every other plugin there for part of Plume.
const work = path.join( os.tmpdir(), 'plume-compat', mode );
const list = JSON.parse( fs.readFileSync( values.list, 'utf8' ) );
// The weekly run tries the longer lists: the everyday names and the rest.
const names = ( key ) => [
	...list[ key ],
	...( values.full ? list.more[ key ] : [] ),
];
const BASELINE = 'themes' === mode ? 'twentytwentyfive' : 'none';
const FORMS = 'contact-form-7';
const PORT_BASE = 8901;
const PORT_STRIDE = 2;
const SHELL_MAX_BUFFER = 16 * 1024 * 1024;
const SHELL_TIMEOUT = 8 * 60 * 1000;

/**
 * The environment of anything that loads the downloaded themes and plugins: none of the keys or
 * tokens of the shell that started the run. It does not protect files.
 *
 * @return {Object} Environment.
 */
const siteEnvironment = () => ( {
	PATH: process.env.PATH,
	LANG: 'C.UTF-8',
	HOME: path.join( work, 'home' ),
} );

/**
 * Run a command and give back what it printed.
 *
 * @param {string}   command Command.
 * @param {string[]} args    Arguments.
 * @param {Object}   env     Extra environment.
 * @param {Object}   from    Environment to add it to.
 * @return {Promise<string>} Output.
 */
async function sh( command, args, env = {}, from = process.env ) {
	try {
		const { stdout } = await exec( command, args, {
			env: { ...from, ...env },
			maxBuffer: SHELL_MAX_BUFFER,
			timeout: SHELL_TIMEOUT,
		} );
		return stdout;
	} catch ( error ) {
		const said = `${ error.stderr || '' }\n${ error.stdout || '' }`;
		const fatal = said.match( /(PHP )?(Fatal|Parse) error:.*/ );
		throw new Error(
			fatal
				? fatal[ 0 ]
				: said.trim().split( '\n' ).pop() || error.message
		);
	}
}

const CURL = [
	'-fsSL',
	'--proto',
	'=https',
	'--max-time',
	'180',
	'--retry',
	'1',
];

/**
 * Where wordpress.org keeps the current release of a theme or plugin. The address without a
 * version can give a release candidate, which no site runs.
 *
 * @param {string} kind theme or plugin.
 * @param {string} slug Its wordpress.org name.
 * @return {Promise<{link: string, requires: string}>} Address of the zip, and the WordPress it
 *                                                     says it needs.
 */
async function releaseAddress( kind, slug ) {
	const answer = JSON.parse(
		await sh( 'curl', [
			...CURL,
			`https://api.wordpress.org/${ kind }s/info/1.2/?action=${ kind }_information&request%5Bslug%5D=${ slug }`,
		] )
	);
	const link = String( answer.download_link );
	if ( ! link.startsWith( 'https://downloads.wordpress.org/' ) ) {
		throw new Error( `no download address for ${ slug }` );
	}
	return { link, requires: String( answer.requires || '' ) };
}

/**
 * Download a theme or plugin from wordpress.org, unpacked in a folder of its own.
 *
 * @param {string} kind theme or plugin.
 * @param {string} slug Its wordpress.org name.
 * @return {Promise<{folder: string, requires: string}|null>} The unpacked folder and the WordPress
 *                                                              it needs, or null when it could
 *                                                              not be had.
 */
async function download( kind, slug ) {
	const zip = path.join( work, 'zips', `${ kind }-${ slug }.zip` );
	const into = path.join( work, 'packages', `${ kind }-${ slug }` );
	try {
		const { link, requires } = await releaseAddress( kind, slug );
		await sh( 'curl', [ ...CURL, '-o', zip, link ] );
		fs.mkdirSync( into );
		await sh( 'unzip', [ '-q', zip, '-d', into ] );
		const folder = path.join( into, slug );
		return fs.statSync( folder ).isDirectory()
			? { folder, requires }
			: null;
	} catch ( error ) {
		console.log(
			`${ kind } ${ slug } was not downloaded: ${ error.message }`
		);
		return null;
	}
}

/**
 * Put a release zip, as a site would have it, in a folder of its own.
 *
 * @param {string} given A checkout, a built plugin folder or a release zip.
 * @param {string} side  base or head.
 * @return {Promise<string>} The folder of that Plume.
 */
async function plumeFolder( given, side ) {
	if ( ! given.endsWith( '.zip' ) ) {
		return fs.realpathSync( given );
	}
	const into = path.join( work, side );
	await sh( 'unzip', [ '-q', path.resolve( given ), '-d', into ] );
	return fs.realpathSync( path.join( into, 'plume' ) );
}

/**
 * Give the released Plume the tests of its own release. The zip has none, and seed() falls back
 * to the release's seed.php when this one has moved on from what that release can do.
 *
 * @param {string} folder The released Plume.
 */
async function addReleaseTests( folder ) {
	const archive = path.join( work, 'release-tests.tar' );
	const git = ( ...args ) => sh( 'git', [ '-C', CHECKOUT, ...args ] );
	try {
		await git(
			'fetch',
			'--no-tags',
			'origin',
			`refs/tags/v${ plumeVersion( folder ) }`
		);
		await git(
			'archive',
			'-o',
			archive,
			'FETCH_HEAD',
			'tests/Compat',
			'tests/fixtures'
		);
		await sh( 'tar', [ '-xf', archive, '-C', folder ] );
	} catch ( error ) {
		console.log(
			`The release has no tests of its own: ${ error.message }`
		);
	}
}

/**
 * Find the Plume of each side, downloading the release when that is the base.
 */
async function findSides() {
	let base = values.base;
	if ( values.released ) {
		base = ( await download( 'plugin', 'plume' ) )?.folder;
		if ( ! base ) {
			throw new Error(
				'The released Plume could not be downloaded, so there is nothing to compare with'
			);
		}
	}
	if ( base ) {
		sides.base = await plumeFolder( base, 'base' );
		if ( values.released ) {
			await addReleaseTests( sides.base );
		}
	}
	sides.head = await plumeFolder( values.head, 'head' );
}

// A release zip holds only what a site needs: nothing to build and no try-out script. This
// checkout's script serves it.
const isBuilt = ( side ) =>
	! fs.existsSync( path.join( sides[ side ], 'package.json' ) );
const repoFor = ( side ) => ( isBuilt( side ) ? CHECKOUT : sides[ side ] );
const siteScript = ( side ) => path.join( repoFor( side ), TRY_SITE );

/**
 * One try-out site for one side.
 *
 * @param {string} side base or head.
 * @param {number} slot Which of the parallel sites.
 * @return {Promise<Object>} The site.
 */
async function startSite( side, slot ) {
	const dir = path.join( work, `site-${ side }-${ slot }` );
	const port = PORT_BASE + slot * PORT_STRIDE + ( 'head' === side ? 1 : 0 );
	const env = {
		TRY_DIR: dir,
		TRY_PORT: String( port ),
		TRY_REPO: sides[ side ],
	};
	// Both sides install the very same WordPress.
	fs.cpSync(
		path.join( work, 'prepare', 'cache' ),
		path.join( dir, 'cache' ),
		{
			recursive: true,
		}
	);
	await sh(
		siteScript( side ),
		[ 'start', '--prepared' ],
		env,
		siteEnvironment()
	);
	const wp = path.join( dir, 'site', 'wordpress' );
	fs.copyFileSync(
		path.join( HERE, 'sqlite-fixes.php' ),
		path.join( wp, 'wp-content/mu-plugins/plume-compat-sqlite.php' )
	);
	return {
		side,
		installed: new Set(),
		env,
		dir,
		wp,
		url: `http://127.0.0.1:${ port }`,
		log: path.join( dir, 'php.log' ),
		content: path.join( wp, 'wp-content' ),
	};
}

/**
 * Run one step of seed.php. The copy beside this script seeds both sides, so they get the same
 * content, unless the base cannot run it.
 *
 * @param {Object}    site Site.
 * @param {string}    step Step.
 * @param {...string} args Theme or plugin names.
 * @return {Promise<Object>} What the step answered.
 */
async function seed( site, step, ...args ) {
	const run = async ( script ) =>
		JSON.parse(
			(
				await sh(
					'php',
					[ script, site.wp, site.url, step, ...args ],
					{},
					siteEnvironment()
				)
			)
				.trim()
				.split( '\n' )
				.pop()
		);
	try {
		return await run( path.join( HERE, 'seed.php' ) );
	} catch ( error ) {
		if ( 'base' !== site.side ) {
			throw error;
		}
		const own = path.join( sides.base, 'tests/Compat/seed.php' );
		if ( ! fs.existsSync( own ) ) {
			throw error;
		}
		return run( own );
	}
}

/**
 * Put a theme or plugin from the downloads into a site, once.
 *
 * @param {Object} site     Site.
 * @param {string} kind     theme or plugin.
 * @param {string} slug     Name.
 * @param {Object} packages Unpacked folder by `kind-slug`.
 */
function install( site, kind, slug, packages ) {
	const name = `${ kind }-${ slug }`;
	const from = packages[ name ]?.folder;
	const to = path.join( site.content, `${ kind }s`, slug );
	if ( from && ! site.installed.has( name ) ) {
		// WordPress comes with a few themes. The download is what sites run, so it replaces them.
		fs.rmSync( to, { recursive: true, force: true } );
		fs.cpSync( from, to, { recursive: true } );
		site.installed.add( name );
	}
}

/**
 * Put the database back as it was after set-up.
 *
 * @param {Object} site Site.
 */
function restore( site ) {
	const database = path.join( site.content, 'database' );
	fs.rmSync( database, { recursive: true, force: true } );
	fs.cpSync( path.join( site.dir, 'database-clean' ), database, {
		recursive: true,
	} );
	// Caching plugins leave these behind, and they would run for the next case too.
	for ( const file of [ 'advanced-cache.php', 'object-cache.php' ] ) {
		fs.rmSync( path.join( site.content, file ), { force: true } );
	}
	fs.writeFileSync( site.log, '' );
}

/**
 * PHP errors worth failing for: any fatal one, and anything that names Plume.
 *
 * @param {Object} site Site.
 * @return {Array<Object>} Findings.
 */
function phpErrors( site ) {
	const folders = [ sides[ site.side ], site.wp ];
	const found = new Map();
	for ( const line of fs.readFileSync( site.log, 'utf8' ).split( '\n' ) ) {
		const fatal = /PHP (Fatal|Parse) error/.test( line );
		const ours =
			/PHP (Warning|Notice|Deprecated)/.test( line ) &&
			( line.includes( 'plugins/plume/' ) ||
				line.includes( `${ sides[ site.side ] }/includes/` ) ||
				line.includes( `${ sides[ site.side ] }/plume.php` ) );
		if ( fatal || ours ) {
			const said = normalise( line, folders );
			found.set( said, {
				key: `php/${ said }`,
				where: 'PHP log',
				text: said,
			} );
		}
	}
	return [ ...found.values() ];
}

/**
 * Try one theme or plugin set on one side.
 *
 * @param {Object} options          Options.
 * @param {Object} options.site     Site.
 * @param {string} options.subject  Theme, or plugins joined with +.
 * @param {Object} options.browser  Browser.
 * @param {Object} options.packages Downloads.
 * @param {string} options.dir      Where this case keeps its pictures.
 * @param {Object} options.versions Filled with the versions seen.
 * @param {boolean} options.forms   Whether the contact form plugin is on the theme sites.
 * @return {Promise<{findings?: Object[], error?: string}>} Result.
 */
async function runSide( {
	site,
	subject,
	browser,
	packages,
	dir,
	versions,
	forms,
} ) {
	const folders = [ sides[ site.side ], site.wp ];
	const slugs = 'none' === subject ? [] : subject.split( '+' );
	const refused = ( answer ) => {
		Object.assign( versions, answer.versions );
		if ( answer.errors ) {
			throw new Error(
				`could not be switched on: ${ answer.errors.join( ', ' ) }`
			);
		}
	};
	const options = { browser, url: site.url, dir, folders };
	// What a case needs and did not get, such as the form a contact form plugin should have made.
	const missing = ( what ) => ( {
		key: `not-made/${ what }`,
		where: 'setting up',
		text: `there was no ${ what }, so it was not checked`,
		blocked: true,
	} );
	fs.mkdirSync( dir, { recursive: true } );
	try {
		restore( site );
		let findings;
		let pages;
		const ran = [];
		if ( 'themes' === mode ) {
			install( site, 'theme', subject, packages );
			refused( await seed( site, 'theme', subject ) );
			const seeded = await seed( site, 'pages' );
			findings = await checkTheme( { ...options, seeded } );
			if ( forms && ! seeded.form ) {
				findings.push( missing( 'contact form' ) );
			}
			pages = Object.keys( seeded.pages );
		} else {
			for ( const slug of slugs ) {
				install( site, 'plugin', slug, packages );
			}
			refused( await seed( site, 'activate', ...slugs ) );
			let seeded;
			findings = await checkPlugins( {
				...options,
				ran,
				seed: async () => ( seeded = await seed( site, 'content' ) ),
			} );
			// Plume makes no pages beside the classic editor, so it says no to choosing a design.
			if ( slugs.includes( 'classic-editor' ) ) {
				findings = findings.filter(
					( { key } ) =>
						'REST reads//plume/v1/design-choice/403' !== key
				);
			}
			if ( slugs.includes( FORMS ) && ! seeded.form_page ) {
				findings.push( missing( 'contact form' ) );
			}
			if ( slugs.includes( 'elementor' ) && ! seeded.built_page ) {
				findings.push( missing( 'Elementor page' ) );
			}
		}
		return {
			pages,
			ran,
			findings: [ ...findings, ...phpErrors( site ) ],
		};
	} catch ( error ) {
		return { error: normalise( firstLine( error ), folders ) };
	}
}

/**
 * Say for each made page whether the ordinary page has the same fault, and keep the pictures of
 * what failed.
 *
 * @param {Object} verdict From judge().
 * @param {Array}  results Results by subject.
 */
function explain( verdict, results ) {
	const pictures = path.join( out, 'pictures' );
	fs.mkdirSync( pictures, { recursive: true } );
	for ( const fault of verdict.faults ) {
		const { head } = results.find( ( r ) => r.subject === fault.subject );
		if ( fault.page && 'ordinary page' !== fault.page ) {
			fault.control = onOrdinaryPage( fault, head ) ? 'yes' : 'no';
		}
		if ( ! fault.picture ) {
			continue;
		}
		const name = `${ fault.subject }-${ path.basename( fault.picture, '.jpg' ) }`;
		const sidesShot = {
			after: fault.picture,
			before: fault.picture.replace(
				`${ path.sep }head${ path.sep }`,
				`${ path.sep }base${ path.sep }`
			),
		};
		for ( const [ when, file ] of Object.entries( sidesShot ) ) {
			if ( fs.existsSync( file ) ) {
				fs.copyFileSync(
					file,
					path.join( pictures, `${ name }-${ when }.jpg` )
				);
			}
		}
	}
}

const started = Date.now();
const since = ( from ) => `${ Math.round( ( Date.now() - from ) / 1000 ) }s`;
for ( const folder of [ out, work ] ) {
	fs.rmSync( folder, { recursive: true, force: true } );
}
for ( const folder of [ 'zips', 'packages', 'shots', 'home' ] ) {
	fs.mkdirSync( path.join( work, folder ), { recursive: true } );
}

// site.sh downloads the newest WordPress only when this file is not there already.
if ( values.wordpress ) {
	const address = new URL( values.wordpress );
	if (
		'https:' !== address.protocol ||
		! [ 'wordpress.org', 'downloads.wordpress.org' ].includes(
			address.hostname
		)
	) {
		throw new Error( 'WordPress is only downloaded from wordpress.org' );
	}
	const cache = path.join( work, 'prepare', 'cache' );
	fs.mkdirSync( cache, { recursive: true } );
	await sh( 'curl', [
		...CURL,
		'-o',
		path.join( cache, 'wordpress.zip' ),
		address.href,
	] );
}

await findSides();

// The theme checks look at pages Plume makes, which a release from before page making cannot.
if (
	values.released &&
	'themes' === mode &&
	! fs.existsSync(
		path.join( sides.base, 'includes/PageMake/PageMaker.php' )
	)
) {
	const why = `Themes were not compared: Plume ${ plumeVersion( sides.base ) } cannot make pages.`;
	fs.mkdirSync( out, { recursive: true } );
	const text = `## Theme compatibility\n\n**Not checked:** ${ why }\n`;
	fs.writeFileSync( path.join( out, 'report.md' ), text );
	if ( process.env.GITHUB_STEP_SUMMARY ) {
		fs.appendFileSync( process.env.GITHUB_STEP_SUMMARY, `${ text }\n` );
	}
	console.log( `::warning::${ why }` );
	process.exit( 0 );
}

const wanted = values.only?.split( ',' );
const subjects = (
	'themes' === mode
		? names( 'themes' )
		: [ 'none', ...names( 'plugins' ), list.busy.join( '+' ) ]
).filter( ( s ) => ! wanted || wanted.includes( s ) || s === BASELINE );

// Fetched once, so both sides get the same versions.
const kind = 'themes' === mode ? 'theme' : 'plugin';
const needed = new Set(
	subjects.flatMap( ( s ) => ( 'none' === s ? [] : s.split( '+' ) ) )
);
// Before and after a change, the copy that comes with WordPress does. Weekly, the newest one is
// the point.
if ( sides.base ) {
	needed.delete( 'twentytwentyfive' );
}
const packages = {};
await Promise.all( [
	...[ ...needed ].map( async ( slug ) => {
		packages[ `${ kind }-${ slug }` ] = await download( kind, slug );
	} ),
	'themes' === mode
		? download( 'plugin', FORMS ).then( ( found ) => {
				packages[ `plugin-${ FORMS }` ] = found;
			} )
		: null,
] );
console.log( `Downloads took ${ since( started ) }` );

// The same lock file means the same packages, so the base need not install them again.
const basePackages = sides.base && path.join( sides.base, 'node_modules' );
const sameLock =
	sides.base &&
	! SIDES.some( isBuilt ) &&
	new Set(
		SIDES.map( ( side ) =>
			fs.readFileSync(
				path.join( sides[ side ], 'package-lock.json' ),
				'utf8'
			)
		)
	).size === 1;

// The head first, so that what it installed can be linked. Two release zips share one checkout.
for ( const repo of new Set( [ ...SIDES ].reverse().map( repoFor ) ) ) {
	const from = Date.now();
	if ( repo === sides.base && sameLock && ! fs.existsSync( basePackages ) ) {
		await sh( 'cp', [
			'-al',
			path.join( sides.head, 'node_modules' ),
			basePackages,
		] );
	}
	await sh( path.join( repo, TRY_SITE ), [ 'prepare' ], {
		TRY_DIR: path.join( work, 'prepare' ),
		TRY_REPO: repo,
	} );
	console.log( `Preparing ${ repo } took ${ since( from ) }` );
}

const queue = [ ...subjects ];
const results = [];
const versions = {};
const sites = [];
const browser = await chromium.launch( {
	args: [ '--no-proxy-server' ],
	executablePath: process.env.COMPAT_CHROMIUM || undefined,
} );
let wordpress = '';
let forms = false;

/**
 * What in a case says it needs a newer WordPress than this one, so would refuse to be switched on.
 *
 * @param {string[]} slugs Themes or plugins.
 * @return {string} Their names, or ''.
 */
const needNewer = ( slugs ) =>
	slugs
		.filter( ( slug ) =>
			newerThan( packages[ `${ kind }-${ slug }` ]?.requires, wordpress )
		)
		.join( ', ' );

/**
 * One pair of sites, taking the next case until none is left.
 *
 * @param {number} slot Which pair.
 */
async function worker( slot ) {
	const pair = {};
	for ( const side of SIDES ) {
		const site = await startSite( side, slot );
		sites.push( site );
		pair[ side ] = site;
		wordpress ||=
			fs
				.readFileSync(
					path.join( site.wp, 'wp-includes/version.php' ),
					'utf8'
				)
				.match( /\$wp_version = '([^']+)'/ )?.[ 1 ] ?? '';
		const contact = packages[ `plugin-${ FORMS }` ];
		forms =
			'themes' === mode &&
			Boolean( contact ) &&
			! newerThan( contact.requires, wordpress );
		if ( forms ) {
			install( site, 'plugin', FORMS, packages );
		}
		await seed( site, 'setup', ...( forms ? [ FORMS ] : [] ) );
		fs.cpSync(
			path.join( site.content, 'database' ),
			path.join( site.dir, 'database-clean' ),
			{ recursive: true }
		);
	}
	for ( let subject = queue.shift(); subject; subject = queue.shift() ) {
		const slugs = 'none' === subject ? [] : subject.split( '+' );
		const missing = slugs.filter(
			( slug ) => null === packages[ `${ kind }-${ slug }` ]
		);
		// Weekly, a theme tried without the form would look as if its form faults had gone.
		if (
			! sides.base &&
			'themes' === mode &&
			null === packages[ `plugin-${ FORMS }` ]
		) {
			missing.push( FORMS );
		}
		if ( missing.length ) {
			results.push( {
				subject,
				skipped: `${ missing.join( ', ' ) } could not be downloaded`,
			} );
			continue;
		}
		if ( ! sides.base && needNewer( slugs ) ) {
			results.push( { subject, tooNew: needNewer( slugs ) } );
			continue;
		}
		const from = Date.now();
		const result = { subject };
		for ( const side of SIDES ) {
			const attempt = () =>
				runSide( {
					site: pair[ side ],
					subject,
					browser,
					packages,
					versions,
					forms,
					dir: path.join(
						work,
						'shots',
						side,
						subject.slice( 0, 60 )
					),
				} );
			result[ side ] = await attempt();
			// The test server now and then drops a connection, which says nothing about the case.
			if ( DROPPED.test( result[ side ].error ) ) {
				console.log( `${ subject }: connection dropped, trying again` );
				result[ side ] = await attempt();
			}
		}
		results.push( result );
		console.log( `${ subject }: ${ since( from ) }` );
	}
}

try {
	await Promise.all(
		Array.from( { length: Number( values.workers ) }, ( _, slot ) =>
			worker( slot )
		)
	);
} finally {
	await browser.close();
	for ( const site of sites ) {
		// The checkout was open to the downloaded code, so its script gets no keys either.
		await sh(
			siteScript( site.side ),
			[ 'stop' ],
			site.env,
			siteEnvironment()
		).catch( () => {} );
	}
}

results.sort( ( x, y ) => x.subject.localeCompare( y.subject ) );

/**
 * One side only: keep what was found for weekly.mjs, with the pictures for a person.
 */
function record() {
	const pictures = path.join( out, 'pictures' );
	fs.mkdirSync( pictures, { recursive: true } );
	const lines = [ `## ${ mode }, WordPress ${ wordpress }`, '' ];
	for ( const { subject, skipped, tooNew, head } of results ) {
		const why =
			skipped || head?.error || ( tooNew && `${ tooNew } needs newer` );
		if ( why ) {
			lines.push( `- ${ subject }: ${ why }` );
			continue;
		}
		for ( const { where, text, picture } of head.findings ) {
			lines.push( `- ${ subject }, ${ where }: ${ text }` );
			const name = `${ subject.slice( 0, 60 ) }-${ path.basename( picture || '' ) }`;
			if ( picture && fs.existsSync( picture ) ) {
				fs.copyFileSync( picture, path.join( pictures, name ) );
			}
		}
	}
	fs.writeFileSync(
		path.join( out, 'report.md' ),
		`${ lines.join( '\n' ) }\n`
	);
	fs.writeFileSync(
		path.join( out, 'results.json' ),
		JSON.stringify( { wordpress, versions, forms, results }, null, '\t' )
	);
	console.log( `Took ${ since( started ) }` );
}

/**
 * The version a Plume folder says it is.
 *
 * @param {string} folder Plugin folder.
 * @return {string} Such as 2.7.0, or '' when it does not say.
 */
function plumeVersion( folder ) {
	const main = fs.readFileSync( path.join( folder, 'plume.php' ), 'utf8' );
	return main.match( /Version:\s*([\d.]+)/ )?.[ 1 ] ?? '';
}

/**
 * Before and after a change: judge, report and fail for what is new.
 */
function compare() {
	if ( 'themes' === mode && null === packages[ `plugin-${ FORMS }` ] ) {
		results.push( {
			subject: FORMS,
			skipped: 'could not be downloaded, so no contact form was checked',
		} );
	}
	const verdict = judge( results, BASELINE );
	explain( verdict, results );
	const against = values.released
		? `, compared with Plume ${ plumeVersion( sides.base ) }`
		: '';
	const title = `${ 'themes' === mode ? 'Theme' : 'Plugin' } compatibility, WordPress ${ wordpress }${ against }`;
	const text = report( title, verdict, versions );
	fs.writeFileSync( path.join( out, 'report.md' ), text );
	fs.writeFileSync(
		path.join( out, 'results.json' ),
		JSON.stringify( { verdict, versions, results }, null, '\t' )
	);
	if ( process.env.GITHUB_STEP_SUMMARY ) {
		fs.appendFileSync( process.env.GITHUB_STEP_SUMMARY, `${ text }\n` );
	}
	console.log( `\n${ text }\nTook ${ since( started ) }` );
	for ( const { subject, why } of [
		...verdict.notChecked,
		...verdict.partly,
	] ) {
		console.log( `::warning::${ subject } was not checked: ${ why }` );
	}
	process.exitCode = verdict.failed.length ? 1 : 0;
}

if ( sides.base ) {
	compare();
} else {
	record();
}
