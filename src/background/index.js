/**
 * The "Remove background" button in a picture's details. PHP draws the button
 * (BackgroundRemoval::add_button()), so it shows in every media window and on
 * the picture's edit screen; this answers its click.
 */
import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

/**
 * Show the new picture in the media window, and select it where one is being chosen.
 *
 * @param {number} id New attachment.
 */
export const showInMediaWindow = async ( id ) => {
	const frame = window.wp?.media?.frame;
	const state = frame?.state?.();
	const library = state?.get?.( 'library' );
	// Editing a gallery or a playlist, the library is the gallery itself, so it is left as it is.
	if ( ! library || String( state.id ).endsWith( '-edit' ) ) {
		return;
	}

	const attachment = window.wp.media.attachment( id );
	await attachment.fetch();
	library.add( attachment, { at: 0 } );
	// The Media Library's grid has no choice to make, and its details window keeps its own picture.
	if ( ! frame.options?.mode?.includes?.( 'grid' ) ) {
		const selection = state.get( 'selection' );
		// Where several are being picked, the ones already picked stay.
		if ( selection?.multiple ) {
			selection.add( attachment );
		} else {
			selection?.reset( [ attachment ] );
		}
	}
};

/**
 * Say what is happening under the button, which in a short window is out of view.
 *
 * @param {Object} status The line under the button.
 * @param {string} text   What to say.
 */
const say = ( status, text ) => {
	status.textContent = text;
	status.scrollIntoView?.( { block: 'nearest' } );
};

/**
 * Answer a click on the button.
 *
 * @param {Object} button The button.
 */
export const removeBackground = async ( button ) => {
	const status = button.parentNode.querySelector(
		'.plume-remove-background__status'
	);
	button.disabled = true;
	say(
		status,
		__( 'Removing the background. This can take a moment.', 'plume' )
	);

	try {
		const { id, url } = await apiFetch( {
			path: '/plume/v1/images/background',
			method: 'POST',
			data: {
				attachment_id: Number( button.dataset.id ),
				connect: button.dataset.connect === '1',
			},
		} );

		const link = document.createElement( 'a' );
		link.href = url;
		link.textContent = __( 'Open it', 'plume' );
		say(
			status,
			`${ __( 'Done. The new picture is in your Media Library.', 'plume' ) } `
		);
		status.append( link );

		// The picture is saved by now, so a window that cannot show it is no failure.
		await showInMediaWindow( id ).catch( () => {} );
	} catch ( error ) {
		say(
			status,
			error?.message ||
				__(
					'The background could not be removed. Please try again later.',
					'plume'
				)
		);
		button.disabled = false;
	}
};

document.addEventListener( 'click', ( event ) => {
	const button = event.target.closest?.( '.plume-remove-background' );
	if ( button && ! button.disabled ) {
		event.preventDefault();
		removeBackground( button );
	}
} );
