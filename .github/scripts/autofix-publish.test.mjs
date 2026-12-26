import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawnSync } from 'node:child_process';

import {
	BOT_NAME,
	CONFLICT_REASON,
	GATE_REASON,
	applyHandoff,
	isPushableBranch,
	planSettlement,
	pointAtBranch,
} from './autofix-publish.mjs';

const BRANCH = 'feat/x';

function git( dir, ...args ) {
	const r = spawnSync( 'git', [ '-C', dir, ...args ], { encoding: 'utf8' } );
	assert.equal( r.status, 0, r.stderr );
	return r.stdout.trim();
}

function write( dir, file, text ) {
	fs.mkdirSync( path.join( dir, path.dirname( file ) ), { recursive: true } );
	fs.writeFileSync( path.join( dir, file ), text );
}

function commit( dir, file, text, message, author = BOT_NAME ) {
	write( dir, file, text );
	git( dir, 'add', '-A' );
	git(
		dir,
		'commit',
		'-q',
		`--author=${ author } <a@b.test>`,
		'-m',
		message
	);
	return git( dir, 'rev-parse', 'HEAD' );
}

/**
 * A branch as the publish job sees it, plus a "session" clone that commits and bundles.
 *
 * @return {Object} The two repositories, the start commit and an apply() step.
 */
function scenario() {
	const root = fs.mkdtempSync( path.join( os.tmpdir(), 'publish-' ) );
	const repo = path.join( root, 'repo' );
	fs.mkdirSync( repo );
	git( repo, 'init', '-q', '-b', BRANCH );
	git( repo, 'config', 'user.name', 'Owner' );
	git( repo, 'config', 'user.email', 'o@b.test' );
	write( repo, '.github/workflows/ci.yml', 'name: CI\n' );
	const start = commit( repo, 'a.txt', 'one\n', 'start', 'Owner' );
	const session = path.join( root, 'session' );
	git( root, 'clone', '-q', repo, session );
	git( session, 'config', 'user.name', BOT_NAME );
	git( session, 'config', 'user.email', 'bot@b.test' );
	const bundle = path.join( root, 'fix.bundle' );
	// The publish job stays on a detached default branch, not the PR branch.
	git( repo, 'checkout', '-q', '--detach' );
	return {
		repo,
		session,
		start,
		apply() {
			git(
				session,
				'bundle',
				'create',
				'-q',
				bundle,
				`${ start }..refs/heads/${ BRANCH }`
			);
			return applyHandoff( {
				repoDir: repo,
				bundle,
				branch: BRANCH,
				expectedSha: start,
			} );
		},
	};
}

test( 'publishes the bot commits in order', () => {
	const s = scenario();
	commit( s.session, 'a.txt', 'two\n', 'fix: a (closes #1)' );
	commit( s.session, 'b.txt', 'new\n', 'fix: b (closes #2)' );
	const r = s.apply();
	assert.equal( r.error, '' );
	assert.equal( r.published.length, 2 );
	assert.equal( git( s.repo, 'log', '-1', '--format=%an' ), BOT_NAME );
	assert.equal( git( s.repo, 'show', 'HEAD:a.txt' ), 'two' );
	// Nothing from the branch is written to disk.
	assert.equal(
		fs.readFileSync( path.join( s.repo, 'a.txt' ), 'utf8' ),
		'one\n'
	);
} );

test( 'drops commits that touch gate files and keeps the others', () => {
	const s = scenario();
	for ( const file of [
		'.github/workflows/ci.yml',
		'.github/scripts/x.mjs',
		'.claude/settings.json',
		'.claude/rules/r.md',
		'.claude/hooks/h.sh',
		'.mcp.json',
		'.claude/skills/plume-verify/try-site/site.sh',
		'tests/FeatureTry/x.js',
		'tests/RealTasks/SpendGuard.php',
	] ) {
		commit( s.session, file, 'changed\n', `fix: ${ file } (closes #9)` );
	}
	commit( s.session, 'a.txt', 'two\n', 'fix: a (closes #1)' );
	const r = s.apply();
	assert.equal( r.published.length, 1 );
	assert.equal( r.rejected.length, 9 );
	assert.ok( r.rejected.every( ( c ) => c.reason === GATE_REASON ) );
	assert.equal(
		git( s.repo, 'diff', '--name-only', s.start, 'HEAD' ),
		'a.txt'
	);
} );

