/**
 * The design window on a screen of its own, for an add-on. Registered by
 * `Plume\Extension\Pages::designer()`; chat imports the component itself.
 */
import { createRoot } from '@wordpress/element';
import DesignerModal from '../admin/components/Design/DesignerModal';
import '../styles/tokens.css';

let isOpen = false;

/**
 * Opens the design window over the current screen. Does nothing while it is open.
 *
 * @param {Object}   [options]
 * @param {string}   [options.design]   ID of the design picked on opening; the person's own when not given.
 * @param {Object}   [options.previews] Front end address by look, shown in place of Plume's sample
 *                                      page. Each needs a query string, as adjustments are added to it.
 * @param {Function} [options.onUsed]   Called with the design's ID and `{ name, swatch }` once the
 *                                      choice is kept.
 *
 * @example
 * window.plumeDesigner.open( { design: 'mosaic', onUsed: redraw } );
 */
function open( { design, previews, onUsed = () => {} } = {} ) {
	if ( isOpen ) {
		return;
	}
	isOpen = true;
	const node = document.body.appendChild( document.createElement( 'div' ) );
	const opener = node.ownerDocument.activeElement;
	const root = createRoot( node );
	const close = () => {
		root.unmount();
		node.remove();
		isOpen = false;
		opener?.focus();
	};

	root.render(
		<DesignerModal
			selected={ design }
			previews={ previews }
			onUsed={ onUsed }
			onClose={ close }
		/>
	);
}

window.plumeDesigner = { open };
