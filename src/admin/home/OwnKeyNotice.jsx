import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Notice } from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';

// The home draws its notices in more than one place, so a dismissal outlives a remount.
let dismissedKind = '';

/**
 * The notice that keys saved in Plume and Ollama are ending, on the home, which
 * shows no WordPress notices. Dismissing it is remembered for this person.
 *
 * @param {Object}  props
 * @param {?Object} [props.notice]    `plumeData.connection.ownKeyNotice`: `kind`, `message` and `choose`.
 * @param {string}  [props.settingsUrl] Settings screen.
 * @return {ReactElement|null} The notice, or nothing.
 *
 * @example
 * <OwnKeyNotice notice={ window.plumeData.connection.ownKeyNotice } settingsUrl={ window.plumeData.settingsUrl } />
 */
export default function OwnKeyNotice( { notice, settingsUrl = '' } ) {
	const [ dismissed, setDismissed ] = useState( dismissedKind );

	if ( ! notice || dismissed === notice.kind ) {
		return null;
	}

	function dismiss() {
		dismissedKind = notice.kind;
		setDismissed( notice.kind );
		// If it cannot be saved, the notice is simply back on the next page load.
		apiFetch( {
			path: '/plume/v1/connection/notice',
			method: 'POST',
			data: { kind: notice.kind },
		} ).catch( () => {} );
	}

	return (
		<Notice status="warning" onRemove={ dismiss }>
			{ notice.message }
			{ notice.choose && settingsUrl && (
				<a className="plume-home-notice__action" href={ settingsUrl }>
					{ __( 'Choose in Settings', 'plume' ) }
				</a>
			) }
		</Notice>
	);
}
