import { registerPlugin } from '@wordpress/plugins';
import { PluginSidebar, PluginSidebarMoreMenuItem } from '@wordpress/editor';
import { useSelect } from '@wordpress/data';
import { __ } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import ChangeBox from '../page/ChangeBox';
import DesignPanel from '../page/DesignPanel';
import useChangeDesign from '../page/useChangeDesign';
import { PageCheck, PageDetails } from '../page/PagePanel';
import MiniChat from './MiniChat';
import SeoPanel from './SeoPanel';
import PlumeLogo from '../../shared/PlumeLogo';
import '../editor.css';

/**
 * Block Editor plugin sidebar containing the mini chat and SEO panels.
 *
 * On a page that may be changed by asking, the change box takes the place of
 * the small chat, with the check of a page Plume made under it. A page Plume
 * made has its design at the top.
 *
 * Registered via `registerPlugin` so it appears in the editor's plugin sidebar
 * list. Block rewrites are not here: Ask Plume lives in the block toolbar
 * (see `../inline/`).
 *
 * The icon is the mono logo because WordPress toolbar icons are single-colour
 * and invert when pressed; it takes `currentColor`.
 *
 * @return {ReactElement} The sidebar and its More-menu entry.
 */
function PlumeSidebar() {
	const postId = useSelect( ( select ) =>
		select( 'core/editor' ).getCurrentPostId()
	);
	const { pageEdit, pageCheck, pageDesign } = window.plumeData ?? {};
	const designChange = useChangeDesign( pageDesign );
	// The box works on the page the editor opened with, not on one moved to since.
	const canChange = Boolean( pageEdit ) && pageEdit.postId === postId;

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
					{ pageDesign && pageDesign.postId === postId && (
						<div className="plume-editor-panel">
							<h3 className="plume-panel__heading">
								{ __( 'Design', 'plume' ) }
							</h3>
							<DesignPanel
								data={ pageDesign }
								change={ designChange }
							/>
						</div>
					) }
					{ canChange ? (
						<div className="plume-editor-panel">
							<h3 className="plume-panel__heading">
								{ __( 'Change this page', 'plume' ) }
							</h3>
							<ChangeBox postId={ postId } />
							{ pageCheck && false !== pageCheck.opened ? (
								<PageCheck check={ pageCheck } />
							) : (
								<>
									<PageDetails
										details={ pageCheck?.details }
									/>
									<Button
										__next40pxDefaultSize
										variant="link"
										href={ pageEdit.chatUrl }
									>
										{ __( 'Back to chat', 'plume' ) }
									</Button>
								</>
							) }
						</div>
					) : (
						<div className="plume-editor-panel">
							<h3 className="plume-panel__heading">
								{ __( 'Chat', 'plume' ) }
							</h3>
							{ /* A new post gets a fresh thread, credit hint and input, with no stale state. */ }
							<MiniChat key={ postId ?? 0 } postId={ postId } />
						</div>
					) }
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
