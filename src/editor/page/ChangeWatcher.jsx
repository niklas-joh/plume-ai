import { useEffect, useRef } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { useViewportMatch } from '@wordpress/compose';
import { useDispatch, useSelect } from '@wordpress/data';
import { askKey } from '../../shared/askKey';
import { STORE_NAME } from './store';

const NOTICE_ID = 'plume-page-changed';
const SIDEBAR = 'plume/plume-sidebar';

/**
 * What a change needs while the sidebar is closed: on a narrow screen it gets
 * out of the way of the page and says what happened, and words chat left for
 * this page are put in the box.
 *
 * @example
 * registerPlugin( 'plume-change', {
 * 	render: () => <ChangeWatcher postId={ 12 } />,
 * } );
 *
 * @param {Object} props
 * @param {number} props.postId Page open in the editor.
 * @return {null}
 */
export default function ChangeWatcher( { postId } ) {
	const result = useSelect(
		( select ) => select( STORE_NAME ).getState().result,
		[]
	);
	const content = useSelect(
		( select ) => select( 'core/editor' ).getEditedPostContent(),
		[]
	);
	const isUnsaved = useSelect(
		( select ) => select( 'core/editor' ).isEditedPostDirty(),
		[]
	);
	// The editor puts its own sidebar up as it loads, so ours waits for that.
	const isEditorSettled = useSelect(
		( select ) =>
			undefined !==
			select( 'core/interface' ).getActiveComplementaryArea( 'core' ),
		[]
	);
	const isWide = useViewportMatch( 'medium' );
	const { setRequest } = useDispatch( STORE_NAME );
	const { openGeneralSidebar, closeGeneralSidebar } =
		useDispatch( 'core/edit-post' );
	const { undo } = useDispatch( 'core/editor' );
	const { createNotice, removeNotice } = useDispatch( 'core/notices' );
	const changed = result?.after ?? null;
	const hasAsked = useRef( false );

	useEffect( () => {
		if ( ! isEditorSettled || hasAsked.current ) {
			return;
		}
		hasAsked.current = true;
		let asked = null;
		try {
			asked = window.sessionStorage.getItem( askKey( postId ) );
			window.sessionStorage.removeItem( askKey( postId ) );
		} catch {
			// Storage is blocked: the person types it again.
		}
		if ( asked ) {
			setRequest( asked );
			openGeneralSidebar( SIDEBAR );
		}
	}, [ isEditorSettled, postId, setRequest, openGeneralSidebar ] );

	// Once per change. An address that came or went has to be read, so the list is
	// shown even when the sidebar was closed. Otherwise a narrow screen makes room.
	useEffect( () => {
		if ( ! result?.after ) {
			return;
		}
		const { added, removed } = result.addresses;
		if ( added.length || removed.length ) {
			openGeneralSidebar( SIDEBAR );
		} else if ( ! isWide ) {
			closeGeneralSidebar();
		}
	}, [ result ] ); // eslint-disable-line react-hooks/exhaustive-deps -- turning the phone must not close it again.

	// Gone once the change is saved, or the page has moved on from it.
	const stands = isUnsaved && content === changed;
	useEffect( () => {
		if ( isWide || ! stands ) {
			removeNotice( NOTICE_ID );
			return;
		}
		createNotice(
			'success',
			sprintf(
				/* translators: %d: number of changes. */
				_n(
					'Changed %d thing. Press Save to make it live.',
					'Changed %d things. Press Save to make it live.',
					result.changes.length,
					'plume'
				),
				result.changes.length
			),
			{
				id: NOTICE_ID,
				isDismissible: true,
				actions: [
					{ label: __( 'Undo', 'plume' ), onClick: () => undo() },
					{
						label: __( 'See what changed', 'plume' ),
						onClick: () => openGeneralSidebar( SIDEBAR ),
					},
				],
			}
		);
	}, [
		isWide,
		stands,
		result,
		createNotice,
		removeNotice,
		openGeneralSidebar,
		undo,
	] );

	return null;
}
