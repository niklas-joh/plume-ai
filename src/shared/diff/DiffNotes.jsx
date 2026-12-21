import { __, sprintf } from '@wordpress/i18n';

// Direction marks, embeddings, overrides and isolates can make an address read
// differently from what it is.
const DIRECTION_CONTROLS = /[\u061C\u200E\u200F\u202A-\u202E\u2066-\u2069]/g;

/**
 * @param {string} text Text from the content.
 * @return {string} The text without direction control characters.
 */
const plain = ( text ) => text.replace( DIRECTION_CONTROLS, '' );

/**
 * The address as the site would resolve it, in full.
 *
 * @param {string} url Link target or image source as written.
 * @return {string} Absolute address, the text as written if it cannot be read as one, or a short name for an embedded image.
 */
function formatAddress( url ) {
	if ( /^\s*data:/i.test( url ) ) {
		return __( 'embedded image', 'plume' );
	}
	try {
		return plain( new URL( url, `${ window.location.origin }/` ).href );
	} catch {
		return plain( url );
	}
}

/**
 * @param {string} alt Image description.
 * @return {string} The description, or a word saying there is none.
 */
const formatAlt = ( alt ) => plain( alt ) || __( 'empty', 'plume' );

/**
 * One change in words.
 *
 * @param {{type: string, from?: string, to?: string}} detail Change from computeDiff.
 * @return {string} Sentence for the person reviewing.
 */
function noteText( { type, from, to } ) {
	switch ( type ) {
		case 'link-changed':
			return sprintf(
				/* translators: 1: current link address, 2: proposed link address. */
				__( 'Link changed: %1$s to %2$s', 'plume' ),
				formatAddress( from ),
				formatAddress( to )
			);
		case 'link-added':
			return sprintf(
				/* translators: %s: link address. */
				__( 'Link added: %s', 'plume' ),
				formatAddress( to )
			);
		case 'link-removed':
			return sprintf(
				/* translators: %s: link address. */
				__( 'Link removed: %s', 'plume' ),
				formatAddress( from )
			);
		case 'link-moved':
			return sprintf(
				/* translators: %s: link address. */
				__( 'Linked words changed: %s', 'plume' ),
				formatAddress( to )
			);
		case 'media-changed':
			return sprintf(
				/* translators: 1: current file address, 2: proposed file address. */
				__( 'Media changed: %1$s to %2$s', 'plume' ),
				formatAddress( from ),
				formatAddress( to )
			);
		case 'media-added':
			return sprintf(
				/* translators: %s: file address. */
				__( 'Media added: %s', 'plume' ),
				formatAddress( to )
			);
		case 'media-removed':
			return sprintf(
				/* translators: %s: file address. */
				__( 'Media removed: %s', 'plume' ),
				formatAddress( from )
			);
		case 'image-changed':
			return sprintf(
				/* translators: 1: current image address, 2: proposed image address. */
				__( 'Image changed: %1$s to %2$s', 'plume' ),
				formatAddress( from ),
				formatAddress( to )
			);
		case 'image-added':
			return sprintf(
				/* translators: %s: image address. */
				__( 'Image added: %s', 'plume' ),
				formatAddress( to )
			);
		case 'image-removed':
			return sprintf(
				/* translators: %s: image address. */
				__( 'Image removed: %s', 'plume' ),
				formatAddress( from )
			);
		case 'alt-changed':
			return sprintf(
				/* translators: 1: current image description, 2: proposed image description. */
				__( 'Image description changed: “%1$s” to “%2$s”', 'plume' ),
				formatAlt( from ),
				formatAlt( to )
			);
		case 'breaks':
			return __( 'Line breaks changed', 'plume' );
		default:
			return __( 'Formatting changed', 'plume' );
	}
}

/**
 * Plain lines under a diff row for changes its words do not show, such as a new
 * link target or a removed image. Addresses are printed as text, never linked.
 *
 * @param {Object}                                           props
 * @param {Array<{type: string, from?: string, to?: string}>} [props.details] Changes from computeDiff.
 * @return {Element|null} The list, or nothing when there is nothing to note.
 * @example
 * <DiffNotes details={ [ { type: 'link-added', to: '/pricing' } ] } />
 */
export default function DiffNotes( { details } ) {
	if ( ! details?.length ) {
		return null;
	}
	return (
		<ul className="plume-diff-notes">
			{ details.map( ( detail, index ) => (
				<li key={ index }>{ noteText( detail ) }</li>
			) ) }
		</ul>
	);
}
