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
 *   - sensitive paths force T2 (money, auth, data, CI, and the agent instructions
 *     and gate rules). Worker and proxy code is judged by impact, not path. A
 *     renamed file is judged by its old and new names, and a PR whose files cannot
 *     all be listed is T2
 *   - `needs-owner` and `agent:blocked` PRs never pass, nor do paths marked
 *     `owner`. Another T2 PR passes only with `claude-cleared`
 *   - the Claude review must have completed, and no open `code-review` +
 *     `blocking` issue for the PR may remain
 *   - every check run on the head commit has finished and is green: nothing may
 *     be queued or running, failed or cancelled, and a job that is skipped must
 *     be one that was never expected to run for these files (see EXPECTED_CHECKS)
 *   - a PR that has waited more than TIMEOUT_MINUTES on a check gets a failing
 *     `gate/merge` that names the check; a push or a re-run restarts the clock
 *   - on success (T0/T1 only) the gate squash-merges the PR, guarded by the head SHA
 *
 * Zero dependencies (node built-ins + global fetch). TRUST: runs from the
 * default branch via pull_request_target / workflow_run / issues; it never
 * checks out or executes PR code.
 *
 * Usage: node merge-gate.mjs <pr-number> [--scheduled]
 *        --scheduled: the cron pass; skips draft, held (risk:t2 unless cleared, needs-owner,
 *        agent:blocked), stale (14 days) and already timed-out PRs
 * Env:   GITHUB_TOKEN (statuses:write, read PRs/issues/checks), GITHUB_REPOSITORY,
 *        AUTO_MERGE_TOKEN (optional; a PAT so the merge triggers downstream workflows
 *        such as deploy-proxy; merges made with GITHUB_TOKEN do not)
 */

import { pathToFileURL } from 'node:url';

export const CONTEXT = 'gate/merge';
export const REVIEW_CHECK = 'claude-review';
export const OWNER_LABEL = 'needs-owner';
export const BLOCKED_LABEL = 'agent:blocked';
// A T2 PR passes only with this label: Claude's approval gate cleared it (autonomy
// policy, section 3). It never unlocks a path marked `owner`, or `needs-owner`.
export const CLEARED_LABEL = 'claude-cleared';
export const TIERS = [ 't0', 't1', 't2' ];

// While a release summary PR (release-summary.yml) waits for the owner, PRs that
// would change the release notes are held, so the summary cannot go stale. The
// hold continues after he merges it, for as long as readme.txt or plume-pro/readme.txt
// on main still has the `= NEXT_VERSION =` heading, which the release renames. Remove
// the label from the PR, or close it, to lift the first part; run the release to lift
// the second.
export const RELEASE_HOLD_LABEL = 'release-pending';

/**
 * Whether a PR title is a commit type that ships in a release (feat, fix, perf
 * or a breaking change), which is what the release summary describes.
 *
 * @param {string} title PR title, which becomes the squash commit subject.
 * @return {boolean} True when merging it would change the release notes.
 */
export function shipsInRelease( title ) {
	return /^(?:(?:feat|fix|perf)(?:\([^)]*\))?!?|\w+(?:\([^)]*\))?!):/i.test(
		title
	);
}

// Checks that run on every PR (three from ci.yml, the title lint from pr-title.yml)
// and must be green before merging.
export const REQUIRED_CHECKS = [
	'Commit convention (PR title)',
	'PHPCS',
	'PHPUnit',
	'JS / CSS Lint',
];

// Check runs the gate never waits for: its own job, the review's two jobs (judged
// separately by reviewOutcome, on claude-review) and the screenshot review aids.
export const IGNORED_CHECKS = [
	/^Merge gate$/,
	/^claude-review$/,
	/^review-session$/,
	/^Screenshots /,
];

// How long the gate waits on a PR before it reports a timeout. Observed times:
// the slowest check (E2E) takes about 6 minutes and a whole PR Quality Checks run
// about 6.5 minutes at most. The longest job limits in the workflows are 45
// minutes (E2E) after a 5 minute change-detection job, so any check still not
// done after 60 minutes has either hit its own limit or never started, and
// waiting longer would not help. The clock restarts on a push or a re-run
// (see waitingSince in main).
export const TIMEOUT_MINUTES = 60;
export const TIMED_OUT = 'Timed out';

// The scheduled re-check leaves these PRs alone: a held PR cannot merge until
// someone acts, a stale one has no one waiting on it, and either wakes the gate
// by itself through a label, push or workflow event.
export const SCHEDULE_SKIP_LABELS = [
	'risk:t2',
	'needs-owner',
	'agent:blocked',
];
export const SCHEDULE_MAX_AGE_DAYS = 14;

