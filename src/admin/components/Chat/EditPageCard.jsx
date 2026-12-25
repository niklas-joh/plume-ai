import { __ } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import { askKey } from '../../../shared/askKey';
import './page-card.css';

/**
 * The card for a change that is made on the page itself: one button that opens
 * the page in the WordPress editor with the person's words waiting in the box.
 * Nothing is sent until they press send there.
 *
 * @example
 * <EditPageCard card={ message.edit_card } />
 *
 * @param {Object} props
 * @param {Object} props.card          The reply's `edit_card`.
 * @param {number} props.card.id       Page.
 * @param {string} props.card.title    Page title.
 * @param {string} props.card.request  What the person asked.
 * @param {string} props.card.edit_url Editor address, empty while the page cannot be changed.
 * @return {ReactElement}
 */
export default function EditPageCard( { card } ) {
	function keepRequest() {
		try {
			window.sessionStorage.setItem( askKey( card.id ), card.request );
		} catch {
			// Storage is blocked: the page opens and the person types it again.
		}
	}

	return (
		<div className="plume-page-card">
			<div className="plume-page-card__body">
				<p className="plume-page-card__title">{ card.title }</p>
				{ card.edit_url ? (
					<Button
						__next40pxDefaultSize
						variant="primary"
						href={ card.edit_url }
						onClick={ keepRequest }
						// A new tab gets a copy of what is kept here.
						onAuxClick={ keepRequest }
					>
						{ __( 'Open the page to change it', 'plume' ) }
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
