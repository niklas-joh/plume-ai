import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
	ApiError,
	createPrFiles,
	createPrLookup,
	prNumberFromSubject,
	repoFromEnv,
} from './pr-changelog.mjs';

const SHA = 'a'.repeat( 40 );
const OTHER = 'b'.repeat( 40 );

// Fake GitHub: a map of path to JSON, anything else is a 404. Records each call.
function fakeApi( routes ) {
	const calls = [];
	const api = ( path ) => {
		calls.push( path );
		if ( path in routes ) {
			const value = routes[ path ];
			if ( value instanceof Error ) {
				throw value;
			}
			return value;
		}
		throw new ApiError( `not found: ${ path }`, 404 );
	};
	api.calls = calls;
	return api;
}

const pr = ( number, extra = {} ) => ( {
	number,
	title: `PR ${ number }`,
	body: `Changelog: Note ${ number }.`,
	merged_at: '2026-12-01T00:00:00Z',
	merge_commit_sha: SHA,
	...extra,
} );

test( 'prNumberFromSubject reads only the trailing (#n)', () => {
	assert.equal( prNumberFromSubject( 'feat(chat): add x (#1234)' ), 1234 );
	assert.equal(
		prNumberFromSubject( 'fix: handle (#12) in titles (#99)' ),
		99
	);
	assert.equal( prNumberFromSubject( 'fix: handle (#12) in titles' ), null );
	assert.equal( prNumberFromSubject( 'chore: no number' ), null );
} );

test( 'repoFromEnv needs owner/name', () => {
	assert.equal( repoFromEnv( { GITHUB_REPOSITORY: 'a/b' } ), 'a/b' );
	assert.equal( repoFromEnv( { GH_REPO: 'a/b' } ), 'a/b' );
	assert.throws( () => repoFromEnv( {} ), /GITHUB_REPOSITORY/ );
	assert.throws(
		() => repoFromEnv( { GITHUB_REPOSITORY: 'x' } ),
		/owner\/name/
	);
} );

test( 'a squash subject with a number resolves in one call and keeps the body', () => {
	const api = fakeApi( { 'repos/o/r/pulls/7': pr( 7 ) } );
	const lookup = createPrLookup( { repo: 'o/r', api } );
	assert.deepEqual( lookup( { sha: SHA, subject: 'feat(x): y (#7)' } ), {
		number: 7,
		title: 'PR 7',
		body: 'Changelog: Note 7.',
	} );
	assert.deepEqual( api.calls, [ 'repos/o/r/pulls/7' ] );
} );

test( 'a PR read twice is fetched once', () => {
	const api = fakeApi( { 'repos/o/r/pulls/7': pr( 7 ) } );
	const lookup = createPrLookup( { repo: 'o/r', api } );
	lookup( { sha: SHA, subject: 'feat: a (#7)' } );
	lookup( { sha: SHA, subject: 'feat: a (#7)' } );
	assert.equal( api.calls.length, 1 );
} );

test( 'a subject without a number asks which PRs contain the commit', () => {
	const api = fakeApi( {
		[ `repos/o/r/commits/${ SHA }/pulls?per_page=30` ]: [ pr( 5 ) ],
	} );
	const lookup = createPrLookup( { repo: 'o/r', api } );
	assert.equal( lookup( { sha: SHA, subject: 'feat: a' } ).number, 5 );
} );

test( 'a number in the subject that is not this commit falls back to the commit lookup', () => {
	const api = fakeApi( {
		// #7 was merged as a different commit, so it is not the PR behind SHA.
		'repos/o/r/pulls/7': pr( 7, { merge_commit_sha: OTHER } ),
		[ `repos/o/r/commits/${ SHA }/pulls?per_page=30` ]: [ pr( 8 ) ],
	} );
	const lookup = createPrLookup( { repo: 'o/r', api } );
	assert.equal( lookup( { sha: SHA, subject: 'fix: a (#7)' } ).number, 8 );
} );

test( 'a number that is an issue (404) falls back to the commit lookup', () => {
	const api = fakeApi( {
		[ `repos/o/r/commits/${ SHA }/pulls?per_page=30` ]: [ pr( 9 ) ],
	} );
	const lookup = createPrLookup( { repo: 'o/r', api } );
	assert.equal( lookup( { sha: SHA, subject: 'fix: a (#3)' } ).number, 9 );
} );

test( 'unmerged PRs are ignored, and several candidates need a merge commit match', () => {
	const path = `repos/o/r/commits/${ SHA }/pulls?per_page=30`;
	const open = pr( 1, { merged_at: null, merge_commit_sha: null } );
	let lookup = createPrLookup( {
		repo: 'o/r',
		api: fakeApi( { [ path ]: [ open ] } ),
	} );
	assert.equal( lookup( { sha: SHA, subject: 'feat: a' } ), null );

	lookup = createPrLookup( {
		repo: 'o/r',
		api: fakeApi( {
			[ path ]: [ pr( 2, { merge_commit_sha: OTHER } ), pr( 3 ) ],
		} ),
	} );
	assert.equal( lookup( { sha: SHA, subject: 'feat: a' } ).number, 3 );

	lookup = createPrLookup( {
		repo: 'o/r',
		api: fakeApi( {
			[ path ]: [
				pr( 2, { merge_commit_sha: OTHER } ),
				pr( 4, { merge_commit_sha: OTHER } ),
			],
		} ),
	} );
	assert.equal(
		lookup( { sha: SHA, subject: 'feat: a' } ),
		null,
		'ambiguous'
	);
} );

