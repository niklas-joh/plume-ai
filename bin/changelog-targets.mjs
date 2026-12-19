/**
 * Decides which plugin page a `Changelog:` line belongs to: the Plume AI
 * readme (`readme.txt`), the Plume Pro readme (`plume-pro/readme.txt`), or both.
 *
 * Three signals decide, in this order:
 *
 * 1. A tag on the line (`Changelog (pro): ...`), the optional override for a PR
 *    that mixes plugins.
 * 2. The PR's `Plan:` line (`free`, `pro`, `both` or `internal`), from the
 *    `## Plan and social` section of the PR template. `internal` means nothing
 *    a site owner would notice, so the note is published nowhere.
 * 3. The files the PR changes (for a PR with no Plan line, such as one merged
 *    before it existed): only Plume Pro files means Pro, anything else means
 *    Plume AI (today's behaviour), and a PR that changes files from both
 *    plugins is ambiguous and must have a tag or a Plan line.
 *
 * Dependency-free, so the PR check can run it without `npm ci`.
 */

import { ApiError } from './pr-changelog.mjs';

/** Tags an author may write in `Changelog (tag):`. */
export const TARGETS = [ 'free', 'pro', 'both' ];

/** Values an author may write in `Plan:`. */
export const PLANS = [ 'free', 'pro', 'both', 'internal' ];

/** A complete `Plan:` line: group 1 is everything after the colon. */
const PLAN_LINE = /^\s*(?:[-*]\s+)?plan\s*:[ \t]*(.*?)\s*$/i;

/** Control, invisible and line separator characters. */
const INVISIBLE = /[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/gu;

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

/** GitHub lists at most this many files for a PR; a full list may be cut short. Keep in step with MAX_FILE_PAGES × 100 in pr-changelog.mjs. */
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
 * Reads the `Plan:` line of a PR description.
 *
 * HTML comments hold the PR template's instructions and examples, never the
 * answer, so a line inside or touching a comment is skipped whole. This is the
 * same rule parseChangelogEntries() applies, kept here because that function
 * lives in a module that imports this one.
 *
 * The first filled-in line decides, valid or not. A line that is empty after
 * the colon is skipped, so an unanswered template changes nothing.
 *
 * @param {string} message PR description.
 * @return {{plan: ?('free'|'pro'|'both'|'internal'), invalid: ?string}} `plan` is the value, or null when
 *         the line is absent, blank or invalid. `invalid` is the offending text (control characters
 *         removed, 40 characters at most) when the line holds anything but one of the four values,
 *         including two values; null otherwise.
 */
export function parsePlan( message ) {
	let inComment = false;
	for ( const line of String( message || '' ).split( '\n' ) ) {
		const opens = line.lastIndexOf( '<!--' );
		const closes = line.lastIndexOf( '-->' );
		const touchesComment = inComment || opens !== -1 || closes !== -1;
		if ( opens !== -1 || closes !== -1 ) {
			inComment = opens > closes;
		}
		if ( touchesComment ) {
			continue;
		}
		const match = line.match( PLAN_LINE );
		if ( ! match ) {
			continue;
		}
		const raw = match[ 1 ].replace( INVISIBLE, ' ' ).trim();
		if ( ! raw ) {
			continue;
		}
		// Agents have long written "Plan: /path/to/plan.md" in PR descriptions
		// to point at a plan file. That is not a routing value, so it is skipped
		// like a blank line instead of failing the check.
		if ( /^(?:~|\.{0,2}\/)|\.md$/i.test( raw ) ) {
			continue;
		}
		const value = raw.replace( /\.$/, '' ).trim().toLowerCase();
		if ( PLANS.includes( value ) ) {
			return { plan: value, invalid: null };
		}
		return { plan: null, invalid: raw.slice( 0, 40 ) };
	}
	return { plan: null, invalid: null };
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
 * Decides where a note goes: the line's tag, else the PR's Plan, else the files.
 *
 * @param {?string} tag   Explicit tag (`free`, `pro` or `both`), or null.
 * @param {?Array}  files Paths the PR changes, see defaultTarget(). Not read when a tag or a plan is given.
 * @param {?string} plan  Value from parsePlan(), or null when the PR has no valid Plan line.
 * @return {{target: 'free'|'pro'|'both'|'none'|'ambiguous', explicit: boolean}} Where the line goes.
 *         `explicit` is true only for a tag on the line. `none` means the Plan says `internal`, so the note is not published.
 */
export function resolveTarget( tag, files, plan = null ) {
	if ( tag ) {
		return { target: tag, explicit: true };
	}
	if ( plan ) {
		return {
			target: plan === 'internal' ? 'none' : plan,
			explicit: false,
		};
	}
	return { target: defaultTarget( files ), explicit: false };
}

/**
 * Whether a line with this target is written to one plugin page.
 *
 * @param {'free'|'pro'|'both'|'none'|'ambiguous'} target Target from resolveTarget().
 * @param {'free'|'pro'}                           side   The page.
 * @return {boolean} True when the page gets the line. `both` reaches both pages,
 *                   `none` (an internal PR) reaches neither, and `ambiguous`
 *                   falls back to Plume AI, as before targets existed.
 */
export function reaches( target, side ) {
	if ( target === 'none' ) {
		return false;
	}
	if ( target === 'both' ) {
		return true;
	}
	if ( target === 'ambiguous' ) {
		return side === 'free';
	}
	return target === side;
}

/**
 * Whether a PR's own title, used when it has no usable Changelog line, belongs
 * on a plugin page. The Plan decides when the PR has one; otherwise the files do.
 * Every title therefore lands on the page or pages the PR is for, and never on
 * a page it is not for.
 *
 * @param {'free'|'pro'}                   side  The page.
 * @param {?string}                        plan  Value from parsePlan(), or null.
 * @param {() => ?Array}                   files Reads the files the PR changes; only called when there is no plan.
 * @return {boolean} True when the page may take the title.
 */
export function titleReaches( side, plan, files ) {
	if ( plan ) {
		return reaches( resolveTarget( null, null, plan ).target, side );
	}
	const target = defaultTarget( files() );
	// Plume AI takes every PR that is not wholly Plume Pro's, ambiguous ones included.
	return side === 'pro' ? target === 'pro' : target !== 'pro';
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
