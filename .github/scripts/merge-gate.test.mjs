import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import {
	clearanceCurrent,
	SENSITIVE,
	changedPaths,
	evaluate,
	listFiles,
	listIncomplete,
	pollable,
	hasPendingReleaseNotes,
	otherHoldingPr,
	shipsInRelease,
	REQUIRED_CHECKS,
	SCHEDULE_MAX_AGE_DAYS,
	stateOf,
	TIMEOUT_MINUTES,
} from './merge-gate.mjs';

// Every check run a full PR would have, all green. \u2014 is the dash in the job names.
const D = '\u2014';
const green = Object.fromEntries(
	[
		'Detect file changes',
		`Security ${ D } Dependency Audit`,
		`Semgrep ${ D } Security Scan`,
		'WP Plugin Check',
		`Lighthouse ${ D } Performance Budget`,
		`PHPStan ${ D } Static Analysis`,
		`PHP Compat ${ D } 8.1`,
		'PHP Integration Tests (core)',
		'WordPress.org zip guard',
		'Theme compatibility',
		'Plugin compatibility',
		`E2E ${ D } Playwright (wp-env on Ubuntu)`,
		`Vitest ${ D } Proxy unit tests`,
		`Auto-fix status script ${ D } unit tests`,
		'CodeQL',
		'Merge gate',
		'claude-review',
	].map( ( n ) => [ n, 'success' ] )
);

const base = {
	draft: false,
	author: 'niklas-joh',
	labels: [ 'risk:t1' ],
	files: [ 'includes/Modules/Seo/SeoModule.php' ],
	review: 'success',
	blocking: [],
	ci: Object.fromEntries( REQUIRED_CHECKS.map( ( c ) => [ c, 'success' ] ) ),
	checks: green,
};
const run = ( over ) => evaluate( { ...base, ...over } );

test( 'T1 with completed review and no blockers passes and auto-merges', () => {
	const v = run( {} );
	assert.equal( v.state, 'success' );
	assert.equal( v.autoMerge, true );
	assert.equal( v.tier, 't1' );
} );

test( 'draft is pending', () => {
	assert.equal( run( { draft: true } ).state, 'pending' );
} );

test( 'missing or duplicate risk label fails', () => {
	assert.equal( run( { labels: [] } ).state, 'failure' );
	assert.equal(
		run( { labels: [ 'risk:t0', 'risk:t1' ] } ).state,
		'failure'
	);
} );

test( 'dependabot defaults to T0', () => {
	const v = run( {
		author: 'dependabot[bot]',
		labels: [],
		files: [ 'composer.lock' ],
		review: 'missing',
	} );
	assert.equal( v.state, 'success' );
	assert.equal( v.tier, 't0' );
} );

test( 'sensitive paths require T2', () => {
	for ( const f of [
		'plume-proxy/wrangler.toml',
		'plume-proxy/src/auth.ts',
		'plume-proxy/src/signature.ts',
		'plume-proxy/src/credits.ts',
		'plume-proxy/src/usageCounter.ts',
		'plume-proxy/src/blocklist.ts',
		'plume-proxy/src/challenge.ts',
		'plume-proxy/src/registration.ts',
		'plume-proxy/src/registrationQuota.ts',
		'plume-proxy/src/tierSync.ts',
		'includes/Proxy/SiteRegistration.php',
		'includes/Proxy/LicenceLink.php',
		'includes/Payments/Checkout.php',
		'includes/DB/Schema.php',
		'.github/workflows/release.yml',
		'.github/workflows/pr-checks.yml',
		'.github/workflows/pr-screenshots.yml',
		'.github/workflows/some-new-workflow.yml',
		'.github/workflows/merge-gate.yml',
		'.github/workflows/batch-auto-fix.yml',
		'.github/scripts/merge-gate.mjs',
		'.github/scripts/autofix-publish.mjs',
		'uninstall.php',
		'.releaserc.json',
		'plume-pro/includes/Licensing/Freemius.php',
		'plume-pro/includes/Licensing/ManagedLink.php',
		'plume-pro/includes/Licensing/PrivacyPolicy.php',
		'plume-pro/includes/Core/Compat.php',
		'plume-pro/includes/Core/Plugin.php',
		'plume-pro/includes/Skills/PlanMyWeek.php',
		'plume-pro/plume-pro.php',
		'plume-pro/composer.json',
		'plume-pro/composer.lock',
		'plume-pro/readme.txt',
		'plume-pro/uninstall.php',
		'plume-pro/tests/Unit/Licensing/FreemiusTest.php',
		'includes/Licensing/LicenceCheck.php',
		'plume-proxy/src/webhooks/freemius.ts',
		'.github/workflows/release-checks.yml',
		'tests/InstallCheck/run.sh',
		'tests/InstallCheck/probe.php',
		'tests/InstallCheck/intentional-changes.php',
		'tests/Compat/run.mjs',
		'tests/Compat/seed.php',
		'.github/workflows/feature-try.yml',
		'.github/scripts/feature-try.mjs',
		'.claude/skills/plume-verify/try-site/relay.php',
		'tests/RealTasks/SpendGuard.php',
		'.claude/CLAUDE.md',
		'CLAUDE.md',
		'.claude/rules/autonomy-policy.md',
		'.claude/personas/engineering-manager.md',
		'.claude/settings.json',
	] ) {
		const v = run( { files: [ f ] } );
		assert.equal( v.state, 'failure', f );
		assert.match( v.description, /T2 required/, f );
	}
} );

