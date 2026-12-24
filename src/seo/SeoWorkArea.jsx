import { useState, useRef, useEffect } from '@wordpress/element';
import { Button, Notice, TextareaControl } from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';
import ConfirmModal from '../shared/ConfirmModal';
import OutOfCreditsNotice from '../shared/OutOfCreditsNotice';
import { getErrorMessage } from '../shared/errors';
import { useActionError } from '../shared/useActionError';
import { DEFAULT_WEBSITE_URL } from '../shared/constants';
import { SURFACE_ADMIN_SEO } from '../shared/surfaces';

const { websiteUrl = DEFAULT_WEBSITE_URL, settingsUrl = '' } =
	window.plumeData ?? {};

const EMPTY_FIELDS = {
	meta_title: '',
	og_description: '',
	excerpt: '',
	alt_text: '',
};

/**
 * The values saved on the site for a post's SEO fields, empty where there are none.
 *
 * @param {Object} post Post with `plume_seo_status`.
 * @return {Object} Field values keyed as EMPTY_FIELDS.
 */
function savedFields( post ) {
	return Object.fromEntries(
		Object.keys( EMPTY_FIELDS ).map( ( key ) => [
			key,
			post.plume_seo_status?.[ key ]?.value ?? '',
		] )
	);
}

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
 * @param {string}   props.label        Visible label.
 * @param {string}   props.value        Current value.
 * @param {Function} props.onChange     Called with the new string value.
 * @param {number}   [props.limit]      Recommended length; shows a count when set.
 * @param {boolean}  [props.singleLine] Keep the value on one line.
 * @param {boolean}  [props.full]       Span both columns of the grid.
 * @param {string}   [props.hint]       Short note about the value.
 * @param {string}   [props.before]     Value saved on the site that the field would replace; omit when there is none.
 * @return {ReactElement}
 */
function SeoField( {
	label,
	value,
	onChange,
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
		// scrollHeight leaves the borders out.
		el.style.height = `${
			el.scrollHeight + el.offsetHeight - el.clientHeight
		}px`;
	}, [ value ] );

	// Core ties `help` to the field, so a screen reader reads it with the label.
	// It sits inside a paragraph, so each line is a span.
	const help = [
		limit && (
			<span key="count">
				{ value.length > limit
					? sprintf(
							/* translators: 1: number of characters in the field. 2: recommended maximum. */
							__(
								'%1$d characters. Search engines may cut it after %2$d.',
								'plume'
							),
							value.length,
							limit
						)
					: sprintf(
							/* translators: 1: number of characters in the field. 2: recommended maximum. */
							__( '%1$d of %2$d characters', 'plume' ),
							value.length,
							limit
						) }
			</span>
		),
		hint && (
			<span key="hint" className="plume-field-hint">
				{ hint }
			</span>
		),
		before && (
			<span key="before" className="plume-field-before">
				{ sprintf(
					/* translators: %s: the value saved on the site. */
					__( 'On your site now: %s', 'plume' ),
					before
				) }
			</span>
		),
	].filter( Boolean );

	return (
		<TextareaControl
			__nextHasNoMarginBottom
			ref={ ref }
			className={ `plume-field${ full ? ' plume-field--full' : '' }` }
			label={ label }
			rows={ singleLine ? 1 : 3 }
			value={ value }
			help={ help.length > 0 ? help : undefined }
			onChange={ ( next ) =>
				onChange( singleLine ? next.replace( /\r?\n/g, ' ' ) : next )
			}
			onKeyDown={ ( e ) => {
				if ( singleLine && e.key === 'Enter' ) {
					e.preventDefault();
				}
			} }
			placeholder={ __( 'AI will generate this…', 'plume' ) }
		/>
	);
}

/**
 * Work area for generating and applying SEO metadata to a post.
 *
 * Generates meta title, OG description, excerpt, and alt text in one request.
 * The fields start with what is saved on the site. Generating over saved values
 * or an earlier suggestion asks first. After a generation, each field that had a
 * saved value shows it under the suggestion, so the change can be judged before
 * applying. On apply, the list row is patched with updated `plume_seo_status`
 * values and the list shows next steps (or closes the row when it offers none).
 *
 * The starting values are read once, so the list gives each post its own
 * instance (`key={ post.id }`).
 *
 * @param {Object}   props
 * @param {Object}   props.post     WordPress post object; must include `plume_seo_status`.
 * @param {Function} props.onClose  Called when the work area should be dismissed.
 * @param {Function} props.onUpdate Called with a partial post patch after SEO fields are applied.
 * @param {Function} [props.onDone] Called after a successful apply; falls back to `onClose`.
 * @return {ReactElement}
 */
