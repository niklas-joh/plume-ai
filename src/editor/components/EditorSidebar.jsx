import { registerPlugin } from '@wordpress/plugins';
import { PluginSidebar, PluginSidebarMoreMenuItem } from '@wordpress/editor';
import { useSelect } from '@wordpress/data';
import { __ } from '@wordpress/i18n';
import MiniChat from './MiniChat';
import SeoPanel from './SeoPanel';
import PageChangesPanel from './PageChangesPanel';
import PlumeLogo from '../../shared/PlumeLogo';
import '../editor.css';

/**
 * Block Editor plugin sidebar containing the mini chat and SEO panels.
 *
 * Registered via `registerPlugin` so it appears in the editor's plugin sidebar
 * list. Block rewrites are not here: Ask Plume lives in the block toolbar
 * (see `../inline/`).
 *
 * The design tokens are scoped to `.plume-editor-sidebar` (tokens-editor.css)
 * so they never reach the editor's :root or canvas. The icon is the mono logo
 * because WordPress toolbar icons are single-colour and invert when pressed;
 * it takes `currentColor`. It renders outside the sidebar, so its size has a
 * CSS fallback instead of relying on the tokens.
 *
 * @return {ReactElement} The sidebar and its More-menu entry.
 */
function PlumeSidebar() {
	const postId = useSelect( ( select ) =>
		select( 'core/editor' ).getCurrentPostId()
	);

	return (
		<>
			<PluginSidebarMoreMenuItem
				target="plume-sidebar"
				icon={
					<PlumeLogo mono className="plume-editor-sidebar__icon" />
				}
			>
				{ __( 'Plume AI', 'plume' ) }
			</PluginSidebarMoreMenuItem>
			<PluginSidebar
				name="plume-sidebar"
				title={ __( 'Plume AI', 'plume' ) }
				icon={
					<PlumeLogo mono className="plume-editor-sidebar__icon" />
				}
			>
				<div className="plume-editor-sidebar">
					<div className="plume-editor-panel">
						<h3 className="plume-panel__heading">
							{ __( 'Chat', 'plume' ) }
						</h3>
						{ /* A new post gets a fresh thread, credit hint and input, with no stale state. */ }
						<MiniChat key={ postId ?? 0 } postId={ postId } />
					</div>
					<PageChangesPanel postId={ postId } />
					<div className="plume-editor-panel">
						<h3 className="plume-panel__heading">
							{ __( 'SEO', 'plume' ) }
						</h3>
						<SeoPanel />
					</div>
				</div>
			</PluginSidebar>
		</>
	);
}

registerPlugin( 'plume', { render: PlumeSidebar } );
