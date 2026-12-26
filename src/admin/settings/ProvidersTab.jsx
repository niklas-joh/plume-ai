import {
	useState,
	useEffect,
	useRef,
	createInterpolateElement,
} from '@wordpress/element';
import {
	SelectControl,
	TextControl,
	Button,
	Notice,
	Modal,
} from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';
import apiFetch from '@wordpress/api-fetch';
import { getErrorMessage } from '../../shared/errors';
import ProviderPluginPrompt from '../../shared/ProviderPluginPrompt';
import ConnectionChoice, {
	bypassesConnection,
	offersConnectionChoice,
	writesWithSavedKey,
} from '../../shared/ConnectionChoice';
import { connectPlume } from '../home/connect';
import { useConnectors, connectorLine } from './connectors';

// `envVar` mirrors ProviderSettings::ENV_VARS.
const API_KEY_PROVIDERS = [
	{ id: 'claude', label: 'Claude (Anthropic)', envVar: 'CLAUDE_API_KEY' },
	{ id: 'openai', label: 'OpenAI', envVar: 'OPENAI_API_KEY' },
	{ id: 'gemini', label: 'Google Gemini', envVar: 'GEMINI_API_KEY' },
];

const PROVIDER_OPTIONS = [
	{ value: 'claude', label: 'Claude' },
	{ value: 'openai', label: 'OpenAI' },
	{ value: 'gemini', label: 'Gemini' },
	{ value: 'ollama', label: __( 'Ollama (local)', 'plume' ) },
];

// Providers that can be served by the Plume service (mirrors ProviderFactory::PROXY_CAPABLE).
const MANAGED_CAPABLE = [ 'claude', 'openai', 'gemini' ];

/**
 * The choices for the Image Provider select.
 *
 * Google Gemini and OpenAI are always there, then every other AI connected in WordPress
 * that makes pictures. The saved value stays listed by name while that list is loading or
 * after its connection has gone, so the select never shows a choice that is not saved.
 *
 * @param {string}                              value  The saved choice, '' for none.
 * @param {string}                              name   The server's name for the saved choice.
 * @param {Array<{value: string, label: string}>} others Other connected image AIs.
 * @return {Array<{value: string, label: string}>} The options.
 */
const imageOptions = ( value, name, others ) => {
	const throughWordPress = ( label ) =>
		sprintf(
			/* translators: %s: AI provider name, e.g. "OpenRouter". */
			__( '%s (through WordPress)', 'plume' ),
			label
		);
	const options = [
		{
			value: 'gemini',
			label: __( 'Google Gemini (recommended)', 'plume' ),
		},
		{ value: 'openai', label: 'OpenAI (GPT Image)' },
		...others.map( ( other ) => ( {
			value: other.value,
			label: throughWordPress( other.label ),
		} ) ),
	];

	if ( '' === value ) {
		options.unshift( { value: '', label: __( 'Choose an AI', 'plume' ) } );
	} else if ( ! options.some( ( option ) => option.value === value ) ) {
		options.push( {
			value,
			label: value.startsWith( 'wp:' )
				? throughWordPress( name || value.slice( 3 ) )
				: name || value,
		} );
	}

	return options;
};