export default function SeoWorkArea( { post, onClose, onUpdate, onDone } ) {
	const [ fields, setFields ] = useState( () => savedFields( post ) );
	// Whether there is something to apply: a saved value or a suggestion.
	const [ hasValues, setHasValues ] = useState( () =>
		Object.values( savedFields( post ) ).some( Boolean )
	);
	// True once Generate has returned a suggestion, so saved values are not
	// shown twice before then.
	const [ generationReturned, setGenerationReturned ] = useState( false );
	const [ confirmReplace, setConfirmReplace ] = useState( false );
	const [ generating, setGenerating ] = useState( false );
	const [ applying, setApplying ] = useState( false );
	const { error, outOfCredits, setError, handle, clear } = useActionError();
	const [ notSaved, setNotSaved ] = useState( [] );
	// What Generate said about the alt text: where it came from, and the suggestion itself.
	const [ altOrigin, setAltOrigin ] = useState( null );

	const setField = ( key ) => ( value ) =>
		setFields( ( f ) => ( { ...f, [ key ]: value } ) );

	// The value saved on the site, not the field's earlier text, so an unsaved
	// edit made before Generate is never shown as the original. Hidden when there
	// is no saved value, and once the field matches it (the AI returned the same
	// text, or "Apply all" saved it and the post prop was patched).
	const beforeFor = ( key ) => {
		const saved = post.plume_seo_status?.[ key ]?.value ?? '';
		return generationReturned && saved && saved !== fields[ key ]
			? saved
			: undefined;
	};

	const generate = async () => {
		setConfirmReplace( false );
		setGenerating( true );
		clear();
		try {
			const data = await apiFetch( {
				path: '/plume/v1/seo/generate',
				method: 'POST',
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
			setHasValues( true );
			// After the request succeeded, so a failed one leaves the preview off.
			setGenerationReturned( true );
		} catch ( e ) {
			handle( e, __( 'Generation failed.', 'plume' ) );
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
				path: '/plume/v1/seo/apply',
				method: 'POST',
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

	return (
		<div className="plume-work-area">
			{ /* Primary until there is something to apply; then "Apply all" is. */ }
			<div className="plume-work-generate">
				<Button
					variant={ hasValues ? 'secondary' : 'primary' }
					size="compact"
					isBusy={ generating }
					disabled={ generating }
					accessibleWhenDisabled
					onClick={ () =>
						hasValues ? setConfirmReplace( true ) : generate()
					}
				>
					{ generating
						? __( 'Generating…', 'plume' )
						: __( 'Generate SEO', 'plume' ) }
				</Button>
			</div>

			{ confirmReplace && (
				<ConfirmModal
					title={ __( 'Write new suggestions?', 'plume' ) }
					confirmLabel={ __( 'Write new', 'plume' ) }
					onConfirm={ generate }
					onCancel={ () => setConfirmReplace( false ) }
				>
					{ __(
						'Plume writes all four fields again. Your site keeps what is saved until you choose Apply all.',
						'plume'
					) }
				</ConfirmModal>
			) }

			<div className="plume-seo-fields-grid">
				<SeoField
					label={ __( 'Meta title', 'plume' ) }
					limit={ 60 }
					singleLine
					value={ fields.meta_title }
					onChange={ setField( 'meta_title' ) }
					before={ beforeFor( 'meta_title' ) }
				/>
				<SeoField
					label={ __( 'OG description', 'plume' ) }
					limit={ 160 }
					singleLine
					value={ fields.og_description }
					onChange={ setField( 'og_description' ) }
					before={ beforeFor( 'og_description' ) }
				/>
				<SeoField
					label={ __( 'Excerpt', 'plume' ) }
					full
					value={ fields.excerpt }
					onChange={ setField( 'excerpt' ) }
					before={ beforeFor( 'excerpt' ) }
				/>
				<SeoField
					label={ __( 'Featured image alt text', 'plume' ) }
					full
					singleLine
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
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ /* Always mounted: screen readers often skip a live region inserted already filled. */ }
			<div
				className="plume-seo-not-saved"
				role="status"
				aria-live="polite"
			>
				{ notSaved.length > 0 && (
					// Silent: the region around it already announces it.
					<Notice
						status="warning"
						isDismissible={ false }
						spokenMessage={ null }
					>
						{ notSaved.map( ( message ) => (
							<p key={ message }>{ message }</p>
						) ) }
					</Notice>
				) }
			</div>

			<div className="plume-work-actions">
				<Button
					variant="tertiary"
					size="compact"
					onClick={ onClose }
					disabled={ applying }
					accessibleWhenDisabled
				>
					{ __( 'Discard', 'plume' ) }
				</Button>
				<Button
					variant={ hasValues ? 'primary' : 'secondary' }
					size="compact"
					isBusy={ applying }
					disabled={ applying || ! hasValues }
					accessibleWhenDisabled
					onClick={ handleApply }
				>
					{ applying
						? __( 'Applying…', 'plume' )
						: __( 'Apply all', 'plume' ) }
				</Button>
			</div>
		</div>
	);
}
