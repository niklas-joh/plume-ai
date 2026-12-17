#!/usr/bin/env node
/* eslint-disable no-console -- CLI script: its log lines show in the release job output. */
/**
 * Writes a changelog entry into plume-pro/readme.txt for a release.
 *
 * The Plume Pro page on the plugin screen shows the Changelog tab of
 * plume-pro/readme.txt. Its notes come from the `Changelog (pro):` and
 * `Changelog (both):` lines of the PRs merged since the previous release, whatever
 * the PR type (a `chore(pro)` PR counts), plus untagged lines on PRs whose `Plan:`
 * line says `pro` or `both`, or, with no Plan line, that change only Plume Pro
 * files (see bin/changelog-targets.mjs). A feat, fix or perf PR with no line
 * contributes its plain title when its Plan says `pro` or `both`, or, with no
 * Plan, when it changes only Plume Pro files.
 *
 * This is the safety net for the release, like bin/readme-changelog.mjs is for
 * readme.txt. It runs from `.releaserc.json` and must never fail a release:
 * every problem except wrong usage is a warning that leaves the readme as it is.
 * It leaves a readme that already has an entry for the version, or a
 * `= NEXT_VERSION =` entry, alone, so a hand-written entry wins.
 *
 * Usage: node bin/readme-changelog-pro.mjs <version> <previous-tag> [plume-pro/readme.txt]
 *
 * The previous tag comes from semantic-release (`lastRelease.gitTag`), because at
 * this point the new tag does not exist yet, so the range is exactly this release.
 */