test( 'plain CI and Worker dependency changes are judged by impact, not path', () => {
	for ( const f of [
		'.github/actions/setup-wp-env/action.yml',
		'.github/workflows/ci.yml',
		'.github/workflows/pr-title.yml',
		'.github/scripts/pr-screenshots.mjs',
		'.github/scripts/wp-env-images.sh',
		'plume-proxy/package.json',
		'plume-proxy/package-lock.json',
	] ) {
		const v = run( { files: [ f ], labels: [ 'risk:t1' ] } );
		assert.doesNotMatch( v.description, /T2 required/, f );
	}
} );

test( 'embedded agent roles and docs outside the gate rules stay T1', () => {
	for ( const f of [
		'plume-proxy/src/http.ts',
		'plume-proxy/src/streaming.ts',
		'plume-proxy/src/providers.ts',
		'includes/Proxy/ProxyClient.php',
		'includes/Proxy/ProxyStreamReader.php',
		'.claude/agents/wordpress-coder.md',
		'.claude/commands/brainstorming.md',
		'docs/CLAUDE.md',
		'GEMINI.md',
	] ) {
		const rows = [ { filename: f, status: 'modified', patch: '+x;' } ];
		assert.equal( run( { files: [ f ], rows } ).state, 'success', f );
	}
} );

test( 'routine Plume Pro feature code can be T1 and merge itself', () => {
	for ( const f of [
		'plume-pro/includes/Skills/PlanMyWeekSettings.php',
		'plume-pro/includes/Skills/PlanMyWeekSchedule.php',
		'plume-pro/includes/Skills/Skills.php',
		'plume-pro/includes/Admin/PlanMyWeekPage.php',
		'plume-pro/tests/Unit/Skills/PlanMyWeekTest.php',
		'plume-pro/languages/plume-pro.pot',
		'plume-pro/assets/img/plume-pro-icon.png',
	] ) {
		const v = run( { files: [ f ] } );
		assert.equal( v.state, 'success', f );
		assert.equal( v.tier, 't1', f );
	}
} );

test( 'a Plume Pro change that also touches a gated path is still T2', () => {
	const v = run( {
		files: [
			'plume-pro/includes/Skills/Skills.php',
			'plume-pro/includes/Core/Compat.php',
		],
	} );
	assert.equal( v.state, 'failure' );
	assert.match(
		v.description,
		/T2 required: plume-pro\/includes\/Core\/Compat\.php/
	);
} );

test( 'T2 and needs-owner are held, never auto-merged', () => {
	for ( const labels of [ [ 'risk:t2' ], [ 'risk:t1', 'needs-owner' ] ] ) {
		const v = run( { labels, files: [ 'plume-proxy/src/credits.ts' ] } );
		assert.equal( v.state, 'failure' );
		assert.equal( v.autoMerge, false );
	}
	assert.match(
		run( { labels: [ 'risk:t2' ] } ).description,
		/Held for the owner/
	);
} );

test( 'agent:blocked is held', () => {
	assert.equal(
		run( { labels: [ 'risk:t0', 'agent:blocked' ] } ).state,
		'failure'
	);
} );

test( 'review missing is pending, review failed is failure', () => {
	assert.equal( run( { review: 'missing' } ).state, 'pending' );
	assert.equal( run( { review: 'failure' } ).state, 'failure' );
} );

test( 'lockfile-only PR does not need the review', () => {
	assert.equal(
		run( {
			labels: [ 'risk:t0' ],
			files: [ 'package-lock.json' ],
			review: 'missing',
		} ).state,
		'success'
	);
} );

