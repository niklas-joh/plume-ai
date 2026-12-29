import { useContext, useState } from '@wordpress/element';
import {
	Button,
	ExternalLink,
	Notice,
	RadioControl,
	SelectControl,
	Spinner,
	TextareaControl,
	TextControl,
} from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import { __, _n, sprintf } from '@wordpress/i18n';
import OutOfCreditsNotice from '../shared/OutOfCreditsNotice';
import { getThrottleMessage } from './throttleMessage';
import { isOutOfCreditsError } from '../shared/credits';
import { getErrorMessage } from '../shared/errors';
import { useActionError } from '../shared/useActionError';
import { DEFAULT_WEBSITE_URL } from '../shared/constants';
import { SURFACE_ADMIN_IMAGES } from '../shared/surfaces';
import ImagePreviews from './ImagePreviews';
import { ImageLookContext, lookLabel } from './lookContext';

const {
	websiteUrl = DEFAULT_WEBSITE_URL,
	settingsUrl = '',
	imageProvider,
} = window.plumeData ?? {};

// Images need the chosen AI to be set up; ImagesApp explains this in a notice.
const IMAGE_AI_NOT_READY = imageProvider?.ready === false;

// Plume credits for one picture, 0 when another AI makes them.
const PICTURE_CREDITS = imageProvider?.credits ?? 0;

// What apiFetch rejects with when no answer of the plugin's own came back.
const NO_ANSWER = [ 'fetch_error', 'internal_server_error', 'invalid_json' ];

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
 * How much of a batch failed.
 *
 * @param {number} failed Images that failed.
 * @param {number} asked  Images requested.
 * @return {string} Translated sentence.
 */
const failedLine = ( failed, asked ) =>
	sprintf(
		/* translators: 1: number of images that failed, 2: number of images requested. */
		_n(
			'%1$d of %2$d image failed to generate.',
			'%1$d of %2$d images failed to generate.',
			asked,
			'plume'
		),
		failed,
		asked
	);

/**
 * What the button that makes the images says, with the price when it uses Plume credits.
 *
 * @param {number} credits Credits for all images, 0 for none.
 * @return {string} Translated label.
 */
const generateLabel = ( credits ) =>
	credits
		? sprintf(
				/* translators: %d: Plume credits the pictures use. */
				_n(
					'Generate (%d credit)',
					'Generate (%d credits)',
					credits,
					'plume'
				),
				credits
			)
		: __( 'Generate', 'plume' );

