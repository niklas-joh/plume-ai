import { memo, useState, useEffect, useRef } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { Copy, Check, RotateCcw } from 'lucide-react';
import MarkdownContent from '../../../shared/MarkdownContent';
import SeoPlanCard from './SeoPlanCard';
import OutOfCreditsNotice from '../../../shared/OutOfCreditsNotice';
import ChatNextSteps from './ChatNextSteps';
import { followUpsForReply } from './chatPostActions';
import StepList from './StepList';
import EditPageCard from './EditPageCard';
import LinkCard from './LinkCard';
import PageCard from './PageCard';
import ProHint from '../../../shared/ProHint';
import { DEFAULT_WEBSITE_URL } from '../../../shared/constants';
import { parseRevisionMessage } from './revisionMessage';
import { otherPostNote, useChatHost } from './ChatHost';

/**
 * The SEO card, applied the way the place it is shown in applies things.
 *
 * @param {Object} props Passed to SeoPlanCard.
 * @return {ReactElement} The card.
 */
function HostedSeoCard( props ) {
	const host = useChatHost();
	const { blockedReason } = host.useGuard( props.plan );
	return (
		<SeoPlanCard
			{ ...props }
			execute={ host.execute }
			surface={ host.surface }
			blockedReason={ blockedReason }
			note={ otherPostNote( host, props.plan ) }
		/>
	);
}

/**
 * What came of a change asked for in the post open beside the chat.
 *
 * @param {Object}  props
 * @param {Object}  props.card     The reply's `edit_card`.
 * @param {boolean} props.isNewest The last message, with no reply on its way.
 * @return {?ReactElement} Nothing away from the editor.
 */
function HostedPostChange( { card, isNewest } ) {
	const { PostChangeCard } = useChatHost();
	return PostChangeCard ? (
		<PostChangeCard card={ card } isNewest={ isNewest } />
	) : null;
}

/**
 * Renders a single chat message bubble.
 *
 * AI messages are rendered as sanitised Markdown; user messages are plain text,
 * except revision requests from the review drawer, which show each comment
 * beneath the text it refers to.
 * A reply that used tools shows its steps above the text, folded into
 * "Finished 3 steps" (see StepList).
 * Error messages receive an additional error modifier class. When an AI message
 * includes a pending plan of SEO details, a SeoPlanCard approval widget is rendered
 * below the text. A plan for a post, new or changed, opens in the review drawer instead.
 *
 * @param {Object}  props
 * @param {Object}  props.message              Message object from the conversation history.
 * @param {string}   props.message.role           Either 'user' or 'assistant'.
 * @param {string}   props.message.content        Message text (Markdown for AI, plain text for user).
 * @param {string}   [props.message.quote]        The first words of the part picked in the post when it was sent.
 * @param {number}   [props.message.credits] Credit cost displayed in the meta line for AI messages.
 * @param {string}   [props.message.model_label]  Model name, shown beside the tokens only.
 * @param {number|string} [props.message.tokens]  Tokens used, shown in place of credits when chat runs on
 *                                           the provider connected in WordPress.
 * @param {boolean}  [props.message.isError]      When true, applies the error modifier class.
 * @param {boolean}  [props.message.outOfCredits] When true, renders the out-of-credits notice instead of the error text.
 * @param {Object}   [props.message.pending_plan] Pending plan data; a plan of SEO details renders a SeoPlanCard.
 * @param {Array}    [props.message.steps]        Tool calls of the turn, `{tool, label, ok}`; shown as a folded step list.
 * @param {Array}    [props.message.post_actions] Posts the reply changed; renders next steps for each (see ChatNextSteps).
 * @param {Object}   [props.message.page_card]    A page the reply wrote; renders a PageCard.
 * @param {Object}   [props.message.edit_card]    A change to make on a page; renders an EditPageCard.
 * @param {Object}   [props.message.link_card]    A way on to a Plume screen; renders a LinkCard.
 * @param {Function} [props.onRetry]             When given on an error message, renders a "Try again" button that calls it.
 * @param {boolean}  [props.isLoading]           Disables "Try again" while a reply is on its way.
 * @param {Function} [props.onPlanDismiss]       Called with the plan id after the user dismisses its card.
 * @param {boolean}  [props.isNewest]            The last message, with no reply on its way.
 * @param {Object}   [props.followUp]            Context for followUpsForReply(), given to the newest message only.
 * @param {Function} [props.onPrompt]            Fills the message box, for the next steps that need it.
 * @param {Function} [props.onPostChanged]       Called when an approval card in this bubble saved a change.
 * @param {Function} [props.onCost]              Counts what a page card used after the reply.
 * @param {number}   [props.chatId]              The chat, for a card that links to it from the editor.
 * @param {string}   [props.contactHint]         Link for the line about changing a detail everywhere, when this
 *                                              reply is the one to show it (see MessageList).
 * @return {ReactElement}
 */
