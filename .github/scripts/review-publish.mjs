#!/usr/bin/env node
/* eslint-disable no-console -- CLI script: stdout carries workflow commands (::warning::) and logs. */
/**
 * Publishes the code review of a read-only session.
 *
 * The review session has no shell, no file writing and a read-only token. It reads the diff
 * and returns `{ "comment": "...", "issues": [ { "title", "kind", "body", "not_auto_fixed" } ] }`
 * as structured output, which the workflow saves to a JSON file.
 * This script runs in a second job, creates the issues and posts the comment. The file is
 * untrusted: the labels, the header lines the Merge Gate and auto-fix read, and the PR it
 * belongs to are all set here, never by the session.
 *
 * Zero dependencies (node:* built-ins and the sibling autofix-status.mjs).
 */

import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { pathToFileURL } from 'node:url';
import {
	BOT_LOGIN,
	MANUAL_LABEL,
	issueMentionsPr,
	sanitiseReason,
} from './autofix-status.mjs';

export const REVIEW_MARKER = '<!-- plume-review -->';
export const KINDS = [ 'blocking', 'enhancement', 'nits' ];
export const MAX_REVIEW_ISSUES = 30;
export const MAX_FILE_BYTES = 300000;
const MAX_TITLE = 200;
const MAX_BODY = 20000;
const MAX_COMMENT = 60000;
const MAX_EXCLUSION = 160;
// Together about 90 seconds of waiting for the issue list.
const LIST_POLL_TRIES = 45;
const LIST_POLL_MS = 2000;

/**
 * Disarms what only the scripts may write: the hidden status and review markers, the
 * "review of PR #N" header the gate matches, exclusion lines, and the mention that
 * starts an on-demand session. Other text, HTML comments in code snippets included,
 * stays as written.
 *
 * @param {unknown} text Model text.
 * @param {number}  max  Maximum length.
 * @return {string} Cleaned text.
 */
