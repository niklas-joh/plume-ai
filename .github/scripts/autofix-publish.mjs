#!/usr/bin/env node
/* eslint-disable no-console -- CLI script: stdout carries workflow commands (::warning::) and logs. */
/**
 * Publishes what a fix session committed.
 *
 * A fix session runs in a job with a read-only token. It commits locally and hands the
 * commits over as a git bundle. This script runs in a second job, on a fresh runner that
 * never ran the session or any code from the PR, and is the only part that can write.
 * That runner never checks the PR branch out either: commits are applied to the git
 * objects alone, so none of the branch's files are written next to the write tokens.
 * TRUST: run it from a default-branch copy. Everything in the hand-over is untrusted.
 *
 * Subcommands:
 *   apply   Check the commits, apply the allowed ones to the branch and push them.
 *   settle  Close the fixed review issues and record why the others are still open.
 *
 * Zero dependencies (node:* built-ins and the sibling autofix-status.mjs).
 */

import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { pathToFileURL } from 'node:url';
import {
	commitMentionsIssue,
	commitSubject,
	parseSummaryTsv,
	parseUnfixedTsv,
} from './autofix-status.mjs';

export const BOT_NAME = 'claude[bot]';
export const BOT_EMAIL = '41898282+claude[bot]@users.noreply.github.com';
export const MAX_COMMITS = 100;

export const GATE_REASON = 'gate or CI file, owner applies it';
export const CONFLICT_REASON =
	'the fix conflicted with newer commits on the branch';

// The files that make up the gates, or that change what an agent session runs. Mirrors the
// never-edit list in the Review / Auto-fix Contract (.claude/CLAUDE.md) and in the prompts.
export const FORBIDDEN_PATHS = [
	/^\.github\/(workflows|actions|scripts)\//,
	/^\.claude\/(rules|personas|hooks)\//,
	/^\.claude\/settings(\.local)?\.json$/,
	/(^|\/)\.mcp\.json$/,
	// What limits the spend of a real-AI try, which a push runs before anyone reads it.
	/^\.claude\/skills\/plume-verify\/try-site\//,
	/^tests\/FeatureTry\//,
	/^tests\/RealTasks\/SpendGuard\.php$/,
];
// Symlinks and submodules: a fix never needs either.
const FORBIDDEN_MODES = [ '120000', '160000' ];

const BRANCH_RE = /^[A-Za-z0-9._/-]+$/;
const SHA_RE = /^[0-9a-f]{40}$/;

/**
 * Whether the bot may push to this branch at all. The push token can skip branch
 * protection, so the default branch is refused here rather than left to GitHub.
 *
 * @param {string} branch        Branch name.
 * @param {string} defaultBranch The repository's default branch.
 * @return {boolean} True when it is a safe, non-default branch name.
 */
export function isPushableBranch( branch, defaultBranch ) {
	return (
		typeof branch === 'string' &&
		branch.length <= 255 &&
		BRANCH_RE.test( branch ) &&
		! branch.startsWith( '-' ) &&
		! branch.startsWith( '/' ) &&
		! branch.startsWith( 'refs/' ) &&
		! branch.includes( '..' ) &&
		branch !== 'main' &&
		branch !== defaultBranch
	);
}

/**
 * Parses `git diff-tree -r --no-renames -z` output.
 *
 * @param {string} raw NUL separated records.
 * @return {Array<{mode: string, path: string}>} New mode and path per entry.
 */
export function parseDiffTree( raw ) {
	const parts = String( raw ).split( '\0' );
	const out = [];
	for ( let i = 0; i + 1 < parts.length; i += 2 ) {
		const meta = parts[ i ].split( ' ' );
		out.push( { mode: meta[ 1 ], path: parts[ i + 1 ] } );
	}
	return out;
}

/**
 * @param {Array<{mode: string, path: string}>} entries Changed files.
 * @return {boolean} True when any of them is off limits.
 */
export function touchesForbidden( entries ) {
	return entries.some(
		( e ) =>
			FORBIDDEN_MODES.includes( e.mode ) ||
			FORBIDDEN_PATHS.some( ( re ) => re.test( e.path ) )
	);
}

