import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { Button } from '@wordpress/components';
import { X } from 'lucide-react';

/** User meta that remembers the dismissal; registered in CalendarPage::register_meta(). */
export const DISMISS_META_KEY = 'plume_calendar_pro_box_dismissed';

/**
 * A quiet, dismissible pointer to Plume Pro, shown on the Calendar only.
 *
 * Whether to show it is decided in PHP (`proBox` is null unless the user is an
 * administrator on the free plan who has not dismissed it). It is static text
 * with no price and no credit amount. Dismissal hides it at once and is stored
 * per user through core's `users/me` route; a failed save is silent, so the box
 * simply returns on the next visit.
 *
 * @param {Object}  props
 * @param {?Object} props.proBox           `{ upgradeUrl }`, or null when the box must not show.
 * @param {string}  props.proBox.upgradeUrl The Upgrade screen.
 * @return {ReactElement|null} The box, or nothing.
 */
export default function ProBox( { proBox } ) {
	const [ dismissed, setDismissed ] = useState( false );

	if ( ! proBox?.upgradeUrl || dismissed ) {
		return null;
	}

	const dismiss = () => {
		setDismissed( true );
		apiFetch( {
			path: '/wp/v2/users/me',
			method: 'POST',
			data: { meta: { [ DISMISS_META_KEY ]: true } },
		} ).catch( () => {} );
	};

	return (
		<aside
			className="plume-calendar__pro"
			aria-labelledby="plume-calendar-pro-heading"
		>
			<h2 id="plume-calendar-pro-heading">
				{ __( 'More with Plume Pro', 'plume' ) }
			</h2>
			<p>
				{ __(
					'A larger monthly allowance, larger models and tools for working on many posts at once.',
					'plume'
				) }
			</p>
			<a href={ proBox.upgradeUrl }>{ __( 'See Plume Pro', 'plume' ) }</a>
			<Button
				className="plume-calendar__pro-dismiss"
				icon={ <X size={ 16 } /> }
				label={ __( 'Dismiss', 'plume' ) }
				onClick={ dismiss }
			/>
		</aside>
	);
}
