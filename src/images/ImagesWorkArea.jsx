import { useContext, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Loader2 } from 'lucide-react';
import DOMPurify from 'dompurify';
import OutOfCreditsNotice from '../shared/OutOfCreditsNotice';
import { isOutOfCreditsError } from '../shared/credits';
import { getThrottleMessage } from './throttleMessage';
import { getErrorMessage } from '../shared/errors';
import { DEFAULT_WEBSITE_URL } from '../shared/constants';
import { SURFACE_ADMIN_IMAGES } from '../shared/surfaces';
import ImagePreviews from './ImagePreviews';
import { ImageLookContext, lookLabel } from './lookContext';

const {
	nonce,
	restUrl,
	websiteUrl = DEFAULT_WEBSITE_URL,
	settingsUrl = '',
	imageProvider,
} = window.plumeData ?? {};

// Images need the site's own provider key; ImagesApp explains this in a notice.
const IMAGE_KEY_MISSING = imageProvider?.hasKey === false;

const ASPECT_RATIOS = [ '16:9', '1:1', '4:3', '9:16' ];

// Keep in step with ImagesModule::MAX_IMAGE_COUNT (server caps the request at this).
const MAX_IMAGE_COUNT = 3;

// Keep in step with ImagesModule::ALT_TEXT_MAX_LENGTH (the REST route's maxLength).
const ALT_TEXT_MAX_LENGTH = 250;

/**
 * A shared ID for the parallel requests of one batch, so usage statistics group them.
 *
 * @return {string} A UUIDv4, or '' where the browser has no crypto.randomUUID.
 */
const newTurnId = () =>
	typeof window.crypto?.randomUUID === 'function'
		? window.crypto.randomUUID()
		: '';

/**
 * Expanded work area for generating and setting a featured image on a post.
 *
 * The prompt can be written from the post, or taken from the alt text SEO wrote
 * for it. Each image is generated in its own request, in parallel, so drafts
 * appear as they arrive. Drafts stay out of the media library: only the image
 * chosen with "Set as featured image" is saved there (with its alt text) and set
 * on the post; "Discard" deletes the drafts.
 *
 * The site Look (from ImageLookContext) is named above Generate; the server
 * writes it into the prompt. Aspect ratio and count sit under "Advanced".
 *
 * @param {Object}   props
 * @param {Object}   props.post     WordPress post object; `plume_has_alt_brief` offers "Use alt text".
 * @param {Function} props.onClose  Called when the work area should be dismissed.
 * @param {Function} props.onUpdate Called with a partial post patch after the featured image is set.
 * @param {Function} [props.onDone] Called after the featured image is set; falls back to `onClose`.
 * @return {ReactElement}
 */
