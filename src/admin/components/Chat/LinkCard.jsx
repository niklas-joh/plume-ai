import { __ } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import './page-card.css';

/**
 * The card that leads from a reply to a Plume screen: what is old, what is new,
 * and one button. The reply above it says what was found. Opening it changes
 * nothing.
 *
 * @example
 * <LinkCard card={ message.link_card } />
 *
 * @param {Object} props
 * @param {Object} props.card        The reply's `link_card`.
 * @param {string} props.card.button Button label.
 * @param {string} props.card.url    Address of the Plume screen.
 * @param {string} [props.card.from] What it says now.
 * @param {string} [props.card.to]   What it should say.
 * @param {string} [props.card.note] Short line beside the button.
 * @return {ReactElement}
 */
export default function LinkCard( { card } ) {
	return (
		<div className="plume-page-card">
			<div className="plume-page-card__body">
				{ card.from && (
					<p className="plume-page-card__from">
						<span className="screen-reader-text">
							{ __( 'Now:', 'plume' ) }{ ' ' }
						</span>
						<del>{ card.from }</del>
					</p>
				) }
				{ card.to && (
					<p className="plume-page-card__to">
						<span className="screen-reader-text">
							{ __( 'Change to:', 'plume' ) }{ ' ' }
						</span>
						{ card.to }
					</p>
				) }
				<div className="plume-page-card__way">
					<Button
						__next40pxDefaultSize
						variant="primary"
						href={ card.url }
					>
						{ card.button }
					</Button>
					{ card.note && (
						<span className="plume-page-card__note">
							{ card.note }
						</span>
					) }
				</div>
			</div>
		</div>
	);
}
