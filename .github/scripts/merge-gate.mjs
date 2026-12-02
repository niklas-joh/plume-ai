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
 *   - the required CI checks on the head commit are green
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

async function ciStatus( repo, sha ) {
	const runs = await paged( `/repos/${ repo }/commits/${ sha }/check-runs` );
	const out = {};
	for ( const name of REQUIRED_CHECKS ) {
		// Latest run per name wins (re-runs replace earlier attempts).
		const latest = runs
			.filter( ( r ) => r.name === name )
			.sort( ( x, y ) =>
				( y.started_at || '' ).localeCompare( x.started_at || '' )
			)[ 0 ];
		if ( ! latest ) {
			out[ name ] = 'missing';
		} else if ( latest.status !== 'completed' ) {
			out[ name ] = 'pending';
		} else {
			out[ name ] = [ 'success', 'skipped', 'neutral' ].includes(
				latest.conclusion
			)
				? 'success'
				: 'failure';
		}
	}
	return out;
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
	const verdict = evaluate( {
		draft: pr.draft,
		author: pr.user.login,
		labels: pr.labels.map( ( l ) => l.name ),
		files,
		review: await reviewOutcome( repo, number ),
		blocking: await blockingIssues( repo, number ),
		ci: await ciStatus( repo, pr.head.sha ),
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