test( 'open blocking review issues fail', () => {
	const v = run( { blocking: [ 12, 13 ] } );
	assert.equal( v.state, 'failure' );
	assert.match( v.description, /#12, #13/ );
} );

test( 'description fits the 140-char status limit', () => {
	const v = run( {
		blocking: Array.from( { length: 60 }, ( _, i ) => 1000 + i ),
	} );
	assert.ok( v.description.length <= 140 );
} );

test( 'CI failure fails, CI still running is pending', () => {
	const failed = run( { ci: { ...base.ci, PHPUnit: 'failure' } } );
	assert.equal( failed.state, 'failure' );
	assert.match( failed.description, /PHPUnit/ );
	assert.equal(
		run( { ci: { ...base.ci, PHPCS: 'pending' } } ).state,
		'pending'
	);
	assert.equal( run( { ci: {} } ).state, 'pending' );
} );

test( 'any check still running holds the PR, even one the gate never listed', () => {
	const v = run( {
		checks: { ...green, [ `PHPStan ${ D } Static Analysis` ]: 'pending' },
	} );
	assert.equal( v.state, 'pending' );
	assert.match( v.description, /PHPStan/ );
} );

test( 'a failed or cancelled check holds the PR', () => {
	const v = run( {
		checks: { ...green, 'WP Plugin Check': 'failure' },
	} );
	assert.equal( v.state, 'failure' );
	assert.match( v.description, /WP Plugin Check/ );
} );

test( 'the gate ignores its own job, the review and screenshot aids', () => {
	const v = run( {
		checks: {
			...green,
			'Merge gate': 'pending',
			'claude-review': 'pending',
			'review-session': 'failure',
			[ `Screenshots ${ D } publish to PR (review aid)` ]: 'failure',
		},
	} );
	assert.equal( v.state, 'success' );
} );

test( 'a job skipped when its files say it should have run fails', () => {
	const v = run( {
		files: [ 'includes/Modules/Seo/SeoModule.php' ],
		checks: { ...green, [ `PHPStan ${ D } Static Analysis` ]: 'skipped' },
	} );
	assert.equal( v.state, 'failure' );
	assert.match( v.description, /Skipped but should have run/ );
} );

test( 'checks skipped on a draft run wait for the ready run instead of failing', () => {
	// The draft run skipped Plugin Check, and the run made when the PR was marked
	// ready has started a newer one that is still going.
	const v = run( {
		files: [ 'includes/Modules/Seo/SeoModule.php' ],
		checks: {
			...green,
			'WP Plugin Check': 'skipped',
			[ `E2E ${ D } Playwright (wp-env on Ubuntu)` ]: 'pending',
		},
	} );
	assert.equal( v.state, 'pending' );
	assert.match( v.description, /Waiting for checks to finish/ );
} );

test( 'a draft run that skipped E2E cannot pass a PR that changes includes', () => {
	const v = run( {
		files: [ 'includes/Admin/Menu.php' ],
		checks: {
			...green,
			[ `E2E ${ D } Playwright (wp-env on Ubuntu)` ]: 'skipped',
		},
	} );
	assert.equal( v.state, 'failure' );
	assert.match( v.description, /Skipped but should have run: E2E/ );
} );

test( 'a changed E2E test file also expects the end-to-end run', () => {
	const v = run( {
		files: [ 'tests/E2E/playwright/login.spec.js' ],
		checks: {
			...green,
			[ `E2E ${ D } Playwright (wp-env on Ubuntu)` ]: 'skipped',
		},
	} );
	assert.equal( v.state, 'failure' );
	assert.match( v.description, /Skipped but should have run: E2E/ );
} );

test( 'a check still skipped once everything has finished is reported', () => {
	const v = run( {
		files: [ 'includes/Modules/Seo/SeoModule.php' ],
		checks: { ...green, 'WP Plugin Check': 'skipped' },
	} );
	assert.equal( v.state, 'failure' );
	assert.match(
		v.description,
		/Skipped but should have run: WP Plugin Check/
	);
} );

test( 'a Markdown-only PR does not wait for PR Quality Checks', () => {
	const v = run( {
		labels: [ 'risk:t0' ],
		// One sits in a folder whose code has its own job, which never starts here.
		files: [ 'readme.txt.md', 'docs/guide.md', 'plume-proxy/README.md' ],
		checks: { CodeQL: 'success', 'Merge gate': 'pending' },
	} );
	assert.equal( v.state, 'success' );
} );

test( 'jobs that are skipped by design do not deadlock a PR that never touches them', () => {
	// A translation file only: no PHP, JS or proxy jobs are expected, so their
	// skips are fine. The always-on jobs must still have passed.
	const v = run( {
		files: [ 'languages/plume.pot' ],
		checks: {
			...green,
			[ `PHPStan ${ D } Static Analysis` ]: 'skipped',
			[ `E2E ${ D } Playwright (wp-env on Ubuntu)` ]: 'skipped',
			[ `Vitest ${ D } Proxy unit tests` ]: 'skipped',
		},
	} );
	assert.equal( v.state, 'success' );
} );

test( 'a PR whose quality checks have not started yet waits', () => {
	const v = run( { checks: { CodeQL: 'success' } } );
	assert.equal( v.state, 'pending' );
	assert.match( v.description, /not seen yet/ );
} );

test( 'a PR with a feature scenario waits for its real AI try to have run', () => {
	const files = [ 'tests/FeatureTry/add-section.js' ];
	const waiting = run( { files } );
	assert.equal( waiting.state, 'pending' );
	assert.match( waiting.description, /not seen yet/ );

	const tried = run( {
		files,
		checks: { ...green, 'Feature try (real AI)': 'success' },
	} );
	assert.equal( tried.state, 'success' );
} );

test( 'a change to the plugin expects the theme and plugin checks', () => {
	for ( const skipped of [ 'Theme compatibility', 'Plugin compatibility' ] ) {
		const v = run( { checks: { ...green, [ skipped ]: 'skipped' } } );
		assert.equal( v.state, 'failure' );
		assert.match( v.description, /Skipped but should have run/ );
	}
} );

test( 'src changes expect the end-to-end tests to have run', () => {
	const v = run( {
		files: [ 'src/admin/App.jsx' ],
		checks: {
			...green,
			[ `E2E ${ D } Playwright (wp-env on Ubuntu)` ]: 'skipped',
		},
	} );
	assert.equal( v.state, 'failure' );
	assert.match( v.description, /E2E/ );
} );

test( 'a check run state is read from its conclusion when the status lags', () => {
	assert.equal(
		stateOf( { status: 'queued', conclusion: null } ),
		'pending'
	);
	assert.equal(
		stateOf( { status: 'in_progress', conclusion: null } ),
		'pending'
	);
	// GitHub sometimes leaves a finished run showing in_progress.
	assert.equal(
		stateOf( { status: 'in_progress', conclusion: 'success' } ),
		'success'
	);
	assert.equal(
		stateOf( { status: 'completed', conclusion: 'cancelled' } ),
		'failure'
	);
	assert.equal(
		stateOf( { status: 'completed', conclusion: 'skipped' } ),
		'skipped'
	);
} );

const NOW = Date.parse( '2026-12-02T12:00:00Z' );
const minutesAgo = ( m ) => NOW - m * 60000;
const timing = ( m ) => ( { now: NOW, waitingSince: minutesAgo( m ) } );
const stuck = {
	checks: {
		...green,
		[ `E2E ${ D } Playwright (wp-env on Ubuntu)` ]: 'pending',
	},
	files: [ 'src/admin/App.jsx' ],
};

test( 'a wait inside the limit stays pending', () => {
	const v = run( { ...stuck, ...timing( TIMEOUT_MINUTES - 1 ) } );
	assert.equal( v.state, 'pending' );
	assert.match( v.description, /E2E/ );
} );

test( 'a wait past the limit fails and names the check that is still running', () => {
	const v = run( { ...stuck, ...timing( TIMEOUT_MINUTES + 1 ) } );
	assert.equal( v.state, 'failure' );
	assert.equal( v.autoMerge, false );
	assert.match( v.description, /^Timed out after 60 min waiting on E2E/ );
	assert.match( v.description, /re-run/ );
} );

test( 'a push or re-run restarts the clock', () => {
	// The same stuck PR, but a check started a minute ago.
	const v = run( { ...stuck, ...timing( 1 ) } );
	assert.equal( v.state, 'pending' );
} );

test( 'a timeout also names a check that never started and the CI and review waits', () => {
	const never = run( {
		files: [ 'includes/Modules/Seo/SeoModule.php' ],
		checks: { CodeQL: 'success' },
		...timing( 90 ),
	} );
	assert.equal( never.state, 'failure' );
	assert.match(
		never.description,
		/Timed out after 60 min waiting on Detect file changes/
	);

	const ci = run( { ci: { ...base.ci, PHPCS: 'pending' }, ...timing( 90 ) } );
	assert.match( ci.description, /Timed out.*PHPCS/ );

	const review = run( { review: 'missing', ...timing( 90 ) } );
	assert.match( review.description, /Timed out.*Claude review/ );
} );

test( 'a timeout never turns a finished PR into anything but its normal verdict', () => {
	assert.equal( run( timing( 600 ) ).state, 'success' );
	const failed = run( {
		checks: { ...green, 'WP Plugin Check': 'failure' },
		...timing( 600 ),
	} );
	assert.match( failed.description, /Check failed or cancelled/ );
	assert.equal( run( { draft: true, ...timing( 600 ) } ).state, 'pending' );
} );

test( 'a long timeout list names three checks and counts the rest', () => {
	const v = run( {
		files: [ 'src/admin/App.jsx' ],
		checks: {
			...green,
			'WP Plugin Check': 'pending',
			[ `Semgrep ${ D } Security Scan` ]: 'pending',
			[ `PHPStan ${ D } Static Analysis` ]: 'pending',
			[ `E2E ${ D } Playwright (wp-env on Ubuntu)` ]: 'pending',
		},
		...timing( 90 ),
	} );
	assert.match( v.description, /\+1 more/ );
	assert.ok( v.description.length <= 140 );
} );

const open = {
	draft: false,
	labels: [ 'risk:t1' ],
	updatedAt: new Date( minutesAgo( 60 ) ).toISOString(),
	gateDescription: 'Waiting for CI: PHPUnit',
};

test( 'the scheduled re-check polls an ordinary open PR', () => {
	assert.equal( pollable( open, NOW ).poll, true );
} );

test( 'the scheduled re-check skips drafts and held PRs', () => {
	assert.equal( pollable( { ...open, draft: true }, NOW ).poll, false );
	for ( const label of [ 'risk:t2', 'needs-owner', 'agent:blocked' ] ) {
		const v = pollable( { ...open, labels: [ 'risk:t1', label ] }, NOW );
		assert.equal( v.poll, false, label );
		assert.match( v.reason, new RegExp( label ) );
	}
} );

test( 'the scheduled re-check skips PRs not updated for 14 days', () => {
	const day = 86400000;
	const old = new Date(
		NOW - ( SCHEDULE_MAX_AGE_DAYS + 1 ) * day
	).toISOString();
	const fresh = new Date(
		NOW - ( SCHEDULE_MAX_AGE_DAYS - 1 ) * day
	).toISOString();
	assert.equal( pollable( { ...open, updatedAt: old }, NOW ).poll, false );
	assert.equal( pollable( { ...open, updatedAt: fresh }, NOW ).poll, true );
} );

test( 'the scheduled re-check stops polling a PR that already timed out', () => {
	const v = pollable(
		{
			...open,
			gateDescription:
				'Timed out after 60 min waiting on E2E. Push or re-run a check to retry',
		},
		NOW
	);
	assert.equal( v.poll, false );
	assert.match( v.reason, /timed out/ );
} );

test( 'only titles that ship in a release count', () => {
	for ( const t of [
		'feat(chat): x',
		'fix: y',
		'perf(seo): z',
		'refactor(api)!: w',
		'Feat(a): b',
	] ) {
		assert.equal( shipsInRelease( t ), true, t );
	}
	for ( const t of [
		'docs(release): x',
		'ci: y',
		'chore(deps): z',
		'refactor(a): b',
		'test(a): c',
		'',
	] ) {
		assert.equal( shipsInRelease( t ), false, t );
	}
} );

test( 'a pending release summary holds releasing PRs, not other PRs', () => {
	const held = run( {
		title: 'fix(seo): trim titles',
		releaseHoldReason: '#1400 awaits the owner',
	} );
	assert.equal( held.state, 'pending' );
	assert.equal( held.autoMerge, false );
	assert.match( held.description, /release summary #1400 awaits the owner/ );
	assert.equal(
		run( {
			title: 'docs(x): y',
			releaseHoldReason: '#1400 awaits the owner',
		} ).autoMerge,
		true
	);
	assert.equal(
		run( { title: 'fix(seo): trim titles', releaseHoldReason: null } )
			.autoMerge,
		true
	);
} );

test( 'the hold never turns a T2 or blocked PR into a pass', () => {
	const v = run( {
		labels: [ 'risk:t2', 'needs-owner' ],
		title: 'docs(release): notes',
		releaseHoldReason: '#1400 awaits the owner',
	} );
	assert.equal( v.autoMerge, false );
	assert.match( v.description, /Held for the owner/ );
} );

test( 'the release summary prompt is a sensitive path', () => {
	for ( const f of [
		'.github/release-summary-prompt.md',
		'bin/readme-changelog-draft.mjs',
	] ) {
		const v = run( { files: [ f ] } );
		assert.equal( v.state, 'failure', f );
		assert.match( v.description, /T2 required/, f );
	}
} );

test( 'a Plume Pro readme with a NEXT_VERSION entry also counts as pending notes', () => {
	assert.equal(
		hasPendingReleaseNotes(
			'== Changelog ==\n\n= NEXT_VERSION =\n\n**New features**\n\n* x\n\n= 2.4.0 =\n'
		),
		true
	);
	assert.equal(
		hasPendingReleaseNotes(
			'== Changelog ==\n\n= 2.4.0 =\n\n**New features**\n'
		),
		false
	);
} );

test( 'the release changelog scripts are sensitive paths, their tests are not', () => {
	for ( const f of [
		'bin/readme-changelog.mjs',
		'bin/readme-changelog-pro.mjs',
		'bin/pr-changelog.mjs',
		'bin/changelog-targets.mjs',
		'bin/check-changelog-target.mjs',
		'bin/stamp-changelog-heading.mjs',
	] ) {
		const v = run( { files: [ f ] } );
		assert.equal( v.state, 'failure', f );
		assert.match( v.description, /T2 required/, f );
	}
	const v = run( { files: [ 'bin/changelog-targets.test.mjs' ] } );
	assert.doesNotMatch( v.description, /T2 required/ );
	const stampTest = run( {
		files: [ 'bin/stamp-changelog-heading.test.mjs' ],
	} );
	assert.doesNotMatch( stampTest.description, /T2 required/ );
} );

test( 'an approved release summary is spotted by its NEXT_VERSION heading', () => {
	assert.equal(
		hasPendingReleaseNotes(
			'== Changelog ==\n\n= NEXT_VERSION =\n\n* x\n'
		),
		true
	);
	assert.equal( hasPendingReleaseNotes( '= NEXT_VERSION = \r\n' ), true );
	assert.equal(
		hasPendingReleaseNotes( '== Changelog ==\n\n= 2.3.0 =\n' ),
		false
	);
	assert.equal(
		hasPendingReleaseNotes( 'Notes mention = NEXT_VERSION = inline' ),
		false
	);
} );

test( 'another open release summary PR holds merges, the PR itself does not', () => {
	const items = [
		{ number: 1400, pull_request: {} },
		{ number: 1401, pull_request: {} },
		{ number: 1402 },
	];
	assert.equal( otherHoldingPr( items, 1400 ).number, 1401 );
	assert.equal( otherHoldingPr( items, 1500 ).number, 1400 );
	assert.equal( otherHoldingPr( [ items[ 0 ] ], 1400 ), undefined );
	assert.equal( otherHoldingPr( [ items[ 2 ] ], 1500 ), undefined );
} );

test( 'a renamed file is judged by its old and new names', () => {
	const rows = [
		{
			filename: 'plume-proxy/src/pricing.ts',
			previous_filename: 'plume-proxy/src/credits.ts',
		},
	];
	const v = run( { files: changedPaths( rows ) } );
	assert.equal( v.state, 'failure' );
	assert.match( v.description, /T2 required: plume-proxy\/src\/credits\.ts/ );
} );

test( 'code renamed into a docs name still expects the checks of its folder', () => {
	const checks = Object.fromEntries(
		REQUIRED_CHECKS.map( ( c ) => [ c, 'success' ] )
	);
	for ( const to of [ 'includes/A.md', 'docs/A.php' ] ) {
		const v = run( {
			files: [ to, 'includes/A.php' ],
			currentFiles: [ to ],
			checks,
		} );
		assert.equal( v.state, 'pending', to );
	}
} );

test( 'a rename into ignored paths does not wait for PR Quality Checks', () => {
	const checks = Object.fromEntries(
		REQUIRED_CHECKS.map( ( c ) => [ c, 'success' ] )
	);
	const v = run( {
		files: [ 'docs/notes.md', 'includes/notes.txt' ],
		currentFiles: [ 'docs/notes.md' ],
		checks,
	} );
	assert.equal( v.state, 'success' );
} );

test( 'a rename out of a checked folder still expects its checks', () => {
	const v = run( {
		files: [ 'tools/a.mjs', 'plume-proxy/src/a.ts' ],
		currentFiles: [ 'tools/a.mjs' ],
		checks: {
			...green,
			[ `Vitest ${ D } Proxy unit tests` ]: 'skipped',
		},
	} );
	assert.equal( v.state, 'failure' );
	assert.match( v.description, /Vitest/ );
} );

test( 'the release build and zip guard scripts are sensitive paths', () => {
	for ( const f of [ 'bin/build-pro.sh', 'bin/check-wporg-zip.sh' ] ) {
		assert.match( run( { files: [ f ] } ).description, /T2 required/, f );
	}
} );

test( 'files that could not be listed require T2', () => {
	const v = run( { incomplete: true } );
	assert.equal( v.state, 'failure' );
	assert.match( v.description, /T2 required: not every changed file/ );
	const held = run( { incomplete: true, labels: [ 'risk:t2' ] } );
	assert.match( held.description, /Held for the owner/ );
} );

test( 'a file list is incomplete unless every row is accounted for', () => {
	assert.equal( listIncomplete( 12, 12 ), false );
	assert.equal( listIncomplete( 12, 11 ), true );
	assert.equal( listIncomplete( 3500, 3000 ), true );
	assert.equal( listIncomplete( 3000, 3000 ), true );
	assert.equal( listIncomplete( undefined, 3 ), true );
} );

test( 'listFiles reads past 1,000 files and keeps a late rename', async () => {
	const all = Array.from( { length: 1500 }, ( _, i ) => ( {
		filename: `src/file-${ i }.js`,
	} ) );
	all[ 1234 ].previous_filename = 'uninstall.php';
	const realFetch = globalThis.fetch;
	globalThis.fetch = async ( url ) => {
		const page = Number( new URL( url ).searchParams.get( 'page' ) );
		return {
			ok: true,
			status: 200,
			json: async () => all.slice( ( page - 1 ) * 100, page * 100 ),
		};
	};
	try {
		const rows = await listFiles( 'o/r', 1 );
		assert.equal( rows.length, 1500 );
		assert.ok( changedPaths( rows ).includes( 'uninstall.php' ) );
	} finally {
		globalThis.fetch = realFetch;
	}
} );

test( 'whatever a held script imports is held too', () => {
	const held = ( file ) => SENSITIVE.some( ( s ) => s.re.test( file ) );
	const unheld = [];
	for ( const dir of [ '.github/scripts', 'bin' ] ) {
		const url = new URL( `../../${ dir }/`, import.meta.url );
		for ( const name of fs.readdirSync( url ) ) {
			if ( ! held( `${ dir }/${ name }` ) || ! name.endsWith( '.mjs' ) ) {
				continue;
			}
			const source = fs.readFileSync( new URL( name, url ), 'utf8' );
			for ( const [ , imported ] of source.matchAll(
				/from '\.\/([^']+)'/g
			) ) {
				if ( ! held( `${ dir }/${ imported }` ) ) {
					unheld.push( `${ dir }/${ imported }, from ${ name }` );
				}
			}
		}
	}
	assert.deepEqual( unheld, [] );
} );

