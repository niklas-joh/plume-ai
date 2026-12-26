import {
	useCallback,
	useEffect,
	useLayoutEffect,
	useRef,
} from '@wordpress/element';
import { Button, Notice } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import UsageDashboard from './UsageDashboard';

const PLAN_ID = 'plume-plan';
const PLAN_HASH = `#${ PLAN_ID }`;

/**
 * Take `#plume-plan` off the address, so that coming back to the tab is not following the link again.
 *
 * @return {void}
 */
export function forgetPlanLink() {
	if ( PLAN_HASH === window.location.hash ) {
		window.history.replaceState(
			window.history.state,
			'',
			window.location.pathname + window.location.search
		);
	}
}

/**
 * Settings tab for the monthly credits, the plan, the connection and the licence.
 *
 * The credits come from the REST API when the tab opens. The rest is printed by
 * PHP (`SettingsPage::render()`), outside the settings app, and moved in here while
 * the tab is open, so that only PHP decides what it says. With the Usage module
 * off, or on the AI provider connected in WordPress, that part is all there is.
 *
 * An address ending in `#plume-plan` leads to that part.
 *
 * @param {Object}   props
 * @param {boolean}  props.outdated   Something the printed part depends on was changed since the page loaded, so the page is loaded again.
 * @param {Function} [props.navigate] Loads an address. Defaults to `window.location.assign`.
 * @return {ReactElement}
 */
export default function PlanTab( {
	outdated,
	navigate = ( url ) => window.location.assign( url ),
} ) {
	const { connection, hasUsage, settingsUrl = '' } = window.plumeData ?? {};
	const reload = () => navigate( `${ settingsUrl }&tab=usage` );

	useEffect( () => {
		if ( outdated ) {
			reload();
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps -- once, when the tab opens.
	}, [] );

	if ( outdated ) {
		// Seen for longer only by someone who chose to stay for an unsaved change.
		return (
			<Notice status="info" isDismissible={ false }>
				{ __(
					'Your settings have changed, so this tab needs to load again.',
					'plume'
				) }{ ' ' }
				<Button variant="link" onClick={ reload }>
					{ __( 'Load it again', 'plume' ) }
				</Button>
			</Notice>
		);
	}

	return (
		<PlanSections
			showUsage={ !! hasUsage && ! connection?.usesConnected }
		/>
	);
}

/**
 * The credits, and below them the part that PHP printed.
 *
 * @param {Object}  props
 * @param {boolean} props.showUsage Whether there are credits to show.
 * @return {ReactElement}
 */
function PlanSections( { showUsage } ) {
	const slot = useRef( null );

	useLayoutEffect( () => {
		const section = document.getElementById( PLAN_ID );
		if ( ! section ) {
			return undefined;
		}
		const { parentNode, nextSibling } = section;
		slot.current.append( section );
		section.hidden = false;
		if ( PLAN_HASH === window.location.hash ) {
			section.scrollIntoView();
			section.focus( { preventScroll: true } );
		}
		return () => {
			section.hidden = true;
			parentNode.insertBefore( section, nextSibling );
		};
	}, [] );

	// What loads above the section pushes it down.
	const returnToPlan = useCallback( () => {
		if ( PLAN_HASH === window.location.hash ) {
			document.getElementById( PLAN_ID )?.scrollIntoView();
		}
	}, [] );

	return (
		<div className="plume-plan-tab">
			{ showUsage && <UsageDashboard onReady={ returnToPlan } /> }
			<div ref={ slot } />
		</div>
	);
}