export default function ImagesWorkArea( { post, onClose, onUpdate, onDone } ) {
	const [ prompt, setPrompt ] = useState( '' );
	const [ altText, setAltText ] = useState( '' );
	const [ aspectRatio, setAspectRatio ] = useState( '16:9' );
	const [ count, setCount ] = useState( 2 );
	const [ images, setImages ] = useState( [] );
	const [ pending, setPending ] = useState( 0 );
	const [ selectedId, setSelectedId ] = useState( null );
	const [ writing, setWriting ] = useState( null );
	const [ setting, setSetting ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ outOfCredits, setOutOfCredits ] = useState( false );
	const [ warning, setWarning ] = useState( null );
	// A note from the server about the images that did come back, such as the shape not being applied.
	const [ notice, setNotice ] = useState( null );

	const { look, presets } = useContext( ImageLookContext );
	// Read here, not at module load: the limit comes from the server's localised data.
	// wp_localize_script() casts top-level scalars to strings, so Number() is needed;
	// a missing or zero value leaves the field uncapped.
	const promptMaxLength =
		Number( window.plumeData?.promptMaxLength ) || undefined;
	const promptId = `img-prompt-${ post.id }`;
	const imageSizes = window.plumeData?.imageSizes ?? [];

	const selectedImage = images.find( ( img ) => img.draft_id === selectedId );

	const generating = pending > 0;
	const busy = generating || setting || writing !== null;

	const postTo = ( path, data ) =>
		apiFetch( {
			url: `${ restUrl }${ path }`,
			method: 'POST',
			headers: { 'X-WP-Nonce': nonce },
			data,
		} );

	// Best effort: drafts left behind are removed by the daily purge anyway.
	const discardDrafts = ( ids ) => {
		if ( ids.length ) {
			postTo( '/images/discard', { draft_ids: ids } ).catch( () => {} );
		}
	};

	const showFailure = ( e, fallback ) => {
		const throttled = getThrottleMessage( e );
		if ( throttled ) {
			setError( throttled );
		} else if ( isOutOfCreditsError( e ) ) {
			setOutOfCredits( true );
		} else {
			setError( getErrorMessage( e, fallback ) );
		}
	};

	const handleWrite = async ( source ) => {
		setWriting( source );
		setError( null );
		setOutOfCredits( false );
		try {
			const data = await postTo( '/images/prompt', {
				post_id: post.id,
				source,
				surface: SURFACE_ADMIN_IMAGES,
			} );
			setPrompt( data.prompt ?? '' );
			setAltText( data.alt_text ?? '' );
		} catch ( e ) {
			showFailure( e, __( 'Could not write a prompt.', 'plume' ) );
		} finally {
			setWriting( null );
		}
	};

	const handleGenerate = async () => {
		if ( ! prompt.trim() ) {
			return;
		}
		setError( null );
		setOutOfCredits( false );
		setWarning( null );
		setNotice( null );
		discardDrafts( images.map( ( img ) => img.draft_id ) );
		setImages( [] );
		setSelectedId( null );
		setPending( count );

		const turnId = newTurnId();
		const results = await Promise.allSettled(
			Array.from( { length: count }, () =>
				postTo( '/images/generate', {
					prompt,
					aspect_ratio: aspectRatio,
					count: 1,
					post_id: post.id,
					turn_id: turnId,
					surface: SURFACE_ADMIN_IMAGES,
				} )
					.then( ( data ) => {
						const drafts = data.images ?? [];
						setImages( ( prev ) => [ ...prev, ...drafts ] );
						if ( data.notice ) {
							setNotice( data.notice );
						}
						return drafts;
					} )
					.finally( () => setPending( ( n ) => n - 1 ) )
			)
		);

		const failures = results.filter( ( r ) => r.status === 'rejected' );
		if ( failures.length === results.length ) {
			showFailure(
				failures[ 0 ].reason,
				__( 'Generation failed.', 'plume' )
			);
		} else if ( failures.length ) {
			setWarning(
				sprintf(
					/* translators: 1: number of images that failed, 2: number of images requested. */
					_n(
						'%1$d of %2$d image failed to generate.',
						'%1$d of %2$d images failed to generate.',
						results.length,
						'plume'
					),
					failures.length,
					results.length
				)
			);
		}
	};

	const handleSetFeatured = async () => {
		if ( ! selectedId ) {
			return;
		}
		setSetting( true );
		setError( null );
		try {
			const saved = await postTo( '/images/apply', {
				post_id: post.id,
				draft_id: selectedId,
				alt_text: altText.trim(),
				discard: images
					.map( ( img ) => img.draft_id )
					.filter( ( id ) => id !== selectedId ),
			} );
			onUpdate( {
				id: post.id,
				featured_media: saved.attachment_id,
				// The server used up the post's alt brief.
				plume_has_alt_brief: false,
				_embedded: {
					...post._embedded,
					'wp:featuredmedia': [
						{
							source_url: saved.url ?? '',
							alt_text: saved.alt_text ?? '',
							media_details: {
								sizes: {
									thumbnail: {
										source_url:
											saved.thumbnail_url ||
											saved.url ||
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

	const handleDiscard = () => {
		discardDrafts( images.map( ( img ) => img.draft_id ) );
		onClose();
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
				<div className="plume-images-prompt-col">
					<label htmlFor={ promptId } className="plume-field-label">
						{ __( 'What should the image show?', 'plume' ) }
					</label>
					<textarea
						id={ promptId }
						className="plume-prompt-input"
						placeholder={ __(
							'Describe the image you want to generate…',
							'plume'
						) }
						value={ prompt }
						maxLength={ promptMaxLength }
						onChange={ ( e ) => setPrompt( e.target.value ) }
						rows={ 4 }
					/>
					<div className="plume-images-source">
						<button
							className="button"
							onClick={ () => handleWrite( 'post' ) }
							disabled={ busy }
						>
							{ writing === 'post' ? (
								<>
									<Loader2
										size={ 12 }
										className="plume-spin"
									/>{ ' ' }
									{ __( 'Writing…', 'plume' ) }
								</>
							) : (
								__( 'Write from post', 'plume' )
							) }
						</button>
						{ post.plume_has_alt_brief && (
							<button
								className="button"
								onClick={ () => handleWrite( 'alt' ) }
								disabled={ busy }
							>
								{ writing === 'alt' ? (
									<>
										<Loader2
											size={ 12 }
											className="plume-spin"
										/>{ ' ' }
										{ __( 'Loading…', 'plume' ) }
									</>
								) : (
									__( 'Use alt text', 'plume' )
								) }
							</button>
						) }
					</div>
				</div>
			</div>

			<div className="plume-images-generate-row">
				<p className="plume-images-look">
					{ sprintf(
						/* translators: %s: Look name, e.g. "Editorial illustration". */
						__( 'Look: %s', 'plume' ),
						lookLabel( look, presets ) || __( 'None', 'plume' )
					) }
				</p>
				<button
					className="button button-primary"
					onClick={ handleGenerate }
					disabled={ busy || ! prompt.trim() || IMAGE_KEY_MISSING }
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

			<details className="plume-images-advanced">
				<summary>{ __( 'Advanced', 'plume' ) }</summary>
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
							{ Array.from(
								{ length: MAX_IMAGE_COUNT },
								( _, i ) => i + 1
							).map( ( n ) => (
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
				</div>
			</details>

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

			{ notice && <p className="plume-images-note">{ notice }</p> }

			{ ( images.length > 0 || generating ) && (
				<div className="plume-image-grid" aria-busy={ generating }>
					{ images.map( ( img ) => (
						<div
							key={ img.draft_id }
							className={ `plume-image-card${
								selectedId === img.draft_id
									? ' is-selected'
									: ''
							}` }
							onClick={ () => setSelectedId( img.draft_id ) }
							role="button"
							tabIndex={ 0 }
							aria-pressed={ selectedId === img.draft_id }
							onKeyDown={ ( e ) => {
								if ( e.key === 'Enter' || e.key === ' ' ) {
									e.preventDefault();
									setSelectedId( img.draft_id );
								}
							} }
						>
							<img
								src={ img.url }
								alt={ altText || prompt }
								className="plume-image-thumb"
							/>
							{ selectedId === img.draft_id && (
								<span className="plume-selected-badge">
									{ __( '✓ Selected', 'plume' ) }
								</span>
							) }
							<div className="plume-image-footer">
								<span className="plume-image-source">
									{ __( 'Generated', 'plume' ) }
								</span>
								<a
									href={ img.url }
									target="_blank"
									rel="noreferrer"
									onClick={ ( e ) => e.stopPropagation() }
								>
									{ __( 'View →', 'plume' ) }
								</a>
							</div>
						</div>
					) ) }
					{ Array.from( { length: pending }, ( _, i ) => (
						<div
							key={ `pending-${ i }` }
							className="plume-image-card plume-image-card--pending"
							style={ {
								aspectRatio: aspectRatio.replace( ':', ' / ' ),
							} }
						>
							<Loader2 size={ 20 } className="plume-spin" />
							<span className="screen-reader-text">
								{ __( 'Generating image…', 'plume' ) }
							</span>
						</div>
					) ) }
				</div>
			) }

			<ImagePreviews
				imageUrl={ selectedImage?.url ?? '' }
				post={ post }
				sizes={ imageSizes }
			/>

			{ images.length > 0 && (
				<div className="plume-control plume-images-alt">
					<label
						htmlFor={ `img-alt-${ post.id }` }
						className="plume-field-label"
					>
						{ __( 'Alt text', 'plume' ) }
					</label>
					<input
						id={ `img-alt-${ post.id }` }
						type="text"
						className="plume-field-input"
						value={ altText }
						maxLength={ ALT_TEXT_MAX_LENGTH }
						placeholder={ __(
							'Describe the image for people who cannot see it',
							'plume'
						) }
						onChange={ ( e ) => setAltText( e.target.value ) }
					/>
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
				<p className="plume-images-note">
					{ __(
						'Nothing is added to your media library until you choose an image.',
						'plume'
					) }
				</p>
				<button
					className="button"
					onClick={ handleDiscard }
					disabled={ setting || generating }
				>
					{ __( 'Discard', 'plume' ) }
				</button>
				<button
					className="button button-primary"
					onClick={ handleSetFeatured }
					disabled={ busy || ! selectedId }
				>
					{ setting
						? __( 'Setting…', 'plume' )
						: __( '✓ Set as featured image', 'plume' ) }
				</button>
			</div>
		</div>
	);
}
