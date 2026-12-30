import { useLayoutEffect } from '@wordpress/element';

// Narrower than this and a theme or page builder draws its tablet or phone layout.
const LAPTOP = 1100; // Must match `.is-laptop` in draft-pane.css.

/**
 * Keep a framed page laid out as on a laptop, shrunk to the room there is. Sets
 * `--plume-page-scale` on the element, for `.plume-draft-pane__view.is-laptop`.
 *
 * @example
 * useLaptopScale( viewRef );
 *
 * @param {{current: ?HTMLElement}} ref The element the frame sits in.
 */
export default function useLaptopScale( ref ) {
	useLayoutEffect( () => {
		const view = ref.current;
		if ( ! view ) {
			return undefined;
		}
		const fit = () =>
			view.style.setProperty(
				'--plume-page-scale',
				Math.min( 1, view.clientWidth / LAPTOP ) || 1
			);
		fit();
		if ( ! window.ResizeObserver ) {
			return undefined;
		}
		const observer = new window.ResizeObserver( fit );
		observer.observe( view );
		return () => observer.disconnect();
	}, [ ref ] );
}
