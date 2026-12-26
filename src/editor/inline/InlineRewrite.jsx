import { useEffect, useReducer, useRef, useState } from '@wordpress/element';
import { useRegistry, useSelect } from '@wordpress/data';
import { BlockControls } from '@wordpress/block-editor';
import {
	Button,
	Notice,
	Popover,
	Spinner,
	TextControl,
	ToolbarButton,
	ToolbarGroup,
} from '@wordpress/components';
import { speak } from '@wordpress/a11y';
import { __ } from '@wordpress/i18n';
import InlineDiff from '../../shared/diff/InlineDiff';
import { htmlToText } from '../../shared/diff/htmlToText';
import MarkdownContent from '../../shared/MarkdownContent';
import OutOfCreditsNotice from '../../shared/OutOfCreditsNotice';
import PlumeLogo from '../../shared/PlumeLogo';
import { isOutOfCreditsError } from '../../shared/credits';
import { getErrorMessage } from '../../shared/errors';
import { ADAPTERS, hasInlineFormatting, sanitiseInline } from './blockAdapters';
import {
	askAboutBlock,
	buildPrompt,
	cleanTyped,
	FIXED_INSTRUCTIONS,
	FIXED_SLUGS,
	MAX_PROMPT_LENGTH,
	parseReply,
} from './blockRequest';
import './inline-rewrite.css';

// Message replies are Markdown from the model: only this much is rendered.
const MESSAGE_TAGS = [
	'p',
	'strong',
	'em',
	'ul',
	'ol',
	'li',
	'code',
	'a',
	'br',
];

const MAX_INSTRUCTION_LENGTH = 500;
const MAX_COMMENT_LENGTH = 300;
// Each refinement is one more charged chat call; this bounds one open popover.
const MAX_REFINEMENTS = 5;

const MESSAGE_FALLBACK = __(
	'Plume replied with a message instead of a change, so nothing was changed.',
	'plume'
);

const FIXED_LABELS = {
	rewrite: __( 'Rewrite', 'plume' ),
	shorten: __( 'Make it shorter', 'plume' ),
	elaborate: __( 'Elaborate', 'plume' ),
};

// Derived from FIXED_SLUGS so adding a new fixed action only requires touching blockRequest.js.
const FIXED_ACTIONS = FIXED_SLUGS.map( ( slug ) => ( {
	slug,
	label: FIXED_LABELS[ slug ] ?? slug,
} ) );

const INITIAL_STATE = {
	status: 'closed',
	text: '',
	before: '',
	after: '',
	error: null,
	message: '',
	// Instruction line of the current request, reused by Refine.
	instruction: '',
	// Refinements started in this open popover (failed and abandoned ones count).
	round: 0,
	comment: '',
	// The view to return to when a refinement is abandoned or fails.
	resume: null,
	// True when the preview shows a refined proposal (announced once).
	updated: false,
	// Plume's reply to a refinement that was not a change; shown under the proposal.
	note: '',
	// Text announced once by the polite status region (cleared by the next action).
	announce: '',
};

/**
 * Snapshot of the view a refinement started from.
 *
 * @param {Object} state Reducer state.
 * @return {Object} The fields needed to show that view again.
 */
const viewOf = ( state ) => ( {
	status: state.status,
	after: state.after,
	message: state.message,
	updated: state.updated,
} );

/**
 * State machine for one block: closed, composing, loading, preview, message or error.
 *
 * @param {Object} state  Current state.
 * @param {Object} action Action with a `type` and its payload.
 * @return {Object} Next state.
 */
