/**
 * Find the next post after `currentId` that matches `predicate`, wrapping once.
 *
 * Scans the full, already-sorted list rather than the visible page, so "next"
 * keeps working when the current post has just left the active filter.
 *
 * @param {Array}    posts     Sorted post objects (PostListTable order: modified desc).
 * @param {number}   currentId Post just finished.
 * @param {Function} predicate `( post ) => boolean`.
 * @return {?Object} Next matching post, never the current one; null when none.
 */
export function findNextPost( posts, currentId, predicate ) {
	const start = posts.findIndex( ( p ) => p.id === currentId ) + 1;
	for ( let i = 0; i < posts.length; i++ ) {
		const post = posts[ ( start + i ) % posts.length ];
		if ( post.id !== currentId && predicate( post ) ) {
			return post;
		}
	}
	return null;
}
