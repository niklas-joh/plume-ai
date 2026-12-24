#!/usr/bin/env node
/* eslint-disable no-console -- CLI script: stdout carries workflow commands (::notice::) and logs. */
/**
 * The impact review: what lets a tidy-up in credit or stored-data code merge without the
 * owner. Three jobs of claude-code-review.yml call this script:
 *
 *   scope    decides whether the PR touches the paths below, and which kind of review to run
 *            (`full` when the PR opens, `impact` on later pushes).
 *   verdict  reads the read-only review session's answer and clears the PR only when two
 *            independent things agree: the reviewer says nothing changes for users, prices or
 *            access, AND a plain text check finds no number or risk word added or removed.
 *
 * The text check is a tripwire, not proof: it counts numbers and risk words, so a swap that
 * keeps the counts, or a change of an operator, passes it. The reviewer's answer is the main
 * control, and the owner is told so. The Merge Gate reads the `impact-verdict` job of that workflow run for the PR's newest
 * commit. The session's file is untrusted: only the exact word "none" counts, and anything
 * else (a different word, a missing section, a missing file) holds the PR for the owner.
 *
 * Zero dependencies (node:* built-ins and merge-gate.mjs, which holds the path list).
 */

import fs from 'node:fs';
import { pathToFileURL } from 'node:url';
import { REVIEW_GATED } from './merge-gate.mjs';

export const VERDICT_JOB = 'impact-verdict';
export const WORKFLOW_PATH = '.github/workflows/claude-code-review.yml';
export const MAX_FILE_BYTES = 300000;
const MAX_REASON = 300;

/**
 * Words that never move quietly: a check on who may do what, a deletion, or the cleaning
 * of what is stored or shown. Adding or removing one is a change the owner should see.
 */
const RISK_WORDS =
	/\b(current_user_can|user_can|permission_callback|capabilit(?:y|ies)|wp_verify_nonce|check_ajax_referer|hash_equals|timingSafeEqual|authorization|bearer|delete|drop|truncate|unlink|rmdir|unset|prepare|absint|intval|wp_unslash|strip_tags|wp_kses[a-z_]*|wp_strip_all_tags|wp_delete_[a-z_]+|delete_[a-z_]+|sanitize_[a-z_]+|esc_[a-z_]+)\b/gi;
/** Numbers, because prices, credit amounts and limits are numbers: hex, 1_000 and 1e3 too. */
const NUMBERS = /\b(?:0x[\da-f_]+|\d[\d_]*(?:\.\d+)?(?:e[+-]?\d+)?)\b/gi;
/**
 * A line that is only a comment says nothing the code does. Kept narrow on purpose: a line
 * that starts with `*` or `#` can be code (a continued sum, a private field), so only `//`,
 * a block comment opener, and a plain-words doc line with no operator or semicolon skip.
 */
const COMMENT_LINE = /^\s*(?:\/\/|\/\*|\*\s+[a-z@][^;=*+<>]*$)/i;

/**
 * Whether a path is one the impact review may clear.
 *
 * @param {string} file Changed path.
 * @return {boolean} True when it is on the review-gated list.
 */
export function isGated( file ) {
	return REVIEW_GATED.some( ( g ) => g.re.test( file ) );
}

/**
 * @param {string[]} files Changed paths.
 * @return {string[]} The ones the impact review covers.
 */
export function gatedFiles( files ) {
	return files.filter( isGated );
}

/**
 * Which review a push needs. The full review runs once, when the PR opens (as before). A later
 * push gets the short impact check only, and only when the PR touches gated paths, so the
 * review, auto-fix, review loop stays closed.
 *
 * @param {string}   event Workflow event name.
 * @param {string}   action Event action (`opened`, `synchronize`).
 * @param {string[]} files  Changed paths.
 * @param {boolean}  [complete] Whether every changed file was listed.
 * @return {{mode: 'full'|'impact'|'none', gated: boolean}} What to run.
 */
export function scope( event, action, files, complete = true ) {
	// A file list that may be cut short counts as gated: more review, never less.
	const gated = gatedFiles( files ).length > 0 || ! complete;
	if ( event === 'workflow_dispatch' || action === 'opened' ) {
		return { mode: 'full', gated };
	}
	return { mode: gated ? 'impact' : 'none', gated };
}

const STATES = [ 'none', 'changes', 'unsure' ];

