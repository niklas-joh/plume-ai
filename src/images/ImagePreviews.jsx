import { __, sprintf } from '@wordpress/i18n';
import { toPlainText } from '../shared/PostListTable';

/**
 * Domain of a post's link, for the social card; '' when the link is not a URL.
 *
 * @param {string} link Post permalink.
 * @return {string} Host name, or ''.
 */
function domainOf( link ) {
	try {
		return new URL( link ).hostname;
	} catch {
		return '';
	}
}

/**
 * Previews of the chosen image: the social share card (1.91:1) and the crops
 * the active theme makes of it. Purely informational; nothing is saved.
 *
 * @param {Object} props
 * @param {string} props.imageUrl URL of the selected draft; the component renders nothing without it.
 * @param {Object} props.post     Post with `link` and `title.rendered`.
 * @param {Array}  props.sizes    Theme crops: `[ { name, width, height, position: [ x, y ] } ]`; none hides the crop section.
 * @return {?ReactElement} The previews, or null without an image.
 *
 * @example
 * <ImagePreviews imageUrl={ draft.url } post={ post } sizes={ imageSizes } />
 */
export default function ImagePreviews( { imageUrl, post, sizes = [] } ) {
	if ( ! imageUrl ) {
		return null;
	}

	return (
		<section
			className="plume-image-previews"
			aria-label={ __( 'Previews', 'plume' ) }
		>
			<figure className="plume-preview-social">
				<div
					className="plume-preview-social__box"
					style={ { aspectRatio: '1.91 / 1' } }
				>
					<img
						src={ imageUrl }
						alt=""
						className="plume-preview-social__image"
					/>
				</div>
				<figcaption className="plume-preview-social__text">
					<span className="plume-preview-social__domain">
						{ domainOf( post.link ) }
					</span>
					<span className="plume-preview-social__title">
						{ toPlainText( post.title.rendered ) }
					</span>
					<span className="plume-preview-social__label">
						{ __( 'Social share card', 'plume' ) }
					</span>
				</figcaption>
			</figure>

			{ sizes.length > 0 && (
				<>
					<h3 className="plume-image-previews__heading">
						{ __( 'How your theme crops it', 'plume' ) }
					</h3>
					<div className="plume-preview-crops">
						{ sizes.map( ( size ) => (
							<figure
								key={ size.name }
								className="plume-preview-crop"
								style={ {
									aspectRatio: `${ size.width } / ${ size.height }`,
								} }
							>
								<img
									src={ imageUrl }
									alt=""
									className="plume-preview-crop__image"
									style={ {
										objectPosition: `${ size.position[ 0 ] } ${ size.position[ 1 ] }`,
									} }
								/>
								<figcaption className="plume-preview-crop__caption">
									{ sprintf(
										/* translators: 1: image size name, e.g. "thumbnail". 2: width in pixels. 3: height in pixels. */
										__( '%1$s · %2$d × %3$d', 'plume' ),
										size.name,
										size.width,
										size.height
									) }
								</figcaption>
							</figure>
						) ) }
					</div>
				</>
			) }
		</section>
	);
}
