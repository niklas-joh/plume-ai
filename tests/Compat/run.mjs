#!/usr/bin/env node
/**
 * Does the change break Plume on a popular theme, or beside a popular plugin?
 *
 *   node tests/Compat/run.mjs themes|plugins --base <checkout> [--head <checkout>] [--out <dir>]
 *                             [--only <slug,slug>] [--workers <n>] [--list <file>]
 *
 * Each theme or plugin is tried on the base checkout and then on the changed one, with the same
 * downloads, the same content and a fresh copy of the site's database each time. It fails only for
 * what is new with the change. No AI calls and no secrets. See README.md beside this file.
 */
import { execFile } from 'node:child_process';
import { promisify, parseArgs } from 'node:util';
import fs from 'node:fs';
import path from 'node:path';
import { chromium } from '@playwright/test';
import { judge, report, normalise, onOrdinaryPage } from './compare.mjs';
import { checkTheme } from './theme-checks.mjs';
import { checkPlugins } from './plugin-checks.mjs';
import { firstLine } from './browser.mjs';

const HERE = import.meta.dirname;
const exec = promisify( execFile );

const { values, positionals } = parseArgs( {
	allowPositionals: true,
	options: {
		base: { type: 'string' },
		head: { type: 'string', default: path.resolve( HERE, '../..' ) },
		out: { type: 'string', default: '.artifacts/compat' },
		list: { type: 'string', default: path.join( HERE, 'list.json' ) },
		only: { type: 'string' },
		workers: { type: 'string', default: '3' },
	},
} );
const [ mode ] = positionals;
if ( ! [ 'themes', 'plugins' ].includes( mode ) || ! values.base ) {
	console.error( 'Usage: run.mjs themes|plugins --base <checkout>' );
	process.exit( 2 );
}

const sides = {
	base: fs.realpathSync( values.base ),
	head: fs.realpathSync( values.head ),
};
const out = path.resolve( values.out, mode );
const work = path.join( out, 'work' );
const list = JSON.parse( fs.readFileSync( values.list, 'utf8' ) );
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
 * @return {Promise<string>} Address of the zip.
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
	return link;
}

/**
 * Download a theme or plugin from wordpress.org, unpacked in a folder of its own.
 *
 * @param {string} kind theme or plugin.
 * @param {string} slug Its wordpress.org name.
 * @return {Promise<string|null>} The unpacked folder, or null when it could not be had.
 */
async function download( kind, slug ) {
	const zip = path.join( work, 'zips', `${ kind }-${ slug }.zip` );
	const into = path.join( work, 'packages', `${ kind }-${ slug }` );
	try {
		await sh( 'curl', [
			...CURL,
			'-o',
			zip,
			await releaseAddress( kind, slug ),
		] );
		fs.mkdirSync( into );
		await sh( 'unzip', [ '-q', zip, '-d', into ] );
		const folder = path.join( into, slug );
		return fs.statSync( folder ).isDirectory() ? folder : null;
	} catch ( error ) {
		console.log(
			`${ kind } ${ slug } was not downloaded: ${ error.message }`
		);
		return null;
	}
}

