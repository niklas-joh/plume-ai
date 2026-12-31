import { useContext, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import ChangeList from '../../../shared/ChangeList';
import ElementorCard, { SavedPage } from './ElementorCard';
import { PageChangeContext } from './usePageChange';
import { useChatHost } from './ChatHost';
import { keepAsk } from '../../../shared/askKey';
import { editorLink, openChatId } from './chatAddress';
import './page-card.css';

/**
 * The card for a change that is made on the page itself. When chat has worked
 * the change out, the page is shown with it beside the chat, and the card names
 * it and says what was done. Where there is no room for that, the card shows what will change and
 * opens the page to apply it, once, without saving. Otherwise one button opens
 * the page in the WordPress editor with the person's words waiting in the box.
 * Beside that page in the editor there is nothing to open: the change is
 * applied where it is, and a card with no change has no button.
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
	const shared = useContext( PageChangeContext );
	const state = shared && card.page_view ? shared.of( card ).state : null;
	const keepRequest = () =>
		keepAsk(
			card.id,
			card.request,
			ready ? { change: card.change } : {},
			openChatId()
		);

	if ( 'applied' === state?.state ) {
		return (
			<div className="plume-page-card">
				<div className="plume-page-card__body">
					<p className="plume-page-card__title">{ card.title }</p>
					<SavedPage
						said={ __( 'Page updated', 'plume' ) }
						viewUrl={ state.view_url }
					>
						<Button
							__next40pxDefaultSize
							variant="tertiary"
							href={ editorLink( state.edit_url ) }
						>
							{ __( 'Open in editor', 'plume' ) }
						</Button>
					</SavedPage>
					{ state.to_check.length > 0 && (
						<>
							<h3>{ __( 'Details to fill in', 'plume' ) }</h3>
							<ul className="plume-change-list">
								{ state.to_check.map( ( { label, text } ) => (
									<li key={ text }>
										<strong>{ label }</strong>
										<span>{ text }</span>
									</li>
								) ) }
							</ul>
						</>
					) }
				</div>
			</div>
		);
	}
	const isBeside = !! state && shared.beside === card;

	return (
		<div className="plume-page-card">
			<div className="plume-page-card__body">
				<p className="plume-page-card__title">{ card.title }</p>
				{ 'discarded' === state?.state ? (
					<p role="status">{ __( 'Discarded', 'plume' ) }</p>
				) : (
					<>
						{ /* What was done and what was left out, wherever the page is shown. */ }
						{ preview?.answer && <p>{ preview.answer }</p> }
						{ ! isBeside && (
							<Waiting
								card={ card }
								preview={ preview }
								ready={ ready }
								keepRequest={ keepRequest }
							/>
						) }
					</>
				) }
			</div>
		</div>
	);
}

/**
 * What a card holds while its change is not shown beside the chat.
 *
 * @param {Object}   props
 * @param {Object}   props.card        The reply's `edit_card`.
 * @param {?Object}  props.preview     What the kept change would do.
 * @param {boolean}  props.ready       Whether there is a change to apply.
 * @param {Function} props.keepRequest Leaves the words for the editor.
 * @return {ReactElement}
 */
function Waiting( { card, preview, ready, keepRequest } ) {
	// A change applied in place is listed above the box, as done.
	const [ isApplied, setIsApplied ] = useState( false );
	if ( isApplied ) {
		return null;
	}
	return (
		<>
			{ ready && (
				<ChangeList
					changes={ preview.changes }
					addresses={ preview.addresses }
					proposed
				/>
			) }
			{ card.edit_url ? (
				<PageButton
					card={ card }
					ready={ ready }
					keepRequest={ keepRequest }
					onApplied={ () => setIsApplied( true ) }
				/>
			) : (
				<p className="plume-page-card__note">
					{ __(
						'This page cannot be changed from here at the moment.',
						'plume'
					) }
				</p>
			) }
		</>
	);
}

/**
 * The way on to the page, or the change applied in place where that page is the
 * one open beside the chat.
 *
 * @param {Object}   props
 * @param {Object}   props.card        The reply's `edit_card`.
 * @param {boolean}  props.ready       Whether there is a change to apply.
 * @param {Function} props.keepRequest Leaves the words for the editor.
 * @param {Function} props.onApplied   Called once the change went in.
 * @return {?ReactElement}
 */
function PageButton( { card, ready, keepRequest, onApplied } ) {
	const { isOpenPost, applyHere, useIsChanging } = useChatHost();
	const isBusy = useIsChanging();

	if ( ! isOpenPost( card.id ) ) {
		return (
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
		);
	}
	if ( ! ready ) {
		return null;
	}
	return (
		<Button
			__next40pxDefaultSize
			variant="primary"
			disabled={ isBusy }
			accessibleWhenDisabled
			onClick={ async () => {
				if ( await applyHere?.( card.change ) ) {
					onApplied();
				}
			} }
		>
			{ __( 'Apply it', 'plume' ) }
		</Button>
	);
}
