import { useState, useEffect, useRef } from '@wordpress/element';
import {
	Button,
	ExternalLink,
	ToggleControl,
	CheckboxControl,
	SelectControl,
	Notice,
} from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { DEFAULT_WEBSITE_URL } from '../../shared/constants';
import { withUtm } from '../../shared/telemetry';
import SaveBar from './SaveBar';

/**
 * The three answers a site can give for each thing the assistant may do to posts.
 * The values are the ones the server stores (ToolPermissions::MODES).
 */
const PERMISSION_MODES = [
	{ value: 'never', label: __( 'Never', 'plume' ) },
	{ value: 'ask', label: __( 'Always ask', 'plume' ) },
	{ value: 'allow', label: __( 'Approve all', 'plume' ) },
];

/**
 * Who may use Plume on this site. The values are the ones the server stores
 * (Access::levels()).
 */
const ACCESS_LEVELS = [
	{ value: 'contributor', label: __( 'Everyone who can write', 'plume' ) },
	{ value: 'author', label: __( 'Authors and up', 'plume' ) },
	{ value: 'editor', label: __( 'Editors and up', 'plume' ) },
	{ value: 'administrator', label: __( 'Administrators only', 'plume' ) },
];

const MODULES = [
	{
		slug: 'seo',
		label: __( 'SEO', 'plume' ),
	},
	{
		slug: 'images',
		label: __( 'Images', 'plume' ),
	},
	{
		slug: 'usage',
		label: __( 'Usage', 'plume' ),
	},
];

/**
 * One usage sharing switch. It applies at once rather than with "Save changes",
 * because the plugin page promises that turning it off works from that moment.
 *
 * It shows the new value only once the server has accepted it.
 *
 * @param {Object}   props
 * @param {string}   props.label      The switch's label.
 * @param {string}   props.help       What is shared.
 * @param {boolean}  props.checked    The saved value.
 * @param {boolean}  [props.disabled] Whether it cannot be changed here.
 * @param {Function} props.onSave     Sends the new value; resolves to whether it was saved.
 * @return {ReactElement}
 */
function SharingToggle( { label, help, checked, disabled, onSave } ) {
	const [ pending, setPending ] = useState( false );
	const [ failed, setFailed ] = useState( false );
	const wrapper = useRef( null );
	const hadFocus = useRef( false );

	async function handleChange( on ) {
		const { activeElement } = wrapper.current.ownerDocument;
		hadFocus.current = wrapper.current.contains( activeElement );
		setPending( true );
		setFailed( false );
		const saved = await onSave( on );
		setPending( false );
		setFailed( ! saved );
	}

	// The browser takes focus off a switch while it is disabled: hand it back,
	// unless the person has moved on.
	useEffect( () => {
		const { activeElement, body } = wrapper.current.ownerDocument;
		if ( ! pending && hadFocus.current && activeElement === body ) {
			wrapper.current.querySelector( 'input' )?.focus();
		}
	}, [ pending ] );

	return (
		<div ref={ wrapper }>
			<ToggleControl
				label={ label }
				help={ help }
				checked={ checked }
				onChange={ handleChange }
				disabled={ disabled || pending }
				__nextHasNoMarginBottom
			/>
			{ failed && (
				<Notice status="error" isDismissible={ false }>
					{ __(
						'This choice could not be saved. Check your connection and try again.',
						'plume'
					) }
				</Notice>
			) }
		</div>
	);
}

/**
 * The switch that lets other AI apps in, through WordPress's MCP plugin, and what is needed
 * to connect one. Without that plugin there is only the way to install it, for people who
 * may install plugins.
 *
 * @param {Object}   props
 * @param {Object}   [props.server] What the server says about connecting: `ready`, `address`,
 *                                  `password_url`, `install_url` and `sign_in`, whether
 *                                  Claude on the web and phone can sign in.
 * @param {boolean}  props.saved    The saved value of the switch.
 * @param {boolean}  props.checked  The value with unsaved changes.
 * @param {Function} props.onChange Changes the draft.
 * @param {Object[]} [props.apps]   The person's apps that draw cards: `id`, `name` and `used`.
 * @param {string[]} [props.allowed] Those that may approve, with unsaved changes.
 * @param {Function} props.onAllow  Changes which may.
 * @param {boolean}  props.disabled True while the draft is being saved.
 * @return {ReactElement|null}
 */