/**
 * @param {string}   dir             Repository.
 * @param {string[]} args            git arguments.
 * @param {Object}   [options]       Extras.
 * @param {string}   [options.input] Text for stdin.
 * @param {Object}   [options.env]   Extra environment variables.
 * @return {{ok: boolean, out: string}} Result.
 */
function git( dir, args, { input, env } = {} ) {
	const r = spawnSync(
		'git',
		[
			'-C',
			dir,
			'-c',
			'core.hooksPath=/dev/null',
			// Rename detection could move an edit onto a file in a gate folder.
			'-c',
			'merge.renames=false',
			'-c',
			'commit.gpgsign=false',
			...args,
		],
		{
			encoding: 'utf8',
			maxBuffer: 64 * 1024 * 1024,
			input,
			env: {
				...process.env,
				...env,
				GIT_COMMITTER_NAME: BOT_NAME,
				GIT_COMMITTER_EMAIL: BOT_EMAIL,
			},
		}
	);
	return { ok: r.status === 0, out: r.stdout ?? '' };
}

/**
 * Moves the detached HEAD to the branch's tip on origin. Its files are not written.
 *
 * @param {string} dir    Repository.
 * @param {string} branch Branch to publish to.
 * @return {boolean} True when HEAD is on the tip.
 */
export function pointAtBranch( dir, branch ) {
	return (
		git( dir, [
			'fetch',
			'--no-tags',
			'--no-recurse-submodules',
			'origin',
			`refs/heads/${ branch }`,
		] ).ok &&
		git( dir, [ 'update-ref', '--no-deref', 'HEAD', 'FETCH_HEAD' ] ).ok
	);
}

/**
 * Replays one commit on top of another without a working tree.
 *
 * @param {string} dir    Repository.
 * @param {string} head   Commit to build on.
 * @param {string} commit Single-parent commit to replay.
 * @return {string} The resulting tree, or an empty string on a conflict.
 */
function replayTree( dir, head, commit ) {
	const r = git( dir, [
		'merge-tree',
		'--write-tree',
		`--merge-base=${ commit }^`,
		head,
		commit,
	] );
	return r.ok ? r.out.split( '\n' )[ 0 ] : '';
}

/**
 * Applies the hand-over commits on top of HEAD, the tip of the target branch. Nothing is
 * checked out: only the detached HEAD moves, to the commit to push.
 *
 * A commit is taken only when it is not already on the branch or behind the reviewed
 * commit, has one parent, is authored by the bot (the CI auto-fix loop guard reads the
 * author) and leaves the gate files alone. Each is judged on the result of applying it.
 *
 * @param {Object} args             Inputs.
 * @param {string} args.repoDir     Repository with HEAD detached where to build.
 * @param {string} args.bundle      Path of the bundle; may not exist (nothing to do).
 * @param {string} args.branch      Branch the bundle holds.
 * @param {string} args.expectedSha Commit the session was started for, from a trusted event.
 * @return {{error: string, published: Array<{sha: string, message: string}>, rejected: Array<{message: string, reason: string}>}} Result.
 */
