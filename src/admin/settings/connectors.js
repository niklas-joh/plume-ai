import { useEffect, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Providers WordPress's Connectors screen can set up, by Plume provider slug.
 * Mirrors Plume\Providers\WordPressAi\Connectors::PROVIDERS. Ollama has no
 * connector, so it is absent.
 */
const CONNECTOR_NAMES = {
	claude: 'Anthropic',
	openai: 'OpenAI',
	gemini: 'Google',
};

/**
 * Providers that can make images, so a connection can serve Automatic images.
 * Anthropic cannot.
 */
const IMAGE_PROVIDERS = [ 'openai', 'gemini' ];

/**
 * Loads which providers WordPress's Connectors screen has set up.
 *
 * Best effort: a failed request, or a site without the AI Client, leaves the
 * screen exactly as it was. Fetched here and not with the other settings, because
 * the answer can take a few seconds on a cold site and must never hold up the
 * Settings screen.
 *
 * @return {?{present: boolean, url: string, providers: Object}} The server's answer, or null while loading or on failure.
 */
export function useConnectors() {
	const [ connectors, setConnectors ] = useState( null );

	useEffect( () => {
		let cancelled = false;

		async function load() {
			try {
				const data = await apiFetch( {
					path: '/plume/v1/settings/connectors',
				} );
				if ( ! cancelled && data?.present ) {
					setConnectors( data );
				}
			} catch {
				// Nothing to show and nothing to fix from here.
			}
		}
		load();

		return () => {
			cancelled = true;
		};
	}, [] );

	return connectors;
}

/**
 * The sentence shown under a provider's key field when WordPress also has it.
 *
 * Says only what is true today: an OpenAI or Google connection serves images
 * when the Image Provider is Automatic, and nothing else, so writing and chat
 * still need the key above. The answer can be up to a minute old, so it does not
 * say "now".
 *
 * @param {string}  slug  Plume provider slug: claude, openai or gemini.
 * @param {?Object} state `{ connected, source }` for that provider.
 * @return {string} The sentence, or '' when there is nothing to say.
 */
export function connectorLine( slug, state ) {
	if ( ! state?.connected || ! CONNECTOR_NAMES[ slug ] ) {
		return '';
	}

	const name = CONNECTOR_NAMES[ slug ];
	const where =
		state.source === 'env' || state.source === 'constant'
			? __( 'Its key is set by the server.', 'plume' )
			: __( 'Its key is saved in WordPress.', 'plume' );

	const use = IMAGE_PROVIDERS.includes( slug )
		? __(
				'Plume uses it for images when the Image Provider is Automatic. Writing and chat still use the key above.',
				'plume'
			)
		: __(
				'Plume does not use it, so Claude still needs the key above.',
				'plume'
			);

	return sprintf(
		/* translators: 1: provider name, e.g. "OpenAI". 2: where its key is kept. 3: what Plume uses it for. */
		__( '%1$s is also connected in WordPress. %2$s %3$s', 'plume' ),
		name,
		where,
		use
	);
}
