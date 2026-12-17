#!/usr/bin/env node
/* eslint-disable no-console -- CLI script: its log lines show in the workflow run. */
/**
 * Checks, before merge, where a pull request's `Changelog:` lines will go.
 *
 * Where a note goes is decided by, in order: a tag on the line
 * (`Changelog (free|pro|both): ...`, an optional override), the PR's `Plan:` line
 * (free, pro, both or internal), then the files the PR changes (see
 * bin/changelog-targets.mjs). A PR with no Plan that changes files from both
 * plugins cannot be decided, so its line must be tagged or the PR given a Plan.
 * This check fails for exactly that, for a Plan value that is not one of the
 * four, and for a tag or line that cannot be read. Everything else is a warning
 * only, including a missing line and a missing Plan: missing lines are warnings
 * everywhere in this repo, and a missing Plan keeps the older file rules.
 *
 * The PR is read live from GitHub (title, description, files) rather than from
 * the event payload, so a re-run never judges a stale description. Its text is
 * untrusted: it never reaches a shell, and only a short, markdown-free excerpt
 * is printed.
 *
 * Usage: PR_NUMBER=123 GITHUB_REPOSITORY=owner/name node bin/check-changelog-target.mjs
 * Needs `gh` with a token that can read pull requests (GH_TOKEN).
 */

import { appendFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { LINKISH, parseChangelogEntries } from './readme-changelog.mjs';
import { parseSubject } from './readme-changelog-draft.mjs';
import { createPrFiles, ghApi, repoFromEnv } from './pr-changelog.mjs';
import {
	defaultTarget,
	parsePlan,
	resolveTarget,
	safeFiles,
	shipsInPro,
} from './changelog-targets.mjs';

/** Commit types the Plume AI readme reads. */
const RELEASING = [ 'feat', 'fix', 'perf' ];

const WHERE = {
	free: 'Plume AI',
	pro: 'Plume Pro',
	both: 'Plume AI and Plume Pro',
};

/** The signal that decided where a note goes, as the step summary names it. */
const SIGNAL = {
	tag: 'line tag',
	plan: 'Plan line',
	files: 'changed files',
};

/**
 * Cuts untrusted text down to a short excerpt with no markdown, so it is safe
 * in an annotation, in the step summary and in a log.
 *
 * @param {string} text   Text from a PR.
 * @param {number} length Longest result, in characters.
 * @return {string} Plain excerpt.
 */
function clip( text, length ) {
	// Anything that could render as a link, an address or a mention is hidden
	// rather than shown, because GitHub renders the step summary as markdown.
	if ( LINKISH.test( text ) ) {
		return 'link-like text hidden';
	}
	return text
		.replace( /[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/gu, ' ' )
		.replace( /[[\]()`*_|<>#:!]/g, ' ' )
		.replace( /\s+/g, ' ' )
		.trim()
		.slice( 0, length );
}

/**
 * Judges one pull request.
 *
 * @param {Object}   pr
 * @param {string}   pr.title PR title.
 * @param {string}   pr.body  PR description.
 * @param {Function} pr.files `() => ?string[]`: the files the PR changes, null when unknown. Called
 *                            at most once, and only when the answer depends on it.
 * @return {{errors: string[], warnings: string[], lines: string[]}} Failures, warnings, and one
 *         summary line per note saying where it goes.
 */
export function checkPr( { title, body, files } ) {
	const errors = [];
	const warnings = [];
	const lines = [];
	let cached;
	const filesOf = () =>
		cached === undefined ? ( cached = files() ) : cached;
	const subject = parseSubject( title || '' );
	const releasing = Boolean( subject && RELEASING.includes( subject.type ) );
	const parsed = parseChangelogEntries( body || '' );
	const planResult = parsePlan( body || '' );
	// An invalid Plan is an error and is then ignored, so the older rules still describe the PR.
	const plan = planResult.plan;
	if ( planResult.invalid !== null ) {
		errors.push(
			`The Plan value "${ clip( planResult.invalid, 40 ) }" is not valid. Use exactly one of free, pro, both or internal.`
		);
	}

	for ( const line of parsed ? parsed.invalid : [] ) {
		errors.push(
			/:\s*(none|n\/a|-)\.?\s*$/i.test( line )
				? 'A Changelog line with a tag cannot say "none". Use `Changelog: none` instead.'
				: `This Changelog line is not understood: "${ clip( line, 40 ) }". Write \`Changelog: text\` or \`Changelog (free|pro|both): text\`.`
		);
	}
	const entries = parsed ? parsed.entries : [];
	let internalLine = false;
	for ( const entry of entries ) {
		if ( entry.badTag !== null ) {
			errors.push(
				`The Changelog tag "${ clip( entry.badTag, 20 ) }" is not valid. Use free, pro or both.`
			);
			continue;
		}
		const { target } = resolveTarget(
			entry.tag,
			entry.tag || plan ? null : filesOf(),
			plan
		);
		const excerpt = clip( entry.text, 60 );
		if ( target === 'ambiguous' ) {
			errors.push(
				'This PR changes files that ship in both Plume AI and Plume Pro. Set `Plan:` to free, pro or both, or start the line with `Changelog (free):`, `Changelog (pro):` or `Changelog (both):`.'
			);
			lines.push( `- needs a Plan or a tag: ${ excerpt }` );
			continue;
		}
		let signal = SIGNAL.files;
		if ( entry.tag ) {
			signal = SIGNAL.tag;
		} else if ( plan ) {
			signal = SIGNAL.plan;
		}
		if ( target === 'none' ) {
			lines.push(
				`- not published: ${ excerpt }`,
				`  - decided by the ${ signal }, which says internal`
			);
			internalLine = true;
			continue;
		}
		lines.push(
			`- goes to ${ WHERE[ target ] }: ${ excerpt }`,
			`  - decided by the ${ signal }`
		);
		if ( ( target === 'free' || target === 'both' ) && ! releasing ) {
			warnings.push(
				'Plume AI only reads Changelog lines from feat, fix and perf PRs, so this line will not be published there.'
			);
		}
		if ( LINKISH.test( entry.text ) ) {
			warnings.push(
				'A Changelog line looks like a link or address, so the release would use the PR title instead. Write plain text.'
			);
		}
	}

	if ( internalLine ) {
		warnings.push(
			'Plan says internal, so this Changelog line is not published. Change the Plan if site owners will notice this change, or use `Changelog: none`.'
		);
	}
	// The owner may want `both`: the Plan says free, yet the PR also changes what Plume Pro ships.
	if (
		plan === 'free' &&
		! entries.some( ( e ) => e.tag ) &&
		( filesOf() || [] ).some( shipsInPro )
	) {
		warnings.push(
			'Plan says free, but this PR also changes files that ship in Plume Pro. If a Pro capability changes too, set `Plan: both`, or tag the line.'
		);
	}

	const lineGiven = parsed && ( entries.length || parsed.none );
	if ( ! lineGiven && ! errors.length ) {
		if ( releasing ) {
			const target = plan
				? resolveTarget( null, null, plan ).target
				: defaultTarget( filesOf() );
			if ( target === 'none' ) {
				warnings.push(
					'No Changelog line, and Plan says internal, so nothing is published for this PR. Change the Plan if site owners will notice this change.'
				);
			} else {
				const where = {
					pro: 'Plume Pro',
					both: 'Plume AI and Plume Pro',
					ambiguous:
						'Plume AI (the files ship in both plugins, so set a Plan or tag a line to choose)',
					free: 'Plume AI',
				}[ target ];
				warnings.push(
					`No Changelog line: the PR title will be used in the ${ where } readme. Add \`Changelog: <one line for site owners>\`, or \`Changelog: none\`.`
				);
			}
		} else if ( plan === 'pro' || plan === 'both' ) {
			warnings.push(
				'Plan says this PR is for Plume Pro but it has no Changelog line, so nothing is written for Plume Pro. Add `Changelog (pro): <one line>` or `Changelog: none`.'
			);
		} else if ( ! plan && ( filesOf() || [] ).some( shipsInPro ) ) {
			warnings.push(
				'This PR changes Plume Pro files but has no Changelog line, so nothing is written for Plume Pro. Add `Changelog (pro): <one line>` or `Changelog: none`.'
			);
		}
	}
	if ( ! lines.length && ! errors.length ) {
		lines.push( 'No readme notes from this PR.' );
	}
	return { errors, warnings, lines };
}

/**
 * Prints a message the way the workflow log shows it: as an annotation in
 * Actions, as plain text elsewhere. Control characters are removed first.
 *
 * @param {'error'|'warning'|'notice'} level   Annotation level.
 * @param {string}                     message One line.
 */
function report( level, message ) {
	const line = message.replace( /[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/gu, ' ' );
	console.error(
		process.env.GITHUB_ACTIONS === 'true' ? `::${ level }::${ line }` : line
	);
}

function main( env = process.env ) {
	const number = env.PR_NUMBER || '';
	if ( ! number ) {
		console.log( 'No pull request to check (this run is not for a PR).' );
		return 0;
	}
	if ( ! /^\d+$/.test( number ) ) {
		report( 'error', 'PR_NUMBER must be a pull request number.' );
		return 1;
	}
	let pr;
	let repo;
	try {
		repo = repoFromEnv( env );
		pr = ghApi( `repos/${ repo }/pulls/${ number }` );
	} catch ( e ) {
		report(
			'error',
			`Could not read pull request #${ number } (${ e.message }). Re-run the check.`
		);
		return 1;
	}
	const warn = ( m ) => report( 'warning', `Changelog target: ${ m }` );
	const listFiles = safeFiles( createPrFiles( { repo } ), warn );
	const { errors, warnings, lines } = checkPr( {
		title: pr.title || '',
		body: pr.body || '',
		files: () => listFiles( Number( number ) ),
	} );
	errors.forEach( ( m ) => report( 'error', m ) );
	warnings.forEach( ( m ) => report( 'warning', m ) );
	if ( env.GITHUB_STEP_SUMMARY ) {
		appendFileSync(
			env.GITHUB_STEP_SUMMARY,
			`### Changelog target\n\n${ lines.join( '\n' ) }\n`
		);
	}
	lines.forEach( ( l ) => console.log( l ) );
	return errors.length ? 1 : 0;
}

if ( process.argv[ 1 ] === fileURLToPath( import.meta.url ) ) {
	process.exitCode = main();
}
