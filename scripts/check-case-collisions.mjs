#!/usr/bin/env node
/* eslint-disable no-console -- CLI script: stderr carries the report. */
/**
 * Fails when two tracked files would resolve to the same module on a
 * case-insensitive filesystem.
 *
 * Why: macOS (APFS) and Windows (NTFS) are case-insensitive. webpack, Jest and
 * eslint-plugin-import resolve extensionless imports such as `./firstResult` by
 * trying extensions in turn, so `FirstResult.jsx` and `firstResult.js` in one
 * directory are the same module there: whichever extension a tool tries first
 * wins. webpack tried `.jsx` first and bundled a component that imported itself,
 * Jest tried `.js` first and loaded a helper with no default export, while Linux
 * CI stayed green. A plain `sort -f | uniq -di` over the paths misses this,
 * because the two names also differ in extension, so this script compares
 * module stems instead.
 *
 * Out of scope: `foo.js` next to `foo.jsx` (same case, so every filesystem
 * resolves it the same way), and files whose extension no resolver tries
 * (`README.md` next to `readme.txt` is fine).
 *
 * Reads `git ls-files`, i.e. the index: what CI and other clones see, including
 * staged changes when run from the pre-commit hook. When git cannot list files
 * (no `.git` in a zip or `git archive` build, git not installed, "dubious
 * ownership" in a container) it warns and exits 0: there is nothing to check.
 *
 * Zero dependencies (node:* built-ins only).
 */

import { execFileSync } from 'node:child_process';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

// webpack's and Jest's default resolve extensions, plus TypeScript for plume-proxy/.
export const RESOLVABLE = [
	'.js',
	'.jsx',
	'.mjs',
	'.cjs',
	'.ts',
	'.tsx',
	'.json',
];

/**
 * Adds a spelling to a map of lower-cased key => (spelling => set of sources).
 *
 * @param {Map<string, Map<string, Set<string>>>} map      Target map.
 * @param {string}                                spelling Exact spelling.
 * @param {string}                                source   Value stored for the spelling.
 */
function register( map, spelling, source ) {
	const key = spelling.toLowerCase();
	if ( ! map.has( key ) ) {
		map.set( key, new Map() );
	}
	const spellings = map.get( key );
	if ( ! spellings.has( spelling ) ) {
		spellings.set( spelling, new Set() );
	}
	spellings.get( spelling ).add( source );
}

/**
 * Finds paths that collide when letter case is ignored.
 *
 * Three kinds of group are reported, each only when it holds more than one
 * distinct exact spelling:
 * - `path`: whole paths that differ only in case.
 * - `directory`: directory prefixes that differ only in case.
 * - `module`: what an extensionless import resolves to (the path minus one
 *   trailing RESOLVABLE extension, or a directory via its index file). A module
 *   group needs at least one file stem, so a clash between directories alone is
 *   reported once, as a directory group, and it needs two different files (or a
 *   file and a directory), so a plain `path` clash is not reported twice.
 *
 * @param {string[]} paths Repository-relative paths with `/` separators.
 * @return {Array<{kind: 'path'|'directory'|'module', key: string, paths: string[]}>} Groups, sorted by kind then key.
 */
export function findCaseCollisions( paths ) {
	const byPath = new Map();
	const byDir = new Map();
	const byModule = new Map();

	for ( const file of new Set( paths ) ) {
		register( byPath, file, file );

		const parts = file.split( '/' );
		for ( let i = 1; i < parts.length; i++ ) {
			const dir = parts.slice( 0, i ).join( '/' );
			register( byDir, dir, dir );
			register( byModule, dir, `${ dir }/` );
		}

		const ext = path.posix.extname( file );
		if ( RESOLVABLE.includes( ext ) ) {
			register( byModule, file.slice( 0, -ext.length ), file );
		}
	}

	const groups = [];
	const collect = ( kind, map, accept = () => true ) => {
		for ( const [ key, spellings ] of map ) {
			if ( spellings.size < 2 || ! accept( spellings ) ) {
				continue;
			}
			const members = new Set();
			for ( const sources of spellings.values() ) {
				sources.forEach( ( s ) => members.add( s ) );
			}
			groups.push( { kind, key, paths: [ ...members ].sort() } );
		}
	};

	collect( 'path', byPath );
	collect( 'directory', byDir );
	collect( 'module', byModule, ( spellings ) => {
		const sources = [ ...spellings.values() ].flatMap( ( s ) => [ ...s ] );
		const hasFile = sources.some( ( s ) => ! s.endsWith( '/' ) );
		// Files that differ only in case share one lower-cased path and are
		// already a `path` group.
		const distinct = new Set( sources.map( ( s ) => s.toLowerCase() ) );
		return hasFile && distinct.size > 1;
	} );

	const order = ( g ) => `${ g.kind }\0${ g.key }`;
	return groups.sort( ( a, b ) => ( order( a ) < order( b ) ? -1 : 1 ) );
}

/**
 * Lists tracked and untracked (not ignored) files, or returns null when git
 * cannot. Untracked files are included so a new colliding file fails
 * `npm start` / `npm run build` before it is ever staged.
 *
 * @return {string[]|null} Paths from the index and the working tree.
 */
function trackedFiles() {
	try {
		const out = execFileSync(
			'git',
			[ 'ls-files', '-z', '--cached', '--others', '--exclude-standard' ],
			{
				encoding: 'utf8',
				stdio: [ 'ignore', 'pipe', 'ignore' ],
				maxBuffer: 64 * 1024 * 1024,
			}
		);
		return [ ...new Set( out.split( '\0' ).filter( Boolean ) ) ];
	} catch {
		return null;
	}
}

/**
 * CLI entry point.
 *
 * @return {number} Exit code.
 */
function main() {
	const files = trackedFiles();
	if ( files === null ) {
		console.error(
			'Warning: case-collision check skipped: git could not list tracked files.'
		);
		return 0;
	}

	const groups = findCaseCollisions( files );
	if ( groups.length === 0 ) {
		return 0;
	}

	console.error(
		'File names collide when letter case is ignored (macOS and Windows resolve the wrong file):'
	);
	for ( const group of groups ) {
		console.error( `\n  ${ group.kind } "${ group.key }":` );
		group.paths.forEach( ( p ) => console.error( `    ${ p }` ) );
	}
	console.error(
		'\nRename one file to a different word, not a different case; see CONTRIBUTING.md.'
	);
	return 1;
}

if (
	process.argv[ 1 ] &&
	import.meta.url === pathToFileURL( process.argv[ 1 ] ).href
) {
	process.exitCode = main();
}