function reducer( state, action ) {
	switch ( action.type ) {
		case 'open':
			return { ...state, status: 'composing', error: null };
		case 'text':
			return { ...state, text: action.text };
		case 'comment':
			return { ...state, comment: action.comment, announce: '' };
		case 'loading':
			return {
				...state,
				status: 'loading',
				before: action.before,
				instruction: action.instruction,
				error: null,
				resume: null,
			};
		case 'refine':
			return {
				...state,
				status: 'loading',
				round: state.round + 1,
				// The comment was sent; the field starts empty for the next one.
				comment: '',
				note: '',
				announce: '',
				resume: viewOf( state ),
				error: null,
			};
		case 'preview':
			return {
				...state,
				status: 'preview',
				after: action.after,
				resume: null,
				updated: Boolean( action.updated ),
				note: '',
				announce: '',
			};
		case 'note':
			// A reply to a refinement that is not a change goes under the proposal
			// it was about; the proposal, diff and Accept stay as they were.
			return {
				...state,
				...state.resume,
				status: 'preview',
				resume: null,
				updated: false,
				note: action.message,
				announce: action.message,
				error: null,
			};
		case 'message':
			return {
				...state,
				status: 'message',
				message: action.message,
			};
		case 'error':
			return { ...state, status: 'error', error: action.error };
		case 'restore':
			// Back to the view a refinement started from; the round is not refunded.
			return state.resume
				? {
						...state,
						...state.resume,
						resume: null,
						error: null,
						note: '',
						announce: '',
					}
				: state;
		case 'retry':
			return state.resume
				? {
						...state,
						...state.resume,
						resume: null,
						error: null,
						note: '',
						announce: '',
					}
				: {
						...state,
						status: 'composing',
						error: null,
						note: '',
						announce: '',
					};
		case 'close':
			return {
				...INITIAL_STATE,
				text: action.keepText ? state.text : '',
			};
		default:
			return state;
	}
}

/**
 * Ask Plume in the block toolbar: ask, preview the change, accept or reject.
 *
 * Wraps a block's edit component. The state and the request live here, not in
 * the toolbar UI, so deselecting the block hides the popover but keeps the
 * state: a reply that arrives meanwhile is still there on reselect. Nothing is
 * written to the block until Accept, and Accept re-reads the live block first
 * so a change made in the meantime is never overwritten.
 *
 * The request itself runs in a throwaway conversation (see askAboutBlock) with
 * no post link. "Stop waiting" only ignores the reply: the server call cannot
 * be cancelled and is still charged.
 *
 * @param {Object}      props
 * @param {Function}    props.BlockEdit The block's own edit component.
 * @param {Object}      props.blockProps Props the editor passed to BlockEdit.
 * @return {ReactElement} The block, plus the toolbar button and popover while selected.
 */
