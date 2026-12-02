#!/usr/bin/env node
/* eslint-disable no-console -- CLI script: logs go to the Actions run. */
/**
 * Merge gate: one required commit status (`gate/merge`) per PR head.
 *
 * Applies the tiered autonomy policy (.claude/rules/autonomy-policy.md) as a
 * deterministic check, so low-risk PRs can auto-merge and everything else is
 * held for the owner:
 *
 *   - every PR needs exactly one `risk:t0|t1|t2` label (Dependabot PRs default to t0)
 *   - sensitive paths force T2 (money, auth, data, CI, the agent instructions
 *     and gate rules, and the Worker, which deploys to production on merge)
 *   - T2, `needs-owner` and `agent:blocked` PRs never pass: the owner merges T2
 *   - the Claude review must have completed, and no open `code-review` +
 *     `blocking` issue for the PR may remain
 *   - every check run on the head commit has finished and is green: nothing may
 *     be queued or running, failed or cancelled, and a job that is skipped must
 *     be one that was never expected to run for these files (see EXPECTED_CHECKS)
 *   - on success (T0/T1 only) the gate squash-merges the PR, guarded by the head SHA
 *
 * Zero dependencies (node built-ins + global fetch). TRUST: runs from the
 * default branch via pull_request_target / workflow_run / issues; it never
 * checks out or executes PR code.
 *
 * Usage: node merge-gate.mjs <pr-number>
 * Env:   GITHUB_TOKEN (statuses:write, read PRs/issues/checks), GITHUB_REPOSITORY,
 *        AUTO_MERGE_TOKEN (optional; a PAT so the merge triggers downstream workflows
 *        such as deploy-proxy; merges made with GITHUB_TOKEN do not)
 */

import { pathToFileURL } from 'node:url';

export const CONTEXT = 'gate/merge';
export const REVIEW_CHECK = 'claude-review';
export const OWNER_LABEL = 'needs-owner';
export const BLOCKED_LABEL = 'agent:blocked';
export const TIERS = [ 't0', 't1', 't2' ];

// CI checks (ci.yml, runs on every PR) that must be green before merging.
export const REQUIRED_CHECKS = [
	'Commit convention (PR title)',
	'PHPCS',
	'PHPUnit',
	'JS / CSS Lint',
];

// Check runs the gate never waits for: its own job, the review (judged
// separately by reviewOutcome) and the screenshot review aids.
export const IGNORED_CHECKS = [
	/^Merge gate$/,
	/^claude-review$/,
	/^Screenshots /,
];

// pr-checks.yml (PR Quality Checks) does not start at all when every changed
// file matches its paths-ignore list. Keep in sync with that workflow.
const QUALITY_CHECKS_IGNORED = [
	/\.md$/,
	/^docs\//,
	/^\.github\/ISSUE_TEMPLATE\//,
];

// Jobs of pr-checks.yml with no `if:`. They must have run, and passed, whenever
// the workflow starts.
const QUALITY_CHECKS_ALWAYS = [
	/^Detect file changes$/,
	/^Security . Dependency Audit$/,
	/^Semgrep . Security Scan$/,
	/^WP Plugin Check$/,
	/^Lighthouse . Performance Budget$/,
];

