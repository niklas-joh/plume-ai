import { __ } from '@wordpress/i18n';

/**
 * A pointer to WordPress's own Connectors screen, for a site with no AI provider
 * that can make images.
 *
 * Plume installs nothing and takes no key here. Core's Connectors screen lists
 * the AI providers and sets one up, so this only links to it. The copy says
 * "set up" rather than "install" because core hides its Install buttons when
 * file changes are switched off, and the provider plugin may already be there.
 * It deliberately says nothing about Plume plans or credits: images are free on
 * every plan, with an own key or the provider connected in WordPress.
 *
 * Renders nothing without a URL, which is how the server says not to show it.
 *
 * @param {Object} props              Component props.
 * @param {string} props.connectorsUrl Admin URL of WordPress's Connectors screen.
 * @param {string} [props.lead]       Optional opening sentence, for a screen where the default does not fit.
 * @param {string} [props.followUp]   Optional sentence shown after the link.
 * @return {ReactElement|null} The prompt, or null.
 *
 * @example
 * <ProviderPluginPrompt connectorsUrl={ imageProvider.providerPrompt.url } />
 */
export default function ProviderPluginPrompt( {
	connectorsUrl,
	lead = '',
	followUp = '',
} ) {
	if ( ! connectorsUrl ) {
		return null;
	}

	return (
		<span className="plume-provider-prompt">
			{ lead ||
				__(
					'No key to hand? WordPress can connect an AI provider such as OpenAI or Google for you.',
					'plume'
				) }{ ' ' }
			<a href={ connectorsUrl }>
				{ __( 'Set up a provider in Connectors', 'plume' ) }
			</a>
			{ followUp ? `. ${ followUp }` : '' }
		</span>
	);
}
