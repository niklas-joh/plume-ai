import { useState, useRef, useEffect } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import { Loader2 } from 'lucide-react';
import DOMPurify from 'dompurify';
import OutOfCreditsNotice from '../shared/OutOfCreditsNotice';
import { isOutOfCreditsError } from '../shared/credits';
import { getErrorMessage } from '../shared/errors';
import { buildEditUrl } from '../shared/flowLinks';
import { DEFAULT_WEBSITE_URL } from '../shared/constants';
import { SURFACE_ADMIN_SEO } from '../shared/surfaces';

const {
	nonce,
	restUrl,
	websiteUrl = DEFAULT_WEBSITE_URL,
	settingsUrl = '',
} = window.plumeData ?? {};

const EMPTY_FIELDS = {
	meta_title: '',
	og_description: '',
	excerpt: '',
	alt_text: '',
};

/**
 * Expanded work area for generating and applying SEO metadata to a post.
 *
 * Generates meta title, OG description, excerpt, and alt text in one request.
 * A re-generate guard (`confirmReplace`) prevents accidental overwrites of
 * already-generated fields. On apply, the parent table row is patched with
 * updated `plume_seo_status` values and the parent shows next steps (or closes
 * the row when it offers none).
 *
 * @param {Object}   props
 * @param {Object}   props.post     WordPress post object; must include `plume_seo_status`.
 * @param {Function} props.onClose  Called when the work area should be dismissed.
 * @param {Function} props.onUpdate Called with a partial post patch after SEO fields are applied.
 * @param {Function} [props.onDone] Called after a successful apply; falls back to `onClose`.
 * @return {ReactElement}
 */
