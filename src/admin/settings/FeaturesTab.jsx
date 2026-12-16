import { useState } from '@wordpress/element';
import {
	ToggleControl,
	CheckboxControl,
	SelectControl,
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { DEFAULT_WEBSITE_URL } from '../../shared/constants';
import { withUtm } from '../../shared/telemetry';

/**
 * The three answers a site can give for each thing the assistant may do to posts.
 * The values are the ones the server stores (ToolPermissions::MODES).
 */
const PERMISSION_MODES = [
	{ value: 'never', label: __( 'Never', 'plume' ) },
	{ value: 'ask', label: __( 'Always ask', 'plume' ) },
	{ value: 'allow', label: __( 'Approve all', 'plume' ) },
];

const MODULES = [
	{
		slug: 'chat',
		label: __( 'Chat', 'plume' ),
		description: __(
			'AI chat assistant panel in the WordPress admin.',
			'plume'
		),
	},
	{
		slug: 'text_rewrite',
		label: __( 'Text Rewrite', 'plume' ),
		description: __(
			'Rewrite and improve post content using AI.',
			'plume'
		),
	},
	{
		slug: 'summaries',
		label: __( 'Summaries', 'plume' ),
		description: __(
			'Automatically generate post summaries and excerpts.',
			'plume'
		),
	},
	{
		slug: 'seo',
		label: __( 'SEO', 'plume' ),
		description: __(
			'AI-assisted meta titles, descriptions, and keyword suggestions.',
			'plume'
		),
	},
	{
		slug: 'images',
		label: __( 'Images', 'plume' ),
		description: __(
			'Generate and insert AI images directly into posts.',
			'plume'
		),
	},
	{
		slug: 'generator',
		label: __( 'Generator', 'plume' ),
		description: __(
			'Full AI-driven post and page generation workflow.',
			'plume'
		),
	},
	{
		slug: 'usage',
		label: __( 'Usage', 'plume' ),
		description: __(
			'Track token consumption and API usage across providers.',
			'plume'
		),
	},
];

/**
 * Settings tab for toggling AI modules and configuring post-type access.
 *
 * Every module is available on every tier — credit exhaustion is enforced
 * by the Worker, not a PHP/JS-side feature gate, so no card is ever locked.
 * Post-type changes, the write-tools toggle and the two usage-sharing toggles
 * are persisted immediately on change.
 *
 * The "Usage sharing" section holds both statistics switches: managed-service
 * request statistics (on by default, #1076) and usage statistics sent by the
 * plugin (opt-in). The latter can only be turned on where the server reports it
 * available, but a site that already shares can always turn it off.
 *
 * @param {Object}   props
 * @param {Object}   props.settings      Full settings object from the REST API.
 * @param {Function} props.saveSettings  Persists a partial settings patch via POST.
 * @return {ReactElement}
 */
export default function FeaturesTab( { settings, saveSettings } ) {
	const enabledModules = settings?.enabled_modules ?? [];

	const [ allowedPostTypes, setAllowedPostTypes ] = useState(
		settings?.allowed_post_types ?? [ 'post', 'page' ]
	);
	const [ availablePostTypes ] = useState(
		settings?.available_post_types ?? []
	);
	const [ enableWriteTools, setEnableWriteTools ] = useState(
		settings?.enable_write_tools ?? false
	);
	const [ shareUsageStats, setShareUsageStats ] = useState(
		settings?.share_usage_stats ?? true
	);
	// One row per action the site can allow or forbid. Only administrators are sent the list.
	// Read once and kept here, so the choices follow in state as they are changed.
	const [ permissionRows ] = useState( () =>
		Array.isArray( settings?.tool_permissions )
			? settings.tool_permissions
			: []
	);
	const [ permissionModes, setPermissionModes ] = useState( () =>
		Object.fromEntries(
			permissionRows.map( ( row ) => [ row.action, row.mode ] )
		)
	);
	function handleToggle( slug ) {
		const isEnabled = enabledModules.includes( slug );
		const updatedArray = isEnabled
			? enabledModules.filter( ( s ) => s !== slug )
			: [ ...enabledModules, slug ];

		saveSettings( { enabled_modules: updatedArray } );
	}

	function handlePostTypeChange( slug, checked ) {
		const updated = checked
			? [ ...allowedPostTypes, slug ]
			: allowedPostTypes.filter( ( s ) => s !== slug );
		setAllowedPostTypes( updated );
		saveSettings( { allowed_post_types: updated } );
	}

	function handleWriteToolsChange( val ) {
		setEnableWriteTools( val );
		saveSettings( { enable_write_tools: val } );
	}

	/**
	 * Save one action's mode, and put the old choice back if the save fails.
	 *
	 * @param {string} action Action id, such as create_post.
	 * @param {string} mode   never, ask or allow.
	 */
	async function handlePermissionChange( action, mode ) {
		const previous = permissionModes[ action ];
		setPermissionModes( ( current ) => ( {
			...current,
			[ action ]: mode,
		} ) );
		const saved = await saveSettings( {
			tool_permissions: { [ action ]: mode },
		} );
		if ( saved === false ) {
			setPermissionModes( ( current ) => ( {
				...current,
				[ action ]: previous,
			} ) );
		}
	}

	function handleShareUsageStatsChange( val ) {
		setShareUsageStats( val );
		saveSettings( { share_usage_stats: val } );
	}

	const [ telemetryConsent, setTelemetryConsent ] = useState(
		settings?.telemetry_consent ?? 'unset'
	);
	const telemetryAvailable = !! settings?.telemetry_available;

	function handleTelemetryChange( on ) {
		const value = on ? 'yes' : 'no';
		setTelemetryConsent( value );
		saveSettings( { telemetry_consent: value } );
	}

	return (
		<div className="plume-features-tab">
			<section className="plume-settings-section">
				<div className="plume-settings-section-header">
					<h3 className="plume-settings-section-title">
						{ __( 'Enabled Modules', 'plume' ) }
					</h3>
					<p className="plume-settings-section-desc">
						{ __(
							'Enable or disable individual AI modules.',
							'plume'
						) }
					</p>
				</div>

				<div className="plume-features-grid">
					{ MODULES.map( ( { slug, label, description } ) => {
						const isEnabled = enabledModules.includes( slug );

						return (
							<div
								key={ slug }
								className={ `plume-feature-card${
									isEnabled
										? ' plume-feature-card--enabled'
										: ''
								}` }
							>
								<div className="plume-feature-card-header">
									<div className="plume-feature-card-meta">
										<span className="plume-feature-card-label">
											{ label }
										</span>
									</div>

									<ToggleControl
										label={ label }
										checked={ isEnabled }
										onChange={ () => handleToggle( slug ) }
										hideLabelFromVision
										__nextHasNoMarginBottom
									/>
								</div>

								<p className="plume-feature-card-desc">
									{ description }
								</p>
							</div>
						);
					} ) }
				</div>
			</section>

			<section className="plume-settings-section">
				<div className="plume-settings-section-header">
					<h3 className="plume-settings-section-title">
						{ __( 'Post Type Access', 'plume' ) }
					</h3>
					<p className="plume-settings-section-desc">
						{ __(
							'Select which post types the AI assistant can read and write.',
							'plume'
						) }
					</p>
				</div>

				<div className="plume-post-type-list">
					{ availablePostTypes.map( ( { slug, label } ) => (
						<CheckboxControl
							key={ slug }
							label={
								<>
									{ label } <code>{ slug }</code>
								</>
							}
							checked={ allowedPostTypes.includes( slug ) }
							onChange={ ( checked ) =>
								handlePostTypeChange( slug, checked )
							}
							__nextHasNoMarginBottom
						/>
					) ) }
				</div>

				<div style={ { marginTop: '1rem' } }>
					<ToggleControl
						label={ __(
							'Enable write tools — allow AI to create and update posts',
							'plume'
						) }
						help={ __(
							'When enabled, the AI can draft and publish content directly.',
							'plume'
						) }
						checked={ enableWriteTools }
						onChange={ handleWriteToolsChange }
						__nextHasNoMarginBottom
					/>
				</div>
			</section>

			{ permissionRows.length > 0 && (
				<section className="plume-settings-section">
					<div className="plume-settings-section-header">
						<h3 className="plume-settings-section-title">
							{ __( 'What the assistant may do', 'plume' ) }
						</h3>
						<p className="plume-settings-section-desc">
							{ __(
								'Choose what the assistant does for each kind of change. Always ask shows a card for you to approve. Approve all makes the change straight away. Never switches it off.',
								'plume'
							) }
						</p>
						{ ! enableWriteTools && (
							<p className="plume-settings-section-desc">
								{ __(
									'Changes by the assistant are switched off above, so your choices here have no effect.',
									'plume'
								) }
							</p>
						) }
					</div>

					<table className="plume-permission-table">
						<thead>
							<tr>
								<th scope="col">{ __( 'Action', 'plume' ) }</th>
								<th scope="col">
									{ __( 'Permission', 'plume' ) }
								</th>
							</tr>
						</thead>
						<tbody>
							{ permissionRows.map( ( row ) => (
								<tr
									key={ row.action }
									className="plume-permission-row"
								>
									<th
										scope="row"
										className="plume-permission-row__action"
									>
										<span className="plume-permission-row__label">
											{ row.label }
										</span>
										<span
											className="plume-permission-row__help"
											id={ `plume-permission-help-${ row.action }` }
										>
											{ row.description }
										</span>
									</th>
									<td className="plume-permission-row__control">
										<SelectControl
											label={ row.label }
											hideLabelFromVision
											aria-describedby={ `plume-permission-help-${ row.action }` }
											value={
												permissionModes[ row.action ]
											}
											options={ PERMISSION_MODES }
											__next40pxDefaultSize
											onChange={ ( mode ) =>
												handlePermissionChange(
													row.action,
													mode
												)
											}
											__nextHasNoMarginBottom
										/>
									</td>
								</tr>
							) ) }
						</tbody>
					</table>
				</section>
			) }

			<section className="plume-settings-section">
				<div className="plume-settings-section-header">
					<h3 className="plume-settings-section-title">
						{ __( 'Usage sharing', 'plume' ) }
					</h3>
					<p className="plume-settings-section-desc">
						{ __(
							'Usage statistics help us find where setup or AI requests fail. They don’t include your site address or content.',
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
							{ __( 'Learn more', 'plume' ) }
							<span className="screen-reader-text">
								{ __( '(opens in a new tab)', 'plume' ) }
							</span>
						</a>
					</p>
				</div>

				<ToggleControl
					label={ __(
						'Share managed-service request statistics',
						'plume'
					) }
					help={ __(
						'When you use the managed service, it records each request’s feature and screen, model, tokens, credits and outcome for your site. Credits are still counted when this is off.',
						'plume'
					) }
					checked={ shareUsageStats }
					onChange={ handleShareUsageStatsChange }
					__nextHasNoMarginBottom
				/>

				<div style={ { marginTop: '1rem' } }>
					<ToggleControl
						label={ __(
							'Share usage statistics with Plume',
							'plume'
						) }
						help={
							! telemetryAvailable && telemetryConsent !== 'yes'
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
						onChange={ handleTelemetryChange }
						disabled={
							! telemetryAvailable && telemetryConsent !== 'yes'
						}
						__nextHasNoMarginBottom
					/>
				</div>
			</section>
		</div>
	);
}
