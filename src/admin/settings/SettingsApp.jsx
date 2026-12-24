import { useState, useEffect } from '@wordpress/element';
import { TabPanel, Notice, Button, Spinner } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import ProvidersTab from './ProvidersTab';
import VoiceTab from './VoiceTab';
import FeaturesTab from './FeaturesTab';
import { addToDraft, applyPatch, pruneDraft } from './draft';
import PageHeader from '../../shared/PageHeader';
import Screen from '../../shared/Screen';

const TABS = [
	{ name: 'providers', title: __( 'Providers', 'plume' ) },
	{ name: 'voice', title: __( 'Voice', 'plume' ) },
	{ name: 'features', title: __( 'Features', 'plume' ) },
];

/** The settings each tab's Save button sends. */
const VOICE_SETTINGS = [ 'site_voice' ];
const FEATURES_SETTINGS = [
	'enabled_modules',
	'allowed_post_types',
	'enable_write_tools',
	'tool_permissions',
];
const DRAFT_SETTINGS = [ ...VOICE_SETTINGS, ...FEATURES_SETTINGS ];

/**
 * The named entries of an object, leaving out those it does not have.
 *
 * @param {Object}   object Source.
 * @param {string[]} names  Keys to keep.
 * @return {Object} A new object.
 */
function pick( object, names ) {
	return Object.fromEntries(
		names
			.filter( ( name ) => name in object )
			.map( ( name ) => [ name, object[ name ] ] )
	);
}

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
 * Loads settings from the REST API on mount. The Providers tab saves as it goes,
 * through `saveSettings`. The Voice and Features tabs collect their changes in a
 * draft held here, so that it survives a switch of tab, and send it when the
 * person chooses "Save changes".
 *
 * @return {ReactElement}
 */
export default function SettingsApp() {
	const [ settings, setSettings ] = useState( null );
	const [ isSaving, setIsSaving ] = useState( false );
	const [ saveResult, setSaveResult ] = useState( null ); // 'success' | 'error' | null
	const [ loadFailed, setLoadFailed ] = useState( false );
	const [ draft, setDraftState ] = useState( {} );
	// The names being saved, and those whose last save failed.
	const [ savingDraft, setSavingDraft ] = useState( null );
	const [ failedDraft, setFailedDraft ] = useState( null );

	function loadSettings() {
		setLoadFailed( false );
		apiFetch( { path: '/plume/v1/settings' } )
			.then( ( data ) => {
				setSettings( data );
				setDraftState( ( current ) => pruneDraft( current, data ) );
			} )
			.catch( () => setLoadFailed( true ) );
	}

	useEffect( loadSettings, [] );

	const hasDraft = Object.keys( draft ).length > 0;
	useEffect( () => {
		if ( ! hasDraft ) {
			return undefined;
		}
		const warn = ( event ) => {
			event.preventDefault();
			event.returnValue = '';
		};
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ hasDraft ] );

	/**
	 * Send a change to the server, and take it over when the server accepts it.
	 *
	 * @param {Object}  patch                 Settings to change.
	 * @param {Object}  [options]             Options.
	 * @param {boolean} [options.showFailure] False where the caller says so itself.
	 * @return {Promise<boolean>} Whether it was saved.
	 */
	async function saveSettings( patch, { showFailure = true } = {} ) {
		setIsSaving( true );
		setSaveResult( null );
		try {
			await apiFetch( {
				path: '/plume/v1/settings',
				method: 'POST',
				data: patch,
			} );
			setSettings( ( prev ) => applyPatch( prev, patch ) );
			setSaveResult( 'success' );
			return true;
		} catch {
			if ( showFailure ) {
				setSaveResult( 'error' );
			}
			return false;
		} finally {
			setIsSaving( false );
		}
	}

	function setDraft( patch ) {
		setFailedDraft( null );
		setDraftState( ( current ) => addToDraft( current, patch, settings ) );
	}

	/**
	 * Read the settings again after a failed save, because a lost answer does
	 * not prove that nothing was saved. Takes over what the server holds.
	 *
	 * @param {Object}   patch What was sent.
	 * @param {string[]} names The settings to take over.
	 * @return {Promise<{fresh: ?Object, saved: boolean}>} The settings, when
	 *         they could be read, and whether they hold everything that was sent.
	 */
	async function readBack( patch, names ) {
		try {
			const fresh = await apiFetch( { path: '/plume/v1/settings' } );
			setSettings( ( prev ) => ( { ...prev, ...pick( fresh, names ) } ) );
			const saved =
				Object.keys( pruneDraft( patch, fresh ) ).length === 0;
			if ( saved ) {
				setSaveResult( 'success' );
			}
			return { fresh, saved };
		} catch {
			// Still unreachable: nothing is known.
			return { fresh: null, saved: false };
		}
	}

	/**
	 * Save one tab's part of the draft in a single request. Whatever the server
	 * turns out to hold leaves the draft.
	 *
	 * @param {string[]} names The settings that tab owns.
	 * @return {Promise<void>}
	 */
	async function saveDraft( names ) {
		const patch = pick( draft, names );
		setSavingDraft( names );
		setFailedDraft( null );
		if ( await saveSettings( patch, { showFailure: false } ) ) {
			setDraftState( ( current ) => {
				const next = { ...current };
				names.forEach( ( name ) => delete next[ name ] );
				return next;
			} );
		} else {
			const { fresh, saved } = await readBack( patch, DRAFT_SETTINGS );
			if ( fresh ) {
				setDraftState( ( current ) => pruneDraft( current, fresh ) );
			}
			if ( ! saved ) {
				// A usage sharing switch may have succeeded meanwhile.
				setSaveResult( null );
				setFailedDraft( names );
			}
		}
		setSavingDraft( null );
	}

	/**
	 * Save a usage sharing choice at once.
	 *
	 * @param {Object} patch The one setting to change.
	 * @return {Promise<boolean>} Whether the server holds the choice.
	 */
	async function saveSharing( patch ) {
		if ( await saveSettings( patch, { showFailure: false } ) ) {
			return true;
		}
		const { saved } = await readBack( patch, Object.keys( patch ) );
		return saved;
	}

	const saveBarFor = ( names ) => ( {
		dirty: names.some( ( name ) => name in draft ),
		saving: savingDraft === names,
		waiting: savingDraft !== null,
		failed: failedDraft === names,
		onSave: () => saveDraft( names ),
	} );

	const draftProps = settings && {
		values: applyPatch( settings, draft ),
		setDraft,
		disabled: savingDraft !== null,
	};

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
								<Spinner />
								{ __( 'Loading settings…', 'plume' ) }
							</div>
						);
					}
					if ( tab.name === 'providers' ) {
						return (
							<ProvidersTab
								settings={ settings }
								saveSettings={ saveSettings }
								isSaving={ isSaving }
								reload={ loadSettings }
							/>
						);
					}
					if ( tab.name === 'voice' ) {
						return (
							<VoiceTab
								{ ...draftProps }
								saveBar={ saveBarFor( VOICE_SETTINGS ) }
							/>
						);
					}
					if ( tab.name === 'features' ) {
						return (
							<FeaturesTab
								{ ...draftProps }
								settings={ settings }
								saveBar={ saveBarFor( FEATURES_SETTINGS ) }
								saveSharing={ saveSharing }
							/>
						);
					}
				} }
			</TabPanel>
		</Screen>
	);
}
