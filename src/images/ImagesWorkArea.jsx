import { useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Loader2 } from 'lucide-react';
import DOMPurify from 'dompurify';
import OutOfCreditsNotice from '../shared/OutOfCreditsNotice';
import { isOutOfCreditsError } from '../shared/credits';
import { getErrorMessage } from '../shared/errors';
import { buildEditUrl } from '../shared/flowLinks';
import { DEFAULT_WEBSITE_URL } from '../shared/constants';
import { SURFACE_ADMIN_IMAGES } from '../shared/surfaces';

const {
	nonce,
	restUrl,
	adminUrl = '/wp-admin/',
	websiteUrl = DEFAULT_WEBSITE_URL,
	settingsUrl = '',
	imageProvider,
} = window.plumeData ?? {};

// Images need the site's own provider key; ImagesApp explains this in a notice.
const IMAGE_KEY_MISSING = imageProvider?.hasKey === false;

const ASPECT_RATIOS = [ '16:9', '1:1', '4:3', '9:16' ];

/**
 * Expanded work area for generating and setting a featured image on a post.
 *
 * Sends a generation request to the /images/generate endpoint and renders a
 * selectable grid of results. On confirmation, sets the chosen image as the
 * post's featured media via the post's own REST self-link so the correct
 * post-type endpoint is used regardless of post type. The parent then shows
 * next steps (or closes the row when it offers none).
 *
 * @param {Object}   props
 * @param {Object}   props.post     WordPress post object with `_links.self` populated.
 * @param {Function} props.onClose  Called when the work area should be dismissed.
 * @param {Function} props.onUpdate Called with a partial post patch after the featured image is set.
 * @param {Function} [props.onDone] Called after the featured image is set; falls back to `onClose`.
 * @return {ReactElement}
 */
