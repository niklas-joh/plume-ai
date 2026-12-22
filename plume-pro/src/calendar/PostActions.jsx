import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { getSettings } from '@wordpress/date';
import { Button, DateTimePicker, Dropdown } from '@wordpress/components';
import {
	addDays,
	DEFAULT_WRITE_TIME,
	getStartOfWeek,
	isAheadEnough,
	isUndatedDraft,
	todayIso,
} from './dateMath';

/**
 * Whether a PHP time format shows a 12 hour clock.
 *
 * @param {string} format Site time format, e.g. `g:i a`.
 * @return {boolean} True when it has an `a` or `A` that is not escaped.
 */
export const is12Hour = ( format ) =>
	/[aA]/.test( String( format ).replace( /\\./g, '' ) );

/**
 * Civil day of a picker date, read in the browser's zone, which is how the picker built it.
 *
 * @param {Date} date A day from the picker's calendar.
 * @return {string} `YYYY-MM-DD`.
 */
export const pickerDay = ( date ) =>
	[
		date.getFullYear(),
		String( date.getMonth() + 1 ).padStart( 2, '0' ),
		String( date.getDate() ).padStart( 2, '0' ),
	].join( '-' );

/**
 * Where the picker opens: the post's own date, or tomorrow at the same time.
 *
 * A missed or undated post has no future time to start from.
 *
 * @param {Object}  post   REST post.
 * @param {boolean} missed Whether a scheduled post passed its time.
 * @return {string} `YYYY-MM-DDTHH:mm:ss`.
 */
const startValue = ( post, missed ) => {
	const tomorrow = addDays( todayIso(), 1 );
	if ( isUndatedDraft( post ) ) {
		return `${ tomorrow }T${ DEFAULT_WRITE_TIME }:00`;
	}
	return missed ? `${ tomorrow }T${ post.date.slice( 11, 19 ) }` : post.date;
};

/**
 * The "Change date" popover for one post: the keyboard and touch way to move it.
 *
 * Dragging has no keyboard or touch route, so everything a drag can do is here
 * too, with WordPress's own date and time picker. The picker is only the way to
 * choose a value: the five minute rule is checked here and again before the
 * write, on the site's clock.
 *
 * @param {Object}   props
 * @param {Object}   props.post           REST post (`future` or `draft`).
 * @param {boolean}  props.missed         Whether a scheduled post passed its time.
 * @param {boolean}  props.busy           Whether a write is running.
 * @param {number}   props.minLeadMinutes Minimum minutes ahead to stay scheduled.
 * @param {Function} props.onAction       `( action, local ) => void`, see buildPatch().
 * @return {ReactElement} The popover toggle.
 */
export default function PostActions( {
	post,
	missed,
	busy,
	minLeadMinutes,
	onAction,
} ) {
	const title = post.title?.raw || __( '(no title)', 'plume-pro' );
	const [ value, setValue ] = useState( () => startValue( post, missed ) );
	const settings = getSettings();
	const ahead = isAheadEnough( value, Date.now(), minLeadMinutes );

	return (
		<Dropdown
			className="plume-calendar__actions"
			popoverProps={ { placement: 'bottom-start' } }
			renderToggle={ ( { isOpen, onToggle } ) => (
				<Button
					className="plume-calendar__change"
					variant="tertiary"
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
							title
						) }
					</span>
				</Button>
			) }
			renderContent={ ( { onClose } ) => {
				const act = ( action ) => {
					onClose();
					onAction( action, value );
				};
				return (
					<div className="plume-calendar__popover">
						<DateTimePicker
							currentDate={ value }
							onChange={ ( next ) =>
								setValue( String( next ).slice( 0, 19 ) )
							}
							is12Hour={ is12Hour( settings.formats.time ) }
							startOfWeek={ getStartOfWeek() }
							isInvalidDate={
								'future' === post.status
									? ( date ) => pickerDay( date ) < todayIso()
									: undefined
							}
						/>
						{ 'draft' === post.status && (
							<>
								<Button
									variant="primary"
									disabled={ ! ahead }
									onClick={ () => act( 'schedule' ) }
								>
									{ __( 'Schedule', 'plume-pro' ) }
								</Button>
								<Button
									variant="secondary"
									onClick={ () => act( 'saveDate' ) }
								>
									{ __( 'Save date only', 'plume-pro' ) }
								</Button>
							</>
						) }
						{ 'future' === post.status && (
							<>
								{ missed && (
									<Button
										variant="primary"
										onClick={ () => act( 'publishNow' ) }
									>
										{ __( 'Publish now', 'plume-pro' ) }
									</Button>
								) }
								<Button
									variant={ missed ? 'secondary' : 'primary' }
									disabled={ ! ahead }
									onClick={ () => act( 'reschedule' ) }
								>
									{ __( 'Reschedule', 'plume-pro' ) }
								</Button>
								<Button
									variant="secondary"
									onClick={ () => act( 'toDraft' ) }
								>
									{ __( 'Move back to drafts', 'plume-pro' ) }
								</Button>
							</>
						) }
						{ ! ahead && (
							<p className="plume-calendar__note">
								{ sprintf(
									/* translators: %d: minutes. */
									__(
										'To schedule, choose a time at least %d minutes from now.',
										'plume-pro'
									),
									minLeadMinutes
								) }
							</p>
						) }
						{ missed && (
							<p className="plume-calendar__note">
								{ __(
									'Publish now goes live straight away.',
									'plume-pro'
								) }
							</p>
						) }
					</div>
				);
			} }
		/>
	);
}
