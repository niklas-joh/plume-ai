/**
 * Finds the pull request behind a commit on `main` and returns its description.
 *
 * Squash merges are set up so that the commit message holds only the PR title,
 * so the `Changelog:` lines that site owners read live in the PR description and
 * nowhere in git. Everything that needs them (the release summary and the
 * release's own readme.txt step) reads them through this one helper, and then
 * parses them with `parseChangelogLines` in `bin/readme-changelog.mjs`.
 *
 * How a commit is matched to its PR:
 *   1. The squash subject ends in "(#1234)": fetch that PR, and accept it only if
 *      it is merged and its merge commit is this commit.
 *   2. Otherwise ask GitHub which PRs contain the commit.
 * A commit that matches no PR gives null. A GitHub error is thrown, never
 * mistaken for "no PR", so a broken lookup cannot quietly drop a change.
 *
 * Read access only. Any token that can read pull requests works; the workflow
 * passes the standard `GITHUB_TOKEN`, not the personal access token.
 */

import { execFileSync } from 'node:child_process';

/** Error from the GitHub API, with the HTTP status when `gh` reported one. */
export class ApiError extends Error {
	/**
	 * @param {string} message Readable description.
	 * @param {?number} status HTTP status, or null (no network, `gh` missing).
	 */
	constructor( message, status = null ) {
		super( message );
		this.name = 'ApiError';
		this.status = status;
	}
}

/**
 * Reads the trailing "(#1234)" GitHub adds to a squash commit subject.
 *
 * @param {string} subject Commit subject.
 * @return {?number} PR number, or null when the subject has none.
 */
export function prNumberFromSubject( subject ) {
	const match = subject.match( /\(#(\d+)\)\s*$/ );
	return match ? Number( match[ 1 ] ) : null;
}

/**
 * Reads the repository ("owner/name") that Actions provides.
 *
 * @param {Object<string,string|undefined>} [env] Environment.
 * @return {string} Repository slug.
 */
export function repoFromEnv( env = process.env ) {
	const repo = env.GITHUB_REPOSITORY || env.GH_REPO || '';
	if ( ! /^[\w.-]+\/[\w.-]+$/.test( repo ) ) {
		throw new Error(
			'Set GITHUB_REPOSITORY to "owner/name" so pull requests can be read.'
		);
	}
	return repo;
}

/**
 * GET a JSON endpoint with the `gh` CLI.
 *
 * @param {string} path  API path without a leading slash, e.g. "repos/o/r/pulls/1".
 * @param {Object} [options]
 * @param {string} [options.token] Token to use instead of the one `gh` finds itself.
 * @return {Object|Array} Parsed JSON.
 */
export function ghApi( path, { token } = {} ) {
	const env = { ...process.env };
	if ( token ) {
		env.GH_TOKEN = token;
	}
	try {
		return JSON.parse(
			execFileSync( 'gh', [ 'api', path ], {
				encoding: 'utf8',
				env,
				stdio: [ 'ignore', 'pipe', 'pipe' ],
				maxBuffer: 32 * 1024 * 1024,
				timeout: 30000,
			} )
		);
	} catch ( e ) {
		const stderr = String( e.stderr || '' ).trim();
		const status = Number( ( stderr.match( /HTTP (\d{3})/ ) || [] )[ 1 ] );
		throw new ApiError(
			`GitHub lookup failed for ${ path }${ status ? ` (HTTP ${ status })` : '' }: ${ ( stderr || e.message ).replace( /\s+/g, ' ' ).slice( 0, 300 ) }`,
			status || null
		);
	}
}

/**
 * @typedef {Object} Pr
 * @property {number} number PR number.
 * @property {string} title  PR title.
 * @property {string} body   PR description, "" when empty.
 */

/**
 * Builds a lookup from a commit to its merged pull request.
 *
 * @param {Object}   options
 * @param {string}   options.repo  "owner/name".
 * @param {Function} [options.api] `( path ) => json`, throws ApiError; defaults to `gh api`,
 *                                 using the token in PR_READ_TOKEN when that is set.
 * @return {( commit: {sha: string, subject: string} ) => ?Pr} Lookup; caches by PR number.
 */
export function createPrLookup( {
	repo,
	api = ( path ) => ghApi( path, { token: process.env.PR_READ_TOKEN } ),
} ) {
	const byNumber = new Map();
	const shape = ( pr ) => ( {
		number: pr.number,
		title: pr.title || '',
		body: pr.body || '',
	} );
	const fetchPr = ( number ) => {
		if ( ! byNumber.has( number ) ) {
			try {
				byNumber.set(
					number,
					api( `repos/${ repo }/pulls/${ number }` )
				);
			} catch ( e ) {
				// 404: the number in the subject is not a PR (an issue, say).
				if ( e.status !== 404 ) {
					throw e;
				}
				byNumber.set( number, null );
			}
		}
		return byNumber.get( number );
	};

	return ( { sha, subject } ) => {
		const number = prNumberFromSubject( subject );
		if ( number ) {
			const pr = fetchPr( number );
			if ( pr && pr.merged_at && pr.merge_commit_sha === sha ) {
				return shape( pr );
			}
		}
		let candidates;
		try {
			candidates = api(
				`repos/${ repo }/commits/${ sha }/pulls?per_page=30`
			);
		} catch ( e ) {
			// 404 or 422: GitHub does not know this commit.
			if ( e.status === 404 || e.status === 422 ) {
				return null;
			}
			throw e;
		}
		const merged = candidates.filter( ( pr ) => pr.merged_at );
		const hit =
			merged.find( ( pr ) => pr.merge_commit_sha === sha ) ||
			( merged.length === 1 ? merged[ 0 ] : null );
		return hit ? shape( hit ) : null;
	};
}

/** GitHub lists at most 3000 files for a PR, 100 a page; keep in step with FILE_CAP in changelog-targets.mjs. */
const MAX_FILE_PAGES = 30;

/**
 * Builds a reader for the files a pull request changes. It is only needed to
 * choose where an untagged `Changelog:` line goes (see bin/changelog-targets.mjs),
 * so callers ask for it lazily; a tagged line never costs a call.
 *
 * @param {Object}   options
 * @param {string}   options.repo  "owner/name".
 * @param {Function} [options.api] `( path ) => json`, throws ApiError; defaults like createPrLookup().
 * @return {( number: number ) => string[]} Paths a PR changes, a renamed file under both names. Asks
 *         GitHub once per PR. Throws ApiError, and does not cache a failure.
 */
export function createPrFiles( {
	repo,
	api = ( path ) => ghApi( path, { token: process.env.PR_READ_TOKEN } ),
} ) {
	const byNumber = new Map();
	return ( number ) => {
		if ( ! byNumber.has( number ) ) {
			const paths = [];
			for ( let page = 1; page <= MAX_FILE_PAGES; page++ ) {
				const files = api(
					`repos/${ repo }/pulls/${ number }/files?per_page=100&page=${ page }`
				);
				for ( const file of files ) {
					paths.push( file.filename );
					if ( file.previous_filename ) {
						paths.push( file.previous_filename );
					}
				}
				if ( files.length < 100 ) {
					break;
				}
			}
			byNumber.set( number, paths );
		}
		return byNumber.get( number );
	};
}
