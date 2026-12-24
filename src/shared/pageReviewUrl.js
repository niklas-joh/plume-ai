/**
 * Address of the screen where a page change is reviewed, relative to wp-admin.
 *
 * @param {number|string} postId     Page.
 * @param {string}        [changeId] Waiting change; without it, the earlier versions only.
 * @return {string} Admin address.
 */
export function pageReviewUrl( postId, changeId ) {
	const url = `admin.php?page=plume-page-view&post=${ Number( postId ) }`;
	return changeId
		? `${ url }&change=${ encodeURIComponent( changeId ) }`
		: url;
}
