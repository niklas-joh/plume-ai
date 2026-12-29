import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { SearchControl } from '@wordpress/components';
import ConversationHistory from '../Sidebar/ConversationHistory';

/**
 * Past chats in place of the messages, for a chat too narrow for a dialog.
 *
 * @param {Object}   props               Passed to ConversationHistory, plus `onClose`.
 * @param {Array}    props.conversations Past chats, `{ id, title, updated_at, post_id }`.
 * @param {Function} props.onClose       Called on Escape.
 * @return {ReactElement} The list with its search box.
 *
 * @example
 * <HistoryPanel conversations={ list } activeId={ null } openPostId={ 12 } onSelect={ open } onDelete={ remove } onClose={ close } />
 */
export default function HistoryPanel( { conversations, onClose, ...history } ) {
	const [ search, setSearch ] = useState( '' );
	const ref = useRef( null );
	useEffect( () => {
		ref.current?.querySelector( 'input' )?.focus();
	}, [] );

	const wanted = search.trim().toLocaleLowerCase();
	const found = wanted
		? conversations.filter( ( c ) =>
				( c.title || '' ).toLocaleLowerCase().includes( wanted )
			)
		: conversations;

	return (
		// eslint-disable-next-line jsx-a11y/no-static-element-interactions -- Only listens for Escape from the controls inside.
		<div
			className="plume-history-panel"
			ref={ ref }
			onKeyDown={ ( e ) => {
				if ( e.key === 'Escape' && ! e.defaultPrevented ) {
					e.preventDefault();
					e.stopPropagation();
					onClose();
				}
			} }
		>
			<SearchControl
				__nextHasNoMarginBottom
				label={ __( 'Search your chats', 'plume' ) }
				placeholder={ __( 'Search your chats', 'plume' ) }
				value={ search }
				onChange={ setSearch }
			/>
			{ wanted && found.length === 0 ? (
				<p role="status">{ __( 'No chats found.', 'plume' ) }</p>
			) : (
				<ConversationHistory conversations={ found } { ...history } />
			) }
		</div>
	);
}
