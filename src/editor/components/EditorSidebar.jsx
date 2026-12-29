import { registerPlugin } from '@wordpress/plugins';
import {
	PluginDocumentSettingPanel,
	PluginSidebar,
	PluginSidebarMoreMenuItem,
} from '@wordpress/editor';
import { useSelect } from '@wordpress/data';
import { __ } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import ChangeBox from '../page/ChangeBox';
import DesignPanel from '../page/DesignPanel';
import useChangeDesign from '../page/useChangeDesign';
import { PageCheck, PageDetails } from '../page/PagePanel';
import SeoPanel from './SeoPanel';
import PlumeLogo from '../../shared/PlumeLogo';
import '../editor.css';

/**
 * Plume in the editor, beside the chat column (see `../chat/`).
 *
 * The SEO checklist sits in the post's own settings. A page that may be changed
 * by asking has Plume's sidebar, with the change box, its design and the check
 * of a page Plume made; it has no chat column, so there is one Plume button on
 * each screen. A page Plume made that cannot be changed has its design in the
 * post's settings. Block rewrites are not here: Ask Plume lives in the block
 * toolbar (see `../inline/`).
 *
 * The icon is the mono logo because WordPress toolbar icons are single-colour
 * and invert when pressed; it takes `currentColor`.
 *
 * @return {ReactElement} The settings panels and, on a changeable page, the sidebar.
 */
function PlumeEditor() {
	const postId = useSelect( ( select ) =>
		select( 'core/editor' ).getCurrentPostId()
	);
	const { pageEdit, pageCheck, pageDesign } = window.plumeData ?? {};
	const designChange = useChangeDesign( pageDesign );
	// Both work on the page the editor opened with, not on one moved to since.
	const canChange = Boolean( pageEdit ) && pageEdit.postId === postId;
	const design = pageDesign && pageDesign.postId === postId && (
		<DesignPanel data={ pageDesign } change={ designChange } />
	);

	return (
		<>
			{ design && ! canChange && (
				<PluginDocumentSettingPanel
					name="plume-design"
					title={ __( 'Design', 'plume' ) }
				>
					{ design }
				</PluginDocumentSettingPanel>
			) }
			<PluginDocumentSettingPanel
				name="plume-seo"
				title={ __( 'SEO', 'plume' ) }
			>
				<SeoPanel />
			</PluginDocumentSettingPanel>
			{ canChange && (
				<>
					<PluginSidebarMoreMenuItem
						target="plume-sidebar"
						icon={
							<PlumeLogo
								mono
								className="plume-editor-sidebar__icon"
							/>
						}
					>
						{ __( 'Plume AI', 'plume' ) }
					</PluginSidebarMoreMenuItem>
					<PluginSidebar
						name="plume-sidebar"
						title={ __( 'Plume AI', 'plume' ) }
						icon={
							<PlumeLogo
								mono
								className="plume-editor-sidebar__icon"
							/>
						}
					>
						<div className="plume-editor-sidebar">
							{ design && (
								<div className="plume-editor-panel">
									<h3 className="plume-panel__heading">
										{ __( 'Design', 'plume' ) }
									</h3>
									{ design }
								</div>
							) }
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
						</div>
					</PluginSidebar>
				</>
			) }
		</>
	);
}

registerPlugin( 'plume', { render: PlumeEditor } );
