import { useState, useRef, useEffect } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __, _x } from '@wordpress/i18n';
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

/** Messages for an SEO field the person is not allowed to edit, by field key. */
const REFUSED_FIELD_MESSAGES = {
	meta_title: __(
		'Meta title not saved: you do not have permission to edit this field.',
		'plume'
	),
	og_description: __(
		'OG description not saved: you do not have permission to edit this field.',
		'plume'
	),
};

/**
 * Message for a field the server did not save, from its reason code.
 *
 * Unknown fields and codes still get a plain message, so this screen copes with
 * reasons added on the server later.
 *
 * @param {string} field Field key from the `skipped` map.
 * @param {string} code  Reason code.
 * @return {string} Translated message.
 */
function skippedMessage( field, code ) {
	if ( code === 'cannot_edit_field' && REFUSED_FIELD_MESSAGES[ field ] ) {
		return REFUSED_FIELD_MESSAGES[ field ];
	}
	if ( field !== 'alt_text' ) {
		return __( 'A field was not saved.', 'plume' );
	}
	switch ( code ) {
		case 'cannot_edit_image':
			return __(
				'Alt text not saved: you do not have permission to edit this image.',
				'plume'
			);
		case 'image_missing':
			return __(
				'Alt text not saved: the featured image could not be found.',
				'plume'
			);
		case 'save_failed':
			return __(
				'Alt text not saved: WordPress did not keep the change. Another plugin may be changing it.',
				'plume'
			);
		default:
			return __( 'Alt text not saved.', 'plume' );
	}
}

/**
 * One SEO field: a textarea that grows to fit its text, so a whole suggestion
 * can be read on a phone instead of scrolling inside a one-line input.
 *
 * Single-line values (meta title, OG description, alt text) wrap visually but
 * never hold a line break: Enter is ignored and pasted breaks become spaces.
 *
 * @param {Object}   props
 * @param {string}   props.id           Field id, tied to the label.
 * @param {string}   props.label        Visible label.
 * @param {string}   props.value        Current value.
 * @param {Function} props.onChange     Called with the new string value.
 * @param {string}   props.className    Field classes.
 * @param {number}   [props.limit]      Recommended length; shows a count when set.
 * @param {boolean}  [props.singleLine] Keep the value on one line.
 * @param {boolean}  [props.full]       Span both columns of the grid.
 * @param {string}   [props.hint]       Short help text shown under the field and read by screen readers.
 * @param {string}   [props.before]     Original value, shown read-only above the field and read by screen readers; omit for no Before row.
 * @return {ReactElement}
 */
function SeoField( {
	id,
	label,
	value,
	onChange,
	className,
	limit,
	singleLine = false,
	full = false,
	hint,
	before,
} ) {
	const ref = useRef( null );

	// Reset to auto first so the box can shrink again when text is removed.
	useEffect( () => {
		const el = ref.current;
		if ( ! el ) {
			return;
		}
		el.style.height = 'auto';
		el.style.height = `${ el.scrollHeight }px`;
	}, [ value ] );

	const isOver = limit && value.length > limit;
	const hintId = hint ? `${ id }-hint` : undefined;
	const beforeId = before ? `${ id }-before` : undefined;
	// Before first, so a screen reader reads the original, then any note.
	const describedBy = [ beforeId, hintId ].filter( Boolean ).join( ' ' );

	return (
		<div className={ `plume-field${ full ? ' plume-field--full' : '' }` }>
			<label htmlFor={ id } className="plume-field-label">
				{ label }
				{ limit && (
					<span
						className={ `plume-char-count${
							isOver ? ' is-over' : ''
						}` }
					>
						{ value.length } / { limit }
					</span>
				) }
			</label>
			{ before && (
				<>
					<p id={ beforeId } className="plume-field-before">
						<span className="plume-field-tag">
							{ _x(
								'Before',
								'original value shown above a suggestion',
								'plume'
							) }
						</span>{ ' ' }
						<span className="plume-field-before__value">
							{ before }
						</span>
					</p>
					<span className="plume-field-tag plume-field-tag--after">
						{ _x(
							'After',
							'suggested value shown in the field below',
							'plume'
						) }
					</span>
				</>
			) }
			<textarea
				id={ id }
				ref={ ref }
				rows={ singleLine ? 1 : 3 }
				className={ className }
				aria-describedby={ describedBy || undefined }
				value={ value }
				onChange={ ( e ) =>
					onChange(
						singleLine
							? e.target.value.replace( /\r?\n/g, ' ' )
							: e.target.value
					)
				}
				onKeyDown={ ( e ) => {
					if ( singleLine && e.key === 'Enter' ) {
						e.preventDefault();
					}
				} }
				placeholder={ __( 'AI will generate this…', 'plume' ) }
			/>
			{ hint && (
				<p id={ hintId } className="plume-field-hint">
					{ hint }
				</p>
			) }
		</div>
	);
}