test( 'a file moved out of a gate folder counts as touching it', () => {
	const s = scenario();
	git( s.session, 'mv', '.github/workflows/ci.yml', 'ci.yml' );
	git( s.session, 'commit', '-q', '-m', 'fix: move (closes #3)' );
	const r = s.apply();
	assert.equal( r.published.length, 0 );
	assert.equal( r.rejected[ 0 ].reason, GATE_REASON );
} );

test( 'refuses symlinks, other authors and merge commits', () => {
	const s = scenario();
	fs.symlinkSync( '.github/workflows', path.join( s.session, 'link' ) );
	git( s.session, 'add', '-A' );
	git( s.session, 'commit', '-q', '-m', 'fix: link' );
	commit( s.session, 'a.txt', 'two\n', 'fix: other', 'Someone' );
	git( s.session, 'checkout', '-q', '-b', 'side', s.start );
	commit( s.session, 'c.txt', 'c\n', 'fix: side' );
	git( s.session, 'checkout', '-q', BRANCH );
	git( s.session, 'merge', '-q', '--no-ff', '-m', 'merge side', 'side' );
	const r = s.apply();
	assert.deepEqual(
		r.published.map( ( c ) => c.message ),
		[ 'fix: side' ]
	);
	assert.equal( r.rejected.length, 3 );
} );

test( 'applies on top of newer commits and reports a conflict', () => {
	const s = scenario();
	commit( s.session, 'a.txt', 'bot\n', 'fix: a (closes #1)' );
	commit( s.session, 'b.txt', 'bot\n', 'fix: b (closes #2)' );
	commit( s.repo, 'a.txt', 'owner\n', 'owner change', 'Owner' );
	const r = s.apply();
	assert.equal( r.rejected[ 0 ].reason, CONFLICT_REASON );
	assert.equal( r.published.length, 1 );
	assert.equal( git( s.repo, 'show', 'HEAD:a.txt' ), 'owner' );
	assert.equal( git( s.repo, 'show', 'HEAD:b.txt' ), 'bot' );
} );

test( 'publishes nothing onto a rewritten branch', () => {
	const s = scenario();
	commit( s.session, 'a.txt', 'two\n', 'fix: a (closes #1)' );
	git( s.repo, 'checkout', '-q', '--orphan', 'rewritten' );
	git( s.repo, 'commit', '-q', '-m', 'rewritten' );
	const r = s.apply();
	assert.match( r.error, /rewritten/ );
	assert.equal( r.published.length, 0 );
} );

test( 'points HEAD at the branch without writing its files', () => {
	const s = scenario();
	const job = path.join( path.dirname( s.repo ), 'job' );
	git( path.dirname( job ), 'clone', '-q', s.repo, job );
	git( s.repo, 'checkout', '-q', BRANCH );
	const tip = commit( s.repo, 'a.txt', 'two\n', 'owner change', 'Owner' );
	git( job, 'checkout', '-q', '--detach' );
	assert.ok( pointAtBranch( job, BRANCH ) );
	assert.equal( git( job, 'rev-parse', 'HEAD' ), tip );
	assert.equal(
		fs.readFileSync( path.join( job, 'a.txt' ), 'utf8' ),
		'one\n'
	);
	assert.equal( pointAtBranch( job, 'no-such-branch' ), false );
} );

test( 'never pushes to the default branch or an unsafe name', () => {
	assert.ok( isPushableBranch( 'claude/thread-1', 'main' ) );
	for ( const bad of [
		'main',
		'trunk',
		'-f',
		'refs/heads/main',
		'a..b',
		'a b',
		'x:main',
		'+x',
	] ) {
		assert.equal( isPushableBranch( bad, 'trunk' ), false, bad );
	}
} );

test( 'closes what was pushed and gives a reason for the rest', () => {
	const plan = planSettlement( {
		issues: [ 1, 2, 3, 4 ],
		published: [ { sha: 'abcdef1234', message: 'fix: a (closes #1)' } ],
		rejected: [ { message: 'fix: b (closes #2)', reason: GATE_REASON } ],
		summaries: { 1: 'Escaped the title' },
		unfixed: { 3: 'needs a secret' },
	} );
	assert.deepEqual( plan.close, [
		{ number: 1, comment: '✅ Fixed in abcdef1. Escaped the title' },
	] );
	assert.deepEqual( plan.comment, [
		{ number: 2, reason: GATE_REASON },
		{ number: 3, reason: 'needs a secret' },
	] );
} );