function MessageBubble( {
	message,
	onRetry,
	isLoading = false,
	onPlanDismiss,
	isNewest = false,
	followUp,
	onPrompt,
	onPostChanged,
	chatId,
	contactHint = '',
	onCost,
} ) {
	const host = useChatHost();
	// The post whose SEO details were approved on this bubble's card.
	const [ savedSeo, setSavedSeo ] = useState( null );
	const onSeoApplied = ( response ) => {
		if ( response.post_action && ( response.updated?.length ?? 0 ) > 0 ) {
			setSavedSeo( response.post_action );
		}
		onPostChanged?.();
	};
	const isAI = message.role === 'assistant';
	const usesConnected = !! window.plumeData?.connection?.usesConnected;
	const [ copied, setCopied ] = useState( false );
	const copiedTimerRef = useRef( null );
	useEffect( () => () => clearTimeout( copiedTimerRef.current ), [] );

	// navigator.clipboard only exists on secure origins; plain-HTTP admin sites
	// get no Copy button rather than one that throws.
	const canCopy =
		isAI &&
		! message.isError &&
		!! message.content &&
		typeof window.navigator?.clipboard?.writeText === 'function';

	async function copyReply() {
		try {
			// The raw Markdown, so pasting into the editor or a Markdown field
			// keeps headings, lists and emphasis.
			await window.navigator.clipboard.writeText( message.content );
			setCopied( true );
			clearTimeout( copiedTimerRef.current );
			copiedTimerRef.current = setTimeout(
				() => setCopied( false ),
				1500
			);
		} catch {
			// Permission denied or document not focused: nothing useful to show.
		}
	}
	const [ plan, setPlan ] = useState( message.pending_plan ?? null );

	// A plan can reach an already-rendered message: after a reload ChatApp
	// attaches the conversation's pending plan to its latest reply.
	const incomingPlanId = message.pending_plan?.id;
	useEffect( () => {
		if ( incomingPlanId ) {
			setPlan( message.pending_plan );
		}
		// Keyed on the id: a new object for the same plan must not undo a dismiss.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ incomingPlanId ] );

	function dismissPlan() {
		const planId = plan?.id;
		setPlan( null );
		if ( planId ) {
			onPlanDismiss?.( planId );
			// Best effort: without it the plan returns on reload until it expires.
			apiFetch( {
				path: `/plume/v1/plans/${ planId }`,
				method: 'DELETE',
			} ).catch( () => {} );
		}
	}
	const revision = isAI ? null : parseRevisionMessage( message.content );
	// Truthiness: the page data may send booleans as '1' and ''.
	// A stored reply carries its token count as text, a live one as a number.
	const tokens = Number( message.tokens ) || 0;
	const showTokens = usesConnected && tokens > 0;

	if ( message.outOfCredits ) {
		const { websiteUrl = DEFAULT_WEBSITE_URL, settingsUrl = '' } =
			window.plumeData ?? {};
		return (
			<div className="plume-bubble plume-bubble--ai">
				<OutOfCreditsNotice
					websiteUrl={ websiteUrl }
					screen={ host.screen }
					settingsUrl={ settingsUrl }
				/>
			</div>
		);
	}

	/**
	 * Picks the bubble body: Markdown for replies, a summary for revision
	 * requests, plain text otherwise.
	 *
	 * @return {ReactElement} Bubble content.
	 */
	function renderContent() {
		// A card's title is an add-on's plain words, so it is not read as Markdown.
		if ( isAI && message.link_card ) {
			return <p className="plume-bubble__plain">{ message.content }</p>;
		}
		if ( isAI ) {
			return (
				<MarkdownContent
					content={ message.content }
					className="plume-bubble__markdown"
				/>
			);
		}
		if ( revision ) {
			return (
				<div className="plume-bubble__revision">
					<p className="plume-bubble__revision-title">
						{ __( 'Revision requested', 'plume' ) }
					</p>
					{ revision.comments.length > 0 && (
						<ul className="plume-bubble__revision-list">
							{ revision.comments.map( ( c ) => (
								<li key={ `${ c.anchor ?? '' }:${ c.text }` }>
									{ c.anchor && (
										<blockquote className="plume-bubble__revision-anchor">
											{ c.anchor }
										</blockquote>
									) }
									<span className="plume-bubble__revision-text">
										{ c.text }
									</span>
								</li>
							) ) }
						</ul>
					) }
					{ revision.note && (
						<p className="plume-bubble__revision-note">
							<strong>{ __( 'Overall note:', 'plume' ) }</strong>{ ' ' }
							{ revision.note }
						</p>
					) }
				</div>
			);
		}
		return <p>{ message.content }</p>;
	}

	return (
		<div
			className={ `plume-bubble plume-bubble--${ isAI ? 'ai' : 'user' }${
				message.isError ? ' plume-bubble--error' : ''
			}` }
		>
			{ isAI && ! message.isError && (
				<StepList steps={ message.steps } />
			) }
			{ ! isAI && message.quote && (
				<p className="plume-bubble__quote">{ message.quote }</p>
			) }
			<div className="plume-bubble__content">{ renderContent() }</div>
			{ message.isError && onRetry && (
				<div className="plume-bubble__actions">
					<button
						type="button"
						className="plume-btn plume-btn--ghost plume-btn--sm"
						onClick={ onRetry }
						disabled={ isLoading }
					>
						<RotateCcw size={ 12 } strokeWidth={ 1.5 } />
						{ __( 'Try again', 'plume' ) }
					</button>
				</div>
			) }
			{ isAI && ( showTokens || message.credits > 0 ) && (
				<div className="plume-bubble__meta">
					<span>
						{ showTokens
							? [
									message.model_label,
									sprintf(
										/* translators: %s: number of AI tokens used. */
										_n(
											'%s token',
											'%s tokens',
											tokens,
											'plume'
										),
										tokens.toLocaleString()
									),
								]
									.filter( Boolean )
									.join( ', ' )
							: // The number is printed just before the word.
								// eslint-disable-next-line @wordpress/i18n-plural-placeholder
								`${ message.credits } ${ _n(
									'credit',
									'credits',
									message.credits,
									'plume'
								) }` }
					</span>
				</div>
			) }
			{ canCopy && (
				<div className="plume-bubble__actions">
					<button
						type="button"
						className="plume-btn plume-btn--ghost plume-btn--sm"
						onClick={ copyReply }
					>
						{ copied ? (
							<Check size={ 12 } strokeWidth={ 1.5 } />
						) : (
							<Copy size={ 12 } strokeWidth={ 1.5 } />
						) }
						{ /* The only place "Copied" is announced: MessageList's
						status region carries the waiting text, not this. */ }
						<span aria-live="polite">
							{ copied
								? __( 'Copied', 'plume' )
								: __( 'Copy', 'plume' ) }
						</span>
					</button>
				</div>
			) }
			{ isAI && message.page_card && (
				<PageCard
					card={ message.page_card }
					inEditor={ !! host.post }
					onCost={ onCost }
				/>
			) }
			{ isAI && message.edit_card && ! message.edit_card.post && (
				<EditPageCard
					card={ message.edit_card }
					chatId={ chatId }
					onPrompt={ onPrompt }
				/>
			) }
			{ isAI && message.edit_card?.post && (
				<HostedPostChange
					card={ message.edit_card }
					isNewest={ isNewest }
				/>
			) }
			{ isAI && message.link_card && (
				<LinkCard card={ message.link_card } />
			) }
			{ isAI && plan && plan.plan_type === 'seo' && (
				<HostedSeoCard
					plan={ plan }
					onDismiss={ dismissPlan }
					onApplied={ onSeoApplied }
					onPrompt={ onPrompt }
				/>
			) }
			{ isAI && ! message.isError && (
				<ChatNextSteps
					actions={ message.post_actions }
					followUps={
						followUp
							? followUpsForReply(
									// An approved card no longer holds the follow-ups back.
									savedSeo
										? {
												...message,
												pending_plan: null,
												post_actions: [ savedSeo ],
											}
										: message,
									followUp
								)
							: undefined
					}
					isNewest={ isNewest }
					onPrompt={ onPrompt }
					surface={ host.surface }
				/>
			) }
			{ isAI && contactHint && (
				<ProHint
					url={ contactHint }
					text={ __(
						'Is the old one on other pages too? Plume Pro can find them and change them together.',
						'plume'
					) }
					placement="chat_contact"
					closePath="/plume/v1/chat/contact-hint"
					screen={ host.screen }
				/>
			) }
		</div>
	);
}

// Memoised: a streaming update re-renders the list many times a second, and a
// finished message's props do not change then (MessageList keeps them stable).
export default memo( MessageBubble );