export function applyHandoff( { repoDir, bundle, branch, expectedSha } ) {
	const result = { error: '', published: [], rejected: [] };
	if ( ! fs.existsSync( bundle ) ) {
		return result;
	}
	const base = git( repoDir, [ 'rev-parse', 'HEAD' ] ).out.trim();
	if (
		! SHA_RE.test( expectedSha ) ||
		! git( repoDir, [ 'merge-base', '--is-ancestor', expectedSha, base ] )
			.ok
	) {
		result.error = 'the branch was rewritten after the session was started';
		return result;
	}
	if (
		! git( repoDir, [
			'fetch',
			'--no-tags',
			'--no-recurse-submodules',
			path.resolve( bundle ),
			`refs/heads/${ branch }`,
		] ).ok
	) {
		result.error = 'the hand-over bundle could not be read';
		return result;
	}
	const list = git( repoDir, [
		'rev-list',
		'--reverse',
		'--topo-order',
		'FETCH_HEAD',
		`^${ base }`,
		`^${ expectedSha }`,
	] );
	const commits = list.out.split( '\n' ).filter( Boolean );
	if ( ! list.ok || commits.length > MAX_COMMITS ) {
		result.error = 'the hand-over holds an unexpected set of commits';
		return result;
	}

	let head = base;
	for ( const commit of commits ) {
		const [
			parents = '',
			author = '',
			email = '',
			date = '',
			message = '',
		] = git( repoDir, [
			'show',
			'--no-patch',
			'--format=%P%x00%an%x00%ae%x00%aI%x00%B',
			commit,
		] ).out.split( '\0' );
		const reject = ( reason ) =>
			result.rejected.push( { message: message.trim(), reason } );

		if ( parents.trim().split( ' ' ).length !== 1 ) {
			reject( 'merge commits are not published' );
			continue;
		}
		if ( author !== BOT_NAME ) {
			reject( 'the commit is not authored by the bot' );
			continue;
		}
		const tree = replayTree( repoDir, head, commit );
		if ( ! tree ) {
			reject( CONFLICT_REASON );
			continue;
		}
		const diff = git( repoDir, [
			'diff-tree',
			'-r',
			'--no-renames',
			'-z',
			head,
			tree,
		] );
		if ( diff.ok && ! diff.out ) {
			reject( 'already addressed on the branch' );
			continue;
		}
		if ( ! diff.ok || touchesForbidden( parseDiffTree( diff.out ) ) ) {
			reject( GATE_REASON );
			continue;
		}
		const made = git(
			repoDir,
			[ 'commit-tree', tree, '-p', head, '-F', '-' ],
			{
				input: message,
				env: {
					GIT_AUTHOR_NAME: author,
					GIT_AUTHOR_EMAIL: email,
					GIT_AUTHOR_DATE: date,
				},
			}
		);
		if ( ! made.ok ) {
			result.error = 'a commit could not be written';
			break;
		}
		head = made.out.trim();
		result.published.push( { sha: head, message: message.trim() } );
	}
	// The report step reads START_SHA..HEAD.
	if (
		result.published.length &&
		! git( repoDir, [ 'update-ref', '--no-deref', 'HEAD', head ] ).ok
	) {
		result.error = 'the result could not be recorded';
		result.published = [];
	}
	return result;
}

/**
 * Decides what happens to each dispatched review issue.
 *
 * @param {Object}                  args           Inputs.
 * @param {number[]}                args.issues    Dispatched issue numbers.
 * @param {Array<{sha: string, message: string}>}     args.published Pushed commits.
 * @param {Array<{message: string, reason: string}>}  args.rejected  Commits not taken.
 * @param {Record<number, string>}  args.summaries Session summaries (untrusted, sanitised).
 * @param {Record<number, string>}  args.unfixed   Session reasons (untrusted, sanitised).
 * @return {{close: Array<{number: number, comment: string}>, comment: Array<{number: number, reason: string}>}} Actions.
 */
export function planSettlement( {
	issues,
	published,
	rejected,
	summaries,
	unfixed,
} ) {
	const plan = { close: [], comment: [] };
	for ( const n of issues ) {
		const commit = published.find( ( c ) =>
			commitMentionsIssue( c.message, n )
		);
		if ( commit ) {
			const summary = summaries[ n ] || commitSubject( commit.message );
			plan.close.push( {
				number: n,
				comment:
					`✅ Fixed in ${ commit.sha.slice( 0, 7 ) }. ${ summary }`.trim(),
			} );
			continue;
		}
		const refused = rejected.find( ( c ) =>
			commitMentionsIssue( c.message, n )
		);
		const reason = refused?.reason ?? unfixed[ n ];
		if ( reason ) {
			plan.comment.push( { number: n, reason } );
		}
	}
	return plan;
}

// ── CLI wrappers (side effects) ─────────────────────────────────────────────

const need = ( name ) => {
	const v = process.env[ name ];
	if ( ! v ) {
		throw new Error( `${ name } is not set` );
	}
	return v;
};

const read = ( file ) =>
	fs.existsSync( file ) ? fs.readFileSync( file, 'utf8' ) : '';

const gh = ( args ) =>
	spawnSync( 'gh', args, {
		encoding: 'utf8',
		maxBuffer: 16 * 1024 * 1024,
	} );

/**
 * When the run is for a PR, the branch must still be that open PR's own head. A branch
 * named fix/issue-N-review is the one case with no PR yet.
 *
 * @param {string} repo   owner/name.
 * @param {string} branch Branch to push.
 */
