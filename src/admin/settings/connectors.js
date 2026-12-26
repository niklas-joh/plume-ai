import { useEffect, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Display names, keyed by Plume provider slug, for the providers WordPress's Connectors screen can set up.
 * Mirrors Plume\Providers\WordPressAi\Connectors::PROVIDERS. Ollama has no
 * connector, so it is absent.
 */
const CONNECTOR_NAMES = {
	claude: 'Claude (Anthropic)',
	openai: 'OpenAI',
	gemini: 'Google Gemini',
};

/**
 * Loads which providers WordPress's Connectors screen has set up.
 *
 * Best effort: a failed request, or a site without the AI Client, leaves the
 * screen exactly as it was. Fetched here and not with the other settings, because
 * the answer can take a few seconds on a cold site and must never hold up the
 * Settings screen.
 *
 * @param {boolean} [waiting] Whether the site waits for a choice. The server reports no connection
 *                            then, so the answer is read again when this changes.
 * @return {?{present: boolean, url: string, providers: Object, image_ais: Array<{value: string, label: string}>}} The server's answer, or null when
 *                            there is none to show, while loading or on failure.
 */
export function useConnectors( waiting ) {
	const [ connectors, setConnectors ] = useState( null );

	useEffect( () => {
		let cancelled = false;

		async function load() {
			try {
				const data = await apiFetch( {
					path: '/plume/v1/settings/connectors',
				} );
				if ( ! cancelled ) {
					setConnectors( data?.present ? data : null );
				}
			} catch {
				// Nothing to show and nothing to fix from here.
			}
		}
		load();

		return () => {
			cancelled = true;
		};
	}, [ waiting ] );

	return connectors;
}

/**
 * The line shown under a provider's key field when WordPress also has it.
 *
 * @param {string}  slug  Plume provider slug: claude, openai or gemini.
 * @param {?Object} state `{ connected }` for that provider.
 * @return {string} The status text, or '' when there is nothing to say.
 */
export function connectorLine( slug, state ) {
	return state?.connected && CONNECTOR_NAMES[ slug ]
		? sprintf(
				/* translators: %s: AI provider name, e.g. "OpenAI". */
				__( '%s is also connected in WordPress.', 'plume' ),
				CONNECTOR_NAMES[ slug ]
			)
		: '';
}