export default function SeoWorkArea( { post, onClose, onUpdate, onDone } ) {
	const [ fields, setFields ] = useState( EMPTY_FIELDS );
	const [ hasGenerated, setHasGenerated ] = useState( false );
	const [ confirmReplace, setConfirmReplace ] = useState( false );
	const [ generating, setGenerating ] = useState( false );
	const [ applying, setApplying ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ outOfCredits, setOutOfCredits ] = useState( false );

	const yesButtonRef = useRef( null );

	// Pre-populate fields from existing meta values when the row is expanded.
	// Depends on post.id so a different post's expand resets correctly.
	useEffect( () => {
		const status = post?.plume_seo_status;
		if ( ! status ) {
			return;
		}
		const prePopulated = {
			meta_title: status.meta_title?.value ?? '',
			og_description: status.og_description?.value ?? '',
			excerpt: status.excerpt?.value ?? '',
			alt_text: status.alt_text?.value ?? '',
		};
		setFields( prePopulated );
		// Allow "Apply all" when at least one existing meta value is present.
		if ( Object.values( prePopulated ).some( Boolean ) ) {
			setHasGenerated( true );
		}
		// plume_seo_status intentionally excluded: fields should only seed once per
		// post expand, not re-seed on every status update after a partial apply.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ post?.id ] );

	useEffect( () => {
		if ( confirmReplace && yesButtonRef.current ) {
			yesButtonRef.current.focus();
		}
	}, [ confirmReplace ] );

	const editUrl = buildEditUrl( post.id );

	const setField = ( key ) => ( e ) =>
		setFields( ( f ) => ( { ...f, [ key ]: e.target.value } ) );

	const handleGenerate = async () => {
		if ( hasGenerated && ! confirmReplace ) {
			setConfirmReplace( true );
			return;
		}
		setConfirmReplace( false );
		setGenerating( true );
		setError( null );
		setOutOfCredits( false );
		try {
			const data = await apiFetch( {
				url: `${ restUrl }/seo/generate`,
				method: 'POST',
				headers: { 'X-WP-Nonce': nonce },
				data: { post_id: post.id, surface: SURFACE_ADMIN_SEO },
			} );
			setFields( {
				meta_title: data.meta_title ?? '',
				og_description: data.og_description ?? '',
				excerpt: data.excerpt ?? '',
				alt_text: data.alt_text ?? '',
			} );
			setHasGenerated( true );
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

	const handleApply = async () => {
		setApplying( true );
		setError( null );
		try {
			await apiFetch( {
				url: `${ restUrl }/seo/apply`,
				method: 'POST',
				headers: { 'X-WP-Nonce': nonce },
				data: { post_id: post.id, ...fields },
			} );
			// Mirror the { status, value } shape that PHP returns so the in-memory
			// post object stays consistent with fresh REST responses. Use
			// { status: 'empty', value: '' } for cleared fields so the badge
			// reflects the user's deliberate removal rather than the previous state.
			onUpdate( {
				id: post.id,
				plume_seo_status: {
					meta_title: fields.meta_title
						? { status: 'filled', value: fields.meta_title }
						: { status: 'empty', value: '' },
					og_description: fields.og_description
						? { status: 'filled', value: fields.og_description }
						: { status: 'empty', value: '' },
					excerpt: fields.excerpt
						? { status: 'filled', value: fields.excerpt }
						: { status: 'empty', value: '' },
					alt_text: fields.alt_text
						? { status: 'filled', value: fields.alt_text }
						: { status: 'empty', value: '' },
				},
			} );
			( onDone ?? onClose )();
		} catch ( e ) {
			setError( getErrorMessage( e, __( 'Apply failed.', 'plume' ) ) );
		} finally {
			setApplying( false );
		}
	};

	const inputClass = ( base = 'plume-field-input' ) =>
		`${ base }${ hasGenerated ? ' is-generated' : '' }`;

	return (
		<div className="plume-work-area">
			<div className="plume-work-header">
				<span
					className="plume-work-title"
					dangerouslySetInnerHTML={ {
						__html: DOMPurify.sanitize( post.title.rendered ),
					} }
				/>
				<button
					className="button button-primary"
					onClick={ handleGenerate }
					disabled={ generating || confirmReplace }
				>
					{ generating ? (
						<>
							<Loader2 size={ 12 } className="plume-spin" />{ ' ' }
							{ __( 'Generating…', 'plume' ) }
						</>
					) : (
						__( '✦ Generate SEO', 'plume' )
					) }
				</button>
			</div>

			{ confirmReplace && (
				<div
					className="plume-confirm-replace"
					role="alertdialog"
					aria-live="assertive"
					aria-label={ __( 'Replace confirmation', 'plume' ) }
				>
					<span>
						{ __( 'Replace current suggestions?', 'plume' ) }
					</span>
					<button
						className="button button-small"
						onClick={ handleGenerate }
						ref={ yesButtonRef }
					>
						{ __( 'Yes, replace', 'plume' ) }
					</button>
					<button
						className="button button-small"
						onClick={ () => setConfirmReplace( false ) }
					>
						{ __( 'Cancel', 'plume' ) }
					</button>
				</div>
			) }

			<div className="plume-seo-fields-grid">
				<div className="plume-field">
					<label
						htmlFor="seo-meta-title"
						className="plume-field-label"
					>
						{ __( 'Meta title', 'plume' ) }
						<span className="plume-char-count">
							{ fields.meta_title.length } / 60
						</span>
					</label>
					<input
						id="seo-meta-title"
						type="text"
						className={ inputClass() }
						value={ fields.meta_title }
						onChange={ setField( 'meta_title' ) }
						placeholder={ __( 'AI will generate this…', 'plume' ) }
					/>
				</div>

				<div className="plume-field">
					<label htmlFor="seo-og-desc" className="plume-field-label">
						{ __( 'OG description', 'plume' ) }
						<span className="plume-char-count">
							{ fields.og_description.length } / 160
						</span>
					</label>
					<input
						id="seo-og-desc"
						type="text"
						className={ inputClass() }
						value={ fields.og_description }
						onChange={ setField( 'og_description' ) }
						placeholder={ __( 'AI will generate this…', 'plume' ) }
					/>
				</div>

				<div className="plume-field plume-field--full">
					<label htmlFor="seo-excerpt" className="plume-field-label">
						{ __( 'Excerpt', 'plume' ) }
					</label>
					<textarea
						id="seo-excerpt"
						className={ inputClass() }
						value={ fields.excerpt }
						onChange={ setField( 'excerpt' ) }
						placeholder={ __( 'AI will generate this…', 'plume' ) }
						rows={ 3 }
					/>
				</div>

				<div className="plume-field plume-field--full">
					<label htmlFor="seo-alt-text" className="plume-field-label">
						{ __( 'Featured image alt text', 'plume' ) }
					</label>
					<input
						id="seo-alt-text"
						type="text"
						className={ inputClass() }
						value={ fields.alt_text }
						onChange={ setField( 'alt_text' ) }
						placeholder={ __( 'AI will generate this…', 'plume' ) }
					/>
				</div>
			</div>

			{ outOfCredits && (
				<OutOfCreditsNotice
					websiteUrl={ websiteUrl }
					screen="seo"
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
					onClick={ () => {
						setConfirmReplace( false );
						onClose();
					} }
					disabled={ applying }
				>
					{ __( 'Discard', 'plume' ) }
				</button>
				<button
					className="button button-primary"
					onClick={ handleApply }
					disabled={ applying || ! hasGenerated }
				>
					{ applying
						? __( 'Applying…', 'plume' )
						: __( '✓ Apply all', 'plume' ) }
				</button>
			</div>
		</div>
	);
}
