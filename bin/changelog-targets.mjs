/**
 * Decides which plugin page a `Changelog:` line belongs to: the Plume AI
 * readme (`readme.txt`), the Plume Pro readme (`plume-pro/readme.txt`), or both.
 *
 * An author can say so with a tag (`Changelog (pro): ...`). Without a tag the
 * files the PR changes decide: only Plume Pro files means Pro, anything else
 * means Plume AI (today's behaviour), and a PR that changes files from both
 * plugins is ambiguous and must be tagged. Dependency-free, so the PR check can
 * run it without `npm ci`.
 */

import { ApiError } from './pr-changelog.mjs';

/** Tags an author may write in `Changelog (tag):`. */
export const TARGETS = [ 'free', 'pro', 'both' ];

/**
 * What each zip carries. These are copies of the `--include` lists in
 * `bin/build-wporg.sh` (Plume AI) and `bin/build-pro.sh` (Plume Pro), which are
 * the source of truth; a test fails when either script ships a path with no rule
 * here. Release notes (`readme.txt`), tests, docs, tooling and the Worker are
 * not shipped code, so they decide nothing.
 */
const PRO_SHIPPED = [
	/^plume-pro\/(?:includes|assets|src|languages)\//,
	/^plume-pro\/plume-pro\.php$/,
];
const FREE_SHIPPED = [
	/^(?:includes|languages|assets|src)\//,
	/^(?:plume|uninstall)\.php$/,
	/^composer\.(?:json|lock)$/,
];

/** GitHub lists at most this many files for a PR; a full list may be cut short. */
const FILE_CAP = 3000;

/**
 * @param {string} path Repository path.
 * @return {boolean} True when the Plume Pro zip carries this file.
 */
export function shipsInPro( path ) {
	return PRO_SHIPPED.some( ( re ) => re.test( path ) );
}

/**
 * @param {string} path Repository path.
 * @return {boolean} True when the Plume AI zip carries this file.
 */
export function shipsInFree( path ) {
	return FREE_SHIPPED.some( ( re ) => re.test( path ) );
}

/**
 * Names every path a file entry touches. A rename counts under both names, so
 * moving a file out of the Pro folder is still a Pro change.
 *
 * @param {string|{filename: string, previous_filename?: string}} file Path, or a GitHub file entry.
 * @return {string[]} Paths.
 */
function pathsOf( file ) {
	if ( typeof file === 'string' ) {
		return [ file ];
	}
	return [ file.filename, file.previous_filename ].filter( Boolean );
}

/**
 * The plugin page a line goes to when the author wrote no tag.
 *
 * @param {?Array<string|{filename: string, previous_filename?: string}>} files Paths the PR changes; null when unknown.
 * @return {'free'|'pro'|'ambiguous'} `free` for unknown files, for free-only files and for files that
 *                                    belong to neither plugin; `pro` for Pro-only files; `ambiguous` for both.
 */
export function defaultTarget( files ) {
	if ( ! files ) {
		return 'free';
	}
	if ( files.length >= FILE_CAP ) {
		return 'ambiguous';
	}
	const paths = files.flatMap( pathsOf );
	const pro = paths.some( shipsInPro );
	const free = paths.some( shipsInFree );
	if ( pro && free ) {
		return 'ambiguous';
	}
	return pro ? 'pro' : 'free';
}

/**
 * @param {?string} tag   Explicit tag (`free`, `pro` or `both`), or null.
 * @param {?Array}  files Paths the PR changes, see defaultTarget().
 * @return {{target: 'free'|'pro'|'both'|'ambiguous', explicit: boolean}} Where the line goes.
 */
export function resolveTarget( tag, files ) {
	if ( tag ) {
		return { target: tag, explicit: true };
	}
	return { target: defaultTarget( files ), explicit: false };
}

/**
 * Whether a line with this target is written to one plugin page.
 *
 * @param {'free'|'pro'|'both'|'ambiguous'} target Target from resolveTarget().
 * @param {'free'|'pro'}                    side   The page.
 * @return {boolean} True when the page gets the line. `both` reaches both pages
 *                   and `ambiguous` falls back to Plume AI, as before targets existed.
 */
export function reaches( target, side ) {
	if ( target === 'both' ) {
		return true;
	}
	if ( target === 'ambiguous' ) {
		return side === 'free';
	}
	return target === side;
}

/**
 * Wraps a files reader so a GitHub problem never stops a release or a check.
 *
 * @param {( prNumber: number ) => string[]} listFiles Reader that may throw ApiError.
 * @param {( message: string ) => void}       warn      Receives one message per PR that could not be read.
 * @return {( prNumber: number ) => ?string[]} Files, or null (unknown) after a warning.
 */
export function safeFiles( listFiles, warn ) {
	const warned = new Set();
	return ( prNumber ) => {
		try {
			return listFiles( prNumber );
		} catch ( e ) {
			if ( ! ( e instanceof ApiError ) ) {
				throw e;
			}
			if ( ! warned.has( prNumber ) ) {
				warned.add( prNumber );
				warn(
					`could not read the files of #${ prNumber } (${ e.message }); treating it as Plume AI`
				);
			}
			return null;
		}
	};
}
