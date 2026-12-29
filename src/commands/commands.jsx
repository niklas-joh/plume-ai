/**
 * Plume entries for the WordPress command palette.
 *
 * Pure builders: they turn the PHP-computed `plumeCommands` data into command
 * objects for `@wordpress/commands`. Side effects (registration, navigation,
 * opening the sidebar, recording a `next_step_click`) are injected, so the
 * builders are fully unit-testable.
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
import { NEXT_STEP } from '../shared/telemetry';

/**
 * Complementary-area id of the Plume editor sidebar:
 * `registerPlugin( 'plume' )` + `<PluginSidebar name="plume-sidebar">` in
 * src/editor/components/EditorSidebar.jsx. Renaming either breaks "Chat with
 * Plume" on a page with the change box.
 */
export const PLUME_SIDEBAR_ID = 'plume/plume-sidebar';

const noop = () => {};

/*
 * The palette fills every icon with CSS, which would turn these line icons solid.
 * It opens outside Plume's screens and has no Plume stylesheet, so the style is inline.
 */
const FILL_NONE = { fill: 'none' };

/**
 * Report a command use without ever stopping the command itself.
 *
 * @param {Function} record `( step ) => void`.
 * @param {string}   step   One of NEXT_STEP.
 * @return {void}
 */
const report = ( record, step ) => {
	try {
		record( step );
	} catch {
		// Usage events must never break a command.
	}
};

/**
 * Command callback that records the step, closes the palette, then leaves for a URL.
 *
 * @param {string}   url      Destination.
 * @param {Function} navigate `( url ) => void`.
 * @param {Function} record   `( step ) => void`.
 * @param {string}   step     One of NEXT_STEP.
 * @return {Function} Command callback.
 */
const goTo =
	( url, navigate, record, step ) =>
	( { close } ) => {
		report( record, step );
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
 * @param {string}   [data.urls.write]       "Write a post" in chat.
 * @param {string}   [data.urls.settings]    Settings screen (administrators only).
 * @param {string}   [data.urls.seoMissing]  SEO screen on its "Missing" tab.
 * @param {boolean}  [data.editorSidebar]    `true` in the post editor when Plume's editor script loads.
 * @param {Object}   deps
 * @param {Function} deps.navigate           `( url ) => void`.
 * @param {Function} deps.openSidebar        `( id ) => void`, opens an editor sidebar.
 * @param {Function} [deps.openChat]         `() => boolean`, opens the chat beside the post;
 *                                           false where there is none. Defaults to none.
 * @param {Function} [deps.hasChangeBox]     `() => boolean`, whether this screen has the box
 *                                           that changes a page, in Plume's sidebar.
 * @param {Function} [deps.record]           `( step ) => void`, called with a NEXT_STEP value
 *                                           when a command runs. Defaults to a no-op.
 * @return {Object[]} Command objects for `registerCommand()`.
 *
 * @example
 * buildStaticCommands( window.plumeCommands, {
 *     navigate: ( url ) => window.location.assign( url ),
 *     openSidebar: ( id ) => dispatch( 'core/edit-post' ).openGeneralSidebar( id ),
 *     record: ( step ) =>
 *         recordNextStepClick( SURFACE_COMMAND_PALETTE, step, NEXT_STEP_TRIGGER.COMMAND ),
 * } ).forEach( ( command ) => dispatch( commandsStore ).registerCommand( command ) );
 */
export function buildStaticCommands(
	data,
	{
		navigate,
		openSidebar,
		openChat = () => false,
		hasChangeBox = () => false,
		record = noop,
	}
) {
	const urls = data?.urls ?? {};
	const commands = [];

	if ( urls.chat ) {
		commands.push( {
			name: 'plume/ask',
			label: __( 'Chat with Plume', 'plume' ),
			icon: <Feather style={ FILL_NONE } />,
			category: 'action',
			keywords: [
				__( 'chat', 'plume' ),
				__( 'ask', 'plume' ),
				__( 'AI', 'plume' ),
				__( 'assistant', 'plume' ),
				__( 'question', 'plume' ),
				__( 'write', 'plume' ),
			],
			callback: ( { close } ) => {
				report( record, NEXT_STEP.CHAT );
				close();
				// In an editor, keep the person in their post.
				if ( openChat() ) {
					return;
				}
				// A page with the change box has it in place of the chat.
				if ( data.editorSidebar && hasChangeBox() ) {
					openSidebar( PLUME_SIDEBAR_ID );
					return;
				}
				navigate( urls.chat );
			},
		} );
	}

	if ( urls.write ) {
		commands.push( {
			name: 'plume/generate-post',
			label: __( 'Write a post with Plume', 'plume' ),
			icon: <FilePenLine style={ FILL_NONE } />,
			category: 'view',
			keywords: [
				__( 'generator', 'plume' ),
				__( 'draft', 'plume' ),
				__( 'write', 'plume' ),
				__( 'article', 'plume' ),
				__( 'AI', 'plume' ),
			],
			callback: goTo( urls.write, navigate, record, NEXT_STEP.GENERATOR ),
		} );
	}

	if ( urls.seoMissing ) {
		commands.push( {
			name: 'plume/seo-missing',
			label: __( 'Find posts with no SEO fields', 'plume' ),
			icon: <ListChecks style={ FILL_NONE } />,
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
			callback: goTo(
				urls.seoMissing,
				navigate,
				record,
				NEXT_STEP.SEO_LIST
			),
		} );
	}

	if ( urls.settings ) {
		commands.push( {
			name: 'plume/settings',
			label: __( 'Open Plume settings', 'plume' ),
			icon: <Settings style={ FILL_NONE } />,
			category: 'view',
			keywords: [
				__( 'AI', 'plume' ),
				__( 'provider', 'plume' ),
				__( 'API key', 'plume' ),
				__( 'modules', 'plume' ),
				__( 'plan', 'plume' ),
			],
			callback: goTo(
				urls.settings,
				navigate,
				record,
				NEXT_STEP.SETTINGS
			),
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
 * @param {Function} [args.record] `( step ) => void`, called with a NEXT_STEP value when
 *                                 the command runs. Defaults to a no-op.
 * @return {Object[]} Command objects for a command loader.
 *
 * @example
 * buildPostCommands( { postId: 42, postType: 'post', status: 'draft', urls, navigate, record } );
 */
export function buildPostCommands( {
	postId,
	postType,
	status,
	urls,
	navigate,
	record = noop,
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
			icon: <Search style={ FILL_NONE } />,
			category: 'view',
			keywords: [
				'Plume',
				__( 'SEO', 'plume' ),
				__( 'meta description', 'plume' ),
				__( 'title', 'plume' ),
				__( 'excerpt', 'plume' ),
			],
			callback: goTo( seoUrl, navigate, record, NEXT_STEP.SEO ),
		},
	];
}