import { execFileSync } from 'node:child_process';
import { readFileSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import {
	INTERNAL_SCOPES,
	LINKISH,
	cleanBullet,
	insertEntry,
	renderProEntry,
	routeNotes,
} from './readme-changelog.mjs';
import { parseSubject } from './readme-changelog-draft.mjs';
import { createPrFiles, createPrLookup, repoFromEnv } from './pr-changelog.mjs';
import { safeFiles } from './changelog-targets.mjs';

/** Readme heading for each releasing commit type; any other type lands under New features. */
const HEADINGS = {
	feat: 'New features',
	fix: 'Bug fixes',
	perf: 'Performance',
};

/** Readme heading used when the commit type is not feat, fix or perf. */
const DEFAULT_HEADING = 'New features';

/**
 * Prints a message the way the release log shows it: as an annotation in
 * Actions, as plain text elsewhere. Control characters are removed first, so
 * text from a tag or a PR cannot start a workflow command of its own.
 *
 * @param {'error'|'warning'} level   Annotation level.
 * @param {string}            message One line.
 */
function report( level, message ) {
	const line = message.replace( /[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/gu, ' ' );
	console.error(
		process.env.GITHUB_ACTIONS === 'true' ? `::${ level }::${ line }` : line
	);
}

/**
 * Lists the commits since a tag, newest first.
 *
 * @param {string} tag Previous release tag, already checked.
 * @return {{sha: string, subject: string}[]} Commits in `tag..HEAD`.
 */
export function listCommits( tag ) {
	const log = execFileSync(
		'git',
		[ 'log', '--format=%H%x1f%s%x1e', `${ tag }..HEAD`, '--' ],
		{ encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'pipe' ] }
	);
	return log
		.split( '\x1e' )
		.map( ( c ) => c.trim() )
		.filter( Boolean )
		.map( ( c ) => {
			const [ sha, subject = '' ] = c.split( '\x1f' );
			return { sha, subject };
		} );
}

const encode = ( t ) =>
	t.replace( /&/g, '&amp;' ).replace( /</g, '&lt;' ).replace( />/g, '&gt;' );

/**
 * The plain title of a feat, fix or perf PR as a readme note: capitalised,
 * links turned into their text, `<>&` encoded. Like the Plume AI readme's
 * fallback, it is nothing for an internal scope.
 *
 * @param {?{type: string, scope: string, title: string}} parsed Subject parts, see parseSubject().
 * @return {?string} Note text, or null when there is no usable title.
 */
function titleNote( parsed ) {
	if (
		! parsed ||
		! HEADINGS[ parsed.type ] ||
		INTERNAL_SCOPES.has( parsed.scope.toLowerCase() )
	) {
		return null;
	}
	const text = cleanBullet( `* ${ parsed.title }` );
	// The title is reviewed in git, but the Plume Pro page takes no links either.
	return text && ! LINKISH.test( text ) ? encode( text ) : null;
}

/**
 * Collects the notes a release carries for Plume Pro.
 *
 * @param {{sha: string, subject: string}[]} commits  Commits since the last release.
 * @param {Function}                         lookup   `( {sha, subject} ) => ?{number, body}`, see bin/pr-changelog.mjs.
 * @param {Function}                         filesOf  `( prNumber ) => ?string[]`; null when unknown (then Plume AI).
 *                                                    Only called for a PR with no Plan line, and then only for a line
 *                                                    with no tag, or a PR with no line.
 * @param {Function}                         [warn]   Receives a one line message for each problem worth naming.
 * @return {{sections: Object<string,string[]>}} Notes by readme heading (New features, Bug fixes, Performance).
 */
export function collectProNotes( commits, lookup, filesOf, warn = () => {} ) {
	const sections = {};
	const seen = new Set();
	const add = ( heading, note ) => {
		const list = ( sections[ heading ] ||= [] );
		// Two PRs can carry the same line; list it once.
		if ( ! list.includes( note ) ) {
			list.push( note );
		}
	};
	for ( const { sha, subject } of commits ) {
		// The release commit carries no PR, and looking it up only costs a call.
		if ( /^chore\(release\)/.test( subject ) ) {
			continue;
		}
		const pr = lookup( { sha, subject } );
		if ( ! pr || seen.has( pr.number ) ) {
			continue;
		}
		seen.add( pr.number );
		const parsed = parseSubject( subject );
		const heading =
			( parsed && HEADINGS[ parsed.type ] ) || DEFAULT_HEADING;
		const route = routeNotes( {
			body: pr.body,
			side: 'pro',
			filesOf: () => filesOf( pr.number ),
			title: () => titleNote( parsed ),
			label: `#${ pr.number }`,
			warn,
		} );
		if ( route.fromTitle ) {
			warn(
				`#${ pr.number } is for Plume Pro and has no Changelog line, so its PR title is used`
			);
		}
		route.notes.forEach( ( n ) => add( heading, n ) );
	}
	return { sections };
}

/**
 * Builds the plume-pro/readme.txt entry for a release.
 *
 * @param {{sha: string, subject: string}[]} commits Commits since the last release.
 * @param {string}                           version Release version, e.g. "2.5.0".
 * @param {Function}                         lookup  See collectProNotes().
 * @param {Function}                         filesOf See collectProNotes().
 * @param {Function}                         [warn]  See collectProNotes().
 * @return {string} Entry text (starting "= x.y.z ="), or "" when there are no Plume Pro notes.
 */
export function buildProEntry( commits, version, lookup, filesOf, warn ) {
	return renderProEntry(
		version,
		collectProNotes( commits, lookup, filesOf, warn ).sections
	);
}

function main( [ version, tag = '', readmePath = 'plume-pro/readme.txt' ] ) {
	if ( ! version || ! /^\d+\.\d+\.\d+/.test( version ) ) {
		console.error(
			'Usage: node bin/readme-changelog-pro.mjs <version> <previous-tag> [plume-pro/readme.txt]'
		);
		return 1;
	}
	// From here a release must not fail: a problem is a warning, and the readme stays as it is.
	try {
		if ( ! /^v\d+\.\d+\.\d+$/.test( tag ) ) {
			report(
				'warning',
				`readme-changelog-pro: "${ tag.slice( 0, 40 ) }" is not a release tag, so the Plume Pro changelog is left as it is`
			);
			return 0;
		}
		const original = readFileSync( readmePath, 'utf8' );
		// A hand-written or approved entry wins; say so before asking GitHub anything.
		if (
			insertEntry( original, `= ${ version } =`, version ) === original
		) {
			console.log(
				`readme-changelog-pro: ${ readmePath } already has an entry for ${ version }`
			);
			return 0;
		}
		const repo = repoFromEnv();
		const warn = ( m ) =>
			report( 'warning', `readme-changelog-pro: ${ m }` );
		const entry = buildProEntry(
			listCommits( tag ),
			version,
			createPrLookup( { repo } ),
			safeFiles( createPrFiles( { repo } ), warn ),
			warn
		);
		if ( ! entry ) {
			report(
				'warning',
				`readme-changelog-pro: no Plume Pro notes for ${ version }, ${ readmePath } unchanged. If this release changes Plume Pro, set a Plan or a Changelog (pro) line on its pull requests.`
			);
			return 0;
		}
		writeFileSync( readmePath, insertEntry( original, entry, version ) );
		console.log(
			`readme-changelog-pro: updated ${ readmePath } for ${ version }`
		);
		return 0;
	} catch ( e ) {
		report(
			'warning',
			`readme-changelog-pro: could not write the Plume Pro changelog (${ e.message }); ${ readmePath } is unchanged`
		);
		return 0;
	}
}

if ( process.argv[ 1 ] === fileURLToPath( import.meta.url ) ) {
	process.exitCode = main( process.argv.slice( 2 ) );
}
