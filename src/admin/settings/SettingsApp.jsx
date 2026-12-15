import { useState, useEffect } from '@wordpress/element';
import { TabPanel, Notice, Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import ProvidersTab from './ProvidersTab';
import VoiceTab from './VoiceTab';
import FeaturesTab from './FeaturesTab';
import PageHeader from '../../shared/PageHeader';
import Screen from '../../shared/Screen';

const TABS = [
	{ name: 'providers', title: __( 'Providers', 'plume' ) },
	{ name: 'voice', title: __( 'Voice', 'plume' ) },
	{ name: 'features', title: __( 'Features', 'plume' ) },
];

/**
 * The tab named in the address (`?tab=voice`), when it is one of ours.
 *
 * Lets other Plume screens link to a tab. Anything not in TABS is ignored.
 *
 * @return {string|undefined} Tab name, or undefined to open the first tab.
 */
function tabFromUrl() {
	try {
		const name = new URL( window.location.href ).searchParams.get( 'tab' );
		return TABS.some( ( tab ) => tab.name === name ) ? name : undefined;
	} catch {
		return undefined;
	}
}

/**
 * Root settings application with tabbed navigation (Providers, Voice, Features).
 *
 * Loads settings from the REST API on mount and passes a saveSettings function
 * down to each tab, which applies a partial patch to the settings state and
 * persists it via POST.
 *
 * @return {ReactElement}
 */
export default function SettingsApp() {
	const [ settings, setSettings ] = useState( null );
	const [ isSaving, setIsSaving ] = useState( false );
	const [ saveResult, setSaveResult ] = useState( null ); // 'success' | 'error' | null
	const [ loadFailed, setLoadFailed ] = useState( false );

	function loadSettings() {
		setLoadFailed( false );
		apiFetch( { path: '/plume/v1/settings' } )
			.then( setSettings )
			.catch( () => setLoadFailed( true ) );
	}

	useEffect( loadSettings, [] );

	async function saveSettings( patch ) {
		setIsSaving( true );
		setSaveResult( null );
		try {
			await apiFetch( {
				path: '/plume/v1/settings',
				method: 'POST',
				data: patch,
			} );
			setSettings( ( prev ) => {
				const next = { ...prev, ...patch };
				if ( patch.api_keys && prev?.api_keys ) {
					next.api_keys = { ...prev.api_keys, ...patch.api_keys };
				}
				// The list is rows, the patch is one mode per action: update the rows.
				if (
					patch.tool_permissions &&
					Array.isArray( prev?.tool_permissions )
				) {
					next.tool_permissions = prev.tool_permissions.map(
						( row ) => ( {
							...row,
							mode:
								patch.tool_permissions[ row.action ] ??
								row.mode,
						} )
					);
				}
				return next;
			} );
			setSaveResult( 'success' );
			return true;
		} catch {
			setSaveResult( 'error' );
			return false;
		} finally {
			setIsSaving( false );
		}
	}

	const handleRunSetup = async () => {
		const data = window.plumeData ?? {};
		await window.fetch( `${ data.restUrl ?? '' }/onboarding`, {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': data.nonce ?? '',
			},
			body: JSON.stringify( { seen: false } ),
		} );
		window.location.href = 'admin.php?page=plume';
	};

	const tabProps = { settings, saveSettings, isSaving };

	return (
		<Screen
			className="plume-settings-shell"
			header={
				<PageHeader
					title={ __( 'Settings', 'plume' ) }
					description={ __(
						'Connect AI providers and choose how Plume writes.',
						'plume'
					) }
				/>
			}
		>
			{ saveResult && (
				<Notice
					status={ saveResult === 'success' ? 'success' : 'error' }
					isDismissible
					onRemove={ () => setSaveResult( null ) }
				>
					{ saveResult === 'success'
						? __( 'Saved successfully', 'plume' )
						: __( 'Save failed — please try again', 'plume' ) }
				</Notice>
			) }

			<TabPanel
				tabs={ TABS }
				className="plume-settings-tabpanel"
				initialTabName={ tabFromUrl() }
			>
				{ ( tab ) => {
					if ( settings === null && loadFailed ) {
						return (
							<Notice status="error" isDismissible={ false }>
								{ __(
									'Your settings could not be loaded. Check your connection and try again.',
									'plume'
								) }{ ' ' }
								<Button variant="link" onClick={ loadSettings }>
									{ __( 'Try again', 'plume' ) }
								</Button>
							</Notice>
						);
					}
					if ( settings === null ) {
						return (
							<div className="plume-settings-loading">
								{ __( 'Loading settings…', 'plume' ) }
							</div>
						);
					}
					if ( tab.name === 'providers' ) {
						return <ProvidersTab { ...tabProps } />;
					}
					if ( tab.name === 'voice' ) {
						return <VoiceTab { ...tabProps } />;
					}
					if ( tab.name === 'features' ) {
						return <FeaturesTab { ...tabProps } />;
					}
				} }
			</TabPanel>

			<div className="plume-settings-section plume-settings-setup">
				<div className="plume-settings-label">
					{ __( 'Setup', 'plume' ) }
				</div>
				<p className="plume-settings-description">
					{ __(
						'Re-run the onboarding wizard to change your API connection or provider settings.',
						'plume'
					) }
				</p>
				<button
					type="button"
					className="plume-btn plume-btn--secondary"
					onClick={ handleRunSetup }
				>
					{ __( 'Run setup again', 'plume' ) }
				</button>
			</div>
		</Screen>
	);
}
