import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { TabPanel } from '@wordpress/components';
import RunsTab from './RunsTab';

const TAB_NAMES = [ 'upcoming', 'running', 'history' ];

/**
 * The tab named in the address (`?tab=history`), when it is one of ours.
 *
 * Lets other Plume screens link to a tab. Anything else opens the first tab.
 *
 * @return {string} A tab name.
 */
function tabFromUrl() {
	try {
		const name = new URL( window.location.href ).searchParams.get( 'tab' );
		return TAB_NAMES.includes( name ) ? name : TAB_NAMES[ 0 ];
	} catch {
		return TAB_NAMES[ 0 ];
	}
}

/**
 * The Activity tab of the Calendar: what is coming up, what is running and what has finished.
 *
 * Each tab asks for its own data, and only the tab on screen does: a tab that is not selected is told
 * it is not active, so it sends nothing and polls nothing.
 *
 * @return {ReactElement} The tab's body.
 */
export default function ActivityApp() {
	const [ initial ] = useState( tabFromUrl );
	const [ current, setCurrent ] = useState( initial );

	const tabs = [
		{ name: 'upcoming', title: __( 'Upcoming', 'plume-pro' ) },
		{ name: 'running', title: __( 'Running now', 'plume-pro' ) },
		{ name: 'history', title: __( 'History', 'plume-pro' ) },
	];

	return (
		<TabPanel
			tabs={ tabs }
			className="plume-activity-tabs"
			initialTabName={ initial }
			onSelect={ setCurrent }
		>
			{ ( tab ) => (
				<RunsTab
					key={ tab.name }
					view={ tab.name }
					active={ current === tab.name }
				/>
			) }
		</TabPanel>
	);
}