/**
 * Expanded work area for generating and applying SEO metadata to a post.
 *
 * Generates meta title, OG description, excerpt, and alt text in one request.
 * A re-generate guard (`confirmReplace`) prevents accidental overwrites of
 * already-generated fields. Once a generation has returned, each field that had
 * a saved value shows it read-only above the suggestion (Before / After), so the
 * change can be judged before applying. On apply, the parent table row is
 * patched with updated `plume_seo_status` values and the parent shows next steps
 * (or closes the row when it offers none).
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
	// True once Generate has returned a suggestion. Unlike hasGenerated it is not
	// set by pre-populating saved values, so no Before row shows until then.
	const [ generationReturned, setGenerationReturned ] = useState( false );
	const [ confirmReplace, setConfirmReplace ] = useState( false );
	const [ generating, setGenerating ] = useState( false );
	const [ applying, setApplying ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ outOfCredits, setOutOfCredits ] = useState( false );
	const [ notSaved, setNotSaved ] = useState( [] );
	// What Generate said about the alt text: where it came from, and the suggestion itself.
	const [ altOrigin, setAltOrigin ] = useState( null );

	const yesButtonRef = useRef( null );

	// Pre-populate fields from existing meta values when the row is expanded.
	// Depends on post.id so a different post's expand resets correctly.
	useEffect( () => {
		// A different post starts without a preview, even if this instance is reused.
		setGenerationReturned( false );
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

	const setField = ( key ) => ( value ) =>
		setFields( ( f ) => ( { ...f, [ key ]: value } ) );

	// The value saved on the site is "Before", not the field's earlier text, so an
	// unsaved edit made before Generate is never shown as the original. Hidden when
	// there is no saved value, and once the field matches it (the AI returned the
	// same text, or "Apply all" saved it and the post prop was patched).
	const beforeFor = ( key ) => {
		const saved = post.plume_seo_status?.[ key ]?.value ?? '';
		// `saved !== fields[ key ]` also hides the row when the user manually edits
		// the After textarea back to the saved value — intentional, not a gap.
		return generationReturned && saved && saved !== fields[ key ]
			? saved
			: undefined;
	};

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
			setAltOrigin( {
				source: data.alt_text_source,
				hasImage: Boolean( data.has_featured_image ),
				suggestion: data.alt_text ?? '',
			} );
			setHasGenerated( true );
			// After the request succeeded, so a failed one leaves the preview off.
			setGenerationReturned( true );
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
		setNotSaved( [] );
		try {
			const reply = await apiFetch( {
				url: `${ restUrl }/seo/apply`,
				method: 'POST',
				headers: { 'X-WP-Nonce': nonce },
				data: { post_id: post.id, ...fields },
			} );
			const updated = Array.isArray( reply?.updated )
				? reply.updated
				: [];
			// An older server sends [] for "nothing skipped"; Object.entries() reads both shapes.
			const skipped = Object.entries( reply?.skipped ?? {} );

			// Only what the server says it saved changes. The server never clears a
			// field, so everything else keeps the status it had.
			const status = { ...( post.plume_seo_status ?? {} ) };
			for ( const key of updated ) {
				if ( key in fields ) {
					status[ key ] = { status: 'filled', value: fields[ key ] };
				}
			}
			onUpdate( { id: post.id, plume_seo_status: status } );

			if ( skipped.length > 0 ) {
				setNotSaved(
					skipped.map( ( [ field, code ] ) =>
						skippedMessage( field, code )
					)
				);
				return;
			}
			( onDone ?? onClose )();
		} catch ( e ) {
			setError( getErrorMessage( e, __( 'Apply failed.', 'plume' ) ) );
		} finally {
			setApplying( false );
		}
	};

	// Once the user rewrites the suggestion, "suggested from the post" is no longer true.
	const showAltNote =
		altOrigin?.hasImage &&
		altOrigin.source === 'post' &&
		fields.alt_text === altOrigin.suggestion;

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
				<SeoField
					id="seo-meta-title"
					label={ __( 'Meta title', 'plume' ) }
					limit={ 60 }
					singleLine
					className={ inputClass() }
					value={ fields.meta_title }
					onChange={ setField( 'meta_title' ) }
					before={ beforeFor( 'meta_title' ) }
				/>
				<SeoField
					id="seo-og-desc"
					label={ __( 'OG description', 'plume' ) }
					limit={ 160 }
					singleLine
					className={ inputClass() }
					value={ fields.og_description }
					onChange={ setField( 'og_description' ) }
					before={ beforeFor( 'og_description' ) }
				/>
				<SeoField
					id="seo-excerpt"
					label={ __( 'Excerpt', 'plume' ) }
					full
					className={ inputClass() }
					value={ fields.excerpt }
					onChange={ setField( 'excerpt' ) }
					before={ beforeFor( 'excerpt' ) }
				/>
				<SeoField
					id="seo-alt-text"
					label={ __( 'Featured image alt text', 'plume' ) }
					full
					singleLine
					className={ inputClass() }
					value={ fields.alt_text }
					onChange={ setField( 'alt_text' ) }
					before={ beforeFor( 'alt_text' ) }
					hint={
						showAltNote
							? __(
									'Suggested from the post, not the image. Check it matches the picture.',
									'plume'
								)
							: undefined
					}
				/>
			</div>

			{ outOfCredits && (
				<OutOfCreditsNotice
					websiteUrl={ websiteUrl }
					screen="seo"
					settingsUrl={ settingsUrl }
				/>
			) }
			{ error && <p className="plume-work-error">{ error }</p> }
			{ /* Always mounted: screen readers often skip a live region inserted already filled. */ }
			<div
				className="plume-work-warning plume-seo-not-saved"
				role="status"
				aria-live="polite"
			>
				{ notSaved.map( ( message ) => (
					<p key={ message }>{ message }</p>
				) ) }
			</div>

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
