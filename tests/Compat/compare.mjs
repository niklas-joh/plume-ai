/**
 * Compares what the checks found on the base and on the changed version, and writes the report.
 * Nothing here judges a theme or a plugin: only what is new on the changed side is a fault.
 */

/** A list is not trusted as checked when more than this share of it could not be. */
export const MOST_NOT_CHECKED = 0.25;

/**
 * Whether a theme or plugin needs a newer WordPress than the one it would run on.
 *
 * @param {string} [requires]  What it says it needs, such as 7.1.
 * @param {string} [wordpress] The WordPress version, such as 6.9.12 or 7.3-beta1.
 * @return {boolean} True when it does.
 */
export function newerThan( requires, wordpress ) {
	const parts = ( version ) =>
		String( version || '' )
			.split( '-' )[ 0 ]
			.split( '.' )
			.map( ( n ) => Number( n ) || 0 );
	const need = parts( requires );
	const have = parts( wordpress );
	for ( let i = 0; i < Math.max( need.length, have.length ); i++ ) {
		if ( ( need[ i ] || 0 ) !== ( have[ i ] || 0 ) ) {
			return ( need[ i ] || 0 ) > ( have[ i ] || 0 );
		}
	}
	return false;
}

/**
 * A message without what differs between the two sides: folders, ports, versions, line numbers.
 *
 * @param {string}   message Browser or PHP message.
 * @param {string[]} folders Folders to leave out, such as one side's checkout.
 * @return {string} The message as it reads on either side.
 */
