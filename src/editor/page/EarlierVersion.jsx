import { useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { PluginDocumentSettingPanel } from '@wordpress/editor';
import apiFetch from '@wordpress/api-fetch';
import { STORE_NAME } from './storeName';
import './page-change.css';

/**
 * Offers the saved page as it was before the last request, in the page's
 * settings, once it differs.
 *
 * @example
 * <EarlierVersion postId={ window.plumeData.pageEdit.postId } />
 *
 * @param {Object} props
 * @param {number} props.postId Page open in the editor.
 * @return {ReactElement|null}
 */
export default function EarlierVersion( { postId } ) {
	const [ earlier, setEarlier ] = useState( null );
	const isSaving = useSelect( ( select ) => {
		const editor = select( 'core/editor' );
		return editor.isSavingPost() && ! editor.isAutosavingPost();
	}, [] );
	const { putBack } = useDispatch( STORE_NAME );

	// Asked when the editor opens and again after each save.
	useEffect( () => {
		if ( isSaving ) {
			return;
		}
		let gone = false;
		Promise.resolve(
			apiFetch( { path: `/plume/v1/page-changes/${ postId }/earlier` } )
		)
			.then( ( res ) => ! gone && setEarlier( res?.content ?? null ) )
			.catch( () => ! gone && setEarlier( null ) );
		return () => {
			gone = true;
		};
	}, [ postId, isSaving ] );

	if ( null === earlier ) {
		return null;
	}

	return (
		<PluginDocumentSettingPanel
			name="plume-earlier"
			title={ __( 'Earlier version', 'plume' ) }
		>
			<Button
				__next40pxDefaultSize
				variant="secondary"
				className="plume-page-earlier"
				onClick={ () => {
					putBack( earlier );
					setEarlier( null );
				} }
			>
				{ __(
					'Put back the page as it was before you last asked Plume',
					'plume'
				) }
			</Button>
		</PluginDocumentSettingPanel>
	);
}
