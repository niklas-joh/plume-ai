import { useState, useRef } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';

const NEW_CONVERSATION_TITLE = __( 'New conversation', 'plume' );

/**
 * The list of past chats: loading it, deleting from it and naming a new one.
 *
 * @param {Function} onRemoved Called with the ID of a chat that left the list.
 * @param {number}   [postId]  Post open beside the chat: its chats are asked for too, so
 *                             an old one is found however many came after it.
 * @return {Object} The list and the ways to change it.
 */
export default function useConversations( onRemoved, postId = 0 ) {
	const [ conversations, setConversations ] = useState( [] );
	const [ deletingIds, setDeletingIds ] = useState( new Set() );
	const [ deleteErrors, setDeleteErrors ] = useState( {} );
	// Tracks which conversation IDs have already had a title PATCH dispatched,
	// preventing a second send if the user types quickly before state settles.
	const titlePatchedConvsRef = useRef( new Set() );

	/**
	 * @return {Promise<?Object[]>} The open post's chats, the last used first;
	 *                              null when the list could not be read.
	 */
	async function loadConversations() {
		try {
			const all = apiFetch( { path: '/plume/v1/conversations' } );
			if ( ! postId ) {
				setConversations( await all );
				return [];
			}
			const [ about, rest ] = await Promise.all( [
				apiFetch( {
					path: `/plume/v1/conversations?post_id=${ postId }`,
				} ),
				all,
			] );
			const ids = new Set( about.map( ( c ) => c.id ) );
			setConversations( [
				...about,
				...rest.filter( ( c ) => ! ids.has( c.id ) ),
			] );
			return about;
		} catch {
			// The list stays as it is.
			return null;
		}
	}

	function addConversation( conv ) {
		setConversations( ( prev ) => [ conv, ...prev ] );
	}

	function removeConversation( convId ) {
		setConversations( ( prev ) => prev.filter( ( c ) => c.id !== convId ) );
		onRemoved( convId );
	}

	async function deleteConversation( convId ) {
		if ( deletingIds.has( convId ) ) {
			return;
		}
		setDeleteErrors( ( prev ) => {
			const next = { ...prev };
			delete next[ convId ];
			return next;
		} );
		setDeletingIds( ( prev ) => new Set( [ ...prev, convId ] ) );
		try {
			await apiFetch( {
				path: `/plume/v1/conversations/${ convId }`,
				method: 'DELETE',
			} );
			removeConversation( convId );
		} catch ( e ) {
			if ( e?.data?.status === 404 ) {
				// Already gone on the server — remove from list.
				removeConversation( convId );
			} else {
				// eslint-disable-next-line no-console
				console.error( 'Failed to delete conversation:', e );
				setDeleteErrors( ( prev ) => ( {
					...prev,
					[ convId ]: __(
						'Failed to delete. Please try again.',
						'plume'
					),
				} ) );
			}
		} finally {
			setDeletingIds( ( prev ) => {
				const next = new Set( prev );
				next.delete( convId );
				return next;
			} );
		}
	}

	/**
	 * Whether a chat is still to be named after the message being sent.
	 *
	 * A chat this send created always starts with NEW_CONVERSATION_TITLE and needs
	 * a PATCH after the assistant replies. The ref guard prevents a second PATCH if
	 * the user sends again before state settles.
	 *
	 * @param {number}  convId  Conversation ID.
	 * @param {boolean} created Whether this send created it.
	 * @return {boolean} True to call updateTitle() once the reply is in.
	 */
	function needsTitle( convId, created ) {
		return (
			! titlePatchedConvsRef.current.has( convId ) &&
			( created ||
				conversations.find( ( c ) => c.id === convId )?.title ===
					NEW_CONVERSATION_TITLE )
		);
	}

	// Names a new chat after its first message.
	function updateTitle( convId, content ) {
		const rawTitle = content.slice( 0, 60 );
		// Avoid cutting mid-word; fall back to hard slice if no word boundary found.
		const newTitle = rawTitle.replace( /\s+\S*$/, '' ) || rawTitle;
		if ( ! newTitle.trim() ) {
			return;
		}
		apiFetch( {
			path: `/plume/v1/conversations/${ convId }`,
			method: 'PATCH',
			data: { title: newTitle },
		} )
			.then( () => {
				titlePatchedConvsRef.current.add( convId );
				setConversations( ( prev ) =>
					prev.map( ( c ) =>
						c.id === convId ? { ...c, title: newTitle } : c
					)
				);
			} )
			.catch( ( err ) =>
				// eslint-disable-next-line no-console
				console.warn( '[plume] title update failed', err )
			);
	}

	return {
		conversations,
		loadConversations,
		addConversation,
		removeConversation,
		deleteConversation,
		deletingIds,
		deleteErrors,
		needsTitle,
		updateTitle,
	};
}
