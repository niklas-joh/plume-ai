import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { getSettings } from '@wordpress/date';
import { Button, DateTimePicker, Dropdown } from '@wordpress/components';
import { addDays, getStartOfWeek, isAheadEnough, todayIso } from './dateMath';
import { is12Hour, pickerDay } from './PostActions';

/**
 * Where the picker opens: the proposed time, or tomorrow at the same time when it has passed.
 *
 * @param {Object} proposal Proposal from the inbox route.
 * @return {string} `YYYY-MM-DDTHH:mm:ss`.
 */
const startValue = ( proposal ) =>
	proposal.datePassed
		? `${ addDays( todayIso(), 1 ) }T${ proposal.scheduledFor.slice( 11, 16 ) }:00`
		: `${ proposal.scheduledFor }:00`;

/**
 * The "Change date" popover for one proposed post: the keyboard and touch way to move it.
 *
 * The picker only chooses a value. The five minute rule is checked here for the button and again
 * on the server, on the site's clock, before anything is saved.
 *
 * @param {Object}   props
 * @param {Object}   props.proposal       Proposal from the inbox route.
 * @param {boolean}  props.busy           Whether a decision or a move is running.
 * @param {number}   props.minLeadMinutes Minimum minutes ahead.
 * @param {Function} props.onSave         `( local ) => void`, called with `YYYY-MM-DDTHH:mm:ss`.
 * @return {ReactElement} The popover toggle.
 */
export default function ProposalDate( {
	proposal,
	busy,
	minLeadMinutes,
	onSave,
} ) {
	const [ value, setValue ] = useState( () => startValue( proposal ) );
	const settings = getSettings();
	const ahead = isAheadEnough( value, Date.now(), minLeadMinutes );

	return (
		<Dropdown
			className="plume-calendar__actions"
			popoverProps={ { placement: 'bottom-start' } }
			renderToggle={ ( { isOpen, onToggle } ) => (
				<Button
					className="plume-calendar__change"
					variant={ proposal.datePassed ? 'secondary' : 'tertiary' }
					size="small"
					aria-expanded={ isOpen }
					disabled={ busy }
					accessibleWhenDisabled
					onClick={ onToggle }
				>
					{ __( 'Change date', 'plume-pro' ) }
					<span className="screen-reader-text">
						{ ' ' }
						{ sprintf(
							/* translators: %s: post title. */
							__( 'for %s', 'plume-pro' ),
							proposal.title || proposal.summary
						) }
					</span>
				</Button>
			) }
			renderContent={ ( { onClose } ) => (
				<div className="plume-calendar__popover">
					<DateTimePicker
						currentDate={ value }
						onChange={ ( next ) =>
							setValue( String( next ).slice( 0, 19 ) )
						}
						is12Hour={ is12Hour( settings.formats.time ) }
						startOfWeek={ getStartOfWeek() }
						isInvalidDate={ ( date ) =>
							pickerDay( date ) < todayIso()
						}
					/>
					<Button
						variant="primary"
						disabled={ ! ahead }
						onClick={ () => {
							onClose();
							onSave( value );
						} }
					>
						{ __( 'Save date', 'plume-pro' ) }
					</Button>
					{ ! ahead && (
						<p className="plume-calendar__note">
							{ sprintf(
								/* translators: %d: minutes. */
								__(
									'Choose a time at least %d minutes from now.',
									'plume-pro'
								),
								minLeadMinutes
							) }
						</p>
					) }
				</div>
			) }
		/>
	);
}