function OtherAiApps( {
	server,
	saved,
	checked,
	onChange,
	apps = [],
	allowed = [],
	onAllow,
	disabled,
} ) {
	const [ copied, setCopied ] = useState( false );

	if ( ! server?.ready && ! server?.install_url ) {
		return null;
	}

	// Only secure sites, and local ones, have a clipboard.
	const canCopy =
		typeof window.navigator?.clipboard?.writeText === 'function';

	async function copyAddress() {
		try {
			await window.navigator.clipboard.writeText( server.address );
			setCopied( true );
		} catch {
			// Refused: the address is on screen to select.
		}
	}

	return (
		<section className="plume-settings-section plume-other-ai-apps">
			<div className="plume-settings-section-header">
				<h3 className="plume-settings-section-title">
					{ __( 'MCP', 'plume' ) }
				</h3>
			</div>

			{ ! server.ready && (
				<Button
					variant="secondary"
					className="thickbox open-plugin-details-modal"
					href={ `${ server.install_url }&TB_iframe=true&width=600&height=550` }
				>
					{ __( 'Get WordPress’s MCP plugin', 'plume' ) }
				</Button>
			) }

			{ server.ready && (
				<ToggleControl
					label={ __( 'Let other AI apps reach Plume', 'plume' ) }
					checked={ checked }
					onChange={ onChange }
					disabled={ disabled }
					__nextHasNoMarginBottom
				/>
			) }

			{ server.ready && saved && checked && (
				<>
					<div className="plume-other-ai-apps__address">
						<code>{ server.address }</code>
						{ canCopy && (
							<Button
								variant="secondary"
								size="small"
								onClick={ copyAddress }
							>
								<span aria-live="polite">
									{ copied
										? __( 'Copied', 'plume' )
										: __( 'Copy', 'plume' ) }
								</span>
							</Button>
						) }
					</div>
					{ server.sign_in ? (
						<ExternalLink href="https://claude.ai/customize/connectors">
							{ __( 'Add it to Claude', 'plume' ) }
						</ExternalLink>
					) : (
						<p>
							{ __(
								'Claude on the web and your phone needs HTTPS, application passwords and permalinks not set to Plain.',
								'plume'
							) }
						</p>
					) }
					{ server.password_url && (
						<ExternalLink href={ server.password_url }>
							{ __( 'Create a password for the app', 'plume' ) }
						</ExternalLink>
					) }
					{ apps.map( ( app ) => (
						<ToggleControl
							key={ app.id }
							label={ sprintf(
								/* translators: %s: name of the AI app. */
								__( 'Approve in %s', 'plume' ),
								app.name
							) }
							help={ app.used }
							checked={ allowed.includes( app.id ) }
							onChange={ ( on ) =>
								onAllow(
									on
										? [ ...allowed, app.id ]
										: allowed.filter(
												( id ) => id !== app.id
											)
								)
							}
							disabled={ disabled }
							__nextHasNoMarginBottom
						/>
					) ) }
				</>
			) }
		</section>
	);
}

/**
 * Settings tab for toggling AI modules and configuring post-type access.
 *
 * Every module is available on every tier — credit exhaustion is enforced
 * by the Worker, not a PHP/JS-side feature gate, so no module is ever locked.
 * Features, who may use Plume, post types, the write-tools switch and the permissions are changes
 * to the draft, saved together with "Save changes".
 *
 * The "Usage sharing" section holds both statistics switches: managed-service
 * request statistics (on by default, #1076) and usage statistics sent by the
 * plugin (opt-in). Each is saved as soon as it is changed. The latter can only
 * be turned on where the server reports it available, but a site that already
 * shares can always turn it off.
 *
 * @param {Object}   props
 * @param {Object}   props.settings     Settings as saved on the server.
 * @param {Object}   props.values       Settings with the unsaved changes applied.
 * @param {Function} props.setDraft     Adds a change to the draft.
 * @param {boolean}  props.disabled     True while the draft is being saved.
 * @param {Object}   props.saveBar      Props for this tab's SaveBar.
 * @param {Function} props.saveSharing  Saves a usage sharing choice at once.
 * @return {ReactElement}
 */
