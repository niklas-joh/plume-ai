import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, MenuItem, NavigableMenu } from '@wordpress/components';
import { ChevronRight } from 'lucide-react';
import { isSafeHref } from '../../shared/safeHref';
import { relativeDate } from './relativeDate';

/** Chats listed under "Recent". */
const RECENT = 3;

/** Most links an add-on may add to the row. */
const MAX_EXTRA = 4;

/**
 * One row of links to the other Plume screens the person can open.
 *
 * @param {Object} props
 * @param {Object} [props.links] `plumeData.links`; '' means not available. `extra` is a
 *                               list of `{ label, url }` an add-on supplies.
 * @return {ReactElement|null} The row, or null when there is nothing to link.
 *
 * @example
 * <AlsoInPlume links={ window.plumeData.links } />
 */
export function AlsoInPlume( { links = {} } ) {
	const items = ( links.extra ?? [] )
		.filter( ( { label, url } ) => label && isSafeHref( url ) )
		.slice( 0, MAX_EXTRA );

	if ( ! items.length ) {
		return null;
	}

	return (
		<nav
			className="plume-home-links"
			aria-label={ __( 'Also in Plume', 'plume' ) }
		>
			<span className="plume-home-muted">
				{ __( 'Also in Plume:', 'plume' ) }
			</span>
			{ items.map( ( { label, url } ) => (
				<a
					key={ `${ url } ${ label }` }
					href={ url }
					className="plume-home-link"
				>
					{ label }
				</a>
			) ) }
		</nav>
	);
}

/**
 * One card an add-on offers, all of it a link.
 *
 * @param {Object} props
 * @param {Object} [props.card] `plumeData.links.card`: `{ title, text, url, image }`, with
 *                              `image` empty when there is no picture.
 * @return {ReactElement|null} The card, or null when there is none to offer.
 *
 * @example
 * <HomeCard card={ window.plumeData.links.card } />
 */
export function HomeCard( { card } ) {
	if ( ! card?.title || ! isSafeHref( card.url ) ) {
		return null;
	}

	return (
		<a className="plume-home-card" href={ card.url }>
			{ isSafeHref( card.image ) && (
				<img
					className="plume-home-card__image"
					src={ card.image }
					alt=""
				/>
			) }
			<span className="plume-home-card__words">
				<span className="plume-home-card__title">{ card.title }</span>
				<span className="plume-home-muted">{ card.text }</span>
			</span>
		</a>
	);
}

/**
 * What the chat screen shows before a chat: what Plume does, the box to ask in,
 * starters, recent chats and the other screens.
 *
 * @param {Object}    props
 * @param {ReactNode} props.askBox           The box, with any notice above it.
 * @param {Array}     props.lists            buildStarters() output.
 * @param {boolean}   [props.startOpen]      Open the first list, for a site with no posts.
 * @param {Function}  props.onStarter        Called with the chosen row.
 * @param {Array}     props.conversations    Past chats, newest first.
 * @param {Function}  props.onOpenChat       Called with a chat ID.
 * @param {Function}  props.onShowHistory    Opens the history.
 * @param {Object}    [props.links]          `plumeData.links`.
 * @param {boolean}   [props.canMakePage]    Whether chat may write a page here.
 * @param {boolean}   [props.showOwnKeyLine] Chat spends Plume credits although the site has a key.
 * @param {string}    [props.settingsUrl]    Settings screen, or '' when the person cannot open it.
 * @return {ReactElement} The home.
 *
 * @example
 * <HomeLaunch askBox={ composer } lists={ buildStarters( null ) } onStarter={ fill } conversations={ [] } onOpenChat={ open } onShowHistory={ show } />
 */
