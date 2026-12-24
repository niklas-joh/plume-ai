import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import useOpenPost from '../hooks/useOpenPost';

/**
 * The link itself. Held while there is unsaved work, because it leaves the editor.
 *
 * @param {Object}  props
 * @param {string}  props.url    Review screen of this page.
 * @param {boolean} props.canAsk Whether chat can change the page now.
 * @return {ReactElement} The panel.
 */
function Panel( { url, canAsk } ) {
	const { isDirty } = useOpenPost( null );

	return (
		<div className="plume-editor-panel">
			<h3 className="plume-panel__heading">
				{ __( 'Page changes', 'plume' ) }
			</h3>
			{ canAsk && (
				<p className="plume-editor-panel__hint">
					{ __(
						'Ask in the chat to change words, a link or a picture on this page.',
						'plume'
					) }
				</p>
			) }
			<Button
				variant="secondary"
				disabled={ isDirty }
				accessibleWhenDisabled
				href={ isDirty ? undefined : url }
			>
				{ __( 'See earlier versions', 'plume' ) }
			</Button>
			{ isDirty && (
				<p className="plume-editor-panel__hint">
					{ __( 'Save the page first.', 'plume' ) }
				</p>
			) }
		</div>
	);
}

/**
 * The way from a designed page to the changes made to it from chat.
 *
 * @param {Object} props
 * @param {number} props.postId Open post.
 * @return {?ReactElement} The panel, or nothing for other posts.
 */
export default function PageChangesPanel( { postId } ) {
	const data = window.plumeData?.pageChanges;
	// PHP booleans reach the page as '1' and ''. The data is about the post the page loaded with.
	const isThisPage =
		Number( window.plumeData?.currentPostId ) === Number( postId );

	return data?.show && isThisPage ? (
		<Panel url={ data.url } canAsk={ !! data.ask } />
	) : null;
}
