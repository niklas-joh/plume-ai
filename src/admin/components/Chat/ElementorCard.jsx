import { useContext, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, CheckboxControl } from '@wordpress/components';
import usePageChanges, { PageChangeContext } from './usePageChange';
import './page-card.css';

/**
 * What a card says once its change is saved, with the way to the page.
 *
 * @example
 * <SavedPage said="Page updated" viewUrl={ url } />
 *
 * @param {Object}       props
 * @param {string}       props.said       What happened.
 * @param {string}       props.viewUrl    Where the page is seen.
 * @param {ReactElement} [props.children] Anything else that can be done next.
 * @return {ReactElement}
 */
export function SavedPage( { said, viewUrl, children } ) {
	return (
		<>
			<p role="status">{ said }</p>
			<div className="plume-page-card__way">
				<Button
					__next40pxDefaultSize
					variant="secondary"
					href={ viewUrl }
				>
					{ __( 'View page', 'plume' ) }
				</Button>
				{ children }
			</div>
		</>
	);
}

/**
 * The card of a change to an Elementor page: the changes with a tick each, and
 * what became of them. The page itself is shown beside the chat.
 *
 * @example
 * <ElementorCard card={ message.edit_card } />
 *
 * @param {Object}   props
 * @param {Object}   props.card       The reply's `edit_card`, with `elementor`.
 * @param {number}   [props.chatId]   The chat, for the link to it from the editor.
 * @param {Function} [props.onPrompt] Puts words in the message box.
 * @return {ReactElement}
 */
export default function ElementorCard( { card, chatId, onPrompt } ) {
	const shared = useContext( PageChangeContext );
	const own = usePageChanges();
	const page = ( shared?.of ?? own )( card );
	const [ isBusy, setIsBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const { state, off } = page;

	async function send( action, data, then ) {
		setError( '' );
		setIsBusy( true );
		try {
			page.done( await page.call( action, data ) );
			then?.();
		} catch ( err ) {
			setError( err.message );
		}
		setIsBusy( false );
	}

	const edit = (
		<Button
			__next40pxDefaultSize
			variant="secondary"
			href={ state.edit_url }
		>
			{ __( 'Edit in Elementor', 'plume' ) }
		</Button>
	);
	let body = edit;

	if ( 'waiting' === state.state && ! card.preview.lines.length ) {
		// A question, or nothing to change: the answer is all there is.
		body = card.preview.answer ? <p>{ card.preview.answer }</p> : edit;
	} else if ( 'waiting' === state.state ) {
		const { answer, lines, removed } = card.preview;
		body = (
			<>
				{ answer && <p>{ answer }</p> }
				<ul className="plume-element-lines">
					{ lines.map( ( line, index ) => (
						<li key={ index }>
							<CheckboxControl
								__nextHasNoMarginBottom
								label={ line.label }
								help={
									<>
										<span>{ line.after }</span>
										{ line.opens && (
											<span>
												{ sprintf(
													/* translators: %s: a page's title or an address. */
													__( 'Opens %s', 'plume' ),
													line.opens
												) }
											</span>
										) }
									</>
								}
								checked={ ! off.includes( index ) }
								disabled={ shared?.beside !== card }
								onChange={ () => page.toggle( index ) }
							/>
						</li>
					) ) }
				</ul>
				{ removed.map( ( url ) => (
					<p key={ url } className="plume-page-card__note">
						{ sprintf(
							/* translators: %s: an address. */
							__( 'No longer used there: %s', 'plume' ),
							url
						) }
					</p>
				) ) }
				{ ! shared && (
					<Button
						__next40pxDefaultSize
						variant="primary"
						href={ `admin.php?page=plume&chat=${ chatId }` }
					>
						{ __( 'Open Plume to see it', 'plume' ) }
					</Button>
				) }
			</>
		);
	} else if ( 'published' === state.state ) {
		const said = state.draft
			? /* translators: %s: a page's title. */
				__( '“%s” is saved and still a draft.', 'plume' )
			: /* translators: %s: a page's title. */
				__( '“%s” is live.', 'plume' );
		body = (
			<SavedPage
				said={ sprintf( said, card.title ) }
				viewUrl={ state.draft ? state.before_url : state.view_url }
			>
				<Button
					__next40pxDefaultSize
					variant="tertiary"
					isBusy={ isBusy }
					disabled={ isBusy }
					onClick={ () =>
						send( 'put-back', { change: card.change } )
					}
				>
					{ __( 'Put back', 'plume' ) }
				</Button>
			</SavedPage>
		);
	} else if ( 'restored' === state.state ) {
		body = (
			<p role="status">
				{ sprintf(
					/* translators: %s: a page's title. */
					__( '“%s” is back to how it was.', 'plume' ),
					card.title
				) }
			</p>
		);
	} else if ( 'stale' === state.state ) {
		const { copy, hash } = state;
		body = (
			<div className="plume-page-card__way">
				<Button
					__next40pxDefaultSize
					variant="primary"
					isBusy={ isBusy }
					disabled={ isBusy }
					onClick={ () =>
						send( 'leave', { copy, hash }, () =>
							onPrompt?.( card.request )
						)
					}
				>
					{ __( 'Leave them behind', 'plume' ) }
				</Button>
				<Button
					__next40pxDefaultSize
					variant="tertiary"
					onClick={ () => page.done( { state: 'kept' } ) }
				>
					{ __( 'Cancel', 'plume' ) }
				</Button>
			</div>
		);
	} else if ( 'left' === state.state ) {
		body = (
			<p role="status">
				{ __( 'Now ask for the change again.', 'plume' ) }
			</p>
		);
	}

	return (
		<div className="plume-page-card">
			<div className="plume-page-card__body">
				<p className="plume-page-card__title">{ card.title }</p>
				{ body }
				{ error && (
					<p className="plume-page-card__error" role="alert">
						{ error }
					</p>
				) }
			</div>
		</div>
	);
}
