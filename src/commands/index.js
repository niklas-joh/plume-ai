/**
 * Registers Plume's commands with the WordPress command palette.
 *
 * Loaded on every admin screen for users who can edit posts (see
 * CommandPalette.php). Registration goes through the commands store rather
 * than `useCommand`, so no React root is needed and the admin screens and
 * the editors behave the same.
 */
import { store as commandsStore } from '@wordpress/commands';
import { dispatch, useSelect } from '@wordpress/data';
import { useMemo } from '@wordpress/element';
import { requestOpenChat } from '../shared/openChat';
import { SURFACE_COMMAND_PALETTE } from '../shared/surfaces';
import { NEXT_STEP_TRIGGER, recordNextStepClick } from '../shared/telemetry';
import { buildPostCommands, buildStaticCommands } from './commands';

const data = window.plumeCommands;

/**
 * Leaves the current screen for a URL.
 *
 * @param {string} url Destination.
 */
const navigate = ( url ) => {
	window.location.assign( url );
};

/**
 * Records a Plume command use as a `next_step_click`.
 *
 * @param {string} step One of NEXT_STEP.
 * @return {void}
 */
const record = ( step ) =>
	recordNextStepClick(
		SURFACE_COMMAND_PALETTE,
		step,
		NEXT_STEP_TRIGGER.COMMAND
	);

const NO_COMMANDS = { commands: [], isLoading: false };

/**
 * Command loader hook: commands for the post open in the editor.
 *
 * The loader runs wherever the palette is mounted, so it returns nothing
 * where `core/editor` is not loaded (ordinary admin screens).
 *
 * @return {{commands: Object[], isLoading: boolean}} Loader result.
 */
export function usePlumePostCommands() {
	const { postId, postType, status } = useSelect( ( select ) => {
		const editor = select( 'core/editor' );
		if ( ! editor ) {
			return {};
		}
		return {
			postId: editor.getCurrentPostId(),
			postType: editor.getCurrentPostType(),
			status: editor.getEditedPostAttribute( 'status' ),
		};
	}, [] );

	return useMemo( () => {
		if ( ! postId ) {
			return NO_COMMANDS;
		}
		return {
			commands: buildPostCommands( {
				postId,
				postType,
				status,
				urls: data?.urls ?? {},
				navigate,
				record,
			} ),
			isLoading: false,
		};
	}, [ postId, postType, status ] );
}

if ( data && commandsStore ) {
	const { registerCommand, registerCommandLoader } =
		dispatch( commandsStore );

	buildStaticCommands( data, {
		navigate,
		record,
		openSidebar: ( id ) =>
			dispatch( 'core/edit-post' ).openGeneralSidebar( id ),
		openChat: requestOpenChat,
		hasChangeBox: () => Boolean( window.plumeData?.pageEdit ),
	} ).forEach( ( command ) => registerCommand( command ) );

	registerCommandLoader( {
		name: 'plume/current-post',
		context: 'entity-edit',
		hook: usePlumePostCommands,
	} );
}
