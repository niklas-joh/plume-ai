import { __ } from '@wordpress/i18n';

/**
 * Card thumbnail for a post: its featured image, or a dashed "No image" box.
 *
 * Reads the thumbnail URL from the embedded `wp:featuredmedia` data, so the
 * parent must request `_embed` in the REST query. The 72 × 44 box suits the
 * medium size best, then the thumbnail, then the full image.
 *
 * @param {Object} props
 * @param {Object} props.post WordPress post object with `featured_media` and `_embedded` set.
 * @return {ReactElement}
 */
export default function ImagesBadge( { post } ) {
	const media = post._embedded?.[ 'wp:featuredmedia' ]?.[ 0 ];
	const sizes = media?.media_details?.sizes;
	const thumbUrl =
		sizes?.medium?.source_url ??
		sizes?.thumbnail?.source_url ??
		media?.source_url;

	if ( post.featured_media && thumbUrl ) {
		return (
			<img src={ thumbUrl } alt="" className="plume-post-card__thumb" />
		);
	}

	return (
		<span className="plume-post-card__thumb plume-post-card__thumb--empty">
			{ __( 'No image', 'plume' ) }
		</span>
	);
}
