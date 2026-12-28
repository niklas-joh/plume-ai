import { __ } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import ChangeList from '../../../shared/ChangeList';
import ElementorCard from './ElementorCard';
import { askKey } from '../../../shared/askKey';
import './page-card.css';

/**
 * The card for a change that is made on the page itself. When chat has worked
 * the change out, it shows what will change and opens the page to apply it,
 * once, without saving. Otherwise one button opens the page in the WordPress
 * editor with the person's words waiting in the box.
 *
 * @example
 * <EditPageCard card={ message.edit_card } />
 *
 * @param {Object} props
 * @param {Object} props.card           The reply's `edit_card`.
 * @param {number} props.card.id        Page.
 * @param {string} props.card.title     Page title.
 * @param {string} props.card.request   What the person asked.
 * @param {string} props.card.edit_url  Editor address, empty while the page cannot be changed.
 * @param {string} [props.card.change]  The change kept by the server, while it can be applied.
 * @param {Object} [props.card.preview] `{answer, changes, addresses}` of that change. With no
 *                                      changes, only the answer is shown.
 * @param {number} [props.chatId]       The chat, for an Elementor page asked for in the editor.
 * @param {Function} [props.onPrompt]   Puts words in the message box.
 * @return {ReactElement}
 */
export default function EditPageCard( { card, chatId, onPrompt } ) {
	// An Elementor page is changed from the chat, not in the block editor.
	return card.elementor ? (
		<ElementorCard card={ card } chatId={ chatId } onPrompt={ onPrompt } />
	) : (
		<BlockPageCard card={ card } />
	);
}

/**
 * The card of a page made with WordPress's own editor.
 *
 * @param {Object} props
 * @param {Object} props.card As above.
 * @return {ReactElement}
 */
function BlockPageCard( { card } ) {
	const preview = card.edit_url && card.change ? card.preview : null;
	// Without changes there is only the reply to show, and nothing to apply.
	const ready = !! preview?.changes.length;

	function keepRequest() {
		try {
			window.sessionStorage.setItem(
				askKey( card.id ),
				ready
					? JSON.stringify( {
							request: card.request,
							change: card.change,
						} )
					: card.request
			);
		} catch {
			// Storage is blocked: the page opens and the person types it again.
		}
	}

	return (
		<div className="plume-page-card">
			<div className="plume-page-card__body">
				<p className="plume-page-card__title">{ card.title }</p>
				{ ready && (
					<p className="plume-page-card__note">
						{ __( 'Nothing has changed yet.', 'plume' ) }
					</p>
				) }
				{ preview?.answer && <p>{ preview.answer }</p> }
				{ ready && (
					<ChangeList
						changes={ preview.changes }
						addresses={ preview.addresses }
						proposed
					/>
				) }
				{ card.edit_url ? (
					<Button
						__next40pxDefaultSize
						variant="primary"
						href={ card.edit_url }
						onClick={ keepRequest }
						// A new tab gets a copy of what is kept here.
						onAuxClick={ keepRequest }
					>
						{ ready
							? __( 'Open the page and apply it', 'plume' )
							: __( 'Open the page to change it', 'plume' ) }
					</Button>
				) : (
					<p className="plume-page-card__note">
						{ __(
							'This page cannot be changed from here at the moment.',
							'plume'
						) }
					</p>
				) }
			</div>
		</div>
	);
}
