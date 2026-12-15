import { useState, useCallback } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import PageHeader from '../../shared/PageHeader';
import Screen from '../../shared/Screen';
import StatusBanner from './StatusBanner';
import ContentBriefing from './ContentBriefing';
import HomeCategories from './HomeCategories';
import ActionLedHome from './ActionLedHome';
import UsageWidget from './UsageWidget';
import ResourceList from './ResourceList';
import PageFooter from './PageFooter';
import OnboardingPage from './OnboardingPage';
import ConsentCard, { saveConsent } from './ConsentCard';
import './dashboard.css';

/**
 * Root dashboard application shown on the main Plume admin page.
 *
 * Reads all page data from the `plumeDashboard` global injected by PHP.
 * Renders the onboarding wizard in place of the normal dashboard when
 * `onboardingSeen` is false, so first-time users are guided through setup.
 *
 * Admins who never answered the usage-sharing question (for example sites updated
 * from a version without it, or setup skipped) see the consent card below the status
 * banner on every visit until they choose. Whether it shows is decided once per page
 * load, so the thanks message stays after a choice.
 *
 * @return {ReactElement}
 */
export default function DashboardApp() {
	const data = window.plumeDashboard ?? {};
	const {
		bannerState = 'none',
		onboardingSeen = true,
		usage = null,
		version = '',
		nonce = '',
		restUrl = '',
		runSetupUrl = '#',
		urls = {},
		resourceUrls = {},
		telemetryConsent = 'unset',
		telemetryAvailable = false,
		creditStatus = null,
		settingsUrl = '',
		flowUrls = {},
		homeActions = {},
		home = {},
	} = data;
	// On by default; the plume_home_action_led filter turns it off in PHP.
	const actionLed = home.actionLed !== false;

	// Hooks run before the onboarding early return (rules of hooks).
	const [ showConsentCard ] = useState(
		telemetryAvailable && telemetryConsent === 'unset'
	);
	const handleConsent = useCallback(
		( value ) => saveConsent( restUrl, nonce, value, 'dashboard' ),
		[ restUrl, nonce ]
	);

	if ( ! onboardingSeen ) {
		return (
			<OnboardingPage
				nonce={ nonce }
				restUrl={ restUrl }
				urls={ urls }
				telemetryConsent={ telemetryConsent }
				telemetryAvailable={ telemetryAvailable }
				flowUrls={ flowUrls }
				creditStatus={ creditStatus }
				settingsUrl={ settingsUrl }
			/>
		);
	}

	return (
		<Screen
			className="plume-dashboard"
			header={
				<PageHeader
					title={ __( 'Dashboard', 'plume' ) }
					description={ __(
						'AI writing, SEO and images for your WordPress site.',
						'plume'
					) }
					actions={
						<span className="plume-dash-version">
							{ sprintf(
								/* translators: %s: plugin version number, e.g. "1.2.0". */
								__( 'v%s', 'plume' ),
								version
							) }
						</span>
					}
				/>
			}
		>
			<StatusBanner
				bannerState={ bannerState }
				urls={ urls }
				creditStatus={ creditStatus }
				settingsUrl={ settingsUrl }
			/>

			{ showConsentCard && (
				<ConsentCard placement="dashboard" onChoose={ handleConsent } />
			) }

			{ actionLed ? (
				<ActionLedHome
					home={ home }
					homeActions={ homeActions }
					urls={ urls }
					settingsUrl={ settingsUrl }
				/>
			) : (
				<ContentBriefing flowUrls={ flowUrls } urls={ urls } />
			) }

			<div className="plume-dash-body">
				{ ! actionLed && (
					<HomeCategories
						categories={ homeActions.categories }
						actions={ homeActions.actions }
					/>
				) }
				<UsageWidget
					usage={ usage }
					resetAt={ creditStatus?.reset_at ?? '' }
				/>
				<ResourceList
					resourceUrls={ resourceUrls }
					version={ version }
				/>
			</div>

			<PageFooter urls={ urls } runSetupUrl={ runSetupUrl } />
		</Screen>
	);
}
