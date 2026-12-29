import { __ } from '@wordpress/i18n';
import { History, SquarePen, X } from 'lucide-react';
import { Button } from '@wordpress/components';
import CreditsBadge from '../../home/CreditsBadge';
import PlumeLogo from '../../../shared/PlumeLogo';

/**
 * The bar above the chat: credits, History and New chat, and Close where the
 * chat can be closed.
 *
 * @param {Object}   props
 * @param {?Object}  props.credits          Credits left of the month's allowance; null when chat spends none.
 * @param {boolean}  props.isPaid           Whether the site is on a paid plan.
 * @param {string}   [props.usageUrl]       Plan and usage screen.
 * @param {boolean}  props.isCompact        Show icons in place of words.
 * @param {Object}   props.historyButtonRef Ref for the History button, so focus can return to it.
 * @param {Function} props.onShowHistory    Opens the list of past chats.
 * @param {Function} props.onNewChat        Goes home for a new chat.
 * @param {boolean}  [props.historyIsOpen]  Set where History opens in place, not in a dialog.
 * @param {?Function} [props.onClose]       Closes the chat.
 * @return {ReactElement}
 */
export default function ChatHeader( {
	credits,
	isPaid,
	usageUrl,
	isCompact,
	historyButtonRef,
	onShowHistory,
	onNewChat,
	historyIsOpen,
	onClose = null,
} ) {
	const inPlace = historyIsOpen !== undefined;
	// Beside a post the page already has its one h1.
	const Title = onClose ? 'h2' : 'h1';
	return (
		<header className="plume-home-header">
			<PlumeLogo />
			{ /* Product name, deliberately not translated. */ }
			<Title className="plume-home-header__title">Plume</Title>
			<div className="plume-home-header__actions">
				<CreditsBadge
					credits={ credits }
					isPaid={ isPaid }
					usageUrl={ usageUrl }
					compact={ isCompact }
				/>
				<Button
					ref={ historyButtonRef }
					className="plume-home-action"
					onClick={ onShowHistory }
					label={ __( 'History', 'plume' ) }
					aria-haspopup={ inPlace ? undefined : 'dialog' }
					aria-pressed={ inPlace ? historyIsOpen : undefined }
				>
					{ isCompact ? (
						<History size={ 20 } strokeWidth={ 1.5 } />
					) : (
						__( 'History', 'plume' )
					) }
				</Button>
				<Button
					className="plume-home-action"
					onClick={ onNewChat }
					label={ __( 'New chat', 'plume' ) }
				>
					{ isCompact ? (
						<SquarePen size={ 20 } strokeWidth={ 1.5 } />
					) : (
						__( 'New chat', 'plume' )
					) }
				</Button>
				{ onClose && (
					<Button
						className="plume-home-action"
						onClick={ onClose }
						label={ __( 'Close', 'plume' ) }
					>
						<X size={ 20 } strokeWidth={ 1.5 } />
					</Button>
				) }
			</div>
		</header>
	);
}