// Jobs that pr-checks.yml skips unless some path filter matches. When a changed
// file matches `when`, the job must have run and passed: a skip would be a
// workflow bug and holds the PR instead of letting it through. Each `when` must
// stay a SUBSET of the real filter in pr-checks.yml (a wider one would make the
// gate wait for a job that never runs and deadlock). Jobs that may legitimately
// skip (Real Integration skips on every push after the first) are not listed;
// they still fail the gate if they fail or are still running.
export const EXPECTED_CHECKS = [
	{
		when: /\.php$|^composer\.(json|lock)$/,
		jobs: [
			/^PHPStan /,
			/^PHP Compat /,
			/^PHP Integration Tests \(/,
			/^WordPress\.org zip guard$/,
		],
	},
	{ when: /^src\//, jobs: [ /^E2E /, /^WordPress\.org zip guard$/ ] },
	{ when: /^plume-proxy\//, jobs: [ /^Vitest / ] },
	{
		when: /^\.github\/scripts\/(autofix-status|merge-gate)/,
		jobs: [ /^Auto-fix status script / ],
	},
];

// Paths that make a change T2 regardless of its label.
export const SENSITIVE = [
	{
		re: /^plume-proxy\/(src\/|wrangler\.toml$|package(-lock)?\.json$)/,
		why: 'Worker deploys to production on merge',
	},
	{
		re: /^includes\/(Payments|Tiers|Proxy|DB)\//,
		why: 'payments, tiers, proxy client or database',
	},
	{
		re: /^\.github\/(workflows|actions|scripts)\//,
		why: 'CI and its permissions',
	},
	{
		re: /(^|\/)Licensing\/|freemius/i,
		why: 'licensing / payment provider',
	},
	{
		// These files decide who approves what, so a change to them must reach
		// the owner. Embedded copies under agents/ and commands/ stay T0/T1.
		re: /^CLAUDE\.md$|^\.claude\/(CLAUDE\.md|settings\.json|(rules|personas)\/.+)$/,
		why: 'agent instructions and gate rules',
	},
	{ re: /^plume-pro\//, why: 'paid Pro add-on' },
	{ re: /^uninstall\.php$/, why: 'deletes user data' },
	{
		re: /^\.releaserc\.json$|^bin\/(build-wporg|stamp-since-tags)\.sh$/,
		why: 'release pipeline',
	},
];

// Files the Claude review skips (mirrors its paths-ignore).
const REVIEW_IGNORED =
	/(^|\/)(package-lock\.json|composer\.lock|yarn\.lock)$|\.lock$/;

/**
 * Judges every check run on the head commit, not just REQUIRED_CHECKS.
 * Returns null when all is well, or { state, description } for the first problem.
 *
 * @param {string[]} files   changed paths
 * @param {Object<string,string>} checks  name → success | skipped | failure | pending
 * @return {?{state: string, description: string}} Problem, or null.
 */
export function allChecksVerdict( files, checks ) {
	const names = Object.keys( checks ).filter(
		( n ) => ! IGNORED_CHECKS.some( ( re ) => re.test( n ) )
	);
	const failed = names.filter( ( n ) => checks[ n ] === 'failure' );
	if ( failed.length ) {
		return {
			state: 'failure',
			description: `Check failed or cancelled: ${ failed.join( ', ' ) }`,
		};
	}

	// What must have run. Quality checks start unless every file is docs-only.
	const expected = [];
	const docsOnly =
		files.length > 0 &&
		files.every( ( f ) =>
			QUALITY_CHECKS_IGNORED.some( ( re ) => re.test( f ) )
		);
	if ( ! docsOnly ) {
		expected.push( ...QUALITY_CHECKS_ALWAYS );
	}
	for ( const group of EXPECTED_CHECKS ) {
		if ( files.some( ( f ) => group.when.test( f ) ) ) {
			expected.push( ...group.jobs );
		}
	}
	const skipped = [];
	const missing = [];
	for ( const re of expected ) {
		const runs = names.filter( ( n ) => re.test( n ) );
		if ( ! runs.length ) {
			missing.push( String( re.source ) );
		} else if ( runs.every( ( n ) => checks[ n ] === 'skipped' ) ) {
			skipped.push( runs[ 0 ] );
		}
	}
	if ( skipped.length ) {
		return {
			state: 'failure',
			description: `Skipped but should have run: ${ skipped.join( ', ' ) }`,
		};
	}

	const running = names.filter( ( n ) => checks[ n ] === 'pending' );
	if ( running.length ) {
		return {
			state: 'pending',
			description: `Waiting for checks to finish: ${ running.join( ', ' ) }`,
		};
	}
	if ( missing.length ) {
		return {
			state: 'pending',
			description: `Waiting for checks to start: ${ missing.length } not seen yet`,
		};
	}
	return null;
}

/**
 * Pure decision. Returns { state, description, tier, autoMerge }.
 * state is a commit-status state: success | failure | pending.
 *
 * @param {Object} pr
 * @param {boolean} pr.draft
 * @param {string}  pr.author      login of the PR author
 * @param {string[]} pr.labels
 * @param {string[]} pr.files      changed paths
 * @param {'success'|'failure'|'missing'} pr.review  outcome of the Claude review on any PR commit
 * @param {number[]} pr.blocking   open code-review + blocking issues for this PR
 * @param {Object<string,string>} pr.ci  REQUIRED_CHECKS name → success | failure | pending | missing
 * @param {Object<string,string>} [pr.checks]  every other check run name → success | skipped | failure | pending
 * @return {{state: string, description: string, tier: ?string, autoMerge: boolean}} Gate verdict.
 */
export function evaluate( pr ) {
	const labels = new Set( pr.labels );
	const tierLabels = TIERS.filter( ( t ) => labels.has( `risk:${ t }` ) );
	let tier = tierLabels.length === 1 ? tierLabels[ 0 ] : null;
	if (
		! tier &&
		tierLabels.length === 0 &&
		pr.author === 'dependabot[bot]'
	) {
		tier = 't0';
	}
	const res = ( state, description, autoMerge = false ) => ( {
		state,
		description: description.slice( 0, 140 ),
		tier,
		autoMerge,
	} );

	if ( pr.draft ) {
		return res(
			'pending',
			'Draft: the gate runs when the PR is ready for review'
		);
	}
	if ( tierLabels.length > 1 ) {
		return res(
			'failure',
			'More than one risk:t* label; keep exactly one'
		);
	}
	if ( ! tier ) {
		return res(
			'failure',
			'Add exactly one risk:t0, risk:t1 or risk:t2 label'
		);
	}

	const hits = pr.files.flatMap( ( f ) =>
		SENSITIVE.filter( ( s ) => s.re.test( f ) ).map( ( s ) => ( {
			f,
			why: s.why,
		} ) )
	);
	if ( hits.length && tier !== 't2' ) {
		return res(
			'failure',
			`T2 required: ${ hits[ 0 ].f } (${ hits[ 0 ].why })`
		);
	}
	if ( labels.has( BLOCKED_LABEL ) ) {
		return res( 'failure', `Held: ${ BLOCKED_LABEL }` );
	}
	if ( tier === 't2' || labels.has( OWNER_LABEL ) ) {
		return res(
			'failure',
			'Held for the owner (T2 / needs-owner): owner reviews and merges'
		);
	}

	const reviewNeeded = pr.files.some( ( f ) => ! REVIEW_IGNORED.test( f ) );
	if ( reviewNeeded && pr.review === 'missing' ) {
		return res( 'pending', 'Waiting for the Claude review to complete' );
	}
	if ( reviewNeeded && pr.review === 'failure' ) {
		return res(
			'failure',
			'Claude review did not complete (e.g. usage limit); re-run it'
		);
	}
	const ci = pr.ci || {};
	const ciFailed = REQUIRED_CHECKS.filter( ( c ) => ci[ c ] === 'failure' );
	if ( ciFailed.length ) {
		return res( 'failure', `CI failed: ${ ciFailed.join( ', ' ) }` );
	}
	const ciWaiting = REQUIRED_CHECKS.filter( ( c ) => ci[ c ] !== 'success' );
	if ( ciWaiting.length ) {
		return res( 'pending', `Waiting for CI: ${ ciWaiting.join( ', ' ) }` );
	}
	const all = allChecksVerdict( pr.files, pr.checks || {} );
	if ( all ) {
		return res( all.state, all.description );
	}
	if ( pr.blocking.length ) {
		const list = pr.blocking.map( ( n ) => `#${ n }` ).join( ', ' );
		return res( 'failure', `Blocking review issue(s) open: ${ list }` );
	}
	return res( 'success', `Passed (${ tier.toUpperCase() }); merging`, true );
}

// ── GitHub I/O ─────────────────────────────────────────────────────────────

async function gh(
	path,
	{ method = 'GET', body, token = process.env.GITHUB_TOKEN } = {}
) {
	const url = path.startsWith( 'https://' )
		? path
		: `https://api.github.com${ path }`;
	const r = await fetch( url, {
		method,
		headers: {
			Authorization: `Bearer ${ token }`,
			Accept: 'application/vnd.github+json',
			'X-GitHub-Api-Version': '2022-11-28',
			...( body ? { 'Content-Type': 'application/json' } : {} ),
		},
		body: body ? JSON.stringify( body ) : undefined,
	} );
	if ( ! r.ok ) {
		throw new Error(
			`${ method } ${ path } → ${ r.status } ${ await r.text() }`
		);
	}
	return r.status === 204 ? null : r.json();
}

async function paged( path ) {
	const out = [];
	for ( let page = 1; page <= 10; page++ ) {
		const sep = path.includes( '?' ) ? '&' : '?';
		const batch = await gh(
			`${ path }${ sep }per_page=100&page=${ page }`
		);
		const items = Array.isArray( batch ) ? batch : batch.check_runs || [];
		out.push( ...items );
		if ( items.length < 100 ) {
			break;
		}
	}
	return out;
}

async function reviewOutcome( repo, number ) {
	const commits = await paged( `/repos/${ repo }/pulls/${ number }/commits` );
	let seen = 'missing';
	for ( const c of commits.reverse() ) {
		const runs = await paged(
			`/repos/${ repo }/commits/${ c.sha }/check-runs?check_name=${ REVIEW_CHECK }`
		);
		if (
			runs.some(
				( r ) => r.status === 'completed' && r.conclusion === 'success'
			)
		) {
			return 'success';
		}
		if ( runs.some( ( r ) => r.status === 'completed' ) ) {
			seen = 'failure';
		}
	}
	return seen;
}

async function blockingIssues( repo, number ) {
	const issues = await paged(
		`/repos/${ repo }/issues?state=open&labels=code-review,blocking`
	);
	const marker = new RegExp( `review of PR #${ number }\\b` );
	return issues
		.filter( ( i ) => ! i.pull_request && marker.test( i.body || '' ) )
		.map( ( i ) => i.number );
}

const BAD_CONCLUSIONS = [
	'failure',
	'cancelled',
	'timed_out',
	'action_required',
	'stale',
	'startup_failure',
];

/**
 *
 * @param run
 */
/**
 * Reduces a check run to success | skipped | failure | pending.
 * GitHub can leave `status: in_progress` on a run that already has a
 * conclusion (seen on #1242), so a conclusion means the run is finished.
 *
 * @param {Object} run
 * @param {string} run.status      queued | in_progress | completed
 * @param {?string} run.conclusion success, failure, cancelled, skipped and so on
 * @return {string} The reduced state.
 */
export function stateOf( run ) {
	if ( run.status !== 'completed' && ! run.conclusion ) {
		return 'pending';
	}
	if ( run.conclusion === 'success' ) {
		return 'success';
	}
	return BAD_CONCLUSIONS.includes( run.conclusion ) ? 'failure' : 'skipped';
}

// One pass over the head commit's check runs. `ci` covers REQUIRED_CHECKS (a
// skip counts as a pass there, as before); `checks` covers every run by name.
async function ciStatus( repo, sha ) {
	const runs = await paged( `/repos/${ repo }/commits/${ sha }/check-runs` );
	// Latest run per name wins (re-runs replace earlier attempts; a run that
	// has not started yet counts as the newest).
	const latest = new Map();
	for ( const r of runs ) {
		const prev = latest.get( r.name );
		const key = r.started_at || '9999';
		if ( ! prev || key > ( prev.started_at || '9999' ) ) {
			latest.set( r.name, r );
		}
	}
	const checks = {};
	for ( const [ name, run ] of latest ) {
		checks[ name ] = stateOf( run );
	}
	const ci = {};
	for ( const name of REQUIRED_CHECKS ) {
		const st = checks[ name ];
		ci[ name ] = st === 'skipped' ? 'success' : st || 'missing';
	}
	return { ci, checks };
}

// Squash-merge with a SHA guard: if anything was pushed after the gate
// evaluated, GitHub refuses (409) and the next run re-evaluates.
async function mergePr( repo, pr ) {
	const token = process.env.AUTO_MERGE_TOKEN || process.env.GITHUB_TOKEN;
	try {
		await gh( `/repos/${ repo }/pulls/${ pr.number }/merge`, {
			method: 'PUT',
			token,
			body: {
				merge_method: 'squash',
				sha: pr.head.sha,
				commit_title: `${ pr.title } (#${ pr.number })`,
			},
		} );
		console.log( `Merged #${ pr.number } (squash).` );
	} catch ( e ) {
		console.log( `::warning::Not merged yet: ${ e.message }` );
	}
}

async function main() {
	const repo = process.env.GITHUB_REPOSITORY;
	const number = Number( process.argv[ 2 ] );
	if ( ! repo || ! number ) {
		throw new Error(
			'usage: merge-gate.mjs <pr-number> (GITHUB_REPOSITORY must be set)'
		);
	}
	const pr = await gh( `/repos/${ repo }/pulls/${ number }` );
	if ( pr.state !== 'open' ) {
		console.log( `PR #${ number } is ${ pr.state }; nothing to do.` );
		return;
	}
	const files = (
		await paged( `/repos/${ repo }/pulls/${ number }/files` )
	).map( ( f ) => f.filename );
	const { ci, checks } = await ciStatus( repo, pr.head.sha );
	const verdict = evaluate( {
		draft: pr.draft,
		author: pr.user.login,
		labels: pr.labels.map( ( l ) => l.name ),
		files,
		review: await reviewOutcome( repo, number ),
		blocking: await blockingIssues( repo, number ),
		ci,
		checks,
	} );
	console.log(
		`PR #${ number } @ ${ pr.head.sha.slice( 0, 7 ) }: ${ verdict.state } — ${ verdict.description }`
	);

	// Skip if the latest gate status on this commit already says the same thing,
	// so re-checks triggered by other PRs' workflows don't repost it.
	const current = (
		await gh(
			`/repos/${ repo }/commits/${ pr.head.sha }/status?per_page=100`
		)
	).statuses.find( ( st ) => st.context === CONTEXT );
	// Dedup on state+description only; target_url is intentionally not compared
	// so stale run links don't trigger a repost on every unrelated re-check.
	const unchanged =
		current &&
		current.state === verdict.state &&
		current.description === verdict.description;
	if ( ! unchanged ) {
		await gh( `/repos/${ repo }/statuses/${ pr.head.sha }`, {
			method: 'POST',
			body: {
				state: verdict.state,
				context: CONTEXT,
				description: verdict.description,
				target_url: `${ process.env.GITHUB_SERVER_URL || 'https://github.com' }/${ repo }/actions/runs/${ process.env.GITHUB_RUN_ID || '' }`,
			},
		} );
	}
	if ( verdict.autoMerge ) {
		await mergePr( repo, pr );
	}
}

if ( import.meta.url === pathToFileURL( process.argv[ 1 ] ).href ) {
	main().catch( ( e ) => {
		console.log( `::error::${ e.message }` );
		process.exit( 1 );
	} );
}