export default function FeaturesTab( {
	settings,
	values,
	setDraft,
	disabled,
	saveBar,
	saveSharing,
} ) {
	const enabledModules = values?.enabled_modules ?? [];
	const allowedPostTypes = values?.allowed_post_types ?? [ 'post', 'page' ];
	const availablePostTypes = values?.available_post_types ?? [];
	const writeTools = values?.enable_write_tools ?? false;
	const writeToolsSaved = settings?.enable_write_tools ?? false;
	// One row per action the site can allow or forbid. Only administrators are sent the list.
	const permissionRows = Array.isArray( values?.tool_permissions )
		? values.tool_permissions
		: [];

	const telemetryConsent = settings?.telemetry_consent ?? 'unset';
	const telemetryLocked =
		! settings?.telemetry_available && telemetryConsent !== 'yes';

	/**
	 * A list with one entry added or taken out.
	 *
	 * @param {string[]} list  The list.
	 * @param {string}   entry The entry.
	 * @param {boolean}  on    Whether it belongs in the list.
	 * @return {string[]} A new list.
	 */
	const withEntry = ( list, entry, on ) =>
		on ? [ ...list, entry ] : list.filter( ( item ) => item !== entry );

	// What the permission choices are worth, going by the saved switch.
	let writeToolsNote = '';
	if ( writeToolsSaved && ! writeTools ) {
		writeToolsNote = __(
			'Changes by the assistant will be switched off when you save.',
			'plume'
		);
	} else if ( ! writeToolsSaved && writeTools ) {
		writeToolsNote = __(
			'Changes by the assistant stay switched off until you save.',
			'plume'
		);
	} else if ( ! writeToolsSaved ) {
		writeToolsNote = __(
			'Changes by the assistant are switched off above, so your choices here have no effect.',
			'plume'
		);
	}

	return (
		<div className="plume-features-tab">
			<div className="plume-save-scope">
				<section className="plume-settings-section">
					<div className="plume-settings-section-header">
						<h3 className="plume-settings-section-title">
							{ __( 'Features', 'plume' ) }
						</h3>
					</div>

					{ MODULES.map( ( { slug, label } ) => (
						<ToggleControl
							key={ slug }
							label={ label }
							checked={ enabledModules.includes( slug ) }
							onChange={ ( on ) =>
								setDraft( {
									enabled_modules: withEntry(
										enabledModules,
										slug,
										on
									),
								} )
							}
							disabled={ disabled }
							__nextHasNoMarginBottom
						/>
					) ) }
				</section>

				<section className="plume-settings-section plume-permission-list">
					<div className="plume-settings-section-header">
						<h3 className="plume-settings-section-title">
							{ __( 'Who can use Plume', 'plume' ) }
						</h3>
					</div>

					<SelectControl
						label={ __( 'Who can use Plume', 'plume' ) }
						hideLabelFromVision
						value={ values?.who_can_use ?? 'contributor' }
						options={ ACCESS_LEVELS }
						onChange={ ( level ) =>
							setDraft( { who_can_use: level } )
						}
						disabled={ disabled }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
					/>
				</section>

				<section className="plume-settings-section">
					<div className="plume-settings-section-header">
						<h3 className="plume-settings-section-title">
							{ __( 'What Plume can work on', 'plume' ) }
						</h3>
					</div>

					{ availablePostTypes.map( ( { slug, label } ) => (
						<CheckboxControl
							key={ slug }
							label={
								<>
									{ label } <code>{ slug }</code>
								</>
							}
							checked={ allowedPostTypes.includes( slug ) }
							onChange={ ( on ) =>
								setDraft( {
									allowed_post_types: withEntry(
										allowedPostTypes,
										slug,
										on
									),
								} )
							}
							disabled={ disabled }
							__nextHasNoMarginBottom
						/>
					) ) }

					<ToggleControl
						label={ __(
							'Allow Plume to create and update posts',
							'plume'
						) }
						checked={ writeTools }
						onChange={ ( on ) =>
							setDraft( { enable_write_tools: on } )
						}
						disabled={ disabled }
						__nextHasNoMarginBottom
					/>
				</section>

				{ permissionRows.length > 0 && (
					<section className="plume-settings-section plume-permission-list">
						<div className="plume-settings-section-header">
							<h3 className="plume-settings-section-title">
								{ __( 'What the assistant may do', 'plume' ) }
							</h3>
							{ writeToolsNote && (
								<p className="plume-settings-section-desc">
									{ writeToolsNote }
								</p>
							) }
						</div>

						{ permissionRows.map( ( row ) => (
							<SelectControl
								key={ row.action }
								label={ row.label }
								help={ row.description || undefined }
								value={ row.mode }
								options={ PERMISSION_MODES }
								onChange={ ( mode ) =>
									setDraft( {
										tool_permissions: {
											[ row.action ]: mode,
										},
									} )
								}
								disabled={ disabled }
								__next40pxDefaultSize
								__nextHasNoMarginBottom
							/>
						) ) }
					</section>
				) }

				<OtherAiApps
					server={ settings?.other_ai_apps_server }
					saved={ settings?.other_ai_apps ?? false }
					checked={ values?.other_ai_apps ?? false }
					onChange={ ( on ) => setDraft( { other_ai_apps: on } ) }
					apps={ settings?.other_ai_apps_list }
					allowed={ values?.other_ai_apps_allowed }
					onAllow={ ( ids ) =>
						setDraft( { other_ai_apps_allowed: ids } )
					}
					disabled={ disabled }
				/>

				<SaveBar { ...saveBar } />
			</div>

			<section className="plume-settings-section">
				<div className="plume-settings-section-header">
					<h3 className="plume-settings-section-title">
						{ __( 'Usage sharing', 'plume' ) }
					</h3>
					<p className="plume-settings-section-desc">
						{ __(
							'These two apply as soon as you change them.',
							'plume'
						) }{ ' ' }
						<a
							href={ withUtm(
								DEFAULT_WEBSITE_URL + '/privacy-policy',
								'settings',
								'usage_sharing'
							) }
							target="_blank"
							rel="noopener noreferrer"
						>
							{ __( 'Privacy policy', 'plume' ) }
							<span className="screen-reader-text">
								{ __( '(opens in a new tab)', 'plume' ) }
							</span>
						</a>
					</p>
				</div>

				<SharingToggle
					label={ __(
						'Share managed-service request statistics',
						'plume'
					) }
					help={ __(
						'When you use the managed service, it records each request’s feature and screen, model, tokens, credits and outcome for your site. Credits are still counted when this is off.',
						'plume'
					) }
					checked={ settings?.share_usage_stats ?? true }
					onSave={ ( on ) =>
						saveSharing( { share_usage_stats: on } )
					}
				/>

				<SharingToggle
					label={ __( 'Share usage statistics with Plume', 'plume' ) }
					help={
						telemetryLocked
							? __(
									'Usage sharing is turned off on this site.',
									'plume'
								)
							: __(
									'Statistics on which features are used and where setup or AI requests fail, without your site address or content. Turning this off stops sharing and deletes this site’s install ID.',
									'plume'
								)
					}
					checked={ telemetryConsent === 'yes' }
					disabled={ telemetryLocked }
					onSave={ ( on ) =>
						saveSharing( { telemetry_consent: on ? 'yes' : 'no' } )
					}
				/>
			</section>
		</div>
	);
}
