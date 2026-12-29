/**
 * Works out which parts of a new draft the last request changed.
 */
import { lcsTokens } from '../../../shared/diff/computeDiff';

/**
 * The runs of parts that are new or different in the next version.
 *
 * Whole parts are compared, so a change of one word marks its paragraph. A part
 * that was only removed leaves nothing to mark. When more than half of the draft
 * is different, marking it would point at nothing in particular.
 *
 * @param {string[]} before Parts of the version on screen, in order.
 * @param {string[]} after  Parts of the version replacing it.
 * @return {Array<number[]>} `[ first, last ]` part numbers of the new version, one pair for each run.
 *
 * @example
 * changedRuns( [ 'a', 'b', 'c' ], [ 'a', 'x', 'c' ] ); // [ [ 1, 1 ] ]
 */
export function changedRuns( before, after ) {
	const runs = [];
	let number = 0;
	let changed = 0;

	for ( const { type } of lcsTokens( before, after ) ) {
		if ( type === 'remove' ) {
			continue;
		}
		if ( type === 'add' ) {
			const last = runs[ runs.length - 1 ];
			if ( last && last[ 1 ] === number - 1 ) {
				last[ 1 ] = number;
			} else {
				runs.push( [ number, number ] );
			}
			changed++;
		}
		number++;
	}

	return changed * 2 > after.length ? [] : runs;
}