test( 'claude-cleared lets a T2 PR merge, unless the owner must', () => {
	const labels = [ 'risk:t2', 'claude-cleared' ];
	const database = [ 'includes/DB/Schema.php' ];
	assert.equal(
		run( { labels, files: database, cleared: true } ).autoMerge,
		true
	);
	for ( const held of [
		'needs-owner',
		'release-pending',
		'agent:blocked',
	] ) {
		const v = run( {
			labels: [ ...labels, held ],
			files: database,
			cleared: true,
		} );
		assert.equal( v.autoMerge, false, held );
	}
	assert.equal(
		run( { labels, incomplete: true, cleared: true } ).autoMerge,
		false
	);
} );

test( 'claude-cleared never unlocks rules, gates, release or secret files', () => {
	for ( const file of [
		'CLAUDE.md',
		'.claude/rules/autonomy-policy.md',
		'.github/scripts/merge-gate.mjs',
		'.github/workflows/release.yml',
		'.releaserc.json',
		'plume-proxy/wrangler.toml',
		'uninstall.php',
		'bin/setup-merge-gate.sh',
	] ) {
		const v = run( {
			labels: [ 'risk:t2', 'claude-cleared' ],
			files: [ file ],
			cleared: true,
		} );
		assert.equal( v.autoMerge, false, file );
		assert.match( v.description, /Held for the owner/ );
	}
} );

