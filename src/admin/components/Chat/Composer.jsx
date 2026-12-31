import { useState, useEffect, useRef } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import {
	ArrowUp,
	Loader2,
	Plus,
	FileText,
	Square,
	PenLine,
	Rows2,
	X,
} from 'lucide-react';
import ContextPicker from './ContextPicker';
import { editorLink } from './chatAddress';

/**
 * Message composer with optional post-context attachment.
 *
 * Submits on Enter (without Shift) or Send button click. Shows a ContextPicker
 * popover when "Add a post" is pressed, and renders an attachment pill while a
 * post is attached.
 *
 * The box takes focus when it appears and keeps it after sending, so a
 * conversation never needs a click back into the field. It stays editable
 * while a reply is on its way (only sending waits), grows with its text up to
 * the CSS max-height, and ignores the Enter that confirms an input-method
 * composition (Japanese, Chinese, Korean), which would otherwise send a
 * half-typed message.
 *
 * While a streamed reply runs, Send becomes Stop: it stays focusable, Enter
 * does not send, and focus returns to the box when the run ends.
 *
 * @param {Object}        props
 * @param {Function}      props.onSend           Called with the trimmed message string when submitted.
 *                                                Returning false keeps it in the box.
 * @param {boolean}       props.isLoading        Blocks sending and shows a spinner while true.
 * @param {boolean}       [props.disabled]       Blocks sending; the box stays editable.
 * @param {boolean}       [props.isRunning]      A streamed reply is running: shows Stop instead of Send.
 * @param {Function}      [props.onStop]         Called when Stop is pressed.
 * @param {Object|null}   props.attachedPost     Currently attached post object (`{ id, title, edit_link }`) or null.
 * @param {Function}      props.onAttach         Called with the selected post object when context is chosen.
 * @param {Function}      props.onDetach         Called when the attachment pill dismiss button is clicked.
 * @param {boolean}       [props.forcePickerOpen] When flipped to true, opens the context picker immediately.
 * @param {Function}      [props.onPickerClose]  Called when the picker is dismissed (allows parent to reset the force flag).
 * @param {string}        [props.initialValue]   Text the box starts with (read once, on mount).
 * @param {?Object}       [props.fill]           `{ text, id }`: put `text` in the box. A new `id` fills it again.
 *                                              Text the person typed is kept on a new line below it.
 * @param {boolean}       [props.focusOnMount]   Put the cursor in the box when it appears. Defaults to true.
 * @param {string}        [props.placeholder]    Hint shown in the empty box.
 * @param {boolean}       [props.hasNoPosts]     The site has no posts, so the picker says so.
 * @param {boolean}       [props.draftsPost]     The next message is drafted into a post: shows its pill.
 * @param {Function}      [props.onRemoveDraft]  Called when that pill's remove button is pressed.
 * @param {?number}       [props.draftCredits]   Price to state under the box, or null to state none.
 * @param {?ReactElement} [props.designControl]  The design button, where the person can make pages.
 * @param {?Object}       [props.picked]         The part picked in the editor, `{ words, label, remove }`.
 * @return {ReactElement}
 *
 * @example
 * <Composer onSend={ send } isLoading={ false } attachedPost={ null } onAttach={ setPost } onDetach={ clear } />
 */
