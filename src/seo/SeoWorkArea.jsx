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

/**
 * The four SEO fields, in screen order, with what each is called in its own
 * buttons. The sentences are whole so they can be translated as they are.
 */
const FIELDS = [
	{
		key: 'meta_title',
		label: __( 'Meta title', 'plume' ),
		limit: 60,
		singleLine: true,
		generateLabel: __( 'Generate meta title', 'plume' ),
		acceptLabel: __( 'Accept meta title', 'plume' ),
		declineLabel: __( 'Decline meta title', 'plume' ),
		savedMessage: __( 'Meta title saved.', 'plume' ),
	},
	{
		key: 'og_description',
		label: __( 'OG description', 'plume' ),
		limit: 160,
		singleLine: true,
		generateLabel: __( 'Generate OG description', 'plume' ),
		acceptLabel: __( 'Accept OG description', 'plume' ),
		declineLabel: __( 'Decline OG description', 'plume' ),
		savedMessage: __( 'OG description saved.', 'plume' ),
	},
	{
		key: 'excerpt',
		label: __( 'Excerpt', 'plume' ),
		full: true,
		generateLabel: __( 'Generate excerpt', 'plume' ),
		acceptLabel: __( 'Accept excerpt', 'plume' ),
		declineLabel: __( 'Decline excerpt', 'plume' ),
		savedMessage: __( 'Excerpt saved.', 'plume' ),
	},
	{
		key: 'alt_text',
		label: __( 'Featured image alt text', 'plume' ),
		full: true,
		singleLine: true,
		generateLabel: __( 'Generate alt text', 'plume' ),
		acceptLabel: __( 'Accept alt text', 'plume' ),
		declineLabel: __( 'Decline alt text', 'plume' ),
		savedMessage: __( 'Alt text saved.', 'plume' ),
	},
];

/**
 * The values saved on the site for a post's SEO fields, empty where there are none.
 *
 * @param {Object} post Post with `plume_seo_status`.
 * @return {Object} Field values keyed by field name.
 */
function savedFields( post ) {
	return Object.fromEntries(
		FIELDS.map( ( { key } ) => [
			key,
			post.plume_seo_status?.[ key ]?.value ?? '',
		] )
	);
}

/**
 * What the fields hold when the area opens: the saved values, and where there is
 * none, text saved earlier that the site no longer shows, ready to apply again.
 *
 * @param {Object} post Post with `plume_seo_status`.
 * @return {Object} Field values keyed by field name.
 */
