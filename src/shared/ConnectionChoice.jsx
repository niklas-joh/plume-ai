import { __, sprintf } from '@wordpress/i18n';
import { RadioControl } from '@wordpress/components';
import './connection-choice.css';

/** Provider slugs that use their own route and are set aside by a choice. */
export const OWN_ROUTE_PROVIDERS = [ 'claude', 'ollama' ];

/**
 * Whether the site writes with a Claude key or Ollama of its own, which a choice
 * takes over from.
 *
 * @param {Object} connection `plumeData.connection`.
 * @return {boolean} True for a Claude key or Ollama in use.
 */
export function writesWithSavedKey( connection ) {
	return OWN_ROUTE_PROVIDERS.includes( connection.ownWriter );
}

/**
 * Whether the site writes with its own API key or Ollama whatever route is stored.
 *
 * @param {Object} connection `plumeData.connection`.
 * @return {boolean} True when neither route is in use.
 */
export function bypassesConnection( connection ) {
	return Boolean( connection.ownWriter && ! connection.usesConnected );
}

/**
 * Whether a choice of connection applies to this site: it is waiting for one, or
 * it runs WordPress 7.0 or later and does not write with an OpenAI or Gemini key.
 * A site that already chose its provider always keeps the way back.
 *
 * @param {Object} connection `plumeData.connection`.
 * @return {boolean} True to draw `ConnectionChoice`.
 */
export function offersConnectionChoice( connection ) {
	if ( connection.mustChoose || 'connected' === connection.route ) {
		return true;
	}
	return Boolean(
		connection.hasAiClient &&
		( ! connection.ownWriter || writesWithSavedKey( connection ) )
	);
}

/**
 * What Plume credits give this site each month, and where its requests go.
 *
 * @param {Object}  connection             `plumeData.connection`.
 * @param {boolean} connection.paidPlan    Whether the site's plan has the larger allowance.
 * @param {number}  connection.freeCredits The free plan's monthly credits.
 * @return {string} The sentence.
 */
export function allowanceLine( { paidPlan, freeCredits } ) {
	return paidPlan
		? __(
				'Your Plume Pro monthly allowance applies here. Your requests go to Plume’s service, which uses Claude.',
				'plume'
			)
		: sprintf(
				/* translators: %d: number of free credits a month. */
				__(
					'%d free credits a month. Your requests go to Plume’s service, which uses Claude.',
					'plume'
				),
				freeCredits
			);
}

/**
 * The choice between the person's own Claude account connected in WordPress,
 * listed first, and Plume credits, for the first card and Settings. A site that
 * writes with a saved Claude key or Ollama sees that as the third, current choice.
 * Without Claude ready the first is replaced by a link to set it up, and a plan
 * that cannot use Plume credits is not offered them.
 *
 * @param {Object}   props
 * @param {string}   props.label      Name of the radio group.
 * @param {string}   props.selected   'connected', 'managed', 'own_key' or '' for none.
 * @param {Function} props.onChange   Called with the chosen value.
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
		textToProvider,
		creditsRefused,
		mustChoose,
		ownWriter,
	} = connection;
	const bypassed = bypassesConnection( connection );
	const savedKey = writesWithSavedKey( connection );

	const options = [];

	if ( providerReady ) {
		options.push( {
			value: 'connected',
			label: (
				<>
					{ __( 'My own Claude account', 'plume' ) }{ ' ' }
					<span className="plume-connection-choice__badge">
						{ __( 'Recommended', 'plume' ) }
					</span>
				</>
			),
			description: (
				<>
					{ __(
						'Your messages and the site content they need go to Anthropic, through the connection set up in Settings, Connectors. Anthropic bills you for everyone who uses Plume on this site. Uses no Plume credits. Set a spending limit with Anthropic.',
						'plume'
					) }
					<span className="plume-connection-choice__line">
						{ __( 'Replies arrive all at once.', 'plume' ) }
					</span>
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

	if ( ! creditsRefused ) {
		options.push( {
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
					{ allowanceLine( connection ) }
					{ anyProviderReady && textToProvider && ! bypassed && (
						<span className="plume-connection-choice__line">
							{ __(
								'Post drafts and SEO details still use your connected provider, which bills you for them.',
								'plume'
							) }
						</span>
					) }
					{ savedKey && (
						<span className="plume-connection-choice__line">
							{ __(
								'All your text then goes there, drafts and SEO details included.',
								'plume'
							) }
						</span>
					) }
				</>
			),
		} );
	}

	if ( savedKey && ! mustChoose ) {
		options.push(
			'ollama' === ownWriter
				? {
						value: 'own_key',
						label: __( 'My Ollama server', 'plume' ),
						description: __(
							'Plume writes with the Ollama server set in Settings.',
							'plume'
						),
					}
				: {
						value: 'own_key',
						label: __( 'My saved key', 'plume' ),
						description: __(
							'Plume writes with your saved Claude key, and Anthropic bills you for it.',
							'plume'
						),
					}
		);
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
			{ 'connected' === selected && bypassed && ! savedKey && (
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
						{ __( 'Connect Claude in WordPress', 'plume' ) }
					</a>
				</p>
			) }
		</div>
	);
}