export default function Composer( {
	onSend,
	isLoading,
	disabled = false,
	isRunning = false,
	onStop,
	attachedPost,
	onAttach,
	onDetach,
	forcePickerOpen,
	onPickerClose,
	initialValue = '',
	fill = null,
	focusOnMount = true,
	placeholder = __(
		'Ask anything, or describe what you want to create…',
		'plume'
	),
	hasNoPosts = false,
	draftsPost = false,
	onRemoveDraft,
	draftCredits = null,
	designControl = null,
	picked = null,
} ) {
	const [ value, setValue ] = useState( initialValue );
	const [ showPicker, setShowPicker ] = useState( false );
	const inputRef = useRef( null );
	const addRef = useRef( null );
	// What the last starter left in the box, and the typed text kept in it.
	const filledRef = useRef( { value: '', draft: '' } );

	// Focus on mount rather than with autoFocus: the composer remounts when the
	// home gives way to the conversation, and a ref also lets submit() put the
	// cursor back after sending.
	useEffect( () => {
		if ( ! focusOnMount ) {
			return;
		}
		const el = inputRef.current;
		el?.focus();
		// Text handed over in the address: type on from its end.
		el?.setSelectionRange?.( el.value.length, el.value.length );
		// On mount only: later changes of the prop must not move the cursor.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	// A starter puts its words in the box. Nothing is sent: the person reads,
	// finishes and sends.
	useEffect( () => {
		if ( ! fill ) {
			return;
		}
		// An untouched starter is replaced; anything typed stays, below it.
		const filled = filledRef.current;
		const draft = value === filled.value ? filled.draft : value;
		const next = draft.trim()
			? `${ fill.text.trimEnd() }\n${ draft }`
			: fill.text;
		filledRef.current = { value: next, draft: draft.trim() ? draft : '' };
		setValue( next );
		const el = inputRef.current;
		if ( el ) {
			el.value = next;
			el.focus();
			el.setSelectionRange?.( next.length, next.length );
		}
		// A new id, not new words, asks for another fill.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ fill?.id ] );

	// Grow with the text. Resetting to auto first lets the box shrink again when
	// text is deleted; max-height in CSS caps it and turns on scrolling.
	useEffect( () => {
		const el = inputRef.current;
		if ( ! el ) {
			return;
		}
		el.style.height = 'auto';
		// Nothing to measure while the box is hidden; 0px would stick.
		if ( el.scrollHeight ) {
			el.style.height = `${ el.scrollHeight }px`;
		}
	}, [ value ] );

	// Stop sits where Send was; when the run ends, focus goes back to the box
	// so typing can continue without a click. A person who has moved on, say into
	// the post beside the chat, keeps their place.
	const wasRunningRef = useRef( isRunning );
	useEffect( () => {
		const el = inputRef.current;
		if ( el && wasRunningRef.current && ! isRunning ) {
			const { activeElement, body } = el.ownerDocument;
			const composer = el.closest( '.plume-composer' );
			if (
				activeElement === body ||
				composer?.contains( activeElement )
			) {
				el.focus();
			}
		}
		wasRunningRef.current = isRunning;
	}, [ isRunning ] );

	// Allow a parent to imperatively open the picker (e.g. when a quick action
	// fires but no post is yet attached).
	useEffect( () => {
		if ( forcePickerOpen ) {
			setShowPicker( true );
		}
	}, [ forcePickerOpen ] );

	function handleKeyDown( e ) {
		// keyCode 229: Safari fires the composition-confirming Enter after
		// compositionend, so isComposing alone does not catch it.
		if ( e.nativeEvent?.isComposing || e.keyCode === 229 ) {
			return;
		}
		if ( e.key === 'Enter' && ! e.shiftKey ) {
			e.preventDefault();
			submit();
		}
	}

	function submit() {
		const text = value.trim();
		if ( ! text || isLoading || isRunning || disabled ) {
			return;
		}
		if ( onSend( text ) !== false ) {
			setValue( '' );
		}
		inputRef.current?.focus();
	}

	return (
		<div className="plume-composer">
			{ showPicker && (
				<ContextPicker
					hasNoPosts={ hasNoPosts }
					returnFocusRef={ addRef }
					onSelect={ ( post ) => {
						onAttach( post );
						setShowPicker( false );
						inputRef.current?.focus();
					} }
					onClose={ () => {
						setShowPicker( false );
						onPickerClose?.();
					} }
				/>
			) }
			<div className="plume-composer__box">
				{ attachedPost && (
					<div className="plume-composer__attachment">
						<span className="plume-composer__attachment-pill">
							{ attachedPost.edit_link && (
								<a
									href={ editorLink(
										attachedPost.edit_link
									) }
									target="_blank"
									rel="noopener noreferrer"
									className="plume-composer__attachment-link"
									aria-label={ sprintf(
										/* translators: %s: post title. */
										__(
											'Edit "%s" (opens in new tab)',
											'plume'
										),
										attachedPost.title
									) }
								/>
							) }
							<FileText size={ 11 } strokeWidth={ 1.5 } />
							{ attachedPost.title }
							<button
								className="plume-composer__attachment-dismiss"
								onClick={ onDetach }
								title={ __( 'Remove context', 'plume' ) }
								aria-label={ __( 'Remove context', 'plume' ) }
								type="button"
							>
								<X size={ 10 } strokeWidth={ 2 } />
							</button>
						</span>
					</div>
				) }
				{ picked && (
					<div className="plume-composer__attachment">
						<span className="plume-composer__attachment-pill plume-composer__picked">
							{ picked.label && (
								<Rows2
									size={ 12 }
									strokeWidth={ 2 }
									aria-hidden="true"
								/>
							) }
							<span className="plume-composer__picked-text">
								{ picked.label ??
									sprintf(
										/* translators: %s: the first words of the part picked in the post. */
										__( 'Only change: %s', 'plume' ),
										picked.words
									) }
							</span>
							<button
								className="plume-composer__attachment-dismiss"
								onClick={ () => {
									picked.remove();
									inputRef.current?.focus();
								} }
								title={ __( 'Remove selection', 'plume' ) }
								aria-label={ __( 'Remove selection', 'plume' ) }
								type="button"
							>
								<X size={ 10 } strokeWidth={ 2 } />
							</button>
						</span>
					</div>
				) }
				{ draftsPost && (
					<div className="plume-composer__attachment">
						<span className="plume-composer__attachment-pill plume-composer__starter-pill">
							<PenLine size={ 11 } strokeWidth={ 1.5 } />
							{ __( 'Write a post', 'plume' ) }
							<button
								className="plume-composer__attachment-dismiss plume-composer__starter-dismiss"
								onClick={ () => {
									onRemoveDraft();
									inputRef.current?.focus();
								} }
								title={ __( 'Remove Write a post', 'plume' ) }
								aria-label={ __(
									'Remove Write a post',
									'plume'
								) }
								type="button"
							>
								<X size={ 10 } strokeWidth={ 2 } />
							</button>
						</span>
					</div>
				) }
				<textarea
					ref={ inputRef }
					className="plume-composer__input"
					placeholder={ placeholder }
					aria-label={ __( 'Message', 'plume' ) }
					value={ value }
					rows={ 2 }
					onChange={ ( e ) => setValue( e.target.value ) }
					onKeyDown={ handleKeyDown }
				/>
				<div className="plume-composer__row">
					<div className="plume-composer__tools">
						<Button
							ref={ addRef }
							className="plume-composer__add"
							onClick={ () =>
								setShowPicker( ( prev ) => ! prev )
							}
							aria-expanded={ showPicker }
						>
							<Plus
								size={ 16 }
								strokeWidth={ 1.75 }
								aria-hidden="true"
							/>
							{ __( 'Add a post', 'plume' ) }
						</Button>
						{ designControl }
					</div>
					{ isRunning ? (
						<Button
							variant="secondary"
							className="plume-composer__send plume-composer__stop"
							onClick={ onStop }
							label={ __( 'Stop generating', 'plume' ) }
						>
							<Square size={ 14 } strokeWidth={ 1.5 } />
						</Button>
					) : (
						<Button
							variant="primary"
							className="plume-composer__send"
							onClick={ submit }
							disabled={ ! value.trim() || isLoading || disabled }
							label={ __( 'Send (Enter)', 'plume' ) }
						>
							{ isLoading ? (
								<Loader2
									size={ 16 }
									strokeWidth={ 1.5 }
									className="plume-spinner"
								/>
							) : (
								<ArrowUp size={ 18 } strokeWidth={ 1.75 } />
							) }
						</Button>
					) }
				</div>
			</div>
			{ draftsPost && draftCredits > 0 && (
				<p className="plume-composer__price">
					{ sprintf(
						/* translators: %d: number of credits. */
						_n(
							'Fixed price, %d credit for the draft.',
							'Fixed price, %d credits for the draft.',
							draftCredits,
							'plume'
						),
						draftCredits
					) }
				</p>
			) }
		</div>
	);
}