/**
 * Expanded work area for generating and setting a featured image on a post.
 *
 * The prompt can be written from the post, or taken from the alt text SEO wrote
 * for it. Each image is generated in its own request, in parallel, so drafts
 * appear as they arrive. With Plume credits the button names the price, they are
 * asked for one after another, and the first failure ends the batch. Drafts stay out
 * of the media library: only the image chosen with "Set as featured image" is saved
 * there (with its alt text) and set on the post; "Discard" deletes the drafts.
 *
 * The site Look (from ImageLookContext) is named above Generate; the server
 * writes it into the prompt.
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
	const { error, outOfCredits, setError, handle, clear } = useActionError();
	const [ warning, setWarning ] = useState( null );
	// Whether the last failure was a picture's, not the prompt's: the ways out differ.
	const [ drawing, setDrawing ] = useState( false );
	// A note from the server about the images that did come back, such as the shape not being applied.
	const [ notice, setNotice ] = useState( null );

	const { look, presets } = useContext( ImageLookContext );
	// Read here, not at module load: the limit comes from the server's localised data.
	// wp_localize_script() casts top-level scalars to strings, so Number() is needed;
	// a missing or zero value leaves the field uncapped.
	const promptMaxLength =
		Number( window.plumeData?.promptMaxLength ) || undefined;
	const imageSizes = window.plumeData?.imageSizes ?? [];

	const selectedImage = images.find( ( img ) => img.draft_id === selectedId );

	const generating = pending > 0;
	const hasImages = images.length > 0;
	const busy = generating || setting || writing !== null;

	const postTo = ( path, data ) =>
		apiFetch( {
			path: `/plume/v1${ path }`,
			method: 'POST',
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
		} else {
			handle( e, fallback );
		}
	};

	const handleWrite = async ( source ) => {
		setWriting( source );
		setDrawing( false );
		clear();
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
		clear();
		setDrawing( true );
		setWarning( null );
		setNotice( null );
		discardDrafts( images.map( ( img ) => img.draft_id ) );
		setImages( [] );
		setSelectedId( null );
		setPending( count );

		const turnId = newTurnId();
		const generateOne = () =>
			postTo( '/images/generate', {
				prompt,
				aspect_ratio: aspectRatio,
				count: 1,
				post_id: post.id,
				turn_id: turnId,
				surface: SURFACE_ADMIN_IMAGES,
				credits: PICTURE_CREDITS,
			} )
				.then( ( data ) => {
					const drafts = data.images ?? [];
					setImages( ( prev ) => [ ...prev, ...drafts ] );
					if ( data.notice ) {
						setNotice( data.notice );
					}
					return drafts;
				} )
				.finally( () => setPending( ( n ) => n - 1 ) );

		if ( PICTURE_CREDITS ) {
			for ( let made = 0; made < count; made++ ) {
				try {
					await generateOne();
				} catch ( e ) {
					setPending( 0 );
					// It may have been drawn and charged all the same.
					const fallback = __(
						'The picture did not arrive. Check your credits before you try again.',
						'plume'
					);
					if ( NO_ANSWER.includes( e?.code ) ) {
						e = { message: fallback };
					}
					const creditsOut = isOutOfCreditsError( e );
					if ( ! made || creditsOut ) {
						showFailure( e, fallback );
					}
					if ( made ) {
						// One notice above the pictures, unless the credits notice says why.
						const failed = failedLine( count - made, count );
						const why =
							getThrottleMessage( e ) ??
							getErrorMessage( e, fallback );
						setWarning(
							creditsOut ? failed : `${ failed } ${ why }`
						);
					}
					return;
				}
			}
			return;
		}

		const results = await Promise.allSettled(
			Array.from( { length: count }, generateOne )
		);

		const failures = results.filter( ( r ) => r.status === 'rejected' );
		if ( failures.length === results.length ) {
			showFailure(
				failures[ 0 ].reason,
				__( 'Generation failed.', 'plume' )
			);
		} else if ( failures.length ) {
			const failed = failedLine( failures.length, results.length );
			// Part of a batch can meet the hourly limit: say so, or the count reads as a fault.
			const limit = failures
				.map( ( r ) => getThrottleMessage( r.reason ) )
				.find( Boolean );
			setWarning( limit ? `${ failed } ${ limit }` : failed );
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
			<TextareaControl
				__nextHasNoMarginBottom
				label={ __( 'What should the image show?', 'plume' ) }
				placeholder={ __(
					'Describe the image you want to generate…',
					'plume'
				) }
				value={ prompt }
				maxLength={ promptMaxLength }
				onChange={ setPrompt }
				rows={ 4 }
			/>
			<div className="plume-images-source">
				<Button
					variant="secondary"
					size="compact"
					isBusy={ writing === 'post' }
					disabled={ busy }
					accessibleWhenDisabled
					onClick={ () => handleWrite( 'post' ) }
				>
					{ writing === 'post'
						? __( 'Writing…', 'plume' )
						: __( 'Write from post', 'plume' ) }
				</Button>
				{ post.plume_has_alt_brief && (
					<Button
						variant="secondary"
						size="compact"
						isBusy={ writing === 'alt' }
						disabled={ busy }
						accessibleWhenDisabled
						onClick={ () => handleWrite( 'alt' ) }
					>
						{ writing === 'alt'
							? __( 'Loading…', 'plume' )
							: __( 'Use alt text', 'plume' ) }
					</Button>
				) }
			</div>

			<div className="plume-images-options">
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Shape', 'plume' ) }
					value={ aspectRatio }
					options={ ASPECT_RATIOS.map( ( ratio ) => ( {
						value: ratio,
						label: ratio,
					} ) ) }
					onChange={ setAspectRatio }
				/>
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Number of images', 'plume' ) }
					value={ String( count ) }
					options={ Array.from(
						{ length: MAX_IMAGE_COUNT },
						( _, i ) => ( {
							value: String( i + 1 ),
							label: String( i + 1 ),
						} )
					) }
					onChange={ ( value ) => setCount( Number( value ) ) }
				/>
			</div>

			<div className="plume-images-generate-row">
				<p className="plume-images-look">
					{ imageProvider?.ready && (
						<>
							{ imageProvider.viaWordPress
								? sprintf(
										/* translators: %s: AI provider name, e.g. "OpenAI". */
										__(
											'AI: %s, through WordPress',
											'plume'
										),
										imageProvider.label
									)
								: sprintf(
										/* translators: %s: AI provider name, e.g. "OpenAI". */
										__( 'AI: %s', 'plume' ),
										imageProvider.label
									) }
							<br />
						</>
					) }
					{ sprintf(
						/* translators: %s: Look name, e.g. "Editorial illustration". */
						__( 'Look: %s', 'plume' ),
						lookLabel( look, presets ) || __( 'None', 'plume' )
					) }
				</p>
				{ /* Primary until there are images; then "Set as featured image" is. */ }
				<Button
					variant={ hasImages ? 'secondary' : 'primary' }
					size="compact"
					isBusy={ generating }
					disabled={ busy || ! prompt.trim() || IMAGE_AI_NOT_READY }
					accessibleWhenDisabled
					onClick={ handleGenerate }
				>
					{ generating
						? __( 'Generating…', 'plume' )
						: generateLabel( PICTURE_CREDITS * count ) }
				</Button>
			</div>

			{ warning && (
				<Notice status="warning" onRemove={ () => setWarning( null ) }>
					{ warning }
				</Notice>
			) }

			{ notice && (
				<Notice status="info" isDismissible={ false }>
					{ notice }
				</Notice>
			) }

			{ hasImages && (
				<RadioControl
					className="plume-image-choice"
					label={ __( 'Choose an image', 'plume' ) }
					selected={ selectedId }
					options={ images.map( ( img, index ) => ( {
						value: img.draft_id,
						label: (
							<img
								src={ img.url }
								alt={ sprintf(
									/* translators: %d: number of the generated image, from 1. */
									__( 'Image %d', 'plume' ),
									index + 1
								) }
								className="plume-image-thumb"
							/>
						),
						// Outside the label, so following the link does not choose.
						description: (
							<ExternalLink href={ img.url }>
								{ __( 'View full size', 'plume' ) }
							</ExternalLink>
						),
					} ) ) }
					onChange={ setSelectedId }
				/>
			) }

			{ generating && (
				<div className="plume-image-grid" aria-busy="true">
					{ Array.from( { length: pending }, ( _, i ) => (
						<div
							key={ i }
							className="plume-image-pending"
							style={ {
								aspectRatio: aspectRatio.replace( ':', ' / ' ),
							} }
						>
							<Spinner />
							<span>{ __( 'Generating image…', 'plume' ) }</span>
						</div>
					) ) }
				</div>
			) }

			<ImagePreviews
				imageUrl={ selectedImage?.url ?? '' }
				post={ post }
				sizes={ imageSizes }
			/>

			{ hasImages && (
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					className="plume-images-alt"
					label={ __( 'Alt text', 'plume' ) }
					value={ altText }
					maxLength={ ALT_TEXT_MAX_LENGTH }
					onChange={ setAltText }
				/>
			) }

			{ outOfCredits && (
				<OutOfCreditsNotice
					websiteUrl={ websiteUrl }
					screen="images"
					settingsUrl={ settingsUrl }
					pictures={ drawing && PICTURE_CREDITS > 0 }
				/>
			) }
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }

			<div className="plume-work-actions">
				<Button
					variant="tertiary"
					size="compact"
					disabled={ setting || generating }
					accessibleWhenDisabled
					onClick={ handleDiscard }
				>
					{ __( 'Discard', 'plume' ) }
				</Button>
				<Button
					variant={ hasImages ? 'primary' : 'secondary' }
					size="compact"
					isBusy={ setting }
					disabled={ busy || ! selectedId }
					accessibleWhenDisabled
					onClick={ handleSetFeatured }
				>
					{ setting
						? __( 'Setting…', 'plume' )
						: __( 'Set as featured image', 'plume' ) }
				</Button>
			</div>
		</div>
	);
}
