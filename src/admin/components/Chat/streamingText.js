/**
 * Split a reply that is still streaming into the part that is settled and the
 * paragraph still being written.
 *
 * The settled part ends at the last blank line outside an open code fence, so
 * it only changes when a paragraph is finished. Rendering it as Markdown (and
 * the tail as plain text) parses the reply once per paragraph instead of on
 * every flush, which keeps long replies smooth.
 *
 * @param {string} text Reply text received so far.
 * @return {{settled: string, tail: string}} Settled Markdown, and the plain-text tail.
 *
 * @example
 * splitStreamingText( 'First.\n\nSecond, half wri' );
 * // { settled: 'First.', tail: 'Second, half wri' }
 */
export function splitStreamingText( text ) {
	const value = typeof text === 'string' ? text : '';
	let cut = value.lastIndexOf( '\n\n' );
	while ( cut > 0 ) {
		const fences = ( value.slice( 0, cut ).match( /^\s*```/gm ) || [] )
			.length;
		// An odd count means the blank line sits inside a code block. Only backtick
		// fences are counted, as the model writes; a `~~~` block may split early
		// until the reply lands and renders whole.
		if ( fences % 2 === 0 ) {
			return {
				settled: value.slice( 0, cut ),
				tail: value.slice( cut ).replace( /^\n+/, '' ),
			};
		}
		cut = value.lastIndexOf( '\n\n', cut - 1 );
	}
	return { settled: '', tail: value };
}