const siteScript = ( side ) =>
	path.join( sides[ side ], '.claude/skills/plume-verify/try-site/site.sh' );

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
		const own = path.join( sides.base, 'tests/Compat/seed.php' );
		if ( 'base' !== site.side || ! fs.existsSync( own ) ) {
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
	const from = packages[ `${ kind }-${ slug }` ];
	const to = path.join( site.content, `${ kind }s`, slug );
	if ( from && ! fs.existsSync( to ) ) {
		fs.cpSync( from, to, { recursive: true } );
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
 * @return {Promise<{findings?: Object[], error?: string}>} Result.
 */
async function runSide( { site, subject, browser, packages, dir, versions } ) {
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
		if ( 'themes' === mode ) {
			install( site, 'theme', subject, packages );
			refused( await seed( site, 'theme', subject ) );
			const seeded = await seed( site, 'pages' );
			findings = await checkTheme( { ...options, seeded } );
			if ( packages[ `plugin-${ FORMS }` ] && ! seeded.form ) {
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
				seed: async () => ( seeded = await seed( site, 'content' ) ),
			} );
			if ( slugs.includes( FORMS ) && ! seeded.form_page ) {
				findings.push( missing( 'contact form' ) );
			}
			if ( slugs.includes( 'elementor' ) && ! seeded.built_page ) {
				findings.push( missing( 'Elementor page' ) );
			}
		}
		return { pages, findings: [ ...findings, ...phpErrors( site ) ] };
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
fs.rmSync( out, { recursive: true, force: true } );
for ( const folder of [ 'zips', 'packages', 'shots', 'home' ] ) {
	fs.mkdirSync( path.join( work, folder ), { recursive: true } );
}

const wanted = values.only?.split( ',' );
const subjects = (
	'themes' === mode
		? list.themes
		: [ 'none', ...list.plugins, list.busy.join( '+' ) ]
).filter( ( s ) => ! wanted || wanted.includes( s ) || s === BASELINE );

// Fetched once, so both sides get the same versions.
const kind = 'themes' === mode ? 'theme' : 'plugin';
const needed = new Set(
	subjects.flatMap( ( s ) => ( 'none' === s ? [] : s.split( '+' ) ) )
);
needed.delete( 'twentytwentyfive' );
const packages = {};
await Promise.all( [
	...[ ...needed ].map( async ( slug ) => {
		packages[ `${ kind }-${ slug }` ] = await download( kind, slug );
	} ),
	'themes' === mode
		? download( 'plugin', FORMS ).then( ( folder ) => {
				packages[ `plugin-${ FORMS }` ] = folder;
			} )
		: null,
] );
console.log( `Downloads took ${ since( started ) }` );

// The same lock file means the same packages, so the base need not install them again.
const [ baseLock, headLock ] = [ 'base', 'head' ].map( ( side ) =>
	fs.readFileSync( path.join( sides[ side ], 'package-lock.json' ), 'utf8' )
);
const basePackages = path.join( sides.base, 'node_modules' );

for ( const side of [ 'head', 'base' ] ) {
	const from = Date.now();
	if (
		'base' === side &&
		baseLock === headLock &&
		! fs.existsSync( basePackages )
	) {
		await sh( 'cp', [
			'-al',
			path.join( sides.head, 'node_modules' ),
			basePackages,
		] );
	}
	await sh( siteScript( side ), [ 'prepare' ], {
		TRY_DIR: path.join( work, 'prepare' ),
		TRY_REPO: sides[ side ],
	} );
	console.log( `Building ${ side } took ${ since( from ) }` );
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

/**
 * One pair of sites, taking the next case until none is left.
 *
 * @param {number} slot Which pair.
 */
async function worker( slot ) {
	const pair = {};
	for ( const side of [ 'base', 'head' ] ) {
		const site = await startSite( side, slot );
		sites.push( site );
		pair[ side ] = site;
		const forms = 'themes' === mode && packages[ `plugin-${ FORMS }` ];
		if ( forms ) {
			install( site, 'plugin', FORMS, packages );
		}
		await seed( site, 'setup', ...( forms ? [ FORMS ] : [] ) );
		fs.cpSync(
			path.join( site.content, 'database' ),
			path.join( site.dir, 'database-clean' ),
			{ recursive: true }
		);
		wordpress ||=
			fs
				.readFileSync(
					path.join( site.wp, 'wp-includes/version.php' ),
					'utf8'
				)
				.match( /\$wp_version = '([^']+)'/ )?.[ 1 ] ?? '';
	}
	for ( let subject = queue.shift(); subject; subject = queue.shift() ) {
		const missing = (
			'none' === subject ? [] : subject.split( '+' )
		).filter( ( slug ) => null === packages[ `${ kind }-${ slug }` ] );
		if ( missing.length ) {
			results.push( {
				subject,
				skipped: `${ missing.join( ', ' ) } could not be downloaded`,
			} );
			continue;
		}
		const from = Date.now();
		const result = { subject };
		for ( const side of [ 'base', 'head' ] ) {
			result[ side ] = await runSide( {
				site: pair[ side ],
				subject,
				browser,
				packages,
				versions,
				dir: path.join( work, 'shots', side, subject.slice( 0, 60 ) ),
			} );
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

if ( 'themes' === mode && null === packages[ `plugin-${ FORMS }` ] ) {
	results.push( {
		subject: FORMS,
		skipped: 'could not be downloaded, so no contact form was checked',
	} );
}
results.sort( ( a, b ) => a.subject.localeCompare( b.subject ) );

const verdict = judge( results, BASELINE );
explain( verdict, results );
const title = `${ 'themes' === mode ? 'Theme' : 'Plugin' } compatibility, WordPress ${ wordpress }`;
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
for ( const { subject, why } of [ ...verdict.notChecked, ...verdict.partly ] ) {
	console.log( `::warning::${ subject } was not checked: ${ why }` );
}
process.exitCode = verdict.failed.length ? 1 : 0;
