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
			<textarea
				id={ id }
				ref={ ref }
				rows={ singleLine ? 1 : 3 }
				className={ className }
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
		</div>
	);
}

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

	const setField = ( key ) => ( value ) =>
		setFields( ( f ) => ( { ...f, [ key ]: value } ) );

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
				<SeoField
					id="seo-meta-title"
					label={ __( 'Meta title', 'plume' ) }
					limit={ 60 }
					singleLine
					className={ inputClass() }
					value={ fields.meta_title }
					onChange={ setField( 'meta_title' ) }
				/>
				<SeoField
					id="seo-og-desc"
					label={ __( 'OG description', 'plume' ) }
					limit={ 160 }
					singleLine
					className={ inputClass() }
					value={ fields.og_description }
					onChange={ setField( 'og_description' ) }
				/>
				<SeoField
					id="seo-excerpt"
					label={ __( 'Excerpt', 'plume' ) }
					full
					className={ inputClass() }
					value={ fields.excerpt }
					onChange={ setField( 'excerpt' ) }
				/>
				<SeoField
					id="seo-alt-text"
					label={ __( 'Featured image alt text', 'plume' ) }
					full
					singleLine
					className={ inputClass() }
					value={ fields.alt_text }
					onChange={ setField( 'alt_text' ) }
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
