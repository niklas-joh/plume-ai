// @ts-check
/**
 * Small, dependency-free statistics helpers for the #1135 cost harness.
 */

/**
 * Sum of a list of numbers.
 *
 * @param {number[]} xs Values.
 * @return {number} Sum (0 for an empty list).
 */
export function sum( xs ) {
	return xs.reduce( ( total, x ) => total + x, 0 );
}

/**
 * Sample quantile with linear interpolation between order statistics
 * (Hyndman and Fan type 7, the default in R and NumPy).
 *
 * @param {number[]} xs Values (any order).
 * @param {number}   p  Probability in [0, 1].
 * @return {number} The quantile, or NaN for an empty list.
 */
export function quantile( xs, p ) {
	if ( xs.length === 0 ) {
		return NaN;
	}
	if ( p < 0 || p > 1 ) {
		throw new RangeError( `quantile p must be in [0, 1], got ${ p }` );
	}
	const sorted = [ ...xs ].sort( ( a, b ) => a - b );
	const h = ( sorted.length - 1 ) * p;
	const lo = Math.floor( h );
	const hi = Math.ceil( h );
	return sorted[ lo ] + ( h - lo ) * ( sorted[ hi ] - sorted[ lo ] );
}

/**
 * Median (type 7 quantile at 0.5).
 *
 * @param {number[]} xs Values.
 * @return {number} The median, or NaN for an empty list.
 */
export function median( xs ) {
	return quantile( xs, 0.5 );
}

/**
 * Stable key for a tool set: the tool names, sorted and joined.
 *
 * @param {string[]} names Tool names offered on one call.
 * @return {string} Key such as "chat_response,get_post_content".
 */
export function toolSetKey( names ) {
	return [ ...names ].sort().join( ',' );
}

/**
 * A turn's input overhead: the variant's per-call schema cost summed over the
 * calls it made. Each call pays the delta of the tool set it was sent.
 *
 * @param {{ tool_set_key: string }[]} calls       The calls of one turn.
 * @param {Record<string, number>}     deltaBySet  Variant B minus A tokens per tool-set key.
 * @return {number} Extra input tokens for the turn.
 */
export function inputOverheadForTurn( calls, deltaBySet ) {
	return sum(
		calls.map( ( call ) => {
			const delta = deltaBySet[ call.tool_set_key ];
			if ( typeof delta !== 'number' ) {
				throw new Error( `No token delta for tool set "${ call.tool_set_key }"` );
			}
			return delta;
		} )
	);
}
