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
 * Says only what is true on every site: an OpenAI or Google connection serves
 * images when the Image Provider is Automatic, and every connection can write
 * text, but only on a site with no API key of its own, so the line says that
 * condition rather than promising it. Chat uses one of them only on the
 * 'connected' route, and the line says which applies.
 * It does not say the key above is needed, because a site on the Plume service
 * has none. The answer can be up to a minute old, so it does not say "now". The
 * server only says where a key lives when it is the server's own, so that is all
 * this mentions.
 *
 * @param {string}  slug    Plume provider slug: claude, openai or gemini.
 * @param {?Object} state   `{ connected, source }` for that provider.
 * @param {string}  [route] 'connected' when chat runs on the WordPress AI provider.
 * @return {string} The status text, or '' when there is nothing to say.
 */
export function connectorLine( slug, state, route = 'managed' ) {
	if ( ! state?.connected || ! CONNECTOR_NAMES[ slug ] ) {
		return '';
	}

	const name = CONNECTOR_NAMES[ slug ];
	const makesImages = IMAGE_PROVIDERS.includes( slug );
	let text;
	if ( 'connected' === route ) {
		text = makesImages
			? /* translators: %s: AI provider name, e.g. "OpenAI". */
				__(
					'%s is also connected in WordPress. Plume uses it for images when the Image Provider is Automatic. Chat, posts and SEO text run on your WordPress AI provider when your site has no API key of its own, so those do not use your Plume credits.',
					'plume'
				)
			: /* translators: %s: AI provider name, e.g. "Claude (Anthropic)". */
				__(
					'%s is also connected in WordPress. Chat, posts and SEO text run on your WordPress AI provider when your site has no API key of its own, so those do not use your Plume credits. Images do not use this connection.',
					'plume'
				);
	} else {
		text = makesImages
			? /* translators: %s: AI provider name, e.g. "OpenAI". */
				__(
					'%s is also connected in WordPress. Plume uses it for images when the Image Provider is Automatic. It also writes posts and SEO text through it when your site has no API key of its own, so those do not use your Plume credits. Chat still does, and it is not sent through this connection.',
					'plume'
				)
			: /* translators: %s: AI provider name, e.g. "Claude (Anthropic)". */
				__(
					'%s is also connected in WordPress. Plume writes posts and SEO text through it when your site has no API key of its own, so those do not use your Plume credits. Chat still uses your Plume credits, and images do not use this connection.',
					'plume'
				);
	}
	const line = sprintf( text, name );

	return state.source === 'env' || state.source === 'constant'
		? `${ line } ${ __( 'Its key is set by the server.', 'plume' ) }`
		: line;
}
