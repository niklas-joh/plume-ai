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
import OutOfCreditsNotice from '../../shared/OutOfCreditsNotice';
import PlumeLogo from '../../shared/PlumeLogo';
import { isOutOfCreditsError } from '../../shared/credits';
import { getErrorMessage } from '../../shared/errors';
import { ADAPTERS, hasInlineFormatting, sanitiseInline } from './blockAdapters';
import {
	askAboutBlock,
	fixedPrompt,
	FIXED_SLUGS,
	parseReply,
	stripMarkers,
} from './blockRequest';
import './inline-rewrite.css';

const MAX_INSTRUCTION_LENGTH = 500;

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
};

/**
 * State machine for one block: closed, composing, loading, preview or error.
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
		case 'loading':
			return {
				...state,
				status: 'loading',
				before: action.before,
				error: null,
			};
		case 'preview':
			return { ...state, status: 'preview', after: action.after };
		case 'message':
			return { ...state, status: 'message', message: action.message };
		case 'error':
			return { ...state, status: 'error', error: action.error };
		case 'retry':
			return { ...state, status: 'composing', error: null };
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

	async function ask( buildPrompt, title ) {
		const before = adapter.read( readLiveBlock() );
		if ( htmlToText( before ).trim() === '' ) {
			return;
		}
		requestToken.current += 1;
		const token = requestToken.current;
		dispatch( { type: 'loading', before } );
		try {
			const reply = await askAboutBlock( {
				title,
				// Marker tags in the post text could forge a rewrite reply.
				prompt: buildPrompt( stripMarkers( before ) ),
			} );
			if ( token !== requestToken.current ) {
				return;
			}
			const parsed = parseReply( reply );
			if ( parsed.kind === 'message' ) {
				dispatch( {
					type: 'message',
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
			// Only parsed rewrite text ever reaches sanitiseInline and the block.
			const after = sanitiseInline( parsed.text, adapter.lists );
			if (
				htmlToText( after ).trim() !== '' &&
				htmlToText( after ).trim() === htmlToText( before ).trim()
			) {
				dispatch( {
					type: 'message',
					message: __(
						'Plume suggested no change to this text.',
						'plume'
					),
				} );
				return;
			}
			if ( ! adapter.validate( after ) ) {
				throw new Error(
					__(
						'Plume’s reply could not be used. Please try again.',
						'plume'
					)
				);
			}
			dispatch( { type: 'preview', after } );
		} catch ( e ) {
			if ( token === requestToken.current ) {
				dispatch( { type: 'error', error: e } );
			}
		}
	}

	const askFixed = ( action ) =>
		ask(
			( before ) =>
				fixedPrompt( action.slug, adapter.outputRule ) + before,
			action.label
		);

	const askFreeText = ( event ) => {
		event.preventDefault();
		const instruction = state.text
			.trim()
			.slice( 0, MAX_INSTRUCTION_LENGTH );
		if ( ! instruction ) {
			return;
		}
		ask(
			( before ) =>
				`Apply this instruction to the following content: "${ instruction }". ${ adapter.outputRule }\n\n${ before }`,
			__( 'Ask Plume', 'plume' )
		);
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

	const toolbarLabel = isEmpty
		? __( 'Ask Plume (this block has no text yet)', 'plume' )
		: __( 'Ask Plume', 'plume' );

	const showPopover = isSelected && state.status !== 'closed';
	const isOpen = state.status !== 'closed';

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
								<span className="plume-inline-rewrite__message-text">
									{ state.message }
								</span>
							) }
						</div>
						{ state.status === 'composing' && (
							<Composing
								state={ state }
								dispatch={ dispatch }
								onFixed={ askFixed }
								onSubmit={ askFreeText }
							/>
						) }
						{ state.status === 'loading' && (
							<div className="plume-inline-rewrite__loading">
								<Button
									variant="secondary"
									onClick={ () => close( true ) }
								>
									{ __( 'Stop waiting', 'plume' ) }
								</Button>
							</div>
						) }
						{ state.status === 'message' && (
							<MessageView
								onRetry={ () => dispatch( { type: 'retry' } ) }
								onClose={ () => close( true ) }
							/>
						) }
						{ state.status === 'preview' && (
							<Preview
								state={ state }
								onAccept={ accept }
								onReject={ () => close() }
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
 * The compose step: three fixed actions and a free-text instruction.
 *
 * @param {Object}   props
 * @param {Object}   props.state    Reducer state.
 * @param {Function} props.dispatch Reducer dispatch.
 * @param {Function} props.onFixed  Called with the chosen fixed action.
 * @param {Function} props.onSubmit Form submit handler for the free text.
 * @return {ReactElement} The compose controls.
 */
function Composing( { state, dispatch, onFixed, onSubmit } ) {
	return (
		<div className="plume-inline-rewrite__compose">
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
 * The proposed change with Accept and Reject.
 *
 * @param {Object}   props
 * @param {Object}   props.state    Reducer state.
 * @param {Function} props.onAccept Accept handler.
 * @param {Function} props.onReject Reject handler.
 * @return {ReactElement} The preview.
 */
function Preview( { state, onAccept, onReject } ) {
	const buttons = useRef( null );
	// The compose controls just unmounted; without this focus falls to the page
	// and a keyboard user would have to find the popover again.
	useEffect( () => {
		buttons.current?.querySelector( 'button' )?.focus();
	}, [] );

	return (
		<div className="plume-inline-rewrite__preview">
			<InlineDiff before={ state.before } after={ state.after } />
			{ hasInlineFormatting( state.after ) && (
				<p className="plume-inline-rewrite__note">
					{ __(
						'Formatting such as links or bold is not shown in this preview.',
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

/**
 * The buttons under a message reply: nothing was changed, so no Accept.
 *
 * The text itself is in the popover's polite status region. Focus moves to
 * "Try again" because the controls that had it have just unmounted.
 *
 * @param {Object}   props
 * @param {Function} props.onRetry Return to the compose step.
 * @param {Function} props.onClose Close the popover.
 * @return {ReactElement} The buttons.
 */
function MessageView( { onRetry, onClose } ) {
	const buttons = useRef( null );
	useEffect( () => {
		buttons.current?.querySelector( 'button' )?.focus();
	}, [] );

	return (
		<div className="plume-inline-rewrite__message" ref={ buttons }>
			<Button variant="secondary" onClick={ onRetry }>
				{ __( 'Try again', 'plume' ) }
			</Button>
			<Button variant="tertiary" onClick={ onClose }>
				{ __( 'Close', 'plume' ) }
			</Button>
		</div>
	);
}