/**
 * Settings tab for configuring AI providers, API keys, and the Ollama endpoint.
 *
 * API keys are stored per-provider in a dirty-state map and only persisted
 * when the user explicitly clicks Save, preventing accidental overwrites.
 * Providers, models, and API keys are configurable on every tier (WP.org
 * Guideline 5) — the managed proxy enforces each plan's model catalogue
 * service-side.
 *
 * `settings.managed_providers` lists the providers the Plume service serves for this
 * site's tier. `null` or absent means no restriction (pro_byok, or an older response).
 * A listed-out provider is disabled in the default-provider select unless the site has
 * its own key for it, and a notice explains why when it is the stored default.
 *
 * "Chat model" lists what `/plume/v1/providers` offers for the default provider, or for
 * Claude on the 'connected' route, and is hidden when there is nothing to choose.
 * `settings.chat_model` is '' for the provider's own default. A saved model that is no
 * longer offered stays listed, except on the 'connected' route, where it stays saved
 * and "Default model" shows.
 *
 * `settings.api_key_sources` says where each key comes from ('env', 'stored' or '').
 * A saved key can be removed after confirmation; a key set by a server environment
 * variable cannot be changed here, so its field is disabled and says so.
 *
 * Keys saved in Plume and Ollama are ending. The connection says what may still be
 * added (`newKeys`) and what to say beside a saved Claude key or Ollama address
 * (`ownKeyLines`). Where no new Claude key is taken, a site without one gets a
 * line about connecting Claude in WordPress in place of the field, and a site
 * without Ollama sees neither its field nor its option.
 *
 * "How Plume connects" (from `plumeData.connection`, where a choice applies) saves
 * through `/plume/v1/connection` as soon as a radio is picked, and is read again
 * after anything that can change it: a choice, a key, the Ollama address or the
 * default provider. A saved Claude key or Ollama shows as the current choice, nothing
 * is selected while the site waits for one, and a key that a choice set aside has a
 * button to use it again. On the 'connected' route the notices about chatting
 * through the Plume service are left out, because chat does not use it.
 *
 * Where WordPress's Connectors screen has also set up Claude, OpenAI or Google, a
 * line under that key field says so and what Plume uses it for. It is loaded
 * separately from the settings (`/plume/v1/settings/connectors`), because it can be
 * slow, and shown only on a site that has the AI Client.
 *
 * @param {Object}    props
 * @param {Object}    props.settings                    Full settings object from the REST API.
 * @param {?string[]} props.settings.managed_providers  Provider slugs served by the Plume service, or null for no restriction.
 * @param {Object}    props.settings.api_key_sources    Key source per provider slug: 'env', 'stored' or ''.
 * @param {Function}  props.saveSettings                Persists a partial settings patch via POST.
 * @param {boolean}   props.isSaving                    True while a save request is in flight.
 * @param {Function}  [props.reload]                    Reads the settings again after a choice changed them.
 * @return {ReactElement}
 */