export default function ImagesWorkArea( { post, onClose, onUpdate, onDone } ) {
	const [ prompt, setPrompt ] = useState( '' );
	const [ aspectRatio, setAspectRatio ] = useState( '16:9' );
	const [ count, setCount ] = useState( 2 );
	const [ images, setImages ] = useState( [] );
	const [ selectedId, setSelectedId ] = useState( null );
	const [ generating, setGenerating ] = useState( false );
	const [ setting, setSetting ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ outOfCredits, setOutOfCredits ] = useState( false );
	const [ warning, setWarning ] = useState( null );

	const editUrl = buildEditUrl( post.id );

	const handleGenerate = async () => {
		if ( ! prompt.trim() ) {
			return;
		}
		setGenerating( true );
		setError( null );
		setOutOfCredits( false );
		setWarning( null );
		setImages( [] );
		setSelectedId( null );
		try {
			const data = await apiFetch( {
				url: `${ restUrl }/images/generate`,
				method: 'POST',
				headers: { 'X-WP-Nonce': nonce },
				data: {
					prompt,
					aspect_ratio: aspectRatio,
					count,
					surface: SURFACE_ADMIN_IMAGES,
				},
			} );
			setImages( data.images ?? [] );
			if ( data.errors?.length ) {
				const failCount = data.errors.length;
				const okCount = data.images?.length ?? 0;
				setWarning(
					sprintf(
						/* translators: 1: number of images that failed, 2: number of images requested. */
						_n(
							'%1$d of %2$d image failed to generate.',
							'%1$d of %2$d images failed to generate.',
							failCount + okCount,
							'plume'
						),
						failCount,
						failCount + okCount
					)
				);
			}
		} catch ( e ) {
			if ( isOutOfCreditsError( e ) ) {
				setOutOfCredits( true );
			} else {
				setError(
					getErrorMessage( e, __( 'Generation failed.', 'plume' ) )
				);
			}
		} finally {
			setGenerating( false );
		}
	};

	const handleSetFeatured = async () => {
		if ( ! selectedId ) {
			return;
		}
		setSetting( true );
		setError( null );
		try {
			const selfHref = post._links?.self?.[ 0 ]?.href;
			if ( ! selfHref ) {
				throw new Error(
					sprintf(
						/* translators: %s: post type slug, e.g. "post". */
						__(
							'Cannot determine the REST endpoint for post type "%s".',
							'plume'
						),
						post.type
					)
				);
			}
			await apiFetch( {
				url: selfHref,
				method: 'POST',
				data: { featured_media: selectedId },
			} );
			const selected = images.find(
				( img ) => img.attachment_id === selectedId
			);
			onUpdate( {
				id: post.id,
				featured_media: selectedId,
				_embedded: {
					...post._embedded,
					'wp:featuredmedia': [
						{
							source_url: selected?.url ?? '',
							media_details: {
								sizes: {
									thumbnail: {
										source_url:
											selected?.thumbnail_url ??
											selected?.url ??
											'',
									},
								},
							},
						},
					],
				},
			} );
			( onDone ?? onClose )();
		} catch ( e ) {
			setError(
				getErrorMessage(
					e,
					__( 'Failed to set featured image.', 'plume' )
				)
			);
		} finally {
			setSetting( false );
		}
	};

	return (
		<div className="plume-work-area">
			<div className="plume-work-header">
				<span
					className="plume-work-title"
					dangerouslySetInnerHTML={ {
						__html: DOMPurify.sanitize( post.title.rendered ),
					} }
				/>
			</div>

			<div className="plume-images-prompt-row">
				<textarea
					className="plume-prompt-input"
					placeholder={ __(
						'Describe the image you want to generate…',
						'plume'
					) }
					value={ prompt }
					onChange={ ( e ) => setPrompt( e.target.value ) }
					rows={ 4 }
				/>
				<div className="plume-images-controls">
					<div className="plume-control">
						<label
							htmlFor="img-aspect-ratio"
							className="plume-field-label"
						>
							{ __( 'Aspect ratio', 'plume' ) }
						</label>
						<select
							id="img-aspect-ratio"
							className="plume-field-input"
							value={ aspectRatio }
							onChange={ ( e ) =>
								setAspectRatio( e.target.value )
							}
						>
							{ ASPECT_RATIOS.map( ( r ) => (
								<option key={ r } value={ r }>
									{ r }
								</option>
							) ) }
						</select>
					</div>
					<div className="plume-control">
						<span className="plume-field-label">
							{ __( 'Count', 'plume' ) }
						</span>
						<div className="plume-count-pills">
							{ [ 1, 2, 3 ].map( ( n ) => (
								<button
									key={ n }
									className={ `plume-pill${
										count === n ? ' is-active' : ''
									}` }
									onClick={ () => setCount( n ) }
								>
									{ n }
								</button>
							) ) }
						</div>
					</div>
					<button
						className="button button-primary"
						onClick={ handleGenerate }
						disabled={
							generating || ! prompt.trim() || IMAGE_KEY_MISSING
						}
					>
						{ generating ? (
							<>
								<Loader2 size={ 12 } className="plume-spin" />{ ' ' }
								{ __( 'Generating…', 'plume' ) }
							</>
						) : (
							__( '✦ Generate', 'plume' )
						) }
					</button>
				</div>
			</div>

			{ warning && (
				<p className="plume-work-warning">
					⚠ { warning }
					<button
						className="plume-dismiss"
						onClick={ () => setWarning( null ) }
					>
						✕
					</button>
				</p>
			) }

			{ images.length > 0 && (
				<div className="plume-image-grid">
					{ images.map( ( img ) => (
						<div
							key={ img.attachment_id }
							className={ `plume-image-card${
								selectedId === img.attachment_id
									? ' is-selected'
									: ''
							}` }
							onClick={ () => setSelectedId( img.attachment_id ) }
							role="button"
							tabIndex={ 0 }
							onKeyDown={ ( e ) =>
								e.key === 'Enter' &&
								setSelectedId( img.attachment_id )
							}
						>
							<img
								src={ img.url }
								alt={ prompt }
								className="plume-image-thumb"
							/>
							{ selectedId === img.attachment_id && (
								<span className="plume-selected-badge">
									{ __( '✓ Selected', 'plume' ) }
								</span>
							) }
							<div className="plume-image-footer">
								<a
									href={ `${ adminUrl }post.php?post=${ img.attachment_id }&action=edit` }
									target="_blank"
									rel="noreferrer"
									onClick={ ( e ) => e.stopPropagation() }
								>
									{ __( 'View →', 'plume' ) }
								</a>
							</div>
						</div>
					) ) }
				</div>
			) }

			{ outOfCredits && (
				<OutOfCreditsNotice
					websiteUrl={ websiteUrl }
					screen="images"
					settingsUrl={ settingsUrl }
				/>
			) }
			{ error && <p className="plume-work-error">{ error }</p> }

			<div className="plume-work-actions">
				<a
					href={ editUrl }
					target="_blank"
					rel="noreferrer"
					className="plume-action-link"
				>
					{ __( 'Edit post →', 'plume' ) }
				</a>
				<button
					className="button"
					onClick={ onClose }
					disabled={ setting }
				>
					{ __( 'Discard', 'plume' ) }
				</button>
				<button
					className="button button-primary"
					onClick={ handleSetFeatured }
					disabled={ setting || ! selectedId }
				>
					{ setting
						? __( 'Setting…', 'plume' )
						: __( '✓ Set as featured image', 'plume' ) }
				</button>
			</div>
		</div>
	);
}