test( 'sign-in, quotas, providers and payments wait for the owner', () => {
	const labels = [ 'risk:t2', 'claude-cleared' ];
	for ( const file of [
		'plume-proxy/src/auth.ts',
		'plume-proxy/src/signature.ts',
		'plume-proxy/src/challenge.ts',
		'plume-proxy/src/registration.ts',
		'includes/Proxy/SiteRegistration.php',
		'includes/Proxy/LicenceLink.php',
		'plume-proxy/src/blocklist.ts',
		'plume-proxy/src/credits.ts',
		'plume-proxy/src/registrationQuota.ts',
		'plume-proxy/src/flatFeatures.ts',
		'plume-proxy/src/tierSync.ts',
		'plume-pro/includes/Licensing/Freemius.php',
		'plume-pro/includes/Licensing/UpdateGuard.php',
		'plume-proxy/src/usageCounter.ts',
		'plume-proxy/src/usageStore.ts',
		'plume-proxy/src/rateLimit.ts',
		'includes/Admin/ActivationVerifyRestController.php',
		'includes/Tiers/TierSync.php',
		'includes/Tiers/WorkerConfig.php',
		'includes/Settings/ProviderSettings.php',
		'plume-proxy/src/providers.ts',
		'includes/Providers/ProviderFactory.php',
		'includes/Payments/ProCheckout.php',
		'plume-proxy/src/freemius/webhook.ts',
		'plume-pro/includes/Licensing/ManagedLink.php',
	] ) {
		const v = run( { labels, files: [ file ], cleared: true } );
		assert.equal( v.autoMerge, false, file );
		assert.match( v.description, /Held for the owner/, file );
	}
} );