export default function InlineRewrite( { BlockEdit, blockProps } ) {
	const { name, clientId, isSelected } = blockProps;
	const adapter = ADAPTERS[ name ];
	const registry = useRegistry();
	const [ state, dispatch ] = useReducer( reducer, INITIAL_STATE );
	const [ anchor, setAnchor ] = useState( null );
	// Bumped to ignore the reply of a request the author gave up on.
	const requestToken = useRef( 0 );

	useEffect(
		() => () => {
			requestToken.current += 1;
		},
		[]
	);

	const isEmpty = useSelect(
		( select ) =>
			htmlToText(
				adapter.read(
					select( 'core/block-editor' ).getBlock( clientId )
				)
			).trim() === '',
		[ clientId, adapter ]
	);

	const readLiveBlock = () =>
		registry.select( 'core/block-editor' ).getBlock( clientId );

	const close = ( keepText = false ) => {
		requestToken.current += 1;
		dispatch( { type: 'close', keepText } );
		anchor?.focus();
	};

	/**
	 * Turns text that may become the proposal into the next state.
	 *
	 * Only parsed rewrite text (a complete marked pair) ever gets here; unmarked
	 * reply text is never proposed. It is sanitised, compared with the original
	 * and validated before any preview exists. Nothing here touches the block.
	 *
	 * @param {string}  text    Candidate replacement.
	 * @param {string}  before  The original block content.
	 * @param {boolean} updated Whether this is a refined proposal.
	 * @return {Object} The action to dispatch; throws when the text is unusable.
	 */
	function proposalAction( text, before, updated ) {
		const after = sanitiseInline( text, adapter.lists );
		if (
			htmlToText( after ).trim() !== '' &&
			htmlToText( after ).trim() === htmlToText( before ).trim()
		) {
			return {
				type: 'message',
				message: __(
					'Plume suggested no change to this text.',
					'plume'
				),
			};
		}
		if ( ! adapter.validate( after ) ) {
			throw new Error(
				__(
					'Plume’s reply could not be used. Please try again.',
					'plume'
				)
			);
		}
		return { type: 'preview', after, updated };
	}

	/**
	 * Sends one request and turns the reply into the next state. Shared by the
	 * first ask and Refine, so both parse, sanitise and validate identically.
	 *
	 * @param {Object}  args
	 * @param {Object}  args.start   Action that starts the request (shows loading).
	 * @param {string}  args.prompt  Full prompt.
	 * @param {string}  args.before  Original block content.
	 * @param {boolean} args.updated Whether the reply is a refinement.
	 * @param {boolean} [args.fromPreview] A refinement started from a proposal, so a
	 *                                    reply that is not a change becomes a note under it.
	 * @param {boolean} [args.fromPreview] Whether a refinement started from a proposal,
	 *                                    so a non-change reply becomes a note under it.
	 */
	async function request( { start, prompt, before, updated, fromPreview } ) {
		requestToken.current += 1;
		const token = requestToken.current;
		dispatch( start );
		try {
			const reply = await askAboutBlock( {
				title: __( 'Ask Plume', 'plume' ),
				prompt,
			} );
			if ( token !== requestToken.current ) {
				return;
			}
			const parsed = parseReply( reply );
			if ( parsed.kind === 'message' ) {
				dispatch( {
					type: fromPreview ? 'note' : 'message',
					message:
						parsed.text ||
						( parsed.reason === 'cutoff'
							? __(
									'Plume’s reply was cut off. Try again.',
									'plume'
								)
							: MESSAGE_FALLBACK ),
				} );
				return;
			}
			const next = proposalAction( parsed.text, before, updated );
			dispatch(
				fromPreview && next.type === 'message'
					? { ...next, type: 'note' }
					: next
			);
		} catch ( e ) {
			if ( token === requestToken.current ) {
				dispatch( { type: 'error', error: e } );
			}
		}
	}

	function ask( instruction ) {
		const before = adapter.read( readLiveBlock() );
		if ( htmlToText( before ).trim() === '' ) {
			return;
		}
		if ( before.length > MAX_PROMPT_LENGTH ) {
			// Same guard as Refine: nothing is sent, so nothing is charged.
			dispatch( { type: 'loading', before, instruction } );
			dispatch( {
				type: 'error',
				error: new Error(
					__(
						'This text is too long for Ask Plume. Try a shorter block.',
						'plume'
					)
				),
			} );
			return;
		}
		request( {
			start: { type: 'loading', before, instruction },
			prompt: buildPrompt( {
				instruction,
				content: before,
				format: adapter.format,
			} ),
			before,
			updated: false,
		} );
	}

	const askFixed = ( action ) => ask( FIXED_INSTRUCTIONS[ action.slug ] );

	const askFreeText = ( event ) => {
		event.preventDefault();
		const instruction = cleanTyped( state.text, MAX_INSTRUCTION_LENGTH );
		if ( ! instruction ) {
			return;
		}
		ask(
			`Apply this instruction to the following content: "${ instruction }".`
		);
	};

	const proposal = state.status === 'preview' ? state.after : '';
	// The proposal only counts while one is shown (not in the message view).
	const tooLongToRefine =
		state.before.length + proposal.length > MAX_PROMPT_LENGTH;

	const refine = ( event ) => {
		event.preventDefault();
		const comment = cleanTyped( state.comment, MAX_COMMENT_LENGTH );
		if ( ! comment || tooLongToRefine || state.round >= MAX_REFINEMENTS ) {
			return;
		}
		// The original (state.before) is kept; the live block is not read here.
		request( {
			start: { type: 'refine' },
			prompt: buildPrompt( {
				instruction: state.instruction,
				content: state.before,
				format: adapter.format,
				proposal,
				comment,
			} ),
			before: state.before,
			updated: true,
			fromPreview: state.status === 'preview',
		} );
	};

	const accept = () => {
		const live = readLiveBlock();
		if ( ! live || adapter.read( live ) !== state.before ) {
			dispatch( {
				type: 'error',
				error: new Error(
					__(
						'The block changed while Plume was working. Ask again.',
						'plume'
					)
				),
			} );
			return;
		}
		try {
			adapter.write(
				clientId,
				state.after,
				registry.dispatch( 'core/block-editor' )
			);
		} catch ( e ) {
			dispatch( { type: 'error', error: e } );
			return;
		}
		close();
		speak( __( 'Change accepted.', 'plume' ) );
	};

	// Abandons the request: a refinement returns to the view it started from, the
	// first ask closes. Either way the late reply is ignored (the call is still charged).
	const stopWaiting = () => {
		if ( state.resume ) {
			requestToken.current += 1;
			dispatch( { type: 'restore' } );
		} else {
			close( true );
		}
	};

	const toolbarLabel = isEmpty
		? __( 'Ask Plume (this block has no text yet)', 'plume' )
		: __( 'Ask Plume', 'plume' );

	const showPopover = isSelected && state.status !== 'closed';
	const isOpen = state.status !== 'closed';
	// This component renders for every block on every change, so the content is only
	// read while a view that shows the warning is open.
	const losesContent =
		showPopover &&
		[ 'composing', 'preview' ].includes( state.status ) &&
		adapter.loses( readLiveBlock() );

	return (
		<>
			<BlockEdit { ...blockProps } />
			{ isSelected && (
				<BlockControls group="block">
					<ToolbarGroup>
						<ToolbarButton
							ref={ setAnchor }
							className="plume-inline-rewrite__toggle"
							icon={ <PlumeLogo mono /> }
							label={ toolbarLabel }
							aria-haspopup="dialog"
							aria-expanded={ isOpen }
							aria-disabled={ isEmpty }
							isPressed={ isOpen }
							onClick={ () => {
								if ( isEmpty ) {
									return;
								}
								if ( isOpen ) {
									close( true );
								} else {
									dispatch( { type: 'open' } );
								}
							} }
						/>
					</ToolbarGroup>
				</BlockControls>
			) }
			{ showPopover && (
				<Popover
					anchor={ anchor }
					className="plume-inline-rewrite"
					placement="bottom-start"
					// Keeps the popover on screen where the toolbar button sits
					// too far along a narrow screen to open beside it. `resize`
					// stays on (core advises against the pair): without it a long
					// preview covers the toolbar button on a short screen.
					shift
					focusOnMount="firstElement"
					onClose={ () => close( true ) }
					onFocusOutside={ ( event ) => {
						// Clicking the toolbar button toggles; do not close first.
						if ( ! anchor?.contains( event?.relatedTarget ) ) {
							close( true );
						}
					} }
				>
					<div
						className="plume-inline-rewrite__content"
						role="dialog"
						aria-label={ __( 'Ask Plume', 'plume' ) }
					>
						{ /* One polite region, in the DOM before any text is put in it,
						so screen readers announce the working and message states once. */ }
						<div
							className="plume-inline-rewrite__live"
							role="status"
						>
							{ state.status === 'loading' && (
								<span className="plume-inline-rewrite__working">
									<Spinner />
									{ __( 'Working…', 'plume' ) }
								</span>
							) }
							{ state.status === 'message' && (
								<MarkdownContent
									className="plume-inline-rewrite__message-text"
									content={ state.message }
									allowedTags={ MESSAGE_TAGS }
								/>
							) }
							{ state.status === 'preview' && state.announce && (
								<span className="screen-reader-text">
									{ state.announce.replace( /[*_`#]/g, '' ) }
								</span>
							) }
							{ state.status === 'preview' && state.updated && (
								<span className="screen-reader-text">
									{ __( 'Proposal updated.', 'plume' ) }
								</span>
							) }
						</div>
						{ state.status === 'composing' && (
							<Composing
								state={ state }
								dispatch={ dispatch }
								onFixed={ askFixed }
								onSubmit={ askFreeText }
								losesContent={ losesContent }
							/>
						) }
						{ state.status === 'loading' && (
							<LoadingView onStop={ stopWaiting } />
						) }
						{ state.status === 'message' && (
							<MessageView
								state={ state }
								tooLong={ tooLongToRefine }
								onRetry={ () => dispatch( { type: 'retry' } ) }
								onClose={ () => close( true ) }
								dispatch={ dispatch }
								onRefine={ refine }
							/>
						) }
						{ state.status === 'preview' && (
							<Preview
								state={ state }
								tooLong={ tooLongToRefine }
								dispatch={ dispatch }
								onRefine={ refine }
								onAccept={ accept }
								onReject={ () => close() }
								losesContent={ losesContent }
							/>
						) }
						{ state.status === 'error' && (
							<ErrorView
								error={ state.error }
								onRetry={ () => dispatch( { type: 'retry' } ) }
							/>
						) }
					</div>
				</Popover>
			) }
		</>
	);
}

/**
 * Says before Accept that the block holds things no reply can carry back.
 *
 * @return {ReactElement} The warning.
 * @example
 * <LossNote />
 */
function LossNote() {
	return (
		<Notice status="warning" isDismissible={ false }>
			{ __(
				'This block holds a picture, colour, footnote or other special formatting. Accepting a suggestion removes it. Undo brings it back.',
				'plume'
			) }
		</Notice>
	);
}

/**
 * The compose step: three fixed actions and a free-text instruction.
 *
 * @param {Object}   props
 * @param {Object}   props.state    Reducer state.
 * @param {Function} props.dispatch Reducer dispatch.
 * @param {Function} props.onFixed  Called with the chosen fixed action.
 * @param {Function} props.onSubmit Form submit handler for the free text.
 * @param {boolean}  props.losesContent Whether accepting would remove something.
 * @return {ReactElement} The compose controls.
 */
function Composing( { state, dispatch, onFixed, onSubmit, losesContent } ) {
	return (
		<div className="plume-inline-rewrite__compose">
			{ losesContent && <LossNote /> }
			<div className="plume-inline-rewrite__actions">
				{ FIXED_ACTIONS.map( ( action ) => (
					<Button
						key={ action.slug }
						variant="secondary"
						onClick={ () => onFixed( action ) }
					>
						{ action.label }
					</Button>
				) ) }
			</div>
			<form className="plume-inline-rewrite__form" onSubmit={ onSubmit }>
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Instruction for Plume', 'plume' ) }
					hideLabelFromVision
					placeholder={ __( 'Ask Plume to…', 'plume' ) }
					maxLength={ MAX_INSTRUCTION_LENGTH }
					value={ state.text }
					onChange={ ( text ) => dispatch( { type: 'text', text } ) }
				/>
				<Button
					type="submit"
					variant="primary"
					aria-disabled={ state.text.trim() === '' }
				>
					{ __( 'Ask', 'plume' ) }
				</Button>
			</form>
		</div>
	);
}

/**
 * The Refine form: a short comment becomes a new proposal.
 *
 * @param {Object}   props
 * @param {Object}   props.state    Reducer state.
 * @param {boolean}  props.tooLong  Whether original plus proposal exceed the size guard.
 * @param {Function} props.dispatch Reducer dispatch.
 * @param {Function} props.onRefine Form submit handler.
 * @return {ReactElement} The form, or why Refine is unavailable.
 */
function RefineForm( { state, tooLong, dispatch, onRefine } ) {
	if ( state.round >= MAX_REFINEMENTS ) {
		return (
			<p className="plume-inline-rewrite__note">
				{ __(
					'You have reached the refinement limit. Accept, reject or start again.',
					'plume'
				) }
			</p>
		);
	}
	if ( tooLong ) {
		return (
			<p className="plume-inline-rewrite__note">
				{ __( 'This text is too long to refine.', 'plume' ) }
			</p>
		);
	}
	return (
		<form
			className="plume-inline-rewrite__refine"
			role="group"
			aria-label={ __( 'Refine the suggestion', 'plume' ) }
			onSubmit={ onRefine }
		>
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __( 'Refine', 'plume' ) }
				placeholder={ __(
					'For example: make it more formal',
					'plume'
				) }
				maxLength={ MAX_COMMENT_LENGTH }
				value={ state.comment }
				onChange={ ( comment ) =>
					dispatch( { type: 'comment', comment } )
				}
			/>
			<Button
				type="submit"
				variant="secondary"
				aria-label={ __( 'Send refinement', 'plume' ) }
				aria-disabled={ state.comment.trim() === '' }
			>
				{ __( 'Send', 'plume' ) }
			</Button>
		</form>
	);
}

/**
 * The working view: a way to stop waiting, focused because it is the only control.
 *
 * @param {Object}   props
 * @param {Function} props.onStop Stop-waiting handler.
 * @return {ReactElement} The loading controls.
 */
function LoadingView( { onStop } ) {
	const wrapper = useRef( null );
	useEffect( () => {
		wrapper.current?.querySelector( 'button' )?.focus();
	}, [] );
	return (
		<div className="plume-inline-rewrite__loading" ref={ wrapper }>
			<Button variant="secondary" onClick={ onStop }>
				{ __( 'Stop waiting', 'plume' ) }
			</Button>
		</div>
	);
}

/**
 * The proposed change with Accept, Reject and Refine.
 *
 * @param {Object}   props
 * @param {Object}   props.state    Reducer state.
 * @param {boolean}  props.tooLong  Whether Refine is unavailable for size.
 * @param {Function} props.dispatch Reducer dispatch.
 * @param {Function} props.onRefine Refine submit handler.
 * @param {Function} props.onAccept Accept handler.
 * @param {Function} props.onReject Reject handler.
 * @param {boolean}  props.losesContent Whether accepting would remove something.
 * @return {ReactElement} The preview.
 */
function Preview( {
	state,
	tooLong,
	dispatch,
	onRefine,
	onAccept,
	onReject,
	losesContent,
} ) {
	const buttons = useRef( null );
	// The compose controls just unmounted; without this focus falls to the page
	// and a keyboard user would have to find the popover again.
	useEffect( () => {
		buttons.current?.querySelector( 'button' )?.focus();
	}, [] );

	return (
		<div className="plume-inline-rewrite__preview">
			<InlineDiff before={ state.before } after={ state.after } />
			{ state.note && (
				<div className="plume-inline-rewrite__response">
					<strong>{ __( 'Plume replied:', 'plume' ) }</strong>
					<MarkdownContent
						content={ state.note }
						allowedTags={ MESSAGE_TAGS }
					/>
				</div>
			) }
			{ losesContent && <LossNote /> }
			{ hasInlineFormatting( state.after ) && (
				<p className="plume-inline-rewrite__note">
					{ __(
						'Links and bold are kept when you accept, even where the preview does not draw them.',
						'plume'
					) }
				</p>
			) }
			<div className="plume-inline-rewrite__buttons" ref={ buttons }>
				<Button variant="primary" onClick={ onAccept }>
					{ __( 'Accept', 'plume' ) }
				</Button>
				<Button variant="secondary" onClick={ onReject }>
					{ __( 'Reject', 'plume' ) }
				</Button>
			</div>
			<RefineForm
				state={ state }
				tooLong={ tooLong }
				dispatch={ dispatch }
				onRefine={ onRefine }
			/>
		</div>
	);
}

/**
 * The buttons under a message reply: nothing was changed, so no Accept.
 *
 * The text itself is in the popover's polite status region. Focus moves to
 * "Try again" because the controls that had it have just unmounted. Unmarked
 * reply text is never written, and there is no way to promote it to a proposal.
 *
 * @param {Object}   props
 * @param {Object}   props.state     Reducer state.
 * @param {boolean}  props.tooLong   Whether Refine is unavailable for size.
 * @param {Function} props.dispatch  Reducer dispatch.
 * @param {Function} props.onRefine  Refine submit handler.
 * @param {Function} props.onRetry   Return to the compose step.
 * @param {Function} props.onClose   Close the popover.
 * @return {ReactElement} The buttons and the Refine form.
 */
function MessageView( {
	state,
	tooLong,
	dispatch,
	onRefine,
	onRetry,
	onClose,
} ) {
	const buttons = useRef( null );
	useEffect( () => {
		buttons.current?.querySelector( 'button' )?.focus();
	}, [] );

	return (
		<div className="plume-inline-rewrite__message">
			<div className="plume-inline-rewrite__buttons" ref={ buttons }>
				<Button variant="secondary" onClick={ onRetry }>
					{ __( 'Try again', 'plume' ) }
				</Button>
				<Button variant="tertiary" onClick={ onClose }>
					{ __( 'Close', 'plume' ) }
				</Button>
			</div>
			<RefineForm
				state={ state }
				tooLong={ tooLong }
				dispatch={ dispatch }
				onRefine={ onRefine }
			/>
		</div>
	);
}

/**
 * A failed request: the out-of-credits notice, or the message with a retry.
 *
 * @param {Object}   props
 * @param {Object}   props.error   The rejection or Error.
 * @param {Function} props.onRetry Return to the compose step.
 * @return {ReactElement} The error view.
 */
function ErrorView( { error, onRetry } ) {
	if ( isOutOfCreditsError( error ) ) {
		return (
			<OutOfCreditsNotice
				websiteUrl={ window.plumeData?.websiteUrl ?? '' }
				settingsUrl={ window.plumeData?.settingsUrl ?? '' }
				screen="editor"
			/>
		);
	}
	return (
		<div className="plume-inline-rewrite__error">
			<Notice status="error" isDismissible={ false }>
				{ getErrorMessage(
					error,
					__( 'Ask Plume failed. Please try again.', 'plume' )
				) }
			</Notice>
			<Button variant="secondary" onClick={ onRetry }>
				{ __( 'Try again', 'plume' ) }
			</Button>
		</div>
	);
}