export default function ProvidersTab( {
	settings,
	saveSettings,
	isSaving,
	reload,
} ) {
	const apiKeys = settings?.api_keys ?? {};
	const keySources = settings?.api_key_sources ?? {};
	const imageRoute = settings?.image_route ?? {};
	const imageProviderValue = settings?.image_provider ?? '';
	const [ dirty, setDirty ] = useState( {} ); // { [provider]: string }
	// Local mask overrides: after a save, store '••••••' here so the plaintext
	// never lingers in shared settings state between re-renders.
	const [ overrideMasks, setOverrideMasks ] = useState( {} ); // { [provider]: '••••••' }
	const effectiveApiKeys = { ...apiKeys, ...overrideMasks };
	// Per-provider result of the last save: { type: 'success'|'warning'|'error', text }.
	const [ keyStatus, setKeyStatus ] = useState( {} );
	// Slug of the provider whose key is being checked right now, or null.
	const [ verifying, setVerifying ] = useState( null );
	// Slug of the provider whose key removal is awaiting confirmation, or null.
	const [ confirmingRemove, setConfirmingRemove ] = useState( null );
	// Key inputs by provider slug; focus moves here once the Remove button is gone.
	const keyInputs = useRef( {} );
	const tab = useRef( null );

	const [ providerModels, setProviderModels ] = useState( [] );

	const [ connection, setConnection ] = useState(
		() => window.plumeData?.connection ?? {}
	);
	const [ switching, setSwitching ] = useState( false );
	// What the last switch said: `{ route, message, failed }`.
	const [ routeAnswer, setRouteAnswer ] = useState( null );
	const choosesRoute = offersConnectionChoice( connection );
	const waiting = Boolean( connection.mustChoose );
	// Only an explicit "no" from the server closes a field.
	const closesClaude = false === connection.newKeys?.claude;
	const closesOllama = false === connection.newKeys?.ollama;
	const keyLines = connection.ownKeyLines ?? {};
	const connectors = useConnectors( waiting );
	const imageProviderOptions = imageOptions(
		imageProviderValue,
		settings?.image_provider_label,
		connectors?.image_ais ?? []
	);
	// Nothing is selected while the site waits, or where no route is stored.
	let selected = '';
	if ( ! waiting ) {
		if ( writesWithSavedKey( connection ) ) {
			selected = 'own_key';
		} else if ( [ 'connected', 'managed' ].includes( connection.route ) ) {
			selected = connection.route;
		}
	}
	const usesProvider =
		'connected' === connection.route &&
		! waiting &&
		! bypassesConnection( connection );

	// What the chosen image AI means for AI SEO's alt text.
	function altTextHelp() {
		if ( '' === imageProviderValue ) {
			return __(
				'Pictures need an AI of your choice. Google Gemini is recommended.',
				'plume'
			);
		}
		if ( ! imageProviderValue.startsWith( 'wp:' ) ) {
			return __(
				'With its API key saved here, this AI also describes the featured image for AI SEO alt text when your default AI provider cannot see images.',
				'plume'
			);
		}
		return usesProvider
			? __(
					'For image alt text, AI SEO sends a small copy of the featured image to Claude through WordPress.',
					'plume'
				)
			: __(
					'With a Gemini API key saved here, AI SEO describes image alt text with Gemini when your default AI provider cannot see images.',
					'plume'
				);
	}

	// Who runs, and bills, Plan my week. Only Plume Pro has it.
	function backgroundHelp() {
		if ( ! connection.isPro ) {
			return '';
		}
		if ( usesProvider ) {
			return connection.providerReady
				? __(
						'Plan my week uses Claude through WordPress too, and Anthropic bills you for it.',
						'plume'
					)
				: '';
		}
		return '';
	}

	function connectionHelp() {
		const outside =
			connection.providerReady && ! connection.creditsRefused
				? __(
						'WordPress and Plume credits both send your text to an outside service.',
						'plume'
					)
				: '';
		// The arrow keys pick a radio, so say that picking is enough to save.
		return [
			__( 'Your choice is saved as soon as you pick it.', 'plume' ),
			outside,
			backgroundHelp(),
		]
			.filter( Boolean )
			.join( ' ' );
	}

	// The server says how the site connects. A choice that did not get ready, or a
	// removed key, can leave that different from what was last picked.
	async function refreshConnection() {
		try {
			const fresh = await apiFetch( { path: '/plume/v1/connection' } );
			if ( undefined === fresh?.route || ! window.plumeData ) {
				return;
			}
			// Kept in the page data for when this tab is opened again without a page load.
			window.plumeData.connection = fresh;
			setConnection( fresh );
			return fresh;
		} catch {
			// The screen keeps what it had.
		}
	}

	async function chooseRoute( next ) {
		setSwitching( true );
		setRouteAnswer( null );
		const { ready, message } = await connectPlume( undefined, next );
		const fresh = await refreshConnection();
		setSwitching( false );

		reload?.();
		// Each connection has its own chat models.
		loadProviderModels();
		if ( message ) {
			setRouteAnswer( { route: next, message, failed: ! ready } );
		}
		// The pressed button goes with the line it was on, and sometimes the whole section
		// with it, so say what happened and keep the focus on the tab.
		if ( 'own_key' === next && ready ) {
			let said = __( 'Plume is using your saved key again.', 'plume' );
			if ( 'ollama' === connection.keySetAside ) {
				said = __( 'Plume is using Ollama again.', 'plume' );
			} else if ( 'claude' !== fresh?.ownWriter ) {
				// Another key of the site's own goes on writing.
				said = __( 'Your saved key is available again.', 'plume' );
			}
			speak( said );
			tab.current?.focus();
		}
	}

	// Which models there are depends on the keys, so this is read again after one changes.
	async function loadProviderModels() {
		try {
			const list = await apiFetch( { path: '/plume/v1/providers' } );
			setProviderModels( Array.isArray( list ) ? list : [] );
		} catch {
			// Chat is off, or the list could not be read: nothing to choose from.
			setProviderModels( [] );
		}
	}

	useEffect( () => {
		loadProviderModels();
	}, [] );

	const managed = settings?.managed_providers;
	// `effectiveApiKeys[ id ]` is a mask string when a key is set (SettingsRestController).
	const needsOwnKey = ( id ) =>
		Array.isArray( managed ) &&
		MANAGED_CAPABLE.includes( id ) &&
		! managed.includes( id ) &&
		! effectiveApiKeys[ id ];
	const providerOptions = PROVIDER_OPTIONS.filter(
		( option ) => ! ( 'ollama' === option.value && closesOllama )
	).map( ( option ) =>
		needsOwnKey( option.value )
			? {
					...option,
					disabled: true,
					label: sprintf(
						/* translators: %s: AI provider name, e.g. "OpenAI". */
						__( '%s (needs your own API key)', 'plume' ),
						option.label
					),
				}
			: option
	);
	const defaultProvider = settings?.default_provider ?? '';
	const defaultProviderName = PROVIDER_OPTIONS.find(
		( option ) => option.value === defaultProvider
	)?.label;
	// A key that a choice set aside is saved but not used. Setting Ollama aside silences a
	// saved Claude key too.
	const claudeSilenced =
		'ollama' === connection.keySetAside && !! keySources.claude;
	const hasAnyOwnKey = MANAGED_CAPABLE.some(
		( id ) =>
			!! effectiveApiKeys[ id ] &&
			! ( 'claude' === id && connection.keySetAside )
	);

	let keptLine = __(
		'Plume keeps your saved Claude key but does not use it.',
		'plume'
	);
	if ( 'ollama' === connection.keySetAside ) {
		keptLine = claudeSilenced
			? __(
					'Plume keeps your Ollama address and saved Claude key but does not use them.',
					'plume'
				)
			: __(
					'Plume keeps your Ollama address but does not use it.',
					'plume'
				);
	}

	// The stored choice, not the radio: before a choice nothing is said about credits.
	let connectorRoute = '';
	if ( usesProvider ) {
		connectorRoute = 'connected';
	} else if ( 'managed' === connection.route && connection.usesPlume ) {
		connectorRoute = 'credits';
	}

	const chatModel = settings?.chat_model ?? '';
	// On a connected provider Claude answers, whatever the default provider is.
	const chatSlug = usesProvider ? 'claude' : defaultProvider;
	const offeredModels =
		providerModels.find( ( provider ) => provider.slug === chatSlug )
			?.models ?? {};
	const chatModelOptions = Object.entries( offeredModels ).map(
		( [ value, label ] ) => ( { value, label } )
	);
	// Not on a connected Claude account: a model saved for another connection is not
	// sent there, so showing it would name the wrong model.
	if (
		! usesProvider &&
		chatModelOptions.length &&
		chatModel &&
		! offeredModels[ chatModel ]
	) {
		chatModelOptions.push( { value: chatModel, label: chatModel } );
	}

	function handleKeyChange( provider, value ) {
		setDirty( ( prev ) => ( { ...prev, [ provider ]: value } ) );
	}

	function setStatus( provider, status ) {
		setKeyStatus( ( prev ) => ( { ...prev, [ provider ]: status } ) );
	}

	/**
	 * Saves an API key, checking it with its provider first.
	 *
	 * A key the provider rejects is not stored: saving it would only move the
	 * failure to the user's next chat, far from where it can be fixed. When the
	 * check itself cannot run (provider outage, rate limit, network), the key is
	 * stored anyway and the user is told it is unverified, so a provider hiccup
	 * never blocks setup.
	 *
	 * @param {string} provider Provider slug (claude, openai or gemini).
	 * @param {string} label    Provider name shown in messages.
	 * @return {Promise<void>}
	 */
	async function handleSaveKey( provider, label ) {
		const value = ( dirty[ provider ] ?? '' ).trim();
		let unverified = false;

		setStatus( provider, null );

		setVerifying( provider );
		try {
			await apiFetch( {
				path: '/plume/v1/test-key',
				method: 'POST',
				data: { provider, api_key: value },
			} );
		} catch ( e ) {
			if ( e?.code === 'invalid_key' ) {
				setVerifying( null );
				setStatus( provider, {
					type: 'error',
					text: sprintf(
						/* translators: 1: AI provider name, e.g. "OpenAI". 2: error message from that provider. */
						__(
							'%1$s rejected this key, so it was not saved: %2$s',
							'plume'
						),
						label,
						getErrorMessage( e, __( 'Invalid API key.', 'plume' ) )
					),
				} );
				return;
			}
			unverified = true;
		}
		setVerifying( null );

		const saved = await saveSettings( {
			api_keys: { [ provider ]: value },
		} );
		// SettingsApp reports a failed save in its own notice.
		if ( saved === false ) {
			return;
		}

		loadProviderModels();
		refreshConnection();
		// Replace plaintext in shared state with the mask so it doesn't linger.
		setOverrideMasks( ( prev ) => ( { ...prev, [ provider ]: '••••••' } ) );
		setDirty( ( prev ) => {
			const next = { ...prev };
			delete next[ provider ];
			return next;
		} );

		setStatus(
			provider,
			unverified
				? {
						type: 'warning',
						text: sprintf(
							/* translators: %s: AI provider name, e.g. "OpenAI". */
							__(
								'Saved, but the key could not be checked with %s just now. If chats fail, check the key.',
								'plume'
							),
							label
						),
					}
				: {
						type: 'success',
						text: __( 'Key verified and saved.', 'plume' ),
					}
		);
	}

	/**
	 * Removes a saved API key once the user has confirmed it.
	 *
	 * An empty value is the REST API's removal signal. Focus moves to the key
	 * field because the Remove button that had it disappears with the key.
	 *
	 * @param {string} provider Provider slug (claude, openai or gemini).
	 * @return {Promise<void>}
	 */
	async function handleRemoveKey( provider ) {
		setConfirmingRemove( null );
		setStatus( provider, null );

		const saved = await saveSettings( {
			api_keys: { [ provider ]: '' },
		} );
		// SettingsApp reports a failed save in its own notice.
		if ( saved === false ) {
			return;
		}

		loadProviderModels();
		refreshConnection();
		setOverrideMasks( ( prev ) => {
			const next = { ...prev };
			delete next[ provider ];
			return next;
		} );
		setDirty( ( prev ) => {
			const next = { ...prev };
			delete next[ provider ];
			return next;
		} );
		setStatus( provider, {
			type: 'success',
			text: __( 'Key removed.', 'plume' ),
		} );
		// The field may give way to a line of text, so the tab takes the focus then.
		if ( 'claude' === provider && connection.newKeysClosed ) {
			tab.current?.focus();
		} else {
			keyInputs.current[ provider ]?.focus();
		}
	}

	function saveLabel( provider ) {
		if ( verifying === provider ) {
			return __( 'Checking…', 'plume' );
		}
		return isSaving ? __( 'Saving…', 'plume' ) : __( 'Save', 'plume' );
	}

	function handleUrlChange( value ) {
		setDirty( ( prev ) => ( { ...prev, ollama_url: value } ) );
	}

	async function handleSaveUrl() {
		const value = dirty.ollama_url ?? '';
		const saving = saveSettings( {
			api_keys: { ...apiKeys, ollama_url: value },
		} );
		setDirty( ( prev ) => {
			const next = { ...prev };
			delete next.ollama_url;
			return next;
		} );
		await saving;
		refreshConnection();
	}

	return (
		<div className="plume-providers-tab" ref={ tab } tabIndex={ -1 }>
			{ ( choosesRoute || connection.keySetAside ) && (
				<section className="plume-settings-section">
					{ waiting && (
						<Notice status="warning" isDismissible={ false }>
							{ __(
								'Plume is waiting for you to choose how it connects.',
								'plume'
							) }{ ' ' }
							{ __(
								'Putting your key or server address back also ends the wait.',
								'plume'
							) }
						</Notice>
					) }
					{ choosesRoute && (
						<ConnectionChoice
							label={ __( 'How Plume connects', 'plume' ) }
							selected={ selected }
							onChange={ chooseRoute }
							connection={ connection }
							disabled={ switching }
							help={ connectionHelp() }
						/>
					) }
					{ connection.keySetAside && (
						<p className="plume-key-status">
							{ keptLine }{ ' ' }
							<Button
								variant="link"
								accessibleWhenDisabled
								disabled={ switching }
								onClick={ () => chooseRoute( 'own_key' ) }
							>
								{ 'ollama' === connection.keySetAside
									? __( 'Use Ollama again', 'plume' )
									: __( 'Use my saved key again', 'plume' ) }
							</Button>
						</p>
					) }
					{ routeAnswer && (
						<Notice
							status={ routeAnswer.failed ? 'warning' : 'info' }
							isDismissible={ false }
						>
							{ routeAnswer.message }{ ' ' }
							{ routeAnswer.failed && (
								<Button
									variant="link"
									disabled={ switching }
									onClick={ () =>
										chooseRoute( routeAnswer.route )
									}
								>
									{ __( 'Try again', 'plume' ) }
								</Button>
							) }
						</Notice>
					) }
				</section>
			) }

			{ /* Default & image provider selects */ }
			<section className="plume-settings-section">
				<h3 className="plume-settings-section-title">
					{ __( 'Default Providers', 'plume' ) }
				</h3>

				<fieldset>
					<SelectControl
						label={ __( 'Default AI Provider', 'plume' ) }
						options={ providerOptions }
						value={ defaultProvider }
						onChange={ async ( val ) => {
							// A model belongs to one provider. On a connected Claude
							// account Claude still answers, and the server decides.
							await saveSettings(
								usesProvider
									? { default_provider: val }
									: { default_provider: val, chat_model: '' }
							);
							refreshConnection();
						} }
						__nextHasNoMarginBottom
					/>

					{ chatModelOptions.length > 0 && (
						<SelectControl
							label={ __( 'Chat model', 'plume' ) }
							help={
								usesProvider
									? __(
											'Used for new chats. A chat that has started stays on its model. If your Claude account does not have the chosen model, Claude Sonnet answers instead. AI SEO uses Claude Sonnet 5.6.',
											'plume'
										)
									: undefined
							}
							options={ [
								{
									value: '',
									label: __( 'Default model', 'plume' ),
								},
								...chatModelOptions,
							] }
							value={ chatModel }
							onChange={ ( val ) =>
								saveSettings( { chat_model: val } )
							}
							__nextHasNoMarginBottom
						/>
					) }

					{ ! usesProvider &&
						needsOwnKey( defaultProvider ) &&
						( hasAnyOwnKey ? (
							<Notice status="info" isDismissible={ false }>
								{ sprintf(
									/* translators: %1$s: AI provider name, e.g. "OpenAI". */
									__(
										'%1$s is not available through the Plume service. Add your own %1$s API key or choose a different provider.',
										'plume'
									),
									defaultProviderName
								) }
							</Notice>
						) : (
							// A keyless site is answered by Claude until it adds a key.
							<Notice status="info" isDismissible={ false }>
								{ sprintf(
									/* translators: %1$s: AI provider name, e.g. "OpenAI". */
									__(
										'%1$s is not available through the Plume service. Chats use Claude until you add your own %1$s API key below.',
										'plume'
									),
									defaultProviderName
								) }
							</Notice>
						) ) }

					<SelectControl
						label={ __( 'Image Provider', 'plume' ) }
						options={ imageProviderOptions }
						value={ imageProviderValue }
						onChange={ ( val ) =>
							saveSettings( { image_provider: val } )
						}
						help={
							<>
								{ '' !== imageProviderValue &&
									'gemini' !== imageProviderValue && (
										<>
											<strong>
												{ __(
													'Other AIs may not give you the style or picture shape you choose. We recommend Google Gemini.',
													'plume'
												) }
											</strong>
											<br />
										</>
									) }
								{ altTextHelp() }
								{ imageRoute.show && (
									<>
										<br />
										<ProviderPluginPrompt
											connectorsUrl={ imageRoute.url }
											lead={ __(
												'Not set up yet? WordPress can connect an AI provider such as OpenAI or Google for you.',
												'plume'
											) }
										/>
									</>
								) }
							</>
						}
						__nextHasNoMarginBottom
					/>
				</fieldset>
			</section>

			{ /* API key inputs */ }
			<section className="plume-settings-section">
				<h3 className="plume-settings-section-title">
					{ __( 'API Keys', 'plume' ) }
				</h3>

				{ /* The sentence below describes core, not Plume: in WordPress 7.0,
				   _wp_connectors_rest_settings_dispatch() (connectors.php) clears a
				   key it cannot verify when it is saved. */ }
				{ connectors && (
					<p className="plume-key-status">
						{ __(
							'WordPress checks a key when you save it on its Connectors screen, and removes one it cannot verify.',
							'plume'
						) }{ ' ' }
						{ /^https?:\/\//i.test( connectors.url ?? '' ) && (
							<a href={ connectors.url }>
								{ __( 'Open Connectors', 'plume' ) }
							</a>
						) }
					</p>
				) }

				{ API_KEY_PROVIDERS.map( ( { id, label, envVar } ) => {
					const isEnvKey = keySources[ id ] === 'env';
					const connectorInfoLine = connectorLine(
						id,
						connectors?.providers?.[ id ],
						connectorRoute
					);
					const endingLine = 'claude' === id ? keyLines.claude : '';
					if (
						'claude' === id &&
						closesClaude &&
						! effectiveApiKeys[ id ]
					) {
						return (
							<div
								key={ id }
								className="plume-field-row plume-field-row--key"
							>
								<p className="plume-key-status">
									<strong>{ label }</strong>
								</p>
								<p className="plume-key-status">
									{ choosesRoute
										? __(
												'Plume takes no new Claude keys. To use your own Claude account, connect it in WordPress, then choose it above.',
												'plume'
											)
										: __(
												'Plume takes no new Claude keys. To use your own Claude account, connect it in WordPress.',
												'plume'
											) }{ ' ' }
									{ connection.connectorsUrl && (
										<a href={ connection.connectorsUrl }>
											{ __(
												'Connect Claude in WordPress',
												'plume'
											) }
										</a>
									) }
								</p>
								{ connectorInfoLine && (
									<p className="plume-key-status">
										{ connectorInfoLine }
									</p>
								) }
								{ keyStatus[ id ] && (
									<p
										className={ `plume-key-status plume-key-status--${ keyStatus[ id ].type }` }
										role="status"
									>
										{ keyStatus[ id ].text }
									</p>
								) }
							</div>
						);
					}
					return (
						<div
							key={ id }
							className="plume-field-row plume-field-row--key"
						>
							<div className="plume-field-input-group">
								<TextControl
									ref={ ( el ) => {
										keyInputs.current[ id ] = el;
									} }
									label={ label }
									type="password"
									value={ dirty[ id ] ?? '' }
									placeholder={
										effectiveApiKeys[ id ]
											? '••••••••••••'
											: __( 'Enter API key…', 'plume' )
									}
									onChange={ ( val ) =>
										handleKeyChange( id, val )
									}
									disabled={ isEnvKey }
									help={
										isEnvKey
											? createInterpolateElement(
													sprintf(
														/* translators: %s: environment variable name, e.g. "OPENAI_API_KEY". */
														__(
															'Set by the server (<code>%s</code>). Remove it there to change it.',
															'plume'
														),
														envVar
													),
													{ code: <code /> }
												)
											: undefined
									}
									autoComplete="new-password"
									__nextHasNoMarginBottom
								/>
								<Button
									variant="primary"
									disabled={
										isSaving ||
										verifying !== null ||
										( dirty[ id ] ?? '' ).trim() === ''
									}
									onClick={ () => handleSaveKey( id, label ) }
								>
									{ saveLabel( id ) }
								</Button>
								{ effectiveApiKeys[ id ] && ! isEnvKey && (
									<Button
										variant="secondary"
										isDestructive
										label={ sprintf(
											/* translators: %s: AI provider name, e.g. "OpenAI". */
											__( 'Remove %s key', 'plume' ),
											label
										) }
										showTooltip={ false }
										disabled={
											isSaving || verifying !== null
										}
										onClick={ () =>
											setConfirmingRemove( id )
										}
									>
										{ __( 'Remove key', 'plume' ) }
									</Button>
								) }
							</div>
							{ endingLine && (
								<p className="plume-key-status">
									{ endingLine }
								</p>
							) }
							{ connectorInfoLine && (
								<p className="plume-key-status">
									{ connectorInfoLine }
								</p>
							) }
							{ keyStatus[ id ] && (
								<p
									className={ `plume-key-status plume-key-status--${ keyStatus[ id ].type }` }
									role={
										keyStatus[ id ].type === 'error'
											? 'alert'
											: 'status'
									}
								>
									{ keyStatus[ id ].text }
								</p>
							) }
						</div>
					);
				} ) }

				{ confirmingRemove && (
					// Stable Modal rather than __experimentalConfirmDialog, which the
					// @wordpress/no-unsafe-wp-apis lint rule disallows.
					<Modal
						title={ __( 'Remove API key?', 'plume' ) }
						onRequestClose={ () => setConfirmingRemove( null ) }
						size="small"
					>
						<p>
							{ 'claude' === confirmingRemove &&
							connection.newKeysClosed
								? __(
										'Remove the saved Claude API key? Plume will stop using it.',
										'plume'
									)
								: sprintf(
										/* translators: %1$s: AI provider name, e.g. "OpenAI". */
										__(
											'Remove the saved %1$s API key? Plume will stop using your own key for %1$s until you add a new one.',
											'plume'
										),
										API_KEY_PROVIDERS.find(
											( p ) => p.id === confirmingRemove
										)?.label
									) }
						</p>
						{ confirmingRemove === connection.ownWriter && (
							<p>
								{ __(
									'Plume writes with this key. Once it is removed, Plume waits until an administrator chooses how it connects.',
									'plume'
								) }
							</p>
						) }
						{ 'claude' === confirmingRemove &&
							connection.newKeysClosed && (
								<p>
									{ 'claude' === connection.ownWriter
										? __(
												'You can put a key back while Plume waits. Once you have chosen a connection, Plume takes no new Claude keys.',
												'plume'
											)
										: __(
												'Plume takes no new Claude keys, so you cannot add it again.',
												'plume'
											) }
								</p>
							) }
						<div className="plume-modal-actions">
							<Button
								variant="tertiary"
								onClick={ () => setConfirmingRemove( null ) }
							>
								{ __( 'Cancel', 'plume' ) }
							</Button>
							<Button
								variant="primary"
								isDestructive
								onClick={ () =>
									handleRemoveKey( confirmingRemove )
								}
							>
								{ __( 'Remove key', 'plume' ) }
							</Button>
						</div>
					</Modal>
				) }
			</section>

			{ /* Ollama URL */ }
			{ ! closesOllama && (
				<section className="plume-settings-section">
					<h3 className="plume-settings-section-title">
						{ __( 'Ollama (Self-hosted)', 'plume' ) }
					</h3>

					<div className="plume-field-row plume-field-row--key">
						<div className="plume-field-input-group">
							<TextControl
								label={ __( 'Ollama URL', 'plume' ) }
								type="url"
								value={ dirty.ollama_url ?? '' }
								placeholder={
									apiKeys.ollama_url ??
									'http://localhost:11434'
								}
								onChange={ handleUrlChange }
								__nextHasNoMarginBottom
							/>
							<Button
								variant="primary"
								disabled={
									isSaving || dirty.ollama_url === undefined
								}
								onClick={ handleSaveUrl }
							>
								{ isSaving
									? __( 'Saving…', 'plume' )
									: __( 'Save', 'plume' ) }
							</Button>
						</div>
						{ keyLines.ollama && (
							<p className="plume-key-status">
								{ keyLines.ollama }
							</p>
						) }
					</div>
				</section>
			) }
		</div>
	);
}
