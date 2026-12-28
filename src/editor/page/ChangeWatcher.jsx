import { useEffect, useRef } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { useViewportMatch } from '@wordpress/compose';
import { useDispatch, useSelect } from '@wordpress/data';
import { askKey } from '../../shared/askKey';
import { pageRoot } from './applyChange';
import { STORE_NAME } from './store';

const NOTICE_ID = 'plume-page-changed';
const SIDEBAR = 'plume/plume-sidebar';

/**
 * What chat left for this page: the person's words, and the change it worked
 * out when there is one.
 *
 * @param {string} stored As kept in session storage.
 * @return {{request: string, change?: string}}
 */
function readAsk( stored ) {
	try {
		const kept = JSON.parse( stored );
		if ( 'string' === typeof kept?.request ) {
			return kept;
		}
	} catch {
		// The words on their own.
	}
	return { request: stored };
}

/**
 * What a change needs while the sidebar is closed: on a narrow screen it gets
 * out of the way of the page and says what happened. What chat left for this
 * page is applied, or its words are put in the box.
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
	// A change can only be applied once the editor holds the page.
	const hasBlocks = useSelect( ( select ) => {
		const blockEditor = select( 'core/block-editor' );
		return blockEditor.getBlocks( pageRoot( blockEditor ) ).length > 0;
	}, [] );
	const isWide = useViewportMatch( 'medium' );
	const { setRequest, applyKept } = useDispatch( STORE_NAME );
	const { openGeneralSidebar, closeGeneralSidebar } =
		useDispatch( 'core/edit-post' );
	const { undo } = useDispatch( 'core/editor' );
	const { createNotice, removeNotice } = useDispatch( 'core/notices' );
	const changed = result?.after ?? null;
	// Reading the content writes out the whole page, so only while there is a change to compare.
	const content = useSelect(
		( select ) =>
			null === changed
				? null
				: select( 'core/editor' ).getEditedPostContent(),
		[ changed ]
	);
	const hasAsked = useRef( false );

	useEffect( () => {
		if ( ! isEditorSettled || ! hasBlocks || hasAsked.current ) {
			return;
		}
		hasAsked.current = true;
		let stored = null;
		try {
			stored = window.sessionStorage.getItem( askKey( postId ) );
			window.sessionStorage.removeItem( askKey( postId ) );
		} catch {
			// Storage is blocked: the person types it again.
		}
		if ( ! stored ) {
			return;
		}
		const { request, change } = readAsk( stored );
		openGeneralSidebar( SIDEBAR );
		if ( change ) {
			applyKept( postId, request, change );
		} else {
			setRequest( request );
		}
	}, [
		isEditorSettled,
		hasBlocks,
		postId,
		setRequest,
		applyKept,
		openGeneralSidebar,
	] );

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
	const stands = null !== changed && isUnsaved && content === changed;
	useEffect( () => {
		if ( isWide || ! stands ) {
			removeNotice( NOTICE_ID );
			return;
		}
		const count = result.changes.length;
		/* translators: %d: number of changes. */
		let message = _n(
			'Changed %d thing. Press Save to make it live.',
			'Changed %d things. Press Save to make it live.',
			count,
			'plume'
		);
		if ( result.changes.some( ( { gone } ) => gone?.length ) ) {
			/* translators: %d: number of changes. */
			message = _n(
				'Changed %d thing and left some details out. Check them before you press Save.',
				'Changed %d things and left some details out. Check them before you press Save.',
				count,
				'plume'
			);
		}
		createNotice( 'success', sprintf( message, count ), {
			id: NOTICE_ID,
			isDismissible: true,
			actions: [
				{ label: __( 'Undo', 'plume' ), onClick: () => undo() },
				{
					label: __( 'See what changed', 'plume' ),
					onClick: () => openGeneralSidebar( SIDEBAR ),
				},
			],
		} );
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