test( 'a commit GitHub does not know gives null; other errors are thrown, never swallowed', () => {
	const unknown = createPrLookup( { repo: 'o/r', api: fakeApi( {} ) } );
	assert.equal( unknown( { sha: SHA, subject: 'feat: a' } ), null );

	const path = `repos/o/r/commits/${ SHA }/pulls?per_page=30`;
	const down = createPrLookup( {
		repo: 'o/r',
		api: fakeApi( { [ path ]: new ApiError( 'rate limited', 403 ) } ),
	} );
	assert.throws(
		() => down( { sha: SHA, subject: 'feat: a' } ),
		/rate limited/
	);

	const numberDown = createPrLookup( {
		repo: 'o/r',
		api: fakeApi( { 'repos/o/r/pulls/7': new ApiError( 'boom', 500 ) } ),
	} );
	assert.throws(
		() => numberDown( { sha: SHA, subject: 'feat: a (#7)' } ),
		/boom/
	);
} );

test( 'an empty PR description comes back as an empty string', () => {
	const api = fakeApi( { 'repos/o/r/pulls/7': pr( 7, { body: null } ) } );
	const lookup = createPrLookup( { repo: 'o/r', api } );
	assert.equal( lookup( { sha: SHA, subject: 'feat: a (#7)' } ).body, '' );
} );

const filesPath = ( number, page ) =>
	`repos/o/r/pulls/${ number }/files?per_page=100&page=${ page }`;
const fileList = ( prefix, count ) =>
	Array.from( { length: count }, ( _, i ) => ( {
		filename: `${ prefix }${ i }.php`,
	} ) );

test( 'createPrFiles reads one short page and returns the paths', () => {
	const api = fakeApi( {
		[ filesPath( 5, 1 ) ]: [
			{ filename: 'includes/A.php' },
			{ filename: 'plume-pro/includes/B.php' },
		],
	} );
	const listFiles = createPrFiles( { repo: 'o/r', api } );
	assert.deepEqual( listFiles( 5 ), [
		'includes/A.php',
		'plume-pro/includes/B.php',
	] );
	assert.deepEqual( api.calls, [ filesPath( 5, 1 ) ] );
} );

test( 'createPrFiles follows pages until a short one', () => {
	const api = fakeApi( {
		[ filesPath( 5, 1 ) ]: fileList( 'a/', 100 ),
		[ filesPath( 5, 2 ) ]: fileList( 'b/', 3 ),
	} );
	const files = createPrFiles( { repo: 'o/r', api } )( 5 );
	assert.equal( files.length, 103 );
	assert.deepEqual( api.calls, [ filesPath( 5, 1 ), filesPath( 5, 2 ) ] );
} );

test( 'createPrFiles stops after 30 pages', () => {
	const routes = {};
	for ( let page = 1; page <= 31; page++ ) {
		routes[ filesPath( 5, page ) ] = fileList( `p${ page }/`, 100 );
	}
	const api = fakeApi( routes );
	const files = createPrFiles( { repo: 'o/r', api } )( 5 );
	assert.equal( files.length, 3000 );
	assert.equal( api.calls.length, 30 );
} );

test( 'createPrFiles asks once per PR', () => {
	const api = fakeApi( { [ filesPath( 5, 1 ) ]: [ { filename: 'a.php' } ] } );
	const listFiles = createPrFiles( { repo: 'o/r', api } );
	assert.equal( listFiles( 5 ), listFiles( 5 ) );
	assert.equal( api.calls.length, 1 );
} );

test( 'createPrFiles lists both names of a renamed file', () => {
	const api = fakeApi( {
		[ filesPath( 5, 1 ) ]: [
			{
				filename: 'plume-pro/tests/New.php',
				previous_filename: 'plume-pro/includes/Old.php',
			},
		],
	} );
	assert.deepEqual( createPrFiles( { repo: 'o/r', api } )( 5 ), [
		'plume-pro/tests/New.php',
		'plume-pro/includes/Old.php',
	] );
} );

test( 'createPrFiles lets an ApiError through and asks again next time', () => {
	const api = fakeApi( {
		[ filesPath( 5, 1 ) ]: new ApiError( 'boom', 500 ),
	} );
	const listFiles = createPrFiles( { repo: 'o/r', api } );
	assert.throws( () => listFiles( 5 ), ApiError );
	assert.throws( () => listFiles( 5 ), ApiError );
	assert.equal( api.calls.length, 2 );
	// A 404 is an error too: an unknown PR has no file list.
	assert.throws(
		() => listFiles( 9 ),
		( e ) => e.status === 404
	);
} );