// pr-checks.yml (PR Quality Checks) does not start at all when every changed
// file matches its paths-ignore list. Keep in sync with that workflow.
const QUALITY_CHECKS_IGNORED = [
	/\.md$/,
	/^docs\//,
	/^\.github\/ISSUE_TEMPLATE\//,
];

// Jobs of pr-checks.yml that run on every PR that is ready for review. Lighthouse
// skips while the PR is a draft (the gate never merges a draft), so the run made
// when it is marked ready must have run and passed it. Plugin Check runs on drafts too.
const QUALITY_CHECKS_ALWAYS = [
	/^Detect file changes$/,
	/^Security . Dependency Audit$/,
	/^Semgrep . Security Scan$/,
	/^WP Plugin Check$/,
	/^Lighthouse . Performance Budget$/,
];

// Jobs that pr-checks.yml skips unless some path filter matches. When a changed
// file matches `when`, the job must have run and passed: a skip would be a
// workflow bug and holds the PR instead of letting it through. Every job here
// must come from a workflow that starts for the files named: pr-checks.yml does
// not start for a docs-only change.
// Each `when` must stay a SUBSET of the real filter in pr-checks.yml (a wider one
// would make the gate wait for a job that never runs and deadlock). Jobs that may
// legitimately skip (Real Integration skips on a push once the PR has a passing
// run) are not listed; they still fail the gate if they fail or are still running.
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
	// The e2e filter in pr-checks.yml also covers these, and a draft run skips E2E.
	{ when: /^(includes|tests\/E2E)\//, jobs: [ /^E2E / ] },
	{ when: /^plume-proxy\//, jobs: [ /^Vitest / ] },
	// compat.yml, which also skips on a draft.
	{
		when: /^(includes|src|assets|tests\/Compat)\/|^(plume|uninstall)\.php$/,
		jobs: [ /^Theme compatibility$/, /^Plugin compatibility$/ ],
	},
	{
		when: /^\.github\/scripts\/(autofix-|review-publish|workflow-limits|merge-gate|feature-try)/,
		jobs: [ /^Auto-fix status script / ],
	},
	// feature-try.yml, the one real AI try of a feature. It can end after the
	// rest, so the gate waits for it to appear.
	{
		when: /^tests\/FeatureTry\/[^/]+\.js$/,
		jobs: [ /^Feature try / ],
	},
];

// Some files change too often to hold whole. Their entries hold a change only
// when an added or removed line matches. This catches an edit to the named
// lines, not one next to them, so the security review still matters.
const ACCESS_LINES =
	/authenticate\w*Request\b|\bisDevSite\b|devOnly|DEV_ENDPOINTS_ENABLED|[Bb]locked|_LIMITER\b|\ballowed\(|\brefuseRequest\b|\badmit\w*\(|\bsettleCharge\(|\bcharged?\w*Credits\b|getCreditLimit|CREDIT_LIMITS|BACKGROUND_[A-Z_]*(CREDITS|LIMIT|PER_MONTH)|\bcounterFor\b|auth\.(tier|site_token)\s*[!=]==|instanceof Response|\bauthenticated\b|refusal\(\s*(401|403|429)|\b429\b|\b(answer|gate|held)\.(ok|reached)\b|\.(reserve|charge|release|jobSettle)\(|\bverifyHmac\b|\bputSiteRecord\b|\btier\s*[!=]==|[A-Z]_LIMIT\b/;
// A provider's address, a model name, a provider being built or the list of them.
const PROVIDER_LINES =
	/https?:\/\/[a-z0-9.-]*(api|openai|anthropic|googleapis)|['"`](claude|gpt|gemini)-[a-z0-9]|\bnew \w+Provider\(|\b(NATIVE_PROVIDERS|MANAGED_PROVIDER)\s*(=[^=]|:)|@cf\/|(PICTURE|CUTOUT|BACKGROUND)_MODEL\s*=|\bAI\.run\(|\bCLAUDE_(HAIKU|SONNET|OPUS)\w*\s*=|\[\s*CLAUDE_|plume_default_provider|PROXY_CAPABLE|return '(claude|openai|gemini|ollama)'|set_default_provider|update_option\(\s*self::OPTION/;

// How a licence or plan is fetched and trusted: the request, the keys, the
// signature, and the answer that unlocks Pro.
const LICENCE_LINES =
	/wp_(safe_)?remote_|https?:\/\/[^'"\s]*(freemius|plume|workers\.dev)|fs_dynamic_init|public_key|secret_key|can_use_premium_code|\bis_(paying|premium|trial|registered)\b|get_(license|site|install)\w*\(|hash_(hmac|equals)|sodium_|openssl_|\bverify\w*\(|set_transient|update_option|public_key|product_id|secret_key|set_site_tier|\['tier'\]|link_licence|license_id|has_any_active_valid_license|is_premium_only|has_paid_plans|get_proxy_url|sync_tier/i;
// How a user's own API key is stored and read.
const KEY_LINES =
	/api_key|crypt|sodium_|openssl_|AUTH_KEY|wp_salt|(get|update|delete)_option/i;

// A changed line that is only a comment. Code after a closed comment counts.
const COMMENT_LINE = /^[+-]\s*(\/\/.*|(\/\*|\* )((?!\*\/).)*(\*\/\s*)?)$/;

/**
 * Whether an entry of SENSITIVE holds a changed file. Fails closed: with no
 * row, no patch, or a file that was added, removed or renamed, it does.
 *
 * @param {Object} entry an entry whose `re` matched the path
 * @param {Object} [row] the file's row from the API
 * @return {boolean} True when the entry applies.
 */
function applies( entry, row ) {
	if ( ! entry.lines && ! entry.addedOrRemoved ) {
		return true;
	}
	if ( ! row || row.status !== 'modified' ) {
		return true;
	}
	if ( entry.addedOrRemoved ) {
		return false;
	}
	if ( typeof row.patch !== 'string' ) {
		return true;
	}
	return row.patch
		.split( '\n' )
		.some(
			( l ) =>
				/^[+-]/.test( l ) &&
				! COMMENT_LINE.test( l ) &&
				entry.lines.test( l )
		);
}

// Paths that make a change T2 regardless of its label. An entry marked `owner`
// is always merged by the owner; the others can be cleared with CLEARED_LABEL.
// The checks among them are cleared only when no check is removed or weakened,
// which the gate cannot tell: the agent and its reviews have to.
export const SENSITIVE = [
	{
		// The rest of the Worker and the proxy client are judged by impact, not
		// by path (the Worker deploys on its own: dev on merge, production on
		// release). What stays here is config, dependencies, and the files that
		// hold sign-in, request signing, site registration and credits.
		// Dependency bumps are judged by impact (the dependency audit and the
		// security review cover them). The Worker config holds routes and bindings.
		re: /^plume-proxy\/wrangler\.toml$/,
		why: 'Worker config',
		owner: true,
	},
	{
		// Sign-in, sites kept out, what a site may use and which AI provider
		// answers it. The owner merges every change to the files listed here.
		// The Worker's index.ts and background runs are judged line by line,
		// below.
		re: /^plume-proxy\/src\/(auth|signature|challenge|registration)\.ts$|^includes\/Proxy\/(SiteRegistration|LicenceLink)\.php$|^includes\/Admin\/ActivationVerifyRestController\.php$/,
		why: 'sign-in, request signing, site registration or licence link',
		owner: true,
	},
	{
		re: /^plume-proxy\/src\/blocklist\.ts$/,
		why: 'abuse blocklist',
		owner: true,
	},
	{
		re: /^plume-proxy\/src\/(credits|usageCounter|usageStore|registrationQuota|rateLimit|flatFeatures|tierSync)\.ts$/,
		why: 'credits, usage quotas or plan updates',
		owner: true,
	},
	{
		re: /^plume-proxy\/src\/(index|background|backgroundJobs)\.ts$/,
		lines: ACCESS_LINES,
		why: 'sign-in or usage quota checks',
		owner: true,
	},
	{
		re: /^plume-proxy\/src\/(providers|index|pictures|cutout|streaming|batch|toolListKeeper)\.ts$|^includes\/Providers\/ProviderFactory\.php$|^includes\/Core\/Connection\.php$/,
		lines: PROVIDER_LINES,
		why: 'which AI provider or model is used',
		owner: true,
	},
	{
		re: /^includes\/Providers\/\w*Provider\.php$/,
		addedOrRemoved: true,
		why: 'an AI provider added, removed or renamed',
		owner: true,
	},
	{
		re: /^includes\/Payments\/|^plume-proxy\/src\/freemius\//,
		why: 'payments or how a licence is fetched',
		owner: true,
	},
	{
		// A change to wording or to a screen in these files is not held.
		re: /^plume-pro\/includes\/Licensing\/(Freemius|ManagedLink|UpdateGuard)\.php$|^includes\/Tiers\/(TierSync|WorkerConfig|TierConfig)\.php$/,
		lines: LICENCE_LINES,
		why: 'how a licence or plan is fetched',
		owner: true,
	},
	{
		re: /^includes\/Settings\/ProviderSettings\.php$/,
		lines: KEY_LINES,
		why: 'stored API keys',
		owner: true,
	},
	{
		re: /^includes\/(Tiers|DB)\//,
		why: 'tiers or database',
	},
	{
		// Every workflow is sensitive unless it is on the read-only list below
		// (no secrets, no write permission), so a new workflow starts out held.
		// release-checks.yml holds no secrets, but it can stop a release, so it
		// is not on that list.
		// Plain test and lint workflows, the screenshot and setup actions and the
		// small helper scripts are judged by impact like the rest of the plugin.
		re: new RegExp(
			[
				'^\\.github\\/workflows\\/(?!(ci|pr-title)\\.yml$)',
				'^\\.github\\/actions\\/live-tests\\/',
				'^\\.github\\/scripts\\/(merge-gate|autofix-publish|autofix-status|review-publish|freemius-upload|latest-release)\\.(mjs|sh)$',
				'^\\.github\\/scripts\\/workflow-limits\\.test\\.mjs$',
				// What limits the spend of a real AI try.
				'^\\.github\\/scripts\\/feature-try\\.mjs$',
				'^\\.claude\\/skills\\/plume-verify\\/try-site\\/',
				'^tests\\/RealTasks\\/SpendGuard\\.php$',
			].join( '|' )
		),
		why: 'CI that holds secrets, deploys or releases, or the merge gate itself',
		owner: true,
	},
	{
		// The release stops when this check fails, so weakening it (including
		// listing a difference as intended) goes to the owner.
		re: /^tests\/InstallCheck\//,
		why: 'release install and upgrade check',
	},
	{
		// The release stops when this fails too: these files decide pass or fail.
		re: /^tests\/Compat\/((run|compare|theme-checks|plugin-checks|browser)\.mjs|seed\.php)$/,
		why: 'release theme and plugin comparison',
	},
	{
		re: /^\.github\/release-summary-prompt\.md$|^bin\/readme-changelog-draft\.mjs$/,
		why: 'release summary prompt and checker',
		owner: true,
	},
	{
		// These scripts run inside the release job, where the release token
		// exists, and decide what the plugin pages say. Tests are not listed.
		re: /^bin\/(readme-changelog|readme-changelog-pro|pr-changelog|changelog-targets|check-changelog-target|stamp-changelog-heading)\.mjs$/,
		why: 'release changelog scripts',
		owner: true,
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
		owner: true,
	},
	{
		// Plume Pro is judged by impact like the rest of the plugin, so routine
		// feature code (skills, admin pages, settings, tests) can be T1. What stays
		// here is what decides who may use Pro and how it is sold or kept in step
		// with the free plugin: the main plugin file (Freemius start-up and update
		// address), the compatibility check, Composer files (the Freemius SDK), the
		// plugin start-up file (its uninstall() deletes data), an uninstall file,
		// the Plan my week skill (licence check and credit budget) and the listing
		// readme. Licensing/ and anything named freemius are caught by the
		// licensing entry above.
		re: /^plume-pro\/(plume-pro\.php|composer\.(json|lock)|readme\.txt|uninstall\.php|includes\/Core\/(Compat|Plugin)\.php|includes\/Skills\/PlanMyWeek\.php)$/,
		why: 'Plume Pro licensing set-up, compatibility, dependencies or listing',
	},
	{ re: /^uninstall\.php$/, why: 'deletes user data', owner: true },
	{
		// .releaserc.json runs these inside the release job; check-wporg-zip.sh
		// is what keeps Pro and Freemius code out of the WordPress.org zip.
		re: /^\.releaserc\.json$|^bin\/(build-wporg|build-pro|stamp-since-tags)\.sh$/,
		why: 'release pipeline',
		owner: true,
	},
	{
		re: /^bin\/setup-merge-gate\.sh$|^\.github\/(dependabot\.yml|CODEOWNERS)$/,
		why: 'repository settings',
		owner: true,
	},
	{
		// A check rather than a release setting: clearable when it is not weakened.
		re: /^bin\/check-wporg-zip\.sh$/,
		why: 'WordPress.org zip guard',
	},
];

// GitHub lists at most 3,000 files for a pull request (30 pages of 100).
const FILE_PAGES = 30;

/**
 * Every path a PR touches. A renamed file counts under its old name too, so that
 * moving a sensitive file somewhere else cannot lower the tier.
 *
 * @param {Array<{filename: string, previous_filename?: string}>} rows PR file rows from the API.
 * @return {string[]} Unique paths.
 */
export function changedPaths( rows ) {
	return [
		...new Set(
			rows.flatMap( ( f ) =>
				[ f.filename, f.previous_filename ].filter( Boolean )
			)
		),
	];
}

/**
 * Whether the file list may be missing files. Fails closed: with no total from
 * GitHub, or a listing as long as the longest one it gives, nothing proves that
 * every file was read.
 *
 * @param {number} total  the PR's changed_files
 * @param {number} listed file rows read (a rename is one row)
 * @return {boolean} True when the list cannot be trusted to be complete.
 */
export function listIncomplete( total, listed ) {
	return (
		! Number.isInteger( total ) ||
		listed < total ||
		listed >= FILE_PAGES * 100
	);
}

// Files the Claude review skips (mirrors its paths-ignore).
const REVIEW_IGNORED =
	/(^|\/)(package-lock\.json|composer\.lock|yarn\.lock)$|\.lock$/;

/**
 * Judges every check run on the head commit, not just REQUIRED_CHECKS.
 * Returns null when all is well, or { state, description } for the first problem.
 *
 * @param {string[]} files   changed paths
 * @param {Object<string,string>} checks  name → success | skipped | failure | pending
 * @param {string[]} [everyName]  changed paths with the old names of renamed files
 * @return {?{state: string, description: string}} Problem, or null.
 */
export function allChecksVerdict( files, checks, everyName = files ) {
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
	const isDocs = ( f ) =>
		QUALITY_CHECKS_IGNORED.some( ( re ) => re.test( f ) );
	const docsOnly = files.length > 0 && files.every( isDocs );
	if ( ! docsOnly ) {
		expected.push( ...QUALITY_CHECKS_ALWAYS );
	}
	// pr-checks.yml does not start for a docs-only change, so no folder's job is
	// expected then. A code file renamed to a docs name is not a docs-only change.
	if ( ! docsOnly || ! everyName.every( isDocs ) ) {
		for ( const group of EXPECTED_CHECKS ) {
			if ( files.some( ( f ) => group.when.test( f ) ) ) {
				expected.push( ...group.jobs );
			}
		}
	}
	const skipped = [];
	const missing = [];
	for ( const re of expected ) {
		const runs = names.filter( ( n ) => re.test( n ) );
		if ( ! runs.length ) {
			missing.push( labelOf( re ) );
		} else if ( runs.every( ( n ) => checks[ n ] === 'skipped' ) ) {
			skipped.push( runs[ 0 ] );
		}
	}
	// Anything still running comes first. A draft run skips the slow checks, so
	// after a PR is marked ready their old `skipped` runs sit on the commit until
	// the new run replaces them by name. That is a wait, not a failure. A skip is
	// judged only once nothing is running, so a job that really should have run
	// and did not is still reported, just a little later.
	const running = names.filter( ( n ) => checks[ n ] === 'pending' );
	if ( running.length ) {
		return {
			state: 'pending',
			description: `Waiting for checks to finish: ${ running.join( ', ' ) }`,
			waitingOn: running,
		};
	}
	if ( skipped.length ) {
		return {
			state: 'failure',
			description: `Skipped but should have run: ${ skipped.join( ', ' ) }`,
		};
	}
	if ( missing.length ) {
		return {
			state: 'pending',
			description: `Waiting for checks to start: ${ missing.length } not seen yet`,
			waitingOn: missing,
		};
	}
	return null;
}

/**
 * Readable name for an expected-check pattern, for the status text.
 *
 * @param {RegExp} re
 * @return {string} For example `PHPStan` for /^PHPStan /.
 */
function labelOf( re ) {
	return re.source
		.replace( /^\^|\$$/g, '' )
		.replace( /\\/g, '' )
		.replace( / \($/, '' )
		.replace( / \. /, ' / ' )
		.trim();
}

/**
 * Whether the PR has been waiting longer than TIMEOUT_MINUTES.
 *
 * @param {Object} pr
 * @param {number} [pr.waitingSince] ms timestamp the wait began (last push or check start)
 * @param {number} [pr.now]          ms timestamp now
 * @return {boolean} True once the wait has run out.
 */
export function timedOut( pr ) {
	return (
		Number.isFinite( pr.waitingSince ) &&
		Number.isFinite( pr.now ) &&
		pr.now - pr.waitingSince > TIMEOUT_MINUTES * 60000
	);
}

/**
 * Whether the scheduled re-check should look at this PR at all.
 *
 * @param {Object} pr
 * @param {boolean} pr.draft
 * @param {string[]} pr.labels
 * @param {string} pr.updatedAt        ISO time of the last PR update
 * @param {string} [pr.gateDescription] current gate/merge status text on the head commit
 * @param {number} now                 ms timestamp now
 * @return {{poll: boolean, reason: string}} Decision and why.
 */
export function pollable( pr, now ) {
	if ( pr.draft ) {
		return { poll: false, reason: 'draft' };
	}
	const held = SCHEDULE_SKIP_LABELS.find(
		( l ) =>
			pr.labels.includes( l ) &&
			! ( l === 'risk:t2' && pr.labels.includes( CLEARED_LABEL ) )
	);
	if ( held ) {
		return { poll: false, reason: `labelled ${ held }` };
	}
	const age = now - Date.parse( pr.updatedAt );
	if ( age > SCHEDULE_MAX_AGE_DAYS * 86400000 ) {
		return {
			poll: false,
			reason: `not updated for ${ SCHEDULE_MAX_AGE_DAYS } days`,
		};
	}
	if ( ( pr.gateDescription || '' ).startsWith( TIMED_OUT ) ) {
		return {
			poll: false,
			reason: 'already timed out; waits for a push or re-run',
		};
	}
	return { poll: true, reason: '' };
}

/**
 * Pure decision. Returns { state, description, tier, autoMerge }.
 * state is a commit-status state: success | failure | pending.
 *
 * @param {Object} pr
 * @param {boolean} pr.draft
 * @param {string}  pr.author      login of the PR author
 * @param {string[]} pr.labels
 * @param {boolean} [pr.cleared]  the claude-cleared label is current (see clearanceCurrent)
 * @param {string[]} pr.files      changed paths, old names of renamed files included
 * @param {string[]} [pr.currentFiles] changed paths under their new names only; defaults to files
 * @param {boolean} [pr.incomplete]   the changed files could not all be listed
 * @param {'success'|'failure'|'missing'} pr.review  outcome of the Claude review on any PR commit
 * @param {number[]} pr.blocking   open code-review + blocking issues for this PR
 * @param {Object<string,string>} pr.ci  REQUIRED_CHECKS name → success | failure | pending | missing
 * @param {Object<string,string>} [pr.checks]  every other check run name → success | skipped | failure | pending
 * @param {string} [pr.title]         PR title
 * @param {?string} [pr.releaseHoldReason] why merges that ship in a release are held for a release summary, if they are
 * @param {number} [pr.waitingSince]  ms timestamp the wait began (last push, re-run or check start)
 * @param {number} [pr.now]           ms timestamp now; with waitingSince it drives the timeout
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

	// A wait that has run out becomes a named failure, never a pass: the gate
	// stops waiting, and a push or re-run restarts the clock.
	const wait = ( description, names ) => {
		if ( ! timedOut( pr ) ) {
			return res( 'pending', description );
		}
		const shown =
			names.slice( 0, 3 ).join( ', ' ) +
			( names.length > 3 ? ` +${ names.length - 3 } more` : '' );
		return res(
			'failure',
			`${ TIMED_OUT } after ${ TIMEOUT_MINUTES } min waiting on ${ shown }. Push or re-run a check to retry`
		);
	};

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

	const hits = pr.files.flatMap( ( f ) => {
		const row = pr.rows?.find(
			( r ) => r.filename === f || r.previous_filename === f
		);
		return SENSITIVE.filter(
			( s ) => s.re.test( f ) && applies( s, row )
		).map( ( s ) => ( { f, why: s.why, owner: s.owner } ) );
	} );
	if ( hits.length && tier !== 't2' ) {
		return res(
			'failure',
			`T2 required: ${ hits[ 0 ].f } (${ hits[ 0 ].why })`
		);
	}
	if ( pr.incomplete && tier !== 't2' ) {
		return res(
			'failure',
			'T2 required: not every changed file could be listed'
		);
	}
	if ( labels.has( BLOCKED_LABEL ) ) {
		return res( 'failure', `Held: ${ BLOCKED_LABEL }` );
	}
	const ownerHit = hits.find( ( h ) => h.owner );
	if ( ownerHit ) {
		return res(
			'failure',
			`Held for the owner: ${ ownerHit.f } (${ ownerHit.why })`
		);
	}
	if ( labels.has( OWNER_LABEL ) || labels.has( RELEASE_HOLD_LABEL ) ) {
		return res( 'failure', 'Held for the owner: owner reviews and merges' );
	}
	// A file list that may be short could hide an owner path, so no label clears it.
	if ( tier === 't2' && pr.incomplete ) {
		return res(
			'failure',
			'Held for the owner: not every changed file could be listed'
		);
	}
	if (
		tier === 't2' &&
		( ! labels.has( CLEARED_LABEL ) || pr.cleared !== true )
	) {
		return res(
			'failure',
			`Held for the owner: T2 without a current ${ CLEARED_LABEL } label`
		);
	}

	if ( pr.releaseHoldReason && shipsInRelease( pr.title || '' ) ) {
		return res(
			'pending',
			`Held: release summary ${ pr.releaseHoldReason }; this PR merges after the release`
		);
	}

	const reviewNeeded = pr.files.some( ( f ) => ! REVIEW_IGNORED.test( f ) );
	if ( reviewNeeded && pr.review === 'missing' ) {
		return wait( 'Waiting for the Claude review to complete', [
			'Claude review',
		] );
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
		return wait( `Waiting for CI: ${ ciWaiting.join( ', ' ) }`, ciWaiting );
	}
	// GitHub decides from its own paths-ignore whether PR Quality Checks starts
	// at all, and may look at new names only. Expecting it for an old name, when
	// every new name is ignored, could wait for a workflow that never starts.
	const current = pr.currentFiles || pr.files;
	const ignoredNow = current.every( ( f ) =>
		QUALITY_CHECKS_IGNORED.some( ( re ) => re.test( f ) )
	);
	const all = allChecksVerdict(
		ignoredNow ? current : pr.files,
		pr.checks || {},
		pr.files
	);
	if ( all ) {
		return all.state === 'pending'
			? wait( all.description, all.waitingOn )
			: res( all.state, all.description );
	}
	if ( pr.blocking.length ) {
		const list = pr.blocking.map( ( n ) => `#${ n }` ).join( ', ' );
		return res( 'failure', `Blocking review issue(s) open: ${ list }` );
	}
	return res( 'success', `Passed (${ tier.toUpperCase() }); merging`, true );
}

/**
 * Whether the `claude-cleared` label still counts. It approves what was there when
 * it was added, so a later push voids it, and a fork's branch never counts. Times
 * are GitHub's own: the label event against the first check suite of the head
 * commit. Anything missing fails closed.
 *
 * @param {Object}   input
 * @param {Array<{event: string, created_at: string, label?: {name: string}}>} input.events PR issue events.
 * @param {Array<{created_at: string}>} input.suites Check suites of the head commit.
 * @param {?string}  input.headRepo owner/name the head branch is in.
 * @param {string}   input.repo     owner/name of this repository.
 * @return {boolean} True only when the label is newer than the head commit's arrival.
 */
export function clearanceCurrent( { events, suites, headRepo, repo } ) {
	const labelled = events
		.filter(
			( e ) => e.event === 'labeled' && e.label?.name === CLEARED_LABEL
		)
		.map( ( e ) => Date.parse( e.created_at ) );
	const arrived = suites.map( ( s ) => Date.parse( s.created_at ) );
	return (
		headRepo === repo &&
		labelled.length > 0 &&
		arrived.length > 0 &&
		Math.max( ...labelled ) > Math.min( ...arrived )
	);
}

async function isCleared( repo, pr ) {
	if ( ! pr.labels.some( ( l ) => l.name === CLEARED_LABEL ) ) {
		return false;
	}
	const { check_suites: suites } = await gh(
		`/repos/${ repo }/commits/${ pr.head.sha }/check-suites?per_page=100`
	);
	return clearanceCurrent( {
		events: await paged( `/repos/${ repo }/issues/${ pr.number }/events` ),
		suites,
		headRepo: pr.head.repo?.full_name,
		repo,
	} );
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

async function paged( path, maxPages = 10 ) {
	const out = [];
	for ( let page = 1; page <= maxPages; page++ ) {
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

/**
 * The PR's file rows, as many as GitHub will list.
 *
 * @param {string} repo   owner/name
 * @param {number} number PR number
 * @return {Promise<Object[]>} File rows.
 */
export function listFiles( repo, number ) {
	return paged( `/repos/${ repo }/pulls/${ number }/files`, FILE_PAGES );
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
	// Newest start of any run on this commit, so a re-run restarts the clock.
	const latestStart = Math.max(
		0,
		...runs.map( ( r ) => Date.parse( r.started_at || r.created_at ) || 0 )
	);
	return { ci, checks, latestStart };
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

/**
 * Whether a readme (readme.txt or plume-pro/readme.txt) carries an approved release
 * summary the release has not used yet: the release renames the `= NEXT_VERSION =` heading.
 *
 * @param {string} readme Readme contents.
 * @return {boolean} True while the heading is still there.
 */
export function hasPendingReleaseNotes( readme ) {
	return /^= NEXT_VERSION =\s*$/m.test( readme );
}

/**
 * The open release summary PR that holds merges, ignoring the PR being judged.
 *
 * @param {Array<{number: number, pull_request?: Object}>} items Open issues carrying RELEASE_HOLD_LABEL.
 * @param {number} number The PR being judged.
 * @return {?Object} The other release summary PR, or undefined when there is none.
 */
export function otherHoldingPr( items, number ) {
	return items.find( ( i ) => i.pull_request && i.number !== number );
}

// Why merges that ship in a release are held, or null when they are not: another
// open PR carries RELEASE_HOLD_LABEL, or the approved summary is on main and the
// release has not used it yet.
async function releaseHold( repo, number ) {
	const items = await gh(
		`/repos/${ repo }/issues?labels=${ RELEASE_HOLD_LABEL }&state=open&per_page=20`
	);
	const held = otherHoldingPr( items, number );
	if ( held ) {
		return `#${ held.number } awaits the owner`;
	}
	// Plume AI and Plume Pro each have a readme the summary can write, so an
	// approved entry in either one holds merges until the release uses it.
	for ( const path of [ 'readme.txt', 'plume-pro/readme.txt' ] ) {
		const file = await gh( `/repos/${ repo }/contents/${ path }?ref=main` );
		const readme = Buffer.from( file.content, 'base64' ).toString( 'utf8' );
		if ( hasPendingReleaseNotes( readme ) ) {
			return 'approved, waiting for the release';
		}
	}
	return null;
}

// The gate's own latest commit status on a commit, if it has posted one.
async function gateStatus( repo, sha ) {
	const { statuses } = await gh(
		`/repos/${ repo }/commits/${ sha }/status?per_page=100`
	);
	return statuses.find( ( st ) => st.context === CONTEXT );
}

async function main() {
	const repo = process.env.GITHUB_REPOSITORY;
	const number = Number( process.argv[ 2 ] );
	if ( ! repo || ! number ) {
		throw new Error(
			'usage: merge-gate.mjs <pr-number> [--scheduled] (GITHUB_REPOSITORY must be set)'
		);
	}
	const pr = await gh( `/repos/${ repo }/pulls/${ number }` );
	if ( pr.state !== 'open' ) {
		console.log( `PR #${ number } is ${ pr.state }; nothing to do.` );
		return;
	}
	if ( process.argv.includes( '--scheduled' ) ) {
		const posted = await gateStatus( repo, pr.head.sha );
		const look = pollable(
			{
				draft: pr.draft,
				labels: pr.labels.map( ( l ) => l.name ),
				updatedAt: pr.updated_at,
				gateDescription: posted && posted.description,
			},
			Date.now()
		);
		if ( ! look.poll ) {
			console.log(
				`PR #${ number }: scheduled re-check skipped (${ look.reason }).`
			);
			return;
		}
	}
	const rows = await listFiles( repo, number );
	const { ci, checks, latestStart } = await ciStatus( repo, pr.head.sha );
	// The wait starts at the head commit or the newest check start, whichever is
	// later, so a push or a re-run restarts the timeout clock.
	const head = await gh( `/repos/${ repo }/commits/${ pr.head.sha }` );
	const waitingSince = Math.max(
		latestStart,
		Date.parse( head.commit.committer.date ) || 0
	);
	const verdict = evaluate( {
		draft: pr.draft,
		title: pr.title,
		releaseHoldReason: shipsInRelease( pr.title )
			? await releaseHold( repo, number )
			: null,
		author: pr.user.login,
		labels: pr.labels.map( ( l ) => l.name ),
		cleared: await isCleared( repo, pr ),
		files: changedPaths( rows ),
		rows,
		currentFiles: rows.map( ( f ) => f.filename ),
		incomplete: listIncomplete( pr.changed_files, rows.length ),
		review: await reviewOutcome( repo, number ),
		blocking: await blockingIssues( repo, number ),
		ci,
		checks,
		waitingSince,
		now: Date.now(),
	} );
	console.log(
		`PR #${ number } @ ${ pr.head.sha.slice( 0, 7 ) }: ${ verdict.state } — ${ verdict.description }`
	);

	// Skip if the latest gate status on this commit already says the same thing,
	// so re-checks triggered by other PRs' workflows don't repost it.
	const current = await gateStatus( repo, pr.head.sha );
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