export function cleanText( text, max ) {
	return String( text ?? '' )
		.replace( /<!--(?=\s*plume-)/gi, '<! --' )
		.replace( /@(?=claude\b)/gi, '@ ' )
		.replace( /review of PR #/gi, 'review of PR ' )
		.replace( /^\*\*Not auto-fixed:\*\*.*$/gm, '' )
		.slice( 0, max )
		.trim();
}

/**
 * @param {string} text    File contents.
 * @param {string} secrets Values that must not appear, one per entry.
 * @return {boolean} True when a secret is in the text, plain or base64 encoded.
 */
export function carriesSecret( text, secrets ) {
	return secrets
		.filter( ( s ) => s && s.length >= 8 )
		.some(
			( s ) =>
				text.includes( s ) ||
				text.includes( Buffer.from( s ).toString( 'base64' ) )
		);
}

/**
 * Checks and normalises the session's file.
 *
 * @param {string} raw JSON text.
 * @return {{comment: string, issues: Array<{title: string, kind: string, body: string, reason: string}>}} Review.
 * @throws {Error} When the file is not a review.
 */
export function parseReview( raw ) {
	const data = JSON.parse( raw );
	const comment = cleanText( data?.comment, MAX_COMMENT );
	if ( ! comment || ! Array.isArray( data.issues ?? [] ) ) {
		throw new Error( 'the review file needs a comment and an issues list' );
	}
	const issues = [];
	for ( const item of ( data.issues ?? [] ).slice( 0, MAX_REVIEW_ISSUES ) ) {
		const title = cleanText( item?.title, MAX_TITLE ).replace(
			/\s+/g,
			' '
		);
		const body = cleanText( item?.body, MAX_BODY );
		if ( ! title || ! body ) {
			// Keep the slot so that {{n}} in the comment still lines up.
			issues.push( null );
			continue;
		}
		issues.push( {
			title,
			body,
			kind: KINDS.includes( item.kind ) ? item.kind : 'enhancement',
			reason: item.not_auto_fixed
				? sanitiseReason(
						cleanText( item.not_auto_fixed, MAX_BODY ),
						MAX_EXCLUSION
					)
				: '',
		} );
	}
	return { comment, issues };
}

/**
 * The issue body in the format auto-fix and the Merge Gate read.
 *
 * @param {{body: string, reason: string}} issue Issue.
 * @param {{number: number, url: string, base: string}} pr PR, from the event.
 * @return {string} Markdown.
 */
export function issueBody( issue, pr ) {
	return [
		`Found during review of PR #${ pr.number }`,
		'',
		`**PR:** ${ pr.url }`,
		`**Base branch:** ${ pr.base }`,
		...( issue.reason ? [ `**Not auto-fixed:** ${ issue.reason }` ] : [] ),
		'',
		issue.body,
	].join( '\n' );
}

/**
 * @param {string}           comment Comment with {{n}} placeholders, counted from 1.
 * @param {Array<number|null>} numbers Issue numbers in the session's order.
 * @return {string} Comment with `#123` references.
 */
export function fillReferences( comment, numbers ) {
	return comment.replace( /\{\{(\d+)\}\}/g, ( _, n ) =>
		numbers[ n - 1 ] ? `#${ numbers[ n - 1 ] }` : 'no issue'
	);
}

/**
 * GitHub's issue list lags a moment behind issue creation. The step that queues auto-fix,
 * and the Merge Gate once this job ends, read that list, so the job waits for it.
 *
 * @param {number[]}       wanted  Issues just created.
 * @param {() => number[]} list    Issue numbers the list shows now.
 * @param {() => void}     pause   Waits before the next look.
 * @param {number}         tries   Looks before giving up.
 * @return {boolean} True when every issue is listed.
 */
export function waitUntilListed(
	wanted,
	list,
	pause,
	tries = LIST_POLL_TRIES
) {
	for ( let i = 0; i < tries; i++ ) {
		const listed = new Set( list() );
		if ( wanted.every( ( n ) => listed.has( n ) ) ) {
			return true;
		}
		if ( i < tries - 1 ) {
			pause();
		}
	}
	return false;
}

const sleep = ( ms ) =>
	Atomics.wait( new Int32Array( new SharedArrayBuffer( 4 ) ), 0, 0, ms );

// ── CLI (side effects) ──────────────────────────────────────────────────────

const need = ( name ) => {
	const v = process.env[ name ];
	if ( ! v ) {
		throw new Error( `${ name } is not set` );
	}
	return v;
};

function api( args, payload ) {
	const res = spawnSync(
		'gh',
		[ 'api', ...args, ...( payload ? [ '--input', '-' ] : [] ) ],
		{
			encoding: 'utf8',
			input: payload ? JSON.stringify( payload ) : undefined,
			maxBuffer: 32 * 1024 * 1024,
		}
	);
	if ( res.status !== 0 ) {
		throw new Error( `gh api ${ args[ args.length - 1 ] } failed` );
	}
	return JSON.parse( res.stdout || 'null' );
}

const paged = ( url ) =>
	[].concat( ...api( [ '--paginate', '--slurp', url ] ) );

function main() {
	const repo = need( 'REPO' );
	const pr = {
		number: Number( need( 'PR_NUMBER' ) ),
		url: need( 'PR_URL' ),
		base: need( 'BASE_REF' ),
	};
	const file = path.resolve( need( 'REVIEW_FILE' ) );
	const stat = fs.lstatSync( file );
	if ( ! stat.isFile() || stat.size > MAX_FILE_BYTES ) {
		throw new Error(
			'the review file is missing, not a file or too large'
		);
	}
	const raw = fs.readFileSync( file, 'utf8' );
	if ( carriesSecret( raw, [ process.env.SECRET ] ) ) {
		throw new Error( 'the review file contains a secret; refusing it' );
	}
	const review = parseReview( raw );

	const created = [];
	// A re-run must not file the same findings twice.
	const open = paged(
		`repos/${ repo }/issues?state=open&labels=code-review&per_page=100`
	).filter(
		( i ) => ! i.pull_request && issueMentionsPr( i.body, pr.number )
	);

	const numbers = review.issues.map( ( issue ) => {
		if ( ! issue ) {
			return null;
		}
		const existing = open.find( ( i ) => i.title === issue.title );
		if ( existing ) {
			return existing.number;
		}
		const { number } = api(
			[ '--method', 'POST', `repos/${ repo }/issues` ],
			{
				title: issue.title,
				body: issueBody( issue, pr ),
				labels: [
					'code-review',
					issue.kind,
					...( issue.reason ? [ MANUAL_LABEL ] : [] ),
				],
			}
		);
		created.push( number );
		return number;
	} );

	const body = `${ REVIEW_MARKER }\n${ fillReferences( review.comment, numbers ) }`;
	const base = `repos/${ repo }/issues/${ pr.number }/comments`;
	const own = paged( `${ base }?per_page=100` ).find(
		( c ) =>
			c.user?.login === BOT_LOGIN && c.body?.startsWith( REVIEW_MARKER )
	);
	if ( own ) {
		api(
			[
				'--method',
				'PATCH',
				`repos/${ repo }/issues/comments/${ own.id }`,
			],
			{ body }
		);
	} else {
		api( [ '--method', 'POST', base ], { body } );
	}
	// Failing here holds the merge, which is safer than a blocking issue going unseen.
	const listed = waitUntilListed(
		created,
		() =>
			api( [
				`repos/${ repo }/issues?state=open&labels=code-review&per_page=100`,
			] ).map( ( i ) => i.number ),
		() => sleep( LIST_POLL_MS )
	);
	if ( ! listed ) {
		throw new Error( 'the new issues are not listed yet; re-run this job' );
	}
	console.log(
		`Posted the review with ${ numbers.filter( Boolean ).length } issue(s).`
	);
}

if (
	process.argv[ 1 ] &&
	import.meta.url === pathToFileURL( process.argv[ 1 ] ).href
) {
	main();
}