function checkPullRequest( repo, branch ) {
	const pr = process.env.PR_NUMBER;
	if ( ! pr || /^fix\/issue-[0-9]+-review$/.test( branch ) ) {
		return;
	}
	if ( ! /^[0-9]+$/.test( pr ) ) {
		throw new Error( 'PR_NUMBER must be numeric' );
	}
	const res = gh( [ 'api', `repos/${ repo }/pulls/${ pr }` ] );
	const data = res.status === 0 ? JSON.parse( res.stdout ) : null;
	if (
		data?.state !== 'open' ||
		data.head?.repo?.full_name !== repo ||
		data.head?.ref !== branch
	) {
		throw new Error( `#${ pr } is not an open PR for this branch` );
	}
}

function cmdApply() {
	const repo = need( 'REPO' );
	const branch = need( 'BRANCH' );
	if ( ! isPushableBranch( branch, need( 'DEFAULT_BRANCH' ) ) ) {
		throw new Error( 'refusing to push to this branch' );
	}
	checkPullRequest( repo, branch );
	// A new branch starts from the default branch checkout.
	if ( process.env.NEW_BRANCH !== 'true' && ! pointAtBranch( '.', branch ) ) {
		throw new Error( 'the branch could not be fetched' );
	}
	const result = applyHandoff( {
		repoDir: '.',
		bundle: path.join( need( 'HANDOFF_DIR' ), 'fix.bundle' ),
		branch,
		expectedSha: need( 'EXPECTED_SHA' ),
	} );
	for ( const c of result.rejected ) {
		console.log( `::warning::A commit was not published: ${ c.reason }.` );
	}
	let pushFailed = false;
	if ( result.published.length ) {
		// Never a forced push.
		const push = git( '.', [
			'push',
			`https://x-access-token:${ need( 'PUSH_TOKEN' ) }@github.com/${ repo }.git`,
			`HEAD:refs/heads/${ branch }`,
		] );
		pushFailed = ! push.ok;
	}
	fs.writeFileSync(
		need( 'RESULT_FILE' ),
		JSON.stringify( { ...result, pushFailed } )
	);
	if ( process.env.GITHUB_OUTPUT ) {
		fs.appendFileSync(
			process.env.GITHUB_OUTPUT,
			`pushed=${ ! pushFailed && result.published.length > 0 }\n`
		);
	}
	console.log( `Published ${ result.published.length } commit(s).` );
	if ( result.error || pushFailed ) {
		console.log(
			`::error::${ result.error || 'the push was refused' }. Nothing else was published.`
		);
		process.exitCode = 1;
	}
}

function cmdSettle() {
	const repo = need( 'REPO' );
	const dir = need( 'HANDOFF_DIR' );
	const result = JSON.parse( read( need( 'RESULT_FILE' ) ) || '{}' );
	const plan = planSettlement( {
		issues: JSON.parse( need( 'ISSUES_JSON' ) ),
		published: result.pushFailed ? [] : ( result.published ?? [] ),
		rejected: result.rejected ?? [],
		summaries: parseSummaryTsv(
			read( path.join( dir, 'autofix-summary.tsv' ) )
		),
		unfixed: parseUnfixedTsv(
			read( path.join( dir, 'autofix-unfixed.tsv' ) )
		),
	} );
	// A fix on a new branch closes its issue when that PR merges, not before.
	if ( process.env.CLOSE_FIXED !== 'false' ) {
		for ( const c of plan.close ) {
			const res = gh( [
				'issue',
				'close',
				String( c.number ),
				'--repo',
				repo,
				'--comment',
				c.comment,
			] );
			if ( res.status !== 0 ) {
				console.log( `::warning::Could not close #${ c.number }.` );
			}
		}
	}
	for ( const c of plan.comment ) {
		const res = gh( [
			'issue',
			'comment',
			String( c.number ),
			'--repo',
			repo,
			'--body',
			c.reason,
		] );
		if ( res.status !== 0 ) {
			console.log( `::warning::Could not comment on #${ c.number }.` );
		}
	}
}

if (
	process.argv[ 1 ] &&
	import.meta.url === pathToFileURL( process.argv[ 1 ] ).href
) {
	const commands = { apply: cmdApply, settle: cmdSettle };
	const command = commands[ process.argv[ 2 ] ];
	if ( ! command ) {
		console.log( 'Usage: autofix-publish.mjs <apply|settle>' );
		process.exit( 2 );
	}
	command();
}
