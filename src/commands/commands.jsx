/**
 * Plume entries for the WordPress command palette.
 *
 * Pure builders: they turn the PHP-computed `plumeCommands` data into command
 * objects for `@wordpress/commands`. Side effects (registration, navigation,
 * opening the sidebar) are injected, so the builders are fully unit-testable.
 */
import { __ } from '@wordpress/i18n';
import {
	Feather,
	FilePenLine,
	ListChecks,
	Search,
	Settings,
} from 'lucide-react';
import { buildFlowUrl, FLOW_SCREENS } from '../shared/flowLinks';

/**
 * Complementary-area id of the Plume editor sidebar:
 * `registerPlugin( 'plume' )` + `<PluginSidebar name="plume-sidebar">` in
 * src/editor/components/EditorSidebar.jsx. Renaming either breaks "Ask Plume"
 * in the editor.
 */
export const PLUME_SIDEBAR_ID = 'plume/plume-sidebar';

/**
 * Command callback that closes the palette, then leaves for a URL.
 *
 * @param {string}   url      Destination.
 * @param {Function} navigate `( url ) => void`.
 * @return {Function} Command callback.
 */
const goTo =
	( url, navigate ) =>
	( { close } ) => {
		close();
		navigate( url );
	};

/**
 * Commands offered on every screen that loads the palette.
 *
 * A command is left out when its URL is empty: PHP empties the URL when the
 * user cannot open that screen or its module is off, so the palette mirrors
 * the menu.
 *
 * Icons are elements, not components: the palette clones `icon`.
 *
 * @param {Object}   data                    `window.plumeCommands` (see CommandPalette::data()).
 * @param {Object}   data.urls               Screen URLs; '' when unavailable.
 * @param {string}   [data.urls.chat]        Chat screen.
 * @param {string}   [data.urls.generator]   Generator screen.
 * @param {string}   [data.urls.settings]    Settings screen (administrators only).
 * @param {string}   [data.urls.seoMissing]  SEO screen on its "Missing" tab.
 * @param {string}   [data.editorSidebar]    Truthy ("1") in the post editor when the Plume sidebar is available.
 * @param {Object}   deps
 * @param {Function} deps.navigate           `( url ) => void`.
 * @param {Function} deps.openSidebar        `( id ) => void`, opens an editor sidebar.
 * @return {Object[]} Command objects for `registerCommand()`.
 *
 * @example
 * buildStaticCommands( window.plumeCommands, {
 *     navigate: ( url ) => window.location.assign( url ),
 *     openSidebar: ( id ) => dispatch( 'core/edit-post' ).openGeneralSidebar( id ),
 * } ).forEach( ( command ) => dispatch( commandsStore ).registerCommand( command ) );
 */
export function buildStaticCommands( data, { navigate, openSidebar } ) {
	const urls = data?.urls ?? {};
	const commands = [];

	if ( urls.chat ) {
		commands.push( {
			name: 'plume/ask',
			label: __( 'Ask Plume', 'plume' ),
			icon: <Feather />,
			category: 'action',
			keywords: [
				__( 'chat', 'plume' ),
				__( 'AI', 'plume' ),
				__( 'assistant', 'plume' ),
				__( 'question', 'plume' ),
				__( 'write', 'plume' ),
			],
			callback: ( { close } ) => {
				close();
				// In the post editor, keep the user in their post.
				if ( data.editorSidebar ) {
					openSidebar( PLUME_SIDEBAR_ID );
					return;
				}
				navigate( urls.chat );
			},
		} );
	}

	if ( urls.generator ) {
		commands.push( {
			name: 'plume/generate-post',
			label: __( 'Generate a post with Plume', 'plume' ),
			icon: <FilePenLine />,
			category: 'view',
			keywords: [
				__( 'generator', 'plume' ),
				__( 'draft', 'plume' ),
				__( 'write', 'plume' ),
				__( 'article', 'plume' ),
				__( 'AI', 'plume' ),
			],
			callback: goTo( urls.generator, navigate ),
		} );
	}

	if ( urls.seoMissing ) {
		commands.push( {
			name: 'plume/seo-missing',
			label: __( 'Find posts with no SEO fields', 'plume' ),
			icon: <ListChecks />,
			category: 'view',
			keywords: [
				// Untranslated: the product name, so searching "plume" finds it.
				'Plume',
				__( 'need SEO', 'plume' ),
				__( 'SEO', 'plume' ),
				__( 'missing', 'plume' ),
				__( 'meta description', 'plume' ),
				__( 'title', 'plume' ),
				__( 'excerpt', 'plume' ),
			],
			callback: goTo( urls.seoMissing, navigate ),
		} );
	}

	if ( urls.settings ) {
		commands.push( {
			name: 'plume/settings',
			label: __( 'Open Plume settings', 'plume' ),
			icon: <Settings />,
			category: 'view',
			keywords: [
				__( 'AI', 'plume' ),
				__( 'provider', 'plume' ),
				__( 'API key', 'plume' ),
				__( 'modules', 'plume' ),
				__( 'plan', 'plume' ),
			],
			callback: goTo( urls.settings, navigate ),
		} );
	}

	return commands;
}

/**
 * Commands for the post open in the editor.
 *
 * Unsaved new posts (`auto-draft`) get none: the SEO list cannot show them.
 * Post types the list does not show get none either, because buildFlowUrl()
 * returns null for them (templates in the site editor, custom post types).
 *
 * @param {Object}   args
 * @param {number}   args.postId   Current post id.
 * @param {string}   args.postType Current post type.
 * @param {string}   args.status   Current (edited) post status.
 * @param {Object}   args.urls     `plumeCommands.urls`.
 * @param {Function} args.navigate `( url ) => void`.
 * @return {Object[]} Command objects for a command loader.
 *
 * @example
 * buildPostCommands( { postId: 42, postType: 'post', status: 'draft', urls, navigate } );
 */
export function buildPostCommands( {
	postId,
	postType,
	status,
	urls,
	navigate,
} ) {
	if ( 'auto-draft' === status ) {
		return [];
	}
	const seoUrl = buildFlowUrl( FLOW_SCREENS.SEO, postId, {
		postType,
		flowUrls: urls,
	} );
	if ( ! seoUrl ) {
		return [];
	}
	return [
		{
			name: 'plume/seo-current',
			label:
				'page' === postType
					? __( 'Write SEO fields for this page', 'plume' )
					: __( 'Write SEO fields for this post', 'plume' ),
			icon: <Search />,
			category: 'view',
			keywords: [
				'Plume',
				__( 'SEO', 'plume' ),
				__( 'meta description', 'plume' ),
				__( 'title', 'plume' ),
				__( 'excerpt', 'plume' ),
			],
			callback: goTo( seoUrl, navigate ),
		},
	];
}