/**
 * Reads the session's answer. Strict on purpose: the file is untrusted.
 *
 * @param {string} text Contents of review.json.
 * @return {{ok: boolean, security: string, money: string, reason: string}} `ok` only when
 *         both sections are exactly "none".
 */
export function readImpact( text ) {
	const bad = ( reason ) => ( {
		ok: false,
		security: 'missing',
		money: 'missing',
		reason,
	} );
	if ( typeof text !== 'string' || text.length === 0 ) {
		return bad( 'no review file' );
	}
	if ( text.length > MAX_FILE_BYTES ) {
		return bad( 'review file too large' );
	}
	let data;
	try {
		data = JSON.parse( text );
	} catch {
		return bad( 'review file is not valid JSON' );
	}
	const impact = data && typeof data === 'object' ? data.impact : null;
	if ( ! impact || typeof impact !== 'object' || Array.isArray( impact ) ) {
		return bad( 'no impact section' );
	}
	const pick = ( v ) => ( STATES.includes( v ) ? v : 'missing' );
	const security = pick( impact.security );
	const money = pick( impact.money );
	const reason = String( impact.reason ?? '' )
		.replace( /[\r\n]+/g, ' ' )
		.replace( /::/g, ': ' )
		.slice( 0, MAX_REASON );
	return {
		ok: security === 'none' && money === 'none',
		security,
		money,
		reason,
	};
}

/**
 * The path entries that cover a file, under its new or its old name.
 *
 * @param {{filename: string, previous_filename?: string}} f PR file row.
 * @return {Array<{numbers: boolean}>} Matching REVIEW_GATED entries.
 */
function entriesFor( f ) {
	return REVIEW_GATED.filter(
		( g ) =>
			g.re.test( f.filename ) ||
			( f.previous_filename && g.re.test( f.previous_filename ) )
	);
}

/**
 * A plain text check that does not depend on the model. Only the review-gated files are read.
 * A change that moves code around keeps the same risk words (and, in the credit files, the same
 * numbers). One that changes a price or limit, a check on who may do what, a deletion, or how
 * stored text is cleaned does not. Comment-only lines are left out.
 *
 * @param {Array<{filename: string, previous_filename?: string, status?: string, patch?: string}>} rows PR file rows from the API.
 * @return {{ok: boolean, reason: string}} `ok` when every token is added as often as it is removed.
 */
export function textGuard( rows ) {
	const counts = {
		words: [ new Map(), new Map() ],
		nums: [ new Map(), new Map() ],
	};
	const bump = ( map, token ) =>
		map.set( token, ( map.get( token ) ?? 0 ) + 1 );
	for ( const f of rows ) {
		const entries = entriesFor( f );
		if ( entries.length === 0 ) {
			continue;
		}
		if ( typeof f.patch !== 'string' ) {
			// A pure rename has no patch and no content change. A file too large for GitHub
			// to show cannot be checked, so it holds the PR.
			if ( f.status === 'renamed' ) {
				continue;
			}
			return {
				ok: false,
				reason: `no diff to check for ${ f.filename }`,
			};
		}
		const withNumbers = entries.some( ( g ) => g.numbers );
		for ( const line of f.patch.split( '\n' ) ) {
			// 0 for an added line, 1 for a removed one; hunk headers and context are skipped.
			const side = [ '+', '-' ].indexOf( line[ 0 ] );
			if ( side < 0 || COMMENT_LINE.test( line.slice( 1 ) ) ) {
				continue;
			}
			for ( const t of line.match( RISK_WORDS ) ?? [] ) {
				bump( counts.words[ side ], t.toLowerCase() );
			}
			if ( withNumbers ) {
				for ( const t of line.match( NUMBERS ) ?? [] ) {
					bump( counts.nums[ side ], t.toLowerCase() );
				}
			}
		}
	}
	const moved = [];
	for ( const kind of [ 'words', 'nums' ] ) {
		const [ a, r ] = counts[ kind ];
		for ( const t of new Set( [ ...a.keys(), ...r.keys() ] ) ) {
			if ( ( a.get( t ) ?? 0 ) !== ( r.get( t ) ?? 0 ) ) {
				moved.push( t );
			}
		}
	}
	if ( moved.length === 0 ) {
		return { ok: true, reason: '' };
	}
	moved.sort();
	const shown = moved.slice( 0, 6 ).join( ', ' );
	return {
		ok: false,
		reason: `numbers or risk words were added or removed: ${ shown }${ moved.length > 6 ? ' and more' : '' }`,
	};
}