export default function HomeLaunch( {
	askBox,
	lists,
	startOpen = false,
	onStarter,
	conversations,
	onOpenChat,
	onShowHistory,
	links = {},
	canMakePage = false,
	showOwnKeyLine = false,
	settingsUrl = '',
} ) {
	// Undefined until a chip is pressed, so a list can still open by itself.
	const [ chosen, setChosen ] = useState();
	const fallback = startOpen ? lists[ 0 ]?.id : null;
	const openId = undefined === chosen ? fallback : chosen;
	const open = lists.find( ( list ) => list.id === openId );

	const ownKeyHow = __(
		'To use your own API key, choose that provider as your default in Settings.',
		'plume'
	);

	return (
		<div className="plume-home">
			<div className="plume-home-column">
				<div className="plume-home-intro plume-home-intro--centred">
					<h2 className="plume-home-heading">
						{ __(
							'What shall we do on your site today?',
							'plume'
						) }
					</h2>
					<p className="plume-home-muted">
						{ canMakePage
							? __(
									'I write, improve and check your posts and make new pages, showing each step.',
									'plume'
								)
							: __(
									'I write, improve and check your posts, and show each step.',
									'plume'
								) }{ ' ' }
						{ /* SEO details default to being written without a card, so "anything" would not be true. */ }
						{ __(
							"Unless Plume's settings say otherwise, I ask before saving posts and pages, but save SEO details straight away.",
							'plume'
						) }
					</p>
				</div>

				<div className="plume-home-ask">
					{ askBox }
					{ showOwnKeyLine && (
						<p className="plume-home-muted plume-home-note">
							{ __( 'Chat uses Plume credits.', 'plume' ) }{ ' ' }
							{ settingsUrl ? (
								<a href={ settingsUrl }>{ ownKeyHow }</a>
							) : (
								ownKeyHow
							) }
						</p>
					) }
				</div>

				<div className="plume-home-starters">
					<div className="plume-home-chips">
						{ lists.map( ( { id, label, icon: Icon } ) => (
							<Button
								key={ id }
								className="plume-home-chip"
								aria-expanded={ openId === id }
								onClick={ () =>
									setChosen( openId === id ? null : id )
								}
							>
								<Icon
									size={ 16 }
									strokeWidth={ 1.75 }
									aria-hidden="true"
								/>
								{ label }
							</Button>
						) ) }
					</div>
					{ open && (
						<NavigableMenu
							className="plume-home-rows"
							aria-label={ open.label }
						>
							{ open.rows.map( ( row ) => (
								<MenuItem
									key={ row.id }
									className="plume-home-row"
									onClick={ () => onStarter( row ) }
								>
									<span className="plume-home-row__label">
										{ row.label }
									</span>
									<ChevronRight
										size={ 16 }
										aria-hidden="true"
									/>
								</MenuItem>
							) ) }
						</NavigableMenu>
					) }
				</div>

				<HomeCard card={ links.card } />

				{ links.notice?.text && isSafeHref( links.notice.url ) && (
					<a
						className="plume-home-link plume-home-waiting"
						href={ links.notice.url }
					>
						{ links.notice.text }
					</a>
				) }

				{ conversations.length > 0 && (
					<section
						className="plume-home-recent"
						aria-labelledby="plume-home-recent"
					>
						<div className="plume-home-recent__head">
							<h3 id="plume-home-recent">
								{ __( 'Recent', 'plume' ) }
							</h3>
							<Button variant="link" onClick={ onShowHistory }>
								{ __( 'All chats', 'plume' ) }
							</Button>
						</div>
						<ul>
							{ conversations
								.slice( 0, RECENT )
								.map( ( chat ) => (
									<li key={ chat.id }>
										<button
											type="button"
											className="plume-home-recent__chat"
											onClick={ () =>
												onOpenChat( chat.id )
											}
										>
											<span className="plume-home-recent__title">
												{ chat.title ||
													__( 'Untitled', 'plume' ) }
											</span>
											<span className="plume-home-muted">
												{ relativeDate(
													chat.updated_at
												) }
											</span>
										</button>
									</li>
								) ) }
						</ul>
					</section>
				) }

				<AlsoInPlume links={ links } />
			</div>
		</div>
	);
}
