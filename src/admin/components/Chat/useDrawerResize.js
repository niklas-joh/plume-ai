import { useState, useRef } from '@wordpress/element';
import { isRTL } from '@wordpress/i18n';
import { storageGet, storageSet } from '../../utils/storage';

const DRAWER_WIDTH_KEY = 'plume_drawer_width';
export const MIN_WIDTH = 280;
export const MAX_WIDTH = 680;
const DEFAULT_WIDTH = 460;

/**
 * The review drawer's width, dragged or set with the arrow keys and remembered.
 *
 * @return {{drawerWidth: number, handleResizePointerDown: Function, handleResizeKeyDown: Function}}
 */
export default function useDrawerResize() {
	const [ drawerWidth, setDrawerWidth ] = useState(
		() => parseInt( storageGet( DRAWER_WIDTH_KEY ), 10 ) || DEFAULT_WIDTH
	);
	const resizingRef = useRef( false );
	const resizeStartXRef = useRef( 0 );
	const resizeStartWidthRef = useRef( 0 );

	// Pointer events (not mouse-only) so the grip also drags on touch/pen; the
	// handle sets `touch-action: none` so a drag resizes instead of scrolling.
	function handleResizePointerDown( e ) {
		e.preventDefault();
		resizingRef.current = true;
		resizeStartXRef.current = e.clientX;
		resizeStartWidthRef.current = drawerWidth;
		e.currentTarget.setPointerCapture?.( e.pointerId );

		const target = e.currentTarget;

		function onPointerMove( moveEvent ) {
			if ( ! resizingRef.current ) {
				return;
			}
			// The drawer sits on the left in right to left languages.
			const towardsLeft = resizeStartXRef.current - moveEvent.clientX;
			const delta = isRTL() ? -towardsLeft : towardsLeft;
			const newWidth = Math.min(
				MAX_WIDTH,
				Math.max( MIN_WIDTH, resizeStartWidthRef.current + delta )
			);
			setDrawerWidth( newWidth );
		}

		function onPointerUp( upEvent ) {
			resizingRef.current = false;
			target.releasePointerCapture?.( upEvent.pointerId );
			target.removeEventListener( 'pointermove', onPointerMove );
			target.removeEventListener( 'pointerup', onPointerUp );
			target.removeEventListener( 'pointercancel', onPointerUp );
			setDrawerWidth( ( w ) => {
				storageSet( DRAWER_WIDTH_KEY, String( w ) );
				return w;
			} );
		}

		// With pointer capture, subsequent move/up events fire on the handle.
		target.addEventListener( 'pointermove', onPointerMove );
		target.addEventListener( 'pointerup', onPointerUp );
		target.addEventListener( 'pointercancel', onPointerUp );
	}

	function handleResizeKeyDown( e ) {
		const wider = isRTL() ? 'ArrowRight' : 'ArrowLeft';
		const narrower = isRTL() ? 'ArrowLeft' : 'ArrowRight';
		if ( e.key === wider ) {
			const next = Math.min( MAX_WIDTH, drawerWidth + 20 );
			setDrawerWidth( next );
			storageSet( DRAWER_WIDTH_KEY, String( next ) );
		}
		if ( e.key === narrower ) {
			const next = Math.max( MIN_WIDTH, drawerWidth - 20 );
			setDrawerWidth( next );
			storageSet( DRAWER_WIDTH_KEY, String( next ) );
		}
	}

	return { drawerWidth, handleResizePointerDown, handleResizeKeyDown };
}
