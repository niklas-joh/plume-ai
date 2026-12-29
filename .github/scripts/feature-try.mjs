/**
 * Decides whether the Feature try workflow may ask the real AI on this pull request.
 *
 * One try per pull request. The record is the Actions API, so re-runs and cancelled runs count,
 * and a run counts only when its asking step started. Anything that cannot be read throws,
 * which fails the job before a penny is spent.
 */
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import { pathToFileURL } from 'node:url';

export const WORKFLOW = 'feature-try.yml';
export const JOB = 'Feature try (real AI)';
export const ASK_STEP = 'Ask the real AI';
// The second run is there for a try that did not pass the first time.
export const MAX_ATTEMPTS = 2;

// Scenarios that need another site than the usual one, as `site.sh start` options. A scenario
// with a `--budget` has its own limit for the spend guard; every other keeps the usual one.
export const SITES = {
	'tests/FeatureTry/elementor-change.js': [ '--elementor' ],
	'tests/FeatureTry/site-setup.js': [
		'--pro',
		'--empty',
		'--theme',
		'twentytwentyfive',
		'--budget',
		'125000',
	],
	'tests/FeatureTry/site-words.js': [
		'--pro',
		'--site',
		'--theme',
		'twentytwentyfive',
		'--budget',
		'125000',
	],
	'tests/FeatureTry/site-new-look.js': [
		'--pro',
		'--site',
		'--theme',
		'twentytwentyfive',
		'--budget',
		'125000',
	],
};

/**
 * How to start the site for these scenarios.
 *
 * @param {string[]} files Scenario paths.
 * @return {string[]} Options for `site.sh start`, none for the usual site.
 */
export function siteOptions( files ) {
	const special = files.filter( ( file ) => Object.hasOwn( SITES, file ) );
	if ( ! special.length ) {
		return [];
	}
	// One run has one site and one limit, which the others were not written for.
	if ( files.length > 1 ) {
		throw new Error(
			`${ special[ 0 ] } has a site of its own, so no other scenario can be tried with it.`
		);
	}
	return SITES[ special[ 0 ] ];
}

/**
 * The scenarios this pull request adds or changes.
 *
 * @param {Array<{filename: string, status: string}>} files The pull request's files.
 * @return {string[]} Scenario paths.
 */
export function scenarios( files ) {
	const touched = files
		.filter( ( f ) => f.status !== 'removed' )
		.map( ( f ) => f.filename )
		.filter( ( f ) => /^tests\/FeatureTry\/.*\.js$/.test( f ) );
	const odd = touched.filter(
		( f ) => ! /^tests\/FeatureTry\/[A-Za-z0-9_-]+\.js$/.test( f )
	);
	if ( odd.length ) {
		throw new Error(
			'A scenario sits directly in tests/FeatureTry/ and its name holds only letters, digits, - and _.'
		);
	}
	return touched;
}

/**
 * What earlier attempts allow.
 *
 * @param {Array<Object>} jobs    Jobs of earlier runs for this pull request, every attempt.
 * @param {Object}        current The running job, which is not an earlier attempt.
 * @param {number}        current.runId   Run id.
 * @param {number}        current.attempt Run attempt.
 * @return {'run'|'done'|'spent'} Ask the AI, pass without asking, or fail without asking.
 */
export function decide( jobs, { runId, attempt } ) {
	const asked = jobs.filter(
		( job ) =>
			job.name === JOB &&
			! ( job.run_id === runId && job.run_attempt === attempt ) &&
			( job.steps ?? [] ).some(
				( step ) =>
					step.name === ASK_STEP &&
					step.status !== 'queued' &&
					step.status !== 'pending' &&
					step.conclusion !== 'skipped'
			)
	);
	// Passed means the whole attempt, the key check included.
	if ( asked.some( ( job ) => job.conclusion === 'success' ) ) {
		return 'done';
	}
	return asked.length >= MAX_ATTEMPTS ? 'spent' : 'run';
}

/**
 * Read every page of a GitHub list.
 *
 * @param {string}   path API path, with or without a query.
 * @param {Function} pick Takes one page, returns its items.
 * @return {Array} All items.
 */
function all( path, pick ) {
	const items = [];
	for ( let page = 1; ; page++ ) {
		const glue = path.includes( '?' ) ? '&' : '?';
		const batch = pick(
			JSON.parse(
				execFileSync(
					'gh',
					[ 'api', `${ path }${ glue }per_page=100&page=${ page }` ],
					{ encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 }
				)
			)
		);
		items.push( ...batch );
		if ( batch.length < 100 ) {
			return items;
		}
	}
}

function main() {
	const {
		REPO,
		PR_NUMBER,
		PR_CREATED,
		HEAD_BRANCH,
		GITHUB_RUN_ID,
		GITHUB_RUN_ATTEMPT,
		GITHUB_OUTPUT,
	} = process.env;

	const files = scenarios(
		all( `repos/${ REPO }/pulls/${ PR_NUMBER }/files`, ( page ) => page )
	);
	let verdict = 'none';
	if ( files.length ) {
		// A branch name can be used again by a later pull request, so only runs since this one opened.
		const runs = all(
			`repos/${ REPO }/actions/workflows/${ WORKFLOW }/runs?event=pull_request&branch=${ encodeURIComponent(
				HEAD_BRANCH
			) }`,
			( page ) => page.workflow_runs
		).filter( ( run ) => run.created_at >= PR_CREATED );
		const jobs = runs.flatMap( ( run ) =>
			all(
				`repos/${ REPO }/actions/runs/${ run.id }/jobs?filter=all`,
				( page ) => page.jobs
			)
		);
		verdict = decide( jobs, {
			runId: Number( GITHUB_RUN_ID ),
			attempt: Number( GITHUB_RUN_ATTEMPT ),
		} );
	}

	// Refused before anything is built or spent.
	const site = siteOptions( files ).join( ' ' );

	const say = {
		none: 'No scenario was added or changed, so the AI is not asked.',
		done: 'This pull request has had its real AI try, so the AI is not asked again.',
		spent: `This pull request has asked the AI ${ MAX_ATTEMPTS } times without passing. Nothing more is spent; a person decides what happens next.`,
		run: `Asking the real AI for: ${ files.join( ', ' ) }`,
	}[ verdict ];
	process.stdout.write( `${ say }\n` );
	fs.appendFileSync(
		GITHUB_OUTPUT,
		`run=${ verdict === 'run' }\nfiles=${ files.join(
			' '
		) }\nsite=${ site }\n`
	);
	if ( verdict === 'spent' ) {
		process.exit( 1 );
	}
}

if ( import.meta.url === pathToFileURL( process.argv[ 1 ] ?? '' ).href ) {
	main();
}