test( 'busy files are held only for the lines that matter', () => {
	const held = ( filename, patch, status = 'modified' ) =>
		! run( {
			labels: [ 'risk:t2', 'claude-cleared' ],
			files: [ filename ],
			rows: [ { filename, patch, status } ],
			cleared: true,
		} ).autoMerge;
	const index = 'plume-proxy/src/index.ts';
	const providers = 'plume-proxy/src/providers.ts';
	const factory = 'includes/Providers/ProviderFactory.php';
	for ( const [ file, line ] of [
		[ index, '-	const auth = await authenticateRequest( request, env );' ],
		[ index, '-	if ( auth instanceof Response ) {' ],
		[ index, '+	const limit = MONTHLY_CREDIT_LIMITS[ tier ] * 2;' ],
		[ index, "+	anthropic: 'claude-opus-5-6'," ],
		[ index, '-	if ( ! auth.authenticated ) {' ],
		[ index, '+	/* off */ devOnly: false,' ],
		[ 'plume-proxy/src/pictures.ts', "+const PICTURE_MODEL = '@cf/x';" ],
		[
			'includes/Core/Connection.php',
			'+		update_option( self::OPTION, $v );',
		],
		[ providers, "+const URL = 'https://api.openai.com/v1';" ],
		[ factory, '+			return new GeminiProvider( $key );' ],
		[
			'plume-proxy/src/background.ts',
			'-	if ( ! ( await admitRun( env ) ) ) {',
		],
	] ) {
		assert.equal( held( file, `@@ -1 +1 @@\n${ line }` ), true, line );
	}
	for ( const file of [ index, providers, factory ] ) {
		const patch = '@@ -1 +1 @@\n+	// A note on the reply.\n+	log( reply );';
		assert.equal( held( file, patch ), false, file );
		assert.equal( held( file, undefined ), true, file );
		assert.equal( held( file, patch, 'renamed' ), true, file );
	}
	for ( const [ file, line ] of [
		[
			'plume-pro/includes/Licensing/UpdateGuard.php',
			'-		if ( ! $fs->can_use_premium_code() ) {',
		],
		[ 'includes/Tiers/WorkerConfig.php', '+		wp_remote_get( $url );' ],
		[
			'includes/Settings/ProviderSettings.php',
			"+		update_option( 'plume_api_key', $key );",
		],
	] ) {
		assert.equal( held( file, `@@ -1 +1 @@\n${ line }` ), true, line );
		const wording = "@@ -1 +1 @@\n+		__( 'Renew to update.' );";
		assert.equal( held( file, wording ), false, file );
	}
	const adapter = 'includes/Providers/GeminiProvider.php';
	assert.equal( held( adapter, '@@ -1 +1 @@\n+	$x = 1;' ), false );
	assert.equal( held( adapter, '@@ -0 +1 @@\n+<?php', 'added' ), true );
} );

