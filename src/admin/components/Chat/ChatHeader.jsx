import { __ } from '@wordpress/i18n';
import { History, SquarePen } from 'lucide-react';
import { Button } from '@wordpress/components';
import CreditsBadge from '../../home/CreditsBadge';
import PlumeLogo from '../../../shared/PlumeLogo';

/**
 * The bar above the chat screen: credits, History and New chat.
 *
 * @param {Object}   props
 * @param {?Object}  props.credits          Credits left of the month's allowance; null when chat spends none.
 * @param {boolean}  props.isPaid           Whether the site is on a paid plan.
 * @param {string}   [props.usageUrl]       Plan and usage screen.
 * @param {boolean}  props.isPhone          Show icons in place of words.
 * @param {Object}   props.historyButtonRef Ref for the History button, so focus can return to it.
 * @param {Function} props.onShowHistory    Opens the list of past chats.
 * @param {Function} props.onNewChat        Goes home for a new chat.
 * @return {ReactElement}
 */
export default function ChatHeader( {
	credits,
	isPaid,
	usageUrl,
	isPhone,
	historyButtonRef,
	onShowHistory,
	onNewChat,
} ) {
	return (
		<header className="plume-home-header">
			<PlumeLogo />
			{ /* Product name, deliberately not translated. */ }
			<h1 className="plume-home-header__title">Plume</h1>
			<div className="plume-home-header__actions">
				<CreditsBadge
					credits={ credits }
					isPaid={ isPaid }
					usageUrl={ usageUrl }
					compact={ isPhone }
				/>
				<Button
					ref={ historyButtonRef }
					className="plume-home-action"
					onClick={ onShowHistory }
					label={ __( 'History', 'plume' ) }
					aria-haspopup="dialog"
				>
					{ isPhone ? (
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
					{ isPhone ? (
						<SquarePen size={ 20 } strokeWidth={ 1.5 } />
					) : (
						__( 'New chat', 'plume' )
					) }
				</Button>
			</div>
		</header>
	);
}