function startingFields( post ) {
	return Object.fromEntries(
		Object.entries( savedFields( post ) ).map( ( [ key, value ] ) => [
			key,
			value || ( post.plume_seo_status?.[ key ]?.earlier ?? '' ),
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
 * @param {string}   [props.hint]       Short note about the value.
 * @param {string}   [props.before]     Value saved on the site that the field would replace; omit when there is none.
 * @param {boolean}  [props.readOnly]   Set while a reply is due that would replace the text.
 * @return {ReactElement}
 */
function SeoField( {
	label,
	value,
	onChange,
	limit,
	singleLine = false,
	hint,
	before,
	readOnly = false,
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
			className="plume-field"
			label={ label }
			rows={ singleLine ? 1 : 3 }
			value={ value }
			readOnly={ readOnly }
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
 * Work area for generating and saving SEO metadata for a post.
 *
 * "Generate SEO" writes all four fields in one request, and each field can also
 * be written on its own. The fields start with what is saved on the site (or was
 * saved earlier and is no longer shown), and a
 * field that differs from a saved value shows it underneath. Such a field can be
 * accepted (saved on its own, straight away) or declined (put back), and "Apply
 * all" saves every field that differs. Writing over saved values or over text
 * the person typed asks first.
 *
 * Saved rows are patched with updated `plume_seo_status` values. After "Apply
 * all", or "Done" once single fields have been saved, the list shows next steps
 * (or closes the row when it offers none).
 *
 * The starting values are read once, so the list gives each post its own
 * instance (`key={ post.id }`).
 *
 * @param {Object}   props
 * @param {Object}   props.post     WordPress post object; must include `plume_seo_status`.
 * @param {Function} props.onClose  Called when the work area should be dismissed.
 * @param {Function} props.onUpdate Called with a partial post patch after SEO fields are saved.
 * @param {Function} [props.onDone] Called when the person has finished; falls back to `onClose`.
 * @return {ReactElement}
 */
export default function SeoWorkArea( { post, onClose, onUpdate, onDone } ) {
	const [ fields, setFields ] = useState( () => startingFields( post ) );
	// The last text Plume wrote per field, to tell it from what the person typed.
	const [ suggestions, setSuggestions ] = useState( {} );
	// The request in flight: '', 'all', 'apply', 'generate:<key>' or 'accept:<key>'.
	const [ busy, setBusy ] = useState( '' );
	// What is being asked about before it is written over: '', 'all' or a field key.
	const [ confirm, setConfirm ] = useState( '' );
	const { error, outOfCredits, setError, handle, clear } = useActionError();
	// The field the error or out-of-credits notice belongs under; '' for the whole area.
	const [ problemAt, setProblemAt ] = useState( '' );
	const [ notSaved, setNotSaved ] = useState( [] );
	const [ justSaved, setJustSaved ] = useState( {} );
	const [ savedSome, setSavedSome ] = useState( false );
	const [ announcement, setAnnouncement ] = useState( '' );
	// What Generate said about the alt text: where it came from, and the suggestion itself.
	const [ altOrigin, setAltOrigin ] = useState( null );
	const rows = useRef( {} );

	const saved = savedFields( post );
	const differs = ( key ) => fields[ key ] !== saved[ key ];
	// What can be saved. The server never clears a field, so an emptied one is not offered.
	const pending = FIELDS.map( ( { key } ) => key ).filter(
		( key ) => differs( key ) && fields[ key ] !== ''
	);
	const done = onDone ?? onClose;

	const setField = ( key ) => ( value ) => {
		setFields( ( f ) => ( { ...f, [ key ]: value } ) );
		setJustSaved( ( j ) => ( { ...j, [ key ]: false } ) );
	};

	const start = ( what, field = '' ) => {
		setConfirm( '' );
		setBusy( what );
		setProblemAt( field );
		setNotSaved( [] );
		setAnnouncement( '' );
		clear();
	};

	// The button that was pressed goes away, so focus moves to the one that stays.
	const focusRow = ( key ) =>
		rows.current[ key ]
			?.querySelector( '.plume-seo-field__generate' )
			?.focus();

	/**
	 * Ask Plume to write all four fields, or one of them.
	 *
	 * @param {string} [field] Field key; omit for all four.
	 */
	const generate = async ( field = '' ) => {
		start( field ? `generate:${ field }` : 'all', field );
		try {
			const data = await apiFetch( {
				path: '/plume/v1/seo/generate',
				method: 'POST',
				data: {
					post_id: post.id,
					surface: SURFACE_ADMIN_SEO,
					...( field && { field } ),
				},
			} );
			const written = Object.fromEntries(
				( field ? [ field ] : FIELDS.map( ( { key } ) => key ) ).map(
					( key ) => [ key, data[ key ] ?? '' ]
				)
			);
			setFields( ( f ) => ( { ...f, ...written } ) );
			setSuggestions( ( s ) => ( { ...s, ...written } ) );
			setJustSaved( ( j ) =>
				Object.fromEntries(
					Object.entries( j ).filter(
						( [ key ] ) => ! ( key in written )
					)
				)
			);
			if ( 'alt_text' in written ) {
				setAltOrigin( {
					source: data.alt_text_source,
					hasImage: Boolean( data.has_featured_image ),
					suggestion: written.alt_text,
				} );
			}
		} catch ( e ) {
			handle( e, __( 'Generation failed.', 'plume' ) );
		} finally {
			setBusy( '' );
		}
	};

	// Writing over saved values, or over what the person typed, asks first.
	const askToGenerate = () =>
		Object.values( fields ).some( Boolean )
			? setConfirm( 'all' )
			: generate();

	const askToGenerateField = ( key ) => {
		const typed =
			differs( key ) &&
			fields[ key ] !== '' &&
			fields[ key ] !== suggestions[ key ];
		if ( typed ) {
			setConfirm( key );
		} else {
			generate( key );
		}
	};

	/**
	 * Save some fields and patch the list row with what the server says it saved.
	 *
	 * @param {string[]} keys Field keys to send.
	 * @return {Promise<{updated: string[], skipped: Array<string[]>}>} Saved keys, and `[ key, reason ]` pairs.
	 */
	const save = async ( keys ) => {
		const sent = Object.fromEntries(
			keys.map( ( key ) => [ key, fields[ key ] ] )
		);
		const reply = await apiFetch( {
			path: '/plume/v1/seo/apply',
			method: 'POST',
			data: { post_id: post.id, ...sent },
		} );
		const updated = (
			Array.isArray( reply?.updated ) ? reply.updated : []
		).filter( ( key ) => key in sent );

		// The server cleans what it saves (tags go, for one), so show what it kept.
		for ( const key of updated ) {
			sent[ key ] = reply.values?.[ key ] ?? sent[ key ];
		}
		setFields( ( f ) => ( {
			...f,
			...Object.fromEntries(
				updated.map( ( key ) => [ key, sent[ key ] ] )
			),
		} ) );

		// The server never clears a field, so everything else keeps the status it had.
		const status = { ...( post.plume_seo_status ?? {} ) };
		for ( const key of updated ) {
			status[ key ] = { status: 'filled', value: sent[ key ] };
		}
		onUpdate( { id: post.id, plume_seo_status: status } );

		if ( updated.length > 0 ) {
			setSavedSome( true );
		}
		// An older server sends [] for "nothing skipped"; Object.entries() reads both shapes.
		return { updated, skipped: Object.entries( reply?.skipped ?? {} ) };
	};

	const accept = async ( { key, savedMessage } ) => {
		start( `accept:${ key }`, key );
		try {
			const { updated, skipped } = await save( [ key ] );
			if ( updated.includes( key ) ) {
				setJustSaved( ( j ) => ( { ...j, [ key ]: true } ) );
				setAnnouncement( savedMessage );
				focusRow( key );
			} else {
				setError( skippedMessage( key, skipped[ 0 ]?.[ 1 ] ) );
			}
		} catch ( e ) {
			setError( getErrorMessage( e, __( 'Apply failed.', 'plume' ) ) );
		} finally {
			setBusy( '' );
		}
	};

	const decline = ( key ) => {
		setField( key )( saved[ key ] );
		focusRow( key );
	};

	const applyAll = async () => {
		start( 'apply' );
		try {
			const { skipped } = await save( pending );
			if ( skipped.length > 0 ) {
				setNotSaved(
					skipped.map( ( [ field, code ] ) =>
						skippedMessage( field, code )
					)
				);
				return;
			}
			done();
		} catch ( e ) {
			setError( getErrorMessage( e, __( 'Apply failed.', 'plume' ) ) );
		} finally {
			setBusy( '' );
		}
	};

	// Once the user rewrites the suggestion, "suggested from the post" is no longer true.
	const showAltNote =
		altOrigin?.hasImage &&
		altOrigin.source === 'post' &&
		fields.alt_text === altOrigin.suggestion;

	const problem = (
		<>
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
		</>
	);

	const saving = busy === 'apply' || busy.startsWith( 'accept:' );
	let leave = { label: __( 'Close', 'plume' ), onClick: onClose };
	if ( pending.length > 0 ) {
		leave = { label: __( 'Discard', 'plume' ), onClick: onClose };
	} else if ( savedSome ) {
		leave = { label: __( 'Done', 'plume' ), onClick: done };
	}

	return (
		<div className="plume-work-area">
			{ /* Primary until there is something to apply; then "Apply all" is. */ }
			<Button
				variant={ pending.length > 0 ? 'secondary' : 'primary' }
				size="compact"
				isBusy={ busy === 'all' }
				disabled={ busy !== '' }
				accessibleWhenDisabled
				onClick={ askToGenerate }
			>
				{ busy === 'all'
					? __( 'Generating…', 'plume' )
					: __( 'Generate SEO', 'plume' ) }
			</Button>

			{ confirm === 'all' && (
				<ConfirmModal
					title={ __( 'Write new suggestions?', 'plume' ) }
					confirmLabel={ __( 'Write new', 'plume' ) }
					onConfirm={ () => generate() }
					onCancel={ () => setConfirm( '' ) }
				>
					{ __(
						'Plume writes all four fields again. Your site keeps what is saved until you accept a field or choose Apply all.',
						'plume'
					) }
				</ConfirmModal>
			) }
			{ confirm !== '' && confirm !== 'all' && (
				<ConfirmModal
					title={ __( 'Write over your text?', 'plume' ) }
					confirmLabel={ __( 'Write new', 'plume' ) }
					onConfirm={ () => generate( confirm ) }
					onCancel={ () => setConfirm( '' ) }
				>
					{ __(
						'Plume writes this field again. Your site keeps what is saved until you accept it.',
						'plume'
					) }
				</ConfirmModal>
			) }

			<div className="plume-seo-fields-grid">
				{ FIELDS.map( ( field ) => {
					const { key, full } = field;
					const writing = busy === `generate:${ key }`;
					// A reply would overwrite anything typed meanwhile.
					const held =
						writing ||
						busy === 'all' ||
						busy === 'apply' ||
						busy === `accept:${ key }`;
					return (
						<div
							key={ key }
							ref={ ( el ) => ( rows.current[ key ] = el ) }
							className={ `plume-seo-field${
								full ? ' plume-seo-field--full' : ''
							}` }
						>
							<SeoField
								label={ field.label }
								limit={ field.limit }
								singleLine={ field.singleLine }
								value={ fields[ key ] }
								onChange={ setField( key ) }
								readOnly={ held }
								// The value saved on the site, not the field's earlier text,
								// so an unsaved edit is never shown as the original.
								before={
									saved[ key ] && differs( key )
										? saved[ key ]
										: undefined
								}
								hint={
									key === 'alt_text' && showAltNote
										? __(
												'Suggested from the post, not the image. Check it matches the picture.',
												'plume'
											)
										: undefined
								}
							/>
							<div className="plume-seo-field__actions">
								<Button
									variant="tertiary"
									size="compact"
									className="plume-seo-field__generate"
									label={ field.generateLabel }
									isBusy={ writing }
									disabled={ busy !== '' }
									accessibleWhenDisabled
									onClick={ () => askToGenerateField( key ) }
								>
									{ writing
										? __( 'Generating…', 'plume' )
										: __( 'Generate', 'plume' ) }
								</Button>
								{ pending.includes( key ) && (
									<Button
										variant="secondary"
										size="compact"
										label={ field.acceptLabel }
										isBusy={ busy === `accept:${ key }` }
										disabled={ busy !== '' }
										accessibleWhenDisabled
										onClick={ () => accept( field ) }
									>
										{ __( 'Accept', 'plume' ) }
									</Button>
								) }
								{ differs( key ) && (
									<Button
										variant="tertiary"
										size="compact"
										label={ field.declineLabel }
										disabled={ busy !== '' }
										accessibleWhenDisabled
										onClick={ () => decline( key ) }
									>
										{ __( 'Decline', 'plume' ) }
									</Button>
								) }
								{ justSaved[ key ] && ! differs( key ) && (
									<span className="plume-seo-field__saved">
										{ __( 'Saved.', 'plume' ) }
									</span>
								) }
							</div>
							{ problemAt === key && problem }
						</div>
					);
				} ) }
			</div>

			{ problemAt === '' && problem }
			{ /* Always mounted: screen readers often skip a live region inserted already filled. */ }
			<div
				className="screen-reader-text"
				role="status"
				aria-live="polite"
			>
				{ announcement }
			</div>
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
					onClick={ leave.onClick }
					disabled={ saving }
					accessibleWhenDisabled
				>
					{ leave.label }
				</Button>
				<Button
					variant={ pending.length > 0 ? 'primary' : 'secondary' }
					size="compact"
					isBusy={ busy === 'apply' }
					disabled={ busy !== '' || pending.length === 0 }
					accessibleWhenDisabled
					onClick={ applyAll }
				>
					{ busy === 'apply'
						? __( 'Applying…', 'plume' )
						: __( 'Apply all', 'plume' ) }
				</Button>
			</div>
		</div>
	);
}