test( 'code that only reads a licence or tier can be cleared', () => {
	const labels = [ 'risk:t2', 'claude-cleared' ];
	for ( const file of [
		'includes/Tiers/TierManager.php',
		'plume-pro/includes/Licensing/PrivacyPolicy.php',
	] ) {
		const v = run( { labels, files: [ file ], cleared: true } );
		assert.equal( v.autoMerge, true, file );
	}
} );

test( 'a check file needs claude-cleared', () => {
	for ( const file of [
		'tests/InstallCheck/run.sh',
		'tests/Compat/run.mjs',
		'bin/check-wporg-zip.sh',
	] ) {
		const files = [ file ];
		assert.equal(
			run( { labels: [ 'risk:t2' ], files } ).autoMerge,
			false,
			file
		);
		assert.equal(
			run( {
				labels: [ 'risk:t2', 'claude-cleared' ],
				files,
				cleared: true,
			} ).autoMerge,
			true,
			file
		);
	}
} );

test( 'the scheduled re-check polls a cleared T2 PR', () => {
	const labels = [ 'risk:t2', 'claude-cleared' ];
	assert.equal( pollable( { ...open, labels }, NOW ).poll, true );
} );

test( 'a claude-cleared label stops counting after a push or from a fork', () => {
	const at = ( time ) => `2027-01-01T${ time }:00Z`;
	const label = ( time ) => ( {
		event: 'labeled',
		created_at: at( time ),
		label: { name: 'claude-cleared' },
	} );
	const valid = {
		events: [ label( '10:05' ) ],
		suites: [ { created_at: at( '10:00' ) } ],
		headRepo: 'o/r',
		repo: 'o/r',
	};
	assert.equal( clearanceCurrent( valid ), true );
	for ( const change of [
		{ suites: [ { created_at: at( '10:10' ) } ] },
		{ headRepo: 'fork/r' },
		{ events: [] },
		{ suites: [] },
	] ) {
		assert.equal( clearanceCurrent( { ...valid, ...change } ), false );
	}
} );
