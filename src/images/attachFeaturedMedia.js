import apiFetch from '@wordpress/api-fetch';

/** The most media items WordPress returns in one request. */
const CHUNK_SIZE = 100;

/**
 * One batch of featured images, or none when the request fails, so a failure
 * costs only that batch its thumbnails and never the list.
 *
 * `media_details` is asked for whole: WordPress leaves it out altogether when
 * only a part of it, such as `media_details.sizes`, is named. `private` is
 * listed so an image the person may read is not treated as missing.
 *
 * @param {number[]} ids Attachment ids, at most CHUNK_SIZE.
 * @return {Promise<Object[]>} Media objects.
 */
const fetchChunk = ( ids ) =>
	apiFetch( {
		path: `/wp/v2/media?per_page=${ CHUNK_SIZE }&status=inherit,private&include=${ ids.join(
			','
		) }&_fields=id,source_url,media_details`,
	} ).catch( ( err ) => {
		// eslint-disable-next-line no-console -- The list carries on, so leave a trace for whoever debugs a missing thumbnail.
		console.warn( 'attachFeaturedMedia: batch fetch failed', err );
		return [];
	} );

/**
 * Adds each post's featured image as `_embedded['wp:featuredmedia']`, fetched
 * in batches. This replaces `_embed` on the list request, which made WordPress
 * run a separate internal request for every related item of every post.
 *
 * @param {Object[]} posts Posts with `featured_media`.
 * @return {Promise<Object[]>} The posts; those whose image was not found are unchanged.
 */
export default async function attachFeaturedMedia( posts ) {
	const ids = [
		...new Set( posts.map( ( p ) => p.featured_media ).filter( Boolean ) ),
	];
	const chunks = [];
	for ( let i = 0; i < ids.length; i += CHUNK_SIZE ) {
		chunks.push( ids.slice( i, i + CHUNK_SIZE ) );
	}

	const media = ( await Promise.all( chunks.map( fetchChunk ) ) ).flat();
	const byId = new Map( media.map( ( item ) => [ item.id, item ] ) );

	return posts.map( ( post ) =>
		byId.has( post.featured_media )
			? {
					...post,
					_embedded: {
						...post._embedded,
						'wp:featuredmedia': [ byId.get( post.featured_media ) ],
					},
				}
			: post
	);
}
