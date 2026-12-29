import { useState, useEffect, useRef } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Trash2, Check, X } from 'lucide-react';
import { relativeDate } from '../../home/relativeDate';

/**
 * List of past conversations with inline delete confirmation, shown in History.
 *
 * Shows an empty state when there are no conversations. Delete uses a
 * two-step confirm flow (click → confirm/cancel) to prevent accidental deletion.
 * Delete errors are shown inline beneath the affected conversation row.
 * Each step moves focus to the control that replaces the one pressed, and a
 * deleted row hands it to its neighbour, so it never drops to the page.
 *
 * @param {Object}  props
 * @param {Array}   props.conversations       Array of conversation objects: `{ id, title, updated_at }`.
 * @param {number|null} props.activeId        ID of the currently open conversation, or null.
 * @param {Function}    props.onSelect        Called with the conversation ID when a row is clicked.
 * @param {Function}    props.onDelete        Called with the conversation ID to trigger deletion.
 * @param {Set}         [props.deletingIds]   Set of conversation IDs currently being deleted (shows disabled state).
 * @param {Object}      [props.deleteErrors]  Map of conversation ID → error string for failed deletes.
 * @param {number}      [props.openPostId]    Post open beside the chat: its chats are listed first, under a heading.
 * @return {ReactElement}
 */
export default function ConversationHistory( {
	conversations,
	activeId,
	onSelect,
	onDelete,
	deletingIds = new Set(),
	deleteErrors = {},
	openPostId,
} ) {
	const [ confirmingId, setConfirmingId ] = useState( null );
	const listRef = useRef( null );
	const emptyRef = useRef( null );
	// The delete button to return to after a cancel.
	const cancelledRef = useRef( null );
	// The row being deleted and where it was.
	const deletedRef = useRef( null );

	const rowControl = ( id, name ) =>
		listRef.current?.querySelector(
			`[data-conversation="${ id }"] .plume-conv-item__${ name }`
		);

	useEffect( () => {
		if ( confirmingId !== null ) {
			// The choice that changes nothing.
			rowControl( confirmingId, 'confirm-no' )?.focus();
		} else if ( cancelledRef.current !== null ) {
			rowControl( cancelledRef.current, 'delete' )?.focus();
			cancelledRef.current = null;
		}
	}, [ confirmingId ] );

	useEffect( () => {
		const deleted = deletedRef.current;
		if ( ! deleted || conversations.some( ( c ) => c.id === deleted.id ) ) {
			return;
		}
		deletedRef.current = null;
		// Only when the focus went with the row: never pull it from elsewhere.
		const root = listRef.current ?? emptyRef.current;
		const { activeElement, body } = root.ownerDocument;
		if ( activeElement && activeElement !== body ) {
			return;
		}
		const rows = listRef.current?.querySelectorAll(
			'.plume-conv-item__body'
		);
		const next = rows?.[ Math.min( deleted.at, rows.length - 1 ) ];
		( next ?? emptyRef.current )?.focus();
	}, [ conversations ] );

	if ( conversations.length === 0 ) {
		return (
			<div
				className="plume-history__empty"
				ref={ emptyRef }
				tabIndex={ -1 }
			>
				<p>{ __( 'No conversations yet.', 'plume' ) }</p>
			</div>
		);
	}
	// `at` is the row's place in the whole list, so focus can move to a neighbour.
	const row = ( conv, at ) => (
		<div
			key={ conv.id }
			data-conversation={ conv.id }
			className={ `plume-conv-item ${
				conv.id === activeId ? 'is-active' : ''
			}` }
		>
			<button
				className="plume-conv-item__body"
				onClick={ () => onSelect( conv.id ) }
				type="button"
				title={ conv.title || __( 'Untitled', 'plume' ) }
			>
				<span className="plume-conv-item__title">
					{ conv.title || __( 'Untitled', 'plume' ) }
				</span>
				<span className="plume-conv-item__date">
					{ relativeDate( conv.updated_at ) || '—' }
				</span>
			</button>
			{ deleteErrors[ conv.id ] && (
				<p className="plume-conv-item__error">
					{ deleteErrors[ conv.id ] }
				</p>
			) }
			{ confirmingId === conv.id ? (
				<span className="plume-conv-item__confirm">
					<button
						className="plume-conv-item__confirm-yes plume-btn plume-btn--ghost"
						onClick={ () => {
							// The row stays while the request runs.
							rowControl( conv.id, 'body' )?.focus();
							deletedRef.current = { id: conv.id, at };
							setConfirmingId( null );
							onDelete( conv.id );
						} }
						type="button"
						title={ __( 'Confirm delete', 'plume' ) }
						aria-label={ sprintf(
							/* translators: %s: conversation title. */
							__( 'Confirm delete conversation: %s', 'plume' ),
							conv.title || __( 'Untitled', 'plume' )
						) }
					>
						<Check size={ 12 } strokeWidth={ 1.5 } />
					</button>
					<button
						className="plume-conv-item__confirm-no plume-btn plume-btn--ghost"
						onClick={ () => {
							cancelledRef.current = conv.id;
							setConfirmingId( null );
						} }
						type="button"
						title={ __( 'Cancel delete', 'plume' ) }
						aria-label={ __( 'Cancel delete', 'plume' ) }
					>
						<X size={ 12 } strokeWidth={ 1.5 } />
					</button>
				</span>
			) : (
				<button
					className="plume-conv-item__delete plume-btn plume-btn--ghost"
					onClick={ () => setConfirmingId( conv.id ) }
					type="button"
					title={ __( 'Delete conversation', 'plume' ) }
					aria-label={ sprintf(
						/* translators: %s: conversation title. */
						__( 'Delete conversation: %s', 'plume' ),
						conv.title || __( 'Untitled', 'plume' )
					) }
					disabled={ deletingIds.has( conv.id ) }
				>
					<Trash2 size={ 12 } strokeWidth={ 1.5 } />
				</button>
			) }
		</div>
	);
	const ordered = openPostId
		? [
				...conversations.filter( ( c ) => c.post_id === openPostId ),
				...conversations.filter( ( c ) => c.post_id !== openPostId ),
			]
		: conversations;
	const about = ordered.filter( ( c ) => c.post_id === openPostId ).length;
	let rows = ordered.map( row );
	if ( openPostId ) {
		const heading = ( text ) => (
			<h3 key={ text } className="plume-conv-list__heading">
				{ text }
			</h3>
		);
		rows = [
			about > 0 && heading( __( 'This post', 'plume' ) ),
			...rows.slice( 0, about ),
			about < rows.length && heading( __( 'Everything else', 'plume' ) ),
			...rows.slice( about ),
		];
	}

	return (
		<nav className="plume-conv-list" ref={ listRef }>
			{ rows }
		</nav>
	);
}