export function normalise( message, folders = [] ) {
	let text = String( message );
	for ( const folder of [ ...folders ].sort(
		( a, b ) => b.length - a.length
	) ) {
		text = text.split( folder ).join( '.' );
	}
	return text
		.replace( /^\[[^\]]*\]\s*/, '' )
		.replace( /(127\.0\.0\.1|localhost):\d+/g, 'site' )
		.replace( /([?&](ver|_wpnonce|nonce)=)[^&\s'")]+/g, '$1x' )
		.replace( /\bon line \d+/g, 'on line x' )
		.replace( /(\.(php|js))(\?[^\s:]*)?(:\d+)+/g, '$1' )
		.replace( /\s+/g, ' ' )
		.trim()
		.slice( 0, 300 );
}

/**
 * The findings of one side by key, adding up repeats.
 *
 * @param {Array<{key: string, count?: number}>} findings What one side found.
 * @return {Map<string, number>} Count by key.
 */
function counts( findings ) {
	const out = new Map();
	for ( const { key, count = 1 } of findings ) {
		out.set( key, ( out.get( key ) || 0 ) + count );
	}
	return out;
}

/**
 * What the changed side has more of than the base.
 *
 * @param {Array<Object>} base Findings on the base.
 * @param {Array<Object>} head Findings with the change.
 * @return {Array<Object>} The new findings, one per key, with `count` and `before`.
 */
export function newFindings( base, head ) {
	const before = counts( base );
	const after = counts( head );
	const seen = new Set();
	return head
		.filter( ( finding ) => {
			if ( seen.has( finding.key ) ) {
				return false;
			}
			seen.add( finding.key );
			return (
				after.get( finding.key ) > ( before.get( finding.key ) || 0 )
			);
		} )
		.map( ( finding ) => ( {
			...finding,
			count: after.get( finding.key ),
			before: before.get( finding.key ) || 0,
		} ) );
}

/**
 * Whether a fault on a design the base does not have is the theme's own: there is nothing to
 * compare that page with, so the ordinary page beside it stands in.
 *
 * @param {Object} finding A new finding.
 * @param {Object} base    The base side, with the designs it made in `pages`.
 * @param {Object} head    The changed side.
 * @return {boolean} True when the ordinary page has the same fault.
 */
function fromTheTheme( finding, base, head ) {
	return (
		Boolean( finding.page && base.pages ) &&
		'ordinary page' !== finding.page &&
		! base.pages.includes( finding.page ) &&
		onOrdinaryPage( finding, head )
	);
}

/**
 * Whether the ordinary page has the same fault as a made one.
 *
 * @param {Object} finding A finding with `page` and `check`.
 * @param {Object} side    The side it was found on.
 * @return {boolean} True when it does.
 */
export function onOrdinaryPage( finding, side ) {
	return side.findings.some(
		( f ) => 'ordinary page' === f.page && f.check === finding.check
	);
}

/**
 * The verdict on a whole list.
 *
 * @param {Array<Object>} results  One per theme or plugin set: `subject`, `skipped` (why it was
 *                                 never run) or `base` and `head`, each `{ findings }` or `{ error }`.
 * @param {string}        baseline The subject that comes with WordPress and must always be checked.
 * @return {{faults: Object[], notChecked: Object[], partly: Object[], checked: string[], failed: string[]}}
 *                                 Verdict. `partly` lists what stopped a part of a case being
 *                                 checked on both versions, and `failed` holds the reasons the job
 *                                 fails, empty when it passes.
 */
export function judge( results, baseline ) {
	const faults = [];
	const notChecked = [];
	const partly = [];
	const checked = [];
	for ( const { subject, skipped, base, head } of results ) {
		if ( skipped ) {
			notChecked.push( { subject, why: skipped } );
			continue;
		}
		if ( base.error ) {
			notChecked.push( {
				subject,
				why: head.error
					? `could not be run on either version: ${ head.error }`
					: `nothing to compare with, the base could not be run: ${ base.error }`,
			} );
			continue;
		}
		checked.push( subject );
		if ( head.error ) {
			faults.push( {
				subject,
				key: 'run',
				text: `Could not be run with this change: ${ head.error }`,
			} );
			continue;
		}
		const found = newFindings( base.findings, head.findings ).filter(
			( finding ) => ! fromTheTheme( finding, base, head )
		);
		for ( const finding of found ) {
			faults.push( { subject, ...finding } );
		}
		// The same on both versions, but it stopped something being looked at, so it did not pass.
		const fresh = new Set( found.map( ( finding ) => finding.key ) );
		const stopped = new Set(
			head.findings
				.filter( ( f ) => f.blocked && ! fresh.has( f.key ) )
				.map( ( f ) => `${ f.where }: ${ f.text }` )
		);
		for ( const why of stopped ) {
			partly.push( { subject, why } );
		}
	}
	const failed = [];
	if ( faults.length ) {
		failed.push( `${ faults.length } new fault(s)` );
	}
	if ( ! checked.includes( baseline ) ) {
		failed.push( `the built-in case (${ baseline }) was not checked` );
	}
	if ( partly.some( ( { subject } ) => subject === baseline ) ) {
		failed.push(
			`the built-in case (${ baseline }) could not be checked in full`
		);
	}
	if ( notChecked.length > results.length * MOST_NOT_CHECKED ) {
		failed.push(
			`${ notChecked.length } of ${ results.length } could not be checked`
		);
	}
	return { faults, notChecked, partly, checked, failed };
}

const cell = ( text ) =>
	String( text ?? '' )
		.replace( /\\/g, '\\\\' )
		.replace( /\|/g, '\\|' )
		.replace( /[\r\n]+/g, ' ' )
		.replace( /</g, '&lt;' );

/**
 * The report a person reads.
 *
 * @param {string} title    What was checked.
 * @param {Object} verdict  From judge().
 * @param {Object} versions Version by theme or plugin name.
 * @return {string} Markdown.
 */
export function report( title, verdict, versions = {} ) {
	const named = ( subject ) =>
		subject
			.split( '+' )
			.map( ( slug ) =>
				versions[ slug ] ? `${ slug } ${ versions[ slug ] }` : slug
			)
			.join( ', ' );
	const lines = [
		`## ${ title }`,
		'',
		verdict.failed.length
			? `**Failed:** ${ verdict.failed.join( '; ' ) }.`
			: `**Passed:** nothing new is wrong on the ${ verdict.checked.length } checked.`,
	];
	if ( verdict.faults.length ) {
		lines.push(
			'',
			'| Theme or plugin | Where | Fault | Seen before / now | Also on an ordinary page |',
			'|---|---|---|---|---|'
		);
		for ( const fault of verdict.faults ) {
			lines.push(
				`| ${ cell( named( fault.subject ) ) } | ${ cell(
					fault.where
				) } | ${ cell( fault.text ) } | ${
					fault.count ? `${ fault.before } / ${ fault.count }` : ''
				} | ${ cell( fault.control ) } |`
			);
		}
	}
	const unchecked = [ ...verdict.notChecked, ...verdict.partly ];
	if ( unchecked.length ) {
		lines.push( '', '**Not checked:**', '' );
		for ( const { subject, why } of unchecked ) {
			lines.push( `- ${ cell( named( subject ) ) }: ${ cell( why ) }` );
		}
	}
	lines.push(
		'',
		`Checked: ${ verdict.checked.map( named ).join( '; ' ) || 'nothing' }.`,
		''
	);
	return lines.join( '\n' );
}