/**
 * The verdict the job turns into success or failure.
 *
 * @param {string} reviewText Contents of the session's file.
 * @param {Array<{filename: string, patch?: string}>} rows PR file rows.
 * @return {{ok: boolean, why: string}} Cleared, or the reason it is not.
 */
export function judge( reviewText, rows ) {
	// A file renamed out of a gated path counts under its old name too, as in the Merge Gate.
	const files = rows.flatMap( ( r ) =>
		[ r.filename, r.previous_filename ].filter( Boolean )
	);
	if ( gatedFiles( files ).length === 0 ) {
		return { ok: true, why: 'no review-gated path in this PR' };
	}
	const review = readImpact( reviewText );
	if ( ! review.ok ) {
		return {
			ok: false,
			why: `reviewer: security ${ review.security }, money ${ review.money }${ review.reason ? ` (${ review.reason })` : '' }`,
		};
	}
	const text = textGuard( rows );
	if ( ! text.ok ) {
		return { ok: false, why: `text check: ${ text.reason }` };
	}
	return {
		ok: true,
		why: 'reviewer says nothing changes, and the text tripwire found nothing',
	};
}

// ── GitHub I/O (only used by the workflow) ──────────────────────────────

async function gh( path ) {
	const r = await fetch( `https://api.github.com${ path }`, {
		headers: {
			Authorization: `Bearer ${ process.env.GITHUB_TOKEN }`,
			Accept: 'application/vnd.github+json',
			'X-GitHub-Api-Version': '2022-11-28',
		},
	} );
	if ( ! r.ok ) {
		throw new Error( `GET ${ path } → ${ r.status }` );
	}
	return r.json();
}

async function prFiles( repo, number ) {
	const out = [];
	for ( let page = 1; page <= 30; page++ ) {
		const batch = await gh(
			`/repos/${ repo }/pulls/${ number }/files?per_page=100&page=${ page }`
		);
		out.push( ...batch );
		if ( batch.length < 100 ) {
			return { rows: out, complete: true };
		}
	}
	return { rows: out, complete: false };
}

function setOutput( name, value ) {
	if ( process.env.GITHUB_OUTPUT ) {
		fs.appendFileSync(
			process.env.GITHUB_OUTPUT,
			`${ name }=${ value }\n`
		);
	}
}

async function main() {
	const command = process.argv[ 2 ];
	const repo = process.env.GITHUB_REPOSITORY;
	const number = Number( process.env.PR_NUMBER );
	if ( ! repo || ! Number.isInteger( number ) ) {
		throw new Error( 'GITHUB_REPOSITORY and PR_NUMBER must be set' );
	}
	const { rows, complete } = await prFiles( repo, number );
	// A renamed file counts under both names, as in the Merge Gate.
	const files = rows.flatMap( ( f ) =>
		[ f.filename, f.previous_filename ].filter( Boolean )
	);
	if ( command === 'scope' ) {
		// An unreadable file list runs the review: more review, never less.
		const s = scope(
			process.env.EVENT_NAME,
			process.env.EVENT_ACTION,
			files,
			complete
		);
		setOutput( 'mode', s.mode );
		setOutput( 'gated', String( s.gated ) );
		console.log( `mode=${ s.mode } gated=${ s.gated }` );
		return;
	}
	if ( command === 'verdict' ) {
		const pr = await gh( `/repos/${ repo }/pulls/${ number }` );
		// The review read the PR at some moment after it started. If the branch moved
		// since the event, this run's commit is no longer the newest and clears nothing.
		if ( pr.head.sha !== process.env.EVENT_HEAD_SHA ) {
			throw new Error(
				'The branch moved during the review; the next run decides.'
			);
		}
		if ( ! complete ) {
			throw new Error( 'Not every changed file could be listed.' );
		}
		let text = '';
		try {
			text = fs.readFileSync( process.env.REVIEW_FILE, 'utf8' );
		} catch {
			// judge() reports it as "no review file".
		}
		const v = judge( text, rows );
		console.log(
			`${ v.ok ? '::notice::' : '::error::' }Impact review: ${ v.why }`
		);
		if ( ! v.ok ) {
			process.exit( 1 );
		}
		return;
	}
	throw new Error( 'usage: impact-review.mjs scope|verdict' );
}

if ( import.meta.url === pathToFileURL( process.argv[ 1 ] ).href ) {
	main().catch( ( e ) => {
		console.log( `::error::${ e.message }` );
		process.exit( 1 );
	} );
}
