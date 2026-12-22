import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { TabPanel } from '@wordpress/components';
import Screen from '../../../src/shared/Screen';
import PageHeader from '../../../src/shared/PageHeader';
import InboxApp from './InboxApp';
import RunsTab from './RunsTab';
import { useInbox } from './useInbox';

const TAB_NAMES = [ 'review', 'upcoming', 'running', 'history' ];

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
		return TAB_NAMES.includes( name ) ? name : 'review';
	} catch {
		return 'review';
	}
}

/**
 * The Activity screen: what Plume has for you to review, what is coming up, what is running and what it has finished.
 *
 * Owns the review inbox's state so the first tab's title can carry the number waiting. The run tabs
 * ask for their own data, and only the tab on screen does: a tab that is not selected is told it is
 * not active, so it sends nothing and polls nothing.
 *
 * @return {ReactElement} The screen.
 */
export default function ActivityApp() {
	const inbox = useInbox();
	const [ initial ] = useState( tabFromUrl );
	const [ current, setCurrent ] = useState( initial );

	const tabs = [
		{
			name: 'review',
			title:
				inbox.total > 0
					? sprintf(
							/* translators: %d: number of changes waiting for review. */
							__( 'Needs your review (%d)', 'plume-pro' ),
							inbox.total
						)
					: __( 'Needs your review', 'plume-pro' ),
		},
		{ name: 'upcoming', title: __( 'Upcoming', 'plume-pro' ) },
		{ name: 'running', title: __( 'Running now', 'plume-pro' ) },
		{ name: 'history', title: __( 'History', 'plume-pro' ) },
	];

	return (
		<Screen
			className="plume-screen--inbox"
			header={
				<PageHeader
					title={ __( 'Activity', 'plume-pro' ) }
					description={ __(
						'What Plume is doing for you: changes to review, work coming up, work in progress and what it has finished.',
						'plume-pro'
					) }
				/>
			}
		>
			<TabPanel
				tabs={ tabs }
				className="plume-activity-tabs"
				initialTabName={ initial }
				onSelect={ setCurrent }
			>
				{ ( tab ) =>
					'review' === tab.name ? (
						<InboxApp inbox={ inbox } />
					) : (
						<RunsTab
							key={ tab.name }
							view={ tab.name }
							active={ current === tab.name }
						/>
					)
				}
			</TabPanel>
		</Screen>
	);
}
