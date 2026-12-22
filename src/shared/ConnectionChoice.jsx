import { __, sprintf } from '@wordpress/i18n';
import { RadioControl } from '@wordpress/components';
import './connection-choice.css';

/**
 * Whether the site writes with its own API key or Ollama whatever the choice says.
 *
 * @param {Object} connection `plumeData.connection`.
 * @return {boolean} True when neither route is in use.
 */
export function bypassesConnection( connection ) {
	return Boolean(
		( connection.hasOwnKey || connection.usesOllama ) &&
		! connection.usesConnected
	);
}

/**
 * Whether a choice of connection applies to this site: WordPress 7.0 or later,
 * with neither an API key of its own nor Ollama. A site that already chose its
 * provider always keeps the way back.
 *
 * @param {Object} connection `plumeData.connection`.
 * @return {boolean} True to draw `ConnectionChoice`.
 */
export function offersConnectionChoice( connection ) {
	return (
		'connected' === connection.route ||
		Boolean( connection.hasAiClient && ! bypassesConnection( connection ) )
	);
}

/**
 * The choice between Plume credits and the person's own Claude account connected
 * in WordPress, for the first card and Settings. Without Claude ready the second
 * choice is replaced by a link to set it up.
 *
 * @param {Object}   props
 * @param {string}   props.label      Name of the radio group.
 * @param {string}   props.selected   'managed' or 'connected'.
 * @param {Function} props.onChange   Called with the chosen route.
 * @param {Object}   props.connection `plumeData.connection`.
 * @param {string}   [props.help]     Line under the choices.
 * @param {boolean}  [props.disabled] Locks the radios while saving.
 * @return {ReactElement} The choice.
 *
 * @example
 * <ConnectionChoice label="How Plume connects" selected="managed" onChange={ choose } connection={ window.plumeData.connection } />
 */
export default function ConnectionChoice( {
	label,
	selected,
	onChange,
	connection,
	help,
	disabled,
} ) {
	const {
		providerReady,
		anyProviderReady,
		connectorsUrl,
		isPro,
		freeCredits,
	} = connection;
	const bypassed = bypassesConnection( connection );

	const options = [
		{
			value: 'managed',
			label: (
				<>
					{ __( 'Plume credits', 'plume' ) }{ ' ' }
					<span className="plume-connection-choice__badge">
						{ __( 'No key needed', 'plume' ) }
					</span>
				</>
			),
			description: (
				<>
					{ sprintf(
						/* translators: %d: number of free credits a month. */
						__(
							'%d free credits a month. Your requests go to Plume’s service, which uses Claude.',
							'plume'
						),
						freeCredits
					) }
					{ anyProviderReady && ! bypassed && (
						<span className="plume-connection-choice__line">
							{ __(
								'Post drafts and SEO details still use your connected provider, which bills you for them.',
								'plume'
							) }
						</span>
					) }
				</>
			),
		},
	];

	if ( providerReady ) {
		options.push( {
			value: 'connected',
			label: __( 'My own Claude account', 'plume' ),
			description: (
				<>
					{ __(
						'Your messages and the site content they need go to Anthropic, through the connection set up in Settings, Connectors. Anthropic bills you for everyone who uses Plume on this site. Uses no Plume credits. Set a spending limit with Anthropic.',
						'plume'
					) }
					{ isPro && (
						<span className="plume-connection-choice__line">
							{ __(
								'Your larger allowance applies only with Plume credits.',
								'plume'
							) }
						</span>
					) }
				</>
			),
		} );
	}

	return (
		<div className="plume-connection-choice">
			<RadioControl
				label={ label }
				options={ options }
				selected={ selected }
				onChange={ onChange }
				help={ help }
				disabled={ disabled }
			/>
			{ 'connected' === selected && bypassed && (
				<p className="plume-connection-choice__setup">
					{ __(
						'Plume writes with your own API key or Ollama for now, as that is your default AI provider.',
						'plume'
					) }
				</p>
			) }
			{ ! providerReady && connectorsUrl && (
				<p className="plume-connection-choice__setup">
					{ __(
						'Want to use your own Claude account instead?',
						'plume'
					) }{ ' ' }
					<a href={ connectorsUrl }>
						{ __( 'Connect it in WordPress', 'plume' ) }
					</a>
				</p>
			) }
		</div>
	);
}
