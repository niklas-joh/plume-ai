import { registerPlugin } from '@wordpress/plugins';
import { PluginDocumentSettingPanel } from '@wordpress/editor';
import { useSelect } from '@wordpress/data';
import { __ } from '@wordpress/i18n';
import EarlierVersion from '../page/EarlierVersion';
import SeoPanel from './SeoPanel';
import '../editor.css';

/**
 * What Plume puts in the post's or page's own settings.
 *
 * Asking for a change, and a page's design, are the chat column's (see
 * `../chat/`). Block rewrites are not here: Ask Plume lives in the block toolbar
 * (see `../inline/`).
 *
 * @return {ReactElement} The settings panels.
 */
function PlumeEditor() {
	const postId = useSelect( ( select ) =>
		select( 'core/editor' ).getCurrentPostId()
	);
	const { pageEdit } = window.plumeData ?? {};

	return (
		<>
			<PluginDocumentSettingPanel
				name="plume-seo"
				title={ __( 'SEO', 'plume' ) }
			>
				<SeoPanel />
			</PluginDocumentSettingPanel>
			{ /* Works on the page the editor opened with, not on one moved to since. */ }
			{ pageEdit?.postId === postId && (
				<EarlierVersion postId={ postId } />
			) }
		</>
	);
}

registerPlugin( 'plume', { render: PlumeEditor } );
